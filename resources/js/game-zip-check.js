/*
 | The browser check of a game zip on Manage Games
 | (docs/design/smart-class-games-plan.md 7 Q2, 9.2, 9.2a, 9.3).
 |
 | Every picked zip is opened here (fflate) and held to exactly the rules of
 | the server's GameZip::check - the page gets them as JSON from
 | GameZip::browserRules(), so the two lists never differ:
 |
 |   shape      a real zip, within the size limit, exactly one .html/.htm,
 |              only the allowed kinds, no dangerous or hidden names, no
 |              "..", absolute paths, drive letters or backslashes;
 |   bombs      at most max_entries entries; one file at most the zip limit
 |              unzipped, at most max_ratio : 1 squeezed (from ratio_floor
 |              bytes up), all files at most unpack_factor x the limit;
 |   scripts    every text file read against every rule, by scope (any,
 |              markup, script, svg), and every loaded address (url_patterns)
 |              a file in the zip, a data: picture where allowed, or a site on
 |              allowed_hosts.
 | Mac and Windows junk (__MACOSX/, .DS_Store, Thumbs.db, desktop.ini, ._x)
 | is skipped - a dangerous name inside junk still refuses.
 |
 | Any problem: the reason (file name + plain words) goes to the Livewire
 | component (showProblem), which shows it in the app's centred box, and
 | nothing is uploaded. All good: the names from each zip's <title> are
 | given to the name boxes and the zips go up through Livewire's own upload.
 | The server checks everything again - this check can be bypassed.
 |
 | The one thing only the server sees: a symbolic link stored in the zip
 | (fflate does not read the file attributes).
 |
 | fflate is loaded only when a zip is picked; the zip's bytes stay outside
 | Alpine's reactive state.
 */

/** Thrown for a reason the person must read; it stops the check. */
export class Refusal extends Error {}

export function fill(text, values) {
    // Longest name first, as Laravel does, so :file never eats the start of :files.
    return Object.entries(values)
        .sort(([a], [b]) => b.length - a.length)
        .reduce((out, [key, value]) => out.replaceAll(':' + key, String(value)), String(text ?? ''));
}

/** The same words as the server's ChatFiles::sizeLabel. */
export function sizeLabel(bytes) {
    if (bytes >= 1024 * 1024) return (bytes / 1048576).toFixed(1).replace(/\.0$/, '') + ' MB';
    if (bytes >= 1024) return Math.ceil(bytes / 1024).toLocaleString('en-IN') + ' KB';
    return bytes === 1 ? '1 byte' : bytes + ' bytes';
}

const encoder = new TextEncoder();

function baseName(path) {
    const parts = path.replace(/\/+$/, '').split('/');
    return parts[parts.length - 1] ?? '';
}

function extensionOf(path) {
    const base = baseName(path);
    const dot = base.lastIndexOf('.');
    // As PHP's pathinfo: "game.html" -> html, ".htaccess" -> htaccess, "readme" -> "".
    return dot === -1 ? '' : base.slice(dot + 1).toLowerCase();
}

/** GameZip::isJunk. */
export function isJunk(path) {
    const base = baseName(path).toLowerCase();
    return path.startsWith('__MACOSX/') || path.includes('/__MACOSX/')
        || ['.ds_store', 'thumbs.db', 'desktop.ini'].includes(base)
        || base.startsWith('._');
}

/** GameZip::isSafePath. */
export function isSafePath(path) {
    // eslint-disable-next-line no-control-regex
    if (path === '' || encoder.encode(path).length > 255 || path.includes('\\') || /[\x00-\x1F\x7F]/.test(path)) return false;
    if (path.startsWith('/') || path.includes(':')) return false;
    return path.replace(/\/+$/, '').split('/').every((part) => part !== '..' && part !== '.' && part !== '');
}

/**
 * GameZip::dangerousPart: in ANY part of the path, a Windows device name as
 * its base name (con, nul, com1 ...) or a dangerous extension as any dot-part
 * (shell.php/a.png, x.php.png).
 */
export function dangerousPart(path, rules, words) {
    for (const segment of path.replace(/\/+$/, '').split('/')) {
        const parts = segment.toLowerCase().split('.');
        const base = (parts.shift() ?? '').trim();
        if (/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])$/.test(base)) return fill(words.deviceName, { name: base });
        const found = parts.find((part) => rules.dangerous_extensions.includes(part));
        if (found !== undefined) return fill(words.dangerous, { ext: found });
    }
    return null;
}

/** GameZip::nameProblem: a hidden part anywhere, or a dangerous extension. */
export function nameProblem(path, rules, words) {
    if (path.replace(/\/+$/, '').split('/').some((part) => part.startsWith('.'))) return words.hidden;
    return dangerousPart(path, rules, words);
}

function decodeEntities(text) {
    if (!text.includes('&')) return text;
    // A parsed document is never run: no script, no picture is loaded.
    return new DOMParser().parseFromString('<!doctype html><body>' + text.replace(/</g, '&lt;'), 'text/html').body.textContent ?? text;
}

/** GameZip::titleOf: the <title>, tags stripped, entities read, spaces joined, at most 200 letters. */
export function titleOf(html) {
    const match = html.match(/<title\b[^>]*>([\s\S]*?)<\/title>/i);
    if (!match) return null;
    let title = match[1].replace(/<[^>]*>/g, '');
    title = decodeEntities(title).replace(/<[^>]*>/g, '');
    title = title.replace(/\s+/gu, ' ').trim();
    return title === '' ? null : Array.from(title).slice(0, 200).join('');
}

function inlineScripts(markup) {
    const out = [];
    for (const match of markup.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script\s*>/gi)) out.push(match[1]);
    return out.join('\n');
}

function looksLikeHtml(text) {
    if (text.slice(0, 8192).includes('\0')) return false;
    return /<(!doctype\s+html|html|head|body|script|div|canvas)\b/i.test(text);
}

/** GameZip::urlProblem. */
export function urlProblem(raw, allowData, rules, words) {
    const url = raw.trim();
    const lower = url.toLowerCase();

    if (url === '' || lower.startsWith('#')) return null;
    if (lower.startsWith('data:')) return allowData ? null : words.dataUrl;

    const absolute = lower.startsWith('//') || /^[a-z][a-z0-9+.-]*:/.test(lower);
    if (!absolute) return null;

    let scheme = '';
    let host = '';
    try {
        const parsed = new URL(lower.startsWith('//') ? 'https:' + url : url);
        scheme = parsed.protocol.replace(/:$/, '').toLowerCase();
        host = parsed.hostname.toLowerCase();
    } catch {
        // Not an address a browser can read: refused below, by its own words.
    }

    if ((scheme === 'http' || scheme === 'https') && host !== '' && rules.allowed_hosts.includes(host)) return null;

    return fill(words.outsideSite, { site: host !== '' ? host : Array.from(url).slice(0, 60).join('') });
}

const compiled = new WeakMap();

function regexes(rules) {
    if (!compiled.has(rules)) {
        compiled.set(rules, {
            rules: rules.rules.map((rule) => ({ ...rule, re: new RegExp(rule.pattern, rule.flags) })),
            urls: rules.url_patterns.map((pattern) => ({ ...pattern, re: new RegExp(pattern.pattern, pattern.flags + 'g') })),
        });
    }
    return compiled.get(rules);
}

/** GameZip::textProblem: why one text file is not allowed (to follow "it "), or null. */
export function textProblem(file, text, rules, words) {
    const extension = extensionOf(file);
    const markup = ['html', 'htm', 'svg'].includes(extension);
    const by = {
        any: text,
        markup: markup ? text : null,
        svg: extension === 'svg' ? text : null,
        script: extension === 'js' ? text : (markup ? inlineScripts(text) : null),
    };
    const { rules: list, urls } = regexes(rules);

    for (const rule of list) {
        const subject = by[rule.scope];
        if (subject === null || subject === undefined || subject === '') continue;
        if (rule.re.test(subject)) return rule.reason;
    }

    for (const pattern of urls) {
        const subject = by[pattern.scope];
        if (subject === null || subject === undefined || subject === '') continue;
        pattern.re.lastIndex = 0;
        for (const match of subject.matchAll(pattern.re)) {
            const problem = urlProblem(decodeEntities(match[1] ?? ''), pattern.data, rules, words);
            if (problem !== null) return problem;
        }
    }

    return null;
}

function shown(path, length = 120) {
    return Array.from(path).slice(0, length).join('');
}

/**
 * The listing of one zip, checked by name and size (GameZip::checkEntries,
 * part 1). entries: [{name, size (unzipped), packed}] in the zip's order.
 * Returns the start page and the text files to read.
 */
export function checkListing(zipName, entries, rules, words) {
    const max = rules.max_bytes;
    const limit = max * rules.unpack_factor;
    const name = zipName;

    if (entries.length > rules.max_entries) {
        throw new Refusal(fill(words.tooManyEntries, { name, count: entries.length, max: rules.max_entries }));
    }

    const html = [];
    const text = [];
    let files = 0;
    let bytes = 0;

    for (const entry of entries) {
        const path = entry.name;
        const file = shown(path);

        if (!isSafePath(path)) throw new Refusal(fill(words.badPath, { name, file }));

        const directory = path.endsWith('/');
        const junk = isJunk(path);
        const named = directory ? null : (junk ? dangerousPart(path, rules, words) : nameProblem(path, rules, words));

        if (named !== null) throw new Refusal(fill(words.named, { name, file, reason: named }));
        if (directory || junk) continue;

        const extension = extensionOf(path);

        if (rules.html_extensions.includes(extension)) {
            html.push(path);
        } else if (!rules.allowed_extensions.includes(extension)) {
            throw new Refusal(fill(words.notAllowed, { name, file }));
        }

        if (entry.size > max) {
            throw new Refusal(fill(words.fileTooBig, { name, file, size: sizeLabel(entry.size), max: sizeLabel(max) }));
        }

        if (entry.size >= rules.ratio_floor && (entry.packed <= 0 || entry.size / entry.packed > rules.max_ratio)) {
            throw new Refusal(fill(words.ratio, { name, file }));
        }

        files++;
        bytes += entry.size;

        if (bytes > limit) throw new Refusal(fill(words.unpackedTooBig, { name, max: sizeLabel(limit) }));

        if (rules.text_extensions.includes(extension)) text.push(path);
    }

    if (html.length === 0) throw new Refusal(fill(words.noHtml, { name }));

    if (html.length > 1) {
        throw new Refusal(fill(words.manyHtml, { name, count: html.length, files: html.map((p) => shown(p, 80)).join(', ') }));
    }

    return { entry: html[0], text, files, bytes };
}

/** Every text file read against the rules (GameZip::checkEntries, part 2). Returns the start page's <title>. */
export function checkTexts(zipName, entry, texts, rules, words) {
    let title = null;

    for (const [path, content] of texts) {
        if (path === entry) {
            if (!looksLikeHtml(content)) throw new Refusal(fill(words.notHtml, { name: zipName, file: entry }));
            title = titleOf(content);
        }

        const problem = textProblem(path, content, rules, words);
        if (problem !== null) throw new Refusal(fill(words.text, { name: zipName, file: shown(path), reason: problem }));
    }

    return title;
}

let unzipSync = null;

/** Open one picked zip and check all of it. Returns {title}. */
export async function checkZip(file, rules, words) {
    const name = file.name;

    if (!/\.zip$/i.test(name)) throw new Refusal(fill(words.notZip, { name }));
    if (file.size <= 0) throw new Refusal(fill(words.empty, { name }));
    if (file.size > rules.max_bytes) {
        throw new Refusal(fill(words.tooBig, { name, size: sizeLabel(file.size), max: sizeLabel(rules.max_bytes) }));
    }

    const bytes = new Uint8Array(await file.arrayBuffer());

    if (bytes.length < 4 || bytes[0] !== 0x50 || bytes[1] !== 0x4b || bytes[2] !== 0x03 || bytes[3] !== 0x04) {
        throw new Refusal(fill(words.notZip, { name }));
    }

    unzipSync ??= (await import('fflate')).unzipSync;

    // 1. The listing only: nothing is unpacked yet.
    const entries = [];
    try {
        unzipSync(bytes, {
            filter: (info) => {
                entries.push({ name: info.name, size: info.originalSize, packed: info.size });
                return false;
            },
        });
    } catch {
        throw new Refusal(fill(words.notZip, { name }));
    }

    const { entry, text } = checkListing(name, entries, rules, words);

    // 2. The text files, whose sizes are now known to be safe.
    const wanted = new Set(text);
    let found;
    try {
        found = unzipSync(bytes, { filter: (info) => wanted.has(info.name) });
    } catch {
        throw new Refusal(fill(words.broken, { name }));
    }

    const decoder = new TextDecoder('utf-8');
    const texts = text.map((path) => {
        if (!found[path]) throw new Refusal(fill(words.broken, { name }));
        return [path, decoder.decode(found[path])];
    });

    return { title: checkTexts(name, entry, texts, rules, words) };
}

/**
 * Alpine `gameZipCheck` (registered in app.js). config:
 *   rules     GameZip::browserRules()
 *   property  the Livewire property the zips go to: files (many) or replacement (one)
 *   max       how many zips at once
 *   words     every message, in the screen's words
 */
export default function gameZipCheck(config) {
    const words = config.words;
    const many = config.property === 'files';

    return {
        step: 'pick', // pick | checking | sending | ready | failed
        progress: 0,
        checked: 0,
        total: 0,

        get checkingText() {
            return fill(words.checking, { done: this.checked, total: this.total });
        },

        refuse(message) {
            this.step = 'pick';
            this.progress = 0;
            if (this.$refs.zips) this.$refs.zips.value = '';
            this.$wire.showProblem(message);
        },

        async pick(event) {
            const picked = Array.from(event.target.files ?? []);
            if (picked.length === 0) return;

            if (picked.length > config.max) {
                this.refuse(fill(words.tooMany, { count: picked.length, max: config.max }));
                return;
            }

            this.step = 'checking';
            this.checked = 0;
            this.total = picked.length;
            const titles = [];

            for (const file of picked) {
                try {
                    const { title } = await checkZip(file, config.rules, words);
                    titles.push(title ?? file.name.replace(/\.zip$/i, '').replace(/_+/g, ' ').trim());
                } catch (error) {
                    if (!(error instanceof Refusal)) console.error(error);
                    this.refuse(error instanceof Refusal ? error.message : fill(words.notZip, { name: file.name }));
                    return;
                }
                this.checked++;
            }

            this.step = 'sending';
            this.progress = 0;

            const finish = () => {
                this.step = 'ready';
                this.progress = 100;
                if (many) this.$wire.$set('titles', titles);
            };
            const failed = () => {
                this.step = 'failed';
            };
            const progress = (event) => {
                this.progress = Math.round(event?.detail?.progress ?? 0);
            };

            if (many) {
                this.$wire.uploadMultiple(config.property, picked, finish, failed, progress);
            } else {
                this.$wire.upload(config.property, picked[0], finish, failed, progress);
            }
        },
    };
}
