/**
 * E-library: the full page PDF viewer (smart-class-elibrary-plan.md 9.3; E7.6).
 *
 * pdf.js (pdfjs-dist, the legacy build so mid-range Android browsers manage
 * it) reads the PDF from the file route in one request - no range reads, so
 * the open log sees one open - and draws the pages one under the other.
 * A page is drawn only when it scrolls near the screen, so a 300-page book
 * opens as fast as a 3-page one; pages far away are let go again.
 *
 * Page number box, zoom out / fit to width / zoom in, and the arrow and
 * +/- keys. Download and Print exist only when the page put them there
 * (E-library settings: allow download).
 */
import * as pdfjs from 'pdfjs-dist/legacy/build/pdf.mjs';
import workerUrl from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?url';
import { word } from './words';

pdfjs.GlobalWorkerOptions.workerSrc = workerUrl;

const ZOOMS = [0.5, 0.75, 1, 1.25, 1.5, 2, 2.5, 3];
/** How far outside the screen a page is still drawn, in pixels. */
const NEAR = 1200;

function start(root) {
    const text = JSON.parse(root.dataset.text || '{}');
    const scroller = root.querySelector('[data-scroller]');
    const holder = root.querySelector('[data-pages]');
    const loading = root.querySelector('[data-loading]');
    const errorBox = root.querySelector('[data-error]');
    const pageInput = root.querySelector('[data-page-input]');
    const pageCount = root.querySelector('[data-page-count]');
    const zoomLabel = root.querySelector('[data-zoom-label]');
    const zoomOut = root.querySelector('[data-zoom="out"]');
    const zoomIn = root.querySelector('[data-zoom="in"]');

    let pdf = null;
    let zoom = 1; // 1 = the page as wide as the screen allows
    const slots = []; // { el, canvas, n, ratio, drawnAt, task }

    const fail = () => {
        loading.hidden = true;
        holder.hidden = true;
        errorBox.hidden = false;
        errorBox.querySelector('[data-error-text]').textContent = text.failed || '';
    };

    /** The page's width on screen at the current zoom, in CSS pixels. */
    const pageWidth = () => {
        const room = Math.max(200, scroller.clientWidth - 16);
        const fit = Math.min(room, 960);

        return Math.round(fit * zoom);
    };

    const sizeSlot = (slot) => {
        const w = pageWidth();
        slot.el.style.width = `${w}px`;
        slot.el.style.height = `${Math.round(w * slot.ratio)}px`;
    };

    const release = (slot) => {
        slot.task?.cancel();
        slot.task = null;
        if (slot.canvas) {
            slot.canvas.width = 0;
            slot.canvas.height = 0;
            slot.canvas.remove();
            slot.canvas = null;
        }
        slot.drawnAt = null;
    };

    const draw = async (slot) => {
        const w = pageWidth();
        if (slot.drawnAt === w || slot.task) return;

        const page = await pdf.getPage(slot.n);
        const natural = page.getViewport({ scale: 1 });
        slot.ratio = natural.height / natural.width;
        sizeSlot(slot);

        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        const viewport = page.getViewport({ scale: (w / natural.width) * dpr });
        const canvas = document.createElement('canvas');
        canvas.width = Math.floor(viewport.width);
        canvas.height = Math.floor(viewport.height);
        canvas.className = 'block h-full w-full';
        canvas.setAttribute('aria-hidden', 'true');

        slot.task = page.render({ canvas, canvasContext: canvas.getContext('2d'), viewport });
        try {
            await slot.task.promise;
        } catch (e) {
            if (e?.name !== 'RenderingCancelledException') console.error(e);
            slot.task = null;
            return;
        }
        slot.task = null;

        slot.canvas?.remove();
        slot.canvas = canvas;
        slot.el.appendChild(canvas);
        slot.drawnAt = w;
        loading.hidden = true;
    };

    /** Draw the pages near the screen, let go of the far ones, and note the page in view. */
    const refresh = () => {
        const top = scroller.scrollTop;
        const bottom = top + scroller.clientHeight;
        const middle = top + scroller.clientHeight / 3;
        let current = 1;

        for (const slot of slots) {
            const y = slot.el.offsetTop;
            const h = slot.el.offsetHeight;
            if (y <= middle) current = slot.n;

            if (y + h >= top - NEAR && y <= bottom + NEAR) {
                draw(slot);
            } else if (slot.canvas && (y + h < top - NEAR * 3 || y > bottom + NEAR * 3)) {
                release(slot);
            }
        }

        if (document.activeElement !== pageInput) pageInput.value = String(current);
    };

    let ticking = false;
    const onScroll = () => {
        if (ticking) return;
        ticking = true;
        requestAnimationFrame(() => {
            ticking = false;
            refresh();
        });
    };

    const goTo = (n) => {
        const slot = slots[Math.min(Math.max(1, n), slots.length) - 1];
        if (slot) scroller.scrollTop = slot.el.offsetTop - 8;
    };

    const setZoom = (next) => {
        // Keep the same spot of the same page in view across the change.
        const before = scroller.scrollHeight || 1;
        const share = scroller.scrollTop / before;

        zoom = next;
        zoomLabel.textContent = `${Math.round(zoom * 100)}%`;
        zoomOut.disabled = zoom <= ZOOMS[0];
        zoomIn.disabled = zoom >= ZOOMS[ZOOMS.length - 1];

        for (const slot of slots) {
            sizeSlot(slot);
            slot.drawnAt = null;
        }
        scroller.scrollTop = share * scroller.scrollHeight;
        refresh();
    };

    const step = (dir) => {
        const i = ZOOMS.findIndex((z) => z >= zoom - 0.001);
        const next = dir > 0 ? ZOOMS[Math.min(ZOOMS.length - 1, (ZOOMS[i] > zoom ? i : i + 1))] : ZOOMS[Math.max(0, i - 1)];
        if (next !== undefined && next !== zoom) setZoom(next);
    };

    zoomOut.addEventListener('click', () => step(-1));
    zoomIn.addEventListener('click', () => step(1));
    root.querySelector('[data-zoom="fit"]').addEventListener('click', () => setZoom(1));

    pageInput.addEventListener('change', () => goTo(parseInt(pageInput.value, 10) || 1));
    pageInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            goTo(parseInt(pageInput.value, 10) || 1);
            pageInput.blur();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.target instanceof HTMLInputElement || e.ctrlKey || e.metaKey || e.altKey) return;
        const current = parseInt(pageInput.value, 10) || 1;
        if (e.key === 'PageDown' || e.key === 'ArrowRight') { goTo(current + 1); e.preventDefault(); }
        if (e.key === 'PageUp' || e.key === 'ArrowLeft') { goTo(current - 1); e.preventDefault(); }
        if (e.key === '+' || e.key === '=') step(1);
        if (e.key === '-') step(-1);
    });

    scroller.addEventListener('scroll', onScroll, { passive: true });

    let resizeTimer = null;
    window.addEventListener('resize', () => {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(() => setZoom(zoom), 150);
    });

    // Print: the same PDF in a hidden frame, printed by the browser's own PDF reader.
    root.querySelector('[data-print]')?.addEventListener('click', () => {
        let frame = document.getElementById('elibrary-print-frame');
        if (!frame) {
            frame = document.createElement('iframe');
            frame.id = 'elibrary-print-frame';
            frame.className = 'hidden';
            frame.title = text.printing || '';
            document.body.appendChild(frame);
            frame.addEventListener('load', () => {
                try {
                    frame.contentWindow.focus();
                    frame.contentWindow.print();
                } catch {
                    window.open(root.dataset.file, '_blank', 'noopener');
                }
            });
            frame.src = root.dataset.file;
        } else {
            frame.contentWindow?.print();
        }
    });

    const task = pdfjs.getDocument({
        url: root.dataset.file,
        withCredentials: true,
        disableRange: true,
        disableStream: true,
        disableAutoFetch: true,
        isEvalSupported: false,
    });

    task.promise.then(async (doc) => {
        pdf = doc;
        const first = await pdf.getPage(1);
        const v = first.getViewport({ scale: 1 });
        const ratio = v.height / v.width;

        pageInput.max = String(pdf.numPages);
        pageCount.textContent = (text.pageOf || word('of :count')).replace(':count', pdf.numPages);

        for (let n = 1; n <= pdf.numPages; n++) {
            const el = document.createElement('div');
            el.className = 'relative shrink-0 bg-white';
            el.dataset.page = String(n);
            el.setAttribute('role', 'img');
            el.setAttribute('aria-label', `${n} / ${pdf.numPages}`);
            holder.appendChild(el);
            const slot = { el, canvas: null, n, ratio, drawnAt: null, task: null };
            slots.push(slot);
            sizeSlot(slot);
        }

        setZoom(1);
        root.dataset.ready = String(pdf.numPages);
    }).catch((e) => {
        console.error(e);
        fail();
    });

}

const root = document.getElementById('elibrary-viewer');
if (root) start(root);
