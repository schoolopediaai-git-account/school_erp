/**
 * Editing the application's words on the page they are on (M22-08).
 *
 * When the super admin turns the pencil on, the page arrives with a list of
 * every string it said - the words on screen, and the string the code wrote.
 * This finds those words in the page and marks them: hover for a pencil, click
 * to reword, save, and the words change under you.
 *
 * **It never changes the page's markup.** Marking is an attribute on an element
 * that is already there, and the editor is one panel appended to <body>. A
 * walk-through that wrapped every heading in a <span> would break the first CSS
 * rule that counts children - and this runs on every screen in the application,
 * so it cannot afford to be clever.
 *
 * Never a date, number or name the ERP fills in, and never data from the
 * records (owner, 2026-12-15): the server leaves those out of the list, and
 * words that share an element with such a value get a span of their own, so
 * the value itself is never inside the box.
 *
 * Every save lands in the one JSON file of screen text, so the same words on
 * every other screen change with it.
 */

/** Attributes worth editing: the label a field shows before anything is typed. */
const ATTRIBUTES = ['placeholder', 'aria-label', 'title'];

let strings = new Map();
let panel = null;
let current = null;

export default function textEdit() {
    document.addEventListener('DOMContentLoaded', start);
    document.addEventListener('livewire:navigated', start);
    // Livewire redraws a component after every action; the marks go with it.
    // The server sends the strings the new HTML says (effect "uiTexts").
    if (window.Livewire) {
        hookRoundTrips();
    } else {
        document.addEventListener('livewire:init', hookRoundTrips, { once: true });
    }
}

function hookRoundTrips() {
    window.Livewire.hook('commit', ({ succeed }) => {
        succeed(({ effects }) => {
            if (!document.body.hasAttribute('data-text-edit')) {
                return;
            }

            for (const row of effects?.uiTexts ?? []) {
                strings.set(row.text, { source: row.source });
            }

            queueMicrotask(mark);
        });
    });
}

function start() {
    const payload = document.getElementById('ui-text-map');

    if (!payload || !document.body.hasAttribute('data-text-edit')) {
        return;
    }

    try {
        strings = new Map(JSON.parse(payload.textContent).map((row) => [row.text, { source: row.source }]));
    } catch {
        return;
    }

    mark();

    // Capture, so a marked heading inside a button opens the editor rather
    // than pressing the button. Only marked things are intercepted; the rest
    // of the screen still works while the mode is on.
    document.addEventListener('click', onClick, true);
    document.addEventListener('keydown', onKey);
}

/** Put a mark on everything on this page whose words we know. */
function mark() {
    if (strings.size === 0) {
        return;
    }

    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
        acceptNode(node) {
            if (!node.nodeValue || node.nodeValue.trim() === '') {
                return NodeFilter.FILTER_REJECT;
            }

            const parent = node.parentElement;

            if (!parent || parent.closest('[data-text-edit-skip]') || ['SCRIPT', 'STYLE', 'TEXTAREA'].includes(parent.tagName)) {
                return NodeFilter.FILTER_REJECT;
            }

            return NodeFilter.FILTER_ACCEPT;
        },
    });

    const found = [];

    while (walker.nextNode()) {
        const node = walker.currentNode;
        const entry = strings.get(node.nodeValue.trim());

        if (entry) {
            found.push([node, entry]);
        }
    }

    for (const [node, entry] of found) {
        let target = node.parentElement;

        if (target.hasAttribute('data-ui-text') && !target.hasAttribute('data-ui-text-wrap')) {
            continue;
        }

        // The words share their element with something else - a date, a
        // count, a name. Only the words are ours to edit, so they get a thin
        // span of their own while the pencil is on; the rest is never marked.
        if (sharesElement(node)) {
            if (target.hasAttribute('data-ui-text-wrap')) {
                continue;
            }

            const wrap = document.createElement('span');
            wrap.setAttribute('data-ui-text-wrap', '');
            node.replaceWith(wrap);
            wrap.appendChild(node);
            target = wrap;
        }

        target.setAttribute('data-ui-text', entry.source);
    }

    for (const attribute of ATTRIBUTES) {
        for (const element of document.querySelectorAll(`[${attribute}]`)) {
            const entry = strings.get(element.getAttribute(attribute).trim());

            // The mode's own chrome is not the application's words. A title or
            // aria-label only on something with no words of its own (an icon
            // button): on a card it would draw the box round the card's
            // figures, which are the ERP's, not ours.
            const own = attribute === 'placeholder' || element.textContent.trim() === '';

            if (entry && own && !element.hasAttribute('data-ui-text') && !element.closest('[data-text-edit-skip]')) {
                element.setAttribute('data-ui-text', entry.source);
                element.setAttribute('data-ui-text-attribute', attribute);
            }
        }
    }
}

/** Is there anything else to read in this text's element? */
function sharesElement(node) {
    return Array.from(node.parentElement.childNodes).some((other) => {
        if (other === node) {
            return false;
        }

        return (other.textContent ?? '').trim() !== '';
    });
}

function onClick(event) {
    const element = event.target.closest?.('[data-ui-text]');

    if (!element || element.closest('[data-text-edit-panel]')) {
        return;
    }

    event.preventDefault();
    event.stopPropagation();

    open(element);
}

function onKey(event) {
    if (event.key === 'Escape' && current) {
        close();
    }
}

function open(element) {
    current = element;

    const source = element.getAttribute('data-ui-text');
    const attribute = element.getAttribute('data-ui-text-attribute');
    const showing = (attribute ? element.getAttribute(attribute) : element.textContent).trim();

    build();

    panel.querySelector('[data-role=source]').textContent = source;
    panel.querySelector('textarea').value = showing;
    panel.querySelector('[data-role=restore]').hidden = showing === source;
    panel.hidden = false;

    place(element);

    panel.querySelector('textarea').focus();
}

function close() {
    current = null;

    if (panel) {
        panel.hidden = true;
    }
}

function place(element) {
    const box = element.getBoundingClientRect();
    const edge = 16;
    const width = panel.offsetWidth;
    const height = panel.offsetHeight;

    const below = box.bottom + 10;
    const top = below + height < window.innerHeight - edge ? below : Math.max(edge, box.top - 10 - height);
    const left = Math.min(Math.max(edge, box.left), Math.max(edge, window.innerWidth - width - edge));

    panel.style.top = `${Math.round(top)}px`;
    panel.style.left = `${Math.round(left)}px`;
}

/**
 * The editor's own words, handed over by the page - this file says nothing in
 * English of its own, so the editor translates with everything else.
 */
function labels() {
    try {
        return JSON.parse(document.body.dataset.textEditLabels);
    } catch {
        return { heading: 'Reword this', save: 'Save', cancel: 'Cancel', undo: 'Undo', refused: 'Not allowed.', failed: 'That could not be saved.' };
    }
}

/** The editor itself, built once and reused. */
function build() {
    if (panel) {
        return;
    }

    panel = document.createElement('div');
    panel.className = 'u-textedit';
    panel.hidden = true;
    panel.setAttribute('data-text-edit-panel', '');
    panel.setAttribute('role', 'dialog');
    const words = labels();

    panel.innerHTML = `
        <p class="t-overline text-copper-text" data-role="heading"></p>
        <p class="mt-1 text-sm text-ink-muted" data-role="source"></p>
        <textarea rows="3" class="u-input mt-3 w-full"></textarea>
        <p class="mt-2 text-sm text-error" data-role="error" hidden></p>
        <div class="mt-3 flex items-center justify-between gap-3 border-t border-line-soft pt-3">
            <button type="button" class="t-label text-ink-muted hover:text-ink" data-role="restore"></button>
            <span class="flex items-center gap-2">
                <button type="button" class="t-label text-ink-muted hover:text-ink" data-role="cancel"></button>
                <button type="button" class="u-btn t-label h-9 border border-copper bg-copper px-3 text-ink-invert" data-role="save"></button>
            </span>
        </div>
    `;

    panel.querySelector('[data-role=heading]').textContent = words.heading;
    panel.querySelector('[data-role=restore]').textContent = words.undo;
    panel.querySelector('[data-role=cancel]').textContent = words.cancel;
    panel.querySelector('[data-role=save]').textContent = words.save;
    panel.querySelector('textarea').setAttribute('aria-label', words.heading);
    panel.querySelector('[data-role=cancel]').addEventListener('click', close);
    panel.querySelector('[data-role=save]').addEventListener('click', () => send('inline'));
    panel.querySelector('[data-role=restore]').addEventListener('click', () => send('restore'));

    document.body.appendChild(panel);
}

async function send(what) {
    if (!current) {
        return;
    }

    const source = current.getAttribute('data-ui-text');
    const value = panel.querySelector('textarea').value;
    const error = panel.querySelector('[data-role=error]');
    const save = panel.querySelector('[data-role=save]');

    error.hidden = true;
    save.disabled = true;

    try {
        const response = await fetch(document.body.dataset.textEditUrl.replace('__what__', what), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                Accept: 'application/json',
            },
            body: JSON.stringify(what === 'restore' ? { source } : { source, value }),
        });

        if (!response.ok) {
            throw new Error(response.status === 403 ? labels().refused : labels().failed);
        }

        const saved = await response.json();

        write(current, saved.text);
        // So the same words can be found again if they are edited twice.
        strings.set(saved.text, { source });

        close();
    } catch (failure) {
        error.textContent = failure.message;
        error.hidden = false;
    } finally {
        save.disabled = false;
    }
}

/** Put the new words where the old ones were, without touching anything else. */
function write(element, text) {
    const attribute = element.getAttribute('data-ui-text-attribute');

    if (attribute) {
        element.setAttribute(attribute, text);

        return;
    }

    for (const node of element.childNodes) {
        if (node.nodeType === Node.TEXT_NODE && node.nodeValue.trim() !== '') {
            node.nodeValue = node.nodeValue.replace(node.nodeValue.trim(), text);

            return;
        }
    }

    element.textContent = text;
}
