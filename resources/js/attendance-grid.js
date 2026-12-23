import { guardNavigation } from './app-confirm';

// The marking grid for a section or the staff register, saving as you go.
//
// Marks live here, in the browser, not in Livewire state (ADR-007 payload
// rule). Every change is saved on its own - no Save button - but not per tap:
// a short pause collects a burst of taps into one request, so marking five
// absentees in a row is one save, not five. A remark waits a little longer,
// because people type in bursts too.
//
// One save at a time. A change made while a save is in flight is sent right
// after it, so the last thing the teacher did is always the last thing stored.
//
//   x-data="attendanceGrid({ marks: {12: 'P'}, notes: {12: {remark: ''}}, codes: ['P','A'], autosave: true, marked: false })"
//
// autosave: false is a read-only register - a closed day, or someone whose
// role has the page's View but not its Edit. Nothing changes a mark then,
// not a tap, not a key, not a bulk button, so nothing is ever left unsaved.

const KEYS = { p: 'P', a: 'A', l: 'L', h: 'H', v: 'LV', r: 'PL', o: 'OD' };

const TAP_DELAY = 700;
const TYPING_DELAY = 1200;
const RETRY_DELAY = 4000;

export default function attendanceGrid({ marks, notes, codes, autosave = true, marked = false }) {
    return {
        marks,
        notes,
        codes,
        autosave,
        // Whether this day already has a register - from the server at first,
        // then from the first successful save.
        marked,
        baseline: '',
        // idle | pending | saving | saved | error
        status: 'idle',
        savedAt: '',
        saving: false,
        queued: false,
        timer: null,
        // Finding one child in a class of forty, and checking the absentees,
        // without scrolling the whole list.
        query: '',
        onlyOff: false,
        // A tally box pressed: only the rows with that mark (P, A, L, ...).
        onlyCode: '',

        init() {
            this.baseline = this.snapshot();

            this.$watch('marks', () => this.schedule(TAP_DELAY));
            this.$watch('notes', () => this.schedule(TYPING_DELAY));

            // Something still unsaved (or on its way) when the page is left:
            // say so, rather than lose a marked section without a word.
            this.onUnload = (event) => {
                if (this.autosave && (this.dirty || this.saving)) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            };
            // A wire:navigate away asks in the app's dialog (app-confirm.js);
            // tab close / reload keeps the browser's beforeunload prompt above.
            const warning = this.$el.dataset.leaveWarning;
            this.onNavigate = guardNavigation(() => this.autosave && (this.dirty || this.saving), () => warning);

            window.addEventListener('beforeunload', this.onUnload);
            document.addEventListener('livewire:navigate', this.onNavigate);
        },

        destroy() {
            clearTimeout(this.timer);
            window.removeEventListener('beforeunload', this.onUnload);
            document.removeEventListener('livewire:navigate', this.onNavigate);
        },

        snapshot() {
            return JSON.stringify({ marks: this.marks, notes: this.notes });
        },

        get dirty() {
            return this.snapshot() !== this.baseline;
        },

        schedule(delay) {
            if (!this.autosave) return;

            clearTimeout(this.timer);

            if (!this.dirty) {
                // Changed and changed back before it was sent: nothing to do.
                if (this.status === 'pending') this.status = this.marked ? 'saved' : 'idle';
                return;
            }

            this.status = 'pending';
            this.timer = setTimeout(() => this.save(), delay);
        },

        set(id, code) {
            if (!this.autosave) return;
            this.marks[id] = code;
        },

        // The one-tap action on a phone: a tap on the name flips present and
        // absent. Anything else (late, half day, leave) goes back to present,
        // because that is what a second tap on a mistake means.
        toggle(id) {
            if (!this.autosave) return;
            this.marks[id] = this.marks[id] === 'P' ? 'A' : 'P';
        },

        // Late, half day, leave, preparation leave or on duty - anything but a plain P or A.
        isOther(id) {
            return !['P', 'A'].includes(this.marks[id]);
        },

        // ---- times (staff) -------------------------------------------------
        // Picked on a clock (clock-picker.js), which writes into notes[].

        // One time for everybody who came in, written only where a box is
        // still empty - a register copied from paper in one go, without
        // overwriting the one person who came late.
        bulkIn: '',
        bulkOut: '',
        filled: '',

        fillTimes() {
            if (!this.autosave) return;
            let count = 0;

            Object.keys(this.marks).forEach((id) => {
                if (['A', 'LV'].includes(this.marks[id])) return;
                if (this.bulkIn && !this.notes[id].check_in) {
                    this.notes[id].check_in = this.bulkIn;
                    count++;
                }
                if (this.bulkOut && !this.notes[id].check_out) {
                    this.notes[id].check_out = this.bulkOut;
                    count++;
                }
            });

            this.filled = count;
        },

        visible(id, haystack) {
            if (this.onlyOff && this.marks[id] === 'P') return false;
            if (this.onlyCode !== '' && this.marks[id] !== this.onlyCode) return false;
            const q = this.query.trim().toLowerCase();
            return q === '' || haystack.includes(q);
        },

        // A tally box filters to its mark; pressed again it shows everybody.
        // One filter at a time: it turns "Not present" off, and that turns it off.
        showOnly(code) {
            this.onlyCode = this.onlyCode === code ? '' : code;
            if (this.onlyCode !== '') this.onlyOff = false;
        },

        toggleOff() {
            this.onlyOff = !this.onlyOff;
            if (this.onlyOff) this.onlyCode = '';
        },

        get filtered() {
            return this.query !== '' || this.onlyOff || this.onlyCode !== '';
        },

        get offCount() {
            return Object.values(this.marks).filter((c) => c !== 'P').length;
        },

        all(code) {
            if (!this.autosave) return;
            Object.keys(this.marks).forEach((id) => (this.marks[id] = code));
        },

        count(code) {
            return Object.values(this.marks).filter((c) => c === code).length;
        },

        // P / A / L / H / V / R for preparation leave (/ O for staff) on a focused row sets it and moves
        // down; arrows move without changing anything. Typing in a remark box
        // is left alone.
        key(event, id) {
            if (event.target.closest('input, textarea, select')) return;

            const row = event.currentTarget;
            const move = (to) => to?.focus();

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                return move(row.nextElementSibling);
            }
            if (event.key === 'ArrowUp') {
                event.preventDefault();
                return move(row.previousElementSibling);
            }

            const code = KEYS[event.key.toLowerCase()];
            if (code && this.codes.includes(code)) {
                event.preventDefault();
                this.set(id, code);
                move(row.nextElementSibling);
            }
        },

        // Send the whole sheet. Also what "everyone present" and "retry" call.
        async save() {
            clearTimeout(this.timer);

            if (this.saving) {
                this.queued = true;
                return;
            }

            this.saving = true;
            this.status = 'saving';
            const sent = this.snapshot();

            try {
                const ok = await this.$wire.save(this.marks, this.notes);

                if (ok) {
                    this.baseline = sent;
                    this.marked = true;
                    this.savedAt = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                    this.status = 'saved';
                } else {
                    this.status = 'error';
                }
            } catch (error) {
                // Network gone, session expired: keep the marks, try again.
                this.status = 'error';
                this.timer = setTimeout(() => this.dirty && this.save(), RETRY_DELAY);
            } finally {
                this.saving = false;
            }

            if (this.queued || (this.status === 'saved' && this.dirty)) {
                this.queued = false;
                this.schedule(200);
            }
        },
    };
}
