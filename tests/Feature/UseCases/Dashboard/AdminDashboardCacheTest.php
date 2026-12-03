<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Enums\EnrollmentStatus;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\Services\EnrollmentStatusChangeService;
use App\UseCases\Dashboard\FetchAdminDashboardAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 管理者ダッシュボード集計のキャッシュ挙動を検証する Feature テスト。
 * 全体 KPI と資格別修了率の 2 キーそれぞれについて、連続表示で集計が Cache::remember から
 * 再利用されること(重い集計を再実行しない)と、初回登録・合格・不合格・退会時に
 * 両キーが無効化され最新値に更新されること(片方の forget 漏れも検出する)を網羅する。
 *
 * 学習再開・受講解除時は即時無効化せず、TTL 経過後に最新値へ更新されることを検証する。
 *
 * TTL の設定値、実際の業務操作による無効化、およびトランザクションの
 * コミット・ロールバック時のキャッシュ挙動も検証する。
 */
class AdminDashboardCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_kpi_is_served_from_cache_on_second_fetch(): void
    {
        // Arrange: admin + 受講中 2 件、キャッシュは空の状態から始める
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        Enrollment::factory()->for($cert)->learning()->count(2)->create();
        Cache::flush();

        // Act: 1 回目で集計してキャッシュ → 無効化経路を通さず DB を直接増やす → クエリ計測しつつ 2 回目
        $first = app(FetchAdminDashboardAction::class)($admin);
        Enrollment::factory()->for($cert)->learning()->count(3)->create();

        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });
        $second = app(FetchAdminDashboardAction::class)($admin);

        // Assert: 2 回目はキャッシュヒットで重い集計クエリが 1 本も走らず、値も 1 回目のまま(直接 INSERT は反映されない)
        $this->assertSame(2, $first->kpi['learning_count']);
        $this->assertSame(
            2,
            $second->kpi['learning_count'],
            'TTL 内で無効化イベントが無ければ集計はキャッシュから返るはず(直接 INSERT は反映されない)',
        );
        $this->assertSame(
            0,
            $queryCount,
            'キャッシュヒット時は重い集計クエリが 1 本も発行されないはず',
        );
        $this->assertTrue(
            Cache::has(config('dashboard.admin_kpi_cache_key')),
            '管理者 KPI 集計がキャッシュキーに保存されているはず',
        );
    }

    public function test_completion_rate_is_served_from_cache_on_second_fetch(): void
    {
        // Arrange: admin + 受講中 2 件(修了率 0 %)、キャッシュは空の状態から始める
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        Enrollment::factory()->for($cert)->learning()->count(2)->create();
        Cache::flush();

        // Act: 1 回目で集計してキャッシュ → 無効化経路を通さず合格者を直接増やす → クエリ計測しつつ 2 回目
        $first = app(FetchAdminDashboardAction::class)($admin);
        Enrollment::factory()->for($cert)->passed()->create();

        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });
        $second = app(FetchAdminDashboardAction::class)($admin);

        // Assert: 2 回目はキャッシュヒットで集計クエリが走らず、修了率も 1 回目のまま(直接 INSERT は反映されない)
        $firstRate = $first->completionRateByCertification->firstWhere('certification_id', $cert->id)['completion_rate'];
        $secondRate = $second->completionRateByCertification->firstWhere('certification_id', $cert->id)['completion_rate'];

        $this->assertSame(0.0, $firstRate);
        $this->assertSame(
            0.0,
            $secondRate,
            'TTL 内で無効化イベントが無ければ修了率はキャッシュから返るはず(直接 INSERT は反映されない)',
        );
        $this->assertSame(
            0,
            $queryCount,
            'キャッシュヒット時は重い集計クエリが 1 本も発行されないはず',
        );
        $this->assertTrue(
            Cache::has(config('dashboard.admin_completion_rate_cache_key')),
            '資格別修了率の集計がキャッシュキーに保存されているはず',
        );
    }

    public function test_admin_kpi_cache_is_invalidated_on_enrollment_status_change(): void
    {
        // Arrange: admin + 受講中 2 件を 1 度集計してキャッシュさせる
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $enrollments = Enrollment::factory()->for($cert)->learning()->count(2)->create();
        Cache::flush();
        app(FetchAdminDashboardAction::class)($admin);

        // Act: 1 件を合格に遷移(状態遷移チョークポイント経由でキャッシュが無効化される)
        $target = $enrollments->first();
        $target->update(['status' => EnrollmentStatus::Passed]);
        app(EnrollmentStatusChangeService::class)->recordStatusChange(
            $target,
            EnrollmentStatus::Learning,
            EnrollmentStatus::Passed,
            $admin,
        );
        $after = app(FetchAdminDashboardAction::class)($admin);

        // Assert: KPI キャッシュが無効化され、最新の集計(learning 1 / passed 1)が返る
        $this->assertSame(
            1,
            $after->kpi['learning_count'],
            '状態遷移後は KPI キャッシュが無効化され、最新の受講中件数が返るはず',
        );
        $this->assertSame(1, $after->kpi['passed_count']);
    }

    public function test_completion_rate_cache_is_invalidated_on_enrollment_status_change(): void
    {
        // Arrange: admin + 受講中 2 件(修了率 0 %)を 1 度集計してキャッシュさせる
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $enrollments = Enrollment::factory()->for($cert)->learning()->count(2)->create();
        Cache::flush();
        app(FetchAdminDashboardAction::class)($admin);

        // Act: 1 件を合格に遷移(状態遷移チョークポイント経由でキャッシュが無効化される)
        $target = $enrollments->first();
        $target->update(['status' => EnrollmentStatus::Passed]);
        app(EnrollmentStatusChangeService::class)->recordStatusChange(
            $target,
            EnrollmentStatus::Learning,
            EnrollmentStatus::Passed,
            $admin,
        );
        $after = app(FetchAdminDashboardAction::class)($admin);

        // Assert: 修了率キャッシュも無効化され、最新の修了率(合格 1 / 全 2 = 0.5)が返る
        $afterRate = $after->completionRateByCertification->firstWhere('certification_id', $cert->id)['completion_rate'];
        $this->assertSame(
            0.5,
            $afterRate,
            '状態遷移後は修了率キャッシュも無効化され、最新の修了率(1/2)が返るはず',
        );
    }

    public function test_both_caches_expire_after_configured_ttl(): void
    {
        config(['dashboard.admin_cache_ttl' => 60]);

        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        Enrollment::factory()->for($cert)->learning()->create();

        $this->warmDashboardCaches($admin);

        // 無効化経路を通さず DB を直接変更する
        Enrollment::factory()->for($cert)->passed()->create();

        try {
            // TTL 経過前は両キャッシュが維持される
            $this->travel(59)->seconds();

            $this->assertDashboardCachesExist();

            $before = app(FetchAdminDashboardAction::class)($admin);

            $this->assertSame(0, $before->kpi['passed_count']);
            $this->assertSame(
                0.0,
                $before->completionRateByCertification
                    ->firstWhere('certification_id', $cert->id)['completion_rate'],
            );

            // TTL 経過後は両キャッシュが失効する
            $this->travel(2)->seconds();

            $this->assertDashboardCachesMissing();

            $after = app(FetchAdminDashboardAction::class)($admin);

            $this->assertSame(1, $after->kpi['learning_count']);
            $this->assertSame(1, $after->kpi['passed_count']);
            $this->assertSame(
                0.5,
                $after->completionRateByCertification
                    ->firstWhere('certification_id', $cert->id)['completion_rate'],
            );

            $this->assertDashboardCachesExist();
        } finally {
            $this->travelBack();
        }
    }

    public function test_both_caches_are_invalidated_on_enrollment_registration(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $this->warmDashboardCaches($admin);

        $this->actingAs($student)->post(route('enrollments.store'), [
            'certification_id' => $cert->id,
            'exam_date' => now()->addMonth()->toDateString(),
        ])->assertRedirect();

        $this->assertDashboardCachesMissing();

        $after = app(FetchAdminDashboardAction::class)($admin);

        $this->assertSame(1, $after->kpi['learning_count']);
        $this->assertSame(1, $after->kpi['total']);
        $this->assertSame(
            0.0,
            $after->completionRateByCertification
                ->firstWhere('certification_id', $cert->id)['completion_rate'],
        );
    }

    public function test_both_caches_are_invalidated_on_receiving_certificate(): void
    {
        Storage::fake('private');

        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $enrollment = Enrollment::factory()
            ->for($student)
            ->for($cert)
            ->learning()
            ->create();

        $exam = MockExam::factory()
            ->for($cert)
            ->create(['is_published' => true]);

        MockExamSession::factory()
            ->for($enrollment)
            ->for($exam)
            ->create(['pass' => true]);

        $this->warmDashboardCaches($admin);

        $this->actingAs($student)->post(
            route('enrollments.receiveCertificate', $enrollment),
        )->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertSame(EnrollmentStatus::Passed, $enrollment->fresh()->status);
        $this->assertDashboardCachesMissing();

        $after = app(FetchAdminDashboardAction::class)($admin);

        $this->assertSame(0, $after->kpi['learning_count']);
        $this->assertSame(1, $after->kpi['passed_count']);
        $this->assertSame(
            1.0,
            $after->completionRateByCertification
                ->firstWhere('certification_id', $cert->id)['completion_rate'],
        );
    }

    public function test_both_caches_are_invalidated_on_admin_failure_operation(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $enrollment = Enrollment::factory()
            ->for($cert)
            ->learning()
            ->create();

        $this->warmDashboardCaches($admin);

        $this->actingAs($admin)->post(
            route('admin.enrollments.fail', $enrollment),
            ['reason' => '本人辞退'],
        )->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertSame(EnrollmentStatus::Failed, $enrollment->fresh()->status);
        $this->assertDashboardCachesMissing();

        $after = app(FetchAdminDashboardAction::class)($admin);

        $this->assertSame(0, $after->kpi['learning_count']);
        $this->assertSame(1, $after->kpi['failed_count']);
        $this->assertSame(
            0.0,
            $after->completionRateByCertification
                ->firstWhere('certification_id', $cert->id)['completion_rate'],
        );
    }

    public function test_both_caches_are_preserved_until_ttl_expires_on_enrollment_resume(): void
    {
        config(['dashboard.admin_cache_ttl' => 300]);

        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $enrollment = Enrollment::factory()
            ->for($student)
            ->for($cert)
            ->failed()
            ->create();

        $this->freezeTime();

        try {
            $this->warmDashboardCaches($admin);

            $this->actingAs($student)->post(
                route('enrollments.resume', $enrollment),
            )->assertRedirect();

            $this->assertSame(EnrollmentStatus::Learning, $enrollment->fresh()->status);

            // 学習再開直後も両キャッシュを維持する
            $this->assertDashboardCachesExist();

            $immediate = app(FetchAdminDashboardAction::class)($admin);

            $this->assertSame(0, $immediate->kpi['learning_count']);
            $this->assertSame(1, $immediate->kpi['failed_count']);
            $this->assertSame(1, $immediate->kpi['total']);
            $this->assertSame(
                0.0,
                $immediate->completionRateByCertification
                    ->firstWhere('certification_id', $cert->id)['completion_rate'],
            );

            // TTL 経過前は旧集計値を維持する
            $this->travel(299)->seconds();

            $this->assertDashboardCachesExist();

            $before = app(FetchAdminDashboardAction::class)($admin);

            $this->assertSame(0, $before->kpi['learning_count']);
            $this->assertSame(1, $before->kpi['failed_count']);
            $this->assertSame(1, $before->kpi['total']);
            $this->assertSame(
                0.0,
                $before->completionRateByCertification
                    ->firstWhere('certification_id', $cert->id)['completion_rate'],
            );

            // TTL 経過後は両キャッシュが失効し、最新の集計値へ更新される
            $this->travel(2)->seconds();

            $this->assertDashboardCachesMissing();

            $after = app(FetchAdminDashboardAction::class)($admin);

            $this->assertSame(1, $after->kpi['learning_count']);
            $this->assertSame(0, $after->kpi['failed_count']);
            $this->assertSame(1, $after->kpi['total']);
            $this->assertSame(
                0.0,
                $after->completionRateByCertification
                    ->firstWhere('certification_id', $cert->id)['completion_rate'],
            );

            $this->assertDashboardCachesExist();
        } finally {
            $this->travelBack();
        }
    }

    public function test_both_caches_are_invalidated_on_automatic_failure(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $expired = Enrollment::factory()
            ->for($cert)
            ->learning()
            ->create(['exam_date' => now()->subDay()->toDateString()]);

        $future = Enrollment::factory()
            ->for($cert)
            ->learning()
            ->create(['exam_date' => now()->addDay()->toDateString()]);

        $this->warmDashboardCaches($admin);

        $this->artisan('enrollments:fail-expired')->assertExitCode(0);

        $this->assertSame(EnrollmentStatus::Failed, $expired->fresh()->status);
        $this->assertSame(EnrollmentStatus::Learning, $future->fresh()->status);
        $this->assertDashboardCachesMissing();

        $after = app(FetchAdminDashboardAction::class)($admin);

        $this->assertSame(1, $after->kpi['learning_count']);
        $this->assertSame(1, $after->kpi['failed_count']);
        $this->assertSame(
            0.0,
            $after->completionRateByCertification
                ->firstWhere('certification_id', $cert->id)['completion_rate'],
        );
    }

    public function test_both_caches_are_preserved_until_ttl_expires_on_enrollment_destroy(): void
    {
        config(['dashboard.admin_cache_ttl' => 300]);

        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $enrollment = Enrollment::factory()
            ->for($student)
            ->for($cert)
            ->learning()
            ->create();

        Enrollment::factory()->for($cert)->passed()->create();

        $this->freezeTime();

        try {
            $this->warmDashboardCaches($admin);

            $this->actingAs($student)->delete(
                route('enrollments.destroy', $enrollment),
            )->assertRedirect(route('enrollments.index'));

            $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);

            // 受講解除直後も両キャッシュを維持する
            $this->assertDashboardCachesExist();

            $immediate = app(FetchAdminDashboardAction::class)($admin);

            $this->assertSame(1, $immediate->kpi['learning_count']);
            $this->assertSame(1, $immediate->kpi['passed_count']);
            $this->assertSame(2, $immediate->kpi['total']);
            $this->assertSame(
                0.5,
                $immediate->completionRateByCertification
                    ->firstWhere('certification_id', $cert->id)['completion_rate'],
            );

            // TTL 経過前は旧集計値を維持する
            $this->travel(299)->seconds();

            $this->assertDashboardCachesExist();

            $before = app(FetchAdminDashboardAction::class)($admin);

            $this->assertSame(1, $before->kpi['learning_count']);
            $this->assertSame(1, $before->kpi['passed_count']);
            $this->assertSame(2, $before->kpi['total']);
            $this->assertSame(
                0.5,
                $before->completionRateByCertification
                    ->firstWhere('certification_id', $cert->id)['completion_rate'],
            );

            // TTL 経過後は両キャッシュが失効し、最新の集計値へ更新される
            $this->travel(2)->seconds();

            $this->assertDashboardCachesMissing();

            $after = app(FetchAdminDashboardAction::class)($admin);

            $this->assertSame(0, $after->kpi['learning_count']);
            $this->assertSame(1, $after->kpi['passed_count']);
            $this->assertSame(1, $after->kpi['total']);
            $this->assertSame(
                1.0,
                $after->completionRateByCertification
                    ->firstWhere('certification_id', $cert->id)['completion_rate'],
            );

            $this->assertDashboardCachesExist();
        } finally {
            $this->travelBack();
        }
    }

    public function test_both_caches_are_invalidated_on_user_withdrawal(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        Enrollment::factory()
            ->for($student)
            ->for($cert)
            ->learning()
            ->create();

        $this->warmDashboardCaches($admin);

        $this->actingAs($admin)->post(
            route('admin.users.withdraw', $student),
        )->assertRedirect(route('admin.users.index'));

        $this->assertSoftDeleted($student);
        $this->assertSame(
            UserStatus::Withdrawn,
            User::withTrashed()->findOrFail($student->id)->status,
        );

        // 退会時は既存の集計仕様を変更せず、両キャッシュの無効化を検証する
        $this->assertDashboardCachesMissing();

        app(FetchAdminDashboardAction::class)($admin);

        $this->assertDashboardCachesExist();
    }

    public function test_both_caches_are_invalidated_only_after_transaction_commit(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $enrollment = Enrollment::factory()
            ->for($cert)
            ->learning()
            ->create();

        $this->warmDashboardCaches($admin);

        // 管理者ダッシュボード以外のキャッシュには影響しないことも検証する
        Cache::put('test:unrelated-cache', 'keep', 600);

        DB::transaction(function () use ($admin, $enrollment): void {
            $enrollment->update(['status' => EnrollmentStatus::Passed]);

            app(EnrollmentStatusChangeService::class)->recordStatusChange(
                $enrollment,
                EnrollmentStatus::Learning,
                EnrollmentStatus::Passed,
                $admin,
            );

            // コミット前は既存キャッシュを維持する
            $this->assertDashboardCachesExist();

            $before = app(FetchAdminDashboardAction::class)($admin);

            $this->assertSame(1, $before->kpi['learning_count']);
            $this->assertSame(0, $before->kpi['passed_count']);
        });

        // コミット成功後に両キャッシュが無効化される
        $this->assertDashboardCachesMissing();
        $this->assertSame('keep', Cache::get('test:unrelated-cache'));

        $after = app(FetchAdminDashboardAction::class)($admin);

        $this->assertSame(0, $after->kpi['learning_count']);
        $this->assertSame(1, $after->kpi['passed_count']);
        $this->assertSame(
            1.0,
            $after->completionRateByCertification
                ->firstWhere('certification_id', $cert->id)['completion_rate'],
        );
    }

    public function test_both_caches_are_preserved_on_transaction_rollback(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $enrollment = Enrollment::factory()
            ->for($cert)
            ->learning()
            ->create();

        $this->warmDashboardCaches($admin);

        $beforeKpi = Cache::get(config('dashboard.admin_kpi_cache_key'));
        $beforeCompletionRate = Cache::get(config('dashboard.admin_completion_rate_cache_key'));

        DB::beginTransaction();

        try {
            $enrollment->update(['status' => EnrollmentStatus::Passed]);

            app(EnrollmentStatusChangeService::class)->recordStatusChange(
                $enrollment,
                EnrollmentStatus::Learning,
                EnrollmentStatus::Passed,
                $admin,
            );

            $this->assertDashboardCachesExist();
        } finally {
            DB::rollBack();
        }

        // ロールバック後も両キャッシュと元の集計値が維持される
        $this->assertDashboardCachesExist();

        $this->assertSame(
            $beforeKpi,
            Cache::get(config('dashboard.admin_kpi_cache_key')),
        );
        $this->assertEquals(
            $beforeCompletionRate,
            Cache::get(config('dashboard.admin_completion_rate_cache_key')),
        );

        $this->assertSame(EnrollmentStatus::Learning, $enrollment->fresh()->status);

        $this->assertDatabaseMissing('enrollment_status_logs', [
            'enrollment_id' => $enrollment->id,
            'from_status' => EnrollmentStatus::Learning->value,
            'to_status' => EnrollmentStatus::Passed->value,
        ]);

        // ロールバックした処理の afterCommit が後続トランザクションで実行されないことを検証する
        DB::transaction(function (): void {
            $this->assertDashboardCachesExist();
        });

        $this->assertDashboardCachesExist();

        $after = app(FetchAdminDashboardAction::class)($admin);

        $this->assertSame(1, $after->kpi['learning_count']);
        $this->assertSame(0, $after->kpi['passed_count']);
        $this->assertSame(
            0.0,
            $after->completionRateByCertification
                ->firstWhere('certification_id', $cert->id)['completion_rate'],
        );
    }

    private function warmDashboardCaches(User $admin): void
    {
        Cache::forget(config('dashboard.admin_kpi_cache_key'));
        Cache::forget(config('dashboard.admin_completion_rate_cache_key'));

        app(FetchAdminDashboardAction::class)($admin);

        $this->assertDashboardCachesExist();
    }

    private function assertDashboardCachesExist(): void
    {
        $this->assertTrue(
            Cache::has(config('dashboard.admin_kpi_cache_key')),
            '管理者 KPI 集計キャッシュが存在するはず',
        );

        $this->assertTrue(
            Cache::has(config('dashboard.admin_completion_rate_cache_key')),
            '資格別修了率キャッシュが存在するはず',
        );
    }

    private function assertDashboardCachesMissing(): void
    {
        $this->assertFalse(
            Cache::has(config('dashboard.admin_kpi_cache_key')),
            '管理者 KPI 集計キャッシュが無効化されているはず',
        );

        $this->assertFalse(
            Cache::has(config('dashboard.admin_completion_rate_cache_key')),
            '資格別修了率キャッシュが無効化されているはず',
        );
    }
}
