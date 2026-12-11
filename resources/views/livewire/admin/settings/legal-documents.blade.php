<div>
    @if (session('status'))
        <div class="mb-4 bg-success/10 border border-success/30 text-charcoal text-sm rounded-md px-4 py-2">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="mb-4 bg-danger/10 border border-danger/30 text-charcoal text-sm rounded-md px-4 py-2">{{ session('error') }}</div>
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

        <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 mb-6">
            <h3 class="text-sm font-semibold text-charcoal mb-2">Currently effective — {{ $types[$activeType] }}</h3>
            @if ($currentDocument)
                <dl class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
                    <div><dt class="text-brand-slate text-xs">Version</dt><dd class="text-charcoal font-medium">{{ $currentDocument->version }}</dd></div>
                    <div><dt class="text-brand-slate text-xs">Effective date</dt><dd class="text-charcoal font-medium">{{ $currentDocument->effectiveDateForDisplay()->format('d M Y') }}</dd></div>
                    <div><dt class="text-brand-slate text-xs">Published</dt><dd class="text-charcoal font-medium">{{ $currentDocument->published_at?->format('d M Y H:i') }}</dd></div>
                    <div><dt class="text-brand-slate text-xs">Published by</dt><dd class="text-charcoal font-medium">{{ $currentDocument->publisher?->name ?? '—' }}</dd></div>
                </dl>
                <div class="mt-3">
                    <a href="{{ $activeType === \App\Models\LegalDocument::TYPE_TERMS ? route('terms.property-listing') : route('privacy-policy') }}" target="_blank" rel="noopener" class="text-sm text-teal hover:underline">View public page &rarr;</a>
                </div>
            @else
                <p class="text-sm text-brand-slate">No published version is currently effective — the public page shows a "not yet available" notice instead of fabricated content.</p>
            @endif
        </div>

        @if ($canManage)
            <div class="bg-white shadow-sm rounded-lg border border-brand-border p-5 mb-6">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-sm font-semibold text-charcoal">{{ $editingId ? 'Edit draft' : 'New draft' }}</h3>
                    @unless ($editingId)
                        <x-secondary-button wire:click="startNewDraft" type="button">+ New Draft</x-secondary-button>
                    @endunless
                </div>

                <form wire:submit="saveDraft" class="space-y-4" wire:key="draft-form-{{ $activeType }}">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="version" value="Version" />
                            <x-text-input id="version" type="text" wire:model="version" class="mt-1 block w-full" placeholder="e.g. 1.3" />
                            <x-input-error :messages="$errors->get('version')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="effective_date" value="Effective date" />
                            <x-text-input id="effective_date" type="date" wire:model="effective_date" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('effective_date')" class="mt-1" />
                            <p class="text-xs text-brand-slate mt-1">Can be today or a future date — a future-dated version only becomes the publicly effective one once that date arrives, even after it is published.</p>
                        </div>
                    </div>
                    <div>
                        <x-input-label for="content" value="Content (HTML)" />
                        <textarea id="content" wire:model="content" rows="16" class="mt-1 block w-full rounded-md border-brand-border text-sm font-mono"></textarea>
                        <x-input-error :messages="$errors->get('content')" class="mt-1" />
                        <p class="text-xs text-brand-slate mt-1">Supports <code>@{{platform_name}}</code>, <code>@{{business_name}}</code>, <code>@{{jurisdiction}}</code> and the other contracting-entity tokens — interpolated against the live business settings in this preview, and frozen permanently at the moment this draft is published.</p>
                    </div>
                    <div class="flex items-center gap-3">
                        <x-primary-button type="submit">{{ $editingId ? 'Save Changes' : 'Save Draft' }}</x-primary-button>
                        @if ($editingId)
                            <x-secondary-button type="button" wire:click="cancelEdit">Cancel</x-secondary-button>
                        @endif
                    </div>
                </form>
            </div>
        @endif

        <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden mb-6">
            <h3 class="text-sm font-semibold text-charcoal p-5 pb-0">Version history — {{ $types[$activeType] }}</h3>
            <table class="min-w-full divide-y divide-brand-border text-sm mt-3">
                <thead>
                    <tr class="text-left text-xs text-brand-slate uppercase tracking-wide">
                        <th class="px-5 py-2">Version</th>
                        <th class="px-5 py-2">Status</th>
                        <th class="px-5 py-2">Effective date</th>
                        <th class="px-5 py-2">Published</th>
                        <th class="px-5 py-2">Author</th>
                        <th class="px-5 py-2">Published by</th>
                        <th class="px-5 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-brand-border">
                    @forelse ($documents as $document)
                        <tr class="{{ $currentDocument && $currentDocument->id === $document->id ? 'bg-teal/5' : '' }}">
                            <td class="px-5 py-3 font-medium text-charcoal">
                                {{ $document->version }}
                                @if ($currentDocument && $currentDocument->id === $document->id)
                                    <span class="ml-1 text-xs text-teal">(currently effective)</span>
                                @endif
                            </td>
                            <td class="px-5 py-3"><x-status-badge :status="$document->status" /></td>
                            <td class="px-5 py-3 text-charcoal">{{ $document->effectiveDateForDisplay()->format('d M Y') }}</td>
                            <td class="px-5 py-3 text-charcoal">{{ $document->published_at?->format('d M Y H:i') ?? '—' }}</td>
                            <td class="px-5 py-3 text-brand-slate">{{ $document->creator?->name ?? '—' }}</td>
                            <td class="px-5 py-3 text-brand-slate">{{ $document->publisher?->name ?? '—' }}</td>
                            <td class="px-5 py-3 text-right whitespace-nowrap">
                                <button wire:click="togglePreview({{ $document->id }})" type="button" class="text-teal hover:underline mr-3">{{ $previewingId === $document->id ? 'Hide' : 'Preview' }}</button>
                                @if ($canManage && $document->isDraft())
                                    <button wire:click="editDraft({{ $document->id }})" type="button" class="text-navy hover:underline mr-3">Edit</button>
                                    <button wire:click="publish({{ $document->id }})" wire:confirm="Publish version {{ $document->version }}, effective {{ $document->effective_date->toDateString() }}? Once published this version can never be edited or unpublished — only superseded by a new version." type="button" class="text-success hover:underline mr-3">Publish</button>
                                    <button wire:click="discardDraft({{ $document->id }})" wire:confirm="Discard this draft? This cannot be undone." type="button" class="text-danger hover:underline">Discard</button>
                                @endif
                            </td>
                        </tr>
                        @if ($previewingId === $document->id)
                            <tr>
                                <td colspan="7" class="px-5 py-4 bg-offwhite">
                                    <div class="text-xs text-brand-slate mb-2">
                                        Preview — {{ $document->isDraft() ? 'rendered against current business settings; will be frozen at the moment this is published' : 'exactly as published' }}.
                                        Integrity check: {{ $document->verifyIntegrity() ? 'OK' : 'MISMATCH — content has drifted from what was recorded' }}.
                                    </div>
                                    <div class="prose prose-sm max-w-none bg-white border border-brand-border rounded-md p-4">
                                        {!! $document->renderedContent() !!}
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="7" class="px-5 py-6 text-center text-brand-slate">No versions of this document type exist yet.</td></tr>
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
