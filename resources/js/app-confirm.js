/*
 | The application's own confirm dialog, in place of the browser's
 | "localhost says ... OK / Cancel" box (owner, 2026-10-06: "No alert or
 | confirmation of this kind - they must come in a modern modal popup").
 |
 | One dialog is mounted per layout (<x-confirm-dialog />). Everything asks it
 | through one promise:
 |
 |     window.appConfirm({ message, title?, confirmLabel?, danger?, leave?, expect?, alert? })
 |         -> Promise<boolean>
 |
 | alert: true is a notice, not a question - one button (OK), no Cancel.
 |
 | wire:confirm needs no change at its call sites: installWireConfirm() swaps
 | Livewire's built-in window.confirm() for this dialog (see there for how).
 | A button may refine what the dialog says with data attributes beside its
 | wire:confirm - data-confirm-title, data-confirm-label, data-confirm-danger.
 */

const queue = [];

/** Ask the dialog. Resolves true for the confirm button, false for Cancel/Escape. */
export function appConfirm(options = {}) {
    const opts = typeof options === 'string' ? { message: options } : { ...options };

    return new Promise((resolve) => {
        const dialog = document.querySelector('[data-app-confirm]');

        if (!dialog) {
            // Only a layout without the dialog gets here (none of the app's
            // screens). Never leave the caller hanging: fall back, loudly.
            console.warn('appConfirm: no <x-confirm-dialog /> on this page; using the browser dialog.');
            resolve(window.confirm(opts.message ?? ''));
            return;
        }

        queue.push({ opts, resolve });
        window.dispatchEvent(new CustomEvent('app-confirm-next'));
    });
}

/*
 | "Close marks entry for this exam? No list can be changed ..." reads best as a
 | question for a title and the rest beneath it. One sentence is the title by
 | itself. Several sentences with no leading question keep the default title
 | and go in the body whole.
 */
function splitMessage(message) {
    const text = String(message ?? '').trim();
    const lead = text.match(/^([^]+?\?)\s+([^]+)$/);
    if (lead) return { title: lead[1], body: lead[2] };
    if (!/[.!?]\s+\S/.test(text)) return { title: text, body: '' };
    return { title: null, body: text };
}

/** What the button that asked says - "Publish", "Remove" - repeated on the confirm button. */
function labelOf(el) {
    if (!el) return null;
    // The words as written, not innerText: that comes back upper-cased by the
    // label style. Text the person cannot see (a wire:loading "Applying...")
    // is left out.
    let own = el.getAttribute('aria-label') ?? '';
    if (!own) {
        const parts = [];
        const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const parent = walker.currentNode.parentElement;
            if (parent?.checkVisibility && !parent.checkVisibility()) continue;
            parts.push(walker.currentNode.nodeValue);
        }
        own = parts.join(' ').trim() ? parts.join(' ') : (el.textContent ?? '');
    }
    const text = own.replace(/\s+/g, ' ').trim();
    return text.length > 0 && text.length <= 32 ? text : null;
}

function looksDangerous(el) {
    if (!el) return false;
    if (el.dataset.confirmDanger !== undefined) return el.dataset.confirmDanger !== 'false';
    return ['text-error', 'bg-error', 'border-error', 'hover:text-error'].some((c) => el.classList.contains(c));
}

/** Alpine component behind <x-confirm-dialog />. */
export function confirmDialog() {
    return {
        open: false,
        title: '',
        body: '',
        confirmLabel: '',
        danger: false,
        expect: null,
        alert: false,
        typed: '',
        current: null,
        returnFocus: null,

        init() {
            // A dialog that was asked before this one mounted (a navigate
            // swapped the body) still gets answered.
            this.next();
        },

        next() {
            if (this.open || queue.length === 0) return;

            const { opts, resolve } = queue.shift();
            const d = this.$root.dataset;
            const el = opts.element ?? null;

            const split = splitMessage(opts.message);
            let title = opts.title ?? el?.dataset.confirmTitle ?? null;
            let body = split.body;
            if (title) {
                body = String(opts.message ?? '').trim();
            } else {
                // "Some marks are not saved yet. Leave anyway?" has no leading
                // question: it goes under "Leave without saving?".
                title = split.title || (opts.leave ? d.leaveTitle : d.defaultTitle);
            }

            this.current = resolve;
            this.title = title;
            this.body = body;
            this.danger = opts.danger ?? (opts.leave ? true : looksDangerous(el));
            this.confirmLabel = opts.confirmLabel ?? el?.dataset.confirmLabel ?? (opts.leave ? d.leaveLabel : labelOf(el)) ?? d.defaultLabel;
            this.expect = opts.expect ?? null;
            this.alert = opts.alert === true;
            this.typed = '';
            this.returnFocus = document.activeElement;
            this.open = true;

            this.$nextTick(() => {
                const target = this.expect !== null ? this.$refs.typed : this.danger ? this.$refs.confirmDanger : this.$refs.confirm;
                target?.focus();
            });
        },

        answer(ok) {
            if (!this.open) return;
            if (ok && this.expect !== null && this.typed !== this.expect) {
                this.$refs.typed?.focus();
                return;
            }

            const resolve = this.current;
            this.open = false;
            this.current = null;

            const back = this.returnFocus;
            this.returnFocus = null;
            if (back && document.contains(back) && typeof back.focus === 'function') back.focus({ preventScroll: true });

            resolve?.(ok);
            // The next one in line, if two were asked at once.
            setTimeout(() => this.next(), 0);
        },

        /** Enter confirms - unless it is pressed on Cancel, which then cancels. */
        enter(event) {
            if (event.target === this.$refs.cancel) {
                this.answer(false);
                return;
            }
            this.answer(true);
        },

        /** Tab stays inside the dialog while it is open. */
        trap(event) {
            const items = [...this.$refs.panel.querySelectorAll('button, input')].filter((n) => !n.disabled && n.offsetParent !== null);
            if (items.length === 0) return;

            const first = items[0];
            const last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },
    };
}

/*
 | wire:confirm -> this dialog, without touching a single call site.
 |
 | Livewire 3 (3.8) registers wire:confirm as a directive that hangs
 | el.__livewire_confirm(action, instead) on the element and calls the
 | synchronous window.confirm() inside it; every wire:click/submit/... checks
 | for that function and hands it "run the action" and "don't". The directive
 | cannot be re-registered (Livewire.directive ignores a name it already
 | knows), but Livewire.hook('directive.init') runs for the same element after
 | the built-in handler - it was registered first - so here the function is
 | replaced with one that asks this dialog and calls action() on yes.
 |
 | The question is read from the attribute at click time, not at init, so a
 | count in it that has changed since ("... bills of 12 students") is the one
 | asked, and a wire:confirm a re-render has removed asks nothing.
 | `.prompt` ("Question|expected") keeps working: the dialog shows a box that
 | must hold the expected text.
 */
export function installWireConfirm(Livewire) {
    Livewire.hook('directive.init', ({ el, directive }) => {
        if (directive.value !== 'confirm') return;

        const rawName = directive.rawName;
        const prompt = directive.modifiers.includes('prompt');

        el.__livewire_confirm = (action, instead) => {
            const attr = el.hasAttribute(rawName) ? el.getAttribute(rawName) : null;
            if (attr === null) {
                action();
                return;
            }

            let message = attr.replaceAll('\\n', '\n');
            let expect = null;
            if (prompt) {
                [message, expect] = message.split('|');
                expect = expect ?? null;
            }

            appConfirm({ message: message || undefined, element: el, expect }).then((ok) => (ok ? action() : instead()));
        };
    });

    // "This page has expired" (a 419 after a long idle) - Livewire's own
    // window.confirm(), through the documented request hook instead.
    Livewire.hook('request', ({ fail }) => {
        fail(({ status, preventDefault }) => {
            if (status !== 419) return;
            preventDefault();
            const d = document.querySelector('[data-app-confirm]')?.dataset ?? {};
            appConfirm({ title: d.expiredTitle, message: d.expiredBody, confirmLabel: d.expiredLabel, danger: false }).then((ok) => {
                if (ok) window.location.reload();
            });
        });
    });
}

/*
 | A wire:navigate away from a screen with unsaved work. livewire:navigate is
 | cancelled at once (the dialog cannot block it the way window.confirm did),
 | and on "Leave" the same navigation is started again with the guard off.
 |
 | Closing the tab or reloading still uses the browser's own beforeunload
 | prompt: that one is drawn by the browser, cannot be replaced or styled,
 | and is left native on purpose.
 */
export function guardNavigation(shouldAsk, message) {
    let leaving = false;

    return (event) => {
        if (leaving || !shouldAsk()) return;
        event.preventDefault();

        const url = event.detail?.url;
        appConfirm({ message: message(), leave: true }).then((ok) => {
            if (!ok || !url) return;
            leaving = true;
            window.Livewire.navigate(url.href ?? String(url));
        });
    };
}
