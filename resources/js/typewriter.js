// Types a list of phrases into an element one letter at a time, deletes it,
// and moves on to the next. Plain DOM rather than Alpine: the sign-in page has
// no Livewire component on it, so Alpine is never started there.
//
//   <span data-typewriter='["admissions.", "attendance."]'></span>
//
// The element should start out holding the first phrase, so the page reads
// correctly before this runs and for anyone who has asked for less motion.

const TYPE_MS = 70;
const DELETE_MS = 35;
const HOLD_MS = 1800;
const GAP_MS = 350;

function run(el) {
    let phrases;
    try {
        phrases = JSON.parse(el.dataset.typewriter);
    } catch {
        return;
    }
    if (!Array.isArray(phrases) || phrases.length < 2) return;

    let index = 0;
    let length = phrases[0].length;
    let deleting = true;

    const tick = () => {
        const phrase = phrases[index];
        el.textContent = phrase.slice(0, length);

        if (deleting) {
            if (length > 0) {
                length--;
                return setTimeout(tick, DELETE_MS);
            }
            deleting = false;
            index = (index + 1) % phrases.length;
            return setTimeout(tick, GAP_MS);
        }

        if (length < phrase.length) {
            length++;
            return setTimeout(tick, TYPE_MS);
        }
        deleting = true;
        return setTimeout(tick, HOLD_MS);
    };

    setTimeout(tick, HOLD_MS);
}

export default function initTypewriters() {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    document.querySelectorAll('[data-typewriter]').forEach(run);
}
