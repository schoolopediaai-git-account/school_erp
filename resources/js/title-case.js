/**
 * Title Case for the names of things: menu entries, buttons, tabs, headings,
 * field labels and table headings (owner, 2026-12-30). "Finalize and submit"
 * reads "Finalize and Submit"; a full sentence is left as it is written.
 *
 * It is done here, on the page, and not in the strings: the source strings are
 * the keys of the school's own rewording (Settings -> Content), and one rule in
 * one place covers every screen. CSS alone (`text-transform: capitalize`)
 * would also raise "and", "of" and "to"; it stays as the look before this runs.
 *
 * While the pencil is on (text-edit.js) the words stay as they are stored,
 * because the pencil finds them by their exact text.
 */
const WHERE = '.t-label, .t-overline, .t-nav, .capitalize, th, label, h1, h2, [role=tab]';
const NEVER = 'script, style, textarea, select, input, [contenteditable], [data-keep-case], [data-text-edit-panel]';
const SMALL = new Set(['a', 'an', 'and', 'as', 'at', 'by', 'for', 'from', 'in', 'of', 'on', 'or', 'per', 'the', 'to', 'vs', 'with']);
const LONGEST = 7;
const SIGN = /^[/·|–—+&>-]+$/;

/** `first` and `last`: whether the text starts and ends its line. */
export function titleCase(text, first = true, last = true) {
    const words = text.trim().split(/\s+/);

    if (/[.?!]$|[.?!]\s+[A-Z“"]/.test(text.trim()) || words.length > LONGEST) {
        return text;
    }

    let seen = 0;

    return text.replace(/\S+/g, (word) => {
        seen += 1;

        // "In / out", "Students · to pay": a sign on its own starts afresh.
        const edge = (seen === 1 && first) || (seen === words.length && last) || SIGN.test(words[seen - 2] ?? '') || SIGN.test(words[seen] ?? '');

        // Only plain small-letter words: PDF, PT-1, e-mail addresses and file
        // names keep their own letters.
        if (!/^[(“"'‘]*[a-z][a-z'’/-]*[)”"'’,:;…]*$/.test(word) || (SMALL.has(word) && !edge)) {
            return word;
        }

        return word.replace(/[a-z]/, (letter) => letter.toUpperCase());
    });
}

// Livewire's marker comments and a lone "*" are not words.
const hasWords = (node) => node && node.nodeType !== Node.COMMENT_NODE && /[a-z0-9]/i.test(node.textContent ?? '');

/** Is there more of the same line on this side of the text? */
function goesOn(node, side) {
    let next = node[side];

    while (next && !hasWords(next)) {
        next = next[side];
    }

    return Boolean(next);
}

function fixText(node) {
    const parent = node.parentElement;

    if (!parent || !hasWords(node) || !parent.closest(WHERE) || parent.closest(NEVER)) {
        return;
    }

    const next = titleCase(node.nodeValue, !goesOn(node, 'previousSibling'), !goesOn(node, 'nextSibling'));

    if (next !== node.nodeValue) {
        node.nodeValue = next;
    }
}

/** A stacked table on a phone draws its headings from data-label. */
function fixLabel(cell) {
    const next = titleCase(cell.dataset.label);

    if (next !== cell.dataset.label) {
        cell.dataset.label = next;
    }
}

function fixTree(root) {
    if (root.nodeType === Node.TEXT_NODE) {
        fixText(root);

        return;
    }

    if (root.nodeType !== Node.ELEMENT_NODE) {
        return;
    }

    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);

    while (walker.nextNode()) {
        fixText(walker.currentNode);
    }

    if (root.matches('td[data-label]')) {
        fixLabel(root);
    }

    root.querySelectorAll('td[data-label]').forEach(fixLabel);
}

export default function watchTitleCase() {
    const start = () => {
        const editing = document.body.hasAttribute('data-text-edit');

        document.documentElement.classList.toggle('title-case', !editing);

        if (!editing) {
            fixTree(document.body);
        }
    };

    // Before the next paint, so Livewire's and Alpine's new words never show
    // in the old case. Its own changes come back here once and are left alone.
    new MutationObserver((changes) => {
        if (document.body?.hasAttribute('data-text-edit')) {
            return;
        }

        for (const change of changes) {
            if (change.type === 'characterData') {
                fixText(change.target);
            } else if (change.type === 'attributes') {
                if (change.target.matches('td[data-label]')) {
                    fixLabel(change.target);
                }
            } else {
                change.addedNodes.forEach(fixTree);
            }
        }
    }).observe(document.documentElement, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['data-label'] });

    start();
    document.addEventListener('livewire:navigated', start);
}
