<?php

declare(strict_types=1);

namespace Tests\Unit\UseCases\MeetingPack;

use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\UseCases\MeetingPack\ShowAction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 面談パック詳細画面に必要な購入履歴と関連情報の取得処理を検証する。
 */
class ShowActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_empty_payments_collection_when_no_payments_exist(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();

        // Act
        $result = app(ShowAction::class)($pack);

        // Assert
        $this->assertTrue($result->is($pack));
        $this->assertTrue($result->relationLoaded('payments'));
        $this->assertInstanceOf(Collection::class, $result->payments);
        $this->assertTrue($result->payments->isEmpty());
    }

    public function test_loads_only_payments_belonging_to_requested_meeting_pack(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();
        $otherPack = MeetingPack::factory()->create();
        $user = User::factory()->create();

        $payment = Payment::factory()->create([
            'meeting_pack_id' => $pack->id,
            'user_id' => $user->id,
        ]);

        $otherPayment = Payment::factory()->create([
            'meeting_pack_id' => $otherPack->id,
            'user_id' => $user->id,
        ]);

        // Act
        $result = app(ShowAction::class)($pack);

        // Assert
        $this->assertCount(1, $result->payments);
        $this->assertTrue($result->payments->contains($payment));
        $this->assertFalse($result->payments->contains($otherPayment));
    }

    public function test_loads_payments_in_descending_created_at_order(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();
        $user = User::factory()->create();

        $oldest = Payment::factory()->create([
            'meeting_pack_id' => $pack->id,
            'user_id' => $user->id,
            'created_at' => now()->subDays(3),
        ]);

        $newest = Payment::factory()->create([
            'meeting_pack_id' => $pack->id,
            'user_id' => $user->id,
            'created_at' => now()->subDay(),
        ]);

        $middle = Payment::factory()->create([
            'meeting_pack_id' => $pack->id,
            'user_id' => $user->id,
            'created_at' => now()->subDays(2),
        ]);

        // Act
        $result = app(ShowAction::class)($pack);

        // Assert
        $this->assertSame(
            [$newest->id, $middle->id, $oldest->id],
            $result->payments->modelKeys()
        );
    }

    public function test_loads_payments_in_descending_id_order_when_created_at_is_identical(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();
        $user = User::factory()->create();
        $createdAt = now()->startOfSecond();

        $payments = Payment::factory()->count(3)->create([
            'meeting_pack_id' => $pack->id,
            'user_id' => $user->id,
            'created_at' => $createdAt,
        ]);

        $expectedIds = $payments->pluck('id')
            ->sortDesc()
            ->values()
            ->all();

        // Act
        $result = app(ShowAction::class)($pack);

        // Assert
        $this->assertSame(
            $expectedIds,
            $result->payments->modelKeys()
        );
    }

    public function test_loads_only_latest_twenty_payments(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();
        $user = User::factory()->create();
        $createdAt = now()->startOfSecond();
        $expectedIds = [];

        for ($i = 0; $i < 25; $i++) {
            $payment = Payment::factory()->create([
                'meeting_pack_id' => $pack->id,
                'user_id' => $user->id,
                'created_at' => $createdAt->copy()->subMinutes($i),
            ]);

            if ($i < 20) {
                $expectedIds[] = $payment->id;
            }
        }

        // Act
        $result = app(ShowAction::class)($pack);

        // Assert
        $this->assertCount(20, $result->payments);
        $this->assertSame(
            $expectedIds,
            $result->payments->modelKeys()
        );
        $this->assertSame(25, $pack->payments()->count());
    }

    public function test_loads_payments_regardless_of_payment_status(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();
        $user = User::factory()->create();

        $attributes = [
            'meeting_pack_id' => $pack->id,
            'user_id' => $user->id,
        ];

        $pending = Payment::factory()->create($attributes);
        $succeeded = Payment::factory()->paid()->create($attributes);
        $failed = Payment::factory()->failed()->create($attributes);
        $expired = Payment::factory()->expired()->create($attributes);
        $refunded = Payment::factory()->refunded()->create($attributes);

        // Act
        $result = app(ShowAction::class)($pack);

        // Assert
        $this->assertCount(5, $result->payments);

        $this->assertSame(
            PaymentStatus::Pending,
            $result->payments->find($pending->id)->status
        );

        $this->assertSame(
            PaymentStatus::Succeeded,
            $result->payments->find($succeeded->id)->status
        );

        $this->assertSame(
            PaymentStatus::Fail,
            $result->payments->find($failed->id)->status
        );

        $this->assertNull(
            $result->payments->find($failed->id)->expired_at
        );

        $this->assertSame(
            PaymentStatus::Fail,
            $result->payments->find($expired->id)->status
        );

        $this->assertNotNull(
            $result->payments->find($expired->id)->expired_at
        );

        $this->assertSame(
            PaymentStatus::Refunded,
            $result->payments->find($refunded->id)->status
        );
    }

    public function test_eager_loads_users_for_all_payments(): void
    {
        // Arrange
        $pack = MeetingPack::factory()->create();
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();

        $firstPayment = Payment::factory()->create([
            'meeting_pack_id' => $pack->id,
            'user_id' => $firstUser->id,
        ]);

        $secondPayment = Payment::factory()->create([
            'meeting_pack_id' => $pack->id,
            'user_id' => $secondUser->id,
        ]);

        // Act
        $result = app(ShowAction::class)($pack);

        // Assert
        $this->assertCount(2, $result->payments);

        foreach ($result->payments as $payment) {
            $this->assertTrue($payment->relationLoaded('user'));
        }

        $this->assertTrue(
            $result->payments->find($firstPayment->id)->user->is($firstUser)
        );

        $this->assertTrue(
            $result->payments->find($secondPayment->id)->user->is($secondUser)
        );
    }

    public function test_eager_loads_creator_and_updater(): void
    {
        // Arrange
        $creator = User::factory()->admin()->create();
        $updater = User::factory()->admin()->create();

        $pack = MeetingPack::factory()->create([
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $updater->id,
        ]);

        // Act
        $result = app(ShowAction::class)($pack);

        // Assert
        $this->assertTrue($result->relationLoaded('createdBy'));
        $this->assertTrue($result->relationLoaded('updatedBy'));
        $this->assertTrue($result->createdBy->is($creator));
        $this->assertTrue($result->updatedBy->is($updater));
    }
}
