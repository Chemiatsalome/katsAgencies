// Framework-agnostic, DOM-free concurrency tracker for the global loading
// indicator (see global-loading.js, which wires this to the actual bar/
// status elements). Pulled out on its own so the tracking rules — one
// token per request, a per-token timeout, late completions being safe —
// can be unit tested with fake timers and no DOM at all.
//
// Design note: earlier version of this file used a single shared integer
// counter plus one shared 15s watchdog that, on firing, reset that counter
// to zero outright. That was unsafe — if the watchdog fired while a
// different request was still genuinely in flight, that reset wiped out
// the still-active request's contribution to the count too, and that
// request's own eventual (late) completion callback would then decrement
// an already-wrong number, corrupting the state for whatever request
// started afterwards. A Set of per-request tokens, each with its own
// timeout that only ever removes its own token, has no such shared state
// to corrupt: removing one token can never affect any other token's
// presence in the set.
export function createRequestTracker({
    showDelayMs = 200,
    requestTimeoutMs = 15000,
    onShow = () => {},
    onHide = () => {},
} = {}) {
    const active = new Set();
    let showTimer = null;
    let visible = false;
    let nextId = 0;

    function reveal() {
        showTimer = null;
        if (visible) return;
        visible = true;
        onShow();
    }

    function conceal() {
        if (showTimer !== null) {
            clearTimeout(showTimer);
            showTimer = null;
        }
        if (!visible) return;
        visible = false;
        onHide();
    }

    // Re-derives visibility from the current set, rather than incrementing/
    // decrementing a separate flag — the set is the single source of
    // truth, so there's nothing else that can drift out of sync with it.
    function sync() {
        if (active.size > 0) {
            if (!visible && showTimer === null) {
                showTimer = setTimeout(reveal, showDelayMs);
            }
        } else {
            conceal();
        }
    }

    /**
     * Starts tracking one request. Returns a finish() function — call it
     * exactly once, on success OR failure; calling it again, or calling it
     * after this request's own timeout has already fired, is always a
     * harmless no-op. Safe to have any number of these outstanding at
     * once, from any mechanism (Livewire request, wire:navigate, a raw
     * fetch()) — they all share the same set.
     */
    function begin() {
        const token = Symbol(`request-${nextId++}`);
        active.add(token);
        sync();

        let finished = false;

        // A request-specific safety net, not a general-purpose reset: if
        // this particular request never calls finish() (e.g. a dropped
        // wire:navigate fetch — see the navigate-lifecycle note in
        // global-loading.js), drop only this token. Every other
        // outstanding request's own token, and its own timeout, is
        // completely untouched.
        const watchdog = setTimeout(() => {
            if (finished) return;
            finished = true;
            active.delete(token);
            sync();
        }, requestTimeoutMs);

        return function finish() {
            if (finished) return;
            finished = true;
            clearTimeout(watchdog);
            // If the watchdog already fired and removed this token, this
            // delete() is a no-op — Set.delete() on a missing value simply
            // returns false, it never throws or affects other entries.
            active.delete(token);
            sync();
        };
    }

    return {
        begin,
        isVisible: () => visible,
        activeCount: () => active.size,
    };
}
