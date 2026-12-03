<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Admin Communication Centre — see the migration's own docblock for the
 * draft/publish/notice-period relationship. A row is never notified to
 * anyone, and never starts the subscription notice period, until
 * AnnouncementService::publish() actually runs — status alone (not the
 * presence of a scheduled_at) is authoritative for that.
 */
class Announcement extends Model
{
    use HasFactory;

    protected $fillable = [
        'title', 'body', 'type', 'status', 'target_type', 'target_segment', 'target_landlord_ids',
        'channels', 'requires_acknowledgement', 'is_dashboard_banner',
        'starts_notice_period', 'notice_period_months', 'scheduled_at',
        'published_at', 'archived_at', 'revision_of_id', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'channels' => 'array',
        'target_landlord_ids' => 'array',
        'requires_acknowledgement' => 'boolean',
        'is_dashboard_banner' => 'boolean',
        'starts_notice_period' => 'boolean',
        'scheduled_at' => 'datetime',
        'published_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published');
    }

    public function scopeDueToPublish(Builder $query): Builder
    {
        return $query->where('status', 'scheduled')->where('scheduled_at', '<=', now());
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(AnnouncementRecipient::class);
    }

    public function revisionOf(): BelongsTo
    {
        return $this->belongsTo(Announcement::class, 'revision_of_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(Announcement::class, 'revision_of_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Any recipient whose email delivery outcome is a confirmed failure.
     * in_app has no delivery_status at all (NotificationService marks it
     * 'sent' unconditionally — it's just a database row, nothing to fail
     * submitting to) so only the email channel can ever fail here.
     */
    public function hasFailedDeliveries(): bool
    {
        return $this->recipients()
            ->whereHas('emailNotification', fn ($q) => $q->where('delivery_status', 'failed'))
            ->exists();
    }
}
