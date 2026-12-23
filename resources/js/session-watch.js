/**
 * Sends a signed-out page to the sign-in page at once.
 *
 * When the office signs somebody out (Staff -> Login access), their open
 * page would otherwise sit there until the next click. While the tab is in
 * view it asks /session/check every few seconds, and again the moment the tab
 * comes back into view; a 401 means the session has ended. A Livewire button
 * pressed on such a page gets the same 401 from EnsureLoginAllowed.
 *
 * The sign-in page says why (the server flashed the message). A network
 * hiccup is not a sign-out: only a 401 moves the page.
 */
const EVERY_MS = 15000;

export default function sessionWatch(body = document.body) {
    const checkUrl = body?.dataset.sessionCheck;
    const loginUrl = body?.dataset.loginUrl;

    if (! checkUrl || ! loginUrl) {
        return;
    }

    let leaving = false;

    const leave = () => {
        if (leaving) return;
        leaving = true;
        window.location.href = loginUrl;
    };

    const check = () => {
        if (leaving || document.visibilityState !== 'visible') return;

        fetch(checkUrl, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            cache: 'no-store',
        })
            .then((response) => {
                if (response.status === 401) leave();
            })
            .catch(() => {});
    };

    setInterval(check, EVERY_MS);
    document.addEventListener('visibilitychange', check);
    window.addEventListener('focus', check);

    document.addEventListener('livewire:init', () => {
        window.Livewire.hook('request', ({ fail }) => {
            fail(({ status, preventDefault }) => {
                if (status !== 401) return;
                preventDefault();
                leave();
            });
        });
    });
}
