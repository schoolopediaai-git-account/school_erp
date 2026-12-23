import { appConfirm, guardNavigation } from './app-confirm';
import { readTyped, tidyTyped, typedMessage } from './typed-box';

// Marks entry: a spreadsheet-like list that saves each changed row by itself.
//
// The boxes live here, in the browser (ADR-007). A change marks its row as
// changed; a moment after typing stops, every changed row that has no problem
// is sent to $wire.saveRows() in one request. One save at a time - a change
// made while one is on its way goes right after it.
//
// Quick entry:
//   Enter / ↓   the same box for the next student (at the bottom, the top of
//               the next column); ↑ goes back
//   A           absent
//   paste       a column (or a block) copied from Excel fills down and across
//   fill        one number into every empty box of a column
//
// A graded subject has one box a row, `grade`: a grade on its scale (any
// case) or AB for absent - A may be a grade, so it is not absent here. For
// marks shown as a grade, `bands` turns the total into the grade beside it.
//
// A part brought in from earlier tests, with its tests typed here: `tests` are
// the keys of those test boxes in `cols` ("<part id>-<test exam id>"). They are
// saved into the tests, never added to the total; the part's worked-out value
// comes back in `carried`, and `needs` (those part ids) must have one before a
// row is done. `shown` holds a test's total where it has no single box.
//
//   x-data="marksGrid({ values: {12: {5: '32'}}, carried: {12: {7: 8.5}}, cols: [5], max: {5: 80}, pass: 33, order: [12],
//                       students: [{id: 12, roll: '1', name: 'Aarav Sharma', missed: false, find: 'aarav sharma 1 2026/001'}], readOnly: false, messages: {...},
//                       graded: false, bands: [{grade: 'A1', min: 91, remark: 'Outstanding', fail: false}], outOf: 100 })"

const SAVE_DELAY = 900;
const RETRY_DELAY = 4000;
const ABSENT = 'AB';

export default function marksGrid({ values, carried, cols, max, pass, order, readOnly, messages, graded = false, bands = [], outOf = 0, missed = [], sat = [], students = [], tests = [], needs = [], shown = {} }) {
    return {
        values,
        // What each row shows besides its marks - id, roll, name, missed, find -
        // in row order. The rows are drawn from this, not sent as HTML (R-9).
        students,
        // Students recorded absent on Exam attendance, and the boxes sat in the hall.
        missed,
        sat,
        graded,
        bands,
        outOf,
        carried,
        cols,
        tests,
        needs,
        shown,
        max,
        pass,
        order,
        readOnly,
        messages,
        // student id -> { part id (or "row") -> message }
        errors: {},
        // student id -> true while it has changes not yet stored
        dirty: {},
        fill: {},
        query: '',
        onlyMissing: false,
        // idle | pending | saving | saved | invalid | error
        status: 'idle',
        savedAt: '',
        saving: false,
        queued: false,
        timer: null,

        init() {
            this.onUnload = (event) => {
                if (this.isDirty || this.saving) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            };
            // A wire:navigate away asks in the app's dialog (app-confirm.js);
            // tab close / reload keeps the browser's beforeunload prompt above.
            const warning = this.$root.dataset.leaveWarning;
            this.onNavigate = guardNavigation(() => this.isDirty || this.saving, () => warning);

            window.addEventListener('beforeunload', this.onUnload);
            document.addEventListener('livewire:navigate', this.onNavigate);
        },

        destroy() {
            clearTimeout(this.timer);
            window.removeEventListener('beforeunload', this.onUnload);
            document.removeEventListener('livewire:navigate', this.onNavigate);
        },

        // ---- reading a box --------------------------------------------------

        // "a", "ab", "absent" -> AB. Anything else is kept as typed.
        normal(value) {
            const v = String(value ?? '').trim();

            if (this.graded) {
                const upper = v.toUpperCase();
                if (upper === ABSENT || upper === 'ABSENT') return ABSENT;
                const band = this.bands.find((b) => b.grade.toUpperCase() === upper);
                return band ? band.grade : v;
            }

            return /^a[a-z]*$/i.test(v) ? ABSENT : v;
        },

        // A Grade subject's box, read as the server reads it (typed-box.js).
        readTyped(value, opts) {
            return readTyped(value, opts);
        },

        tidyTyped(value) {
            return tidyTyped(value, this.bands);
        },

        typedMessage(read, max = null) {
            return typedMessage(read, this.messages.typed || {}, max);
        },

        bandOf(grade) {
            return this.bands.find((b) => b.grade === grade) || null;
        },

        numberOf(value) {
            return value === '' || value === ABSENT ? 0 : parseFloat(value) || 0;
        },

        check(sid, cid) {
            const v = this.values[sid][cid];
            let message = null;

            if (this.graded) {
                if (v !== '' && v !== ABSENT && !this.bandOf(v)) message = this.messages.grade;
            // "32." is someone still typing "32.5" - fine until it is sent.
            } else if (v !== '' && v !== ABSENT) {
                if (!/^\d{1,3}(\.\d{0,2})?$/.test(v)) {
                    message = this.messages.format;
                } else if (parseFloat(v) > this.max[cid]) {
                    message = this.messages.tooMany.replace(':max', this.max[cid]);
                }
            }

            const row = { ...(this.errors[sid] || {}) };
            delete row.row;
            if (message) row[cid] = message;
            else delete row[cid];
            this.errors[sid] = row;
        },

        changed(sid, cid) {
            if (this.readOnly) return;

            const v = this.normal(this.values[sid][cid]);
            // "ab" reads AB; "b2" reads B2, as the scale writes it.
            if (v === ABSENT || (this.graded && this.bandOf(v))) {
                this.values[sid][cid] = v;
            }

            this.check(sid, cid);
            this.dirty[sid] = true;
            this.schedule();
        },

        // ---- what a row adds up to --------------------------------------------

        // The boxes that are this exam's own marks - not the tests typed here.
        get markCols() {
            return this.tests.length ? this.cols.filter((cid) => !this.tests.includes(cid)) : this.cols;
        },

        complete(sid) {
            return this.markCols.every((cid) => this.values[sid][cid] !== '' && !this.errors[sid]?.[cid])
                && this.tests.every((cid) => !this.errors[sid]?.[cid])
                && this.needs.every((pid) => this.carried[sid]?.[pid] !== null && this.carried[sid]?.[pid] !== undefined);
        },

        isAbsent(sid) {
            const own = this.markCols;
            return own.length > 0 && own.every((cid) => this.values[sid][cid] === ABSENT);
        },

        shownText(sid, key) {
            const v = this.shown[sid]?.[key];
            return v === undefined || v === '' ? '—' : v;
        },

        total(sid) {
            let sum = this.markCols.reduce((t, cid) => t + this.numberOf(this.values[sid][cid]), 0);
            Object.values(this.carried[sid] || {}).forEach((v) => {
                sum += v === null ? 0 : Number(v);
            });
            return Math.round(sum * 100) / 100;
        },

        totalText(sid) {
            const typed = this.markCols.some((cid) => this.values[sid][cid] !== '');
            const brought = Object.values(this.carried[sid] || {}).some((v) => v !== null);
            return typed || brought ? String(this.total(sid)) : '—';
        },

        carriedText(sid, cid) {
            const v = this.carried[sid]?.[cid];
            return v === null || v === undefined ? '—' : String(Math.round(Number(v) * 100) / 100);
        },

        // Absent says "absent", not "below pass" as well.
        below(sid) {
            if (this.graded) {
                return Boolean(this.bandOf(this.values[sid].grade)?.fail);
            }
            return this.pass !== null && this.complete(sid) && !this.isAbsent(sid) && this.total(sid) < this.pass;
        },

        // The band this row is on: the grade typed, or the total's grade.
        band(sid) {
            if (this.graded) return this.bandOf(this.values[sid].grade);
            if (!this.bands.length || !this.outOf || !this.complete(sid) || this.isAbsent(sid)) return null;

            const percent = (this.total(sid) / this.outOf) * 100;
            return this.bands
                .filter((b) => b.min !== null && percent >= b.min)
                .sort((a, b) => b.min - a.min)[0] || null;
        },

        gradeText(sid) {
            return this.band(sid)?.grade ?? '—';
        },

        remarkText(sid) {
            return this.band(sid)?.remark ?? '';
        },

        rowClass(sid) {
            return this.rowError(sid) ? 'bg-error-fill' : '';
        },

        rowError(sid) {
            const found = Object.values(this.errors[sid] || {});
            return found.length ? found[0] : '';
        },

        cellClass(sid, cid) {
            if (this.errors[sid]?.[cid]) return 'border-error text-error';
            if (this.values[sid][cid] === ABSENT) return 'text-ink-muted';
            return '';
        },

        get doneCount() {
            return this.order.filter((sid) => this.complete(sid)).length;
        },

        get absentCount() {
            return this.order.filter((sid) => this.isAbsent(sid)).length;
        },

        get hasErrors() {
            return Object.values(this.errors).some((row) => Object.keys(row).length > 0);
        },

        get isDirty() {
            return Object.keys(this.dirty).length > 0;
        },

        visible(sid, haystack) {
            if (this.onlyMissing && this.complete(sid)) return false;
            const q = this.query.trim().toLowerCase();
            return q === '' || haystack.includes(q);
        },

        // ---- one listener for every box ----------------------------------------
        //
        // The boxes carry no handlers of their own: forty rows of four
        // handlers each was a fifth of the response (R-9). The table body
        // listens instead, and a box's data-grid="row-col" says which student
        // and which part it is - order[row] and cols[col].

        cellAt(event) {
            const at = event.target?.dataset?.grid;
            if (!at) return null;

            const [row, col] = at.split('-').map(Number);
            return { row, col, sid: this.order[row], cid: this.cols[col] };
        },

        onInput(event) {
            const at = this.cellAt(event);
            if (at) this.changed(at.sid, at.cid);
        },

        onKey(event) {
            const at = this.cellAt(event);
            if (at) this.key(event, at.row, at.col);
        },

        onPaste(event) {
            const at = this.cellAt(event);
            if (at) this.paste(event, at.row, at.col);
        },

        // focus does not bubble; focusin does.
        onFocus(event) {
            if (this.cellAt(event)) event.target.select();
        },

        // ---- moving about -----------------------------------------------------

        key(event, row, col) {
            if (event.key === 'Enter' || event.key === 'ArrowDown') {
                event.preventDefault();
                this.focus(row, col, 1);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                this.focus(row, col, -1);
            }
        },

        box(row, col) {
            const input = this.$root.querySelector(`[data-grid="${row}-${col}"]`);
            return input && input.offsetParent !== null ? input : null;
        },

        focus(row, col, step) {
            for (let r = row + step; r >= 0 && r < this.order.length; r += step) {
                const input = this.box(r, col);
                if (input) {
                    input.focus();
                    return;
                }
            }

            // Past the last student: the top of the next column.
            if (step === 1 && col + 1 < this.cols.length) {
                this.focus(-1, col + 1, 1);
            }
        },

        // ---- quick fills ------------------------------------------------------

        paste(event, row, col) {
            if (this.readOnly) return;

            const text = (event.clipboardData || window.clipboardData).getData('text') || '';
            if (!/[\t\n]/.test(text.replace(/\s+$/, ''))) return;

            event.preventDefault();

            const lines = text.replace(/\r/g, '').replace(/\n+$/, '').split('\n');
            let r = row;

            lines.forEach((line) => {
                while (r < this.order.length && !this.box(r, col)) r++;
                if (r >= this.order.length) return;

                const sid = this.order[r];
                line.split('\t').forEach((cell, j) => {
                    const cid = this.cols[col + j];
                    if (cid === undefined) return;
                    this.values[sid][cid] = this.normal(cell);
                    this.check(sid, cid);
                });

                this.dirty[sid] = true;
                r++;
            });

            this.schedule();
        },

        isMissed(sid) {
            return this.missed.includes(sid);
        },

        // AB into the empty paper boxes of everyone recorded absent - never into
        // class assessment, which was not sat in the hall.
        fillMissed() {
            if (this.readOnly) return;
            let count = 0;

            this.missed.forEach((sid) => {
                if (!this.values[sid]) return;
                this.sat.forEach((cid) => {
                    if (this.values[sid][cid] !== '') return;
                    this.values[sid][cid] = ABSENT;
                    this.check(sid, cid);
                    this.dirty[sid] = true;
                    count++;
                });
            });

            if (count) this.schedule(200);
        },

        fillEmpty(cid) {
            const v = this.normal(this.fill[cid]);
            if (v === '' || this.readOnly) return;

            const col = this.cols.indexOf(cid);
            let count = 0;

            this.order.forEach((sid, r) => {
                if (this.values[sid][cid] !== '' || !this.box(r, col)) return;
                this.values[sid][cid] = v;
                this.check(sid, cid);
                this.dirty[sid] = true;
                count++;
            });

            this.fill[cid] = '';
            if (count) this.schedule(200);
        },

        // ---- saving -----------------------------------------------------------

        schedule(delay = SAVE_DELAY) {
            if (this.readOnly) return;
            clearTimeout(this.timer);
            this.status = 'pending';
            this.timer = setTimeout(() => this.save(), delay);
        },

        payloadFor(sid) {
            const row = {};
            this.cols.forEach((cid) => {
                row[cid] = String(this.values[sid][cid] ?? '').replace(/\.$/, '');
            });
            return row;
        },

        async save() {
            clearTimeout(this.timer);

            if (this.saving) {
                this.queued = true;
                return;
            }

            const ids = Object.keys(this.dirty).filter((sid) => Object.keys(this.errors[sid] || {}).length === 0);

            if (!ids.length) {
                this.status = this.hasErrors ? 'invalid' : this.savedAt ? 'saved' : 'idle';
                return;
            }

            const payload = {};
            const sent = {};
            ids.forEach((sid) => {
                payload[sid] = this.payloadFor(sid);
                sent[sid] = JSON.stringify(payload[sid]);
            });

            this.saving = true;
            this.status = 'saving';

            try {
                const result = await this.$wire.saveRows(payload);

                if (!result || !result.ok) {
                    this.status = 'error';
                } else {
                    Object.entries(result.saved || {}).forEach(([sid, row]) => {
                        // Typed again while it was on its way: keep it changed.
                        if (JSON.stringify(this.payloadFor(sid)) === sent[sid]) delete this.dirty[sid];
                        this.carried[sid] = row.carried || {};
                        if (typeof this.afterSaved === 'function') this.afterSaved(sid, row);
                    });

                    Object.entries(result.errors || {}).forEach(([sid, cells]) => {
                        // A key the server names that is not a box here (`value`) goes on its box.
                        const mapped = typeof this.mapErrors === 'function' ? this.mapErrors(cells) : cells;
                        this.errors[sid] = { ...(this.errors[sid] || {}), ...mapped };
                    });

                    this.savedAt = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                    this.status = this.hasErrors ? 'invalid' : 'saved';
                }
            } catch (error) {
                // Network gone, session expired: keep the marks, try again.
                this.status = 'error';
                this.timer = setTimeout(() => this.isDirty && this.save(), RETRY_DELAY);
            } finally {
                this.saving = false;
            }

            if (this.queued) {
                this.queued = false;
                this.schedule(200);
            }
        },

        async submit() {
            if (this.isDirty) await this.save();
            if (this.hasErrors || this.isDirty) return;
            this.$wire.submit();
        },

        // Back, or on to the next list - after whatever is typed is stored.
        async leave(action) {
            if (this.isDirty) await this.save();
            if (this.isDirty && !(await appConfirm({ message: this.$root.dataset.leaveWarning, leave: true }))) return;
            action();
        },
    };
}
