<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Chat;

use App\Events\CertificationCoachAttached;
use App\Events\CertificationCoachDetached;
use App\Listeners\SyncChatMembersOnCoachAssignmentChanged;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\ChatMemberSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 担当コーチ追加時に Listener が起動し、該当資格の全 ChatRoom に ChatMember が追加されることを検証する。
 * 担当解除時の即時アクセス制限、チャット履歴・既読情報の保持、および再割当時のアクセス権限復旧も検証する。
 */
class CoachAssignmentChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_listener_syncs_chat_members_when_coach_attached(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $newCoach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        $enrollment = Enrollment::factory()->for($student)->for($certification)->create();
        $room = ChatRoom::create([
            'enrollment_id' => $enrollment->id,
            'last_message_at' => null,
        ]);

        $this->assertDatabaseMissing('chat_members', [
            'chat_room_id' => $room->id,
            'user_id' => $newCoach->id,
        ]);

        $certification->coaches()->attach($newCoach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new SyncChatMembersOnCoachAssignmentChanged(app(ChatMemberSyncService::class)))
            ->handle(new CertificationCoachAttached($certification->fresh(), $newCoach, $admin));

        $this->assertDatabaseHas('chat_members', [
            'chat_room_id' => $room->id,
            'user_id' => $newCoach->id,
        ]);
    }

    public function test_detached_coach_immediately_loses_chat_access_and_regains_it_when_reassigned(): void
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
            ->learning()
            ->create();

        $room = ChatRoom::factory()->for($enrollment)->create();

        ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $student->id,
        ]);

        $coachMember = ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $coach->id,
            'last_read_at' => now()->subDay(),
        ]);

        ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $remainingCoach->id,
        ]);

        $message = ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $student->id,
            'body' => '担当解除前のメッセージ',
        ]);

        // 担当解除前はチャット一覧・詳細画面へアクセスできる。
        $this->actingAs($coach)
            ->get(route('coach.chat.index'))
            ->assertRedirect(route('chat.show', $room));

        $this->get(route('chat.show', $room))
            ->assertOk();

        $lastReadAt = $coachMember->fresh()->last_read_at;

        $this->assertNotNull($lastReadAt);

        // メンバー同期処理を実行せず、担当割当だけを解除する。
        $detachedCount = DB::table('certification_coach_assignments')
            ->where('certification_id', $certification->id)
            ->where('user_id', $coach->id)
            ->whereNull('unassigned_at')
            ->update([
                'unassigned_at' => now(),
                'updated_at' => now(),
            ]);

        $this->assertSame(1, $detachedCount);

        // 同期処理前でも、担当解除済みコーチはアクセスできない。
        $this->get(route('coach.chat.index'))
            ->assertOk()
            ->assertViewIs('chat-room.coach-empty-state');

        $this->get(route('chat.show', $room))
            ->assertForbidden();

        $this->post(route('chat.storeMessage', $room), [
            'body' => '担当解除後の送信',
        ])->assertForbidden();

        $this->assertDatabaseMissing('chat_messages', [
            'chat_room_id' => $room->id,
            'sender_user_id' => $coach->id,
            'body' => '担当解除後の送信',
        ]);

        // 担当解除後の同期処理を実行する。
        $listener = new SyncChatMembersOnCoachAssignmentChanged(
            app(ChatMemberSyncService::class),
        );

        $listener->handle(
            new CertificationCoachDetached(
                $certification->fresh(),
                $coach,
                $admin,
            ),
        );

        // 同期処理後もアクセス制限が維持される。
        $this->get(route('chat.show', $room))
            ->assertForbidden();

        // 過去の参加情報・既読情報・メッセージは削除されない。
        $this->assertDatabaseHas('chat_members', [
            'id' => $coachMember->id,
            'chat_room_id' => $room->id,
            'user_id' => $coach->id,
        ]);

        $this->assertTrue(
            $lastReadAt->equalTo($coachMember->fresh()->last_read_at),
        );

        $this->assertDatabaseHas('chat_messages', [
            'id' => $message->id,
            'chat_room_id' => $room->id,
            'body' => '担当解除前のメッセージ',
        ]);

        // 受講生と引き続き担当しているコーチは閲覧できる。
        $this->actingAs($student)
            ->get(route('chat.show', $room))
            ->assertOk();

        $this->actingAs($remainingCoach)
            ->get(route('chat.show', $room))
            ->assertOk();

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

        $listener->handle(
            new CertificationCoachAttached(
                $certification->fresh(),
                $coach,
                $admin,
            ),
        );

        // 再割当後も既存の参加情報と既読情報が保持される。
        $this->assertSame(
            1,
            ChatMember::query()
                ->where('chat_room_id', $room->id)
                ->where('user_id', $coach->id)
                ->count(),
        );

        $this->assertTrue(
            $lastReadAt->equalTo($coachMember->fresh()->last_read_at),
        );

        // 再割当後は一覧・詳細画面へのアクセス権限が復旧する。
        $this->actingAs($coach)
            ->get(route('coach.chat.index'))
            ->assertRedirect(route('chat.show', $room));

        $this->get(route('chat.show', $room))
            ->assertOk();
    }
}
