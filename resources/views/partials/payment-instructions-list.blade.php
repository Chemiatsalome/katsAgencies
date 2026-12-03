{{--
    Shared between the tenant Pay Rent page and the landlord's own
    "preview what tenants will see" panel — one rendering, two call sites,
    so they can never drift apart. $methods is an array/collection of
    ['label' => string, 'details' => array<string,string>, 'additional_instructions' => ?string],
    already filtered to enabled-only and already resolved for the specific
    property (or landlord default) this tenant/preview applies to.
--}}
<div class="space-y-3">
    @foreach ($methods as $item)
        <div class="rounded-md border border-brand-border p-3 text-sm">
            <p class="font-semibold text-charcoal">{{ $item['label'] }}</p>
            <dl class="mt-1 space-y-1">
                @foreach ($item['details'] as $fieldLabel => $value)
                    @if (filled($value))
                        <div class="flex items-center gap-2">
                            <dt class="text-xs text-brand-slate">{{ $fieldLabel }}:</dt>
                            <dd class="text-xs font-medium text-charcoal" x-data x-on:click="navigator.clipboard && navigator.clipboard.writeText('{{ $value }}')">
                                {{ $value }}
                                <button type="button" class="ml-1 text-teal hover:underline" x-on:click.stop="navigator.clipboard && navigator.clipboard.writeText('{{ $value }}')" title="Copy">⧉</button>
                            </dd>
                        </div>
                    @endif
                @endforeach
            </dl>
            @if (filled($item['additional_instructions'] ?? null))
                <p class="mt-2 text-xs text-brand-slate">{{ $item['additional_instructions'] }}</p>
            @endif
        </div>
    @endforeach
</div>
