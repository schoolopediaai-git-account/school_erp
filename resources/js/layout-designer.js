import { appConfirm, guardNavigation } from './app-confirm';

/**
 * Report layouts: the drag-and-drop designer (App\Livewire\Exams\ReportLayouts).
 *
 * The boxes live here, in millimetres from the page's top left - the unit the
 * printer reads - and are drawn at `scale` pixels a millimetre. Nothing goes
 * to the server until Save, which sends the whole list; the server's rules
 * (ReportLayoutService::saveFields) decide what is kept.
 *
 * A PDF is turned into one PNG a page right here with pdf.js, so the server
 * only ever stores pictures. pdf.js is loaded the first time a PDF is picked:
 * nobody else pays for it.
 */

const MM_PER_PT = 25.4 / 72;
const PX_PER_MM_AT_100 = 96 / 25.4;
const PDF_DPI = 150;

const round1 = (n) => Math.round(n * 10) / 10;

export default function layoutDesigner(config) {
    return {
        palette: config.palette,
        text: config.text,
        layoutId: config.state.id,
        paper: config.state.paper,
        pages: config.state.pages,
        // The space kept at the top of page 1 for the school letterhead (mm).
        letterheadMm: config.state.letterhead_mm || 0,
        fields: [],
        page: 0,
        selectedId: null,
        dirty: false,
        zoom: 'fit',
        snap: true,
        grid: false,
        scale: 2,
        saving: false,
        error: null,
        busy: null,
        replacing: null,
        dropping: false,
        drag: null,
        openGroups: {},
        // "Your own table": the field whose columns are open in the drawer, and the draft being built.
        columnsFor: null,
        draft: [],

        init() {
            this.load(config.state, true);
            Object.keys(this.palette.groups).forEach((g, i) => (this.openGroups[g] = i < 2));

            const viewport = this.$refs.viewport;
            this.observer = new ResizeObserver(() => this.fit());
            this.observer.observe(viewport);
            this.fit();

            this.onKey = (e) => this.key(e);
            this.onMove = (e) => this.pointerMove(e);
            this.onUp = () => this.pointerUp();
            this.onUnload = (e) => {
                if (this.dirty) {
                    e.preventDefault();
                    e.returnValue = '';
                }
            };
            // wire:navigate leaves without unloading the page - ask first, in
            // the app's dialog (app-confirm.js). Tab close / reload keeps the
            // browser's own beforeunload prompt above: it cannot be replaced.
            this.onNavigate = guardNavigation(() => this.dirty, () => this.text.leave);

            window.addEventListener('keydown', this.onKey);
            window.addEventListener('pointermove', this.onMove);
            window.addEventListener('pointerup', this.onUp);
            window.addEventListener('beforeunload', this.onUnload);
            document.addEventListener('livewire:navigate', this.onNavigate);
        },

        destroy() {
            this.observer?.disconnect();
            window.removeEventListener('keydown', this.onKey);
            window.removeEventListener('pointermove', this.onMove);
            window.removeEventListener('pointerup', this.onUp);
            window.removeEventListener('beforeunload', this.onUnload);
            document.removeEventListener('livewire:navigate', this.onNavigate);
        },

        /** The server's view of the layout. Unsaved boxes are kept over its fields. */
        load(state, first = false) {
            if (state.id !== this.layoutId) return;
            this.paper = state.paper;
            this.pages = state.pages;
            this.letterheadMm = state.letterhead_mm || 0;

            if (first || !this.dirty) {
                this.fields = (state.fields || []).map((f) => this.normalise(f));
            }

            if (this.page >= this.pages.length) this.page = Math.max(0, this.pages.length - 1);
            this.$nextTick(() => this.fit());
        },

        reloaded(state) {
            const before = this.pages.length;
            this.load(state);
            // Pages just added: show the first of them.
            if (this.pages.length > before) this.page = before;
            this.busy = null;
        },

        // ------------------------------------------------------------ the page

        get current() {
            return this.pages[this.page] || null;
        },

        /** The picture's shape is not the paper's: it prints stretched. */
        get stretched() {
            const p = this.current;
            if (!p || !p.width_px || !p.height_px) return false;

            return Math.abs(p.height_px / p.width_px / (this.paper.h / this.paper.w) - 1) > 0.03;
        },

        get pageW() {
            return this.paper.w * this.scale;
        },

        get pageH() {
            return this.paper.h * this.scale;
        },

        get pageFields() {
            return this.fields.filter((f) => f.page === this.page);
        },

        fit() {
            if (this.zoom !== 'fit') {
                this.scale = Number(this.zoom) * PX_PER_MM_AT_100;

                return;
            }

            const width = (this.$refs.viewport?.clientWidth || 600) - 32;
            this.scale = Math.max(0.8, width / this.paper.w);
        },

        setZoom(z) {
            this.zoom = z;
            this.fit();
        },

        gridStyle() {
            const five = 5 * this.scale;

            const line = 'rgba(var(--rgb-copper), 0.18) 1px, transparent 1px';

            // An object, not a string: a string would overwrite x-show's display.
            return { backgroundImage: `linear-gradient(to right, ${line}), linear-gradient(to bottom, ${line})`, backgroundSize: `${five}px ${five}px` };
        },

        // ----------------------------------------------------------- the boxes

        meta(key) {
            return this.palette.fields[key] || { label: key, type: 'text', exam: false, w: 30, h: 7 };
        },

        normalise(f) {
            const meta = this.meta(f.key);
            const options = Object.assign({}, this.defaultOptions(f.key), f.options || {});
            // A select holds strings: '' is "as entered".
            if (meta.number) options.decimals = options.decimals === null || options.decimals === undefined ? '' : String(options.decimals);
            if (meta.custom) {
                options.columns = (options.columns || []).map((c) => this.customColumn(c));
            }

            return {
                id: f.id || this.newId(),
                key: f.key,
                page: Number(f.page) || 0,
                x: Number(f.x) || 0,
                y: Number(f.y) || 0,
                w: Number(f.w) || meta.w,
                h: Number(f.h) || meta.h,
                size: Number(f.size) || 10,
                align: f.align || 'left',
                bold: !!f.bold,
                exam: meta.exam ? Number(f.exam) || 1 : null,
                options,
            };
        },

        defaultOptions(key) {
            const meta = this.meta(key);

            if (meta.type === 'label') return { text: this.text.labelDefault };
            if (meta.custom) {
                return {
                    columns: [this.customColumn({ source: 'subject' }), this.customColumn({ source: '1', value: 'total' }), this.customColumn({ source: '1', value: 'grade' })],
                    row_height: 6,
                    header: true,
                    parts_as_rows: false,
                    empty: '-',
                };
            }
            if (meta.type === 'table') {
                const cols = meta.columns || [];
                const wanted = ['subject', 'parts', 'total', 'grade'].filter((c) => cols.includes(c));
                const options = { columns: wanted.length ? wanted : cols.slice(), row_height: 6, header: true };
                if (meta.category) options.kind = Object.keys(this.palette.categories)[0] || '';
                if (meta.partRows) Object.assign(options, { parts_as_rows: false, empty: '-' });

                return options;
            }
            if (meta.date) return { format: 'd-m-Y' };
            if (meta.number) return meta.percent ? { decimals: '', percent_sign: false } : { decimals: '' };

            return {};
        },

        newId() {
            return 'f' + Math.random().toString(36).slice(2, 10);
        },

        get sel() {
            return this.fields.find((f) => f.id === this.selectedId) || null;
        },

        title(f) {
            const meta = this.meta(f.key);
            let label = meta.label;
            if (meta.type === 'label' && f.options.text) label = f.options.text;
            if (meta.category && f.options.kind) label += ' · ' + (this.palette.categories[f.options.kind] || f.options.kind);
            if (meta.exam) label += ' · ' + this.text.exam.replace(':n', f.exam);

            return label;
        },

        columnsOf(f) {
            if (this.meta(f.key).custom) return (f.options.columns || []).map((c) => this.customLabel(c));

            return (f.options.columns || []).map((c) => this.palette.columns[c] || c);
        },

        boxStyle(f) {
            const s = this.scale;
            // The label at the size it prints, never too small to read.
            const font = Math.max(9, f.size * MM_PER_PT * s);

            return `left:${f.x * s}px;top:${f.y * s}px;width:${f.w * s}px;height:${f.h * s}px;font-size:${font}px;text-align:${f.align};font-weight:${f.bold ? 600 : 400};`;
        },

        snapTo(n) {
            return this.snap ? Math.round(n) : round1(n);
        },

        clamp(f) {
            f.w = Math.min(Math.max(3, round1(f.w)), this.paper.w);
            f.h = Math.min(Math.max(3, round1(f.h)), this.paper.h);
            f.x = Math.min(Math.max(0, round1(f.x)), round1(this.paper.w - f.w));
            f.y = Math.min(Math.max(0, round1(f.y)), round1(this.paper.h - f.h));
        },

        place(key, x, y) {
            const meta = this.meta(key);
            const f = this.normalise({ key, page: this.page, x: this.snapTo(x), y: this.snapTo(y), w: meta.w, h: meta.h });
            this.clamp(f);
            this.fields.push(f);
            this.selectedId = f.id;
            this.touch();
            // Arrow keys move it straight away.
            this.$nextTick(() => this.$refs.page?.focus({ preventScroll: true }));
        },

        /** A palette button pressed (keyboard, or a tap): the value goes to the top left of the view. */
        add(key) {
            if (!this.current) return;
            const vp = this.$refs.viewport;
            this.place(key, (vp.scrollLeft + 24) / this.scale, (vp.scrollTop + 24) / this.scale);
        },

        paletteDrag(e, key) {
            e.dataTransfer.setData('text/x-layout-field', key);
            e.dataTransfer.effectAllowed = 'copy';
        },

        drop(e) {
            this.dropping = false;
            const key = e.dataTransfer.getData('text/x-layout-field');
            if (!key || !this.palette.fields[key]) return;
            const rect = this.$refs.page.getBoundingClientRect();
            this.place(key, (e.clientX - rect.left) / this.scale, (e.clientY - rect.top) / this.scale);
        },

        select(f) {
            this.selectedId = f ? f.id : null;
        },

        startMove(e, f, mode = 'move') {
            if (e.button !== 0) return;
            e.preventDefault();
            this.selectedId = f.id;
            this.drag = { id: f.id, mode, sx: e.clientX, sy: e.clientY, x: f.x, y: f.y, w: f.w, h: f.h, moved: false };
            this.$refs.page.focus({ preventScroll: true });
        },

        pointerMove(e) {
            const d = this.drag;
            if (!d) return;
            const f = this.fields.find((x) => x.id === d.id);
            if (!f) return;
            const dx = (e.clientX - d.sx) / this.scale;
            const dy = (e.clientY - d.sy) / this.scale;
            if (!d.moved && Math.abs(dx) + Math.abs(dy) < 0.3) return;
            d.moved = true;

            if (d.mode === 'move') {
                f.x = this.snapTo(d.x + dx);
                f.y = this.snapTo(d.y + dy);
            } else {
                f.w = this.snapTo(d.w + dx);
                f.h = this.snapTo(d.h + dy);
            }
            this.clamp(f);
        },

        pointerUp() {
            if (this.drag?.moved) this.touch();
            this.drag = null;
        },

        key(e) {
            const tag = (e.target.tagName || '').toLowerCase();
            if (['input', 'select', 'textarea', 'button'].includes(tag) && e.target !== this.$refs.page) return;
            if (!this.$root.isConnected || !this.$root.offsetParent) return;

            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                this.save();

                return;
            }

            const f = this.sel;
            if (!f) return;
            const step = e.shiftKey ? 5 : 0.5;
            const moves = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };

            if (moves[e.key]) {
                e.preventDefault();
                f.x += moves[e.key][0];
                f.y += moves[e.key][1];
                this.clamp(f);
                this.touch();
            } else if (e.key === 'Delete' || e.key === 'Backspace') {
                e.preventDefault();
                this.remove(f);
            } else if (e.key === 'Escape') {
                this.selectedId = null;
            }
        },

        remove(f) {
            this.fields = this.fields.filter((x) => x.id !== f.id);
            this.selectedId = null;
            this.touch();
        },

        duplicate(f) {
            const copy = JSON.parse(JSON.stringify(f));
            copy.id = this.newId();
            copy.y += f.h + 2;
            // A copy of an exam's value is most often the next exam's.
            if (copy.exam) copy.exam = Math.min(3, copy.exam + 1);
            this.clamp(copy);
            this.fields.push(copy);
            this.selectedId = copy.id;
            this.touch();
        },

        touch() {
            this.dirty = true;
            this.error = null;
        },

        /** A typed figure: kept on the page, and the box follows it. */
        typed(f) {
            ['x', 'y', 'w', 'h', 'size'].forEach((k) => (f[k] = Number(f[k]) || 0));
            f.size = Math.min(Math.max(6, f.size), 36);
            this.clamp(f);
            this.touch();
        },

        // ------------------------------------------------------------ columns

        allowedColumns(f) {
            return this.meta(f.key).columns || [];
        },

        toggleColumn(f, c) {
            const cols = f.options.columns || [];
            const at = cols.indexOf(c);
            const widths = this.hasWidths(f) ? [...f.options.widths] : null;

            if (at >= 0) {
                f.options.columns = cols.filter((x) => x !== c);
                widths?.splice(at, 1);
            } else {
                f.options.columns = [...cols, c];
                widths?.push(1);
            }

            if (widths) f.options.widths = widths;
            this.touch();
        },

        moveColumn(f, i, by) {
            const cols = [...f.options.columns];
            const j = i + by;
            if (j < 0 || j >= cols.length) return;
            [cols[i], cols[j]] = [cols[j], cols[i]];
            f.options.columns = cols;

            if (this.hasWidths(f)) {
                const widths = [...f.options.widths];
                [widths[i], widths[j]] = [widths[j], widths[i]];
                f.options.widths = widths;
            }
            this.touch();
        },

        // A column's share of the table's width - to line the columns up with
        // the rules printed on the card. None set: every column the same.
        hasWidths(f) {
            return Array.isArray(f.options.widths) && f.options.widths.length === (f.options.columns || []).length;
        },

        width(f, i) {
            if (this.meta(f.key).custom) {
                const c = f.options.columns[i] || {};

                return c.width || (c.source === 'subject' ? 3 : 1);
            }

            return this.hasWidths(f) ? f.options.widths[i] : 1;
        },

        setWidth(f, i, value) {
            const widths = this.hasWidths(f) ? [...f.options.widths] : f.options.columns.map(() => 1);
            widths[i] = Math.min(100, Math.max(0.1, Math.round((Number(value) || 1) * 10) / 10));
            f.options.widths = widths;
            this.touch();
        },

        // ------------------------------------------------- "Your own table"

        /** A column as the editor holds it: every key there, strings for the selects. */
        customColumn(c) {
            const source = String(c.source ?? 'subject');
            const values = this.valuesFor(source);
            const value = source === 'subject' ? '' : values.includes(c.value) ? c.value : values.includes('total') ? 'total' : values[0];

            return {
                source,
                value,
                header: c.header || '',
                width: c.width ? Number(c.width) : source === 'subject' ? 3 : 1,
                decimals: c.decimals === null || c.decimals === undefined ? '' : String(c.decimals),
            };
        },

        valuesFor(source) {
            if (source === 'subject') return [];

            return source === 'all' ? this.palette.allValues : this.palette.slotValues;
        },

        /** "Exam 2 · Theory M.M", or the heading the school typed. */
        customLabel(c) {
            if (c.header) return c.header;
            if (c.source === 'subject') return this.palette.sources.subject;

            return (this.palette.sources[c.source] || c.source) + ' · ' + (this.palette.values[c.value] || c.value);
        },

        openColumns(f) {
            this.columnsFor = f.id;
            this.draft = JSON.parse(JSON.stringify(f.options.columns || [])).map((c) => this.customColumn(c));
        },

        /** Cancel, the X, Escape, or a click beside the drawer: the draft is dropped. */
        closeColumns() {
            this.columnsFor = null;
            this.draft = [];
        },

        addDraftColumn() {
            if (this.draft.length >= this.palette.maxColumns) return;
            // The next column most often follows the last one's exam.
            const last = [...this.draft].reverse().find((c) => c.source !== 'subject');
            this.draft.push(this.customColumn({ source: last ? last.source : '1', value: 'total' }));
        },

        removeDraftColumn(i) {
            this.draft.splice(i, 1);
        },

        moveDraftColumn(i, by) {
            const j = i + by;
            if (j < 0 || j >= this.draft.length) return;
            [this.draft[i], this.draft[j]] = [this.draft[j], this.draft[i]];
        },

        /** A new source: its value kept when the source has it, else Total. */
        draftSource(c) {
            Object.assign(c, this.customColumn(c));
        },

        applyColumns() {
            const f = this.fields.find((x) => x.id === this.columnsFor);
            if (f && this.draft.length) {
                f.options.columns = this.draft.map((c) => this.customColumn(c));
                this.touch();
            }
            // The drawer slides away, then closeColumns() drops the draft.
        },

        get drawerField() {
            return this.fields.find((x) => x.id === this.columnsFor) || null;
        },

        // --------------------------------------------------------------- save

        async save() {
            if (this.saving) return false;
            this.saving = true;
            this.error = null;

            try {
                const result = await this.$wire.saveFields(JSON.parse(JSON.stringify(this.fields)));

                if (result && result.fields) {
                    this.fields = result.fields.map((f) => this.normalise(f));
                    this.dirty = false;
                    if (!this.sel) this.selectedId = null;

                    return true;
                }

                this.error = (result && result.error) || this.text.saveFailed;

                return false;
            } catch (e) {
                this.error = this.text.saveFailed;

                return false;
            } finally {
                this.saving = false;
            }
        },

        /** Page changes happen on the server; the boxes are saved first so none is lost. */
        async saved() {
            return !this.dirty || (await this.save());
        },

        async leave() {
            if (this.dirty && !(await appConfirm({ message: this.text.leave, leave: true }))) return;
            this.dirty = false;
            this.$wire.close();
        },

        // -------------------------------------------------------------- pages

        async pagesOp(method, ...args) {
            if (!(await this.saved())) return;
            this.busy = this.text.working;
            await this.$wire[method](...args);
            this.busy = null;
        },

        async removePage() {
            const count = this.pageFields.length;
            const ask = count ? this.text.removePageWith.replace(':n', this.page + 1).replace(':count', count) : this.text.removePage.replace(':n', this.page + 1);
            if (!(await appConfirm({ message: ask, danger: true, confirmLabel: this.text.remove }))) return;
            await this.pagesOp('removePage', this.page);
        },

        async movePage(by) {
            const to = this.page + by;
            if (to < 0 || to >= this.pages.length) return;
            await this.pagesOp('movePage', this.page, to);
            this.page = to;
        },

        choose(replace = null) {
            this.replacing = replace;
            this.$refs.file.multiple = replace === null;
            this.$refs.file.value = '';
            this.$refs.file.click();
        },

        async picked(e) {
            const chosen = Array.from(e.target.files || []);
            if (!chosen.length) return;
            if (!(await this.saved())) return;
            this.error = null;

            try {
                const files = [];

                for (const file of chosen) {
                    if (file.type === 'application/pdf' || /\.pdf$/i.test(file.name)) {
                        files.push(...(await this.renderPdf(file)));
                    } else if (/^image\/(png|jpeg)$/.test(file.type)) {
                        files.push(file);
                    } else {
                        this.error = this.text.badFile;

                        return;
                    }
                }

                if (this.replacing !== null) files.splice(1);
                await this.upload(files);
            } catch (err) {
                console.error(err);
                this.error = this.text.pdfFailed;
            } finally {
                this.busy = null;
            }
        },

        // The legacy build: the modern one needs a browser from 2026
        // (Map.getOrInsertComputed); a school's office PC is rarely that new.
        async renderPdf(file) {
            this.busy = this.text.readingPdf;
            const pdfjs = await import('pdfjs-dist/legacy/build/pdf.mjs');
            const worker = await import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?url');
            pdfjs.GlobalWorkerOptions.workerSrc = worker.default;

            const task = pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()) });
            const doc = await task.promise;
            // Only as many pages as the layout still has room for.
            const room = Math.max(0, config.maxPages - (this.replacing === null ? this.pages.length : 0));
            const count = Math.min(doc.numPages, this.replacing === null ? room : 1);
            const out = [];

            for (let n = 1; n <= count; n++) {
                this.busy = this.text.pdfPage.replace(':n', n).replace(':count', count);
                const page = await doc.getPage(n);
                const viewport = page.getViewport({ scale: PDF_DPI / 72 });
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(viewport.width);
                canvas.height = Math.round(viewport.height);
                const ctx = canvas.getContext('2d');
                // A PDF page has no background of its own: paper is white.
                ctx.fillStyle = 'white';
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                await page.render({ canvasContext: ctx, canvas, viewport }).promise;
                const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
                out.push(new File([blob], `${file.name.replace(/\.pdf$/i, '')}-page-${n}.png`, { type: 'image/png' }));
            }

            await task.destroy();
            if (this.replacing === null && doc.numPages > count) this.error = this.text.pdfTooLong.replace(':n', config.maxPages);

            return out;
        },

        upload(files) {
            return new Promise((resolve) => {
                this.busy = this.text.uploading.replace(':count', files.length);
                this.$wire.uploadMultiple(
                    'pageUploads',
                    files,
                    async () => {
                        this.busy = this.text.working;
                        const refused = await this.$wire.addPages(this.replacing);
                        if (refused) this.error = refused;
                        this.replacing = null;
                        resolve();
                    },
                    () => {
                        this.error = this.text.uploadFailed;
                        resolve();
                    },
                    (e) => {
                        this.busy = this.text.uploadingPct.replace(':pct', e.detail.progress);
                    },
                );
            });
        },
    };
}
