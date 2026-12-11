<?php

namespace App\Livewire\Admin\Settings;

use App\Models\LegalDocument;
use App\Models\PrivacyNoticeAcknowledgement;
use App\Models\TermsAcceptance;
use App\Services\LegalDocumentService;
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
 * Two sub-views: "documents" (per-type draft/edit/preview/publish and
 * version history) and "acceptances" (read-only visibility into who
 * accepted/acknowledged which version, when).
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

    /** Which document row's rendered preview is currently expanded — at most one at a time, to keep the page from becoming a wall of rendered HTML. */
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

    public function startNewDraft(): void
    {
        $this->cancelEdit();
    }

    public function cancelEdit(): void
    {
        $this->resetErrorBag();
        $this->editingId = null;
        $this->version = '';
        $this->effective_date = '';
        $this->content = '';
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
     * The actual publish action. Section 2's "prevent accidental
     * publication through explicit confirmation" is satisfied by the
     * triggering button's own wire:confirm (see the blade view) — this
     * method is the server-side validation standing behind it, so a
     * replayed/forged request without that confirmation still can't
     * publish anything it shouldn't.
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
    }

    public function togglePreview(int $id): void
    {
        $this->previewingId = $this->previewingId === $id ? null : $id;
    }

    public function render()
    {
        $documents = LegalDocument::ofType($this->activeType)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->get();

        $currentDocument = LegalDocument::current($this->activeType);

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
            'acceptances' => $acceptances,
            'acknowledgements' => $acknowledgements,
            'activity' => $activity,
        ]);
    }
}
