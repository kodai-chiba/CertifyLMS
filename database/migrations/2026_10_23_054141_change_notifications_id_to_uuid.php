<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE notifications MODIFY COLUMN id CHAR(36) NOT NULL'
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // 初期マイグレーションで通知IDはUUID（CHAR(36)）として定義されている。
        // 既存の通知データを保持するため、ロールバック時もCHAR(36)を維持する。
    }
};
