/*
 | <x-busy-overlay>: while a slow step of an import page runs (Check, Import,
 | Save, Download report…) or its file is uploading, the whole page is covered
 | and nothing on it can be pressed (owner, 2026-11-12).
 |
 | The panels for the server steps are shown by Livewire's own wire:loading;
 | this only adds what wire:loading cannot do:
 |   - real progress, step by step: an action using ReportsProgress streams
 |     messages down its running request (Livewire's stream(), name
 |     "busy-progress:<component id>", content JSON - see
 |     App\Support\Progress\ProgressTracker). Livewire.hook('stream') hands
 |     them over, so no wire:stream element is needed. `run` holds the latest;
 |     it is cleared when the component sends its next request, so a new
 |     action starts from the plain spinner;
 |   - the upload panel, with how much of the file has gone, from Livewire's
 |     livewire-upload-* events (only the ones from this component's inputs).
 |     At 100% it moves on to "Checking the file…" until the server has
 |     taken the file (livewire-upload-finish comes after that round trip);
 |   - keys: while anything shows, Tab, Enter, Space and Escape do nothing, so
 |     a focused button cannot be pressed from the keyboard either and a
 |     drawer does not close under the import;
 |   - closing or reloading the tab asks first;
 |   - work on the queue (owner, 2026-11-13): the page's poll renders where
 |     a queued job has got to into data-background on the root (see
 |     App\Support\Progress\BackgroundProgress). Livewire's morph changes
 |     that attribute on every poll; a MutationObserver reads it into
 |     `background`, which shows the same card. Empty = nothing running.
 */

import { word } from './words';

const BLOCKED_KEYS = ['Tab', 'Enter', ' ', 'Escape'];
const STREAM = 'busy-progress';

export default function busyOverlay(words = {}) {
    return {
        words,
        uploading: false,
        progress: 0,
        /** The latest progress message of the running action, or null. */
        run: null,
        /** The queued work of the page, as its last render saw it, or null. */
        background: null,
        unhooks: [],

        init() {
            this.readBackground();
            const watch = new MutationObserver(() => this.readBackground());
            watch.observe(this.$root, { attributes: true, attributeFilter: ['data-background'] });
            this.unhooks.push(() => watch.disconnect());

            const livewire = window.Livewire;
            if (!livewire?.hook) return;

            this.unhooks.push(
                livewire.hook('stream', ({ name, content }) => {
                    if (name !== `${STREAM}:${this.componentId()}`) return;
                    this.receive(content);
                }),
                livewire.hook('commit', ({ component, commit, succeed, fail }) => {
                    if (component?.id !== this.componentId()) return;
                    this.run = null;

                    // The upload ends with Livewire's own _finishUpload (or
                    // _uploadErrored) request. Its livewire-upload-finish event is
                    // fired on the file box - and when the page swaps that box for
                    // the file's name, the box is gone and the event never reaches
                    // the window: the cover stayed on "Checking the file…" for ever.
                    // So the end of that request ends the upload, box or no box.
                    const ending = (commit?.calls ?? []).some((call) =>
                        ['_finishUpload', '_uploadErrored'].includes(call?.method),
                    );
                    if (!ending) return;
                    const end = () => {
                        this.uploading = false;
                    };
                    succeed(end);
                    fail(end);
                }),
            );
        },

        destroy() {
            this.unhooks.forEach((off) => typeof off === 'function' && off());
            this.unhooks = [];
        },

        componentId() {
            return this.$root.closest('[wire\\:id]')?.getAttribute('wire:id') ?? null;
        },

        /** One message from the server: JSON text (or the object itself). */
        receive(content) {
            const message = this.parse(content);
            if (message) this.run = message;
        },

        /** The page's queued work from data-background (empty: none). */
        readBackground() {
            this.background = this.parse(this.$root.dataset.background ?? '');
        },

        /** A progress message, checked and clamped; null when it is not one. */
        parse(content) {
            let message = content;
            try {
                if (typeof content === 'string') message = content === '' ? null : JSON.parse(content);
            } catch {
                return null;
            }
            if (!message || !Array.isArray(message.steps) || message.steps.length === 0) return null;

            return {
                steps: message.steps.map(String),
                step: Math.max(1, Math.min(message.steps.length, Number(message.step) || 1)),
                count: message.count ?? null,
                note: message.note ?? null,
                // null: a step with nothing to count - the bar moves without a number.
                percent:
                    message.percent === null
                        ? null
                        : Math.max(0, Math.min(100, Math.floor(Number(message.percent) || 0))),
                finished: Boolean(message.finished),
            };
        },

        /** done / now / later, for step i (0-based) of message v. */
        stepState(v, i) {
            if (v.finished || i < v.step - 1) return 'done';
            return i === v.step - 1 ? 'now' : 'later';
        },

        stepOf(v) {
            return String(this.words.stepOf ?? word('Step :step of :count'))
                .replace(':step', String(v.step))
                .replace(':count', String(v.steps.length));
        },

        title(v) {
            if (v.finished) return this.words.finishing ?? word('Finishing…');
            return v.steps[v.step - 1] ?? '';
        },

        /** The upload as two steps: the file going up, then the server taking it. */
        uploadRun() {
            if (!this.uploading) return null;
            const sent = this.progress >= 100;

            // The file is up and the server streams its own steps (a check run
            // from updatedFile): "File uploaded" ticked, then the server's steps
            // with its real counts. `run` is cleared on every commit, so an old
            // message never shows here.
            if (sent && this.run) {
                return {
                    ...this.run,
                    steps: [this.words.uploaded, ...this.run.steps],
                    step: this.run.step + 1,
                };
            }

            return {
                steps: [sent ? this.words.uploaded : this.words.uploading, this.words.checking],
                step: sent ? 2 : 1,
                count: null,
                note: null,
                // How much of the file has gone - the one thing the browser can
                // measure. Once it is all up, step 2's spinner says the server
                // is still at it.
                percent: Math.floor(this.progress),
                finished: false,
            };
        },

        /** The event came from a file box of the component this overlay is in. */
        mine(event) {
            const own = this.$root.closest('[wire\\:id]');
            const target = event.target;

            return own !== null && target instanceof Element && target.closest('[wire\\:id]') === own;
        },

        uploadStarted(event) {
            if (!this.mine(event)) return;
            this.progress = 0;
            this.uploading = true;
        },

        uploadProgressed(event) {
            if (!this.mine(event)) return;
            this.progress = Math.max(0, Math.min(100, Number(event.detail?.progress ?? 0)));
        },

        uploadEnded(event) {
            if (!this.mine(event)) return;
            this.uploading = false;
        },

        /** Any panel of this overlay on screen right now. */
        busy() {
            if (this.uploading) return true;

            return Array.from(this.$root.querySelectorAll('[data-busy-panel]')).some(
                (panel) => panel.getClientRects().length > 0,
            );
        },

        guardKeys(event) {
            if (!BLOCKED_KEYS.includes(event.key) || !this.busy()) return;
            event.preventDefault();
            event.stopImmediatePropagation();
        },

        guardUnload(event) {
            // A page reloading itself on purpose (a request that never came back).
            if (window.busyOverlayLeaving) return;
            if (!this.busy()) return;
            event.preventDefault();
            event.returnValue = '';
        },
    };
}
