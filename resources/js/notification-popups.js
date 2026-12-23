/**
 * The bell's poll and its popups (owner, 2026-11-10 - appointments-plan.md
 * section 6.1: every notification pops up, the browser's own notification when
 * the tab is in the background, no sound).
 *
 * - Asks the bell (`check`) every 30 seconds while the tab is in view, and
 *   once more the moment it comes back into view. A tab in the background
 *   asks only when desktop alerts are on - there is nobody to show anything
 *   to otherwise - and then every 60 seconds.
 * - The server keeps the cursor (what is new since this page opened); this
 *   side only remembers, across tabs and wire:navigate, which ones this
 *   browser has already popped, so one notice pops once.
 * - At most three cards, newest on top, each gone after 10 seconds unless
 *   the pointer or focus is on it.
 *
 * localStorage can be missing (private window, blocked site data): every use
 * is wrapped, and without it the server's cursor still stops old ones popping.
 */
const VISIBLE_MS = 30000;
const HIDDEN_MS = 60000;
const SHOW_MS = 10000;
// Three cards on a wide screen; two on a phone, where three take most of
// the screen (owner, 2026-11-10). Below Tailwind's `sm` (640px).
const maxCards = () => {
    try {
        return window.matchMedia('(max-width: 639px)').matches ? 2 : 3;
    } catch {
        return 3;
    }
};
const REMEMBER = 40;
const CATCH_UP_MS = 120000;

const read = (key) => {
    try {
        return JSON.parse(window.localStorage.getItem(key) ?? 'null');
    } catch {
        return null;
    }
};

const write = (key, value) => {
    try {
        window.localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // Storage refused: the server's cursor is the fallback.
    }
};

const desktopAlerts = () => ('Notification' in window ? window.Notification.permission : 'unsupported');

export default function bellWatch({ user }) {
    const shownKey = `bell:shown:${user}`;
    const checkedKey = `bell:checked:${user}`;

    return {
        bell: false,
        popups: [],
        alerts: desktopAlerts(),
        timer: null,
        lastCheck: 0,
        onVisibility: null,

        init() {
            this.onVisibility = () => {
                if (document.visibilityState === 'visible') {
                    this.check();
                }
                this.schedule();
            };
            document.addEventListener('visibilitychange', this.onVisibility);

            // A page reached a moment after the previous one checked: look
            // back to that check so nothing in between is missed. A page
            // opened after a longer gap shows nothing old.
            const last = read(checkedKey);
            if (typeof last === 'number' && Date.now() - last < CATCH_UP_MS) {
                this.lastCheck = Date.now();
                write(checkedKey, this.lastCheck);
                this.$wire.catchUp(new Date(last).toISOString());
            }

            this.schedule();
        },

        destroy() {
            clearTimeout(this.timer);
            document.removeEventListener('visibilitychange', this.onVisibility);
            this.popups.forEach((p) => clearTimeout(p.timer));
        },

        schedule() {
            clearTimeout(this.timer);
            const hidden = document.visibilityState !== 'visible';

            if (hidden && this.alerts !== 'granted') {
                return;
            }

            this.timer = setTimeout(() => {
                this.check();
                this.schedule();
            }, hidden ? HIDDEN_MS : VISIBLE_MS);
        },

        check() {
            // Two triggers close together (coming back into view just as the
            // timer fires) make one request.
            if (Date.now() - this.lastCheck < 5000) return;

            this.lastCheck = Date.now();
            write(checkedKey, this.lastCheck);
            this.$wire.check();
        },

        /** From the server: notices new since the cursor, newest first. */
        arrived(items) {
            const shown = read(shownKey);
            const seen = Array.isArray(shown) ? shown : [];
            // The Chat page shows new messages itself: no popup on top of it.
            const onChat = document.querySelector('[data-chat-page]') !== null;
            const fresh = (items ?? []).filter((item) => item && ! seen.includes(item.id) && ! (onChat && item.kind === 'chat'));

            if (! fresh.length) return;

            write(shownKey, [...fresh.map((i) => i.id), ...seen].slice(0, REMEMBER));

            if (document.visibilityState !== 'visible' && this.alerts === 'granted') {
                fresh.forEach((item) => this.desktop(item));

                return;
            }

            // Oldest first, so the newest ends up on top of the stack.
            [...fresh].reverse().forEach((item) => this.show(item));
        },

        show(item) {
            const card = { ...item, timer: null };
            this.popups = [card, ...this.popups.filter((p) => p.id !== item.id)];

            const max = maxCards();
            this.popups.slice(max).forEach((p) => clearTimeout(p.timer));
            this.popups = this.popups.slice(0, max);

            this.resume(card.id);
        },

        hold(id) {
            const card = this.popups.find((p) => p.id === id);
            if (card) clearTimeout(card.timer);
        },

        resume(id) {
            const card = this.popups.find((p) => p.id === id);
            if (! card) return;

            clearTimeout(card.timer);
            card.timer = setTimeout(() => this.close(id), SHOW_MS);
        },

        close(id) {
            this.popups.filter((p) => p.id === id).forEach((p) => clearTimeout(p.timer));
            this.popups = this.popups.filter((p) => p.id !== id);
        },

        /**
         * Open = the bell's open(): reads it and goes where it points. A chat
         * message is not a notification row: it goes straight to its chat.
         */
        open(id) {
            const card = this.popups.find((p) => p.id === id);
            this.close(id);

            if (card?.href) {
                window.Livewire.navigate(card.href);

                return;
            }

            this.$wire.open(id);
        },

        /** The browser's notification, for a tab in the background. Silent (Q6). */
        desktop(item) {
            try {
                const note = new window.Notification(item.title, {
                    body: item.body,
                    tag: `erp-notice-${item.id}`,
                    silent: true,
                });

                note.onclick = () => {
                    window.focus();
                    note.close();

                    if (item.href) {
                        window.Livewire.navigate(item.href);

                        return;
                    }

                    this.open(item.id);
                };
            } catch {
                // Some browsers only allow notifications from a service worker:
                // fall back to the card, seen when the tab comes back.
                this.show(item);
            }
        },

        /** Asked once, from the button in the panel - never on page load. */
        enableAlerts() {
            if (! ('Notification' in window)) return;

            const ask = window.Notification.requestPermission((result) => {
                this.alerts = result;
            });

            ask?.then?.((result) => {
                this.alerts = result;
                this.schedule();
            });
        },
    };
}
