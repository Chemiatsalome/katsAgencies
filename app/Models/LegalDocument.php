<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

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
#[Fillable(['type', 'version', 'effective_date', 'published_at', 'content', 'contracting_entity', 'status', 'content_hash', 'created_by', 'published_by'])]
class LegalDocument extends Model
{
    use LogsActivity;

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

    /**
     * The document types the admin Legal & Compliance UI offers today.
     * Adding a future type (Section 2: "future legal document types where
     * appropriate") is one new entry here plus a TYPE_* constant — nothing
     * else in this model, LegalDocumentService, or the admin UI's version
     * history/draft editor is type-specific.
     *
     * @return array<string, string>
     */
    public static function types(): array
    {
        return [
            self::TYPE_TERMS => 'Terms and Conditions',
            self::TYPE_PRIVACY_POLICY => 'Privacy Policy',
        ];
    }

    // Explicit custom events (drafted/updated/published) are logged by
    // LegalDocumentService at the point each action actually happens — see
    // that class — rather than relying only on this generic dirty-diff,
    // because "a new draft was created" / "this draft was published" are
    // the audit-trail facts that actually matter, the same reasoning
    // Document's own LogsActivity usage documents.
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['type', 'version', 'status', 'effective_date', 'published_at']);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The administrator who actually clicked Publish — distinct from creator(), who may only have authored the draft. Null for a draft, and for any version published before this distinction existed. */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function acceptances(): HasMany
    {
        return $this->hasMany(TermsAcceptance::class);
    }

    public function privacyAcknowledgements(): HasMany
    {
        return $this->hasMany(PrivacyNoticeAcknowledgement::class);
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

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /**
     * A sensible next version string for "start a revision from the
     * current published version" — the admin can always override it, so
     * this only has to be a reasonable default, never authoritative.
     * Bumps the minor component of the latest PUBLISHED version
     * ("1.2" -> "1.3"); falls back to appending ".1" for anything that
     * doesn't match the plain "major.minor" shape (e.g. a one-off
     * "1.2-rc"), and to "1.0" when this type has never been published.
     */
    public static function suggestNextVersion(string $type): string
    {
        $latest = static::published()->ofType($type)->latest('id')->first();

        if (! $latest) {
            return '1.0';
        }

        if (preg_match('/^(\d+)\.(\d+)$/', $latest->version, $m)) {
            return $m[1].'.'.((int) $m[2] + 1);
        }

        return $latest->version.'.1';
    }

    /** The one currently *effective* published version of a given document
     * type — what every new registration/listing acceptance is checked
     * against, what a changed-version-mid-workflow comparison (Section 5)
     * is checked against, and what the public legal page renders.
     *
     * Filtered to effective_date <= today, not just "latest published" —
     * the admin Legal & Compliance UI can publish a new version ahead of
     * time with a future effective date (Section 2: "publication and
     * effective dates" are tracked as two separate facts). Without this
     * filter, publishing ahead of time would make the new version live
     * immediately instead of on the date it's actually meant to take
     * effect. Every version in the database today has an effective_date
     * already in the past, so this is unobservable for existing data —
     * it only changes behaviour for a future-dated version, which is new.
     */
    public static function current(string $type): ?self
    {
        return static::published()->ofType($type)
            ->where('effective_date', '<=', now())
            ->latest('effective_date')->latest('id')->first();
    }

    /**
     * Frozen copy of config('legal.*') — see this class's own docblock for
     * why a published row's contracting_entity is a one-time snapshot,
     * never a live reference. Shared by the one-shot publish() below and
     * by LegalDocumentService::publish(), which snapshots at the moment an
     * existing draft is actually published rather than when it was first
     * drafted.
     *
     * @return array<string, mixed>
     */
    public static function snapshotContractingEntity(): array
    {
        return [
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
    }

    /**
     * Creates and publishes a new, immutable version in one step — used by
     * the LegalDocumentSeeder (Terms v1.2) and by direct/test publishing
     * where no separate draft review is needed. The admin Legal &
     * Compliance UI itself goes through the two-step createDraft() / then
     * LegalDocumentService::publish() path instead, so an administrator
     * can review and edit before the version becomes immutable — see
     * Section 2's "prevent accidental publication" requirement. $createdBy
     * is recorded as both author and publisher here, since one action by
     * one person did both.
     */
    public static function publish(string $type, string $version, string $content, \DateTimeInterface|string $effectiveDate, ?int $createdBy = null): self
    {
        return static::create([
            'type' => $type,
            'version' => $version,
            'effective_date' => $effectiveDate,
            'published_at' => now(),
            'content' => $content,
            'contracting_entity' => static::snapshotContractingEntity(),
            'status' => self::STATUS_PUBLISHED,
            'content_hash' => hash('sha256', $content),
            'created_by' => $createdBy,
            'published_by' => $createdBy,
        ]);
    }

    /**
     * Starts a new, freely-editable draft version — never shown on any
     * public page (see current()'s published()/effective_date filters) and
     * never counted as a real acceptance/acknowledgement record until
     * LegalDocumentService::publish() flips it to published. No
     * contracting_entity snapshot yet: that is only meaningful, and only
     * taken, at the moment of actual publication. $authorId is nullable
     * for a system-seeded starting draft (e.g. PrivacyPolicyDraftSeeder)
     * created before any real administrator account necessarily exists —
     * the admin Legal & Compliance UI itself always passes a real user id.
     */
    public static function createDraft(string $type, string $version, string $content, \DateTimeInterface|string $effectiveDate, ?int $authorId = null): self
    {
        return static::create([
            'type' => $type,
            'version' => $version,
            'effective_date' => $effectiveDate,
            'published_at' => null,
            'content' => $content,
            'contracting_entity' => [],
            'status' => self::STATUS_DRAFT,
            'content_hash' => hash('sha256', $content),
            'created_by' => $authorId,
            'published_by' => null,
        ]);
    }

    /**
     * Overwrites this draft's own editable fields in place — refused once
     * published, which is what actually makes a published row immutable
     * (see this class's own docblock). Re-hashes content so
     * verifyIntegrity() stays meaningful even while still a draft.
     */
    public function updateDraftContent(string $version, string $content, \DateTimeInterface|string $effectiveDate): void
    {
        abort_unless($this->isDraft(), 403, 'Only a draft version can be edited — publish a new version instead of changing a published one.');

        $this->update([
            'version' => $version,
            'content' => $content,
            'effective_date' => $effectiveDate,
            'content_hash' => hash('sha256', $content),
        ]);
    }

    /**
     * Flips this draft to published: takes the contracting_entity snapshot
     * now (not when the draft was first created — config('legal.*') may
     * have changed in the meantime), stamps published_at/published_by, and
     * from this point on the row is immutable (see this class's own
     * docblock; nothing calls update() on a published row's content again).
     */
    public function publishDraft(int $publishedBy): self
    {
        abort_unless($this->isDraft(), 403, 'This version has already been published.');

        $this->update([
            'status' => self::STATUS_PUBLISHED,
            'published_at' => now(),
            'published_by' => $publishedBy,
            'contracting_entity' => static::snapshotContractingEntity(),
            'content_hash' => hash('sha256', (string) $this->content),
        ]);

        return $this->refresh();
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
     *
     * A draft has no frozen snapshot yet (contracting_entity is `[]` until
     * publishDraft() runs — see createDraft()), so the admin-only preview
     * falls back to the *live* config('legal.*') values here only; once
     * published this branch is never taken again for that row, since
     * contracting_entity is populated from that point on.
     */
    public function renderedContent(): string
    {
        $entity = $this->contracting_entity ?: static::snapshotContractingEntity();

        return static::interpolate((string) $this->content, array_merge($entity, [
            'version' => $this->version,
            'effective_date' => $this->effectiveDateForDisplay()->format('d F Y'),
        ]));
    }

    /**
     * Live preview for content that isn't a saved row yet at all — the
     * admin editor's "Preview" tab (Section 4), shown while drafting
     * before the first Save Draft. Always against the CURRENT live
     * config('legal.*'), since there is no frozen snapshot to fall back
     * to and none should be implied; the real, permanent snapshot is only
     * ever taken at actual publish time (publishDraft()).
     */
    public static function previewRender(string $content, string $version = '', ?string $effectiveDate = null): string
    {
        $tokens = array_merge(static::snapshotContractingEntity(), [
            'version' => $version,
            'effective_date' => $effectiveDate
                ? \Illuminate\Support\Carbon::parse($effectiveDate)->format('d F Y')
                : '',
        ]);

        return static::interpolate($content, $tokens);
    }

    /** @param array<string, mixed> $tokens */
    private static function interpolate(string $content, array $tokens): string
    {
        return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function ($matches) use ($tokens) {
            return $tokens[$matches[1]] ?? $matches[0];
        }, $content);
    }

    /** Africa/Nairobi (or config('legal.display_timezone')) — storage stays UTC; see config/legal.php's own docblock. */
    public function effectiveDateForDisplay(): \Illuminate\Support\Carbon
    {
        return $this->effective_date->copy()->timezone(config('legal.display_timezone', 'Africa/Nairobi'));
    }
}
