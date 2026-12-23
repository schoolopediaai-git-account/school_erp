/**
 * Drag to reorder, for a grid of tiles (Gallery posts, a post's photos).
 *
 *   <ul x-data="sortGrid({ method: 'movePosts' })">
 *       <li data-sort-id="42"> ... <div data-sort-ignore>buttons</div></li>
 *
 * Built on pointer events, not the browser's HTML drag and drop, which
 * would not start from inside a button in Firefox, left gaps between tiles
 * dead, flickered its highlight over a tile's own parts, and does nothing
 * on a phone or tablet.
 *
 * - A mouse drags once it has moved a few pixels; a plain click still
 *   clicks (opens the post). A finger drags after a short press and hold,
 *   so swiping still scrolls the page.
 * - While dragging, a copy of the tile follows the pointer and the other
 *   tiles move aside to show where it will land (CSS `order`, so nothing
 *   Livewire drew is moved). Near the top or foot of the window the page
 *   scrolls. Escape puts everything back.
 * - On letting go in a new place, $wire[method](ids) gets every id in the
 *   new order; the server's answer redraws the grid.
 * - Anything inside [data-sort-ignore] (Edit, Remove, arrows) never starts
 *   a drag.
 */
export default function sortGrid({ method }) {
    const MOUSE_SLOP = 6;
    const HOLD_MS = 280;
    const TOUCH_SLOP = 10;
    const EDGE = 80;

    // The drag in progress. Kept out of the component's data: Alpine would
    // wrap the tiles in a reactive proxy, and a proxied element breaks.
    let drag = null;

    return {
        init() {
            this.onDown = this.onDown.bind(this);
            this.onMove = this.onMove.bind(this);
            this.onUp = this.onUp.bind(this);
            this.onKey = this.onKey.bind(this);
            this.onTouchMove = this.onTouchMove.bind(this);
            this.swallowClick = this.swallowClick.bind(this);

            this.$el.addEventListener('pointerdown', this.onDown);
            // The page must not scroll under a finger that is dragging.
            this.$el.addEventListener('touchmove', this.onTouchMove, { passive: false });
            // The click a drag ends with must not open the tile.
            this.$el.addEventListener('click', this.swallowClick, true);
            // The browser's own drag (of a picture inside a tile) never starts.
            this.$el.addEventListener('dragstart', (e) => e.preventDefault());
        },

        destroy() {
            this.cancel();
            this.$el.removeEventListener('pointerdown', this.onDown);
            this.$el.removeEventListener('touchmove', this.onTouchMove);
            this.$el.removeEventListener('click', this.swallowClick, true);
        },

        items() {
            return [...this.$el.querySelectorAll(':scope > [data-sort-id]')];
        },

        onDown(e) {
            if (drag || (e.pointerType === 'mouse' && e.button !== 0)) return;
            const item = e.target.closest('[data-sort-id]');
            if (!item || item.parentElement !== this.$el || e.target.closest('[data-sort-ignore]')) return;
            if (this.items().length < 2) return;

            drag = {
                item,
                id: item.dataset.sortId,
                pointerId: e.pointerId,
                touch: e.pointerType !== 'mouse',
                startX: e.clientX,
                startY: e.clientY,
                x: e.clientX,
                y: e.clientY,
                active: false,
                ids: this.items().map((li) => li.dataset.sortId),
                start: null,
                ghost: null,
                timer: null,
                frame: null,
                moved: false,
            };
            drag.start = [...drag.ids];

            if (drag.touch) {
                drag.timer = setTimeout(() => this.begin(), HOLD_MS);
            }

            window.addEventListener('pointermove', this.onMove);
            window.addEventListener('pointerup', this.onUp);
            window.addEventListener('pointercancel', this.onUp);
            window.addEventListener('keydown', this.onKey);
        },

        onMove(e) {
            const d = drag;
            if (!d || e.pointerId !== d.pointerId) return;
            d.x = e.clientX;
            d.y = e.clientY;
            const far = Math.hypot(d.x - d.startX, d.y - d.startY);

            if (!d.active) {
                if (d.touch) {
                    // Moved before the hold: it is a scroll, not a drag.
                    if (far > TOUCH_SLOP) this.cancel();
                } else if (far > MOUSE_SLOP) {
                    this.begin();
                }
                return;
            }

            e.preventDefault();
            this.follow();
            this.retarget();
        },

        onTouchMove(e) {
            if (drag?.active) e.preventDefault();
        },

        begin() {
            const d = drag;
            if (!d || d.active) return;
            d.active = true;

            const box = d.item.getBoundingClientRect();
            d.offsetX = d.startX - box.left;
            d.offsetY = d.startY - box.top;

            const ghost = d.item.cloneNode(true);
            // A picture only: no Livewire or Alpine wiring, no ids, no tabbing.
            [ghost, ...ghost.querySelectorAll('*')].forEach((el) => {
                [...el.attributes].forEach(({ name }) => {
                    if (/^(wire:|x-|@|:|id$|dusk$)/.test(name)) el.removeAttribute(name);
                });
                if (el.tabIndex >= 0) el.setAttribute('tabindex', '-1');
            });
            ghost.setAttribute('aria-hidden', 'true');
            Object.assign(ghost.style, {
                position: 'fixed',
                left: '0px',
                top: '0px',
                width: `${box.width}px`,
                height: `${box.height}px`,
                margin: '0',
                zIndex: '60',
                pointerEvents: 'none',
                opacity: '0.92',
                boxShadow: '0 12px 32px rgba(0,0,0,0.28)',
                transform: 'scale(1.03)',
                transition: 'none',
            });
            document.body.appendChild(ghost);
            d.ghost = ghost;

            d.item.style.opacity = '0.3';
            document.body.style.userSelect = 'none';
            document.body.style.cursor = 'grabbing';
            if (navigator.vibrate && d.touch) navigator.vibrate(15);

            this.follow();
            this.scrollLoop();
        },

        follow() {
            const d = drag;
            if (!d?.ghost) return;
            d.ghost.style.transform = `translate(${d.x - d.offsetX}px, ${d.y - d.offsetY}px) scale(1.03)`;
        },

        /** The tile under the pointer takes the dragged one's new place. */
        retarget() {
            const d = drag;
            const under = document.elementFromPoint(d.x, d.y)?.closest('[data-sort-id]');
            if (!under || under.parentElement !== this.$el || under.dataset.sortId === d.id) return;

            const to = d.ids.indexOf(under.dataset.sortId);
            const from = d.ids.indexOf(d.id);
            if (to < 0 || from < 0) return;
            d.ids.splice(from, 1);
            d.ids.splice(to, 0, d.id);
            d.moved = true;
            this.paint(d.ids);
        },

        /** Shows an order without moving any element Livewire drew. */
        paint(ids) {
            const at = new Map(ids.map((id, i) => [id, i]));
            this.items().forEach((li) => {
                li.style.order = at.has(li.dataset.sortId) ? String(at.get(li.dataset.sortId)) : '';
            });
        },

        unpaint() {
            this.items().forEach((li) => {
                li.style.order = '';
                li.style.opacity = '';
            });
        },

        scrollLoop() {
            const d = drag;
            if (!d?.active) return;
            let step = 0;
            if (d.y < EDGE) step = -Math.ceil((EDGE - d.y) / 6);
            else if (d.y > window.innerHeight - EDGE) step = Math.ceil((d.y - (window.innerHeight - EDGE)) / 6);
            if (step !== 0) {
                window.scrollBy(0, step);
                this.retarget();
            }
            d.frame = requestAnimationFrame(() => this.scrollLoop());
        },

        async onUp(e) {
            const d = drag;
            if (!d || e.pointerId !== d.pointerId) return;

            if (!d.active) {
                this.cancel();
                return;
            }

            const ids = [...d.ids];
            const changed = ids.join(',') !== d.start.join(',');
            this.justDragged = true;
            setTimeout(() => (this.justDragged = false), 50);
            this.finish();

            if (!changed) {
                this.unpaint();
                return;
            }

            // Keep the new order on screen until the server has redrawn it.
            this.items().forEach((li) => (li.style.opacity = ''));
            try {
                await this.$wire[method](ids);
            } finally {
                this.unpaint();
            }
        },

        onKey(e) {
            if (e.key === 'Escape' && drag) {
                e.preventDefault();
                this.cancel();
            }
        },

        swallowClick(e) {
            if (this.justDragged) {
                e.preventDefault();
                e.stopPropagation();
            }
        },

        /** Ends the drag and takes the copy and listeners away. */
        finish() {
            const d = drag;
            if (!d) return;
            clearTimeout(d.timer);
            cancelAnimationFrame(d.frame);
            d.ghost?.remove();
            document.body.style.userSelect = '';
            document.body.style.cursor = '';
            window.removeEventListener('pointermove', this.onMove);
            window.removeEventListener('pointerup', this.onUp);
            window.removeEventListener('pointercancel', this.onUp);
            window.removeEventListener('keydown', this.onKey);
            drag = null;
        },

        /** Puts everything back as it was. */
        cancel() {
            if (!drag) return;
            this.finish();
            this.unpaint();
        },
    };
}
