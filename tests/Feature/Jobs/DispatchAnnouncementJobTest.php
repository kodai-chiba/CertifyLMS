<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\AnnouncementTargetType;
use App\Jobs\DispatchAnnouncementJob;
use App\Jobs\SendAnnouncementDeliveryJob;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class DispatchAnnouncementJobTest extends TestCase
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

    /**
     * @param array<string, mixed> $overrides
     */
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
            'database_queued_at' => null,
            'mail_queued_at' => null,
            'skipped_at' => null,
        ], $overrides));
    }

    public function test_dispatches_database_and_mail_jobs_for_each_recipient(): void
    {
        Bus::fake();

        $announcement = $this->createAnnouncement();

        $students = User::factory()
            ->student()
            ->inProgress()
            ->count(3)
            ->create();

        $deliveries = $students->map(
            fn (User $student): AnnouncementDelivery => $this->createDelivery(
                $announcement,
                $student,
            )
        );

        $job = new DispatchAnnouncementJob($announcement->id);
        $job->handle();

        Bus::assertDispatchedTimes(
            SendAnnouncementDeliveryJob::class,
            6
        );

        foreach ($deliveries as $delivery) {
            foreach (['database', 'mail'] as $channel) {
                Bus::assertDispatched(
                    SendAnnouncementDeliveryJob::class,
                    fn (SendAnnouncementDeliveryJob $job): bool => $job->deliveryId === $delivery->id
                        && $job->channel === $channel
                );
            }
        }

        $announcement->refresh();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);
    }

    public function test_records_queue_timestamps_without_marking_notifications_as_sent(): void
    {
        Bus::fake();

        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        $job = new DispatchAnnouncementJob($announcement->id);
        $job->handle();

        $delivery->refresh();

        $this->assertNotNull($delivery->database_queued_at);
        $this->assertNotNull($delivery->mail_queued_at);
        $this->assertNull($delivery->database_sent_at);
        $this->assertNull($delivery->mail_sent_at);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_running_job_twice_does_not_dispatch_duplicate_jobs(): void
    {
        Bus::fake();

        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        $job = new DispatchAnnouncementJob($announcement->id);

        $job->handle();

        $delivery->refresh();

        $databaseQueuedAt = $delivery->database_queued_at;
        $mailQueuedAt = $delivery->mail_queued_at;

        $this->travel(1)->minutes();

        $job->handle();

        Bus::assertDispatchedTimes(
            SendAnnouncementDeliveryJob::class,
            2
        );

        $delivery->refresh();

        $this->assertEquals(
            $databaseQueuedAt,
            $delivery->database_queued_at
        );

        $this->assertEquals(
            $mailQueuedAt,
            $delivery->mail_queued_at
        );
    }

    public function test_skipped_recipients_are_not_dispatched(): void
    {
        Bus::fake();

        $announcement = $this->createAnnouncement();

        $targetStudent = User::factory()->student()->inProgress()->create();
        $skippedStudent = User::factory()->student()->inProgress()->create();

        $targetDelivery = $this->createDelivery(
            $announcement,
            $targetStudent,
        );

        $skippedDelivery = $this->createDelivery(
            $announcement,
            $skippedStudent,
            [
                'skipped_at' => now(),
            ],
        );

        $job = new DispatchAnnouncementJob($announcement->id);
        $job->handle();

        Bus::assertDispatchedTimes(
            SendAnnouncementDeliveryJob::class,
            2
        );

        Bus::assertNotDispatched(
            SendAnnouncementDeliveryJob::class,
            fn (SendAnnouncementDeliveryJob $job): bool => $job->deliveryId === $skippedDelivery->id
        );

        $targetDelivery->refresh();
        $skippedDelivery->refresh();

        $this->assertNotNull($targetDelivery->database_queued_at);
        $this->assertNotNull($targetDelivery->mail_queued_at);

        $this->assertNull($skippedDelivery->database_queued_at);
        $this->assertNull($skippedDelivery->mail_queued_at);
    }

    public function test_zero_delivery_recipients_are_marked_as_completed(): void
    {
        Bus::fake();

        $announcement = $this->createAnnouncement();

        $job = new DispatchAnnouncementJob($announcement->id);
        $job->handle();

        Bus::assertNotDispatched(
            SendAnnouncementDeliveryJob::class
        );

        $announcement->refresh();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);

        $this->assertDatabaseCount('announcement_deliveries', 0);
    }

    public function test_nonexistent_announcement_does_not_dispatch_jobs(): void
    {
        Bus::fake();

        $job = new DispatchAnnouncementJob(
            (string) Str::ulid()
        );

        $job->handle();

        Bus::assertNothingDispatched();

        $this->assertDatabaseCount('announcement_deliveries', 0);
    }

    public function test_queue_failure_preserves_successful_queue_history_and_allows_retry(): void
    {
        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery($announcement, $student);

        Bus::shouldReceive('dispatch')
            ->once()
            ->withArgs(
                fn (SendAnnouncementDeliveryJob $job): bool => $job->deliveryId === $delivery->id
                    && $job->channel === 'database'
            )
            ->andReturnNull();

        Bus::shouldReceive('dispatch')
            ->once()
            ->withArgs(
                fn (SendAnnouncementDeliveryJob $job): bool => $job->deliveryId === $delivery->id
                    && $job->channel === 'mail'
            )
            ->andThrow(new RuntimeException('キュー投入エラー'));

        $job = new DispatchAnnouncementJob($announcement->id);

        try {
            $job->handle();

            $this->fail('キュー投入エラーが発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'キュー投入エラー',
                $exception->getMessage()
            );
        }

        $delivery->refresh();

        $this->assertNotNull($delivery->database_queued_at);
        $this->assertNull($delivery->mail_queued_at);
        $this->assertNull($delivery->database_sent_at);
        $this->assertNull($delivery->mail_sent_at);

        $databaseQueuedAt = $delivery->database_queued_at;

        Bus::fake();

        $job->handle();

        Bus::assertDispatchedTimes(
            SendAnnouncementDeliveryJob::class,
            1
        );

        Bus::assertDispatched(
            SendAnnouncementDeliveryJob::class,
            fn (SendAnnouncementDeliveryJob $job): bool => $job->deliveryId === $delivery->id
                && $job->channel === 'mail'
        );

        $delivery->refresh();

        $this->assertEquals(
            $databaseQueuedAt,
            $delivery->database_queued_at
        );

        $this->assertNotNull($delivery->mail_queued_at);
    }
}
