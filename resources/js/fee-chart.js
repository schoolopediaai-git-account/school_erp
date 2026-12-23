import { appConfirm, guardNavigation } from './app-confirm';

// The class fee chart (Fee setup -> Class fee chart): the school's paper fee
// chart, typed into like a spreadsheet.
//
// The cells live here, in the browser (ADR-007): typing costs no request,
// and "Existing student" / "New student" follow every key. Save sends the
// whole grid once to $wire.check(); the server works out which classes
// changed, checks them by the Excel import's rules and answers with the
// problems - each naming its class and its column (`key`) or its head
// (`head_id`) - or opens its confirm.
//
// The chart is drawn afresh when its shape changes - a head, an instalment
// or a class added from the toolbar, a head renamed. What was typed and not
// saved is carried across that redraw (a draft kept for a few seconds on
// window), so opening "+ Fee head" mid-way never loses a row of typing.
//
// Quick entry:
//   Tab          the next cell to the right (the browser's own)
//   Enter / ↓    the same column, next class; Shift+Enter / ↑ goes back up
//   first instalment of a head: the others follow while they are empty, or
//   still hold what the first one held - so 7500 is typed once a class.
//
// Several fee charts (owner, 2026-10-31): the switcher above the chart is a
// row of role="tab" buttons outside this root, so leaving a chart with typing
// not saved asks first, the same as another Fee setup tab (onTab below).
//
// Ticking classes (owner, 2026-10-14): each row has a tick box, the heading
// one ticks or unticks them all. The ticks live here too - no request per
// tick - and "Give fees to N classes" opens the Give fees page with their ids
// in the URL (?classes=4,5); GiveFees checks them there.
//
//   x-data="feeChart({ columns: [{key: 'h3-1', head_id: 3, seq: 1, parts: 4, applies_to: 'ALL'}],
//                      rows: [{class_id: 7, class: 'Class I'}], values: {7: {'h3-1': 6900}},
//                      readOnly: false, removable: true, sessionId: 4, messages: {...} })"

function number(value) {
    const text = String(value ?? '').replace(/[,₹\s]/g, '');
    if (text === '') return 0;
    return /^\d+(\.\d{0,2})?$/.test(text) ? parseFloat(text) : NaN;
}

function shown(amount) {
    const n = Number(amount) || 0;
    return n === 0 ? '' : String(Math.round(n * 100) / 100);
}

// How long a draft waits for the redrawn chart to pick it up.
const DRAFT_MS = 15000;

export default function feeChart({ columns, rows, values, readOnly, removable = false, pickable = false, giveUrl = '', sessionId = null, chartId = null, messages }) {
    return {
        columns,
        rows,
        readOnly,
        removable,
        pickable,
        giveUrl,
        sessionId,
        // which of the school's fee charts this is: a draft is that chart's only
        chartId,
        // class ids ticked for "Give fees to students"
        picked: [],
        messages,
        // class id -> column key -> amount as last saved
        original: values,
        // class id -> column key -> what the box shows (text; '' for 0)
        cells: {},
        // class id -> column key, or "head:<id>", or "row" -> message
        errors: {},
        // What to fix, in words: [{message, fix}]
        problems: [],
        checking: false,
        // What the first instalment held when the box was entered.
        before: '',
        leaving: false,

        init() {
            this.load(values);
            this.restoreDraft();

            this.onUnload = (event) => {
                if (this.changedCount() > 0) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            };
            this.onNavigate = guardNavigation(() => this.changedCount() > 0, () => this.leaveMessage());

            // Another Fee setup tab is a server round trip that drops the
            // chart: ask first, in the app's own dialog.
            this.onTab = (event) => {
                const tab = event.target.closest?.('[role="tab"]');
                // The tab already open goes nowhere: nothing to ask.
                if (!tab || this.leaving || this.$root.contains(tab) || tab.getAttribute('aria-selected') === 'true' || this.changedCount() === 0) return;

                event.preventDefault();
                event.stopImmediatePropagation();

                appConfirm({ message: this.leaveMessage(), leave: true }).then((ok) => {
                    if (!ok) return;
                    this.leaving = true;
                    tab.click();
                });
            };

            window.addEventListener('beforeunload', this.onUnload);
            document.addEventListener('livewire:navigate', this.onNavigate);
            document.addEventListener('click', this.onTab, true);
        },

        destroy() {
            // Redrawn, not left: keep what was typed for the new chart.
            if (!this.leaving && !this.readOnly && this.changedCount() > 0) {
                window.__feeChartDraft = {
                    at: Date.now(),
                    sessionId: this.sessionId,
                    chartId: this.chartId,
                    cells: JSON.parse(JSON.stringify(this.cells)),
                    original: JSON.parse(JSON.stringify(this.original || {})),
                };
            }

            window.removeEventListener('beforeunload', this.onUnload);
            document.removeEventListener('livewire:navigate', this.onNavigate);
            document.removeEventListener('click', this.onTab, true);
        },

        load(saved) {
            this.original = saved;
            const cells = {};
            this.rows.forEach((row) => {
                cells[row.class_id] = {};
                this.columns.forEach((col) => {
                    cells[row.class_id][col.key] = shown(saved?.[row.class_id]?.[col.key]);
                });
            });
            this.cells = cells;
            this.errors = {};
            this.problems = [];
        },

        // A draft from the chart this one replaced: every cell still on the
        // chart that was typed differently from what was saved then comes back.
        restoreDraft() {
            const draft = window.__feeChartDraft;
            window.__feeChartDraft = null;

            if (!draft || this.readOnly || draft.sessionId !== this.sessionId || draft.chartId !== this.chartId || Date.now() - draft.at > DRAFT_MS) return;

            this.rows.forEach((row) => {
                this.columns.forEach((col) => {
                    const typed = draft.cells?.[row.class_id]?.[col.key];
                    if (typed === undefined) return;
                    if (typed !== shown(draft.original?.[row.class_id]?.[col.key])) {
                        this.cells[row.class_id][col.key] = typed;
                    }
                });
            });
        },

        // ---- reading -----------------------------------------------------

        changed(classId) {
            return this.columns.some((col) => {
                const typed = number(this.cells[classId]?.[col.key]);
                const saved = Number(this.original?.[classId]?.[col.key] ?? 0);
                return Number.isNaN(typed) || Math.abs(typed - saved) >= 0.005;
            });
        },

        changedCount() {
            return this.rows.filter((row) => this.changed(row.class_id)).length;
        },

        total(classId, isNew) {
            let sum = 0;
            for (const col of this.columns) {
                // Existing students do not pay a new-admissions head, and the other way round.
                if (isNew && col.applies_to === 'CONTINUING') continue;
                if (!isNew && col.applies_to === 'NEW') continue;
                const n = number(this.cells[classId]?.[col.key]);
                if (Number.isNaN(n)) return NaN;
                sum += n;
            }
            return Math.round(sum * 100) / 100;
        },

        money(amount) {
            if (Number.isNaN(amount)) return '—';
            return amount.toLocaleString('en-IN', { maximumFractionDigits: 2 });
        },

        siblings(col) {
            return this.columns.filter((c) => c.head_id === col.head_id && c.key !== col.key);
        },

        // A head's instalments in one class that are not all the same.
        uneven(classId, col) {
            if (col.seq !== 1 || col.parts < 2) return false;
            const first = number(this.cells[classId]?.[col.key]);
            return this.siblings(col).some((c) => number(this.cells[classId]?.[c.key]) !== first);
        },

        error(classId, col) {
            const row = this.errors[classId] || {};
            return row[col.key] || row['head:' + col.head_id] || row.row || null;
        },

        rowHasError(classId) {
            return Object.keys(this.errors[classId] || {}).length > 0;
        },

        // ---- typing ------------------------------------------------------

        entered(classId, col) {
            this.before = this.cells[classId]?.[col.key] ?? '';
        },

        typed(classId, col) {
            const row = { ...(this.errors[classId] || {}) };
            delete row[col.key];
            delete row['head:' + col.head_id];
            delete row.row;
            this.errors[classId] = row;

            if (col.seq !== 1 || col.parts < 2) return;

            // The rest of the head's instalments follow the first while they
            // are empty or still match what it held.
            const before = number(this.before);
            const follow = this.siblings(col).every((c) => {
                const v = number(this.cells[classId][c.key]);
                return v === 0 || v === before;
            });

            if (follow) this.sameForAll(classId, col, false);
            this.before = this.cells[classId][col.key];
        },

        sameForAll(classId, col, clearErrors = true) {
            const value = this.cells[classId][col.key];
            this.siblings(col).forEach((c) => {
                this.cells[classId][c.key] = value;
            });
            if (clearErrors) this.typed(classId, { ...col, seq: 0 });
        },

        // Enter / arrows move down and up the column, like a spreadsheet.
        move(event, r, c) {
            let to = null;
            if ((event.key === 'Enter' && !event.shiftKey) || event.key === 'ArrowDown') to = r + 1;
            if ((event.key === 'Enter' && event.shiftKey) || event.key === 'ArrowUp') to = r - 1;
            if (to === null) return;

            event.preventDefault();
            const target = this.$root.querySelector(`[data-cell="${to}-${c}"]`);
            if (target) {
                target.focus();
                target.select();
            }
        },

        // ---- ticking classes ------------------------------------------

        isPicked(classId) {
            return this.picked.includes(classId);
        },

        togglePick(classId) {
            this.picked = this.isPicked(classId)
                ? this.picked.filter((id) => id !== classId)
                : [...this.picked, classId];
        },

        allPicked() {
            return this.rows.length > 0 && this.picked.length === this.rows.length;
        },

        somePicked() {
            return this.picked.length > 0 && !this.allPicked();
        },

        toggleAll() {
            this.picked = this.allPicked() ? [] : this.rows.map((row) => row.class_id);
        },

        // Bills the saved amounts, so it waits for a Save and for a tick.
        give() {
            if (this.changedCount() > 0 || this.picked.length === 0) return;
            // The chart it was opened from goes along, so the page can name it.
            const url = this.giveUrl + '?classes=' + this.picked.join(',') + (this.chartId ? '&chart=' + this.chartId : '');
            if (window.Livewire?.navigate) {
                window.Livewire.navigate(url);
            } else {
                window.location.href = url;
            }
        },

        giveLabel() {
            const n = this.picked.length;
            if (n === 0) return this.messages.giveNone;
            return (n === 1 ? this.messages.giveOne : this.messages.giveMany).replace(':count', n);
        },

        giveHint() {
            if (this.changedCount() > 0) return this.messages.saveFirst;
            if (this.picked.length === 0) return this.messages.tickFirst;
            return '';
        },

        // ---- saving ------------------------------------------------------

        async save() {
            if (this.readOnly || this.checking) return;

            this.checking = true;
            try {
                const problems = await this.$wire.check(this.cells);
                this.show(problems || []);
            } finally {
                this.checking = false;
            }
        },

        show(problems) {
            const errors = {};
            problems.forEach((p) => {
                if (!p.class_id) return;
                const row = (errors[p.class_id] ||= {});
                const where = p.key || (p.head_id ? 'head:' + p.head_id : 'row');
                row[where] ||= p.message;
            });
            this.errors = errors;
            this.problems = problems.map((p) => ({ message: p.message, fix: p.fix }));

            this.$nextTick(() => {
                const first = this.$root.querySelector('[aria-invalid="true"]');
                if (first) {
                    first.focus();
                    first.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                }
            });
        },

        saved(detail) {
            this.load(detail?.values ?? detail?.[0]?.values ?? this.original);
        },

        undo() {
            this.load(this.original);
        },

        leaveMessage() {
            const n = this.changedCount();
            return (n === 1 ? this.messages.leaveOne : this.messages.leaveMany).replace(':count', n);
        },
    };
}
