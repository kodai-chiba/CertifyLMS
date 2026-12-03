<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class DispatchAnnouncementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly string $announcementId,
    ) {
        $queue = Queue::connection();

        // 同一DB接続のdatabaseキューでは、お知らせとJobを同一トランザクションで登録する。
        if ($queue instanceof DatabaseQueue && $queue->getDatabase() === DB::connection()) {
            $this->beforeCommit();
        } else {
            $this->afterCommit();
        }
    }

    /**
     * リトライまでの待機時間（秒）。
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30];
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $announcement = Announcement::query()->find($this->announcementId);

        if ($announcement === null) {
            return;
        }

        $deliveries = AnnouncementDelivery::query()
            ->where('announcement_id', $announcement->id);

        // 配信対象者が存在しない場合は配信完了として扱う。
        if (! (clone $deliveries)->exists()) {
            Announcement::query()
                ->whereKey($announcement->id)
                ->whereNull('dispatched_at')
                ->update([
                    'dispatched_count' => 0,
                    'dispatched_at' => now(),
                ]);

            return;
        }

        $deliveries->chunkById(100, function ($deliveries): void {
            foreach ($deliveries as $delivery) {
                foreach ([
                    'database' => 'database_queued_at',
                    'mail' => 'mail_queued_at',
                ] as $channel => $queuedAtColumn) {
                    $this->queueDelivery(
                        deliveryId: $delivery->id,
                        channel: $channel,
                        queuedAtColumn: $queuedAtColumn,
                    );
                }
            }
        });
    }

    /**
     * 配信対象者の指定チャネルのJobを登録する。
     */
    private function queueDelivery(
        string $deliveryId,
        string $channel,
        string $queuedAtColumn,
    ): void {
        DB::transaction(function () use (
            $deliveryId,
            $channel,
            $queuedAtColumn,
        ): void {
            $delivery = AnnouncementDelivery::query()
                ->whereKey($deliveryId)
                ->lockForUpdate()
                ->first();

            if (
                $delivery === null
                || $delivery->skipped_at !== null
                || $delivery->{$queuedAtColumn} !== null
            ) {
                return;
            }

            // Jobの登録とキュー投入履歴の更新を同一トランザクションで処理する。
            Bus::dispatch(new SendAnnouncementDeliveryJob(
                deliveryId: $delivery->id,
                channel: $channel,
            ));

            $delivery->{$queuedAtColumn} = now();
            $delivery->save();
        });
    }
}
