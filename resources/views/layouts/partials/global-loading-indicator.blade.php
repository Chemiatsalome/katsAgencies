{{--
    Application-wide loading feedback, shared by every layout (admin,
    tenant, guest). Visibility is driven entirely by
    resources/js/global-loading.js — see that file for which backend
    communication mechanisms it covers (Livewire component requests,
    wire:navigate page transitions, and the one raw fetch() call this app
    makes outside Livewire).

    Deliberately not a modal and not inside any page's own layout flow: it's
    fixed, 4px tall, pointer-events-none, so it never blocks a click or
    covers content underneath it.
--}}
<div id="global-loading-indicator" class="fixed inset-x-0 top-0 z-[9999] h-1 overflow-hidden pointer-events-none" aria-hidden="true">
    <div id="global-loading-bar" class="h-full w-1/3 bg-teal"></div>
</div>
<p id="global-loading-status" class="sr-only" role="status" aria-live="polite"></p>
