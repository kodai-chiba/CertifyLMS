<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnnouncementDelivery extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'announcement_id',
        'user_id',
        'database_sent_at',
        'mail_sent_at',
        'database_queued_at',
        'mail_queued_at',
        'skipped_at',
    ];

    protected $casts = [
        'database_sent_at' => 'datetime',
        'mail_sent_at' => 'datetime',
        'database_queued_at' => 'datetime',
        'mail_queued_at' => 'datetime',
        'skipped_at' => 'datetime',
    ];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
