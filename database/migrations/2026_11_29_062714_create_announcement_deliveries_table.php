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
        Schema::create('announcement_deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('database_sent_at')->nullable();
            $table->timestamp('mail_sent_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['announcement_id', 'user_id'],
                'announcement_deliveries_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('announcement_deliveries');
    }
};
