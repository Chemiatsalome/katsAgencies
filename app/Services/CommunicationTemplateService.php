<?php

namespace App\Services;

use App\Models\CommunicationTemplateOverride;
use App\Models\User;
use App\Support\CommunicationPlainTextSanitizer;
use App\Support\CommunicationTemplateCatalog;
use App\Support\LegalDocumentSanitizer;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * The single place every integrated communication delivery path asks "what
 * should this message actually say?" — see CommunicationTemplateCatalog's
 * own docblock for the catalogue/override split this builds on.
 *
 * Resolution order for a landlord-overridable template: that landlord's
 * own override -> the platform-wide override an administrator has set ->
 * the original code default in the catalogue. A platform_only template
 * only ever has a platform override (no $landlordId is ever passed for
 * one) or the code default. A protected template never reaches
 * resolve()/saveOverride() at all — callers that need its (fixed) wording
 * read CommunicationTemplateCatalog::find() directly and are expected to
 * never let a user edit it.
 */
class CommunicationTemplateService
{
    /**
     * Renders a template for actual delivery. $tokens must already contain
     * every variable this call site can resolve — this method never
     * invents a value. If, after interpolation, the OVERRIDE content still
     * contains an unresolved token (an admin/landlord referenced a
     * variable this event can't supply, or a required one the caller
     * forgot), the override is treated as broken for this send and this
     * method falls back to the validated code default instead — a
     * misleading half-rendered message must never reach a recipient (task
     * requirement), and the failure is logged without recipient/content
     * detail.
     *
     * @return array{subject: ?string, content: string}
     */
    public function resolve(string $key, string $channel, array $tokens, ?int $landlordId = null): array
    {
        $definition = CommunicationTemplateCatalog::find($key);

        if (! $definition || $definition['scope'] === CommunicationTemplateCatalog::SCOPE_PROTECTED) {
            throw new InvalidArgumentException("\"{$key}\" is not a resolvable communication template.");
        }

        $override = $this->activeOverride($key, $channel, $landlordId);

        if ($override) {
            $rendered = [
                'subject' => $override->subject !== null ? $this->interpolate($override->subject, $tokens) : null,
                'content' => $this->interpolate($override->content, $tokens),
            ];

            if (! $this->fullyResolved($rendered['content']) || ($rendered['subject'] !== null && ! $this->fullyResolved($rendered['subject']))) {
                Log::warning('Communication template override produced an unresolved placeholder; falling back to the default.', [
                    'template_key' => $key, 'channel' => $channel, 'override_id' => $override->id,
                ]);
            } else {
                return $rendered;
            }
        }

        return [
            'subject' => $definition['default_subject'] !== null ? $this->interpolate($definition['default_subject'], $tokens) : null,
            'content' => $this->interpolate($definition['default_content'], $tokens),
        ];
    }

    /** The active override row for this key/channel, landlord's own if it has one, else the platform one — or null for "use the code default." */
    public function activeOverride(string $key, string $channel, ?int $landlordId): ?CommunicationTemplateOverride
    {
        if ($landlordId) {
            $landlordRow = CommunicationTemplateOverride::forLandlord($landlordId)->forTemplate($key, $channel)->first();
            if ($landlordRow) {
                return $landlordRow;
            }
        }

        return CommunicationTemplateOverride::platform()->forTemplate($key, $channel)->first();
    }

    /**
     * Saves an admin or landlord customisation. Rejects an unsupported
     * variable and a content that omits a mandatory variable outright —
     * both block the save itself (not just a later send), per the task's
     * explicit "prevent saving templates that omit mandatory transactional
     * or security information."
     */
    public function saveOverride(
        string $key,
        string $channel,
        string $scope,
        ?int $landlordId,
        ?string $subject,
        string $content,
        User $actor,
    ): CommunicationTemplateOverride {
        $definition = $this->guardEditable($key, $channel);

        if ($definition['editor_type'] === 'html') {
            // HTMLPurifier percent-encodes "{{"/"}}" inside a URI attribute
            // (e.g. href="{{login_url}}") because it isn't a valid URI on its
            // own, which would silently and permanently break any variable
            // placed inside a link — swap each {{token}} for a plain
            // alphanumeric placeholder before sanitising, then restore the
            // literal {{token}} afterwards, so a token survives HTML
            // sanitisation wherever it is used, not just in plain text.
            [$protected, $map] = $this->protectTokensForSanitization($content);
            $content = strtr(LegalDocumentSanitizer::clean($protected), $map);
        } else {
            $content = CommunicationPlainTextSanitizer::clean($content);
        }

        $subject = $subject !== null ? trim(CommunicationPlainTextSanitizer::clean($subject)) : null;

        $issues = $this->readinessIssues($key, $content, $subject);
        if ($issues !== []) {
            throw new InvalidArgumentException(implode(' ', $issues));
        }

        $override = CommunicationTemplateOverride::updateOrCreate(
            ['template_key' => $key, 'scope' => $scope, 'landlord_id' => $landlordId, 'channel' => $channel],
            [
                'subject' => $subject,
                'content' => $content,
                'content_hash' => hash('sha256', $content),
                'updated_by' => $actor->id,
            ]
        );

        if ($override->wasRecentlyCreated) {
            $override->forceFill(['created_by' => $actor->id])->save();
        }

        activity()
            ->causedBy($actor)
            ->performedOn($override)
            ->event($override->wasRecentlyCreated ? 'customised' : 'customisation_updated')
            ->log("Customised the {$channel} content for \"{$definition['label']}\".");

        return $override->refresh();
    }

    public function restoreDefault(string $key, string $channel, string $scope, ?int $landlordId, User $actor): void
    {
        $definition = $this->guardEditable($key, $channel);

        $override = CommunicationTemplateOverride::query()
            ->where('template_key', $key)->where('channel', $channel)
            ->where('scope', $scope)->where('landlord_id', $landlordId)
            ->first();

        if (! $override) {
            return;
        }

        activity()
            ->causedBy($actor)
            ->performedOn($override)
            ->event('restored_default')
            ->log("Restored the default {$channel} content for \"{$definition['label']}\".");

        $override->delete();
    }

    /**
     * @return string[] empty when the content is safe to save/publish.
     *                   Not a legal/content-quality check — purely
     *                   "every variable this references is one the event
     *                   can actually resolve, and every variable the
     *                   event requires is actually present."
     */
    public function readinessIssues(string $key, string $content, ?string $subject = null): array
    {
        $definition = CommunicationTemplateCatalog::find($key);
        if (! $definition) {
            return ["Unknown communication template \"{$key}\"."];
        }

        $known = array_keys($definition['variables']);
        $required = array_keys(array_filter($definition['variables'], fn (array $v) => $v['required']));

        $issues = [];
        $haystack = $content.' '.($subject ?? '');

        $used = $this->tokensIn($haystack);
        $unknown = array_diff($used, $known);
        if ($unknown !== []) {
            $issues[] = 'Unrecognised variable(s) that will never be replaced: '.implode(', ', array_map(fn ($t) => '{{'.$t.'}}', $unknown)).'.';
        }

        $missingRequired = array_diff($required, $used);
        if ($missingRequired !== []) {
            $issues[] = 'Missing required variable(s): '.implode(', ', array_map(fn ($t) => '{{'.$t.'}}', $missingRequired)).'.';
        }

        if (trim($content) === '') {
            $issues[] = 'The message content cannot be empty.';
        }

        return $issues;
    }

    /** Live preview using fictional sample data — never a real tenant/landlord's data. */
    public function previewRender(string $key, string $channel, string $content, ?string $subject, array $sampleTokens): array
    {
        return [
            'subject' => $subject !== null ? $this->interpolate($subject, $sampleTokens) : null,
            'content' => $this->interpolate($content, $sampleTokens),
        ];
    }

    private function guardEditable(string $key, string $channel): array
    {
        $definition = CommunicationTemplateCatalog::find($key);

        if (! $definition) {
            throw new InvalidArgumentException("Unknown communication template \"{$key}\".");
        }

        if ($definition['scope'] === CommunicationTemplateCatalog::SCOPE_PROTECTED) {
            throw new RuntimeException("\"{$definition['label']}\" is a protected system communication and cannot be customised.");
        }

        // 'all' is the synthetic single storage channel every 'plain' editor_type
        // template is saved/resolved under (see Manager::storageChannel()) — it
        // is never itself one of the definition's real delivery channels, so it
        // is always accepted; only a real per-channel value (used for 'html'
        // templates, stored as 'email') is checked against the definition.
        if ($channel !== 'all' && ! in_array($channel, $definition['channels'], true)) {
            throw new InvalidArgumentException("\"{$definition['label']}\" is not sent over the \"{$channel}\" channel.");
        }

        return $definition;
    }

    /** @return string[] distinct {{token}} names found in $content */
    private function tokensIn(string $content): array
    {
        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $content, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }

    /** @return array{0: string, 1: array<string, string>} [content with placeholders, placeholder => original {{token}} map] */
    private function protectTokensForSanitization(string $content): array
    {
        $map = [];
        $protected = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function ($matches) use (&$map) {
            $placeholder = 'zzctvartoken'.count($map).'zz';
            $map[$placeholder] = '{{'.$matches[1].'}}';

            return $placeholder;
        }, $content);

        return [$protected, $map];
    }

    private function fullyResolved(string $rendered): bool
    {
        return ! preg_match('/\{\{\s*[a-z_]+\s*\}\}/', $rendered);
    }

    /** @param array<string, mixed> $tokens */
    private function interpolate(string $content, array $tokens): string
    {
        return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function ($matches) use ($tokens) {
            return array_key_exists($matches[1], $tokens) ? (string) $tokens[$matches[1]] : $matches[0];
        }, $content);
    }
}
