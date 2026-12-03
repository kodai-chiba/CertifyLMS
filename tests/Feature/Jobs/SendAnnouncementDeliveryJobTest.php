<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\AnnouncementTargetType;
use App\Jobs\SendAnnouncementDeliveryJob;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\User;
use App\UseCases\Announcement\SendAnnouncementAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SendAnnouncementDeliveryJobTest extends TestCase
{
    use RefreshDatabase;

    private function createAnnouncement(): Announcement
    {
        $admin = User::factory()->admin()->create();

        return Announcement::create([
            'title' => 'テストのお知らせ',
            'body' => '配信テストの本文です。',
            'target_type' => AnnouncementTargetType::AllStudents,
            'created_by' => $admin->id,
            'dispatched_count' => 0,
            'dispatched_at' => null,
        ]);
    }

    private function createDelivery(
        Announcement $announcement,
        User $user,
    ): AnnouncementDelivery {
        return AnnouncementDelivery::create([
            'announcement_id' => $announcement->id,
            'user_id' => $user->id,
            'database_queued_at' => now(),
            'mail_queued_at' => now(),
            'database_sent_at' => null,
            'mail_sent_at' => null,
            'skipped_at' => null,
        ]);
    }

    public function test_job_implements_should_queue(): void
    {
        $job = new SendAnnouncementDeliveryJob(
            deliveryId: (string) Str::ulid(),
            channel: 'database',
        );

        $this->assertInstanceOf(ShouldQueue::class, $job);
    }

    public function test_job_has_expected_retry_configuration(): void
    {
        $job = new SendAnnouncementDeliveryJob(
            deliveryId: (string) Str::ulid(),
            channel: 'mail',
        );

        $this->assertSame(3, $job->tries);
        $this->assertSame([10, 30], $job->backoff());
    }

    public function test_invalid_channel_throws_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SendAnnouncementDeliveryJob(
            deliveryId: (string) Str::ulid(),
            channel: 'invalid',
        );
    }

    public function test_job_executes_database_delivery_action(): void
    {
        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        $job = new SendAnnouncementDeliveryJob(
            deliveryId: $delivery->id,
            channel: 'database',
        );

        $job->handle(app(SendAnnouncementAction::class));

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $student->id,
        ]);

        $this->assertDatabaseCount('notifications', 1);

        $delivery->refresh();

        $this->assertNotNull($delivery->database_sent_at);
        $this->assertNull($delivery->mail_sent_at);

        $announcement->refresh();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);
    }

    public function test_mail_failure_propagates_exception_and_preserves_database_delivery(): void
    {
        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        $mailChannel = Mockery::mock(MailChannel::class);

        $mailChannel->shouldReceive('send')
            ->once()
            ->andThrow(new RuntimeException('メール配信エラー'));

        $this->app->instance(MailChannel::class, $mailChannel);

        $action = app(SendAnnouncementAction::class);

        $databaseJob = new SendAnnouncementDeliveryJob(
            deliveryId: $delivery->id,
            channel: 'database',
        );

        $mailJob = new SendAnnouncementDeliveryJob(
            deliveryId: $delivery->id,
            channel: 'mail',
        );

        $databaseJob->handle($action);

        try {
            $mailJob->handle($action);

            $this->fail('メール配信エラーが発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'メール配信エラー',
                $exception->getMessage()
            );
        }

        $delivery->refresh();

        $this->assertNotNull($delivery->database_sent_at);
        $this->assertNull($delivery->mail_sent_at);

        $this->assertDatabaseCount('notifications', 1);

        $announcement->refresh();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);
    }

    public function test_retry_completes_failed_mail_delivery_without_duplicate_notifications(): void
    {
        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        $attempts = 0;

        $mailChannel = Mockery::mock(MailChannel::class);

        $mailChannel->shouldReceive('send')
            ->twice()
            ->andReturnUsing(function () use (&$attempts): void {
                $attempts++;

                if ($attempts === 1) {
                    throw new RuntimeException('メール配信エラー');
                }
            });

        $this->app->instance(MailChannel::class, $mailChannel);

        $action = app(SendAnnouncementAction::class);

        $databaseJob = new SendAnnouncementDeliveryJob(
            deliveryId: $delivery->id,
            channel: 'database',
        );

        $mailJob = new SendAnnouncementDeliveryJob(
            deliveryId: $delivery->id,
            channel: 'mail',
        );

        $databaseJob->handle($action);

        try {
            $mailJob->handle($action);

            $this->fail('メール配信エラーが発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'メール配信エラー',
                $exception->getMessage()
            );
        }

        $delivery->refresh();

        $databaseSentAt = $delivery->database_sent_at;

        $this->assertNotNull($databaseSentAt);
        $this->assertNull($delivery->mail_sent_at);
        $this->assertDatabaseCount('notifications', 1);

        $this->travel(1)->minutes();

        // 成功済みチャネルを再実行しても重複送信されない。
        $databaseJob->handle($action);

        // 失敗したメール配信を再実行する。
        $mailJob->handle($action);

        $delivery->refresh();

        $this->assertEquals(
            $databaseSentAt,
            $delivery->database_sent_at
        );

        $this->assertNotNull($delivery->mail_sent_at);

        $this->assertDatabaseCount('notifications', 1);

        $announcement->refresh();

        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);

        $mailSentAt = $delivery->mail_sent_at;
        $dispatchedAt = $announcement->dispatched_at;

        $this->travel(1)->minutes();

        // 配信完了後の再実行でも重複送信されない。
        $databaseJob->handle($action);
        $mailJob->handle($action);

        $delivery->refresh();
        $announcement->refresh();

        $this->assertSame(2, $attempts);
        $this->assertDatabaseCount('notifications', 1);

        $this->assertEquals(
            $mailSentAt,
            $delivery->mail_sent_at
        );

        $this->assertEquals(
            $dispatchedAt,
            $announcement->dispatched_at
        );

        $this->assertSame(1, $announcement->dispatched_count);
    }

    public function test_nonexistent_delivery_is_ignored(): void
    {
        $job = new SendAnnouncementDeliveryJob(
            deliveryId: (string) Str::ulid(),
            channel: 'database',
        );

        $job->handle(app(SendAnnouncementAction::class));

        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('announcement_deliveries', 0);
    }
}
