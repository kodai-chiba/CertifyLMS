<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | 管理者ダッシュボード集計キャッシュ
    |--------------------------------------------------------------------------
    |
    | 全体 KPI と資格別修了率のキャッシュキーおよび有効期間を定義する。
    | キャッシュの有効期間（TTL）は秒単位で指定する。
    |
    */

    'admin_kpi_cache_key' => 'dashboard:admin:kpi',

    'admin_completion_rate_cache_key' => 'dashboard:admin:completion_rate',

    'admin_cache_ttl' => (int) env('DASHBOARD_ADMIN_CACHE_TTL', 300),

];
