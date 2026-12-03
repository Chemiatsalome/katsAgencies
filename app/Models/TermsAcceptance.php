<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Evidence that a user expressly accepted a specific, immutable
 * LegalDocument version — either once at landlord registration (context
 * 'registration', like any ordinary account-level Terms acceptance), or
 * again when listing a specific property (context 'property_listing',
 * since "I own/have authority over this property" is a claim about that
 * one property, not a blanket platform acceptance — see the property
 * wizard's own Review-step checkbox). One immutable row per acceptance
 * event; never updated after creation, and nothing elsewhere in the app
 * queries this table to gate access to an existing account or property —
 * it is a record of what happened, not a live authorization check.
 */
#[Fillable(['user_id', 'legal_document_id', 'context', 'property_id', 'listing_initiated_at', 'version', 'accepted_at', 'ip_address', 'user_agent'])]
class TermsAcceptance extends Model
{
    public const CONTEXT_REGISTRATION = 'registration';

    public const CONTEXT_PROPERTY_LISTING = 'property_listing';

    protected function casts(): array
    {
        return [
            'accepted_at' => 'datetime',
            'listing_initiated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function legalDocument(): BelongsTo
    {
        return $this->belongsTo(LegalDocument::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /** Africa/Nairobi (or config('legal.display_timezone')) — storage stays UTC; the server, never the client, generated this value in the first place. */
    public function acceptedAtForDisplay(): ?\Illuminate\Support\Carbon
    {
        return $this->accepted_at?->copy()->timezone(config('legal.display_timezone', 'Africa/Nairobi'));
    }
}
