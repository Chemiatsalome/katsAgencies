<?php

namespace App\Livewire\CommunicationTemplates;

use App\Models\CommunicationTemplateOverride;
use App\Models\User;
use App\Services\CommunicationTemplateService;
use App\Services\MessageSegmentEstimator;
use App\Support\CommunicationTemplateCatalog;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Component;
use Spatie\Activitylog\Models\Activity;

/**
 * Communication Template Centre — shared by both environments:
 *   <livewire:communication-templates.manager mode="admin" />    (Admin -> System Settings -> Communication Templates)
 *   <livewire:communication-templates.manager mode="landlord" /> (Landlord -> My Settings -> Communication Templates)
 *
 * One component/view for both, per the task's "consistent, professional
 * interface across administrator and landlord environments" — the two
 * modes differ only in which catalogue entries are visible and whose
 * override row an edit/restore acts on, never in the editing experience
 * itself. See CommunicationTemplateCatalog for the event catalogue and
 * CommunicationTemplateService for resolution/validation/sanitisation.
 */
class Manager extends Component
{
    public string $mode = 'admin';

    public bool $canManage = true;

    public string $search = '';

    public string $categoryFilter = 'all';

    public string $channelFilter = 'all';

    public ?string $editingKey = null;

    /** 'visual' | 'html' | 'preview' — only meaningful for an editor_type='html' template; see legal-documents' identical convention. */
    public string $editorMode = 'visual';

    public string $subject = '';

    public string $content = '';

    /** Snapshot of $subject/$content as loaded, so isDirty() can tell a genuine edit from a template that was simply opened and left alone — see openEditor(). */
    public string $loadedSubject = '';

    public string $loadedContent = '';

    public ?int $previewingHistoryForOverrideId = null;

    public function mount(string $mode = 'admin'): void
    {
        $this->mode = in_array($mode, ['admin', 'landlord'], true) ? $mode : 'admin';

        $this->canManage = $this->mode === 'admin'
            ? Auth::user()->hasPermissionTo('communications.manage')
            : Auth::user()->hasRole('landlord');
    }

    private function authorizeManage(): void
    {
        $allowed = $this->mode === 'admin'
            ? Auth::user()->hasPermissionTo('communications.manage')
            : Auth::user()->hasRole('landlord');

        abort_unless($allowed, 403, 'You do not have permission to manage communication templates.');
    }

    /** @return array<string, array<string, mixed>> keys visible in this mode */
    private function visibleDefinitions(): array
    {
        return collect(CommunicationTemplateCatalog::definitions())
            ->filter(function (array $def) {
                if ($this->mode === 'landlord') {
                    return $def['scope'] === CommunicationTemplateCatalog::SCOPE_LANDLORD_OVERRIDABLE;
                }

                return true; // admin sees every scope, protected ones read-only
            })
            ->all();
    }

    /** The single storage/resolution channel for a template — see CommunicationTemplateService's own note: a 'plain' template is one shared body across whichever channels it's actually delivered on; an 'html' template is email-only. */
    private function storageChannel(array $definition): string
    {
        return ($definition['editor_type'] ?? 'plain') === 'html' ? 'email' : 'all';
    }

    private function landlordIdFor(): ?int
    {
        return $this->mode === 'landlord' ? Auth::id() : null;
    }

    private function scopeFor(): string
    {
        return $this->mode === 'landlord' ? CommunicationTemplateOverride::SCOPE_LANDLORD : CommunicationTemplateOverride::SCOPE_PLATFORM;
    }

    /** True once the open editor's fields differ from what was loaded into it — never true while no editor is open. */
    public function isDirty(): bool
    {
        return $this->editingKey !== null && ($this->subject !== $this->loadedSubject || $this->content !== $this->loadedContent);
    }

    public function openEditor(string $key): void
    {
        $definition = CommunicationTemplateCatalog::find($key);
        abort_if(! $definition || $definition['scope'] === CommunicationTemplateCatalog::SCOPE_PROTECTED, 404);

        if ($this->mode === 'landlord' && $definition['scope'] !== CommunicationTemplateCatalog::SCOPE_LANDLORD_OVERRIDABLE) {
            abort(404);
        }

        $this->resetErrorBag();
        $this->editingKey = $key;
        $this->editorMode = 'visual';

        $channel = $this->storageChannel($definition);
        $override = app(CommunicationTemplateService::class)->activeOverride($key, $channel, $this->landlordIdFor());

        $this->subject = $override?->subject ?? ($definition['default_subject'] ?? '');
        $this->content = $override?->content ?? $definition['default_content'];
        $this->loadedSubject = $this->subject;
        $this->loadedContent = $this->content;

        // Fired after Livewire commits this render, so the editor panel and
        // its heading already exist in the DOM by the time the browser-side
        // listener (see resources/js/app.js) scrolls to it.
        $this->dispatch('communication-template-editor-opened', key: $key);
    }

    public function closeEditor(bool $saved = false): void
    {
        $returningTo = $this->editingKey;
        $this->editingKey = null;
        $this->subject = '';
        $this->content = '';
        $this->loadedSubject = '';
        $this->loadedContent = '';

        if ($returningTo !== null) {
            $this->dispatch('communication-template-editor-closed', key: $returningTo, saved: $saved);
        }
    }

    public function setEditorMode(string $editorMode): void
    {
        abort_unless(in_array($editorMode, ['visual', 'html', 'preview'], true), 404);

        $switchingToVisual = $editorMode === 'visual' && $this->editorMode !== 'visual';
        $this->editorMode = $editorMode;

        if ($switchingToVisual) {
            $this->dispatch('legal-editor-resync', html: $this->content);
        }
    }

    public function save(): void
    {
        $this->authorizeManage();
        abort_if($this->editingKey === null, 404);

        $definition = CommunicationTemplateCatalog::find($this->editingKey);
        $this->validate([
            'subject' => [$definition['default_subject'] !== null ? 'required' : 'nullable', 'string', 'max:255'],
            'content' => ['required', 'string'],
        ]);

        try {
            app(CommunicationTemplateService::class)->saveOverride(
                $this->editingKey,
                $this->storageChannel($definition),
                $this->scopeFor(),
                $this->landlordIdFor(),
                $definition['default_subject'] !== null ? $this->subject : null,
                $this->content,
                Auth::user(),
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('content', $e->getMessage());

            return;
        }

        session()->flash('status', "\"{$definition['label']}\" updated. This takes effect for the next eligible communication — nothing was sent now.");
        $this->closeEditor(saved: true);
    }

    public function restoreDefault(string $key): void
    {
        $this->authorizeManage();

        $definition = CommunicationTemplateCatalog::find($key);
        abort_if(! $definition, 404);

        app(CommunicationTemplateService::class)->restoreDefault(
            $key, $this->storageChannel($definition), $this->scopeFor(), $this->landlordIdFor(), Auth::user(),
        );

        session()->flash('status', "\"{$definition['label']}\" restored to its default.");

        if ($this->editingKey === $key) {
            $this->closeEditor(saved: true);
        } else {
            $this->dispatch('communication-template-editor-closed', key: $key, saved: true);
        }
    }

    public function showHistory(int $overrideId): void
    {
        $this->previewingHistoryForOverrideId = $overrideId;
        $this->dispatch('open-modal', 'communication-template-history');
    }

    public function render()
    {
        $service = app(CommunicationTemplateService::class);
        $definitions = $this->visibleDefinitions();

        $cards = collect($definitions)
            ->map(function (array $def, string $key) use ($service) {
                $channel = $this->storageChannel($def);
                $override = $def['scope'] === CommunicationTemplateCatalog::SCOPE_PROTECTED
                    ? null
                    : $service->activeOverride($key, $channel, $this->landlordIdFor());

                return array_merge($def, [
                    'key' => $key,
                    'override' => $override,
                    'status' => $this->statusFor($def, $override),
                ]);
            })
            ->filter(function (array $card) {
                $matchesSearch = $this->search === '' || str_contains(strtolower($card['label']), strtolower($this->search))
                    || str_contains(strtolower($card['description']), strtolower($this->search));
                $matchesCategory = $this->categoryFilter === 'all' || $card['category'] === $this->categoryFilter;
                $matchesChannel = $this->channelFilter === 'all' || in_array($this->channelFilter, $card['channels'], true);

                return $matchesSearch && $matchesCategory && $matchesChannel;
            })
            ->sortBy('label')
            ->values();

        $editingDefinition = $this->editingKey ? CommunicationTemplateCatalog::find($this->editingKey) : null;

        $editingStatus = $editingDefinition
            ? $this->statusFor($editingDefinition, $service->activeOverride($this->editingKey, $this->storageChannel($editingDefinition), $this->landlordIdFor()))
            : null;

        $preview = null;
        if ($editingDefinition) {
            $preview = $service->previewRender(
                $this->editingKey,
                $this->storageChannel($editingDefinition),
                $this->content,
                $editingDefinition['default_subject'] !== null ? $this->subject : null,
                CommunicationTemplateCatalog::sampleTokens(),
            );
        }

        $variableTokens = $editingDefinition
            ? collect($editingDefinition['variables'])->map(fn ($meta, $token) => [
                'placeholder' => '{{'.$token.'}}', 'required' => $meta['required'], 'description' => $meta['description'],
            ])->all()
            : [];

        $historyOverride = $this->previewingHistoryForOverrideId ? CommunicationTemplateOverride::find($this->previewingHistoryForOverrideId) : null;
        $history = $historyOverride
            ? Activity::where('subject_type', CommunicationTemplateOverride::class)->where('subject_id', $historyOverride->id)->with('causer')->latest()->limit(20)->get()
            : collect();

        return view('livewire.communication-templates.manager', [
            'cards' => $cards,
            'categories' => CommunicationTemplateCatalog::categories(),
            'editingDefinition' => $editingDefinition,
            'editingStatus' => $editingStatus,
            'preview' => $preview,
            'variableTokens' => $variableTokens,
            'smsEstimate' => in_array('sms', $editingDefinition['channels'] ?? [], true)
                ? app(MessageSegmentEstimator::class)->describe($this->content)
                : null,
            'historyOverride' => $historyOverride,
            'history' => $history,
            'isDirty' => $this->isDirty(),
        ]);
    }

    private function statusFor(array $definition, ?CommunicationTemplateOverride $override): string
    {
        if ($definition['scope'] === CommunicationTemplateCatalog::SCOPE_PROTECTED) {
            return 'protected';
        }

        if ($this->mode === 'landlord') {
            return $override ? 'customised_by_you' : 'using_default';
        }

        return $override ? 'platform_default_customised' : 'original_default';
    }
}
