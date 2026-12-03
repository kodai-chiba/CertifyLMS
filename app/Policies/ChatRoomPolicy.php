<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\ChatRoom;
use App\Models\User;

/**
 * ChatRoom リソースに対する認可ポリシー。
 *
 * - viewAny: admin / coach / student いずれも一覧自体は閲覧可(取得スコープは Action 側で絞る)
 * - view: admin は全件、student は ChatMember として参加しているルームのみ、
 *   coach は ChatMember として参加し、現在も対象資格を担当しているルームのみ
 * - sendMessage: admin は送信不可、coach / student は view 条件 + 担当コーチが資格に 1 人以上割当てられていること
 *
 * 担当解除済みコーチは ChatMember が残っていても閲覧・送信不可とする。
 *
 * 担当コーチ未割当時は送信元(受講生 / コーチ)に応じて Controller 側で
 * `CertificationCoachNotAssignedForChatException` (422) を分岐 throw する想定。
 */
class ChatRoomPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [UserRole::Admin, UserRole::Coach, UserRole::Student], true);
    }

    public function view(User $user, ChatRoom $room): bool
    {
        if ($user->role === UserRole::Admin) {
            return true;
        }

        return ChatRoom::query()
            ->forUser($user)
            ->whereKey($room->id)
            ->exists();
    }

    public function sendMessage(User $user, ChatRoom $room): bool
    {
        if ($user->role === UserRole::Admin) {
            return false;
        }

        if (! $this->view($user, $room)) {
            return false;
        }

        $room->loadMissing('enrollment.certification.coaches');

        return $room->enrollment->certification->coaches->isNotEmpty();
    }
}
