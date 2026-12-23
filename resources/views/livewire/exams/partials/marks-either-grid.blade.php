{{--
    Marks or grade (marks-or-grade-plan.md 2b, simple-grades-plan.md rule 5):
    wraps marksGrid() for a Grade subject's list. What a box takes is read as
    MarkEntryService::readTyped() reads it (typed-box.js): marks, a grade of
    the scale (any case), a percentage (62%) turned into the grade it reaches,
    or AB for absent.

      single  a paper of one part: ONE box a student takes all of it, and is
              sent as `value`;
      else    the part boxes take marks, and the Grade box takes a grade or a
              percentage. Whichever is given clears the other.

    Written into the x-data attribute of marks-entry.blade.php, so it holds no
    double quotes and no line comments.

    Used as: (this)(marksGrid({...}), { marks: [part ids], single: bool, converts: bool, fromMarks: 'From marks: :grade', fromPercent: ':percent% is :grade' })
--}}
((grid, opt) => {
    const AB = 'AB';
    const G = 'grade';
    const marks = opt.marks;
    const single = Boolean(opt.single);
    const P = single ? marks[0] : null;
    const base = { changed: grid.changed, check: grid.check, below: grid.below, band: grid.band, paste: grid.paste, normal: grid.normal, payloadFor: grid.payloadFor };
    const marksOf = (row) => marks.map((m) => String(row[m] ?? '')).join('|');
    const isNumber = (v) => /^\d{1,3}(\.\d{0,2})?$/.test(String(v ?? '').trim());
    const hasMark = (row) => marks.some((m) => isNumber(row[m]) || row[m] === AB);

    return Object.assign(grid, {
        either: true,

        typedBox(cid) {
            return single ? cid === P : cid === G;
        },

        read(sid, cid) {
            return this.readTyped(this.values[sid][cid], { bands: this.bands, max: cid === G ? null : this.max[cid], numbers: cid !== G });
        },

        gradeRead(sid) {
            const r = this.read(sid, single ? P : G);
            return r.kind === 'grade' ? r : null;
        },

        hasGrade(sid) {
            if (single) return this.gradeRead(sid) !== null;
            return String(this.values[sid][G] ?? '') !== '';
        },

        dropErrors(sid, ids) {
            const row = { ...(this.errors[sid] || {}) };
            ids.forEach((id) => delete row[id]);
            this.errors[sid] = row;
        },

        normal(value) {
            return single ? this.tidyTyped(value) : base.normal.call(this, value);
        },

        check(sid, cid) {
            if (!this.typedBox(cid)) return base.check.call(this, sid, cid);

            const row = { ...(this.errors[sid] || {}) };
            delete row.row;
            const message = this.typedMessage(this.read(sid, cid), this.max[cid]);
            if (message) row[cid] = message;
            else delete row[cid];
            this.errors[sid] = row;
        },

        changed(sid, cid) {
            if (this.readOnly) return;
            const row = this.values[sid];

            if (this.typedBox(cid)) {
                const typed = String(row[cid] ?? '').trim();
                const tidy = this.tidyTyped(typed);
                const whole = this.bandOf(tidy) || ['AB', 'ABSENT'].includes(typed.toUpperCase());
                if (tidy !== typed && whole) row[cid] = tidy;
                if (!single && String(row[G] ?? '') !== '') {
                    marks.forEach((m) => { row[m] = ''; });
                    this.dropErrors(sid, marks);
                }
                this.check(sid, cid);
                this.dirty[sid] = true;
                this.schedule();
                return;
            }

            base.changed.call(this, sid, cid);

            if (!single && String(row[cid] ?? '') !== '' && String(row[G] ?? '') !== '') {
                row[G] = '';
                this.dropErrors(sid, [G]);
            }
        },

        onFocus(event) {
            if (this.cellAt(event) && typeof event.target.select === 'function') event.target.select();
        },

        complete(sid) {
            const row = this.values[sid];
            if (single) return String(row[P] ?? '') !== '' && !this.errors[sid]?.[P];
            if (String(row[G] ?? '') !== '') return !this.errors[sid]?.[G];
            return marks.every((m) => String(row[m] ?? '') !== '' && !this.errors[sid]?.[m]);
        },

        isAbsent(sid) {
            const row = this.values[sid];
            if (single) return row[P] === AB;
            if (String(row[G] ?? '') !== '') return row[G] === AB;
            return marks.length > 0 && marks.every((m) => row[m] === AB);
        },

        total(sid) {
            if (this.hasGrade(sid)) return 0;
            let sum = marks.reduce((t, m) => t + (isNumber(this.values[sid][m]) ? parseFloat(this.values[sid][m]) : 0), 0);
            Object.values(this.carried[sid] || {}).forEach((v) => {
                sum += v === null ? 0 : Number(v);
            });
            return Math.round(sum * 100) / 100;
        },

        totalText(sid) {
            if (this.hasGrade(sid)) return '—';
            const brought = Object.values(this.carried[sid] || {}).some((v) => v !== null);
            return hasMark(this.values[sid]) || brought ? String(this.total(sid)) : '—';
        },

        below(sid) {
            if (this.hasGrade(sid)) return Boolean(this.gradeRead(sid)?.band?.fail);
            if (!single && this.values[sid][G] === AB) return false;
            return base.below.call(this, sid);
        },

        eitherBand(sid) {
            const g = this.gradeRead(sid);
            if (g) return g.band;
            if (this.hasGrade(sid) || !opt.converts) return null;
            return base.band.call(this, sid);
        },

        gradeText(sid) {
            return this.eitherBand(sid)?.grade ?? '—';
        },

        eitherNote(sid) {
            const g = this.gradeRead(sid);
            if (g) {
                const said = g.percent !== null ? opt.fromPercent.replace(':percent', g.percent).replace(':grade', g.band.grade) : '';
                return [said, g.band.remark ?? ''].filter((t) => t !== '').join(' · ');
            }
            if (this.hasGrade(sid) || !opt.converts) return '';
            const b = base.band.call(this, sid);
            return b ? opt.fromMarks.replace(':grade', b.grade) + (b.remark ? ' · ' + b.remark : '') : '';
        },

        remarkText(sid) {
            const b = this.eitherBand(sid);
            return b?.remark ?? '';
        },

        payloadFor(sid) {
            const row = base.payloadFor.call(this, sid);
            if (!single) return row;
            row.value = row[P];
            delete row[P];
            return row;
        },

        mapErrors(cells) {
            if (!single || !('value' in cells)) return cells;
            const out = { ...cells, [P]: cells.value };
            delete out.value;
            return out;
        },

        afterSaved(sid, saved) {
            if (this.dirty[sid] || saved.value === null || saved.value === undefined || saved.value === '') return;
            if (!single && !saved.direct) return;
            const cid = single ? P : G;
            if (String(this.values[sid][cid] ?? '') !== saved.value) this.values[sid][cid] = saved.value;
        },

        fillEmpty(cid) {
            const v = this.normal(this.fill[cid]);
            if (v === '' || this.readOnly) return;

            const col = this.cols.indexOf(cid);
            let count = 0;

            this.order.forEach((sid, r) => {
                const row = this.values[sid];
                if (String(row[cid] ?? '') !== '' || (!single && this.hasGrade(sid)) || !this.box(r, col)) return;
                row[cid] = v;
                this.check(sid, cid);
                this.dirty[sid] = true;
                count++;
            });

            this.fill[cid] = '';
            if (count) this.schedule(200);
        },

        fillMissed() {
            if (this.readOnly) return;
            let count = 0;

            this.missed.forEach((sid) => {
                if (!this.values[sid] || this.hasGrade(sid) || (!single && this.values[sid][G] === AB)) return;
                this.sat.forEach((cid) => {
                    if (String(this.values[sid][cid] ?? '') !== '') return;
                    this.values[sid][cid] = AB;
                    this.check(sid, cid);
                    this.dirty[sid] = true;
                    count++;
                });
            });

            if (count) this.schedule(200);
        },

        paste(event, row, col) {
            if (single) return base.paste.call(this, event, row, col);
            if (this.cols[col] === G) return;

            const before = {};
            this.order.forEach((sid) => { before[sid] = marksOf(this.values[sid]); });

            const all = this.cols;
            this.cols = marks;
            try {
                base.paste.call(this, event, row, col);
            } finally {
                this.cols = all;
            }

            this.order.forEach((sid) => {
                const r = this.values[sid];
                if (String(r[G] ?? '') !== '' && marksOf(r) !== before[sid] && hasMark(r)) {
                    r[G] = '';
                    this.dropErrors(sid, [G]);
                }
            });
        },
    });
})
