<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    /**
     * 決済レコードの初期値。
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'meeting_pack_id' => MeetingPack::factory(),
            'amount' => 5000,
            'quantity' => 1,
            'stripe_checkout_session_id' => 'cs_test_'.Str::random(32),
            'stripe_payment_intent_id' => null,
            'status' => PaymentStatus::Pending,
            'paid_at' => null,
            'expired_at' => null,
        ];
    }

    /**
     * 決済完了状態。
     */
    public function paid(): static
    {
        return $this->state(fn (array $attributes): array => [
            'stripe_payment_intent_id' => 'pi_test_'.Str::random(32),
            'status' => PaymentStatus::Succeeded,
            'paid_at' => now(),
            'expired_at' => null,
        ]);
    }

    /**
     * 決済失敗状態。
     */
    public function failed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => PaymentStatus::Fail,
            'expired_at' => null,
        ]);
    }

    /**
     * 決済期限切れ状態。
     */
    public function expired(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => PaymentStatus::Fail,
            'expired_at' => now(),
        ]);
    }

    /**
     * 返金状態。
     */
    public function refunded(): static
    {
        return $this->paid()->state(fn (array $attributes): array => [
            'status' => PaymentStatus::Refunded,
        ]);
    }
}
