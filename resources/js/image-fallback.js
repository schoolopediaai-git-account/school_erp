/**
 * A picture that cannot be loaded - a school logo whose file was lost, an
 * upload moved on the server - shows the placeholder instead of the
 * browser's broken-image icon and its alt text spilling out of the box
 * (owner, 2026-10-15).
 *
 * One listener for the whole page, on capture: an image's error event does
 * not bubble. An <img> with its own onerror (a person's photo falls back to
 * their initials) or data-no-fallback is left to itself, and an image is
 * swapped only once, so a missing placeholder can never loop.
 */
export default function imageFallback(src) {
    // The layout names it with asset(), so a site in a subfolder finds it too.
    const placeholder = new URL(src || 'images/placeholder-image.svg', document.baseURI).href;
    // A student's, a member of staff's or a parent's photo (data-person-photo)
    // falls back to the default person picture (owner, 2026-12-12) - even
    // where its own onerror never runs (a host's security header, a page
    // redrawn by Livewire).
    const person = new URL(
        (src || 'images/placeholder-image.svg').replace(/placeholder-image\.svg$/, 'default-user.svg'),
        document.baseURI,
    ).href;

    document.addEventListener(
        'error',
        (event) => {
            const img = event.target;

            if (!(img instanceof HTMLImageElement)) {
                return;
            }

            if (img.hasAttribute('data-person-photo')) {
                if (img.dataset.fallbackDone) {
                    return;
                }

                img.dataset.fallbackDone = '1';
                img.removeAttribute('srcset');
                img.alt = '';
                img.src = person;

                return;
            }

            if (img.hasAttribute('onerror') || img.hasAttribute('data-no-fallback') || img.dataset.fallbackDone) {
                return;
            }

            img.dataset.fallbackDone = '1';
            img.removeAttribute('srcset');
            img.alt = '';
            img.src = placeholder;
        },
        true,
    );
}
