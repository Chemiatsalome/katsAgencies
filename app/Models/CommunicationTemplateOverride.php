<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A customisation of one communication template, for one channel, at one
 * scope — see this table's own migration docblock for the full
 * platform/landlord precedence model. Never read directly by a delivery
 * path; always go through CommunicationTemplateService::resolve(), which
 * also applies the code default when no row exists here at all.
 */
#[Fillable(['template_key', 'scope', 'landlord_id', 'channel', 'subject', 'content', 'content_hash', 'created_by', 'updated_by'])]
class CommunicationTemplateOverride extends Model
{
    use LogsActivity;

    public const SCOPE_PLATFORM = 'platform';

    public const SCOPE_LANDLORD = 'landlord';

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['template_key', 'scope', 'landlord_id', 'channel']);
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(User::class, 'landlord_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopePlatform(Builder $query): Builder
    {
        return $query->where('scope', self::SCOPE_PLATFORM);
    }

    public function scopeForLandlord(Builder $query, int $landlordId): Builder
    {
        return $query->where('scope', self::SCOPE_LANDLORD)->where('landlord_id', $landlordId);
    }

    public function scopeForTemplate(Builder $query, string $templateKey, string $channel): Builder
    {
        return $query->where('template_key', $templateKey)->where('channel', $channel);
    }

    public function verifyIntegrity(): bool
    {
        return $this->content_hash === hash('sha256', (string) $this->content);
    }
}
