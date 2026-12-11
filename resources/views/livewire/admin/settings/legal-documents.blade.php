<div>
    @if (session('status'))
        <div class="mb-4 bg-success/10 border border-success/30 text-charcoal text-sm rounded-md px-4 py-2" data-flash-status>{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="mb-4 bg-danger/10 border border-danger/30 text-charcoal text-sm rounded-md px-4 py-2" data-flash-status>{{ session('error') }}</div>
    @endif

    @unless ($canManage)
        <div class="mb-4 bg-warning/10 border border-warning/30 text-charcoal text-sm rounded-md px-4 py-2">
            You have read-only access to this section — you do not have permission to draft, edit or publish legal documents.
        </div>
    @endunless

    <div class="flex gap-2 mb-5">
        <button wire:click="setView('documents')" type="button" class="px-3 py-1.5 text-sm rounded-md {{ $view === 'documents' ? 'bg-navy text-white' : 'bg-white text-brand-slate border border-brand-border' }}">Documents</button>
        <button wire:click="setView('acceptances')" type="button" class="px-3 py-1.5 text-sm rounded-md {{ $view === 'acceptances' ? 'bg-navy text-white' : 'bg-white text-brand-slate border border-brand-border' }}">Acceptance Records</button>
    </div>

    @if ($view === 'documents')
        <div class="flex gap-2 mb-5 flex-wrap">
            @foreach ($types as $value => $label)
                <button wire:click="setActiveType('{{ $value }}')" type="button" class="px-3 py-1.5 text-sm rounded-md {{ $activeType === $value ? 'bg-teal text-white' : 'bg-white text-brand-slate border border-brand-border' }}">
                    {{ $label }}
                </button>
            @endforeach
        </div>

        {{-- 1. Document overview card — current version, draft, scheduled versions, and contextual actions. Never an empty form here. --}}
        <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 mb-6">
            <div class="flex items-start justify-between flex-wrap gap-3 mb-4">
                <div>
                    <h3 class="text-sm font-semibold text-charcoal">{{ $types[$activeType] }}</h3>
                    @if ($currentDocument)
                        <p class="text-xs text-brand-slate mt-0.5">
                            Published version {{ $currentDocument->version }}, effective {{ $currentDocument->effectiveDateForDisplay()->format('d M Y') }}
                            <x-status-badge status="active" />
                        </p>
                    @else
                        <p class="text-xs text-warning mt-0.5">No published version yet — the public page shows a "not yet available" notice.</p>
                    @endif
                </div>
                <div class="flex items-center gap-2">
                    @if ($currentDocument)
                        <x-secondary-button type="button" wire:click="showVersionPreview({{ $currentDocument->id }})">View Current Document</x-secondary-button>
                    @endif
                    @if ($canManage)
                        @if ($draftDocuments->isEmpty())
                            <x-primary-button type="button" wire:click="openStartPicker">Create Revision</x-primary-button>
                        @else
                            <x-primary-button type="button" wire:click="editDraft({{ $draftDocuments->first()->id }})">Continue Editing Draft</x-primary-button>
                        @endif
                    @endif
                </div>
            </div>

            @if ($draftDocuments->isNotEmpty())
                <div class="rounded-md bg-offwhite border border-brand-border p-3 mb-3">
                    <p class="text-xs font-semibold text-charcoal mb-1.5">Draft{{ $draftDocuments->count() > 1 ? 's' : '' }} awaiting publication</p>
                    <ul class="space-y-1.5">
                        @foreach ($draftDocuments as $draft)
                            <li class="flex items-center justify-between text-sm">
                                <span class="text-charcoal">Version {{ $draft->version }} <span class="text-brand-slate text-xs">· effective {{ $draft->effectiveDateForDisplay()->format('d M Y') }}</span></span>
                                @if ($canManage)
                                    <span class="flex items-center gap-3 text-xs">
                                        <button wire:click="editDraft({{ $draft->id }})" type="button" class="text-navy hover:underline">Continue Editing</button>
                                        <button wire:click="reviewPublish({{ $draft->id }})" type="button" class="text-success hover:underline">Review &amp; Publish</button>
                                        <button wire:click="discardDraft({{ $draft->id }})" wire:confirm="Discard this draft? This cannot be undone." type="button" class="text-danger hover:underline">Discard</button>
                                    </span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($canManage)
                        <button wire:click="openStartPicker" type="button" class="text-xs text-teal hover:underline mt-2">+ Start another draft</button>
                    @endif
                </div>
            @endif

            @if ($scheduledDocuments->isNotEmpty())
                <div class="rounded-md bg-teal/5 border border-teal/20 p-3">
                    <p class="text-xs font-semibold text-charcoal mb-1.5">Scheduled — published but not yet in effect</p>
                    <ul class="space-y-1">
                        @foreach ($scheduledDocuments as $scheduled)
                            <li class="flex items-center justify-between text-sm">
                                <span class="text-charcoal">Version {{ $scheduled->version }} <span class="text-brand-slate text-xs">· takes effect {{ $scheduled->effectiveDateForDisplay()->format('d M Y') }}</span></span>
                                <button wire:click="showVersionPreview({{ $scheduled->id }})" type="button" class="text-teal hover:underline text-xs">Preview</button>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        {{-- 2. Three-way starting picker — shown only after "Create Revision"/"Start another draft", never by default. --}}
        @if ($canManage && $showStartPicker)
            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 mb-6">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-sm font-semibold text-charcoal">Start a new {{ $types[$activeType] }} draft</h3>
                    <button wire:click="closeStartPicker" type="button" class="text-xs text-brand-slate hover:underline">Cancel</button>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <button wire:click="pickStart('current')" type="button" @if (! $currentDocument) disabled @endif
                        class="text-left p-4 rounded-md border {{ $currentDocument ? 'border-brand-border hover:border-teal hover:bg-teal/5' : 'border-brand-border opacity-50 cursor-not-allowed' }}">
                        <p class="text-sm font-semibold text-charcoal">Start from current published version</p>
                        <p class="text-xs text-brand-slate mt-1">{{ $currentDocument ? 'Recommended when amending an existing document — copies version '.$currentDocument->version.'\'s wording as your starting point.' : 'Not available — no published version exists yet.' }}</p>
                    </button>
                    <button wire:click="pickStart('template')" type="button" @if (! $templateAvailable) disabled @endif
                        class="text-left p-4 rounded-md border {{ $templateAvailable ? 'border-brand-border hover:border-teal hover:bg-teal/5' : 'border-brand-border opacity-50 cursor-not-allowed' }}">
                        <p class="text-sm font-semibold text-charcoal">Start from a template</p>
                        <p class="text-xs text-brand-slate mt-1">A structured starting point with numbered headings — a template, not an approved document; it still needs your review and editing.</p>
                    </button>
                    <button wire:click="pickStart('blank')" type="button" class="text-left p-4 rounded-md border border-brand-border hover:border-teal hover:bg-teal/5">
                        <p class="text-sm font-semibold text-charcoal">Start blank</p>
                        <p class="text-xs text-brand-slate mt-1">An empty document — for when neither the current version nor the template fits.</p>
                    </button>
                </div>
            </div>
        @endif

        {{-- 3/4. Draft editor — version/effective date + visual/HTML/preview editor + variable palette. --}}
        @if ($canManage && $showDraftForm)
            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 mb-6">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-sm font-semibold text-charcoal">{{ $editingId ? 'Edit draft' : 'New draft' }} — {{ $types[$activeType] }}</h3>
                    <button wire:click="cancelEdit" type="button" class="text-xs text-brand-slate hover:underline">Close</button>
                </div>

                <form wire:submit="saveDraft" class="space-y-4" wire:key="draft-form-{{ $activeType }}-{{ $editingId ?? 'new' }}">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="version" value="Version" />
                            <x-text-input id="version" type="text" wire:model="version" class="mt-1 block w-full" placeholder="e.g. 1.3" />
                            <x-input-error :messages="$errors->get('version')" class="mt-1" />
                            <p class="text-xs text-brand-slate mt-1">Suggested automatically — change it if you'd rather use a different identifier.</p>
                        </div>
                        <div>
                            <x-input-label for="effective_date" value="Effective date" />
                            <x-text-input id="effective_date" type="date" wire:model="effective_date" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('effective_date')" class="mt-1" />
                            <p class="text-xs text-brand-slate mt-1">A future date publishes the version now but keeps the current one effective until that date arrives.</p>
                        </div>
                    </div>

                    {{-- One Alpine scope covers the editor AND the variable palette below, so the palette's "insert" buttons can call insertVariable() directly — only the Quill mount node itself is wire:ignore'd, so the palette (plain Blade/PHP content) still re-renders normally. --}}
                    <div x-data="legalDocumentEditor({ contentProperty: 'content', initialContent: @js($content) })">
                        <div>
                            <div class="flex items-center justify-between mb-1.5 flex-wrap gap-2">
                                <x-input-label value="Content" class="!mb-0" />
                                <div class="flex gap-1.5">
                                    @foreach (['visual' => 'Visual', 'html' => 'HTML source', 'preview' => 'Preview'] as $modeValue => $modeLabel)
                                        <button wire:click="setEditorMode('{{ $modeValue }}')" type="button" class="px-2.5 py-1 text-xs rounded-md {{ $editorMode === $modeValue ? 'bg-navy text-white' : 'bg-offwhite text-brand-slate border border-brand-border' }}">{{ $modeLabel }}</button>
                                    @endforeach
                                </div>
                            </div>

                            {{-- Visual editor (Quill) — wire:ignore'd; see resources/js/app.js's legalDocumentEditor. Stays in the DOM across tab switches so Quill's own state survives; only CSS visibility toggles. --}}
                            <div wire:ignore style="display: {{ $editorMode === 'visual' ? 'block' : 'none' }};">
                                <div class="legal-editor">
                                    <div x-ref="editor"></div>
                                </div>
                            </div>

                            {{-- HTML source — a plain textarea bound straight to $content, same convention Announcement body already uses. --}}
                            <div style="display: {{ $editorMode === 'html' ? 'block' : 'none' }};">
                                <textarea wire:model="content" rows="18" class="block w-full rounded-md border-brand-border text-sm font-mono"></textarea>
                            </div>

                            {{-- Rendered preview — tokens interpolated against live business settings; frozen for real only at actual publish time. --}}
                            <div style="display: {{ $editorMode === 'preview' ? 'block' : 'none' }};" class="border border-brand-border rounded-md">
                                <div class="px-4 py-2 text-xs text-brand-slate bg-offwhite border-b border-brand-border rounded-t-md">Preview — reflects live business settings; not yet saved.</div>
                                <div class="prose prose-sm max-w-none p-4 max-h-[32rem] overflow-y-auto">
                                    {!! \App\Models\LegalDocument::previewRender($content, $version, $effective_date ?: null) !!}
                                </div>
                            </div>

                            <x-input-error :messages="$errors->get('content')" class="mt-1" />
                        </div>

                        <div class="mt-4" x-data="{ copied: null }">
                            <p class="text-xs font-semibold text-charcoal mb-1.5">Document variables</p>
                            <p class="text-xs text-brand-slate mb-2">Click to insert into the visual editor at your cursor, or copy to paste into HTML source. Each is replaced with its real value only when this version is actually published.</p>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach ($variableTokens as $token => $data)
                                    <span class="inline-flex items-center rounded border border-brand-border bg-offwhite text-xs overflow-hidden">
                                        <button type="button" title="Current value: {{ $data['value'] }}"
                                            @if ($editorMode === 'visual') x-on:click="insertVariable('{{ $token }}')" @else disabled @endif
                                            class="px-2 py-1 font-mono text-charcoal {{ $editorMode === 'visual' ? 'hover:bg-teal/10' : 'opacity-60 cursor-not-allowed' }}">{{ $data['placeholder'] }}</button>
                                        <button type="button" title="Copy"
                                            x-on:click="navigator.clipboard.writeText(@js($data['placeholder'])); copied = '{{ $token }}'; setTimeout(() => copied === '{{ $token }}' && (copied = null), 1200)"
                                            class="px-1.5 py-1 border-l border-brand-border text-brand-slate hover:bg-teal/10">
                                            <span x-show="copied !== '{{ $token }}'">⧉</span>
                                            <span x-show="copied === '{{ $token }}'" class="text-success">✓</span>
                                        </button>
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center gap-3">
                        <x-primary-button type="submit">{{ $editingId ? 'Save Changes' : 'Save Draft' }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="cancelEdit">Cancel</x-secondary-button>
                        @if (! $editingId)
                            <button wire:click="openStartPicker" type="button" class="text-xs text-brand-slate hover:underline ml-auto">Change starting point</button>
                        @endif
                    </div>
                </form>
            </div>
        @endif

        {{-- 6. Compact version history — preview opens a modal instead of expanding the row. --}}
        <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden mb-6">
            <h3 class="text-sm font-semibold text-charcoal p-5 pb-3">Version history — {{ $types[$activeType] }}</h3>
            <table class="min-w-full divide-y divide-brand-border text-sm">
                <thead>
                    <tr class="text-left text-xs text-brand-slate uppercase tracking-wide">
                        <th class="px-5 py-2">Version</th>
                        <th class="px-5 py-2">Status</th>
                        <th class="px-5 py-2">Effective date</th>
                        <th class="px-5 py-2">Author</th>
                        <th class="px-5 py-2">Published by</th>
                        <th class="px-5 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-brand-border">
                    @forelse ($documents as $document)
                        <tr>
                            <td class="px-5 py-2.5 font-medium text-charcoal whitespace-nowrap">
                                {{ $document->version }}
                                @if ($currentDocument && $currentDocument->id === $document->id)
                                    <span class="ml-1 text-xs text-teal">(current)</span>
                                @endif
                            </td>
                            <td class="px-5 py-2.5"><x-status-badge :status="$document->status" /></td>
                            <td class="px-5 py-2.5 text-charcoal whitespace-nowrap">{{ $document->effectiveDateForDisplay()->format('d M Y') }}</td>
                            {{-- "Not recorded", not a bare dash — Section 6: never let a missing historical author/publisher read as ambiguous blank data. --}}
                            <td class="px-5 py-2.5 text-brand-slate">{{ $document->creator?->name ?? 'Not recorded' }}</td>
                            <td class="px-5 py-2.5 text-brand-slate">{{ $document->publisher?->name ?? ($document->isPublished() ? 'Not recorded' : '—') }}</td>
                            <td class="px-5 py-2.5 text-right whitespace-nowrap">
                                <button wire:click="showVersionPreview({{ $document->id }})" type="button" class="text-teal hover:underline mr-3">Preview</button>
                                @if ($canManage && $document->isDraft())
                                    <button wire:click="editDraft({{ $document->id }})" type="button" class="text-navy hover:underline mr-3">Edit</button>
                                    <button wire:click="reviewPublish({{ $document->id }})" type="button" class="text-success hover:underline mr-3">Publish</button>
                                    <button wire:click="discardDraft({{ $document->id }})" wire:confirm="Discard this draft? This cannot be undone." type="button" class="text-danger hover:underline">Discard</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-5 py-6 text-center text-brand-slate">No versions of this document type exist yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5">
            <h3 class="text-sm font-semibold text-charcoal mb-3">Audit history — {{ $types[$activeType] }}</h3>
            @if ($activity->isEmpty())
                <p class="text-sm text-brand-slate">No recorded activity yet.</p>
            @else
                <ul class="divide-y divide-gray-100 text-sm">
                    @foreach ($activity as $entry)
                        <li class="py-2 flex items-center justify-between">
                            <span class="text-charcoal">{{ $entry->description }}</span>
                            <span class="text-brand-slate text-xs whitespace-nowrap ml-4">{{ $entry->causer?->name ?? 'System' }} &middot; {{ $entry->created_at->format('d M Y H:i') }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        {{-- Version preview modal — readable typography, internal scroll, instead of expanding inline. --}}
        <x-modal name="legal-document-preview" max-width="2xl">
            @if ($previewingDocument)
                <div class="p-6">
                    <div class="flex items-start justify-between mb-4">
                        <div>
                            <h3 class="text-base font-semibold text-charcoal">{{ $types[$previewingDocument->type] }} — version {{ $previewingDocument->version }}</h3>
                            <p class="text-xs text-brand-slate mt-0.5">
                                <x-status-badge :status="$previewingDocument->status" />
                                · effective {{ $previewingDocument->effectiveDateForDisplay()->format('d M Y') }}
                                · integrity {{ $previewingDocument->verifyIntegrity() ? 'OK' : 'MISMATCH' }}
                            </p>
                        </div>
                        <button x-on:click="show = false" type="button" class="text-brand-slate hover:text-charcoal">&times;</button>
                    </div>
                    <div class="prose prose-sm max-w-none border border-brand-border rounded-md p-5 max-h-[60vh] overflow-y-auto bg-offwhite leading-relaxed">
                        {!! $previewingDocument->renderedContent() !!}
                    </div>
                </div>
            @endif
        </x-modal>

        {{-- 5. Publish-readiness review modal. --}}
        <x-modal name="legal-publish-review" max-width="lg">
            @if ($reviewDocument)
                <div class="p-6">
                    <h3 class="text-base font-semibold text-charcoal mb-1">Review before publishing</h3>
                    <p class="text-xs text-brand-slate mb-4">This is not proof of legal compliance — only a check that nothing obviously unfinished is about to go live.</p>

                    <dl class="grid grid-cols-2 gap-3 text-sm mb-4">
                        <div><dt class="text-brand-slate text-xs">Document type</dt><dd class="text-charcoal font-medium">{{ $types[$reviewDocument->type] }}</dd></div>
                        <div><dt class="text-brand-slate text-xs">Version</dt><dd class="text-charcoal font-medium">{{ $reviewDocument->version }}</dd></div>
                        <div><dt class="text-brand-slate text-xs">Effective date</dt><dd class="text-charcoal font-medium">{{ $reviewDocument->effectiveDateForDisplay()->format('d M Y') }}</dd></div>
                        <div>
                            <dt class="text-brand-slate text-xs">Takes effect</dt>
                            <dd class="text-charcoal font-medium">
                                @if ($reviewDocument->effective_date->lte(today()))
                                    Immediately upon publishing
                                @else
                                    Scheduled — on {{ $reviewDocument->effectiveDateForDisplay()->format('d M Y') }}
                                @endif
                            </dd>
                        </div>
                    </dl>

                    @if ($readinessIssues)
                        <div class="bg-danger/10 border border-danger/30 rounded-md p-3 mb-4">
                            <p class="text-xs font-semibold text-charcoal mb-1.5">Publication is blocked until these are resolved:</p>
                            <ul class="list-disc list-inside text-xs text-charcoal space-y-1">
                                @foreach ($readinessIssues as $issue)
                                    <li>{{ $issue }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @else
                        <div class="bg-success/10 border border-success/30 rounded-md p-3 mb-4 text-xs text-charcoal">
                            No outstanding placeholders or unresolved variables found.
                        </div>
                    @endif

                    <div class="flex items-center gap-3">
                        @if (! $readinessIssues)
                            <x-primary-button type="button"
                                wire:click="publish({{ $reviewDocument->id }})"
                                wire:confirm="Publish version {{ $reviewDocument->version }}, effective {{ $reviewDocument->effective_date->toDateString() }}? Once published this version can never be edited or unpublished — only superseded by a new version.">
                                Confirm &amp; Publish
                            </x-primary-button>
                        @else
                            <x-primary-button type="button" disabled>Confirm &amp; Publish</x-primary-button>
                        @endif
                        <x-secondary-button type="button" wire:click="cancelReview" x-on:click="show = false">Cancel</x-secondary-button>
                    </div>
                </div>
            @endif
        </x-modal>
    @else
        <div class="mb-4">
            <x-input-label for="contextFilter" value="Context" />
            <select id="contextFilter" wire:model.live="contextFilter" class="mt-1 block w-full sm:w-64 rounded-md border-brand-border text-sm">
                <option value="all">All contexts</option>
                <option value="registration">Registration</option>
                <option value="property_listing">Property listing</option>
            </select>
        </div>

        <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden mb-6">
            <h3 class="text-sm font-semibold text-charcoal p-5 pb-0">Terms and Conditions — contractual acceptances</h3>
            <p class="text-xs text-brand-slate px-5 pb-2">Each row is express acceptance of these exact Terms, recorded against the precise version shown to that user at the time.</p>
            <table class="min-w-full divide-y divide-brand-border text-sm mt-1">
                <thead>
                    <tr class="text-left text-xs text-brand-slate uppercase tracking-wide">
                        <th class="px-5 py-2">User</th>
                        <th class="px-5 py-2">Version</th>
                        <th class="px-5 py-2">Context</th>
                        <th class="px-5 py-2">Property</th>
                        <th class="px-5 py-2">Accepted at</th>
                        <th class="px-5 py-2">IP address</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-brand-border">
                    @forelse ($acceptances as $acceptance)
                        <tr>
                            <td class="px-5 py-3 text-charcoal">{{ $acceptance->user?->name ?? 'Deleted user' }}</td>
                            <td class="px-5 py-3 text-charcoal">{{ $acceptance->version }}</td>
                            <td class="px-5 py-3 text-brand-slate">{{ str($acceptance->context)->replace('_', ' ')->title() }}</td>
                            <td class="px-5 py-3 text-brand-slate">{{ $acceptance->property?->name ?? '—' }}</td>
                            <td class="px-5 py-3 text-charcoal">{{ $acceptance->acceptedAtForDisplay()?->format('d M Y H:i') }}</td>
                            <td class="px-5 py-3 text-brand-slate">{{ $acceptance->ip_address ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-5 py-6 text-center text-brand-slate">No acceptance records yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
            <div class="p-4">{{ $acceptances->links() }}</div>
        </div>

        <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
            <h3 class="text-sm font-semibold text-charcoal p-5 pb-0">Privacy Policy — notice acknowledgements</h3>
            <p class="text-xs text-brand-slate px-5 pb-2">Each row only records that this user was shown and acknowledged having read this Privacy Policy version — it is not consent to any specific personal-data processing activity.</p>
            <table class="min-w-full divide-y divide-brand-border text-sm mt-1">
                <thead>
                    <tr class="text-left text-xs text-brand-slate uppercase tracking-wide">
                        <th class="px-5 py-2">User</th>
                        <th class="px-5 py-2">Version</th>
                        <th class="px-5 py-2">Context</th>
                        <th class="px-5 py-2">Property</th>
                        <th class="px-5 py-2">Acknowledged at</th>
                        <th class="px-5 py-2">IP address</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-brand-border">
                    @forelse ($acknowledgements as $ack)
                        <tr>
                            <td class="px-5 py-3 text-charcoal">{{ $ack->user?->name ?? 'Deleted user' }}</td>
                            <td class="px-5 py-3 text-charcoal">{{ $ack->version }}</td>
                            <td class="px-5 py-3 text-brand-slate">{{ str($ack->context)->replace('_', ' ')->title() }}</td>
                            <td class="px-5 py-3 text-brand-slate">{{ $ack->property?->name ?? '—' }}</td>
                            <td class="px-5 py-3 text-charcoal">{{ $ack->acknowledgedAtForDisplay()?->format('d M Y H:i') }}</td>
                            <td class="px-5 py-3 text-brand-slate">{{ $ack->ip_address ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-5 py-6 text-center text-brand-slate">No acknowledgement records yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
            <div class="p-4">{{ $acknowledgements->links() }}</div>
        </div>
    @endif
</div>
