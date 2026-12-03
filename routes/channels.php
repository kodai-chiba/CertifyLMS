<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\ChatRoom;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

// chat-room の Private チャネル購読は、対象 ChatRoom の ChatMember であることを必須とする。
// coach は現在も対象資格を担当している場合のみ subscribe 可とする。
// 担当解除済みコーチは ChatMember が残っていても subscribe 不可とする。
// admin はそもそも当事者ではないため subscribe 不可(管理画面は HTTP 越しに監査参照する)。
Broadcast::channel('chat-room.{chatRoomId}', function (User $user, string $chatRoomId): bool {
    if ($user->role === UserRole::Admin) {
        return false;
    }

    return ChatRoom::query()
        ->forUser($user)
        ->whereKey($chatRoomId)
        ->exists();
});
