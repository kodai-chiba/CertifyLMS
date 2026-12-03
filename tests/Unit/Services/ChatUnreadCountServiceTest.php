<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\ChatUnreadCountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatUnreadCountServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_message_count_in_room_excludes_own_and_pre_read(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();

        ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $student->id,
            'last_read_at' => null,
        ]);

        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $coach->id,
        ]);
        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $coach->id,
        ]);
        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $student->id,
        ]);

        $count = app(ChatUnreadCountService::class)->messageCountInRoom($room, $student);

        $this->assertSame(2, $count);
    }

    public function test_room_count_for_user_counts_only_rooms_with_unread(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $enrollmentA = Enrollment::factory()->for($student)->create();
        $roomA = ChatRoom::factory()->for($enrollmentA)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomA->id,
            'user_id' => $student->id,
            'last_read_at' => null,
        ]);
        ChatMessage::factory()->create([
            'chat_room_id' => $roomA->id,
            'sender_user_id' => $coach->id,
        ]);

        $enrollmentB = Enrollment::factory()->for($student)->create();
        $roomB = ChatRoom::factory()->for($enrollmentB)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomB->id,
            'user_id' => $student->id,
            'last_read_at' => now(),
        ]);

        $count = app(ChatUnreadCountService::class)->roomCountForUser($student);

        $this->assertSame(1, $count);
    }

    public function test_room_count_for_user_excludes_rooms_with_only_own_unread_messages(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();

        $lastReadAt = now()->subMinute();

        ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $student->id,
            'last_read_at' => $lastReadAt,
        ]);

        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $student->id,
            'created_at' => $lastReadAt->copy()->addSeconds(30),
        ]);

        $count = app(ChatUnreadCountService::class)->roomCountForUser($student);

        $this->assertSame(0, $count);
    }

    public function test_message_counts_by_room_returns_keyed_array_with_own_and_pre_read_excluded(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $enrollmentA = Enrollment::factory()->for($student)->create();
        $roomA = ChatRoom::factory()->for($enrollmentA)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomA->id,
            'user_id' => $student->id,
            'last_read_at' => null,
        ]);
        // roomA に未読 2 件 + 自分送信 1 件
        ChatMessage::factory()->create(['chat_room_id' => $roomA->id, 'sender_user_id' => $coach->id]);
        ChatMessage::factory()->create(['chat_room_id' => $roomA->id, 'sender_user_id' => $coach->id]);
        ChatMessage::factory()->create(['chat_room_id' => $roomA->id, 'sender_user_id' => $student->id]);

        $enrollmentB = Enrollment::factory()->for($student)->create();
        $roomB = ChatRoom::factory()->for($enrollmentB)->create();
        ChatMember::factory()->create([
            'chat_room_id' => $roomB->id,
            'user_id' => $student->id,
            'last_read_at' => now(),
        ]);
        // roomB は last_read_at = now() なので、それより前のメッセージは既読扱い
        ChatMessage::factory()->create([
            'chat_room_id' => $roomB->id,
            'sender_user_id' => $coach->id,
            'created_at' => now()->subMinutes(5),
        ]);

        $counts = app(ChatUnreadCountService::class)->messageCountsByRoomForUser(
            collect([$roomA, $roomB]),
            $student,
        );

        $this->assertSame(2, $counts[$roomA->id]);
        $this->assertSame(0, $counts[$roomB->id]);
    }

    public function test_message_counts_by_room_returns_zero_for_non_member_room(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $enrollment = Enrollment::factory()->for($student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        // student は ChatMember として参加していない
        ChatMessage::factory()->create(['chat_room_id' => $room->id, 'sender_user_id' => $coach->id]);

        $counts = app(ChatUnreadCountService::class)->messageCountsByRoomForUser(
            collect([$room]),
            $student,
        );

        $this->assertSame(0, $counts[$room->id]);
    }

    public function test_message_counts_by_room_returns_empty_array_for_empty_input(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $counts = app(ChatUnreadCountService::class)->messageCountsByRoomForUser(
            collect([]),
            $student,
        );

        $this->assertSame([], $counts);
    }

    public function test_unread_counts_exclude_rooms_after_coach_assignment_is_removed(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();

        $certificationA = Certification::factory()->published()->create();
        $certificationB = Certification::factory()->published()->create();

        $certificationA->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $certificationB->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $enrollmentA = Enrollment::factory()
            ->for($student)
            ->for($certificationA)
            ->create();

        $enrollmentB = Enrollment::factory()
            ->for($student)
            ->for($certificationB)
            ->create();

        $roomA = ChatRoom::factory()->for($enrollmentA)->create();
        $roomB = ChatRoom::factory()->for($enrollmentB)->create();

        foreach ([$roomA, $roomB] as $room) {
            ChatMember::factory()->create([
                'chat_room_id' => $room->id,
                'user_id' => $coach->id,
                'last_read_at' => null,
            ]);
        }

        // roomA に未読 2 件、roomB に未読 1 件を作成する。
        ChatMessage::factory()->count(2)->create([
            'chat_room_id' => $roomA->id,
            'sender_user_id' => $student->id,
        ]);

        ChatMessage::factory()->create([
            'chat_room_id' => $roomB->id,
            'sender_user_id' => $student->id,
        ]);

        $service = app(ChatUnreadCountService::class);
        $rooms = collect([$roomA, $roomB]);

        // 担当解除前は両方のルームが集計対象となる。
        $this->assertSame(2, $service->messageCountInRoom($roomA, $coach));
        $this->assertSame(1, $service->messageCountInRoom($roomB, $coach));

        $countsBefore = $service->messageCountsByRoomForUser($rooms, $coach);

        $this->assertSame(2, $countsBefore[$roomA->id]);
        $this->assertSame(1, $countsBefore[$roomB->id]);
        $this->assertSame(2, $service->roomCountForUser($coach));

        // ChatMember とメッセージを保持したまま資格 A の担当割当を解除する。
        $detachedCount = DB::table('certification_coach_assignments')
            ->where('certification_id', $certificationA->id)
            ->where('user_id', $coach->id)
            ->whereNull('unassigned_at')
            ->update([
                'unassigned_at' => now(),
                'updated_at' => now(),
            ]);

        $this->assertSame(1, $detachedCount);

        // 担当解除後は資格 A のルームのみ集計対象外となる。
        $this->assertSame(0, $service->messageCountInRoom($roomA, $coach));
        $this->assertSame(1, $service->messageCountInRoom($roomB, $coach));

        $countsAfter = $service->messageCountsByRoomForUser($rooms, $coach);

        $this->assertSame(0, $countsAfter[$roomA->id]);
        $this->assertSame(1, $countsAfter[$roomB->id]);
        $this->assertSame(1, $service->roomCountForUser($coach));

        // 集計対象外となっても過去の参加情報・メッセージは保持される。
        $this->assertDatabaseHas('chat_members', [
            'chat_room_id' => $roomA->id,
            'user_id' => $coach->id,
        ]);

        $this->assertSame(
            2,
            ChatMessage::query()
                ->where('chat_room_id', $roomA->id)
                ->count(),
        );
    }
}
