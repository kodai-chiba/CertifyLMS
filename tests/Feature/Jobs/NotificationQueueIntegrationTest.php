<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Events\CertificationCoachAttached;
use App\Events\CertificationCoachDetached;
use App\Events\ChatMessageSent;
use App\Jobs\SendMeetingReminderJob;
use App\Listeners\SyncChatMembersOnCoachAssignmentChanged;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MeetingReminderDelivery;
use App\Models\User;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReminderNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use App\UseCases\Chat\StoreMessageAction;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

class NotificationQueueIntegrationTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => false,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            // UUID形式の通知IDを保持したままマイグレーションを
            // ロールバックするとエラーになるため、テストで生成した
            // 面談リマインダー通知を事前に削除する。
            DB::table('notifications')
                ->where('type', MeetingReminderNotification::class)
                ->delete();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @param class-string $notificationClass
     */
    private function createNotification(string $notificationClass): object
    {
        $reflection = new ReflectionClass($notificationClass);
        $arguments = [];

        foreach ($reflection->getConstructor()->getParameters() as $parameter) {
            $modelClass = $parameter->getType()->getName();

            $arguments[] = new $modelClass;
        }

        return $reflection->newInstanceArgs($arguments);
    }

    private function assertQueuedNotificationPayloads(): void
    {
        $this->assertDatabaseCount('jobs', 2);

        $jobs = DB::table('jobs')->get();

        foreach ($jobs as $job) {
            $payload = json_decode(
                $job->payload,
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            $this->assertSame(
                SendQueuedNotifications::class,
                $payload['data']['commandName']
            );

            $this->assertSame(3, $payload['maxTries']);
            $this->assertSame('10,30', $payload['backoff']);
        }
    }

    private function assertQueuedCoachAssignmentListener(): void
    {
        $this->assertDatabaseCount('jobs', 1);

        $job = DB::table('jobs')->first();

        $this->assertSame('database', $job->queue);

        $payload = json_decode(
            $job->payload,
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            CallQueuedListener::class,
            $payload['data']['commandName']
        );

        $this->assertSame(
            SyncChatMembersOnCoachAssignmentChanged::class,
            $payload['displayName']
        );

        $this->assertSame(3, $payload['maxTries']);
        $this->assertSame('10,30', $payload['backoff']);
    }

    /**
     * @return array{User, ChatRoom, ChatMember}
     */
    private function createChatContext(): array
    {
        $sender = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $enrollment = Enrollment::factory()
            ->for($sender)
            ->create();

        $room = ChatRoom::factory()
            ->for($enrollment)
            ->create();

        $senderMember = ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $sender->id,
            'last_read_at' => null,
        ]);

        ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $coach->id,
            'last_read_at' => null,
        ]);

        return [$sender, $room, $senderMember];
    }

    public function test_qa_reply_notification_is_queued_only_after_commit(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        DB::transaction(function () use ($student): void {
            $student->notify(
                $this->createNotification(
                    QaReplyReceivedNotification::class
                )
            );

            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('notifications', 0);
        });

        $this->assertQueuedNotificationPayloads();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_meeting_reserved_notification_is_queued_only_after_commit(): void
    {
        $coach = User::factory()->coach()->create();

        DB::transaction(function () use ($coach): void {
            $coach->notify(
                new MeetingReservedNotification(new Meeting)
            );

            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('notifications', 0);
        });

        $this->assertQueuedNotificationPayloads();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_meeting_canceled_notification_is_queued_only_after_commit(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        DB::transaction(function () use ($student): void {
            $student->notify(
                new MeetingCanceledNotification(new Meeting)
            );

            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('notifications', 0);
        });

        $this->assertQueuedNotificationPayloads();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_rolled_back_transaction_does_not_queue_notifications(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        try {
            DB::transaction(function () use ($student): void {
                $student->notify(
                    $this->createNotification(
                        QaReplyReceivedNotification::class
                    )
                );

                $student->notify(
                    new MeetingReservedNotification(new Meeting)
                );

                $student->notify(
                    new MeetingCanceledNotification(new Meeting)
                );

                $this->assertDatabaseCount('jobs', 0);

                throw new RuntimeException('ロールバック検証');
            });

            $this->fail('例外が発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'ロールバック検証',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_meeting_reminder_job_is_queued_only_after_commit(): void
    {
        DB::transaction(function (): void {
            Bus::dispatch(
                new SendMeetingReminderJob(
                    meetingId: (string) Str::ulid(),
                    window: 'eve',
                )
            );

            $this->assertDatabaseCount('jobs', 0);
        });

        $this->assertDatabaseCount('jobs', 1);

        $payload = json_decode(
            DB::table('jobs')->value('payload'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            SendMeetingReminderJob::class,
            $payload['displayName']
        );

        $this->assertSame(3, $payload['maxTries']);
        $this->assertSame('10,30', $payload['backoff']);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_rolled_back_transaction_does_not_queue_meeting_reminder_job(): void
    {
        try {
            DB::transaction(function (): void {
                Bus::dispatch(
                    new SendMeetingReminderJob(
                        meetingId: (string) Str::ulid(),
                        window: 'eve',
                    )
                );

                $this->assertDatabaseCount('jobs', 0);

                throw new RuntimeException('ロールバック検証');
            });

            $this->fail('例外が発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'ロールバック検証',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_worker_processes_meeting_reminder_job_for_missing_meeting(): void
    {
        Bus::dispatch(
            new SendMeetingReminderJob(
                meetingId: (string) Str::ulid(),
                window: 'eve',
            )
        );

        $this->assertDatabaseCount('jobs', 1);

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'default',
            '--once' => true,
            '--tries' => 3,
            '--timeout' => 60,
            '--sleep' => 0,
        ])->assertExitCode(0);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_chat_broadcast_is_registered_in_database_queue(): void
    {
        broadcast(
            new ChatMessageSent(new ChatMessage)
        )->toOthers();

        $this->assertDatabaseCount('jobs', 1);

        $payload = json_decode(
            DB::table('jobs')->value('payload'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            BroadcastEvent::class,
            $payload['data']['commandName']
        );

        $this->assertSame(3, $payload['maxTries']);
        $this->assertSame('10,30', $payload['backoff']);
    }

    public function test_coach_attached_listener_is_queued_only_after_commit(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->create();

        DB::transaction(function () use (
            $certification,
            $coach,
            $admin,
        ): void {
            event(new CertificationCoachAttached(
                $certification,
                $coach,
                $admin,
            ));

            $this->assertDatabaseCount('jobs', 0);
        });

        $this->assertQueuedCoachAssignmentListener();
    }

    public function test_coach_detached_listener_is_queued_only_after_commit(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->create();

        DB::transaction(function () use (
            $certification,
            $coach,
            $admin,
        ): void {
            event(new CertificationCoachDetached(
                $certification,
                $coach,
                $admin,
            ));

            $this->assertDatabaseCount('jobs', 0);
        });

        $this->assertQueuedCoachAssignmentListener();
    }

    public function test_rolled_back_coach_assignment_does_not_queue_listener(): void
    {
        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->create();

        try {
            DB::transaction(function () use (
                $certification,
                $coach,
                $admin,
            ): void {
                event(new CertificationCoachAttached(
                    $certification,
                    $coach,
                    $admin,
                ));

                event(new CertificationCoachDetached(
                    $certification,
                    $coach,
                    $admin,
                ));

                $this->assertDatabaseCount('jobs', 0);

                throw new RuntimeException('ロールバック検証');
            });

            $this->fail('例外が発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'ロールバック検証',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_chat_message_broadcast_is_queued_only_after_commit(): void
    {
        [$sender, $room, $senderMember] = $this->createChatContext();

        $message = DB::transaction(function () use (
            $sender,
            $room,
            $senderMember,
        ): ChatMessage {
            $message = app(StoreMessageAction::class)(
                $sender,
                $room,
                ['body' => 'コミット後の配信テスト'],
            );

            $this->assertDatabaseHas('chat_messages', [
                'id' => $message->id,
                'chat_room_id' => $room->id,
                'sender_user_id' => $sender->id,
                'body' => 'コミット後の配信テスト',
            ]);

            $this->assertNotNull(
                $senderMember->fresh()->last_read_at
            );

            $this->assertDatabaseCount('jobs', 0);

            return $message;
        });

        $this->assertDatabaseHas('chat_messages', [
            'id' => $message->id,
        ]);

        $this->assertDatabaseCount('jobs', 1);

        $payload = json_decode(
            DB::table('jobs')->value('payload'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            BroadcastEvent::class,
            $payload['data']['commandName']
        );

        $this->assertSame(3, $payload['maxTries']);
        $this->assertSame('10,30', $payload['backoff']);
    }

    public function test_rolled_back_chat_message_does_not_queue_broadcast(): void
    {
        [$sender, $room, $senderMember] = $this->createChatContext();

        $messageId = null;

        try {
            DB::transaction(function () use (
                $sender,
                $room,
                $senderMember,
                &$messageId,
            ): void {
                $message = app(StoreMessageAction::class)(
                    $sender,
                    $room,
                    ['body' => 'ロールバック対象のメッセージ'],
                );

                $messageId = $message->id;

                $this->assertDatabaseHas('chat_messages', [
                    'id' => $messageId,
                ]);

                $this->assertNotNull(
                    $senderMember->fresh()->last_read_at
                );

                $this->assertDatabaseCount('jobs', 0);

                throw new RuntimeException('ロールバック検証');
            });

            $this->fail('例外が発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'ロールバック検証',
                $exception->getMessage()
            );
        }

        $this->assertNotNull($messageId);

        $this->assertDatabaseMissing('chat_messages', [
            'id' => $messageId,
        ]);

        $this->assertNull(
            $senderMember->fresh()->last_read_at
        );

        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_worker_processes_meeting_reminder_for_existing_meeting(): void
    {
        $this->travelTo(now()->startOfDay()->setTime(9, 0));

        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $enrollment = Enrollment::factory()
            ->for($student, 'user')
            ->learning()
            ->create();

        $meeting = Meeting::factory()
            ->reserved()
            ->forEnrollment($enrollment)
            ->forCoach($coach)
            ->create([
                'scheduled_at' => now()->addDay()->setTime(10, 0),
                'created_at' => now()->subDays(2),
            ]);

        $mailChannel = Mockery::mock(MailChannel::class);

        $mailChannel->shouldReceive('send')
            ->twice()
            ->andReturnNull();

        $this->app->instance(MailChannel::class, $mailChannel);

        $this->artisan('notifications:send-meeting-reminders', [
            '--window' => 'eve',
        ])->assertExitCode(0);

        // ワーカー実行前は通知と配信履歴が作成されない。
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('meeting_reminder_deliveries', 0);

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'default',
            '--once' => true,
            '--tries' => 3,
            '--timeout' => 60,
            '--sleep' => 0,
        ])->assertExitCode(0);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('meeting_reminder_deliveries', 2);

        foreach ([$student, $coach] as $user) {
            $this->assertDatabaseHas('notifications', [
                'notifiable_id' => $user->id,
            ]);

            $delivery = MeetingReminderDelivery::query()
                ->where('meeting_id', $meeting->id)
                ->where('user_id', $user->id)
                ->where('window', 'eve')
                ->firstOrFail();

            $this->assertNotNull($delivery->database_sent_at);
            $this->assertNotNull($delivery->mail_sent_at);
        }
    }
}
