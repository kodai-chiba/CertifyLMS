<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use Illuminate\Support\Facades\DB;

final class SendAnnouncementAction
{
    /**
     * お知らせの配信対象者に通知を送信する。
     */
    public function __invoke(string $deliveryId, string $channel): void
    {
        $sentAtColumn = match ($channel) {
            'database' => 'database_sent_at',
            'mail' => 'mail_sent_at',
            default => throw new \InvalidArgumentException('不正な通知チャネルです。'),
        };

        $delivery = AnnouncementDelivery::query()->find($deliveryId);

        if ($delivery === null) {
            return;
        }

        $announcement = Announcement::query()->find($delivery->announcement_id);

        if ($announcement === null) {
            return;
        }

        $this->sendChannel(
            announcement: $announcement,
            deliveryId: $deliveryId,
            channel: $channel,
            sentAtColumn: $sentAtColumn,
        );

        $this->updateDispatchResult($announcement);
    }

    /**
     * 配信対象者の指定チャネルに通知を送信する。
     */
    private function sendChannel(
        Announcement $announcement,
        string $deliveryId,
        string $channel,
        string $sentAtColumn,
    ): void {
        DB::transaction(function () use (
            $announcement,
            $deliveryId,
            $channel,
            $sentAtColumn,
        ): void {
            $delivery = AnnouncementDelivery::query()
                ->whereKey($deliveryId)
                ->lockForUpdate()
                ->first();

            if (
                $delivery === null
                || $delivery->skipped_at !== null
                || $delivery->{$sentAtColumn} !== null
            ) {
                return;
            }

            $user = User::query()->find($delivery->user_id);

            if ($user === null) {
                // 配信待機中に削除されたユーザーは配信対象から除外する。
                $delivery->skipped_at = now();
                $delivery->save();

                return;
            }

            // 実際の通知送信が完了した後に配信履歴を更新する。
            $user->notifyNow(
                new AdminAnnouncementNotification($announcement),
                [$channel],
            );

            $delivery->{$sentAtColumn} = now();
            $delivery->save();
        });
    }

    /**
     * 配信完了件数と配信完了日時を更新する。
     */
    private function updateDispatchResult(Announcement $announcement): void
    {
        DB::transaction(function () use ($announcement): void {
            $lockedAnnouncement = Announcement::query()
                ->whereKey($announcement->id)
                ->lockForUpdate()
                ->first();

            if ($lockedAnnouncement === null) {
                return;
            }

            $deliveries = AnnouncementDelivery::query()
                ->where('announcement_id', $lockedAnnouncement->id);

            $targetCount = (clone $deliveries)->count();

            $completedCount = (clone $deliveries)
                ->whereNull('skipped_at')
                ->whereNotNull('database_sent_at')
                ->whereNotNull('mail_sent_at')
                ->count();

            $skippedCount = (clone $deliveries)
                ->whereNotNull('skipped_at')
                ->count();

            $lockedAnnouncement->dispatched_count = $completedCount;

            if (
                $completedCount + $skippedCount === $targetCount
                && $lockedAnnouncement->dispatched_at === null
            ) {
                $lockedAnnouncement->dispatched_at = now();
            }

            $lockedAnnouncement->save();
        });
    }
}
