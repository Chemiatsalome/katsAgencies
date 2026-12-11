import intlTelInput from 'intl-tel-input/intlTelInputWithUtils';
import 'intl-tel-input/styles';
import Quill from 'quill';

import { beginRequest, initGlobalLoadingIndicator } from './global-loading';

initGlobalLoadingIndicator();

import {
    Chart,
    BarController,
    LineController,
    BarElement,
    LineElement,
    PointElement,
    CategoryScale,
    LinearScale,
    Tooltip,
    Legend,
} from 'chart.js';

Chart.register(
    BarController,
    LineController,
    BarElement,
    LineElement,
    PointElement,
    CategoryScale,
    LinearScale,
    Tooltip,
    Legend
);

const NAVY = '#17324D';
const TEAL = '#168A8A';
const GRID = '#E2E8F0';
const TICK = '#64748B';

// A validation error, or a success flash banner (session('status') —
// see <div data-flash-status> in e.g. Admin Settings), can land anywhere on
// a long page (e.g. a form far below the fold) and, since Livewire updates
// the DOM in place rather than navigating, nothing otherwise draws the eye
// to it — it's easy to click "Save"/"Test Connection" and see no visible
// change at all. Whenever either appears anywhere on the page, scroll
// straight to it (and, for an error, focus its field), the same way a
// native browser form submission would. A MutationObserver (rather than
// hooking Livewire's own lifecycle events) catches this uniformly for
// every form without each one needing its own x-init scroll handler.
//
// The same observer also centrally covers every multi-step wizard
// (Properties\Wizard, Managers\Form, and any future one): each gives its
// per-step progress-indicator-and-content block a wire:key that changes
// with the step and a [data-wizard-step-top] marker (see each wizard's own
// blade comment), so Livewire always removes and re-inserts that whole
// block — rather than patching it in place — on every Next/Back. That
// "freshly added node" is indistinguishable, to this observer, from a
// freshly-added error list, which is exactly what gives validation errors
// priority: if goToStepN() fails validation, the step doesn't actually
// change (no new wire:key'd block is inserted) but a new error list is, so
// handleNewFeedback() below scrolls to the error instead of the step — the
// one place this must NOT scroll to the step's own top. Each marker's own
// scroll-mt-20 utility class (not JS) accounts for the layout's sticky
// header, since that offset is a CSS layout fact, not a runtime one.
//
// [data-editor-panel-top] is the same idea for any on-page "open an editor
// further down the page" interaction — currently the Communication Template
// Centre's editor panel (see manager.blade.php): it only exists in the DOM
// while a template is being edited, so opening one is itself a "freshly
// added node" this observer already watches for, with no extra plumbing.
const prefersReducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;

(() => {
    let scheduled = false;

    const matches = (node, selector) => node.matches?.(selector) || !! node.querySelector?.(selector);
    const find = (selector) => document.querySelector(selector);
    const scrollBehavior = () => (prefersReducedMotion() ? 'auto' : 'smooth');

    const handleNewFeedback = () => {
        scheduled = false;

        const errorList = find('ul.text-danger:not(:empty)');
        if (errorList) {
            errorList.scrollIntoView({ behavior: scrollBehavior(), block: 'center' });

            const field = errorList.closest('div, td')?.querySelector('input, select, textarea');
            field?.focus({ preventScroll: true });
            return;
        }

        const wizardStepTop = find('[data-wizard-step-top]');
        if (wizardStepTop) {
            wizardStepTop.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
            return;
        }

        const editorPanelTop = find('[data-editor-panel-top]');
        if (editorPanelTop) {
            editorPanelTop.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
            editorPanelTop.focus?.({ preventScroll: true });
            return;
        }

        const statusBanner = find('[data-flash-status]');
        statusBanner?.scrollIntoView({ behavior: scrollBehavior(), block: 'center' });
    };

    new MutationObserver((mutations) => {
        const hasNewFeedback = mutations.some((mutation) =>
            Array.from(mutation.addedNodes).some((node) =>
                node.nodeType === Node.ELEMENT_NODE
                && (matches(node, 'ul.text-danger') || matches(node, '[data-flash-status]') || matches(node, '[data-wizard-step-top]') || matches(node, '[data-editor-panel-top]'))
            )
        );

        if (hasNewFeedback && ! scheduled) {
            scheduled = true;
            // Livewire morphs the DOM in several small steps — waiting a
            // tick lets the feedback's own container finish laying out
            // before scrollIntoView measures its position.
            requestAnimationFrame(handleNewFeedback);
        }
    }).observe(document.body, { childList: true, subtree: true });
})();

document.addEventListener('alpine:init', () => {
    // Admin Legal & Compliance document editor (resources/css/app.css
    // styles the ".legal-editor" classes this renders). Quill, not Trix
    // or a hand-rolled contenteditable: this app has no editor dependency
    // yet, Quill's own toolbar directly covers every control Section 4 of
    // the admin-experience task asked for (headings, bold/italic/
    // underline, ordered/bullet lists, links) without extra plugins, it
    // emits/accepts plain semantic HTML (matching how legal document
    // content is already stored — see LegalDocument::content), and it's
    // actively maintained (2.x, 2024+) — unlike several lighter
    // alternatives that were considered and are effectively abandoned.
    //
    // The container this mounts into lives inside a `wire:ignore` block
    // (see legal-documents.blade.php) and is only ever removed from the
    // DOM when the whole draft form itself closes/reopens (showDraftForm
    // toggling in App\Livewire\Admin\Settings\LegalDocuments) — switching
    // between the Visual/HTML/Preview tabs purely toggles CSS visibility
    // server-side, so this init() runs once per form opening, not once
    // per tab click, and Quill's own internal state survives every
    // Livewire roundtrip in between undisturbed.
    window.Alpine.data('legalDocumentEditor', ({ contentProperty, initialContent }) => ({
        quill: null,
        _resyncHandler: null,

        init() {
            this.quill = new Quill(this.$refs.editor, {
                theme: 'snow',
                placeholder: 'Start writing the document…',
                modules: {
                    toolbar: [
                        [{ header: [2, 3, false] }],
                        ['bold', 'italic', 'underline'],
                        [{ list: 'ordered' }, { list: 'bullet' }],
                        ['link'],
                        ['clean'],
                    ],
                },
            });

            if (initialContent) {
                this.quill.clipboard.dangerouslyPasteHTML(initialContent);
            }

            // Deferred (3rd arg false), same convention as
            // locationAutocomplete below — every keystroke updates the
            // Livewire property locally without a network round trip; the
            // real save only happens on the form's own explicit submit.
            this.quill.on('text-change', () => {
                this.$wire.set(contentProperty, this.quill.root.innerHTML, false);
            });

            // Switching to HTML-source mode and back to Visual (see the
            // mode tabs) can change `content` out from under this Quill
            // instance, since the HTML textarea writes to the same
            // property directly — LegalDocuments::setEditorMode()
            // dispatches this event (a plain Livewire server-side
            // dispatch, delivered as a window CustomEvent) with the
            // current content whenever it switches TO visual mode, so
            // Quill's own DOM is resynced from whatever the property
            // actually holds at that moment instead of showing stale text.
            this._resyncHandler = (event) => {
                this.quill.setContents([]);
                this.quill.clipboard.dangerouslyPasteHTML(event.detail.html || '');
            };
            window.addEventListener('legal-editor-resync', this._resyncHandler);
        },

        insertVariable(token) {
            const placeholder = '{{' + token + '}}';
            const range = this.quill.getSelection(true);
            const index = range ? range.index : this.quill.getLength();
            this.quill.insertText(index, placeholder);
            this.quill.setSelection(index + placeholder.length);
        },

        destroy() {
            if (this._resyncHandler) {
                window.removeEventListener('legal-editor-resync', this._resyncHandler);
            }
        },
    }));

    // Communication Template Centre (resources/views/livewire/communication-templates/manager.blade.php),
    // shared by both the admin and landlord settings tabs. Opening the editor
    // itself is handled by the app-wide auto-scroll observer above (via
    // [data-editor-panel-top], the same pattern a wizard step already uses) —
    // this component only covers the one thing that observer can't: scrolling
    // BACK to a specific catalogue card once the editor closes (the card
    // isn't a freshly-added node, so the observer never sees it), and the
    // transient "✓ Saved" pill on that same card.
    window.Alpine.data('communicationTemplateCentre', () => ({
        justSavedKey: null,
        _closedHandler: null,

        init() {
            this._closedHandler = (event) => {
                const { key, saved } = event.detail;

                this.$nextTick(() => {
                    document.getElementById('comm-template-card-' + key)
                        ?.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'center' });
                });

                if (saved) {
                    this.justSavedKey = key;
                    setTimeout(() => {
                        if (this.justSavedKey === key) {
                            this.justSavedKey = null;
                        }
                    }, 3000);
                }
            };
            window.addEventListener('communication-template-editor-closed', this._closedHandler);
        },

        destroy() {
            if (this._closedHandler) {
                window.removeEventListener('communication-template-editor-closed', this._closedHandler);
            }
        },
    }));

    // Address autocomplete for Add/Edit Property (see
    // resources/views/components/location-autocomplete.blade.php). Talks
    // only to this app's own /manage/geocoding/autocomplete proxy — never
    // to a mapping API directly, so no API key is ever present in the
    // browser. A suggestion only reaches the Livewire component's actual
    // `address`/lat/lon properties when the landlord explicitly clicks (or
    // arrows-to + Enters) one; plain typing alone commits as manual text
    // on blur, with coordinates left null, which is exactly the existing
    // (pre-autocomplete) behaviour for that field.
    window.Alpine.data('locationAutocomplete', ({ endpoint, addressProperty, latProperty, lonProperty, initial, countryProperty }) => ({
        query: initial || '',
        suggestions: [],
        open: false,
        loading: false,
        errorMessage: '',
        confirmed: !!initial,
        highlightedIndex: -1,
        _debounceTimer: null,

        onInput() {
            this.confirmed = false;
            this.errorMessage = '';
            this.highlightedIndex = -1;
            // Deferred (3rd arg false) — every keystroke updates the
            // component's local state without a network round trip; the
            // value is only actually sent on the next real Livewire action
            // (e.g. the form's own submit).
            this.$wire.set(addressProperty, this.query, false);
            if (latProperty) this.$wire.set(latProperty, null, false);
            if (lonProperty) this.$wire.set(lonProperty, null, false);

            clearTimeout(this._debounceTimer);

            if (this.query.trim().length < 3) {
                this.suggestions = [];
                this.open = false;
                return;
            }

            this._debounceTimer = setTimeout(() => this.search(), 350);
        },

        async search() {
            this.loading = true;
            // The local "Searching…" text above already tells this field's
            // own user what's happening; this just lets the one request
            // this app makes outside Livewire also register on the global
            // indicator, same as every Livewire action does.
            const finishGlobalRequest = beginRequest();

            try {
                // Read live, not captured at init — the registration form's
                // country dropdown can change after this component mounts,
                // and suggestions should follow whatever's currently picked.
                const country = countryProperty ? this.$wire.get(countryProperty) : null;
                const countryQs = country ? `&country=${encodeURIComponent(country)}` : '';
                const response = await fetch(`${endpoint}?q=${encodeURIComponent(this.query)}${countryQs}`, {
                    headers: { Accept: 'application/json' },
                });
                const data = await response.json();

                this.suggestions = data.suggestions || [];
                this.errorMessage = data.error || '';
                this.open = this.suggestions.length > 0;
                this.highlightedIndex = -1;
            } catch (e) {
                this.suggestions = [];
                this.errorMessage = 'Location search is temporarily unavailable — enter the address manually.';
                this.open = false;
            } finally {
                this.loading = false;
                finishGlobalRequest();
            }
        },

        select(suggestion) {
            this.query = suggestion.label;
            this.confirmed = true;
            this.open = false;
            this.suggestions = [];
            this.$wire.set(addressProperty, suggestion.label);
            if (latProperty) this.$wire.set(latProperty, suggestion.lat);
            if (lonProperty) this.$wire.set(lonProperty, suggestion.lon);
        },

        selectHighlighted() {
            if (this.highlightedIndex >= 0 && this.suggestions[this.highlightedIndex]) {
                this.select(this.suggestions[this.highlightedIndex]);
            } else {
                this.commitManual();
            }
        },

        highlightNext() {
            if (! this.open || this.suggestions.length === 0) return;
            this.highlightedIndex = Math.min(this.highlightedIndex + 1, this.suggestions.length - 1);
        },

        highlightPrev() {
            if (! this.open || this.suggestions.length === 0) return;
            this.highlightedIndex = Math.max(this.highlightedIndex - 1, 0);
        },

        commitManual() {
            this.open = false;
            this.$wire.set(addressProperty, this.query);
        },

        clearConfirmation() {
            this.confirmed = false;
            this.$refs.input?.focus();
        },
    }));

    // Registration's phone field — a country-flag dropdown attached
    // directly to the input (intl-tel-input manages its own UI; nothing
    // else needs rendering for it). The same ISO2 code it resolves also
    // drives the location-autocomplete's country bias on the same page,
    // via countryProperty, so picking a country once applies to both
    // fields rather than asking the landlord to pick it twice.
    window.Alpine.data('phoneCountryInput', ({ phoneProperty, countryProperty, initialCountry }) => ({
        init() {
            // v29's API: there's no "auto" sentinel for initialCountry — leaving
            // it empty is what triggers initialCountryLookup (the geoIpLookup
            // replacement, which now returns a Promise instead of taking a
            // callback).
            intlTelInput(this.$refs.phone, {
                initialCountry: initialCountry || '',
                initialCountryLookup: () => Promise.resolve('ke'),
            });

            // Deliberately not stashed as `this.iti` — Alpine deep-wraps every
            // property on this component in a reactive Proxy, and the Iti
            // instance's methods read native private (#foo) fields, which throw
            // "Cannot read private member" when called with `this` bound to that
            // Proxy instead of the real instance. The plugin itself stores the
            // unwrapped instance on the input element (`el.iti`), which Alpine's
            // reactivity never touches, so read it from there instead.
            const sync = () => {
                const iti = this.$refs.phone.iti;
                const data = iti.getSelectedCountry();
                if (data?.iso2) {
                    this.$wire.set(countryProperty, data.iso2.toUpperCase(), false);
                }
                this.$wire.set(phoneProperty, iti.getNumber() || this.$refs.phone.value, false);
            };

            this.$refs.phone.addEventListener('countrychange', sync);
            this.$refs.phone.addEventListener('input', sync);
            sync();
        },

        destroy() {
            this.$refs.phone.iti?.destroy();
        },
    }));

    window.Alpine.data('platformRentChart', (months) => ({
        init() {
            new Chart(this.$refs.canvas, {
                type: 'bar',
                data: {
                    labels: months.map((m) => m.label),
                    datasets: [
                        {
                            label: 'Expected',
                            data: months.map((m) => m.expected),
                            backgroundColor: NAVY,
                            borderRadius: 4,
                            maxBarThickness: 24,
                        },
                        {
                            label: 'Collected',
                            data: months.map((m) => m.collected),
                            backgroundColor: TEAL,
                            borderRadius: 4,
                            maxBarThickness: 24,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: (ctx) => `${ctx.dataset.label}: KSh ${ctx.parsed.y.toLocaleString()}`,
                            },
                        },
                    },
                    scales: {
                        x: {
                            grid: { display: false },
                            ticks: { color: TICK, font: { family: 'Figtree', size: 12 } },
                        },
                        y: {
                            beginAtZero: true,
                            grid: { color: GRID },
                            border: { display: false },
                            ticks: {
                                color: TICK,
                                font: { family: 'Figtree', size: 12 },
                                callback: (value) => 'KSh ' + Number(value).toLocaleString(),
                            },
                        },
                    },
                },
            });
        },
    }));

    window.Alpine.data('occupancyStatusChart', (rows) => ({
        init() {
            new Chart(this.$refs.canvas, {
                type: 'bar',
                data: {
                    labels: rows.map((r) => r.label),
                    datasets: [
                        {
                            data: rows.map((r) => r.count),
                            backgroundColor: rows.map((r) => r.color),
                            borderRadius: 4,
                            maxBarThickness: 20,
                        },
                    ],
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: (ctx) => `${ctx.parsed.x} unit${ctx.parsed.x === 1 ? '' : 's'}`,
                            },
                        },
                    },
                    scales: {
                        x: {
                            beginAtZero: true,
                            grid: { color: GRID },
                            border: { display: false },
                            ticks: { color: TICK, font: { family: 'Figtree', size: 12 }, precision: 0 },
                        },
                        y: {
                            grid: { display: false },
                            ticks: { color: TICK, font: { family: 'Figtree', size: 12 } },
                        },
                    },
                },
            });
        },
    }));

    window.Alpine.data('landlordCashflowChart', (months) => ({
        init() {
            new Chart(this.$refs.canvas, {
                data: {
                    labels: months.map((m) => m.label),
                    datasets: [
                        {
                            type: 'bar',
                            label: 'Income',
                            data: months.map((m) => m.income),
                            backgroundColor: TEAL,
                            borderRadius: 4,
                            maxBarThickness: 24,
                        },
                        {
                            type: 'bar',
                            label: 'Expenses',
                            data: months.map((m) => m.expenses),
                            backgroundColor: '#C94A4A',
                            borderRadius: 4,
                            maxBarThickness: 24,
                        },
                        {
                            type: 'line',
                            label: 'Net',
                            data: months.map((m) => m.net),
                            borderColor: NAVY,
                            backgroundColor: NAVY,
                            tension: 0.3,
                            pointRadius: 3,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: { color: TICK, font: { family: 'Figtree', size: 12 } },
                        },
                        tooltip: {
                            callbacks: {
                                label: (ctx) => `${ctx.dataset.label}: KSh ${ctx.parsed.y.toLocaleString()}`,
                            },
                        },
                    },
                    scales: {
                        x: {
                            grid: { display: false },
                            ticks: { color: TICK, font: { family: 'Figtree', size: 12 } },
                        },
                        y: {
                            grid: { color: GRID },
                            border: { display: false },
                            ticks: {
                                color: TICK,
                                font: { family: 'Figtree', size: 12 },
                                callback: (value) => 'KSh ' + Number(value).toLocaleString(),
                            },
                        },
                    },
                },
            });
        },
    }));
});
