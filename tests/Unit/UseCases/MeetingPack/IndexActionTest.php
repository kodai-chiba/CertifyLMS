<?php

declare(strict_types=1);

namespace Tests\Unit\UseCases\MeetingPack;

use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\UseCases\MeetingPack\IndexAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 面談パック一覧画面に必要な購入数の集計処理を検証する。
 */
class IndexActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_payment_count_for_each_meeting_pack(): void
    {
        // Arrange
        $firstPack = MeetingPack::factory()->create();
        $secondPack = MeetingPack::factory()->create();
        $user = User::factory()->create();

        Payment::factory()->count(3)->create([
            'meeting_pack_id' => $firstPack->id,
            'user_id' => $user->id,
        ]);

        Payment::factory()->count(2)->create([
            'meeting_pack_id' => $secondPack->id,
            'user_id' => $user->id,
        ]);

        // Act
        $results = app(IndexAction::class)()
            ->getCollection()
            ->keyBy('id');

        // Assert
        $this->assertSame(3, (int) $results->get($firstPack->id)->payments_count);
        $this->assertSame(2, (int) $results->get($secondPack->id)->payments_count);
    }

    public function test_returns_zero_payment_count_when_no_payments_exist(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();

        // Act
        $results = app(IndexAction::class)()
            ->getCollection()
            ->keyBy('id');

        // Assert
        $this->assertNotNull($results->get($pack->id)->payments_count);
        $this->assertSame(0, (int) $results->get($pack->id)->payments_count);
    }

    public function test_counts_payments_regardless_of_payment_status(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();
        $user = User::factory()->create();

        $attributes = [
            'meeting_pack_id' => $pack->id,
            'user_id' => $user->id,
        ];

        Payment::factory()->create($attributes);
        Payment::factory()->paid()->create($attributes);
        Payment::factory()->failed()->create($attributes);
        Payment::factory()->expired()->create($attributes);
        Payment::factory()->refunded()->create($attributes);

        // Act
        $results = app(IndexAction::class)()
            ->getCollection()
            ->keyBy('id');

        // Assert
        $this->assertSame(5, (int) $results->get($pack->id)->payments_count);
    }

    public function test_counts_all_payments_even_when_more_than_twenty_exist(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();
        $user = User::factory()->create();

        Payment::factory()->count(25)->create([
            'meeting_pack_id' => $pack->id,
            'user_id' => $user->id,
        ]);

        // Act
        $results = app(IndexAction::class)()
            ->getCollection()
            ->keyBy('id');

        // Assert
        $this->assertSame(25, (int) $results->get($pack->id)->payments_count);
    }
}
