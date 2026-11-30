<?php

declare(strict_types=1);

namespace App\Jobs;

use App\UseCases\Announcement\SendAnnouncementAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class SendAnnouncementDeliveryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly string $deliveryId,
        public readonly string $channel,
    ) {
        if (! in_array($channel, ['database', 'mail'], true)) {
            throw new \InvalidArgumentException('不正な通知チャネルです。');
        }

        $queue = Queue::connection();

        // 同一DB接続のdatabaseキューでは、配信履歴とJobを同一トランザクションで登録する。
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
    public function handle(SendAnnouncementAction $action): void
    {
        $action($this->deliveryId, $this->channel);
    }
}
