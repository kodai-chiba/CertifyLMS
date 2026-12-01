<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 管理者ダッシュボード集計キャッシュの無効化を担う Service。
 *
 * トランザクション内ではコミット成功後に無効化し、
 * ロールバック時には既存のキャッシュを維持する。
 */
final class AdminDashboardCacheService
{
    /**
     * 全体 KPI と資格別修了率のキャッシュを無効化する。
     */
    public function invalidate(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->forget());

            return;
        }

        $this->forget();
    }

    /**
     * 管理者ダッシュボードの集計キャッシュのみを削除する。
     */
    private function forget(): void
    {
        Cache::forget(config('dashboard.admin_kpi_cache_key'));
        Cache::forget(config('dashboard.admin_completion_rate_cache_key'));
    }
}
