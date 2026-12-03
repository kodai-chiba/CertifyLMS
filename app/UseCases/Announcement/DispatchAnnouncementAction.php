<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\DispatchAnnouncementJob;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DispatchAnnouncementAction
{
    /**
     * @param array<string, mixed> $data
     */
    public function __invoke(User $admin, array $data): Announcement
    {
        $targetType = AnnouncementTargetType::from($data['target_type']);

        $recipients = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value);

        if ($targetType === AnnouncementTargetType::Certification) {
            $recipients->whereHas('enrollments', function ($query) use ($data) {
                $query
                    ->where('certification_id', $data['target_certification_id'])
                    ->learning();
            });
        }

        if ($targetType === AnnouncementTargetType::User) {
            $recipients->whereKey($data['target_user_id']);
        }

        $recipientIds = $recipients->pluck('id');

        return DB::transaction(function () use ($admin, $data, $targetType, $recipientIds): Announcement {
            $announcement = Announcement::create([
                'title' => $data['title'],
                'body' => $data['body'],
                'target_type' => $targetType,
                'target_certification_id' => $targetType === AnnouncementTargetType::Certification
                    ? $data['target_certification_id']
                    : null,
                'target_user_id' => $targetType === AnnouncementTargetType::User
                    ? $data['target_user_id']
                    : null,
                'created_by' => $admin->id,
                'dispatched_count' => 0,
                'dispatched_at' => null,
            ]);

            // 配信操作時点の対象ユーザーを配信履歴として保持する。
            foreach ($recipientIds->chunk(100) as $chunk) {
                $now = now();

                $deliveries = $chunk->map(fn ($userId): array => [
                    'id' => (string) Str::ulid(),
                    'announcement_id' => $announcement->id,
                    'user_id' => $userId,
                    'database_sent_at' => null,
                    'mail_sent_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all();

                AnnouncementDelivery::query()->insert($deliveries);
            }

            // お知らせと配信対象者の登録完了後に配信Jobを実行する。
            Bus::dispatch(new DispatchAnnouncementJob(
                announcementId: $announcement->id,
            ));

            return $announcement;
        });
    }
}
