@props([
    'storageKey',
    'heading' => 'Before you continue',
])

{{--
    A small, dismissible reminder for a page/section easy to rush through
    without reading the inline instructions already on it — not a modal,
    doesn't block the form. Dismissal is remembered in localStorage (same
    convention as the sidebar's own collapse state in nav-group.blade.php),
    keyed by storage-key, so once dismissed it stays dismissed on this
    device without needing a database column.
--}}
<div
    x-data="{ dismissed: (localStorage.getItem('floating-tip-{{ $storageKey }}') ?? '0') === '1' }"
    x-show="!dismissed"
    x-cloak
    class="fixed bottom-4 right-4 z-40 max-w-xs"
>
    <div class="bg-navy text-white rounded-lg shadow-lg border border-navy-dark/50 p-4 text-sm">
        <div class="flex items-start justify-between gap-3">
            <p class="font-semibold">{{ $heading }}</p>
            <button
                type="button"
                @click="dismissed = true; localStorage.setItem('floating-tip-{{ $storageKey }}', '1')"
                class="text-white/60 hover:text-white shrink-0"
                aria-label="Dismiss"
            >&times;</button>
        </div>
        <div class="mt-1 text-white/80">
            {{ $slot }}
        </div>
    </div>
</div>
