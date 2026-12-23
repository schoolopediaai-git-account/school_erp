import { word } from './words';

/*
 | Searchable select
 |
 | Every select in this app is searchable. An ERP is full of long controlled
 | lists - 22 mother tongues, 36 states, 15 classes, a class teacher out of 120
 | staff - and scrolling a native dropdown to find "Uttarakhand" is slower than
 | typing "utt".
 |
 | It is built ON TOP of a real <select>, not instead of one:
 |   - the native select keeps wire:model, so Livewire binding is untouched and
 |     no call site had to change
 |   - options are read from its <option> elements, so there is one list, not two
 |   - selecting writes to the select and dispatches a real change event, which
 |     is what Livewire listens for
 |
 | The native select stays in the DOM but is hidden from assistive tech
 | (aria-hidden, tabindex -1); the visible control carries the combobox roles,
 | so a screen reader is offered one control, not two.
 */

export default function searchableSelect(config = {}) {
    return {
        open: false,
        panelStyle: '',
        query: '',
        active: -1,
        value: '',
        options: [],
        placeholder: config.placeholder || word('Select'),
        // The school list behind it, when it has one: a value added through
        // "+ Add to …" (QuickLookup) joins it here, and is chosen in the
        // dropdown that asked for it.
        lookup: config.lookup || null,
        lookupKey: config.lookupKey || 'code',
        origin: config.origin || null,
        // A value just added and chosen here, held until Livewire has redrawn
        // the list with it: the redraw replaces the <option> added in the
        // browser, and the choice would go with it - the component's data
        // already holds the value, so nothing would ever put it back.
        pending: null,
        // A search box over three choices is noise. Long lists get one.
        searchThreshold: config.searchThreshold ?? 8,

        init() {
            const select = this.$refs.native

            const readOptions = () => {
                const all = Array.from(select?.options ?? [])

                this.options = all
                    .filter((option) => option.value !== '')
                    .map((option) => ({ value: option.value, label: option.text }))

                // The empty option carries the placeholder, and the server can
                // change it ("Pick a class first" -> "All sections").
                const empty = all.find((option) => option.value === '')
                if (empty) this.placeholder = empty.text
            }

            readOptions()

            // Livewire hydrates wire:model inputs after Alpine has run init(),
            // so reading once here shows a blank control over a record that has
            // a value. Read again once Livewire has settled, and after every
            // morph - the same trap the date picker fell into.
            const sync = () => {
                if (select && select.value !== this.value) {
                    this.value = select.value
                }
            }

            // After Livewire has redrawn the list, put a just-added value back
            // (see `pending`) - once everything the redraw set off has run.
            // Only the redraw of the component this dropdown sits in counts:
            // the popup's own redraw comes first and would spend it too early.
            const settle = () => setTimeout(() => {
                if (select && this.pending !== null && Array.from(select.options).some((o) => o.value === this.pending)) {
                    select.value = this.pending
                    this.pending = null
                }

                sync()
            })

            sync()
            this.$nextTick(sync)
            document.addEventListener('livewire:initialized', sync)
            document.addEventListener('livewire:navigated', sync)
            window.Livewire?.hook?.('morphed', ({ el } = {}) => {
                sync()

                if (select && el?.contains?.(select)) settle()
            })

            select?.addEventListener('change', sync)

            // The list is fixed to the screen, so it follows its button when
            // the page or the table under it scrolls - but not when the list
            // scrolls itself.
            const follow = (event) => {
                if (this.open && ! this.$refs.panel?.contains(event.target)) this.place()
            }

            window.addEventListener('scroll', follow, true)
            window.addEventListener('resize', follow)


            // The list itself can change under us: picking a class sends back
            // that class's sections, and Livewire morphs new <option>s into the
            // native select. Reading them only once in init() left the visible
            // list empty (or showing the previous class's sections).
            if (select) {
                const observer = new MutationObserver(() => {
                    readOptions()
                    sync()
                })

                observer.observe(select, { childList: true, subtree: true, characterData: true, attributes: true })
            }
        },

        /**
         * A value added to this dropdown's school list (QuickLookup): every
         * dropdown of the list gains it; the one that asked selects it.
         * Bound with x-on:lookup-added.window, so Alpine removes it with the
         * component.
         */
        lookupAdded(added = {}) {
            const select = this.$refs.native

            if (! this.lookup || ! select || added.type !== this.lookup) return

            // An id-keyed select takes the new row's id; the rest its code.
            const value = this.lookupKey === 'id' ? String(added.id) : added.code

            if (! Array.from(select.options).some((option) => option.value === value)) {
                select.add(new Option(added.label, value))
                this.options = [...this.options, { value, label: added.label }]
            }

            if (added.origin === this.origin) {
                this.select({ value, label: added.label })
                this.pending = value
            }
        },

        get showSearch() {
            return this.options.length >= this.searchThreshold
        },

        get filtered() {
            const query = this.query.trim().toLowerCase()

            if (query === '') {
                return this.options
            }

            // Prefix matches first: typing "ma" should offer Madhya Pradesh and
            // Maharashtra before Karnataka.
            const starts = []
            const contains = []

            for (const option of this.options) {
                const label = option.label.toLowerCase()
                if (label.startsWith(query)) starts.push(option)
                else if (label.includes(query)) contains.push(option)
            }

            return [...starts, ...contains]
        },

        get selectedLabel() {
            return this.options.find((option) => option.value === this.value)?.label ?? ''
        },

        toggle() {
            this.open ? this.close() : this.show()
        },

        show() {
            this.open = true
            this.query = ''
            this.active = Math.max(0, this.filtered.findIndex((o) => o.value === this.value))

            this.$nextTick(() => {
                this.place()
                if (this.showSearch) this.$refs.search?.focus()
                this.scrollToActive()
            })
        },

        /**
         * Puts the list under its button (above it when there is no room
         * below), as wide as the button and kept on screen. Fixed, because the
         * overflow-x-auto wrapper round every table clips anything absolute.
         * A drawer's transform moves "fixed" to the drawer's corner, so the
         * list is measured where it landed and nudged by the difference.
         */
        place() {
            const panel = this.$refs.panel
            const trigger = this.$refs.trigger
            if (! panel || ! trigger) return

            const gap = 4
            const edge = 8
            const rect = trigger.getBoundingClientRect()

            this.panelStyle = `top: 0px; left: 0px; width: ${rect.width}px;`
            panel.style.cssText += this.panelStyle

            const origin = panel.getBoundingClientRect()
            const width = panel.offsetWidth
            const height = panel.offsetHeight

            const left = Math.max(edge, Math.min(rect.left, window.innerWidth - width - edge))
            const below = rect.bottom + gap
            const top = below + height > window.innerHeight - edge && rect.top - gap - height > edge
                ? rect.top - gap - height
                : below

            this.panelStyle = `top: ${top - origin.top}px; left: ${left - origin.left}px; width: ${rect.width}px;`
        },

        close() {
            this.open = false
            this.query = ''
            this.active = -1
        },

        select(option) {
            this.pending = null
            this.value = option.value
            this.commit()
            this.close()
            this.$refs.trigger?.focus()
        },

        clear() {
            this.value = ''
            this.commit()
            this.close()
            this.$refs.trigger?.focus()
        },

        /** Write through the native select so Livewire sees a real change. */
        commit() {
            const select = this.$refs.native
            if (! select || select.value === this.value) return

            select.value = this.value
            select.dispatchEvent(new Event('change', { bubbles: true }))
            select.dispatchEvent(new Event('input', { bubbles: true }))
        },

        move(step) {
            const count = this.filtered.length
            if (count === 0) return

            this.active = (this.active + step + count) % count
            this.$nextTick(() => this.scrollToActive())
        },

        choose() {
            const option = this.filtered[this.active]
            if (option) this.select(option)
        },

        scrollToActive() {
            this.$refs.list?.querySelector('[data-active="true"]')?.scrollIntoView({ block: 'nearest' })
        },

        /**
         * Typing on the closed control opens it and starts the search, the way
         * a native select does. Without it a keyboard user has to press Enter
         * first, which nothing tells them.
         */
        onTriggerKey(event) {
            if (this.open) return

            if (event.key.length === 1 && ! event.metaKey && ! event.ctrlKey && ! event.altKey) {
                event.preventDefault()
                this.show()
                this.$nextTick(() => {
                    this.query = event.key
                    this.active = 0
                })
            }
        },
    }
}
