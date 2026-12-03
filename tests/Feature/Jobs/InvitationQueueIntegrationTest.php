<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\InvitationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Mail\InvitationMail;
use App\Models\Invitation;
use App\Models\User;
use App\UseCases\Auth\IssueInvitationAction;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

class InvitationQueueIntegrationTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => false,
            'mail.default' => 'array',
        ]);
    }

    private function issueInvitation(
        string $email = 'invitee@example.test',
    ): Invitation {
        $admin = User::factory()->admin()->create();

        return app(IssueInvitationAction::class)(
            $email,
            UserRole::Coach,
            null,
            $admin,
        );
    }

    private function workOnce(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'default',
            '--once' => true,
            '--tries' => 3,
            '--timeout' => 60,
            '--sleep' => 0,
        ])->assertExitCode(0);
    }

    private function assertInvitationRetained(
        Invitation $invitation,
    ): void {
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'user_id' => $invitation->user_id,
            'status' => InvitationStatus::Pending->value,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $invitation->user_id,
            'email' => $invitation->email,
            'status' => UserStatus::Invited->value,
        ]);
    }

    public function test_invitation_mail_is_queued_only_after_commit(): void
    {
        Event::fake([
            MessageSending::class,
            MessageSent::class,
        ]);

        $invitation = DB::transaction(function (): Invitation {
            $invitation = $this->issueInvitation();

            $this->assertInvitationRetained($invitation);
            $this->assertDatabaseCount('jobs', 0);

            return $invitation;
        });

        $this->assertInvitationRetained($invitation);
        $this->assertDatabaseCount('jobs', 1);

        Event::assertNotDispatched(MessageSending::class);
        Event::assertNotDispatched(MessageSent::class);
    }

    public function test_rolled_back_invitation_does_not_queue_mail(): void
    {
        $invitationId = null;
        $userId = null;

        try {
            DB::transaction(function () use (
                &$invitationId,
                &$userId,
            ): void {
                $invitation = $this->issueInvitation();

                $invitationId = $invitation->id;
                $userId = $invitation->user_id;

                $this->assertInvitationRetained($invitation);
                $this->assertDatabaseCount('jobs', 0);

                throw new RuntimeException('ロールバック検証');
            });

            $this->fail('例外が発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'ロールバック検証',
                $exception->getMessage(),
            );
        }

        $this->assertNotNull($invitationId);
        $this->assertNotNull($userId);

        $this->assertDatabaseMissing('invitations', [
            'id' => $invitationId,
        ]);

        $this->assertDatabaseMissing('users', [
            'id' => $userId,
        ]);

        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_invitation_mail_has_expected_queue_retry_configuration(): void
    {
        $this->issueInvitation();

        $this->assertDatabaseCount('jobs', 1);

        $payload = json_decode(
            DB::table('jobs')->value('payload'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            SendQueuedMailable::class,
            $payload['data']['commandName'],
        );

        $this->assertSame(
            InvitationMail::class,
            $payload['displayName'],
        );

        $this->assertSame(3, $payload['maxTries']);
        $this->assertSame('10,30', $payload['backoff']);
    }

    public function test_worker_sends_valid_invitation_mail(): void
    {
        Event::fake([
            MessageSending::class,
            MessageSent::class,
        ]);

        $invitation = $this->issueInvitation();

        $this->assertDatabaseCount('jobs', 1);

        Event::assertNotDispatched(MessageSent::class);

        $this->workOnce();

        Event::assertDispatchedTimes(MessageSent::class, 1);

        $this->assertInvitationRetained($invitation);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_mail_failure_retains_invitation_and_user(): void
    {
        $invitation = $this->issueInvitation();

        Event::listen(
            MessageSending::class,
            function (): void {
                throw new RuntimeException('招待メール配信失敗');
            },
        );

        $this->workOnce();

        $this->assertInvitationRetained($invitation);

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);

        $this->assertDatabaseHas('jobs', [
            'attempts' => 1,
        ]);
    }

    public function test_temporary_mail_failure_is_retried_successfully(): void
    {
        $invitation = $this->issueInvitation();

        $attempts = 0;
        $sentCount = 0;

        Event::listen(
            MessageSending::class,
            function () use (&$attempts): void {
                $attempts++;

                if ($attempts === 1) {
                    throw new RuntimeException('一時的な配信失敗');
                }
            },
        );

        Event::listen(
            MessageSent::class,
            function () use (&$sentCount): void {
                $sentCount++;
            },
        );

        $this->workOnce();

        $this->assertSame(1, $attempts);
        $this->assertSame(0, $sentCount);
        $this->assertInvitationRetained($invitation);
        $this->assertDatabaseCount('jobs', 1);

        $this->travel(11)->seconds();

        $this->workOnce();

        $this->assertSame(2, $attempts);
        $this->assertSame(1, $sentCount);
        $this->assertInvitationRetained($invitation);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_mail_failure_is_recorded_after_maximum_attempts(): void
    {
        $invitation = $this->issueInvitation();

        $attempts = 0;

        Event::listen(
            MessageSending::class,
            function () use (&$attempts): void {
                $attempts++;

                throw new RuntimeException('継続的な配信失敗');
            },
        );

        $this->workOnce();

        $this->travel(11)->seconds();
        $this->workOnce();

        $this->travel(31)->seconds();
        $this->workOnce();

        $this->assertSame(3, $attempts);
        $this->assertInvitationRetained($invitation);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_failed_invitation_mail_can_be_retried_manually(): void
    {
        $invitation = $this->issueInvitation();

        $shouldFail = true;
        $sentCount = 0;

        Event::listen(
            MessageSending::class,
            function () use (&$shouldFail): void {
                if ($shouldFail) {
                    throw new RuntimeException('招待メール配信失敗');
                }
            },
        );

        Event::listen(
            MessageSent::class,
            function () use (&$sentCount): void {
                $sentCount++;
            },
        );

        $this->workOnce();

        $this->travel(11)->seconds();
        $this->workOnce();

        $this->travel(31)->seconds();
        $this->workOnce();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame(0, $sentCount);
        $this->assertInvitationRetained($invitation);

        $failedJobUuid = DB::table('failed_jobs')->value('uuid');

        $this->assertNotNull($failedJobUuid);

        $shouldFail = false;

        $this->artisan('queue:retry', [
            'id' => [$failedJobUuid],
        ])->assertExitCode(0);

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);

        $this->workOnce();

        $this->assertSame(1, $sentCount);
        $this->assertInvitationRetained($invitation);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_reissued_invitation_does_not_send_old_invitation_mail(): void
    {
        Event::fake([
            MessageSending::class,
            MessageSent::class,
        ]);

        $oldInvitation = $this->issueInvitation();

        $admin = User::factory()->admin()->create();

        $newInvitation = app(IssueInvitationAction::class)(
            $oldInvitation->email,
            UserRole::Coach,
            null,
            $admin,
            force: true,
        );

        $this->assertSame(
            InvitationStatus::Revoked,
            $oldInvitation->fresh()->status,
        );

        $this->assertSame(
            $oldInvitation->user_id,
            $newInvitation->user_id,
        );

        $this->assertDatabaseCount('jobs', 2);

        // 旧招待のジョブは送信せず正常終了する。
        $this->workOnce();

        Event::assertNotDispatched(MessageSending::class);
        Event::assertNotDispatched(MessageSent::class);

        $this->assertDatabaseCount('jobs', 1);

        // 新しい招待のジョブのみメールを送信する。
        $this->workOnce();

        Event::assertDispatchedTimes(MessageSent::class, 1);

        $this->assertInvitationRetained($newInvitation);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_expired_invitation_mail_is_not_sent(): void
    {
        Event::fake([
            MessageSending::class,
            MessageSent::class,
        ]);

        $invitation = $this->issueInvitation();

        $invitation->forceFill([
            'expires_at' => now()->subMinute(),
        ])->save();

        $this->workOnce();

        Event::assertNotDispatched(MessageSending::class);
        Event::assertNotDispatched(MessageSent::class);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_soft_deleted_invitation_mail_is_not_sent(): void
    {
        Event::fake([
            MessageSending::class,
            MessageSent::class,
        ]);

        $invitation = $this->issueInvitation();

        $invitation->delete();

        $this->assertSoftDeleted('invitations', [
            'id' => $invitation->id,
        ]);

        $this->workOnce();

        Event::assertNotDispatched(MessageSending::class);
        Event::assertNotDispatched(MessageSent::class);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }
}
