@props(['target' => null, 'loadingText' => 'Please wait…', 'variant' => 'primary'])

{{--
    One reusable submit/action button that shows a spinner, swaps to a
    contextual loading message, and disables itself for the duration of a
    Livewire request — instead of every page re-implementing its own
    wire:loading.attr/wire:target/text-swap boilerplate (the pattern a
    handful of pages, e.g. Tenant\PayRent, already did by hand).

    `target` is optional — a method name to scope this to (so only the
    button for that specific action reacts, on a page with several). Left
    out, it reacts to any request this component makes, which is correct
    for a page with exactly one action (e.g. a registration/login form).

    wire:target is folded into $attributes (merged below) rather than
    echoed as a separate raw string directly inside the <x-dynamic-component>
    tag — Blade's component-tag compiler parses that tag's attribute list
    with its own regex, and a bare <?php ... ?>/{!! !!} block sitting in
    it (rather than the already-supported {{ $attributes }} form) breaks
    that parsing silently, leaving the whole tag uncompiled.
--}}

@php
    if ($target) {
        $attributes = $attributes->merge(['wire:target' => $target]);
    }
@endphp

<x-dynamic-component :component="$variant.'-button'" wire:loading.attr="disabled" {{ $attributes }}>
    <span @if ($target) wire:loading.remove wire:target="{{ $target }}" @else wire:loading.remove @endif>{{ $slot }}</span>
    <span
        class="inline-flex items-center gap-2"
        @if ($target) wire:loading wire:target="{{ $target }}" @else wire:loading @endif
    >
        <svg class="animate-spin h-4 w-4 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
        </svg>
        {{ $loadingText }}
    </span>
</x-dynamic-component>
