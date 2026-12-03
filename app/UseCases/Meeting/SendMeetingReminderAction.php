<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Meeting;
use App\Models\MeetingReminderDelivery;
use App\Models\User;
use App\Notifications\MeetingReminderNotification;
use Illuminate\Support\Facades\DB;
use Throwable;

final class SendMeetingReminderAction
{
    /**
     * 指定された面談のリマインダーを送信する。
     *
     * @return int 送信が完了した通知チャンネルの数
     */
    public function __invoke(Meeting $meeting, string $window): int
    {
        if (! in_array($window, ['eve', 'one_hour_before'], true)) {
            throw new \InvalidArgumentException('不正な通知タイミングです。');
        }

        $sentCount = 0;
        $firstException = null;

        foreach ([
            UserRole::Student,
            UserRole::Coach,
        ] as $role) {
            foreach ([
                'database' => 'database_sent_at',
                'mail' => 'mail_sent_at',
            ] as $channel => $sentAtColumn) {
                try {
                    $sentCount += DB::transaction(function () use (
                        $meeting,
                        $window,
                        $role,
                        $channel,
                        $sentAtColumn,
                    ): int {
                        $lockedMeeting = Meeting::query()
                            ->whereKey($meeting->id)
                            ->lockForUpdate()
                            ->first();

                        if (
                            $lockedMeeting === null
                            || $lockedMeeting->status !== MeetingStatus::Reserved
                            || $lockedMeeting->scheduled_at->lte(now())
                        ) {
                            return 0;
                        }

                        // 日付をまたいだ場合は前日リマインダーを送信しない。
                        if (
                            $window === 'eve'
                            && ! $lockedMeeting->scheduled_at->isTomorrow()
                        ) {
                            return 0;
                        }

                        $userId = match ($role) {
                            UserRole::Student => $lockedMeeting->student_id,
                            UserRole::Coach => $lockedMeeting->coach_id,
                        };

                        return $this->sendToUser(
                            meeting: $lockedMeeting,
                            userId: $userId,
                            role: $role,
                            window: $window,
                            channel: $channel,
                            sentAtColumn: $sentAtColumn,
                        );
                    });
                } catch (Throwable $exception) {
                    report($exception);

                    $firstException ??= $exception;
                }
            }
        }

        // 他のチャネルへの配信を試行した後、Jobをリトライさせる。
        if ($firstException !== null) {
            throw $firstException;
        }

        return $sentCount;
    }

    /**
     * 通知先ごとの配信処理。
     *
     * 呼び出し元のチャネル単位のトランザクション内で実行する。
     */
    private function sendToUser(
        Meeting $meeting,
        string $userId,
        UserRole $role,
        string $window,
        string $channel,
        string $sentAtColumn,
    ): int {
        $user = User::query()
            ->whereKey($userId)
            ->where('role', $role->value)
            ->where('status', UserStatus::InProgress->value)
            ->first();

        if ($user === null) {
            return 0;
        }

        $delivery = MeetingReminderDelivery::query()
            ->firstOrCreate([
                'meeting_id' => $meeting->id,
                'user_id' => $user->id,
                'window' => $window,
            ]);

        $delivery = MeetingReminderDelivery::query()
            ->whereKey($delivery->id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($delivery->{$sentAtColumn} !== null) {
            return 0;
        }

        // 通知失敗時は例外を伝播させ、該当チャネルのみロールバックする。
        $user->notify(new MeetingReminderNotification(
            meeting: $meeting,
            window: $window,
            channels: [$channel],
        ));

        $delivery->{$sentAtColumn} = now();
        $delivery->save();

        return 1;
    }
}
