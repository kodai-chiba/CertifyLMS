<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use App\UseCases\Announcement\SendAnnouncementAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Tests\TestCase;

class SendAnnouncementActionTest extends TestCase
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
        array $overrides = [],
    ): AnnouncementDelivery {
        return AnnouncementDelivery::create(array_merge([
            'announcement_id' => $announcement->id,
            'user_id' => $user->id,
            'database_sent_at' => null,
            'mail_sent_at' => null,
        ], $overrides));
    }

    public function test_sends_database_notification(): void
    {
        Notification::fake();

        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        app(SendAnnouncementAction::class)(
            (string) $delivery->id,
            'database'
        );

        Notification::assertSentTo(
            $student,
            AdminAnnouncementNotification::class,
            fn ($notification, $channels): bool => $channels === ['database']
        );

        $delivery->refresh();

        $this->assertNotNull($delivery->database_sent_at);
        $this->assertNull($delivery->mail_sent_at);

        $announcement->refresh();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);
    }

    public function test_sends_mail_notification(): void
    {
        Notification::fake();

        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        app(SendAnnouncementAction::class)(
            (string) $delivery->id,
            'mail'
        );

        Notification::assertSentTo(
            $student,
            AdminAnnouncementNotification::class,
            fn ($notification, $channels): bool => $channels === ['mail']
        );

        $delivery->refresh();

        $this->assertNull($delivery->database_sent_at);
        $this->assertNotNull($delivery->mail_sent_at);

        $announcement->refresh();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);
    }

    public function test_sends_both_channels_to_multiple_recipients(): void
    {
        Notification::fake();

        $announcement = $this->createAnnouncement();

        $students = User::factory()
            ->student()
            ->inProgress()
            ->count(3)
            ->create();

        foreach ($students as $student) {
            $delivery = $this->createDelivery($announcement, $student);

            $action = app(SendAnnouncementAction::class);

            $action((string) $delivery->id, 'database');
            $action((string) $delivery->id, 'mail');

            $delivery->refresh();

            $this->assertNotNull($delivery->database_sent_at);
            $this->assertNotNull($delivery->mail_sent_at);

            Notification::assertSentToTimes(
                $student,
                AdminAnnouncementNotification::class,
                2
            );
        }

        $announcement->refresh();

        $this->assertSame(3, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);
    }

    public function test_retry_sends_only_failed_channel_without_duplicates(): void
    {
        Notification::fake();

        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student, [
            'database_sent_at' => now(),
            'mail_sent_at' => null,
        ]);

        app(SendAnnouncementAction::class)(
            (string) $delivery->id,
            'mail'
        );

        Notification::assertSentToTimes(
            $student,
            AdminAnnouncementNotification::class,
            1
        );

        Notification::assertSentTo(
            $student,
            AdminAnnouncementNotification::class,
            fn ($notification, $channels): bool => $channels === ['mail']
        );

        $delivery->refresh();

        $this->assertNotNull($delivery->database_sent_at);
        $this->assertNotNull($delivery->mail_sent_at);

        $announcement->refresh();

        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);
    }

    public function test_running_action_twice_does_not_send_duplicate_notifications(): void
    {
        Notification::fake();

        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        $action = app(SendAnnouncementAction::class);

        $action((string) $delivery->id, 'database');
        $action((string) $delivery->id, 'database');

        $action((string) $delivery->id, 'mail');
        $action((string) $delivery->id, 'mail');

        Notification::assertSentToTimes(
            $student,
            AdminAnnouncementNotification::class,
            2
        );

        $announcement->refresh();

        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);
    }

    public function test_skipped_delivery_is_excluded_from_completed_count(): void
    {
        Notification::fake();

        $announcement = $this->createAnnouncement();

        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        $delivery->forceFill([
            'skipped_at' => now(),
        ])->save();

        $action = app(SendAnnouncementAction::class);

        $action((string) $delivery->id, 'database');
        $action((string) $delivery->id, 'mail');

        Notification::assertNothingSent();

        $announcement->refresh();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);
    }

    public function test_invalid_channel_throws_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        app(SendAnnouncementAction::class)(
            (string) $delivery->id,
            'invalid'
        );
    }
}
