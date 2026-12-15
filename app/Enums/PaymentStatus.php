<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'paid';
    case Fail = 'failed';
    case Refunded = 'refunded';

    // 既存の決済処理・購入履歴画面との互換性を維持する。
    public const Paid = self::Succeeded;

    public const Failed = self::Fail;

    public function label(): string
    {
        return match ($this) {
            self::Pending => '処理中',
            self::Succeeded => '完了',
            self::Fail => '失敗',
            self::Refunded => '返金',
        };
    }
}
