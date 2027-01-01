/*
 | One size check for every file box in the app (owner, 2026-11-12): a photo
 | (any image file) may be at most 2 MB and a PDF at most 3 MB. A bigger file
 | is stopped the moment it is picked - before Livewire or the screen's own
 | script sees it, so nothing is uploaded - the box is emptied, and the app's
 | own popup says which file and why.
 |
 | It listens on the document in the capture phase, so every <input
 | type="file"> is covered without touching a single screen, new ones too.
 | A video is checked only in a box that names its limit (data-video-max-bytes -
 | the Gallery's, from School details).
 | Other files (Excel, Word, JSON) are left to each screen's own limit.
 */

import { word } from './words';

const MB = 1024 * 1024;

export const IMAGE_MAX_BYTES = 2 * MB;
export const PDF_MAX_BYTES = 3 * MB;

const IMAGE_EXTENSIONS = /\.(jpe?g|png|webp|gif|bmp|avif|heic|heif|tiff?|svg)$/i;

function kindOf(file) {
    if (file.type === 'application/pdf' || /\.pdf$/i.test(file.name)) return 'pdf';
    if (file.type.startsWith('image/') || IMAGE_EXTENSIONS.test(file.name)) return 'image';
    if (file.type.startsWith('video/') || /\.mp4$/i.test(file.name)) return 'video';
    return null;
}

function sizeText(bytes) {
    return `${(bytes / MB).toFixed(1)} MB`;
}

/**
 | The first file in the list that is over its limit, or null. A box with its
 | own PDF limit (data-pdf-max-bytes - the E-library's, from its settings)
 | uses that in place of the 3 MB.
 */
export function tooBig(files, pdfMax = PDF_MAX_BYTES, imageMax = IMAGE_MAX_BYTES, videoMax = Infinity) {
    for (const file of files) {
        const kind = kindOf(file);
        if (kind === 'image' && file.size > imageMax) return { file, kind };
        if (kind === 'pdf' && file.size > pdfMax) return { file, kind };
        if (kind === 'video' && file.size > videoMax) return { file, kind };
    }
    return null;
}

export default function uploadSizeGuard() {
    document.addEventListener(
        'change',
        (event) => {
            const input = event.target;
            if (!(input instanceof HTMLInputElement) || input.type !== 'file') return;

            const ownPdfMax = Number(input.dataset.pdfMaxBytes || 0);
            // A box with its own photo limit (data-image-max-bytes - the
            // Gallery's, set on School details) uses that in place of 2 MB.
            const ownImageMax = Number(input.dataset.imageMaxBytes || 0);
            const ownVideoMax = Number(input.dataset.videoMaxBytes || 0);
            const found = tooBig(
                Array.from(input.files ?? []),
                ownPdfMax > 0 ? ownPdfMax : PDF_MAX_BYTES,
                ownImageMax > 0 ? ownImageMax : IMAGE_MAX_BYTES,
                ownVideoMax > 0 ? ownVideoMax : Infinity,
            );
            if (!found) return;

            // Nobody else hears this change: no upload starts, no preview shows.
            event.stopImmediatePropagation();
            input.value = '';

            const d = document.querySelector('[data-app-confirm]')?.dataset ?? {};
            const template = found.kind === 'video'
                ? input.dataset.videoTooBig
                : found.kind === 'pdf'
                ? (ownPdfMax > 0 ? input.dataset.pdfTooBig : null) ?? d.uploadPdfBody
                : (ownImageMax > 0 ? input.dataset.imageTooBig : null) ?? d.uploadImageBody;
            const message = (template ?? word(':name is :size. The limit is :max.'))
                .replace(':name', found.file.name)
                .replace(':size', sizeText(found.file.size));

            window.appConfirm({
                title: d.uploadTitle ?? word('This file is too big'),
                message,
                confirmLabel: d.uploadLabel ?? word('OK'),
                alert: true,
                danger: false,
            });
        },
        true,
    );
}
