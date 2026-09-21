/**
 * The little walk-through balloons on a screen (x-guide).
 *
 * One balloon at a time, anchored to a real thing on the page - the button, the
 * column, the grid it is talking about - with Back, Next and a step count. It
 * says what to do here, and the last one on each wizard step says what the next
 * step is for, so somebody setting fees up for the first time is never guessing
 * what the screen wants.
 *
 * It shows itself once per screen per browser and then stays out of the way;
 * the "Show me how" button in the header brings it back. `seen` is kept in
 * localStorage, which can throw (private windows, blocked site data) - every
 * read and write is wrapped, and a failure means the guide simply does not
 * auto-start rather than the page breaking.
 *
 * Placement follows row-actions.js: the balloon is teleported to <body> and
 * placed with fixed coordinates, because most of these targets sit inside a
 * card or a table's overflow wrapper that would clip it.
 */
export default function guide(config = {}) {
    return {
        steps: config.steps ?? [],
        key: config.key ?? null,
        index: 0,
        open: false,
        style: '',
        arrow: '',
        placement: 'bottom',
        ringed: null,
        replace: null,
        // The click that opened it must not also close it.
        opening: false,

        init() {
            if (this.steps.length === 0) {
                return;
            }

            if (!this.wasSeen()) {
                // After the page has settled: Livewire may still be painting,
                // and a balloon pinned to a button that then moves is worse
                // than one that arrives a moment late.
                this.$nextTick(() => setTimeout(() => this.start(), config.delay ?? 500));
            }

            this.replace = () => this.open && this.place();

            window.addEventListener('resize', this.replace);
            window.addEventListener('scroll', this.replace, true);
        },

        destroy() {
            window.removeEventListener('resize', this.replace);
            window.removeEventListener('scroll', this.replace, true);
            this.unring();
        },

        get step() {
            return this.steps[this.index] ?? null;
        },

        get isLast() {
            return this.index >= this.steps.length - 1;
        },

        start() {
            if (this.steps.length === 0) {
                return;
            }

            this.index = 0;
            this.open = true;
            this.opening = true;

            this.$nextTick(() => {
                this.place();
                this.$refs.balloon?.focus();
                setTimeout(() => (this.opening = false), 0);
            });
        },

        next() {
            if (this.isLast) {
                this.finish();

                return;
            }

            this.index += 1;
            this.$nextTick(() => this.place());
        },

        back() {
            if (this.index === 0) {
                return;
            }

            this.index -= 1;
            this.$nextTick(() => this.place());
        },

        /** Done, or dismissed - either way this screen does not ask again. */
        finish() {
            this.open = false;
            this.unring();
            this.remember();
        },

        wasSeen() {
            if (this.key === null) {
                return false;
            }

            try {
                return window.localStorage.getItem(this.key) === '1';
            } catch {
                // No storage to read: do not pester somebody on every render.
                return true;
            }
        },

        remember() {
            try {
                this.key && window.localStorage.setItem(this.key, '1');
            } catch {
                // Nothing to do. The guide is a convenience, not a record.
            }
        },

        target() {
            const selector = this.step?.target;

            return selector ? document.querySelector(selector) : null;
        },

        /**
         * Point the balloon at this step's target, or centre it when the step
         * has none - and when the thing it names is not on screen (a table
         * that is empty, a button a role cannot see), skip past it rather than
         * pointing at nothing.
         */
        place() {
            if (!this.open) {
                return;
            }

            const balloon = this.$refs.balloon;

            if (!balloon) {
                return;
            }

            const element = this.target();

            if (this.step?.target && element === null) {
                this.skipMissing();

                return;
            }

            this.ring(element);

            const edge = 16;
            const gap = 12;
            const width = balloon.offsetWidth;
            const height = balloon.offsetHeight;

            if (element === null) {
                this.placement = 'none';
                this.arrow = '';
                this.style = `top: ${Math.max(edge, (window.innerHeight - height) / 2)}px; `
                    + `left: ${Math.max(edge, (window.innerWidth - width) / 2)}px;`;

                return;
            }

            const rect = element.getBoundingClientRect();

            // Bring the target into view before measuring against the viewport.
            if (rect.top < edge || rect.bottom > window.innerHeight - edge) {
                element.scrollIntoView({ block: 'center', behavior: 'auto' });
            }

            const box = element.getBoundingClientRect();
            const below = box.bottom + gap;
            const fitsBelow = below + height < window.innerHeight - edge;
            const fitsAbove = box.top - gap - height > edge;

            this.placement = fitsBelow || !fitsAbove ? 'bottom' : 'top';

            // Clamped to the viewport: on a short screen neither side fits,
            // and a balloon whose buttons are below the fold is no help at all.
            const top = Math.min(
                Math.max(edge, this.placement === 'bottom' ? below : box.top - gap - height),
                Math.max(edge, window.innerHeight - height - edge),
            );
            const wanted = box.left + box.width / 2 - width / 2;
            const left = Math.min(Math.max(edge, wanted), Math.max(edge, window.innerWidth - width - edge));

            this.style = `top: ${Math.round(top)}px; left: ${Math.round(left)}px;`;

            // The arrow points at the middle of the target, wherever the
            // balloon had to be pushed to stay on screen.
            const centre = Math.min(Math.max(16, box.left + box.width / 2 - left), width - 16);

            this.arrow = `left: ${Math.round(centre)}px;`;
        },

        /**
         * A click anywhere else puts it away.
         *
         * Somebody who wants to press the button the balloon is sitting over
         * should not have to find its close button first - and it has said
         * what it had to say by then.
         */
        outside() {
            if (this.open && !this.opening) {
                this.finish();
            }
        },

        /** Walk on from a step whose target is not on this screen. */
        skipMissing() {
            while (this.index < this.steps.length - 1) {
                this.index += 1;

                if (!this.steps[this.index].target || document.querySelector(this.steps[this.index].target)) {
                    this.$nextTick(() => this.place());

                    return;
                }
            }

            // Nothing left worth pointing at.
            this.finish();
        },

        ring(element) {
            this.unring();

            if (element) {
                element.setAttribute('data-guide-ring', '');
                this.ringed = element;
            }
        },

        unring() {
            this.ringed?.removeAttribute('data-guide-ring');
            this.ringed = null;
        },
    };
}
