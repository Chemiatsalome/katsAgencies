<?php

namespace App\Livewire\Admin\Settings;

use App\Models\LegalDocument;
use App\Models\PrivacyNoticeAcknowledgement;
use App\Models\TermsAcceptance;
use App\Services\LegalDocumentService;
use App\Support\LegalDocumentTemplates;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;

/**
 * Admin → System Settings → Legal & Compliance. Embedded (not routed
 * directly) into Admin\Settings\Index's own "legal" tab — see that
 * component and its blade view.
 *
 * Two sub-views: "documents" (card overview, guided draft creation,
 * visual/HTML editor, publish-readiness review, and version history) and
 * "acceptances" (read-only visibility into who accepted/acknowledged
 * which version, when).
 *
 * The document lifecycle itself (draft/published immutability, version
 * uniqueness, author vs publisher, activity log) is unchanged from the
 * first Legal & Compliance pass — see LegalDocumentService and
 * LegalDocument. Everything in this file is the administrator-experience
 * layer the business asked for on top of that: a card overview instead of
 * a bare tab list, a guided "start from current / template / blank" draft
 * flow instead of an always-visible empty form, a visual+HTML editor
 * instead of a raw textarea, and a publish-readiness review instead of a
 * single confirm dialog.
 */
class LegalDocuments extends Component
{
    use WithPagination;

    public string $view = 'documents';

    public string $activeType = LegalDocument::TYPE_TERMS;

    public ?int $editingId = null;

    public string $version = '';

    public string $effective_date = '';

    public string $content = '';

    /** 'visual' | 'html' | 'preview' — see the editor's own blade markup and resources/js/app.js's `legalDocumentEditor` Alpine component. */
    public string $editorMode = 'visual';

    /**
     * The draft form is never shown just because the Documents tab opened
     * (Section 1: "do not display an empty draft creation form by
     * default") — it only appears after editDraft() or a deliberate
     * choice in the start-picker (pickStart()).
     */
    public bool $showDraftForm = false;

    /** "Start from current version / from a template / blank" — shown by openStartPicker(), before any content exists. */
    public bool $showStartPicker = false;

    /** Set while the publish-readiness review panel for this document id is open — see reviewPublish(). */
    public ?int $reviewPublishId = null;

    /** Which document row's version-history preview modal is showing. */
    public ?int $previewingId = null;

    public string $contextFilter = 'all';

    public bool $canManage = true;

    public function mount(): void
    {
        // `hasPermissionTo()`, not `can()` — see Admin\Subscriptions\Index's
        // own note on why this app's Gate::before() would otherwise make
        // every role:admin request pass regardless of this specific
        // permission.
        $this->canManage = Auth::user()->hasPermissionTo('legal.manage');
    }

    private function authorizeManage(): void
    {
        abort_unless(Auth::user()->hasPermissionTo('legal.manage'), 403, 'You do not have permission to manage legal documents.');
    }

    public function setActiveType(string $type): void
    {
        abort_unless(array_key_exists($type, LegalDocument::types()), 404);

        $this->activeType = $type;
        $this->cancelEdit();
    }

    public function setView(string $view): void
    {
        abort_unless(in_array($view, ['documents', 'acceptances'], true), 404);

        $this->view = $view;
    }

    public function setEditorMode(string $mode): void
    {
        abort_unless(in_array($mode, ['visual', 'html', 'preview'], true), 404);

        $switchingToVisual = $mode === 'visual' && $this->editorMode !== 'visual';
        $this->editorMode = $mode;

        if ($switchingToVisual) {
            // The HTML-source textarea writes straight to $this->content —
            // the visual editor's own Quill instance (resources/js/app.js)
            // only ever mirrors it on its own text-change event, so it can
            // go stale while HTML mode was active. Resync it from whatever
            // content actually holds right now.
            $this->dispatch('legal-editor-resync', html: $this->content);
        }
    }

    /** Opens the three-way "start from current / template / blank" picker — never pre-fills anything itself. */
    public function openStartPicker(): void
    {
        $this->resetErrorBag();
        $this->showStartPicker = true;
        $this->showDraftForm = false;
        $this->editingId = null;
    }

    public function closeStartPicker(): void
    {
        $this->showStartPicker = false;
    }

    /**
     * Section 2: prepopulates the editor from one of the three starting
     * points. Nothing is persisted here — only saveDraft() actually
     * writes a row, same as "Start blank" always worked. "current" copies
     * the published version's raw, still-tokenised content (never its
     * frozen contracting_entity snapshot), so the new draft keeps
     * {{business_name}}-style variables live for its own eventual publish
     * rather than baking in the old version's frozen values — and the
     * original published row is never touched.
     */
    public function pickStart(string $option): void
    {
        abort_unless(in_array($option, ['current', 'template', 'blank'], true), 404);

        $suggestedVersion = LegalDocument::suggestNextVersion($this->activeType);

        $this->content = match ($option) {
            'current' => LegalDocument::current($this->activeType)?->content ?? '',
            'template' => LegalDocumentTemplates::contentFor($this->activeType),
            'blank' => '',
        };

        $this->version = $suggestedVersion;
        $this->effective_date = now()->toDateString();
        $this->editingId = null;
        $this->editorMode = 'visual';
        $this->showStartPicker = false;
        $this->showDraftForm = true;
    }

    public function cancelEdit(): void
    {
        $this->resetErrorBag();
        $this->editingId = null;
        $this->version = '';
        $this->effective_date = '';
        $this->content = '';
        $this->showDraftForm = false;
        $this->showStartPicker = false;
        $this->editorMode = 'visual';
    }

    public function editDraft(int $id): void
    {
        $document = LegalDocument::findOrFail($id);
        abort_unless($document->isDraft(), 404, 'Only a draft version can be edited.');

        $this->resetErrorBag();
        $this->editingId = $document->id;
        $this->version = $document->version;
        $this->effective_date = $document->effective_date->toDateString();
        $this->content = $document->content;
        $this->editorMode = 'visual';
        $this->showStartPicker = false;
        $this->showDraftForm = true;
    }

    private function rules(): array
    {
        return [
            'version' => ['required', 'string', 'max:20'],
            'effective_date' => ['required', 'date'],
            'content' => ['required', 'string'],
        ];
    }

    public function saveDraft(): void
    {
        $this->authorizeManage();
        $this->validate($this->rules());

        $service = app(LegalDocumentService::class);

        try {
            if ($this->editingId) {
                $document = LegalDocument::findOrFail($this->editingId);
                $service->updateDraft($document, $this->version, $this->content, $this->effective_date, Auth::user());
                session()->flash('status', "Draft version {$this->version} updated.");
            } else {
                $service->createDraft($this->activeType, $this->version, $this->content, $this->effective_date, Auth::user());
                session()->flash('status', "Draft version {$this->version} saved. It is not visible to anyone, and accepted by nobody, until you publish it.");
            }
        } catch (InvalidArgumentException $e) {
            $this->addError('version', $e->getMessage());

            return;
        }

        $this->cancelEdit();
    }

    /**
     * Section 5: opens the publish-readiness review instead of publishing
     * directly — shows the summary and any outstanding issues
     * (LegalDocumentService::readinessIssues()) so the admin sees exactly
     * what they're about to do before the actual confirm step.
     */
    public function reviewPublish(int $id): void
    {
        $this->authorizeManage();

        $document = LegalDocument::findOrFail($id);
        abort_unless($document->isDraft(), 404);

        $this->reviewPublishId = $id;
        $this->dispatch('open-modal', 'legal-publish-review');
    }

    public function cancelReview(): void
    {
        $this->reviewPublishId = null;
    }

    /**
     * The actual publish action — reached only from the review panel's own
     * confirm button, which still carries the existing wire:confirm (see
     * the blade view), so "prevent accidental publication through
     * explicit confirmation" is satisfied by both the review step AND the
     * confirm dialog, not either alone. LegalDocumentService::publish()
     * independently re-checks readiness server-side, so a replayed/forged
     * request can't skip it either.
     */
    public function publish(int $id): void
    {
        $this->authorizeManage();

        $document = LegalDocument::findOrFail($id);

        try {
            app(LegalDocumentService::class)->publish($document, Auth::user());
            session()->flash('status', "Version {$document->version} published — it is now the current effective ".LegalDocument::types()[$document->type].', from '.$document->effective_date->toDateString().'.');
        } catch (RuntimeException|InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());
        }

        $this->reviewPublishId = null;

        if ($this->editingId === $id) {
            $this->cancelEdit();
        }
    }

    public function discardDraft(int $id): void
    {
        $this->authorizeManage();

        $document = LegalDocument::findOrFail($id);

        try {
            app(LegalDocumentService::class)->discardDraft($document, Auth::user());
            session()->flash('status', 'Draft discarded.');
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

        if ($this->editingId === $id) {
            $this->cancelEdit();
        }

        if ($this->previewingId === $id) {
            $this->previewingId = null;
        }

        if ($this->reviewPublishId === $id) {
            $this->reviewPublishId = null;
        }
    }

    /** Opens the version-history preview in a modal (see the "document-preview" x-modal) rather than expanding the row inline — Section 6. */
    public function showVersionPreview(int $id): void
    {
        $this->previewingId = $id;
        $this->dispatch('open-modal', 'legal-document-preview');
    }

    public function render()
    {
        $documents = LegalDocument::ofType($this->activeType)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->get();

        $currentDocument = LegalDocument::current($this->activeType);
        $draftDocuments = $documents->filter(fn (LegalDocument $d) => $d->isDraft())->values();
        $scheduledDocuments = $documents->filter(fn (LegalDocument $d) => $d->isPublished()
            && (! $currentDocument || $d->id !== $currentDocument->id)
            && $d->effective_date->greaterThan(now()))->values();

        $templateAvailable = LegalDocumentTemplates::available($this->activeType);

        $previewingDocument = $this->previewingId ? $documents->firstWhere('id', $this->previewingId) : null;
        $reviewDocument = $this->reviewPublishId ? $documents->firstWhere('id', $this->reviewPublishId) : null;
        $readinessIssues = $reviewDocument ? app(LegalDocumentService::class)->readinessIssues($reviewDocument) : [];

        $acceptances = null;
        $acknowledgements = null;

        if ($this->view === 'acceptances') {
            $acceptances = TermsAcceptance::with(['user', 'legalDocument', 'property'])
                ->when($this->contextFilter !== 'all', fn ($q) => $q->where('context', $this->contextFilter))
                ->latest('accepted_at')
                ->paginate(20, pageName: 'termsPage');

            $acknowledgements = PrivacyNoticeAcknowledgement::with(['user', 'legalDocument', 'property'])
                ->when($this->contextFilter !== 'all', fn ($q) => $q->where('context', $this->contextFilter))
                ->latest('acknowledged_at')
                ->paginate(20, pageName: 'privacyPage');
        }

        // The variable palette (Section 4: "clear access to supported
        // document variables") — current live values are shown purely as
        // a hint for what each token currently resolves to; the actual
        // value frozen into a published document is only ever taken at
        // that document's own publish time (see LegalDocument::publish()/
        // publishDraft()), never read live again after that.
        // Built here, not in the blade view, so the view's own source never
        // has to write a literal "{{"/"}}" pair inside a Blade "{{ }}" tag
        // (Blade's compiler matches braces textually, not by parsing the
        // PHP inside them, so e.g. `{{ '{{'.$token.'}}' }}` in the source
        // breaks compilation — the closing "}}" it finds first is the one
        // inside the string literal).
        $variableTokens = collect(LegalDocument::snapshotContractingEntity())
            ->map(fn ($value, $token) => ['value' => $value, 'placeholder' => '{{'.$token.'}}'])
            ->all();

        $activity = Activity::where('subject_type', LegalDocument::class)
            ->whereIn('subject_id', $documents->pluck('id'))
            ->with('causer')
            ->latest()
            ->limit(50)
            ->get();

        return view('livewire.admin.settings.legal-documents', [
            'types' => LegalDocument::types(),
            'documents' => $documents,
            'currentDocument' => $currentDocument,
            'draftDocuments' => $draftDocuments,
            'scheduledDocuments' => $scheduledDocuments,
            'templateAvailable' => $templateAvailable,
            'variableTokens' => $variableTokens,
            'previewingDocument' => $previewingDocument,
            'reviewDocument' => $reviewDocument,
            'readinessIssues' => $readinessIssues,
            'acceptances' => $acceptances,
            'acknowledgements' => $acknowledgements,
            'activity' => $activity,
        ]);
    }
}
