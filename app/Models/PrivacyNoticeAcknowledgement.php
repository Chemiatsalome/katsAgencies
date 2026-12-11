<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Evidence that a user was shown, and acknowledged having read, a specific,
 * immutable Privacy Policy LegalDocument version — at registration or at
 * property-listing time, mirroring TermsAcceptance's own two contexts.
 *
 * Deliberately NOT a TermsAcceptance row, and deliberately never treated
 * anywhere in this app as consent to any specific personal-data processing
 * activity. A Privacy Policy explains how personal data is processed; it is
 * a *notice*, not a contract the user negotiates, and ticking an
 * "acknowledge the Privacy Policy" checkbox is not the same legal act as
 * consenting to a particular use of personal data under the Data
 * Protection Act, 2019. Where that Act actually requires consent for some
 * specific processing activity, that consent must be captured separately,
 * at the point that processing actually happens, by whatever feature
 * performs it — never inferred from the existence of a row here.
 *
 * One immutable row per acknowledgement event; never updated after
 * creation, and nothing elsewhere in the app queries this table to gate
 * access to an existing account or property.
 */
#[Fillable(['user_id', 'legal_document_id', 'context', 'property_id', 'version', 'acknowledged_at', 'ip_address', 'user_agent'])]
class PrivacyNoticeAcknowledgement extends Model
{
    public const CONTEXT_REGISTRATION = 'registration';

    public const CONTEXT_PROPERTY_LISTING = 'property_listing';

    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'datetime',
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

    /** Africa/Nairobi (or config('legal.display_timezone')) — storage stays UTC; the server, never the client, generated this value. */
    public function acknowledgedAtForDisplay(): ?\Illuminate\Support\Carbon
    {
        return $this->acknowledged_at?->copy()->timezone(config('legal.display_timezone', 'Africa/Nairobi'));
    }
}
