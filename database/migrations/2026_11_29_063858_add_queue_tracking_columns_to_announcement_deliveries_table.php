<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('announcement_deliveries', function (Blueprint $table) {
            $table->timestamp('database_queued_at')->nullable();
            $table->timestamp('mail_queued_at')->nullable();
            $table->timestamp('skipped_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('announcement_deliveries', function (Blueprint $table) {
            $table->dropColumn([
                'database_queued_at',
                'mail_queued_at',
                'skipped_at',
            ]);
        });
    }
};
