// Single, application-wide "something is loading" indicator — a slim top
// bar plus a visually-hidden status announcement for screen readers.
//
// The actual concurrency/timeout tracking lives in request-tracker.js
// (framework-agnostic, unit tested there). This file is just the DOM glue:
// it tells the tracker when to show/hide the real bar and status text, and
// registers the three mechanisms this app actually has — Livewire
// component requests, Livewire wire:navigate page transitions, and the one
// raw fetch() call (location-autocomplete) that bypasses Livewire
// entirely. See the callers in initGlobalLoadingIndicator() below.
import { createRequestTracker } from './request-tracker';

// Fast requests (the common case) shouldn't flash the bar on screen just to
// hide it again a moment later — only reveal it once something has
// genuinely been pending for a little while.
const SHOW_DELAY_MS = 200;

// wire:navigate exposes a "navigation started" hook but no matching
// success/failure callback (see navigate.request in vendor/livewire —
// there's no respond/succeed/fail like the component-request hook gets), so
// a navigation that errors before Livewire's own `livewire:navigated` event
// fires would otherwise leave its token tracked forever. This per-request
// timeout is the mitigation for that one gap — it is not a true navigation
// failure signal (Livewire's navigate plugin doesn't expose one), just a
// safe fallback that only ever affects the one request it belongs to.
const REQUEST_TIMEOUT_MS = 15000;

let bar = null;
let status = null;

const tracker = createRequestTracker({
    showDelayMs: SHOW_DELAY_MS,
    requestTimeoutMs: REQUEST_TIMEOUT_MS,
    onShow: () => {
        bar?.classList.add('is-visible');
        if (status) status.textContent = 'Processing your request…';
    },
    onHide: () => {
        bar?.classList.remove('is-visible');
        if (status) status.textContent = '';
    },
});

/**
 * Call at the start of any server-bound unit of work. Returns a finish()
 * function — call it exactly once, on success OR failure, when that unit
 * of work is done. Safe to have many of these in flight at once: the
 * indicator only disappears once every outstanding one has finished, and
 * one request finishing (or timing out) never affects any other.
 */
export function beginRequest() {
    return tracker.begin();
}

export function initGlobalLoadingIndicator() {
    bar = document.getElementById('global-loading-bar');
    status = document.getElementById('global-loading-status');

    if (! bar) return;

    // Every Livewire component action/update (property save, approve a
    // tenant application, confirm a payout, etc.) goes through this one
    // hook — Livewire batches same-tick component updates into a single
    // request, and fires this once per actual HTTP call to
    // /livewire/update, so this single registration covers every Livewire
    // component on every page without each one needing its own wiring.
    document.addEventListener('livewire:init', () => {
        window.Livewire.hook('request', ({ succeed, fail }) => {
            const finish = beginRequest();
            succeed(finish);
            fail(finish);
        });
    });

    // wire:navigate swaps the whole page body via a background fetch
    // rather than a full browser navigation — a separate mechanism from
    // the component-request hook above, so it needs its own pair of
    // lifecycle events. Paired oldest-start-to-next-finish (FIFO): which
    // particular outstanding navigation a given `navigated` event is
    // "for" doesn't change what's shown (every token is interchangeable —
    // the bar only cares how many are outstanding), but FIFO is the more
    // natural reading of "pair each navigation start with its
    // corresponding completion" when navigations are expected to usually
    // resolve in the order they started.
    const navigationFinishers = [];
    document.addEventListener('livewire:navigate', () => {
        navigationFinishers.push(beginRequest());
    });
    document.addEventListener('livewire:navigated', () => {
        navigationFinishers.shift()?.();
    });
}
