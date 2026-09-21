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
        query: '',
        active: -1,
        value: '',
        options: [],
        placeholder: config.placeholder || 'Select',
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

            sync()
            this.$nextTick(sync)
            document.addEventListener('livewire:initialized', sync)
            document.addEventListener('livewire:navigated', sync)
            window.Livewire?.hook?.('morphed', sync)

            select?.addEventListener('change', sync)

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
                if (this.showSearch) this.$refs.search?.focus()
                this.scrollToActive()
            })
        },

        close() {
            this.open = false
            this.query = ''
            this.active = -1
        },

        select(option) {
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
