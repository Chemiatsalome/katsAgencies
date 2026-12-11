<div x-data="communicationTemplateCentre()">
    {{-- Deliberately not [data-flash-status] (the app-wide auto-scroll marker): this component has a
         more specific save/restore confirmation already — the catalogue card's own "✓ Saved" pill and
         the scroll-back-to-that-card behaviour below (see communicationTemplateCentre() in app.js) — so
         this banner must not compete with that for the scroll position. --}}
    @if (session('status'))
        <div class="rounded-md bg-teal/10 border border-teal/30 text-teal px-4 py-2 text-sm mb-4">{{ session('status') }}</div>
    @endif

    @if (! $canManage)
        <div class="rounded-md bg-offwhite border border-brand-border text-brand-slate px-4 py-2 text-sm mb-4">
            You can view communication templates but do not have permission to customise them.
        </div>
    @endif

    <p class="text-sm text-brand-slate mb-4">
        @if ($mode === 'admin')
            Manage the wording of platform-level communications, and the platform-wide defaults landlords inherit until they set their own. Editing a template only changes future communications — it never sends one.
        @else
            Personalise the wording of messages your tenants receive. A template you have not customised uses the platform default. Editing a template only changes future communications — it never sends one.
        @endif
    </p>

    {{-- Catalogue filters --}}
    <div class="flex flex-wrap gap-3 mb-5">
        <input type="text" wire:model.live.debounce.300ms="search" placeholder="Search templates…"
            class="rounded-md border-brand-border text-sm flex-1 min-w-[12rem]" />
        <select wire:model.live="categoryFilter" class="rounded-md border-brand-border text-sm">
            <option value="all">All categories</option>
            @foreach ($categories as $category)
                <option value="{{ $category }}">{{ $category }}</option>
            @endforeach
        </select>
        <select wire:model.live="channelFilter" class="rounded-md border-brand-border text-sm">
            <option value="all">All channels</option>
            <option value="email">Email</option>
            <option value="sms">SMS</option>
            <option value="in_app">In-app</option>
        </select>
    </div>

    {{-- Catalogue cards — never an expanded editing form by default. --}}
    <div class="grid gap-3 mb-6">
        @forelse ($cards as $card)
            <div id="comm-template-card-{{ $card['key'] }}" class="scroll-mt-20 bg-white border rounded-lg p-4 {{ $editingKey === $card['key'] ? 'border-navy ring-2 ring-navy/30' : 'border-brand-border' }}">
                <div class="flex items-start justify-between gap-3 flex-wrap">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2 flex-wrap mb-1">
                            <h3 class="text-sm font-semibold text-charcoal">{{ $card['label'] }}</h3>
                            <x-status-badge :status="$card['status']" />
                            <span class="text-[10px] uppercase tracking-wide text-brand-slate border border-brand-border rounded px-1.5 py-0.5">{{ $card['category'] }}</span>
                            <span x-show="justSavedKey === '{{ $card['key'] }}'" x-transition.opacity.duration.300ms class="inline-flex items-center gap-1 text-[10px] font-medium text-success">✓ Saved</span>
                        </div>
                        <p class="text-xs text-brand-slate mb-1">{{ $card['description'] }}</p>
                        <p class="text-xs text-brand-slate">
                            <span class="font-medium">When:</span> {{ $card['trigger'] }}
                            <span class="mx-1">·</span><span class="font-medium">To:</span> {{ $card['recipient'] }}
                            <span class="mx-1">·</span><span class="font-medium">Via:</span> {{ implode(', ', array_map('ucfirst', str_replace('_', '-', $card['channels']))) }}
                        </p>
                        @if ($card['status'] === 'protected')
                            <p class="text-xs text-brand-slate mt-1.5 italic">Protected — {{ $card['protected_reason'] }}</p>
                        @elseif ($card['override'])
                            <p class="text-xs text-brand-slate mt-1.5">
                                Last modified {{ $card['override']->updated_at->format('d M Y H:i') }} by {{ $card['override']->updater?->name ?? 'Not recorded' }}
                            </p>
                        @endif
                    </div>
                    <div class="flex items-center gap-3 whitespace-nowrap">
                        @if ($card['status'] !== 'protected')
                            @if ($card['override'])
                                <button wire:click="showHistory({{ $card['override']->id }})" type="button" class="text-xs text-brand-slate hover:underline">History</button>
                            @endif
                            @if ($canManage)
                                <button wire:click="openEditor('{{ $card['key'] }}')" type="button" class="text-sm text-navy hover:underline"
                                    wire:confirm="{{ ($isDirty && $editingKey !== $card['key']) ? 'Discard unsaved changes to &quot;'.($editingDefinition['label'] ?? '').'&quot; and edit &quot;'.$card['label'].'&quot; instead?' : '' }}"
                                >Edit</button>
                                @if ($card['override'])
                                    <button wire:click="restoreDefault('{{ $card['key'] }}')" wire:confirm="Restore the default wording for &quot;{{ $card['label'] }}&quot;? Your customisation will be removed." type="button" class="text-sm text-danger hover:underline">Restore Default</button>
                                @endif
                            @else
                                <button wire:click="openEditor('{{ $card['key'] }}')" type="button" class="text-sm text-brand-slate hover:underline">Preview</button>
                            @endif
                        @endif
                    </div>
                </div>
            </div>
        @empty
            <div class="bg-white border border-brand-border rounded-lg p-6 text-center text-sm text-brand-slate">No templates match these filters.</div>
        @endforelse
    </div>

    {{-- Editor panel — opened only via "Edit"/"Preview" above. data-editor-panel-top hooks into the
         app-wide auto-scroll observer (see resources/js/app.js) the same way a wizard step does, so
         opening it scrolls here automatically, below the sticky header (scroll-mt-20), once Livewire
         has actually inserted this panel into the DOM. --}}
    @if ($editingDefinition)
        {{-- wire:key changes with $editingKey so Livewire removes and re-inserts this whole block
             (rather than patching it in place) whenever the admin/landlord switches templates
             directly from one editor to another — the same convention the wizards use (see the
             MutationObserver comment in app.js) — so [data-editor-panel-top] is a genuinely new DOM
             node, and the auto-scroll fires, every time, not just on the very first open. --}}
        <div wire:key="comm-template-editor-{{ $editingKey }}" id="comm-template-editor" data-editor-panel-top tabindex="-1" class="scroll-mt-20 bg-white border border-brand-border rounded-lg p-5 mb-6">
            <button wire:click="closeEditor" type="button"
                wire:confirm="{{ $isDirty ? 'Discard unsaved changes to &quot;'.$editingDefinition['label'].'&quot;?' : '' }}"
                class="text-sm text-navy hover:underline mb-3 inline-flex items-center gap-1">&larr; Back to Templates</button>

            <div class="flex items-start justify-between mb-4">
                <div>
                    <h3 class="text-base font-semibold text-charcoal">Editing: {{ $editingDefinition['label'] }}</h3>
                    <p class="text-xs text-brand-slate mt-0.5">{{ $editingDefinition['description'] }}</p>
                    <p class="text-xs text-brand-slate mt-1">
                        <span class="font-medium">Channel(s):</span> {{ implode(', ', array_map('ucfirst', str_replace('_', '-', $editingDefinition['channels']))) }}
                        <span class="mx-1">·</span>
                        <span class="font-medium">Scope:</span>
                        @if ($editingStatus === 'customised_by_you') Your own customisation (overrides the platform default)
                        @elseif ($editingStatus === 'using_default') Platform default (you have not customised this)
                        @elseif ($editingStatus === 'platform_default_customised') Platform-wide default, customised by an administrator
                        @else Platform-wide default (original wording)
                        @endif
                    </p>
                </div>
                <button wire:click="closeEditor" type="button"
                    wire:confirm="{{ $isDirty ? 'Discard unsaved changes to &quot;'.$editingDefinition['label'].'&quot;?' : '' }}"
                    class="text-brand-slate hover:text-charcoal">&times;</button>
            </div>

            <form wire:submit.prevent="save" class="space-y-4">
                @if ($editingDefinition['default_subject'] !== null)
                    <div>
                        <x-input-label for="subject" value="Subject" />
                        <x-text-input id="subject" wire:model="subject" type="text" class="block w-full mt-1" :disabled="! $canManage" />
                        <x-input-error :messages="$errors->get('subject')" class="mt-1" />
                    </div>
                @endif

                @if (($editingDefinition['editor_type'] ?? 'plain') === 'html')
                    {{-- Rich HTML email body — identical pattern to the Legal & Compliance editor. --}}
                    <div x-data="legalDocumentEditor({ contentProperty: 'content', initialContent: @js($content) })">
                        <div>
                            <div class="flex items-center justify-between mb-1.5 flex-wrap gap-2">
                                <x-input-label value="Email body" class="!mb-0" />
                                <div class="flex gap-1.5">
                                    @foreach (['visual' => 'Visual', 'html' => 'HTML source', 'preview' => 'Preview'] as $modeValue => $modeLabel)
                                        <button wire:click="setEditorMode('{{ $modeValue }}')" type="button" class="px-2.5 py-1 text-xs rounded-md {{ $editorMode === $modeValue ? 'bg-navy text-white' : 'bg-offwhite text-brand-slate border border-brand-border' }}">{{ $modeLabel }}</button>
                                    @endforeach
                                </div>
                            </div>

                            <div wire:ignore style="display: {{ $editorMode === 'visual' ? 'block' : 'none' }};">
                                <div class="legal-editor"><div x-ref="editor"></div></div>
                            </div>

                            <div style="display: {{ $editorMode === 'html' ? 'block' : 'none' }};">
                                <textarea wire:model="content" rows="14" class="block w-full rounded-md border-brand-border text-sm font-mono" @disabled(! $canManage)></textarea>
                            </div>

                            <div style="display: {{ $editorMode === 'preview' ? 'block' : 'none' }};" class="border border-brand-border rounded-md">
                                <div class="px-4 py-2 text-xs text-brand-slate bg-offwhite border-b border-brand-border rounded-t-md">Preview — uses fictional sample data, not a real recipient's.</div>
                                <div class="prose prose-sm max-w-none p-4 max-h-[26rem] overflow-y-auto">
                                    {!! $preview['content'] ?? '' !!}
                                </div>
                            </div>
                            <x-input-error :messages="$errors->get('content')" class="mt-1" />
                        </div>

                        @if ($canManage)
                            <div class="mt-4" x-data="{ copied: null }">
                                <p class="text-xs font-semibold text-charcoal mb-1.5">Supported variables</p>
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach ($variableTokens as $token => $data)
                                        <span class="inline-flex items-center rounded border border-brand-border bg-offwhite text-xs overflow-hidden" title="{{ $data['description'] }}{{ $data['required'] ? ' (required)' : ' (optional)' }}">
                                            <button type="button"
                                                @if ($editorMode === 'visual') x-on:click="insertVariable('{{ $token }}')" @else disabled @endif
                                                class="px-2 py-1 font-mono text-charcoal {{ $editorMode === 'visual' ? 'hover:bg-teal/10' : 'opacity-60 cursor-not-allowed' }}">{{ $data['placeholder'] }}</button>
                                            <button type="button"
                                                x-on:click="navigator.clipboard.writeText(@js($data['placeholder'])); copied = '{{ $token }}'; setTimeout(() => copied === '{{ $token }}' && (copied = null), 1200)"
                                                class="px-1.5 py-1 border-l border-brand-border text-brand-slate hover:bg-teal/10">
                                                <span x-show="copied !== '{{ $token }}'">⧉</span>
                                                <span x-show="copied === '{{ $token }}'" class="text-success">✓</span>
                                            </button>
                                            @if ($data['required'])<span class="px-1.5 text-danger">*</span>@endif
                                        </span>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                @else
                    {{-- Plain-text body — this exact content is what's used for every channel this event actually sends on (in-app, email and/or SMS alike), matching how it's delivered today. --}}
                    <div>
                        <x-input-label value="Message" />
                        <textarea wire:model.live="content" rows="10" class="block w-full mt-1 rounded-md border-brand-border text-sm" @disabled(! $canManage)></textarea>
                        <x-input-error :messages="$errors->get('content')" class="mt-1" />
                        @if ($smsEstimate)
                            <p class="text-xs text-brand-slate mt-1">
                                {{ $smsEstimate['length'] }} characters · {{ $smsEstimate['encoding'] }} · ~{{ $smsEstimate['segments'] }} SMS segment{{ $smsEstimate['segments'] === 1 ? '' : 's' }} (estimate, for the rendered message — billing is a flat rate per message regardless of segment count)
                            </p>
                        @endif
                    </div>

                    @if ($canManage)
                        <div x-data="{ copied: null }">
                            <p class="text-xs font-semibold text-charcoal mb-1.5">Supported variables — click to copy, then paste into the message above</p>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach ($variableTokens as $token => $data)
                                    <button type="button" title="{{ $data['description'] }}{{ $data['required'] ? ' (required)' : ' (optional)' }}"
                                        x-on:click="navigator.clipboard.writeText('{{ $data['placeholder'] }}'); copied = '{{ $token }}'; setTimeout(() => copied === '{{ $token }}' && (copied = null), 1200)"
                                        class="inline-flex items-center gap-1 rounded border border-brand-border bg-offwhite px-2 py-1 text-xs font-mono text-charcoal hover:bg-teal/10">
                                        {{ $data['placeholder'] }}
                                        @if ($data['required'])<span class="text-danger">*</span>@endif
                                        <span x-show="copied === '{{ $token }}'" class="text-success">✓</span>
                                    </button>
                                @endforeach
                            </div>
                            <p class="text-xs text-brand-slate mt-2">Fields marked <span class="text-danger">*</span> are required and must appear somewhere in the message.</p>
                        </div>

                        <div class="border border-brand-border rounded-md">
                            <div class="px-4 py-2 text-xs text-brand-slate bg-offwhite border-b border-brand-border rounded-t-md">Preview — uses fictional sample data, not a real recipient's.</div>
                            <pre class="p-4 max-h-[16rem] overflow-y-auto text-sm whitespace-pre-wrap font-sans">{{ $preview['content'] ?? '' }}</pre>
                        </div>
                    @endif
                @endif

                @if ($canManage)
                    <div class="flex items-center gap-3">
                        <x-primary-button type="submit">Save</x-primary-button>
                        <x-secondary-button type="button" wire:click="closeEditor"
                            wire:confirm="{{ $isDirty ? 'Discard unsaved changes to &quot;'.$editingDefinition['label'].'&quot;?' : '' }}"
                        >Cancel</x-secondary-button>
                        @if ($editingDefinition)
                            <span class="text-xs text-brand-slate ml-auto">Saving takes effect for future communications only — nothing is sent now.</span>
                        @endif
                    </div>
                @endif
            </form>
        </div>
    @endif

    {{-- Customisation history modal. --}}
    <x-modal name="communication-template-history" max-width="lg">
        @if ($historyOverride)
            <div class="p-6">
                <div class="flex items-start justify-between mb-4">
                    <h3 class="text-base font-semibold text-charcoal">Customisation history</h3>
                    <button x-on:click="show = false" type="button" class="text-brand-slate hover:text-charcoal">&times;</button>
                </div>
                @if ($history->isEmpty())
                    <p class="text-sm text-brand-slate">No recorded activity yet.</p>
                @else
                    <ul class="divide-y divide-gray-100 text-sm">
                        @foreach ($history as $entry)
                            <li class="py-2 flex items-center justify-between">
                                <span class="text-charcoal">{{ $entry->description }}</span>
                                <span class="text-brand-slate text-xs whitespace-nowrap ml-4">{{ $entry->causer?->name ?? 'Not recorded' }} &middot; {{ $entry->created_at->format('d M Y H:i') }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
    </x-modal>
</div>
