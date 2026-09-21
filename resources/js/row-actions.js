/**
 * The "Actions" menu on a table row (x-row-actions).
 *
 * The menu is teleported to <body> and placed with fixed coordinates, because
 * every table sits in an overflow-x-auto wrapper that would clip it. It opens
 * below the button, or above when there is no room, right-aligned to it, and
 * closes on Escape, a click elsewhere, a scroll or a resize - a fixed menu left
 * open while the page moves would float away from its row.
 */
export default function rowActions() {
    return {
        open: false,
        style: '',

        toggle() {
            this.open ? this.close() : this.show();
        },

        show() {
            this.open = true;

            this.$nextTick(() => {
                this.place();
                this.$refs.menu.querySelector('[role="menuitem"]')?.focus();
            });
        },

        close(refocus = false) {
            if (!this.open) {
                return;
            }

            this.open = false;

            if (refocus) {
                this.$refs.trigger.focus();
            }
        },

        place() {
            const gap = 4;
            const edge = 8;
            const rect = this.$refs.trigger.getBoundingClientRect();
            const menu = this.$refs.menu;
            const width = menu.offsetWidth;
            const height = menu.offsetHeight;

            const left = Math.min(
                Math.max(edge, rect.right - width),
                window.innerWidth - width - edge,
            );

            const below = rect.bottom + gap;
            const top = below + height > window.innerHeight - edge && rect.top - gap - height > edge
                ? rect.top - gap - height
                : below;

            this.style = `top: ${top}px; left: ${left}px;`;
        },

        /** Arrow keys walk the items, wrapping at either end. */
        move(step) {
            const items = [...this.$refs.menu.querySelectorAll('[role="menuitem"]')];
            const at = items.indexOf(document.activeElement);

            items[(at + step + items.length) % items.length]?.focus();
        },

        /** A click outside both the button and the teleported menu. */
        outside(event) {
            if (!this.$refs.trigger.contains(event.target) && !this.$refs.menu.contains(event.target)) {
                this.close();
            }
        },
    };
}
