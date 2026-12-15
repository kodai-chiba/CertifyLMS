<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\PaymentStatus;
use PHPUnit\Framework\TestCase;

class PaymentStatusTest extends TestCase
{
    public function test_has_only_four_payment_statuses(): void
    {
        $this->assertSame([
            PaymentStatus::Pending,
            PaymentStatus::Succeeded,
            PaymentStatus::Fail,
            PaymentStatus::Refunded,
        ], PaymentStatus::cases());
    }

    public function test_legacy_constants_are_compatible(): void
    {
        $this->assertSame(PaymentStatus::Succeeded, PaymentStatus::Paid);
        $this->assertSame(PaymentStatus::Fail, PaymentStatus::Failed);
    }

    public function test_payment_status_values(): void
    {
        $this->assertSame('pending', PaymentStatus::Pending->value);
        $this->assertSame('paid', PaymentStatus::Succeeded->value);
        $this->assertSame('failed', PaymentStatus::Fail->value);
        $this->assertSame('refunded', PaymentStatus::Refunded->value);
    }

    public function test_payment_status_labels(): void
    {
        $this->assertSame('処理中', PaymentStatus::Pending->label());
        $this->assertSame('完了', PaymentStatus::Succeeded->label());
        $this->assertSame('失敗', PaymentStatus::Fail->label());
        $this->assertSame('返金', PaymentStatus::Refunded->label());
    }

    public function test_payment_status_can_be_created_from_database_values(): void
    {
        $this->assertSame(PaymentStatus::Pending, PaymentStatus::from('pending'));
        $this->assertSame(PaymentStatus::Succeeded, PaymentStatus::from('paid'));
        $this->assertSame(PaymentStatus::Fail, PaymentStatus::from('failed'));
        $this->assertSame(PaymentStatus::Refunded, PaymentStatus::from('refunded'));
    }

    public function test_canceled_is_no_longer_a_valid_payment_status(): void
    {
        $this->assertNull(PaymentStatus::tryFrom('canceled'));
    }
}
