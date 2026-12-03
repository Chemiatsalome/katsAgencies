import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { createRequestTracker } from './request-tracker';

// Covers the request-tracking rules that the global loading indicator
// depends on, in isolation from the DOM and from Livewire — see
// global-loading.js for how this is actually wired up to the real bar.
describe('createRequestTracker', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    function makeTracker(overrides = {}) {
        const onShow = vi.fn();
        const onHide = vi.fn();
        const tracker = createRequestTracker({
            showDelayMs: 200,
            requestTimeoutMs: 15000,
            onShow,
            onHide,
            ...overrides,
        });
        return { tracker, onShow, onHide };
    }

    it('does not show the indicator for a request that finishes before the show delay', () => {
        const { tracker, onShow, onHide } = makeTracker();

        const finish = tracker.begin();
        vi.advanceTimersByTime(100);
        finish();
        vi.advanceTimersByTime(1000);

        expect(onShow).not.toHaveBeenCalled();
        expect(onHide).not.toHaveBeenCalled();
        expect(tracker.isVisible()).toBe(false);
    });

    it('shows the indicator once a request outlasts the show delay', () => {
        const { tracker, onShow } = makeTracker();

        tracker.begin();
        vi.advanceTimersByTime(200);

        expect(onShow).toHaveBeenCalledTimes(1);
        expect(tracker.isVisible()).toBe(true);
    });

    it('keeps the indicator visible until every overlapping request finishes, and hides once the last one does', () => {
        const { tracker, onShow, onHide } = makeTracker();

        const finishA = tracker.begin();
        vi.advanceTimersByTime(50);
        const finishB = tracker.begin();
        vi.advanceTimersByTime(200);

        expect(onShow).toHaveBeenCalledTimes(1);
        expect(tracker.activeCount()).toBe(2);

        finishA();
        expect(tracker.isVisible()).toBe(true); // B still active
        expect(onHide).not.toHaveBeenCalled();

        finishB();
        expect(tracker.isVisible()).toBe(false);
        expect(onHide).toHaveBeenCalledTimes(1);
    });

    it('a timed-out request does not hide the indicator while another request is still active, and does not corrupt its tracking', () => {
        const { tracker, onHide } = makeTracker({ requestTimeoutMs: 1000 });

        tracker.begin(); // begins at t=0, times out at t=1000, will never finish
        vi.advanceTimersByTime(100); // t=100
        const finishB = tracker.begin(); // begins at t=100, times out at t=1100
        vi.advanceTimersByTime(300); // t=400 — indicator now visible (past 200ms delay)

        vi.advanceTimersByTime(650); // t=1050 — past A's timeout (1000), well before B's (1100)

        // A's timeout must not have hidden the indicator — B is still active.
        expect(tracker.isVisible()).toBe(true);
        expect(onHide).not.toHaveBeenCalled();
        expect(tracker.activeCount()).toBe(1);

        finishB();
        expect(tracker.isVisible()).toBe(false);
        expect(onHide).toHaveBeenCalledTimes(1);
    });

    it('a late completion from an already-timed-out request is a harmless no-op and does not affect a newer request', () => {
        const { tracker, onHide } = makeTracker({ requestTimeoutMs: 1000 });

        const finishA = tracker.begin();
        vi.advanceTimersByTime(1000); // A's watchdog fires — A is dropped
        expect(tracker.activeCount()).toBe(0);
        expect(onHide).toHaveBeenCalledTimes(1); // conceal() ran once, for A's own timeout

        const finishB = tracker.begin();
        vi.advanceTimersByTime(200); // B is now visibly active

        // A's real network response finally arrives, long after it timed out.
        finishA();

        // Must not have touched B's tracking at all.
        expect(tracker.activeCount()).toBe(1);
        expect(tracker.isVisible()).toBe(true);

        finishB();
        expect(tracker.activeCount()).toBe(0);
        expect(tracker.isVisible()).toBe(false);
    });

    it('calling finish() more than once is a no-op the second time', () => {
        const { tracker, onHide } = makeTracker();

        const finish = tracker.begin();
        vi.advanceTimersByTime(200);

        finish();
        expect(onHide).toHaveBeenCalledTimes(1);

        finish(); // second call
        expect(onHide).toHaveBeenCalledTimes(1); // unchanged
        expect(tracker.activeCount()).toBe(0);
    });

    it('a new request behaves normally after an earlier, unrelated request has already timed out', () => {
        const { tracker, onShow, onHide } = makeTracker({ requestTimeoutMs: 500 });

        tracker.begin(); // abandoned, will time out
        vi.advanceTimersByTime(500);
        expect(tracker.activeCount()).toBe(0);

        onShow.mockClear();
        onHide.mockClear();

        const finish = tracker.begin();
        vi.advanceTimersByTime(100);
        finish(); // finishes well inside the show delay
        vi.advanceTimersByTime(1000);

        expect(onShow).not.toHaveBeenCalled();
        expect(onHide).not.toHaveBeenCalled();
        expect(tracker.activeCount()).toBe(0);
    });

    it('a failed request clears its own loading state the same as a successful one', () => {
        const { tracker, onHide } = makeTracker();

        const finish = tracker.begin();
        vi.advanceTimersByTime(200);
        expect(tracker.isVisible()).toBe(true);

        // Simulates Livewire's fail() callback invoking the same finish().
        finish();

        expect(tracker.isVisible()).toBe(false);
        expect(onHide).toHaveBeenCalledTimes(1);
    });
});
