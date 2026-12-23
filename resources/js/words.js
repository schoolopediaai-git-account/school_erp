/**
 * The words a script says when nobody handed it any.
 *
 * The page carries them, through __() on the server
 * (resources/views/components/script-words.blade.php), so a school's
 * rewording on Settings -> Content reaches JavaScript too. Ask by the English
 * source string; a page without the map gets the English back.
 */
let cache = { text: null, words: {} };

function words() {
    const node = document.getElementById('ui-script-words');
    const text = node?.textContent ?? '';

    // wire:navigate swaps the body, and the map with it: read again only then.
    if (text !== cache.text) {
        let parsed = {};

        try {
            parsed = text ? JSON.parse(text) : {};
        } catch {
            parsed = {};
        }

        cache = { text, words: parsed };
    }

    return cache.words;
}

/** The school's wording of `source`, with :placeholders filled in. */
export function word(source, replace = {}) {
    let out = String(words()[source] ?? source);

    for (const [key, value] of Object.entries(replace)) {
        out = out.split(`:${key}`).join(String(value));
    }

    return out;
}

export default word;
