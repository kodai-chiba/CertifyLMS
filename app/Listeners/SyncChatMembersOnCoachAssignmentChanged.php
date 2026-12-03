<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\CertificationCoachAttached;
use App\Events\CertificationCoachDetached;
use App\Services\ChatMemberSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * 担当コーチ集合の追加 / 解除イベントを受けて、該当資格に紐づく全 ChatRoom の参加者を同期する。
 *
 * 受講登録時点で担当コーチが 0 件だった ChatRoom にも後追いでメンバー追加する責務を持つ。
 * 解除側は ChatMember を削除しないが(過去履歴保持)、本リスナーで再 sync を回せば残ったメンバーの整合は崩れない。
 */
final class SyncChatMembersOnCoachAssignmentChanged implements ShouldQueue
{
    public string $queue = 'database';

    public bool $afterCommit = true;

    public int $tries = 3;

    public function __construct(
        private readonly ChatMemberSyncService $sync,
    ) {}

    /**
     * リトライまでの待機時間（秒）。
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(CertificationCoachAttached|CertificationCoachDetached $event): void
    {
        $this->sync->syncForCertification($event->certification);
    }
}
