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
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AnnouncementQueueIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => false,
            'queue.failed.driver' => 'database-uuids',
        ]);
    }

    private function createAnnouncement(): Announcement
    {
        $admin = User::factory()->admin()->create();

        return Announcement::create([
            'title' => 'キュー統合テスト',
            'body' => '非同期配信の検証用本文です。',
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
            'database_queued_at' => null,
            'mail_queued_at' => null,
            'database_sent_at' => null,
            'mail_sent_at' => null,
            'skipped_at' => null,
        ]);
    }

    private function runWorkerOnce(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'default',
            '--once' => true,
            '--tries' => 3,
            '--timeout' => 60,
            '--sleep' => 0,
        ])->assertExitCode(0);
    }

    public function test_dispatch_job_is_registered_in_database_queue(): void
    {
        $announcement = $this->createAnnouncement();

        Bus::dispatch(
            new DispatchAnnouncementJob($announcement->id)
        );

        $this->assertDatabaseCount('jobs', 1);

        $payload = json_decode(
            DB::table('jobs')->value('payload'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            DispatchAnnouncementJob::class,
            $payload['displayName']
        );

        $this->assertSame(3, $payload['maxTries']);

        $announcement->refresh();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_announcement_and_queue_registration_are_rolled_back_together(): void
    {
        $announcementId = null;
        $deliveryId = null;

        $this->assertSame(
            DB::connection(),
            Queue::connection('database')->getDatabase()
        );

        try {
            DB::transaction(function () use (
                &$announcementId,
                &$deliveryId,
            ): void {
                $announcement = $this->createAnnouncement();
                $student = User::factory()->student()->inProgress()->create();

                $delivery = $this->createDelivery(
                    $announcement,
                    $student,
                );

                $announcementId = $announcement->id;
                $deliveryId = $delivery->id;

                Bus::dispatch(
                    new DispatchAnnouncementJob($announcement->id)
                );

                $this->assertDatabaseCount('jobs', 1);

                throw new RuntimeException('ロールバック検証');
            });

            $this->fail('例外が発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'ロールバック検証',
                $exception->getMessage()
            );
        }

        $this->assertNotNull($announcementId);
        $this->assertNotNull($deliveryId);

        $this->assertDatabaseMissing('announcements', [
            'id' => $announcementId,
        ]);

        $this->assertDatabaseMissing('announcement_deliveries', [
            'id' => $deliveryId,
        ]);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_worker_dispatches_and_processes_delivery_jobs(): void
    {
        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery(
            $announcement,
            $student,
        );

        $mailChannel = Mockery::mock(MailChannel::class);

        $mailChannel->shouldReceive('send')
            ->once()
            ->andReturnNull();

        $this->app->instance(MailChannel::class, $mailChannel);

        Bus::dispatch(
            new DispatchAnnouncementJob($announcement->id)
        );

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('notifications', 0);

        // 一括配信Jobを実行する。
        $this->runWorkerOnce();

        $this->assertDatabaseCount('jobs', 2);

        $delivery->refresh();

        $this->assertNotNull($delivery->database_queued_at);
        $this->assertNotNull($delivery->mail_queued_at);
        $this->assertNull($delivery->database_sent_at);
        $this->assertNull($delivery->mail_sent_at);

        // database通知Jobを実行する。
        $this->runWorkerOnce();

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('notifications', 1);

        $delivery->refresh();
        $announcement->refresh();

        $this->assertNotNull($delivery->database_sent_at);
        $this->assertNull($delivery->mail_sent_at);
        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);

        // メール配信Jobを実行する。
        $this->runWorkerOnce();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 1);

        $delivery->refresh();
        $announcement->refresh();

        $this->assertNotNull($delivery->database_sent_at);
        $this->assertNotNull($delivery->mail_sent_at);
        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);
    }

    public function test_worker_retries_failed_mail_delivery(): void
    {
        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery(
            $announcement,
            $student,
        );

        $attempts = 0;

        $mailChannel = Mockery::mock(MailChannel::class);

        $mailChannel->shouldReceive('send')
            ->twice()
            ->andReturnUsing(function () use (&$attempts): void {
                $attempts++;

                if ($attempts === 1) {
                    throw new RuntimeException('一時的なメール配信エラー');
                }
            });

        $this->app->instance(MailChannel::class, $mailChannel);

        Bus::dispatch(
            new DispatchAnnouncementJob($announcement->id)
        );

        $this->runWorkerOnce();
        $this->runWorkerOnce();

        // メール配信の初回実行を失敗させる。
        $this->runWorkerOnce();

        $delivery->refresh();
        $announcement->refresh();

        $databaseSentAt = $delivery->database_sent_at;

        $this->assertNotNull($databaseSentAt);
        $this->assertNull($delivery->mail_sent_at);
        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 1);

        $queuedJob = DB::table('jobs')->first();

        $this->assertSame(1, (int) $queuedJob->attempts);

        // バックオフ期間中は再実行されない。
        $this->assertGreaterThan(
            now()->timestamp,
            (int) $queuedJob->available_at
        );

        $this->runWorkerOnce();

        $this->assertSame(1, $attempts);

        // バックオフ期間経過後に再実行する。
        $this->travel(11)->seconds();

        $this->runWorkerOnce();

        $delivery->refresh();
        $announcement->refresh();

        $this->assertSame(2, $attempts);
        $this->assertEquals(
            $databaseSentAt,
            $delivery->database_sent_at
        );

        $this->assertNotNull($delivery->mail_sent_at);
        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_failed_job_is_recorded_after_maximum_attempts_and_can_be_retried(): void
    {
        $announcement = $this->createAnnouncement();
        $student = User::factory()->student()->inProgress()->create();

        $delivery = $this->createDelivery(
            $announcement,
            $student,
        );

        $attempts = 0;

        $mailChannel = Mockery::mock(MailChannel::class);

        $mailChannel->shouldReceive('send')
            ->times(4)
            ->andReturnUsing(function () use (&$attempts): void {
                $attempts++;

                if ($attempts <= 3) {
                    throw new RuntimeException('継続的なメール配信エラー');
                }
            });

        $this->app->instance(MailChannel::class, $mailChannel);

        Bus::dispatch(
            new DispatchAnnouncementJob($announcement->id)
        );

        $this->runWorkerOnce();
        $this->runWorkerOnce();

        // メール配信の初回実行。
        $this->runWorkerOnce();

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);

        // 10秒のバックオフ経過後、2回目の実行。
        $this->travel(11)->seconds();

        $this->runWorkerOnce();

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);

        // 30秒のバックオフ経過後、3回目の実行。
        $this->travel(31)->seconds();

        $this->runWorkerOnce();

        $this->assertSame(3, $attempts);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertDatabaseCount('notifications', 1);

        $delivery->refresh();
        $announcement->refresh();

        $databaseSentAt = $delivery->database_sent_at;

        $this->assertNotNull($databaseSentAt);
        $this->assertNull($delivery->mail_sent_at);
        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);

        $failedJob = DB::table('failed_jobs')->first();

        $payload = json_decode(
            $failedJob->payload,
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            SendAnnouncementDeliveryJob::class,
            $payload['displayName']
        );

        $this->assertStringContainsString(
            '継続的なメール配信エラー',
            $failedJob->exception
        );

        // 失敗したJobを再投入する。
        $this->artisan('queue:retry', [
            'id' => [$failedJob->uuid],
        ])->assertExitCode(0);

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);

        // 再投入したメール配信Jobを実行する。
        $this->runWorkerOnce();

        $delivery->refresh();
        $announcement->refresh();

        $this->assertSame(4, $attempts);

        $this->assertEquals(
            $databaseSentAt,
            $delivery->database_sent_at
        );

        $this->assertNotNull($delivery->mail_sent_at);
        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 1);
    }
}
