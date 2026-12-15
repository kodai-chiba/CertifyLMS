<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // 通常の決済失敗とCheckout Sessionの期限切れを区別する。
            $table->timestamp('expired_at')->nullable()->after('paid_at');
        });

        // 旧キャンセル状態を決済失敗状態へ移行する。
        DB::table('payments')
            ->where('status', 'canceled')
            ->update([
                'status' => 'failed',
                'expired_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)'),
            ]);
    }

    public function down(): void
    {
        // 期限切れの購入記録を旧キャンセル状態へ戻す。
        DB::table('payments')
            ->where('status', 'failed')
            ->whereNotNull('expired_at')
            ->update([
                'status' => 'canceled',
            ]);

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('expired_at');
        });
    }
};
