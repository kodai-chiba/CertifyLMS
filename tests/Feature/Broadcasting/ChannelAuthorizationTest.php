<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasting;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * `routes/channels.php` の `chat-room.{id}` チャネル認可コールバックを検証する。
 */
class ChannelAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_can_subscribe_and_non_member_cannot(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $stranger = User::factory()->student()->inProgress()->create();

        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $student->id]);

        $channels = require base_path('routes/channels.php');

        $callback = Broadcast::getChannels()['chat-room.{chatRoomId}'] ?? null;
        $this->assertNotNull($callback, 'chat-room.{chatRoomId} channel must be registered');

        $this->assertTrue($callback($student, $room->id));
        $this->assertFalse($callback($stranger, $room->id));
    }

    public function test_coach_subscription_requires_active_assignment_and_membership(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $remainingCoach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $certification->coaches()->attach($remainingCoach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $enrollment = Enrollment::factory()
            ->for($student)
            ->for($certification)
            ->create();

        $room = ChatRoom::factory()->for($enrollment)->create();

        require base_path('routes/channels.php');

        $callback = Broadcast::getChannels()['chat-room.{chatRoomId}'] ?? null;
        $this->assertNotNull($callback, 'chat-room.{chatRoomId} channel must be registered');

        // 担当資格であっても ChatMember 未登録の場合は購読不可。
        $this->assertFalse($callback($coach, $room->id));

        foreach ([$student, $coach, $remainingCoach, $admin] as $member) {
            ChatMember::factory()->create([
                'chat_room_id' => $room->id,
                'user_id' => $member->id,
            ]);
        }

        // 現担当コーチと参加受講生は購読可能。
        $this->assertTrue($callback($coach, $room->id));
        $this->assertTrue($callback($remainingCoach, $room->id));
        $this->assertTrue($callback($student, $room->id));

        // 管理者は ChatMember が存在していても購読不可。
        $this->assertFalse($callback($admin, $room->id));

        // ChatMember を保持したまま担当割当を解除する。
        $detachedCount = DB::table('certification_coach_assignments')
            ->where('certification_id', $certification->id)
            ->where('user_id', $coach->id)
            ->whereNull('unassigned_at')
            ->update([
                'unassigned_at' => now(),
                'updated_at' => now(),
            ]);

        $this->assertSame(1, $detachedCount);

        // 担当解除済みコーチは新規購読・再購読不可。
        $this->assertFalse($callback($coach, $room->id));

        // 他の参加者の購読認可には影響しない。
        $this->assertTrue($callback($remainingCoach, $room->id));
        $this->assertTrue($callback($student, $room->id));

        // 担当解除後も過去の参加情報は保持される。
        $this->assertDatabaseHas('chat_members', [
            'chat_room_id' => $room->id,
            'user_id' => $coach->id,
        ]);

        // 既存の担当割当レコードを復旧して再割当する。
        $reattachedCount = DB::table('certification_coach_assignments')
            ->where('certification_id', $certification->id)
            ->where('user_id', $coach->id)
            ->whereNotNull('unassigned_at')
            ->update([
                'assigned_by_user_id' => $admin->id,
                'assigned_at' => now(),
                'unassigned_at' => null,
                'updated_at' => now(),
            ]);

        $this->assertSame(1, $reattachedCount);

        // 再割当後は既存の参加情報によって購読可能となる。
        $this->assertTrue($callback($coach, $room->id));
    }
}
