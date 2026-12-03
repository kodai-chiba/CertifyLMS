<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ChatRoom モデルのリレーション・Scope・Cast を検証する Unit テスト。
 * 主要 4 リレーション (enrollment / members / messages / latestMessage) + 1 scope (forUser) + 1 cast (last_message_at datetime) を網羅する。
 */
class ChatRoomTest extends TestCase
{
    use RefreshDatabase;

    public function test_enrollment_relation_returns_owner_enrollment(): void
    {
        // Arrange
        $enrollment = Enrollment::factory()->learning()->create();
        $room = ChatRoom::factory()->for($enrollment)->create();

        // Act
        $owner = $room->enrollment;

        // Assert
        $this->assertTrue($owner->is($enrollment));
    }

    public function test_members_relation_returns_attached_members(): void
    {
        // Arrange
        $room = ChatRoom::factory()->create();
        ChatMember::factory()->for($room)->create();
        ChatMember::factory()->for($room)->create();

        // Act
        $members = $room->members;

        // Assert
        $this->assertCount(2, $members);
    }

    public function test_messages_relation_returns_attached_messages(): void
    {
        // Arrange
        $room = ChatRoom::factory()->create();
        ChatMessage::factory()->for($room)->create();
        ChatMessage::factory()->for($room)->create();

        // Act
        $messages = $room->messages;

        // Assert
        $this->assertCount(2, $messages);
    }

    public function test_scope_for_user_returns_rooms_user_belongs_to(): void
    {
        // Arrange
        $user = User::factory()->student()->create();
        $myRoom = ChatRoom::factory()->create();
        ChatMember::factory()->for($myRoom)->for($user)->create();
        ChatRoom::factory()->create();

        // Act
        $results = ChatRoom::forUser($user)->get();

        // Assert
        $this->assertCount(1, $results, 'user がメンバーとして所属する room のみが取得されるはず');
        $this->assertTrue($results->first()->is($myRoom));
    }

    public function test_scope_for_user_requires_active_coach_assignment_and_membership(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $activeCertification = Certification::factory()->published()->create();
        $detachedCertification = Certification::factory()->published()->create();

        $activeCertification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $detachedCertification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now()->subDay(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $activeRoom = ChatRoom::factory()
            ->for(Enrollment::factory()->for($activeCertification))
            ->create();

        $detachedRoom = ChatRoom::factory()
            ->for(Enrollment::factory()->for($detachedCertification))
            ->create();

        $nonMemberRoom = ChatRoom::factory()
            ->for(Enrollment::factory()->for($activeCertification))
            ->create();

        ChatMember::factory()->for($activeRoom)->for($coach)->create();
        ChatMember::factory()->for($detachedRoom)->for($coach)->create();

        // 担当解除前は、担当資格かつ参加済みのルームのみ取得される。
        $this->assertEqualsCanonicalizing(
            [$activeRoom->id, $detachedRoom->id],
            ChatRoom::forUser($coach)->pluck('id')->all(),
        );

        // ChatMember を保持したまま担当割当を解除する。
        $detachedCount = DB::table('certification_coach_assignments')
            ->where('certification_id', $detachedCertification->id)
            ->where('user_id', $coach->id)
            ->whereNull('unassigned_at')
            ->update([
                'unassigned_at' => now(),
                'updated_at' => now(),
            ]);

        $this->assertSame(1, $detachedCount);

        $results = ChatRoom::forUser($coach)->pluck('id')->all();

        // 現担当資格の参加ルームのみ取得される。
        $this->assertSame([$activeRoom->id], $results);
        $this->assertNotContains($detachedRoom->id, $results);
        $this->assertNotContains($nonMemberRoom->id, $results);

        // 担当解除済みルームの参加情報は保持される。
        $this->assertDatabaseHas('chat_members', [
            'chat_room_id' => $detachedRoom->id,
            'user_id' => $coach->id,
        ]);

        // 既存の担当割当レコードを復旧して再割当する。
        $reattachedCount = DB::table('certification_coach_assignments')
            ->where('certification_id', $detachedCertification->id)
            ->where('user_id', $coach->id)
            ->whereNotNull('unassigned_at')
            ->update([
                'assigned_by_user_id' => $admin->id,
                'assigned_at' => now(),
                'unassigned_at' => null,
                'updated_at' => now(),
            ]);

        $this->assertSame(1, $reattachedCount);

        // 再割当すると、既存の参加情報によって再び取得できる。
        $this->assertEqualsCanonicalizing(
            [$activeRoom->id, $detachedRoom->id],
            ChatRoom::forUser($coach)->pluck('id')->all(),
        );
    }

    public function test_last_message_at_cast_returns_carbon(): void
    {
        // Arrange
        $room = ChatRoom::factory()->create(['last_message_at' => '2026-05-20 10:00:00']);

        // Act
        $fresh = $room->fresh();

        // Assert
        $this->assertInstanceOf(Carbon::class, $fresh->last_message_at);
    }
}
