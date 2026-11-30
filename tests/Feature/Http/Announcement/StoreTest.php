<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Jobs\DispatchAnnouncementJob;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class StoreTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'テストのお知らせ',
            'body' => '配信テストの本文です。',
            'target_type' => AnnouncementTargetType::AllStudents->value,
        ], $overrides);
    }

    public function test_admin_can_dispatch_to_all_active_students_only(): void
    {
        Bus::fake();

        $admin = User::factory()->admin()->create();
        $firstStudent = User::factory()->student()->inProgress()->create();
        $secondStudent = User::factory()->student()->inProgress()->create();
        $graduatedStudent = User::factory()->student()->graduated()->create();
        $coach = User::factory()->coach()->create();

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), $this->payload())
            ->assertRedirect();

        $announcement = Announcement::query()->sole();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertSame($admin->id, $announcement->created_by);
        $this->assertSame(AnnouncementTargetType::AllStudents, $announcement->target_type);
        $this->assertNull($announcement->dispatched_at);

        $this->assertDatabaseCount('announcement_deliveries', 2);

        $this->assertDatabaseHas('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $firstStudent->id,
        ]);

        $this->assertDatabaseHas('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $secondStudent->id,
        ]);

        $this->assertDatabaseMissing('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $graduatedStudent->id,
        ]);

        $this->assertDatabaseMissing('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $coach->id,
        ]);

        Bus::assertDispatchedTimes(DispatchAnnouncementJob::class, 1);
    }

    public function test_admin_can_dispatch_to_students_enrolled_in_selected_certification_only(): void
    {
        Bus::fake();

        $admin = User::factory()->admin()->create();

        $targetCertification = Certification::factory()->published()->create();
        $otherCertification = Certification::factory()->published()->create();

        $targetStudent = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();
        $graduatedStudent = User::factory()->student()->graduated()->create();

        Enrollment::factory()->create([
            'user_id' => $targetStudent->id,
            'certification_id' => $targetCertification->id,
        ]);

        Enrollment::factory()->create([
            'user_id' => $otherStudent->id,
            'certification_id' => $otherCertification->id,
        ]);

        Enrollment::factory()->create([
            'user_id' => $graduatedStudent->id,
            'certification_id' => $targetCertification->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), $this->payload([
                'target_type' => AnnouncementTargetType::Certification->value,
                'target_certification_id' => $targetCertification->id,
            ]))
            ->assertRedirect();

        $announcement = Announcement::query()->sole();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);
        $this->assertSame($targetCertification->id, $announcement->target_certification_id);

        $this->assertDatabaseCount('announcement_deliveries', 1);

        $this->assertDatabaseHas('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $targetStudent->id,
        ]);

        $this->assertDatabaseMissing('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $otherStudent->id,
        ]);

        $this->assertDatabaseMissing('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $graduatedStudent->id,
        ]);

        Bus::assertDispatchedTimes(DispatchAnnouncementJob::class, 1);
    }

    public function test_certification_dispatch_excludes_passed_and_failed_enrollments(): void
    {
        Bus::fake();

        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();

        $learningStudent = User::factory()->student()->inProgress()->create();
        $passedStudent = User::factory()->student()->inProgress()->create();
        $failedStudent = User::factory()->student()->inProgress()->create();

        Enrollment::factory()->create([
            'user_id' => $learningStudent->id,
            'certification_id' => $certification->id,
            'status' => EnrollmentStatus::Learning,
        ]);

        Enrollment::factory()->create([
            'user_id' => $passedStudent->id,
            'certification_id' => $certification->id,
            'status' => EnrollmentStatus::Passed,
        ]);

        Enrollment::factory()->create([
            'user_id' => $failedStudent->id,
            'certification_id' => $certification->id,
            'status' => EnrollmentStatus::Failed,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), $this->payload([
                'target_type' => AnnouncementTargetType::Certification->value,
                'target_certification_id' => $certification->id,
            ]))
            ->assertRedirect();

        $announcement = Announcement::query()->sole();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);
        $this->assertDatabaseCount('announcement_deliveries', 1);

        $this->assertDatabaseHas('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $learningStudent->id,
        ]);

        $this->assertDatabaseMissing('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $passedStudent->id,
        ]);

        $this->assertDatabaseMissing('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $failedStudent->id,
        ]);

        Bus::assertDispatchedTimes(DispatchAnnouncementJob::class, 1);
    }

    public function test_admin_can_dispatch_to_one_student_only(): void
    {
        Bus::fake();

        $admin = User::factory()->admin()->create();
        $targetStudent = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), $this->payload([
                'target_type' => AnnouncementTargetType::User->value,
                'target_user_id' => $targetStudent->id,
            ]))
            ->assertRedirect();

        $announcement = Announcement::query()->sole();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);
        $this->assertSame($targetStudent->id, $announcement->target_user_id);

        $this->assertDatabaseCount('announcement_deliveries', 1);

        $this->assertDatabaseHas('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $targetStudent->id,
        ]);

        $this->assertDatabaseMissing('announcement_deliveries', [
            'announcement_id' => $announcement->id,
            'user_id' => $otherStudent->id,
        ]);

        Bus::assertDispatchedTimes(DispatchAnnouncementJob::class, 1);
    }

    public function test_draft_certification_cannot_be_selected(): void
    {
        Bus::fake();

        $admin = User::factory()->admin()->create();
        $draftCertification = Certification::factory()->draft()->create();

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), $this->payload([
                'target_type' => AnnouncementTargetType::Certification->value,
                'target_certification_id' => $draftCertification->id,
            ]))
            ->assertSessionHasErrors('target_certification_id');

        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('announcement_deliveries', 0);

        Bus::assertNothingDispatched();
    }

    public function test_required_fields_are_validated(): void
    {
        Bus::fake();

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), $this->payload([
                'title' => '',
                'body' => '',
                'target_type' => 'invalid',
            ]))
            ->assertSessionHasErrors(['title', 'body', 'target_type']);

        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('announcement_deliveries', 0);

        Bus::assertNothingDispatched();
    }

    public function test_coach_cannot_dispatch_announcements(): void
    {
        Bus::fake();

        $coach = User::factory()->coach()->create();

        $this->actingAs($coach)
            ->post(route('admin.announcements.store'), $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('announcement_deliveries', 0);

        Bus::assertNothingDispatched();
    }

    public function test_mail_failure_does_not_affect_announcement_creation_or_job_dispatch(): void
    {
        Bus::fake();

        $admin = User::factory()->admin()->create();
        User::factory()->student()->inProgress()->create();

        $payload = $this->payload();

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), $payload)
            ->assertRedirect();

        $announcement = Announcement::query()->sole();

        $this->assertSame($payload['title'], $announcement->title);
        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertNull($announcement->dispatched_at);

        $this->assertDatabaseCount('announcement_deliveries', 1);

        Bus::assertDispatchedTimes(DispatchAnnouncementJob::class, 1);
    }
}
