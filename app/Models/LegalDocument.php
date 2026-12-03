<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One row per published (or drafted) version of a legal document — Terms
 * and Conditions, Privacy Policy. A published row is treated as immutable
 * everywhere in this app: nothing here ever updates a published row's own
 * content/effective_date/contracting_entity once set, and the only
 * supported way to change wording, the effective date, or the contracting
 * entity is to publish() a brand new version. This is what makes a
 * TermsAcceptance a reliable historical record — it always points at the
 * exact row the user actually saw, which can never retroactively change
 * under it.
 *
 * contracting_entity is a *frozen snapshot* of config('legal.*') taken at
 * the moment publish() runs, not a live reference — see config/legal.php's
 * own docblock. Updating the config later (e.g. the Section 8 transition to
 * an independently registered company) never rewrites what an already-
 * published document says about who the contracting party was; it only
 * changes what the *next* publish() call snapshots.
 */
#[Fillable(['type', 'version', 'effective_date', 'published_at', 'content', 'contracting_entity', 'status', 'content_hash', 'created_by'])]
class LegalDocument extends Model
{
    public const TYPE_TERMS = 'terms';

    public const TYPE_PRIVACY_POLICY = 'privacy_policy';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'published_at' => 'datetime',
            'contracting_entity' => 'array',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function acceptances(): HasMany
    {
        return $this->hasMany(TermsAcceptance::class);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * The one currently-live published version of a given document type —
     * what every new registration/listing acceptance is checked against,
     * and what a changed-version-mid-workflow comparison (Section 5) is
     * checked against.
     */
    public static function current(string $type): ?self
    {
        return static::published()->ofType($type)->latest('effective_date')->latest('id')->first();
    }

    /**
     * Publishes a new, immutable version. $effectiveDate is explicitly
     * passed, not defaulted to "now" — Section 3 is explicit that the
     * effective date must be configurable at publish time, never
     * dynamically whatever day a user happens to load the page.
     *
     * Snapshots config('legal.*') into contracting_entity at this exact
     * moment — see this class's own docblock for why that snapshot, once
     * taken, is never re-read live again.
     */
    public static function publish(string $type, string $version, string $content, \DateTimeInterface|string $effectiveDate, ?int $createdBy = null): self
    {
        $contractingEntity = [
            'platform_name' => config('legal.platform_name'),
            'business_name' => config('legal.business_name'),
            'proprietor' => config('legal.proprietor'),
            'registration_number' => config('legal.registration_number'),
            'registration_date' => config('legal.registration_date'),
            'legal_structure' => config('legal.legal_structure'),
            'business_address' => config('legal.business_address'),
            'postal_address' => config('legal.postal_address'),
            'website' => config('legal.website'),
            'jurisdiction' => config('legal.jurisdiction'),
        ];

        return static::create([
            'type' => $type,
            'version' => $version,
            'effective_date' => $effectiveDate,
            'published_at' => now(),
            'content' => $content,
            'contracting_entity' => $contractingEntity,
            'status' => self::STATUS_PUBLISHED,
            'content_hash' => hash('sha256', $content),
            'created_by' => $createdBy,
        ]);
    }

    /** Re-derives the hash from this row's own current content, to verify nothing has drifted from what was recorded at publish time. */
    public function verifyIntegrity(): bool
    {
        return $this->content_hash === hash('sha256', (string) $this->content);
    }

    /**
     * Interpolates {{platform_name}}-style tokens in `content` against
     * THIS row's own frozen contracting_entity snapshot (plus its own
     * version/effective_date) — never against the live config('legal.*')
     * values, which may have since changed. This is what lets the stored
     * content reference business details inline (matching how a real
     * legal document actually reads) while still being accurate for every
     * version forever, including after Section 8's eventual business
     * transition.
     */
    public function renderedContent(): string
    {
        $tokens = array_merge($this->contracting_entity ?? [], [
            'version' => $this->version,
            'effective_date' => $this->effectiveDateForDisplay()->format('d F Y'),
        ]);

        return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function ($matches) use ($tokens) {
            return $tokens[$matches[1]] ?? $matches[0];
        }, (string) $this->content);
    }

    /** Africa/Nairobi (or config('legal.display_timezone')) — storage stays UTC; see config/legal.php's own docblock. */
    public function effectiveDateForDisplay(): \Illuminate\Support\Carbon
    {
        return $this->effective_date->copy()->timezone(config('legal.display_timezone', 'Africa/Nairobi'));
    }
}
