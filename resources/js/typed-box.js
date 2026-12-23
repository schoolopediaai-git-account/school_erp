// One box that reads what a teacher types, for a Grade (marks-or-grade)
// subject (simple-grades-plan.md rule 5). The browser's copy of
// MarkEntryService::readTyped() - for the red box while typing; the server
// reads the box again and has the last word.
//
//   45        marks (up to 2 decimals, at most `max`)
//   a, A1     a grade of the scale (any case)
//   62%       the grade 62 % reaches - only on a scale with percentages
//   AB        absent ("a…" that is not a grade is absent too)
//   ''        nothing
//
// bands: [{grade: 'A', min: 62}] - `min` null on a scale without percentages.
// numbers: false for a box that takes no marks (the Grade box of a paper with
// several parts). The result's `reason` names the message to show.

export const ABSENT = 'AB';

export function bandFor(bands, percent) {
    return bands
        .filter((b) => b.min !== null && b.min !== undefined && percent >= b.min)
        .sort((a, b) => b.min - a.min)[0] || null;
}

export function readTyped(value, { bands = [], max = null, numbers = true } = {}) {
    const v = String(value ?? '').trim();
    if (v === '') return { kind: 'empty' };

    const upper = v.toUpperCase();
    if (upper === ABSENT || upper === 'ABSENT') return { kind: 'absent' };

    const band = bands.find((b) => String(b.grade).trim().toUpperCase() === upper);
    if (band) return { kind: 'grade', band, percent: null };

    const pc = v.match(/^(\d{1,3}(?:\.\d{1,2})?)\s*%$/);
    if (pc) {
        if (!bands.length) return { kind: 'invalid', reason: 'either' };
        if (!bands.every((b) => b.min !== null && b.min !== undefined)) return { kind: 'invalid', reason: 'noPercent' };
        const percent = parseFloat(pc[1]);
        if (percent > 100) return { kind: 'invalid', reason: 'overHundred' };
        const reached = bandFor(bands, percent);
        return reached ? { kind: 'grade', band: reached, percent } : { kind: 'invalid', reason: 'noGrade' };
    }

    // "32." is someone still typing "32.5" - fine until it is sent.
    if (/^\d{1,3}(\.\d{0,2})?$/.test(v)) {
        if (!numbers) return { kind: 'invalid', reason: 'marksInParts' };
        if (max !== null && parseFloat(v) > max) return { kind: 'invalid', reason: 'tooMany' };
        return { kind: 'marks', marks: parseFloat(v) };
    }

    if (/^a[a-z]*$/i.test(v)) return { kind: 'absent' };

    return { kind: 'invalid', reason: 'either' };
}

// The words for a refused box. messages: {either, noPercent, overHundred,
// noGrade, marksInParts, tooMany (":max")}.
export function typedMessage(read, messages, max = null) {
    if (read.kind !== 'invalid') return null;
    const text = messages[read.reason] ?? messages.either ?? '';
    return read.reason === 'tooMany' ? text.replace(':max', max) : text;
}

// How a box is written back once read: "b1" -> "B1", "ab" -> "AB". A
// percentage and marks stay as typed.
export function tidyTyped(value, bands = []) {
    const read = readTyped(value, { bands });
    if (read.kind === 'absent') return ABSENT;
    if (read.kind === 'grade' && read.percent === null) return read.band.grade;
    return String(value ?? '').trim();
}
