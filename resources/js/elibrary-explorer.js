/**
 * The folder tree of Manage E-library (smart-class-elibrary-plan.md 3.3,
 * E15.1), drawn like the left pane of a file explorer.
 *
 * The server sends the tree once, in the page (a JSON script tag), and again
 * as the elibrary-tree event after every change. It holds every class and
 * subject; a subject's chapters and topics come when it is unfolded
 * ($wire.loadBranch) or the search finds something in them
 * ($wire.searchTree). Folding and filtering happen here, with no request; a
 * click on a folder asks the server to open it (Manage::open), which moves
 * the address bar and the list on the right. Which folder is open is the
 * server's - read from $wire - so the address bar, the list and the tree
 * always agree.
 *
 * Keys, as in a file explorer: Up / Down move, Right unfolds (or steps into
 * the first folder inside), Left folds (or steps out to the parent), Home /
 * End, Enter opens.
 *
 * A node: { k: 'c5' | 's12' | 'h40' | 't77', type, id, name, pdfs, on, inside, kids,
 * loaded? (a subject: its chapters are in kids), icon? (a subject: { src, main, deep }) }.
 * The first row is the top of the tab ("Class subjects"), key 'top'.
 */
export default function elibraryExplorer() {
    return {
        nodes: [],
        parentOf: {},
        expanded: {},
        query: '',
        focusKey: null,
        pending: null,
        foldersOpen: false,

        init() {
            const data = this.$root.querySelector('script[data-elibrary-tree]');

            if (data) {
                this.setTree(JSON.parse(data.textContent || '[]'));
            }

            this.$watch('openKey', () => this.reveal());

            // Search the chapters and topics not loaded yet, a moment after the typing stops.
            let wait = null;
            this.$watch('query', (value) => {
                clearTimeout(wait);
                const words = String(value).trim();
                if (words.length < 2) return;
                wait = setTimeout(() => {
                    Promise.resolve(this.$wire.searchTree(words)).then((found) => this.graft(found || {}), () => {});
                }, 300);
            });
        },

        /** Chapters and topics from the server, put under their subjects. */
        graft(bySubject) {
            for (const [id, kids] of Object.entries(bySubject)) {
                const node = this.find('s' + id);
                if (!node) continue;
                node.kids = kids;
                node.loaded = true;
                this.index(kids, node.k);
            }
        },

        find(key, list = this.nodes) {
            for (const node of list) {
                if (node.k === key) return node;
                const found = this.find(key, node.kids);
                if (found) return found;
            }

            return null;
        },

        index(list, parent) {
            for (const node of list) {
                this.parentOf[node.k] = parent;
                this.index(node.kids, node.k);
            }
        },

        /** Has folders inside - loaded, or still on the server. */
        hasKids(node) {
            return node.kids.length > 0 || (node.type === 'subject' && !node.loaded && node.inside > 0);
        },

        /** A new tree from the server: what was unfolded stays unfolded. */
        setTree(nodes) {
            this.nodes = Array.isArray(nodes) ? nodes : [];
            this.parentOf = {};
            this.index(this.nodes, 'top');
            this.reveal();
        },

        /** The folder open on the right, as the server has it. */
        get openKey() {
            const w = this.$wire;

            if (w.topic) return 't' + w.topic;
            if (w.chapter) return 'h' + w.chapter;
            if (w.subject) return 's' + w.subject;
            if (w.class) return 'c' + w.class;

            return 'top';
        },

        /** Highlighted at once on a click, before the server has answered. */
        get selectedKey() {
            return this.pending ?? this.openKey;
        },

        /** The open folder and every folder above it are unfolded (a subject's chapters fetched if need be). */
        reveal() {
            let key = this.openKey;

            while (key && key !== 'top') {
                this.expanded[key] = true;
                this.load(this.find(key));
                key = this.parentOf[key];
            }
        },

        /** A subject's chapters and topics, from the server, the first time they are needed. */
        load(node) {
            if (!node || node.type !== 'subject' || node.loaded || node.loading || !(node.inside > 0)) return;

            node.loading = true;
            const done = () => { node.loading = false; };
            Promise.resolve(this.$wire.loadBranch(node.id)).then((kids) => {
                this.graft({ [node.id]: kids || [] });
                done();
            }, done);
        },

        get searching() {
            return this.query.trim() !== '';
        },

        isOpen(key) {
            return key === 'top' || this.searching || !!this.expanded[key];
        },

        toggle(key) {
            if (key === 'top') return;

            this.expanded[key] = !this.expanded[key];

            if (this.expanded[key]) {
                this.load(this.find(key));
            }
        },

        /**
         * The rows on show, top to bottom. While searching: the folders whose
         * name has the words, and the folders above them (to show where they
         * are); everything on show is unfolded.
         */
        get rows() {
            const q = this.query.trim().toLowerCase();
            let keep = null;

            if (q) {
                keep = new Set(['top']);
                const find = (list) => {
                    for (const node of list) {
                        if (String(node.name).toLowerCase().includes(q)) {
                            let key = node.k;
                            while (key && !keep.has(key)) {
                                keep.add(key);
                                key = this.parentOf[key];
                            }
                        }
                        find(node.kids);
                    }
                };
                find(this.nodes);
            }

            const out = [{ k: 'top', n: { k: 'top', type: 'top', kids: this.nodes, pdfs: 0, on: true }, level: 1, hit: false }];
            const walk = (list, level) => {
                for (const node of list) {
                    if (keep && !keep.has(node.k)) continue;
                    out.push({ k: node.k, n: node, level, hit: !!q && String(node.name).toLowerCase().includes(q) });
                    if (this.hasKids(node) && this.isOpen(node.k)) {
                        walk(node.kids, level + 1);
                    }
                }
            };
            walk(this.nodes, 2);

            return out;
        },

        get matchCount() {
            return this.rows.filter((row) => row.hit).length;
        },

        /** The row that takes Tab: the one last moved to, else the open one. */
        get tabKey() {
            const rows = this.rows;

            for (const key of [this.focusKey, this.selectedKey]) {
                if (key && rows.some((row) => row.k === key)) return key;
            }

            return 'top';
        },

        /** Open a folder on the right. */
        choose(row) {
            this.focusKey = row.k;
            this.foldersOpen = false;

            if (row.k === this.openKey) return;

            this.pending = row.k;
            const done = () => { this.pending = null; };
            const call = row.k === 'top' ? this.$wire.openTop() : this.$wire.open(row.n.type, row.n.id);

            Promise.resolve(call).then(done, done);
        },

        /** Move the keyboard focus to a row of the tree that had the key press. */
        focusRow(tree, key) {
            this.focusKey = key;
            this.$nextTick(() => tree.querySelector(`[data-key="${key}"]`)?.focus());
        },

        keydown(event) {
            const rows = this.rows;
            const at = rows.findIndex((row) => row.k === (this.focusKey ?? this.selectedKey));
            const row = rows[at];
            const tree = event.currentTarget;

            if (!row) return;

            const go = (index) => {
                event.preventDefault();
                const next = rows[Math.max(0, Math.min(rows.length - 1, index))];
                if (next) this.focusRow(tree, next.k);
            };

            switch (event.key) {
                case 'ArrowDown':
                    go(at + 1);
                    break;
                case 'ArrowUp':
                    go(at - 1);
                    break;
                case 'Home':
                    go(0);
                    break;
                case 'End':
                    go(rows.length - 1);
                    break;
                case 'ArrowRight':
                    event.preventDefault();
                    if (this.hasKids(row.n) && !this.isOpen(row.k)) {
                        this.toggle(row.k);
                    } else if (row.n.kids.length) {
                        go(at + 1);
                    }
                    break;
                case 'ArrowLeft':
                    event.preventDefault();
                    if (this.hasKids(row.n) && this.isOpen(row.k) && row.k !== 'top' && !this.searching) {
                        this.toggle(row.k);
                    } else if (this.parentOf[row.k]) {
                        this.focusRow(tree, this.parentOf[row.k]);
                    }
                    break;
                case 'Enter':
                case ' ':
                    event.preventDefault();
                    this.choose(row);
                    break;
            }
        },
    };
}
