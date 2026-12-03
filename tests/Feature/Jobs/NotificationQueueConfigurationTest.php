<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Events\ChatMessageSent;
use App\Jobs\SendMeetingReminderJob;
use App\Listeners\SyncChatMembersOnCoachAssignmentChanged;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Str;
use ReflectionClass;
use Tests\TestCase;

class NotificationQueueConfigurationTest extends TestCase
{
    public function test_qa_reply_notification_is_queued_with_retry_configuration(): void
    {
        $this->assertQueuedNotificationConfiguration(
            QaReplyReceivedNotification::class
        );
    }

    public function test_meeting_reserved_notification_is_queued_with_retry_configuration(): void
    {
        $this->assertQueuedNotificationConfiguration(
            MeetingReservedNotification::class
        );
    }

    public function test_meeting_canceled_notification_is_queued_with_retry_configuration(): void
    {
        $this->assertQueuedNotificationConfiguration(
            MeetingCanceledNotification::class
        );
    }

    public function test_chat_message_event_uses_asynchronous_broadcasting(): void
    {
        $reflection = new ReflectionClass(ChatMessageSent::class);

        $this->assertTrue(
            $reflection->implementsInterface(ShouldBroadcast::class)
        );

        $this->assertFalse(
            $reflection->implementsInterface(ShouldBroadcastNow::class)
        );

        $event = $reflection->newInstanceWithoutConstructor();

        $this->assertSame(3, $event->tries);
        $this->assertSame([10, 30], $event->backoff);
    }

    public function test_coach_assignment_listener_uses_expected_queue_configuration(): void
    {
        $reflection = new ReflectionClass(
            SyncChatMembersOnCoachAssignmentChanged::class
        );

        $this->assertTrue(
            $reflection->implementsInterface(ShouldQueue::class)
        );

        $listener = $reflection->newInstanceWithoutConstructor();

        $this->assertSame('database', $listener->queue);
        $this->assertTrue($listener->afterCommit);
        $this->assertSame(3, $listener->tries);
        $this->assertSame([10, 30], $listener->backoff());
    }

    public function test_meeting_reminder_job_uses_expected_queue_configuration(): void
    {
        $job = new SendMeetingReminderJob(
            meetingId: (string) Str::ulid(),
            window: 'eve',
        );

        $this->assertInstanceOf(ShouldQueue::class, $job);
        $this->assertTrue($job->afterCommit);
        $this->assertSame(3, $job->tries);
        $this->assertSame([10, 30], $job->backoff());
    }

    /**
     * @param class-string $notificationClass
     */
    private function assertQueuedNotificationConfiguration(
        string $notificationClass,
    ): void {
        $reflection = new ReflectionClass($notificationClass);

        $this->assertTrue(
            $reflection->implementsInterface(ShouldQueue::class)
        );

        $notification = $reflection->newInstanceWithoutConstructor();

        $this->assertSame(3, $notification->tries);
        $this->assertSame([10, 30], $notification->backoff());

        $constructor = $reflection->getConstructor();

        $this->assertNotNull($constructor);

        $arguments = [];

        foreach ($constructor->getParameters() as $parameter) {
            $modelClass = $parameter->getType()->getName();

            $arguments[] = new $modelClass;
        }

        $initializedNotification = $reflection->newInstanceArgs(
            $arguments
        );

        $this->assertTrue($initializedNotification->afterCommit);
    }
}
