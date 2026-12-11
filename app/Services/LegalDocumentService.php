<?php

namespace App\Services;

use App\Models\LegalDocument;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;

/**
 * Admin Legal & Compliance module: draft/edit/preview a legal document
 * version, then publish it as an explicit, separately-confirmed action
 * (Section 2: "prevent accidental publication"). Authorization
 * (legal.manage) is checked by the calling Livewire component, the same
 * split AnnouncementService uses — this class only enforces the
 * draft/published state machine and records the audit trail.
 */
class LegalDocumentService
{
    public function createDraft(string $type, string $version, string $content, \DateTimeInterface|string $effectiveDate, User $author): LegalDocument
    {
        $this->guardType($type);
        $this->guardVersionIsUnique($type, $version);

        $document = LegalDocument::createDraft($type, $version, $content, $effectiveDate, $author->id);

        activity()
            ->causedBy($author)
            ->performedOn($document)
            ->event('drafted')
            ->log("Drafted {$this->typeLabel($type)} version {$version}.");

        return $document;
    }

    public function updateDraft(LegalDocument $document, string $version, string $content, \DateTimeInterface|string $effectiveDate, User $editor): LegalDocument
    {
        if (! $document->isDraft()) {
            throw new RuntimeException('Only a draft version can be edited — publish a new version instead of changing a published one.');
        }

        if ($version !== $document->version) {
            $this->guardVersionIsUnique($document->type, $version);
        }

        $document->updateDraftContent($version, $content, $effectiveDate);

        activity()
            ->causedBy($editor)
            ->performedOn($document)
            ->event('draft_updated')
            ->log("Updated draft {$this->typeLabel($document->type)} version {$document->version}.");

        return $document->refresh();
    }

    /** Never allowed once published — a draft can be discarded freely, since nobody has ever seen it on a public page or accepted it. */
    public function discardDraft(LegalDocument $document, User $admin): void
    {
        if (! $document->isDraft()) {
            throw new RuntimeException('Only a draft version can be discarded — a published version is permanent.');
        }

        activity()
            ->causedBy($admin)
            ->performedOn($document)
            ->event('draft_discarded')
            ->log("Discarded draft {$this->typeLabel($document->type)} version {$document->version}.");

        $document->delete();
    }

    /**
     * The explicit publish action itself — the Livewire component's own
     * wire:confirm on the triggering button is what actually satisfies
     * "prevent accidental publication through explicit confirmation";
     * this method is the validation layer behind it.
     */
    public function publish(LegalDocument $document, User $publisher): LegalDocument
    {
        if (! $document->isDraft()) {
            throw new RuntimeException('This version has already been published.');
        }

        if (trim((string) $document->content) === '') {
            throw new InvalidArgumentException('A document with no content cannot be published.');
        }

        $document->publishDraft($publisher->id);

        activity()
            ->causedBy($publisher)
            ->performedOn($document)
            ->event('published')
            ->log("Published {$this->typeLabel($document->type)} version {$document->version}, effective {$document->effective_date->toDateString()}.");

        return $document->refresh();
    }

    private function guardType(string $type): void
    {
        if (! array_key_exists($type, LegalDocument::types())) {
            throw new InvalidArgumentException("Unknown legal document type: {$type}");
        }
    }

    /** The table already has a DB-level unique(type, version) constraint — this is the friendlier, pre-flight check the admin UI shows as a validation error instead of a raw SQL exception. */
    private function guardVersionIsUnique(string $type, string $version): void
    {
        $exists = LegalDocument::ofType($type)->where('version', $version)->exists();

        if ($exists) {
            throw new InvalidArgumentException("Version \"{$version}\" already exists for this document type — choose a different version identifier.");
        }
    }

    private function typeLabel(string $type): string
    {
        return LegalDocument::types()[$type] ?? $type;
    }
}
