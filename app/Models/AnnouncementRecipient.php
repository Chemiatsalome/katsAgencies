<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnnouncementRecipient extends Model
{
    protected $fillable = [
        'announcement_id', 'user_id', 'in_app_notification_id', 'email_notification_id', 'acknowledged_at',
    ];

    protected $casts = [
        'acknowledged_at' => 'datetime',
    ];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inAppNotification(): BelongsTo
    {
        return $this->belongsTo(AppNotification::class, 'in_app_notification_id');
    }

    public function emailNotification(): BelongsTo
    {
        return $this->belongsTo(AppNotification::class, 'email_notification_id');
    }
}
