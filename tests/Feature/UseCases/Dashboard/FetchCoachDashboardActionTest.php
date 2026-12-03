<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Enums\EnrollmentStatus;
use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\LearningSession;
use App\Models\Meeting;
use App\Models\User;
use App\Services\ChatUnreadCountService;
use App\UseCases\Dashboard\FetchCoachDashboardAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class FetchCoachDashboardActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_enrollments_come_from_certification_coaches_pivot(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $myCert = Certification::factory()->published()->create();
        $otherCert = Certification::factory()->published()->create();
        $this->attachCoach($myCert, $coach);

        $mine = Enrollment::factory()->for($myCert)->learning()->create();
        Enrollment::factory()->for($otherCert)->learning()->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertCount(1, $vm->assignedEnrollments);
        $this->assertSame($mine->id, $vm->assignedEnrollments->first()->id);
    }

    public function test_assigned_enrollments_carry_last_activity_at_via_with_max(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $this->attachCoach($cert, $coach);
        $enrollment = Enrollment::factory()->for($cert)->learning()->create();

        LearningSession::factory()
            ->forEnrollment($enrollment)
            ->forUser($enrollment->user)
            ->closed()
            ->startedOn(now()->subDay())
            ->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $first = $vm->assignedEnrollments->first();
        $this->assertNotNull($first->last_activity_at);
    }

    public function test_last_activity_at_is_latest_learning_session_start_time(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $this->attachCoach($cert, $coach);

        $enrollment = Enrollment::factory()->for($cert)->learning()->create();

        $olderStartedAt = now()->subDays(3)->startOfSecond();
        $latestStartedAt = now()->subDay()->startOfSecond();

        LearningSession::factory()
            ->forEnrollment($enrollment)
            ->forUser($enrollment->user)
            ->closed()
            ->startedOn($latestStartedAt)
            ->create();

        LearningSession::factory()
            ->forEnrollment($enrollment)
            ->forUser($enrollment->user)
            ->closed()
            ->startedOn($olderStartedAt)
            ->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $actual = $vm->assignedEnrollments->first()->last_activity_at;

        $this->assertNotNull($actual);
        $this->assertSame(
            $latestStartedAt->toDateTimeString(),
            Carbon::parse($actual)->toDateTimeString(),
        );
    }

    public function test_last_activity_at_is_null_without_learning_sessions(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $this->attachCoach($cert, $coach);

        $enrollment = Enrollment::factory()->for($cert)->learning()->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $assignedEnrollment = $vm->assignedEnrollments->firstWhere('id', $enrollment->id);

        $this->assertNotNull($assignedEnrollment);
        $this->assertNull($assignedEnrollment->last_activity_at);
    }

    public function test_only_passed_and_learning_enrollments_are_displayed(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $this->attachCoach($cert, $coach);
        Enrollment::factory()->for($cert)->learning()->create();
        Enrollment::factory()->for($cert)->passed()->create(['passed_at' => now()]);
        Enrollment::factory()->for($cert)->failed()->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $statuses = $vm->assignedEnrollments->map(fn (Enrollment $e) => $e->status)->all();
        $this->assertNotContains(EnrollmentStatus::Failed, $statuses);
    }

    public function test_today_and_tomorrow_meetings_are_scoped_to_coach(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $this->attachCoach($cert, $coach);
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($cert)->for($student)->learning()->create();

        Meeting::factory()->state([
            'coach_id' => $coach->id,
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved,
            'scheduled_at' => now()->addHours(2),
        ])->create();
        Meeting::factory()->state([
            'coach_id' => $coach->id,
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved,
            'scheduled_at' => now()->addDays(2),
        ])->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertCount(1, $vm->todayAndTomorrowMeetings);
    }

    public function test_unread_chat_count_uses_service(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $mock = Mockery::mock(ChatUnreadCountService::class);
        $mock->shouldReceive('roomCountForUser')->with(Mockery::on(fn (User $u) => $u->id === $coach->id))->andReturn(7);
        $this->app->instance(ChatUnreadCountService::class, $mock);

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertSame(7, $vm->unreadChatCount);
    }

    public function test_unread_chat_count_excludes_rooms_after_coach_assignment_is_removed(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();

        $certificationA = Certification::factory()->published()->create();
        $certificationB = Certification::factory()->published()->create();

        $this->attachCoach($certificationA, $coach);
        $this->attachCoach($certificationB, $coach);

        $enrollmentA = Enrollment::factory()
            ->for($certificationA)
            ->for($student)
            ->learning()
            ->create();

        $enrollmentB = Enrollment::factory()
            ->for($certificationB)
            ->for($student)
            ->learning()
            ->create();

        $roomA = ChatRoom::factory()
            ->for($enrollmentA)
            ->withMessageAt(now()->subMinutes(5))
            ->create();

        $roomB = ChatRoom::factory()
            ->for($enrollmentB)
            ->withMessageAt(now()->subMinutes(10))
            ->create();

        foreach ([$roomA, $roomB] as $room) {
            ChatMember::factory()->create([
                'chat_room_id' => $room->id,
                'user_id' => $coach->id,
                'last_read_at' => null,
            ]);

            ChatMessage::factory()->create([
                'chat_room_id' => $room->id,
                'sender_user_id' => $student->id,
            ]);
        }

        // 担当解除前は両方の資格の未読チャットが集計される。
        $before = app(FetchCoachDashboardAction::class)($coach);

        $this->assertSame(2, $before->unreadChatCount);

        // 資格 A の担当割当のみ解除する。
        $detachedCount = DB::table('certification_coach_assignments')
            ->where('certification_id', $certificationA->id)
            ->where('user_id', $coach->id)
            ->whereNull('unassigned_at')
            ->update([
                'unassigned_at' => now(),
                'updated_at' => now(),
            ]);

        $this->assertSame(1, $detachedCount);

        // 担当解除後は資格 B の未読チャットのみ集計される。
        $after = app(FetchCoachDashboardAction::class)($coach);

        $this->assertSame(1, $after->unreadChatCount);

        $this->assertCount(1, $after->assignedEnrollments);
        $this->assertSame(
            $enrollmentB->id,
            $after->assignedEnrollments->first()->id,
        );

        // 担当解除後もチャット参加情報は保持される。
        $this->assertDatabaseHas('chat_members', [
            'chat_room_id' => $roomA->id,
            'user_id' => $coach->id,
        ]);

        // 担当資格 B の未読チャットは引き続き取得できる。
        $service = app(ChatUnreadCountService::class);

        $this->assertSame(0, $service->messageCountInRoom($roomA, $coach));
        $this->assertSame(1, $service->messageCountInRoom($roomB, $coach));
    }

    public function test_view_model_does_not_carry_v3_dropped_properties(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertFalse(property_exists($vm, 'aggregatedWeakCategories'));
        $this->assertFalse(property_exists($vm, 'recentEnrollmentNotes'));
        $this->assertFalse(property_exists($vm, 'stagnationList'));
    }

    public function test_safe_returns_null_when_unread_chat_service_throws(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $mock = Mockery::mock(ChatUnreadCountService::class);
        $mock->shouldReceive('roomCountForUser')->andThrow(new \RuntimeException('boom'));
        $this->app->instance(ChatUnreadCountService::class, $mock);

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertNull($vm->unreadChatCount);
    }

    private function attachCoach(Certification $certification, User $coach): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
    }
}
