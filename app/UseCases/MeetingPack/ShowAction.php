<?php

declare(strict_types=1);

namespace App\UseCases\MeetingPack;

use App\Models\MeetingPack;

final class ShowAction
{
    public function __invoke(MeetingPack $plan): MeetingPack
    {
        return $plan->load([
            'createdBy',
            'updatedBy',
            'payments' => fn ($query) => $query
                ->with('user')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(20),
        ]);
    }
}
