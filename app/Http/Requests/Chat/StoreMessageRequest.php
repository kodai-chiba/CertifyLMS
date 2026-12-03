<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use App\Models\ChatRoom;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ChatRoom にメッセージを送信する際の入力検証。
 *
 * authorize は `Policy::view` で判定する。
 * coach は ChatMember として参加し、現在も対象資格を担当していることを必須とする。
 * 担当解除済みコーチは ChatMember が残っていても認可違反(403)とする。
 *
 * 「担当コーチ未割当」のような業務ガードは Controller 上で
 * `CertificationCoachNotAssignedForChatException` (422) に振り分ける。
 * これにより認可違反(403)と業務ガード(422)の応答コードが正しく分かれる。
 */
class StoreMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $room = $this->route('room');

        return $room instanceof ChatRoom
            && $this->user()?->can('view', $room) === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:2000'],
        ];
    }
}
