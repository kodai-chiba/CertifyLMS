<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use App\Policies\ChatRoomPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatRoomPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_any_room(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $room = ChatRoom::factory()->for(Enrollment::factory())->create();

        $this->assertTrue((new ChatRoomPolicy)->view($admin, $room));
    }

    public function test_member_can_view_but_non_member_cannot(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $room = ChatRoom::factory()->for(Enrollment::factory())->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $student->id]);

        $policy = new ChatRoomPolicy;
        $this->assertTrue($policy->view($student, $room));
        $this->assertFalse($policy->view($other, $room));
    }

    public function test_admin_cannot_send_message(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $room = ChatRoom::factory()->for(Enrollment::factory())->create();

        $this->assertFalse((new ChatRoomPolicy)->sendMessage($admin, $room));
    }

    public function test_send_message_requires_at_least_one_coach(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        $enrollment = Enrollment::factory()->for($student)->for($certification)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $student->id]);

        $policy = new ChatRoomPolicy;
        $this->assertFalse($policy->sendMessage($student, $room->fresh()), 'コーチ未割当時は送信不可');

        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertTrue($policy->sendMessage($student, $room->fresh()), 'コーチ割当後は送信可');
    }

    public function test_send_message_for_enrollment_method_does_not_exist(): void
    {
        $this->assertFalse(
            method_exists(ChatRoomPolicy::class, 'sendMessageForEnrollment'),
            'E-3 撤回: ChatRoom eager 生成で Enrollment ベース認可は不要',
        );
    }

    public function test_coach_requires_active_assignment_and_membership_to_view_and_send_messages(): void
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

        $policy = new ChatRoomPolicy;

        // 担当資格であっても、ChatMember 未登録の場合は閲覧・送信不可。
        $this->assertFalse($policy->view($coach, $room->fresh()));
        $this->assertFalse($policy->sendMessage($coach, $room->fresh()));

        foreach ([$coach, $remainingCoach] as $member) {
            ChatMember::factory()->create([
                'chat_room_id' => $room->id,
                'user_id' => $member->id,
            ]);
        }

        // 現担当コーチかつ ChatMember 登録済みの場合は閲覧・送信可能。
        $this->assertTrue($policy->view($coach, $room->fresh()));
        $this->assertTrue($policy->sendMessage($coach, $room->fresh()));

        // ChatMember を残したまま担当割当を解除する。
        $detachedCount = DB::table('certification_coach_assignments')
            ->where('certification_id', $certification->id)
            ->where('user_id', $coach->id)
            ->whereNull('unassigned_at')
            ->update([
                'unassigned_at' => now(),
                'updated_at' => now(),
            ]);

        $this->assertSame(1, $detachedCount);

        // 別の担当コーチが残っていても、担当解除済みコーチは閲覧・送信不可。
        $this->assertFalse($policy->view($coach, $room->fresh()));
        $this->assertFalse($policy->sendMessage($coach, $room->fresh()));

        // 引き続き担当しているコーチの認可には影響しない。
        $this->assertTrue($policy->view($remainingCoach, $room->fresh()));
        $this->assertTrue($policy->sendMessage($remainingCoach, $room->fresh()));

        // 担当解除後も過去の参加情報は保持される。
        $this->assertDatabaseHas('chat_members', [
            'chat_room_id' => $room->id,
            'user_id' => $coach->id,
        ]);
    }
}
