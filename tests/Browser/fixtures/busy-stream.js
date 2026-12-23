// BusyOverlayTest: wrap the next Livewire "check" answer in a stream, the
// shape App\Support\Progress\ProgressStream sends - three progress messages
// 700 ms apart, then the server's real answer - so Livewire's own stream
// reader and hook hand them to <x-busy-overlay>. Records what the cover
// showed after each message in window.__busySeen.
window.__busyStream = (steps) => {
    const overlay = document.querySelector('[data-busy-overlay]');
    const id = overlay.closest('[wire\\:id]').getAttribute('wire:id');
    const messages = [
        { steps, step: 1, count: '40 rows read', note: null, percent: 10, finished: false },
        { steps, step: 2, count: '200 of 450 rows', note: null, percent: 47, finished: false },
        { steps, step: 3, count: null, note: null, percent: 90, finished: false },
    ];
    window.__busySeen = [];

    const realFetch = window.fetch;
    window.fetch = async (url, options) => {
        const response = await realFetch(url, options);
        if (!String(url).includes('/livewire/update') || !String(options?.body ?? '').includes('"check"')) return response;
        window.fetch = realFetch;

        const finalText = await response.text();
        const encoder = new TextEncoder();
        const body = new ReadableStream({
            async start(controller) {
                for (const m of messages) {
                    const chunk = { stream: true, body: { name: `busy-progress:${id}`, content: JSON.stringify(m), replace: true }, endStream: true };
                    controller.enqueue(encoder.encode(JSON.stringify(chunk)));
                    await new Promise((r) => setTimeout(r, 700));
                    const panel = document.querySelector('[data-busy-overlay] > [data-busy-panel]');
                    window.__busySeen.push({
                        shown: panel.getClientRects().length > 0,
                        title: panel.querySelector('[data-busy-title]')?.textContent.trim(),
                        percent: panel.querySelector('[data-busy-percent]')?.textContent.trim(),
                    });
                }
                controller.enqueue(encoder.encode(finalText));
                controller.close();
            },
        });

        return new Response(body, { status: 200, headers: { 'Content-Type': 'text/event-stream', 'X-Livewire-Stream': '1' } });
    };

    Livewire.find(id).call('check');
};
