/*
 | Upload book zip on Manage E-library (docs/design/elibrary-flipbook-plan.md
 | 5.2, 7, 14.3).
 |
 | The zip is opened here, in the browser (fflate), and checked against the
 | book zip format before anything is sent:
 |
 |   book.json  ·  cover.webp (optional)  ·  pages/0001.webp … pages/NNNN.webp
 |
 | Anything else - a PDF inside, another folder, a "..", a page that is not
 | really WebP, a gap in the numbers, too many pages, a page over the size,
 | a broken book.json - refuses the whole zip. The reason, naming the file,
 | goes to the Livewire component (showBookProblem), which shows it in the
 | app's own centred box. Nothing is uploaded then.
 |
 | A good zip goes up through the JSON routes of plan 14.3:
 |   new book     POST books                  -> {document_id, page_count, missing}
 |   Add pages    POST books/{id}/parts       -> {first_page, missing}
 |   Continue     GET  books/{id}/status      -> {status, page_count, missing}
 | and then the missing pages, at most 10 a request, POST books/{id}/pages
 | (pages[<page_no>]) -> {received, missing, status}. A batch that fails on
 | the way is tried again twice; a 422 stops with its message. Cancel stops;
 | the book keeps "uploading" and its row offers Continue upload, which sends
 | only the pages the server still lacks. When none is left, Livewire is told
 | (bookUploaded) and moves on to Check contents.
 |
 | fflate is loaded only when a zip is picked, so no other page carries it.
 | The zip's bytes stay outside Alpine's reactive state.
 */

const PAGE_NAME = /^pages\/(\d{4})\.webp$/;
const PER_REQUEST = 10;
const TRIES = 3;
const CHECK_CHUNK = 25;

/** Thrown for a reason the person must read; it stops the work. */
class Refusal extends Error {}

function fill(text, values) {
    return Object.entries(values).reduce((out, [key, value]) => out.replaceAll(':' + key, String(value)), String(text ?? ''));
}

function sizeLabel(bytes) {
    if (bytes >= 1024 * 1024) return (bytes / (1024 * 1024)).toFixed(1).replace(/\.0$/, '') + ' MB';
    return Math.max(1, Math.round(bytes / 1024)) + ' KB';
}

function pageName(n) {
    return 'pages/' + String(n).padStart(4, '0') + '.webp';
}

/** RIFF....WEBP - a real WebP, whatever the file is called. */
export function isWebp(bytes) {
    if (!bytes || bytes.length < 12) return false;
    const tag = (from) => String.fromCharCode(bytes[from], bytes[from + 1], bytes[from + 2], bytes[from + 3]);
    return tag(0) === 'RIFF' && tag(8) === 'WEBP';
}

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * The zip's list of files, checked by name, folder and size (plan 7).
 * Returns the page count and book.json / cover.webp, unpacked.
 */
export function checkListing(entries, { maxPages, maxPageBytes, maxBatchBytes = null, words }) {
    const pages = new Map();
    let book = null;
    let cover = false;

    for (const entry of entries) {
        const name = entry.name;
        const parts = name.split('/');

        if (name.includes('\\') || name.startsWith('/') || parts.includes('..') || parts.includes('.')) {
            throw new Refusal(fill(words.badPath, { name }));
        }

        if (name.endsWith('/')) {
            if (name === 'pages/') continue;
            throw new Refusal(fill(words.badFolder, { name }));
        }

        if (name === 'book.json') {
            if (book) throw new Refusal(fill(words.twice, { name }));
            book = entry;
            continue;
        }

        if (name === 'cover.webp') {
            if (cover) throw new Refusal(fill(words.twice, { name }));
            cover = true;
            continue;
        }

        const match = name.match(PAGE_NAME);

        if (!match) {
            if (/\.pdf$/i.test(name)) throw new Refusal(fill(words.pdfInside, { name }));
            if (parts.length > 1 && parts[0] !== 'pages') throw new Refusal(fill(words.badFolder, { name: parts[0] + '/' }));
            throw new Refusal(fill(words.notAllowed, { name }));
        }

        const n = Number(match[1]);
        if (n < 1) throw new Refusal(fill(words.badNumber, { name }));
        if (pages.has(n)) throw new Refusal(fill(words.twice, { name }));
        if (entry.size > maxPageBytes) {
            throw new Refusal(fill(words.pageTooBig, { name, size: sizeLabel(entry.size), max: sizeLabel(maxPageBytes) }));
        }
        // One page alone over what this server takes in one request can never be sent.
        if (maxBatchBytes && entry.size > maxBatchBytes) {
            throw new Refusal(fill(words.pageOverServer, { name, size: sizeLabel(entry.size), max: sizeLabel(maxBatchBytes) }));
        }
        pages.set(n, entry);
    }

    if (!book) throw new Refusal(words.noBookJson);
    if (pages.size === 0) throw new Refusal(words.noPages);
    if (pages.size > maxPages) throw new Refusal(fill(words.tooManyPages, { count: pages.size, max: maxPages }));

    for (let n = 1; n <= pages.size; n++) {
        if (!pages.has(n)) throw new Refusal(fill(words.gap, { name: pageName(n) }));
    }

    const sizes = new Map([...pages].map(([n, entry]) => [n, entry.size]));

    return { pageCount: pages.size, hasCover: cover, sizes };
}

/**
 * The next batch of pages to send: at most PER_REQUEST pages and, when the
 * server has a limit, at most maxBatchBytes together (PHP's post_max_size is
 * often 8 MB: ten 1 MB pages would not fit). Always at least one page.
 */
export function nextBatch(left, sizeOf, maxBatchBytes) {
    const batch = [];
    let bytes = 0;

    for (const n of left) {
        if (batch.length >= PER_REQUEST) break;
        const size = sizeOf(n);
        if (maxBatchBytes && batch.length > 0 && bytes + size > maxBatchBytes) break;
        batch.push(n);
        bytes += size;
    }

    return batch;
}

/** book.json, as plan 7 has it. Returns the cleaned book or throws a Refusal. */
export function checkBookJson(text, pageCount, words) {
    let book;
    try {
        book = JSON.parse(text);
    } catch {
        throw new Refusal(words.badJson);
    }

    if (!book || typeof book !== 'object' || Array.isArray(book)) throw new Refusal(words.badJson);
    if (book.format !== 'school-erp-book') throw new Refusal(words.badFormat);
    if (book.version !== 1) throw new Refusal(fill(words.badVersion, { version: JSON.stringify(book.version ?? null) }));

    for (const key of ['title', 'author', 'language']) {
        if (book[key] !== undefined && book[key] !== null && typeof book[key] !== 'string') {
            throw new Refusal(fill(words.badField, { field: key }));
        }
    }

    const contentsPages = book.contents_pages ?? [];
    if (!Array.isArray(contentsPages)) throw new Refusal(fill(words.badField, { field: 'contents_pages' }));
    for (const page of contentsPages) {
        if (!Number.isInteger(page) || page < 1 || page > pageCount) {
            throw new Refusal(fill(words.contentsPagePast, { page: JSON.stringify(page), last: pageCount }));
        }
    }

    const contents = book.contents ?? [];
    if (!Array.isArray(contents)) throw new Refusal(fill(words.badField, { field: 'contents' }));
    contents.forEach((line, i) => {
        const at = i + 1;
        if (!line || typeof line !== 'object' || typeof line.title !== 'string' || line.title.trim() === '') {
            throw new Refusal(fill(words.lineNoTitle, { line: at }));
        }
        if (!Number.isInteger(line.page) || line.page < 1 || line.page > pageCount) {
            throw new Refusal(fill(words.linePagePast, { line: at, title: line.title.trim(), page: JSON.stringify(line.page ?? null), last: pageCount }));
        }
        if (line.level !== undefined && line.level !== 1 && line.level !== 2) {
            throw new Refusal(fill(words.lineLevel, { line: at, title: line.title.trim() }));
        }
    });

    return {
        title: (book.title ?? '').trim(),
        author: (book.author ?? '').trim(),
        language: (book.language ?? '').trim(),
    };
}

/**
 * Alpine component behind the Upload book zip drawer. `config` comes from
 * the page (manage-book-drawers): mode new | resume | part, the book (for
 * resume and part), where a new book goes, the URLs, the limits and the words.
 */
export default function elibraryBookUpload(config) {
    // Outside Alpine's reach: a zip can be a few hundred MB.
    let zipBytes = null;
    let zipSizes = new Map();
    let zipCover = null;
    let zipBookText = null;
    let unzipSync = null;
    let controller = null;

    const words = config.words;

    return {
        mode: config.mode,
        step: 'pick', // pick | checking | ready | sending | done
        fileName: '',
        checked: 0,
        pageCount: 0,
        meta: { title: '', author: '', language: '' },
        readers: { ...config.readers },
        done: 0,
        total: 0,
        documentId: config.documentId ?? null,
        note: '',
        problem: '',

        init() {
            this.leaveGuard = (event) => {
                if (this.step !== 'sending') return;
                event.preventDefault();
                event.returnValue = '';
            };
            window.addEventListener('beforeunload', this.leaveGuard);
        },

        destroy() {
            window.removeEventListener('beforeunload', this.leaveGuard);
            controller?.abort();
            zipBytes = zipCover = zipBookText = null;
        },

        get progressText() {
            return fill(words.progress, { done: this.done, total: this.total });
        },

        get percent() {
            return this.total === 0 ? 0 : Math.round((this.done / this.total) * 100);
        },

        /** Say why the zip is refused - in the app's centred box - and start over. */
        refuse(message) {
            zipBytes = zipCover = zipBookText = null;
            this.step = 'pick';
            this.fileName = '';
            this.problem = message;
            if (this.$refs.zip) this.$refs.zip.value = '';
            this.$wire.showBookProblem(message);
        },

        async pick(event) {
            const file = event.target.files?.[0];
            this.problem = '';
            this.note = '';
            if (!file) return;

            if (!/\.zip$/i.test(file.name)) {
                this.refuse(fill(words.notZip, { name: file.name }));
                return;
            }

            this.step = 'checking';
            this.fileName = file.name;
            this.checked = 0;

            try {
                await this.open(file);
                this.step = 'ready';
            } catch (error) {
                if (error instanceof Refusal) {
                    this.refuse(error.message);
                } else {
                    console.error(error);
                    this.refuse(fill(words.cannotOpen, { name: file.name }));
                }
            }
        },

        async open(file) {
            unzipSync ??= (await import('fflate')).unzipSync;
            const bytes = new Uint8Array(await file.arrayBuffer());

            // First pass: the list of files, unpacking only book.json and cover.webp.
            const entries = [];
            let found;
            try {
                found = unzipSync(bytes, {
                    filter: (entry) => {
                        entries.push({ name: entry.name, size: entry.originalSize });
                        return entry.name === 'book.json' || entry.name === 'cover.webp';
                    },
                });
            } catch {
                throw new Refusal(fill(words.cannotOpen, { name: file.name }));
            }

            const { pageCount, hasCover, sizes } = checkListing(entries, {
                maxPages: config.maxPages,
                maxPageBytes: config.maxPageBytes,
                maxBatchBytes: config.maxBatchBytes,
                words,
            });

            const bookText = new TextDecoder('utf-8').decode(found['book.json']);
            const meta = checkBookJson(bookText, pageCount, words);

            if (hasCover && !isWebp(found['cover.webp'])) throw new Refusal(fill(words.notWebp, { name: 'cover.webp' }));

            // Every page by its bytes, a few at a time so the page stays alive.
            this.pageCount = pageCount;
            for (let from = 1; from <= pageCount; from += CHECK_CHUNK) {
                const names = new Set();
                for (let n = from; n < Math.min(from + CHECK_CHUNK, pageCount + 1); n++) names.add(pageName(n));
                const files = unzipSync(bytes, { filter: (entry) => names.has(entry.name) });
                for (const name of names) {
                    if (!isWebp(files[name])) throw new Refusal(fill(words.notWebp, { name }));
                }
                this.checked = Math.min(from + CHECK_CHUNK - 1, pageCount);
                await wait(0);
            }

            zipBytes = bytes;
            zipSizes = sizes;
            zipBookText = bookText;
            zipCover = hasCover ? found['cover.webp'] : null;

            if (this.mode === 'new') {
                this.meta = { ...meta };
            }
        },

        /** Upload: start (or find) the book, then send what the server lacks. */
        async send() {
            if (this.step !== 'ready' || !zipBytes) return;
            this.note = '';

            if (this.mode === 'new') {
                if (this.meta.title.trim() === '') {
                    this.note = words.needTitle;
                    return;
                }
                if (!this.readers.for_staff && !this.readers.for_parents && !this.readers.for_students) {
                    this.note = words.needReaders;
                    return;
                }
            }

            this.step = 'sending';
            controller = new AbortController();

            try {
                let missing;
                let offset = 0;

                if (this.mode === 'new') {
                    const form = new FormData();
                    const target = config.target ?? {};
                    form.append('subject_id', target.subject_id ?? '');
                    form.append('chapter_id', target.chapter_id ?? '');
                    form.append('topic_id', target.topic_id ?? '');
                    form.append('title', this.meta.title.trim());
                    form.append('author', this.meta.author.trim());
                    form.append('language', this.meta.language.trim());
                    for (const key of ['for_staff', 'for_parents', 'for_students']) form.append(key, this.readers[key] ? '1' : '0');
                    form.append('page_count', String(this.pageCount));
                    form.append('book', zipBookText);
                    const picked = this.$refs.cover?.files?.[0];
                    if (picked) form.append('cover', picked);
                    else if (zipCover) form.append('cover', new Blob([zipCover], { type: 'image/webp' }), 'cover.webp');

                    const reply = await this.request('POST', config.urls.start, form);
                    this.documentId = reply.document_id;
                    // The book exists now: Upload again only sends what is missing.
                    this.mode = 'resume';
                    this.total = reply.page_count;
                    missing = reply.missing ?? [];
                } else if (this.mode === 'part') {
                    const form = new FormData();
                    form.append('page_count', String(this.pageCount));
                    form.append('book', zipBookText);
                    const reply = await this.request('POST', this.url(config.urls.parts), form);
                    offset = reply.first_page - 1;
                    missing = reply.missing ?? [];
                    // The part is added now: Upload again only sends what is missing.
                    this.mode = 'resume';
                    this.total = offset + this.pageCount;
                } else {
                    const reply = await this.request('GET', this.url(config.urls.status));
                    missing = reply.missing ?? [];
                    this.total = reply.page_count;
                    // The zip is the book's last part: the whole book (offset 0) or the part added last.
                    offset = reply.page_count - this.pageCount;
                    if (offset < 0 || missing.some((n) => n <= offset)) {
                        throw new Refusal(fill(words.notSameZip, { pages: this.pageCount, total: reply.page_count }));
                    }
                }

                this.done = this.total - missing.length;
                await this.sendPages(missing, offset);

                this.step = 'done';
                zipBytes = zipCover = zipBookText = null;
                this.$wire.bookUploaded(this.documentId);
            } catch (error) {
                if (error?.name === 'AbortError') return;
                this.step = 'ready';
                const message = error instanceof Refusal ? error.message : words.network;
                if (!(error instanceof Refusal)) console.error(error);
                this.problem = message;
                this.$wire.showBookProblem(message);
            } finally {
                controller = null;
            }
        },

        async sendPages(missing, offset) {
            let left = [...missing].sort((a, b) => a - b);

            while (left.length > 0) {
                const batch = nextBatch(left, (n) => zipSizes.get(n - offset) ?? 0, config.maxBatchBytes);
                const names = new Map(batch.map((n) => [pageName(n - offset), n]));
                const files = unzipSync(zipBytes, { filter: (entry) => names.has(entry.name) });

                const form = new FormData();
                for (const [name, n] of names) {
                    if (!files[name]) throw new Refusal(fill(words.notSameZip, { pages: this.pageCount, total: this.total }));
                    form.append(`pages[${n}]`, new Blob([files[name]], { type: 'image/webp' }), name.slice(6));
                }

                const reply = await this.request('POST', this.url(config.urls.pages), form, true);
                const still = new Set(reply.missing ?? []);
                this.done = this.total - still.size;

                // Pages the server still lacks that this batch carried: it did not take them.
                if (batch.some((n) => still.has(n))) throw new Refusal(words.notTaken);
                left = left.filter((n) => still.has(n) && !batch.includes(n));
            }
        },

        url(template) {
            return template.replace('__ID__', String(this.documentId));
        },

        /** One JSON request; a page batch is tried up to three times on a network or server fault. */
        async request(method, url, body = null, retry = false) {
            const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

            for (let attempt = 1; ; attempt++) {
                let response;
                try {
                    response = await fetch(url, {
                        method,
                        body,
                        signal: controller?.signal,
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
                    });
                } catch (error) {
                    if (error?.name === 'AbortError') throw error;
                    if (retry && attempt < TRIES) {
                        await wait(1000 * attempt * attempt);
                        continue;
                    }
                    throw new Refusal(words.network);
                }

                if (response.ok) return response.json();

                const reply = await response.json().catch(() => ({}));
                if (response.status === 422) throw new Refusal(reply.message || words.refused);
                if (response.status === 419) throw new Refusal(words.expired);
                if (response.status === 403) throw new Refusal(words.forbidden);
                if (response.status === 404) throw new Refusal(words.gone);
                if (response.status === 413) throw new Refusal(words.tooLarge);

                if (retry && attempt < TRIES) {
                    await wait(1000 * attempt * attempt);
                    continue;
                }
                throw new Refusal(words.server);
            }
        },

        /** Cancel: stop sending. A started book keeps its pages; Continue upload finishes it. */
        cancel() {
            const started = this.step === 'sending' && this.documentId !== null;
            controller?.abort();
            if (started) {
                this.step = 'ready';
                this.$wire.bookStopped(this.documentId);
            } else {
                this.$wire.closeDrawer();
            }
        },
    };
}
