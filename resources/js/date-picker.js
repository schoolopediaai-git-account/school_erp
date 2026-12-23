/*
 | Date picker
 |
 | Why this exists rather than <input type="date">: the native control is a
 | different shape in every browser, cannot be styled to the design language,
 | and - the part that actually matters here - makes entering a date of birth
 | slow, because reaching 2014 means clicking through months.
 |
 | Two ways in, both fast:
 |   - type it. dd/mm/yyyy, slashes inserted as you go. This is the path a
 |     clerk entering their fortieth admission of the day will use.
 |   - pick it. Month and year are dropdowns, so any date is three clicks.
 |
 | The value handed to the server is always Y-m-d. The value shown to the user
 | is always dd/mm/yyyy. Neither ever leaks into the other.
 */

import { word } from './words';

const pad = (n) => String(n).padStart(2, '0')

const toIso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`

const parseIso = (value) => {
    if (! /^\d{4}-\d{2}-\d{2}$/.test(value ?? '')) return null
    const [y, m, d] = value.split('-').map(Number)
    const date = new Date(y, m - 1, d)
    // Rejects 31/02 and friends: the Date constructor rolls them over.
    return date.getFullYear() === y && date.getMonth() === m - 1 && date.getDate() === d
        ? date
        : null
}

const isoToDisplay = (value) => {
    const date = parseIso(value)
    return date ? `${pad(date.getDate())}/${pad(date.getMonth() + 1)}/${date.getFullYear()}` : ''
}

const displayToIso = (text) => {
    const match = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec((text ?? '').trim())
    if (! match) return null
    const iso = `${match[3]}-${match[2]}-${match[1]}`
    return parseIso(iso) ? iso : null
}

export default function datePicker(config = {}) {
    return {
        open: false,
        value: config.value || '',      // Y-m-d, the server's format
        text: '',                        // dd/mm/yyyy, what the user sees
        error: '',
        viewMonth: 0,
        viewYear: 0,
        min: config.min || '',
        max: config.max || '',
        // Days the school is shut, painted but still pickable: Y-m-d => reason.
        closed: config.closed || {},
        closedSundays: config.closedSundays || false,
        sundayLabel: config.sundayLabel || word('Sunday'),
        // The words, from the server (x-form.date) so Settings -> Content
        // rewords them like every other; English only as a fallback.
        weekdays: config.words?.weekdays || ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].map((day) => word(day)),
        months: config.words?.months || [
            'January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December',
        ].map((month) => word(month)),
        words: {
            format: word('Enter the date as dd/mm/yyyy.'),
            earliest: word('Cannot be earlier than :date.'),
            latest: word('Cannot be later than :date.'),
            future: word('This date cannot be in the future.'),
            ...(config.words || {}),
        },

        init() {
            // On an edit screen the value arrives on the hidden input via
            // wire:model, not through config - adopt it or the field renders
            // empty over a record that has a date.
            this.value = this.$refs.hidden?.value || this.value || ''
            this.text = isoToDisplay(this.value)
            this.resetView()

            // Livewire can replace the value on a re-render (a reset, a load).
            this.$refs.hidden?.addEventListener('change', () => {
                if (this.$refs.hidden.value !== this.value) {
                    this.value = this.$refs.hidden.value
                }
            })

            // The hidden input carries wire:model, so Livewire owns it. If the
            // component resets or repopulates it, follow along.
            this.$watch('value', (next) => {
                this.text = isoToDisplay(next)
                this.emit()
            })
        },

        resetView() {
            const anchor = parseIso(this.value) || this.clampToRange(new Date())
            this.viewMonth = anchor.getMonth()
            this.viewYear = anchor.getFullYear()
        },

        clampToRange(date) {
            const min = parseIso(this.min)
            const max = parseIso(this.max)
            if (min && date < min) return min
            if (max && date > max) return max
            return date
        },

        /** Years offered in the dropdown. Bounded by min/max when they exist. */
        get years() {
            const thisYear = new Date().getFullYear()
            const first = parseIso(this.min)?.getFullYear() ?? thisYear - 100
            const last = parseIso(this.max)?.getFullYear() ?? thisYear + 25
            const out = []
            for (let y = last; y >= first; y--) out.push(y)
            return out
        },

        /** Leading blanks + the month's days, Monday first. */
        get days() {
            const first = new Date(this.viewYear, this.viewMonth, 1)
            const offset = (first.getDay() + 6) % 7 // JS weeks start on Sunday
            const count = new Date(this.viewYear, this.viewMonth + 1, 0).getDate()
            const cells = Array(offset).fill(null)
            for (let d = 1; d <= count; d++) cells.push(d)
            return cells
        },

        isoFor(day) {
            return `${this.viewYear}-${pad(this.viewMonth + 1)}-${pad(day)}`
        },

        isDisabled(day) {
            const iso = this.isoFor(day)
            if (this.min && iso < this.min) return true
            if (this.max && iso > this.max) return true
            return false
        },

        /** Why the school is shut on a day, or '' - for the calendar's paint. */
        closedLabel(day) {
            const iso = this.isoFor(day)
            if (this.closed[iso]) return this.closed[iso]
            if (this.closedSundays && new Date(this.viewYear, this.viewMonth, day).getDay() === 0) return this.sundayLabel
            return ''
        },

        isSelected(day) {
            return this.value === this.isoFor(day)
        },

        isToday(day) {
            return toIso(new Date()) === this.isoFor(day)
        },

        toggle() {
            this.open = ! this.open
            if (this.open) this.resetView()
        },

        close() {
            this.open = false
            this.closePick()
        },

        /*
         | Month and year are searchable lists, like every other select in the
         | app: typing "20" narrows a hundred birth years, "ma" offers March
         | and May. `pick` is which list is open - 'month', 'year' or null.
         */
        pick: null,
        pickQuery: '',
        pickActive: 0,

        get pickOptions() {
            const all = this.pick === 'month'
                ? this.months.map((label, value) => ({ value, label }))
                : this.pick === 'year'
                    ? this.years.map((value) => ({ value, label: String(value) }))
                    : []

            const query = this.pickQuery.trim().toLowerCase()
            if (query === '') return all

            // Prefix matches first, as in the searchable select.
            const starts = all.filter((o) => o.label.toLowerCase().startsWith(query))
            const contains = all.filter((o) => ! o.label.toLowerCase().startsWith(query) && o.label.toLowerCase().includes(query))

            return [...starts, ...contains]
        },

        pickCurrent() {
            return this.pick === 'month' ? this.viewMonth : this.viewYear
        },

        openPick(kind) {
            if (this.pick === kind) {
                this.closePick()
                return
            }

            this.pick = kind
            this.pickQuery = ''
            this.pickActive = Math.max(0, this.pickOptions.findIndex((o) => o.value === this.pickCurrent()))

            this.$nextTick(() => {
                this.$refs.pickSearch?.focus()
                this.scrollPick()
            })
        },

        closePick() {
            this.pick = null
            this.pickQuery = ''
            this.pickActive = 0
        },

        choosePick(option) {
            option ??= this.pickOptions[this.pickActive]
            if (! option) return

            if (this.pick === 'month') this.viewMonth = option.value
            else this.viewYear = option.value

            this.closePick()
            this.carryDay()
        },

        /**
         * Once a date is chosen, a new month or year from the dropdowns moves
         * it too - the same day, or the month's last day when it is shorter.
         * Otherwise the field keeps the old date and the change looks lost.
         * Outside min/max the field stays as it is and a day must be clicked.
         */
        carryDay() {
            const chosen = parseIso(this.value)
            if (! chosen) return

            const last = new Date(this.viewYear, this.viewMonth + 1, 0).getDate()
            const iso = this.isoFor(Math.min(chosen.getDate(), last))
            if ((this.min && iso < this.min) || (this.max && iso > this.max)) return

            this.value = iso
            this.error = ''
        },

        movePick(step) {
            const count = this.pickOptions.length
            if (count === 0) return

            this.pickActive = (this.pickActive + step + count) % count
            this.$nextTick(() => this.scrollPick())
        },

        scrollPick() {
            this.$refs.pickList?.querySelector('[data-active="true"]')?.scrollIntoView({ block: 'nearest' })
        },

        select(day) {
            if (this.isDisabled(day)) return
            this.value = this.isoFor(day)
            this.error = ''
            this.close()
            this.$refs.field?.focus()
        },

        shiftMonth(step) {
            const next = new Date(this.viewYear, this.viewMonth + step, 1)
            this.viewMonth = next.getMonth()
            this.viewYear = next.getFullYear()
        },

        today() {
            const iso = toIso(new Date())
            if ((this.min && iso < this.min) || (this.max && iso > this.max)) return
            this.value = iso
            this.error = ''
            this.close()
        },

        get todayBlocked() {
            const iso = toIso(new Date())
            return (this.min && iso < this.min) || (this.max && iso > this.max)
        },

        clear() {
            this.value = ''
            this.text = ''
            this.error = ''
            this.close()
        },

        /** Slashes appear as they type; only digits survive. */
        onType(event) {
            const digits = event.target.value.replace(/\D/g, '').slice(0, 8)
            let out = digits.slice(0, 2)
            if (digits.length > 2) out += '/' + digits.slice(2, 4)
            if (digits.length > 4) out += '/' + digits.slice(4, 8)
            this.text = out
            event.target.value = out
            if (out.length === 10) this.commit()
        },

        /**
         * A half-typed date is not an error yet - it becomes one on blur. Say
         * what is wrong and what the limit is, never just "invalid date".
         */
        commit() {
            if (this.text.trim() === '') {
                this.value = ''
                this.error = ''
                return
            }

            const iso = displayToIso(this.text)

            if (! iso) {
                this.error = this.words.format
                return
            }

            if (this.min && iso < this.min) {
                this.error = this.words.earliest.replace(':date', isoToDisplay(this.min))
                return
            }

            if (this.max && iso > this.max) {
                this.error = this.max === toIso(new Date())
                    ? this.words.future
                    : this.words.latest.replace(':date', isoToDisplay(this.max))
                return
            }

            this.error = ''
            this.value = iso
            this.resetView()
        },

        /** Livewire listens for a real input event on the hidden field. */
        emit() {
            const hidden = this.$refs.hidden
            if (! hidden || hidden.value === this.value) return
            hidden.value = this.value
            hidden.dispatchEvent(new Event('input', { bubbles: true }))
        },
    }
}
