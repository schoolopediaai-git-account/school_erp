import { appConfirm } from './app-confirm';
import { readTyped, typedMessage } from './typed-box';

// Marks register: a section's students down, every subject across, one part
// of the exam. The boxes live here, in the browser (ADR-007); a moment after
// typing stops, every changed box that has no problem goes to
// $wire.saveRows() in one request - only the boxes that changed, never a
// row's untouched ones (an untouched box of a locked subject would come back
// refused). One save at a time; a change made during one goes right after it.
//
// Quick entry:
//   Enter / ↓   the same subject for the next student (at the bottom, the top
//               of the next subject shown); ↑ goes back; Tab goes across
//   A / AB      absent
//   paste       a block copied from Excel fills down and across the columns
//               shown, from the box it lands on
//
// Views (All, a tab per subject category, one subject) and the student search
// only show and hide: nothing typed is lost to them.
//
//   x-data="registerGrid({
//       students: [{id: 12, roll: '1', adm: '2026/001', name: 'Aarav Sharma', stream: null, att: '186/201', find: '...'}],
//       values: {12: {5: '32', 9: '', 11: null}},        // null: does not take the subject - no box
//       columns: [{id: 5, subject: 5, name: 'English', max: 80, graded: false, either: false, kind: 'SCHOLASTIC', carried: false, locked: null, bands: []}],
//       readOnly: false, messages: {format, tooMany, grade} })"
//
// A part brought in from earlier tests (best of N) opens with a column group
// per subject: a box for each test (id "subject-test", saved into that test),
// and worked-out columns (carried) that saveRows answers afresh in `derived`.
//
// A marks-or-grade subject (`either`) takes, per student, marks or one of
// its scale's grades (`bands`) - whichever is typed clears the other - or a
// percentage ("62%") read as the grade it reaches, when the scale says where
// each grade starts (`mins`, in `bands` order). Read as the server reads it
// (typed-box.js, MarkEntryService::readTyped).

const SAVE_DELAY = 900;
const RETRY_DELAY = 4000;
const ABSENT = 'AB';

export default function registerGrid({ students, values, columns, readOnly, messages, labels = {} }) {
    return {
        students,
        values,
        columns,
        readOnly,
        messages,
        // Headings of the copied, downloaded and printed register.
        labels,
        order: students.map((s) => s.id),
        // student id -> { subject id -> message }
        errors: {},
        // student id -> { subject id -> true } while a box has a change not yet stored
        dirty: {},
        // 'all', 'attendance', 'number', 'grade' or a subject category; subject: '' or a subject id, as text
        tab: 'all',
        subject: '',
        find: '',
        onlyEmpty: false,
        // The rows "only empty" keeps, taken when it is ticked - so a row does
        // not vanish under the cursor the moment its last box is filled.
        emptyRows: {},
        // idle | pending | saving | saved | invalid | error
        status: 'idle',
        savedAt: '',
        saving: false,
        queued: false,
        leaving: false,
        copied: false,
        timer: null,

        init() {
            this.onUnload = (event) => {
                if (this.isDirty || this.saving) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            };
            // wire:navigate away (the Summary and Log tabs, the sidebar): store
            // what is typed first, then go.
            this.onNavigate = (event) => {
                if (this.leaving || !(this.isDirty || this.saving)) return;
                event.preventDefault();
                const url = event.detail?.url;
                this.flush().then((ok) => {
                    if (!ok || !url) return;
                    this.leaving = true;
                    window.Livewire.navigate(url.href ?? String(url));
                });
            };

            window.addEventListener('beforeunload', this.onUnload);
            document.addEventListener('livewire:navigate', this.onNavigate);
            this.$watch('onlyEmpty', () => this.takeEmpty());
        },

        destroy() {
            clearTimeout(this.timer);
            window.removeEventListener('beforeunload', this.onUnload);
            document.removeEventListener('livewire:navigate', this.onNavigate);
        },

        // ---- views --------------------------------------------------------------

        shows(c) {
            const col = this.columns[c];
            if (this.subject !== '') return String(col.subject) === this.subject;
            if (this.tab === 'attendance') return false;
            if (this.tab === 'number') return !col.graded;
            if (this.tab === 'grade') return col.graded;
            return this.tab === 'all' || col.kind === this.tab;
        },

        get showsAttendance() {
            return (this.tab === 'all' || this.tab === 'attendance') && this.subject === '';
        },

        // A tab or one subject picked: the table is as wide as what it shows,
        // not the whole grid's width with a name column stretched across it.
        get narrowed() {
            return this.tab !== 'all' || this.subject !== '';
        },

        // The least width (rem) of the columns shown: Roll and name 14, Adm no 7,
        // Class / Section 7,
        // Attendance 7, then each subject column.
        gridMin(perColumn) {
            const shown = this.columns.filter((col, c) => this.shows(c)).length;
            return 28 + (this.showsAttendance ? 7 : 0) + shown * perColumn;
        },

        setTab(kind) {
            this.tab = kind;
            if (this.subject !== '') {
                this.subject = '';
                // The subject dropdown draws its own face over the real select.
                const select = document.getElementById('registerSubject');
                if (select) {
                    select.value = '';
                    select.dispatchEvent(new Event('change'));
                }
            }
            this.takeEmpty();
        },

        subjectPicked() {
            if (this.subject !== '') this.tab = 'all';
            this.takeEmpty();
        },

        // A row with an empty box in a column shown.
        hasEmpty(sid) {
            return this.columns.some((col, c) => !col.carried && this.shows(c) && this.values[sid][col.id] === '');
        },

        takeEmpty() {
            const rows = {};
            if (this.onlyEmpty) this.order.forEach((sid) => { if (this.hasEmpty(sid)) rows[sid] = true; });
            this.emptyRows = rows;
        },

        visible(s) {
            if (this.onlyEmpty && !this.emptyRows[s.id]) return false;
            const q = this.find.trim().toLowerCase();
            return q === '' || s.find.includes(q);
        },

        // ---- taking it away ------------------------------------------------------
        //
        // What is on the screen: the columns shown and the students found.

        table() {
            const cols = this.columns.filter((col, c) => this.shows(c));
            const l = this.labels;
            const head = [l.roll, l.adm, l.cls, l.name];
            if (this.showsAttendance) head.push(l.attendance);
            cols.forEach((col) => head.push(`${col.name} (${col.graded ? l.grade : col.max})`));

            const rows = this.students.filter((s) => this.visible(s)).map((s) => {
                const row = [s.roll === '·' ? '' : s.roll, s.adm, s.cls, s.name];
                if (this.showsAttendance) row.push(s.att);
                cols.forEach((col) => row.push(this.values[s.id][col.id] ?? ''));
                return row;
            });

            return { head, rows };
        },

        // A value that starts like a formula is kept as text for Excel.
        plain(v) {
            return String(v).replace(/^([=+\-@\t\r])/, "'$1");
        },

        async copyTable() {
            const { head, rows } = this.table();
            const text = [head, ...rows].map((row) => row.map((v) => this.plain(v)).join('\t')).join('\n');
            try {
                await navigator.clipboard.writeText(text);
            } catch (error) {
                // No clipboard on a plain http page: the old way.
                const area = document.createElement('textarea');
                area.value = text;
                document.body.appendChild(area);
                area.select();
                document.execCommand('copy');
                area.remove();
            }
            this.copied = true;
            setTimeout(() => (this.copied = false), 2000);
        },

        downloadCsv() {
            const { head, rows } = this.table();
            const cell = (v) => `"${this.plain(v).replace(/"/g, '""')}"`;
            const csv = [head, ...rows].map((row) => row.map(cell).join(',')).join('\r\n');
            const url = URL.createObjectURL(new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8' }));
            const link = document.createElement('a');
            link.href = url;
            link.download = `${this.labels.title.replace(/[^\w]+/g, '-').toLowerCase()}.csv`;
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        },

        // The file is made from what is stored, so what is typed goes first.
        // A red box is not stored: its old value is in the file.
        async downloadExcel() {
            if (!(await this.flush())) return;
            await this.$wire.exportExcel(
                this.columns.filter((col, c) => this.shows(c)).map((col) => col.id),
                this.students.filter((s) => this.visible(s)).map((s) => s.id),
                this.showsAttendance,
            );
        },

        printTable() {
            const { head, rows } = this.table();
            const esc = (v) => String(v).replace(/[&<>"]/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[ch]);
            const line = (tag, row) => `<tr>${row.map((v) => `<${tag}>${esc(v)}</${tag}>`).join('')}</tr>`;
            const frame = document.createElement('iframe');
            frame.style.cssText = 'position:fixed;width:0;height:0;border:0';
            document.body.appendChild(frame);
            const doc = frame.contentDocument;
            doc.open();
            doc.write(`<!doctype html><title>${esc(this.labels.title)}</title><style>
                @page { size: A4 landscape; margin: 10mm; }
                body { font-family: Arial, sans-serif; font-size: 11px; }
                h1 { font-size: 16px; margin: 0; text-align: center; }
                h2 { font-size: 13px; margin: 4px 0 10px; text-align: center; font-weight: normal; }
                table { width: 100%; border-collapse: collapse; }
                th, td { border: 1px solid #333; padding: 3px 5px; text-align: left; }
                thead { display: table-header-group; }
                tr { break-inside: avoid; }
            </style><h1>${esc(this.labels.school)}</h1><h2>${esc(this.labels.title)}</h2>
            <table><thead>${line('th', head)}</thead><tbody>${rows.map((row) => line('td', row)).join('')}</tbody></table>`);
            doc.close();
            frame.contentWindow.onafterprint = () => frame.remove();
            frame.contentWindow.focus();
            frame.contentWindow.print();
        },

        // ---- reading a box ----------------------------------------------------

        // A marks-or-grade column's grades, with where each starts.
        scaleOf(col) {
            return (col.bands || []).map((grade, i) => ({ grade, min: col.mins?.[i] ?? null }));
        },

        // "a", "ab", "absent" -> AB. A graded box takes a grade as the scale
        // writes it ("b1" -> "B1"); A may be a grade there, so only AB is absent.
        // A marks-or-grade box: a grade first, then "a…" for absent.
        normal(col, value) {
            const v = String(value ?? '').trim();

            if (col.graded || col.either) {
                const upper = v.toUpperCase();
                if (upper === ABSENT || upper === 'ABSENT') return ABSENT;
                const band = col.bands.find((b) => b.toUpperCase() === upper);
                if (band !== undefined) return band;
                if (col.graded) return v;
            }

            return /^a[a-z]*$/i.test(v) ? ABSENT : v;
        },

        check(sid, col) {
            const v = this.values[sid][col.id];
            let message = null;

            if (v !== '' && v !== ABSENT && v !== null) {
                if (col.graded) {
                    if (!col.bands.includes(v)) message = this.messages.grade.replace(':grades', col.bands.join(', '));
                } else if (col.either) {
                    // Marks, a grade picked instead, or a percentage.
                    const read = readTyped(v, { bands: this.scaleOf(col), max: col.max });
                    const typed = { ...(this.messages.typed || {}) };
                    const percent = (col.mins || []).length > 0 && col.mins.every((m) => m !== null);
                    typed.either = col.bands.length
                        ? ((percent ? this.messages.either : this.messages.eitherNoPercent) ?? this.messages.grade).replace(':grades', col.bands.join(', '))
                        : this.messages.format;
                    typed.tooMany = this.messages.tooMany;
                    message = typedMessage(read, typed, col.max);
                // "32." is someone still typing "32.5" - fine until it is sent.
                } else if (!/^\d{1,3}(\.\d{0,2})?$/.test(v)) {
                    message = this.messages.format;
                } else if (parseFloat(v) > col.max) {
                    message = this.messages.tooMany.replace(':max', col.max);
                }
            }

            const row = { ...(this.errors[sid] || {}) };
            if (message) row[col.id] = message;
            else delete row[col.id];
            this.errors[sid] = row;
        },

        markDirty(sid, cid) {
            this.dirty[sid] = { ...(this.dirty[sid] || {}), [cid]: true };
        },

        changed(sid, c) {
            if (this.readOnly) return;
            const col = this.columns[c];

            const typed = String(this.values[sid][col.id] ?? '').trim();
            const v = this.normal(col, typed);
            // A Grade box is rewritten only once it holds a whole grade or
            // AB: "a" on its way to "A1" must not turn into "AB1".
            const whole = !(col.graded || col.either) || col.bands.includes(v) || ['AB', 'ABSENT'].includes(typed.toUpperCase());
            if (whole && (v === ABSENT || ((col.graded || col.either) && col.bands.includes(v)))) {
                this.values[sid][col.id] = v;
            }

            this.check(sid, col);
            this.markDirty(sid, col.id);
            this.schedule();
        },

        cellText(sid, cid) {
            const v = this.values[sid]?.[cid];
            return v === null || v === undefined || v === '' ? '—' : v;
        },

        cellClass(sid, cid) {
            if (this.errors[sid]?.[cid]) return 'border-error text-error';
            if (this.values[sid][cid] === ABSENT) return 'text-ink-muted';
            return '';
        },

        rowError(sid) {
            const row = this.errors[sid] || {};
            const cid = Object.keys(row)[0];
            if (cid === undefined) return '';
            const col = this.columns.find((x) => String(x.id) === String(cid));
            return col ? `${col.name}: ${row[cid]}` : row[cid];
        },

        // Boxes filled out of boxes there are, over every typed column.
        get progress() {
            let all = 0;
            let filled = 0;
            this.columns.forEach((col) => {
                if (col.carried) return;
                this.order.forEach((sid) => {
                    const v = this.values[sid][col.id];
                    if (v === null) return;
                    all++;
                    if (v !== '' && !this.errors[sid]?.[col.id]) filled++;
                });
            });
            return { all, filled };
        },

        get hasErrors() {
            return Object.values(this.errors).some((row) => Object.keys(row).length > 0);
        },

        get isDirty() {
            return Object.values(this.dirty).some((row) => Object.keys(row).length > 0);
        },

        // ---- one listener for every box ----------------------------------------
        //
        // The boxes carry no handlers of their own (R-9): the table body
        // listens, and a box's data-grid="row-col" says which student
        // (order[row]) and which subject (columns[col]) it is.

        cellAt(event) {
            const at = event.target?.dataset?.grid;
            if (!at) return null;

            const [row, col] = at.split('-').map(Number);
            return { row, col, sid: this.order[row] };
        },

        onInput(event) {
            const at = this.cellAt(event);
            if (at) this.changed(at.sid, at.col);
        },

        onKey(event) {
            const at = this.cellAt(event);
            if (!at) return;

            if (event.key === 'Enter' || event.key === 'ArrowDown') {
                event.preventDefault();
                this.focus(at.row, at.col, 1);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                this.focus(at.row, at.col, -1);
            }
        },

        onPaste(event) {
            const at = this.cellAt(event);
            if (at) this.paste(event, at.row, at.col);
        },

        // focus does not bubble; focusin does. Selecting lets typing replace.
        onFocus(event) {
            if (this.cellAt(event)) event.target.select();
        },

        // ---- moving about -----------------------------------------------------

        // A box that is on screen and can be typed in.
        box(row, col) {
            const input = this.$root.querySelector(`[data-grid="${row}-${col}"]`);
            return input && !input.disabled && input.offsetParent !== null ? input : null;
        },

        focus(row, col, step) {
            for (let r = row + step; r >= 0 && r < this.order.length; r += step) {
                const input = this.box(r, col);
                if (input) {
                    input.focus();
                    return;
                }
            }

            // Past the last student: the top of the next subject that has a box.
            if (step !== 1) return;
            for (let c = col + 1; c < this.columns.length; c++) {
                for (let r = 0; r < this.order.length; r++) {
                    const input = this.box(r, c);
                    if (input) {
                        input.focus();
                        return;
                    }
                }
            }
        },

        // A block from Excel: its lines go down the rows shown, its cells across
        // the columns shown, starting at the box it was pasted into. A cell that
        // lands on a locked subject, or on a subject the student does not take,
        // is dropped - the rest of the block keeps its place.
        paste(event, row, col) {
            if (this.readOnly) return;

            const text = (event.clipboardData || window.clipboardData).getData('text') || '';
            if (!/[\t\n]/.test(text.replace(/\s+$/, ''))) return;

            event.preventDefault();

            const cols = [];
            for (let c = col; c < this.columns.length; c++) {
                if (this.shows(c) && !this.columns[c].carried) cols.push(c);
            }

            const rows = [];
            for (let r = row; r < this.order.length; r++) {
                if (this.visible(this.students[r])) rows.push(r);
            }

            text.replace(/\r/g, '').replace(/\n+$/, '').split('\n').forEach((line, i) => {
                const r = rows[i];
                if (r === undefined) return;
                const sid = this.order[r];

                line.split('\t').forEach((cell, j) => {
                    const c = cols[j];
                    if (c === undefined) return;
                    const column = this.columns[c];
                    if (column.locked || this.values[sid][column.id] === null) return;

                    this.values[sid][column.id] = this.normal(column, cell);
                    this.check(sid, column);
                    this.markDirty(sid, column.id);
                });
            });

            this.schedule();
        },

        // ---- saving -----------------------------------------------------------

        schedule(delay = SAVE_DELAY) {
            if (this.readOnly) return;
            clearTimeout(this.timer);
            this.status = 'pending';
            this.timer = setTimeout(() => this.save(), delay);
        },

        sendable(sid, cid) {
            return String(this.values[sid][cid] ?? '').trim().replace(/\.$/, '');
        },

        async save() {
            clearTimeout(this.timer);

            if (this.saving) {
                this.queued = true;
                return;
            }

            const payload = {};
            Object.entries(this.dirty).forEach(([sid, cells]) => {
                Object.keys(cells).forEach((cid) => {
                    if (this.errors[sid]?.[cid]) return;
                    (payload[sid] ??= {})[cid] = this.sendable(sid, cid);
                });
            });

            if (!Object.keys(payload).length) {
                this.status = this.hasErrors ? 'invalid' : this.savedAt ? 'saved' : 'idle';
                return;
            }

            this.saving = true;
            this.status = 'saving';

            try {
                const result = await this.$wire.saveRows(payload);

                if (!result || !result.ok) {
                    this.status = 'error';
                } else {
                    Object.entries(result.errors || {}).forEach(([sid, cells]) => {
                        this.errors[sid] = { ...(this.errors[sid] || {}), ...cells };
                    });

                    // Worked out from what was just stored: best of N, the part.
                    Object.entries(result.derived || {}).forEach(([sid, cells]) => {
                        if (this.values[sid]) Object.assign(this.values[sid], cells);
                    });

                    // A box stored as sent is clean; one typed again while the
                    // request was on its way stays changed and goes next.
                    Object.entries(payload).forEach(([sid, cells]) => {
                        Object.entries(cells).forEach(([cid, sent]) => {
                            if (this.errors[sid]?.[cid] || this.sendable(sid, cid) !== sent) return;
                            const stored = result.saved?.[sid]?.[cid];
                            if (stored !== undefined) this.values[sid][cid] = stored;
                            const row = { ...(this.dirty[sid] || {}) };
                            delete row[cid];
                            if (Object.keys(row).length) this.dirty[sid] = row;
                            else delete this.dirty[sid];
                        });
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

        // Store what is typed before the page changes under it (a new exam,
        // class, section or part; another page). True when it is safe to go -
        // everything stored, or the person chose to leave the rest.
        async flush() {
            const idle = async () => {
                while (this.saving) await new Promise((done) => setTimeout(done, 80));
            };

            await idle();
            if (this.isDirty) {
                await this.save();
                await idle();
                // A change queued behind the save just made.
                if (this.queued || this.status === 'pending') await this.save();
                await idle();
            }

            return !this.isDirty || appConfirm({ message: this.$root.dataset.leaveWarning, leave: true });
        },
    };
}
