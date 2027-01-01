/**
 * The MP4 of a Gallery post (livewire/communication/gallery-form-mp4): plays
 * it in the preview, reads its width and height, takes one frame as its
 * picture, and sends them with the file. The server has no tool to look
 * inside a video, so the browser does.
 *
 * A linked video gives its frame only when its site allows other sites to
 * read it; without one the post simply has no picture.
 */
export default function mp4Picker({ saved, bad, badLink }) {
    let blobUrl = null;

    return {
        src: saved ?? null,
        uploading: false,
        progress: 0,
        problem: '',
        isFile: false,

        destroy() {
            if (blobUrl) URL.revokeObjectURL(blobUrl);
        },

        async pick(event) {
            const file = event.target.files?.[0];
            event.target.value = '';
            if (!file) return;

            if (blobUrl) URL.revokeObjectURL(blobUrl);
            blobUrl = URL.createObjectURL(file);
            this.problem = '';
            this.isFile = true;
            this.src = blobUrl;
            await this.$wire.set('mp4Poster', null, false);

            const seen = await look(blobUrl, false);
            if (!seen) {
                // A phone would not play it either: do not send it.
                this.src = null;
                this.problem = bad;
                return;
            }

            this.uploading = true;
            this.progress = 0;
            const done = () => {
                this.uploading = false;
            };
            this.$wire.upload('mp4', file, done, done, (e) => {
                this.progress = e.detail.progress;
            }, done);
            this.tell(seen);
        },

        async link(url) {
            const next = url || null;
            if (next === this.src) return;

            this.problem = '';
            this.isFile = false;
            this.src = next;
            if (!next) return;

            const seen = (await look(next, true)) ?? (await look(next, false));
            // Another link was typed meanwhile.
            if (seen && this.src === next) this.tell(seen);
        },

        tell({ width, height, picture }) {
            this.$wire.set('mp4Size', [width, height], false);
            if (picture) this.$wire.upload('mp4Poster', new File([picture], 'poster.jpg', { type: 'image/jpeg' }));
        },

        failed() {
            if (this.src && !this.isFile) this.problem = badLink;
        },
    };
}

/**
 * Open the video out of sight: its size and a frame from its first second.
 * null when it does not play within 15 seconds. `cross`: ask its site for
 * leave to read the frame; without that the picture stays null.
 */
function look(url, cross) {
    return new Promise((resolve) => {
        const video = document.createElement('video');
        let over = false;

        const end = (result) => {
            if (over) return;
            over = true;
            clearTimeout(timer);
            video.removeAttribute('src');
            video.load();
            resolve(result);
        };
        const timer = setTimeout(() => end(null), 15000);

        if (cross) video.crossOrigin = 'anonymous';
        video.muted = true;
        video.playsInline = true;
        video.preload = 'auto';
        video.addEventListener('error', () => end(null));
        video.addEventListener('loadeddata', () => {
            // Only sound: nothing to show.
            if (!video.videoWidth) return end(null);
            video.currentTime = Math.min(1, (video.duration || 0) / 4);
        });
        video.addEventListener('seeked', () => {
            const size = { width: video.videoWidth, height: video.videoHeight, picture: null };
            try {
                const scale = Math.min(1, 960 / Math.max(size.width, size.height));
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(size.width * scale);
                canvas.height = Math.round(size.height * scale);
                canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                canvas.toBlob((picture) => end({ ...size, picture }), 'image/jpeg', 0.85);
            } catch {
                end(size);
            }
        });
        video.src = url;
    });
}
