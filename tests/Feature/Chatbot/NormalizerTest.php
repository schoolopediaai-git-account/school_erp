<?php

use App\Services\Chatbot\Normalizer;

/*
| The fuzzy step corrects slips, not names. "Aadrika" is two edits from
| "tarika" (how), and was read as a how-to question - so a student's roll
| number was never looked up. A slip keeps its first letter; a name need not.
*/

it('does not turn a name into a vocabulary word', function () {
    $token = collect(app(Normalizer::class)->tokens('Aadrika Jain ka roll number'))->firstWhere('raw', 'aadrika');

    expect($token['fuzzy'])->toBeFalse()
        ->and($token['word'])->not->toBe('how');
});

// Misspellings that keep their first letter ("atendence") are still corrected:
// ChatbotHelpAndLearningTest asks them through the whole engine.

// English only (owner, 2026-10-22): a question in Hindi or Hinglish is not
// matched - ChatbotService asks for it in English. Counted, not "any one
// Hindi word": a name such as Abhi is also a Hinglish word.
it('tells an English question from a Hindi or Hinglish one', function (string $question, bool $english) {
    expect(Normalizer::isEnglish($question))->toBe($english);
})->with([
    'English' => ['how many students are absent today', true],
    'English how-to' => ['how do I collect fees', true],
    'a name that is also a Hindi word' => ['phone of Abhi', true],
    'one school word' => ['fees', true],
    'a class and section' => ['VI A', true],
    'Roman Hindi' => ['aaj kitne bacche absent hai', false],
    'Hinglish how-to' => ['attendance kaise lagayein', false],
    'mixed, more Hindi grammar' => ['bacche absent hai kya', false],
    'Devanagari' => ['आज कौन अनुपस्थित है', false],
    'one Devanagari word in English' => ['who is अनुपस्थित today', false],
]);

// Loose Hinglish spellings (chatbot-rag-plan.md §17.3): read as one word
// before the synonyms, stop words and phrases see them - English words left alone.
it('reads loose Hinglish spellings as one word', function (string $typed, string $as) {
    expect(app(Normalizer::class)->roman($typed))->toBe($as);
})->with([
    'kaise' => ['keyse kese kesay kaisey kaise', 'kaise kaise kaise kaise kaise'],
    'kitne' => ['kitne kitane ketne kitny', 'kitne kitne kitne kitne'],
    'kitni' => ['kitni ketni', 'kitni kitni'],
    'aaj and kal' => ['aj kl', 'aaj kal'],
    'nahi' => ['nahi nhi nehi', 'nahi nahi nahi'],
    'nai before a verb is nahi' => ['nai aaya', 'absent'],
    'nai elsewhere is new' => ['nai admission', 'nai admission'],
    'nhi aya is absent' => ['6 A mein kon nhi aya', '6 a mein kon absent'],
    'absent' => ['absant apsent absent', 'absent absent absent'],
    'bachche' => ['bachche bacche bache bachhe', 'bachche bachche bachche bachche'],
    'girls' => ['ladkiyan ladkiya larkiyan', 'ladkiyan ladkiyan ladkiyan'],
    'boys' => ['ladke larke', 'ladke ladke'],
    'English untouched' => ['he is in the main hall me and h', 'he is in the main hall me and h'],
]);

it('gives the loose spellings the same meaning and language', function () {
    $words = fn (string $text) => app(Normalizer::class)->words($text);

    expect($words('aj ketne bache absant he'))->toBe($words('aaj kitne bachche absent hai'))
        ->and($words('attendance kesay lagayein'))->toBe($words('attendance kaise lagayein'))
        ->and(Normalizer::language('keyse ho'))->toBe('hi-Latn')
        ->and(Normalizer::language('aj ketne bache absant he'))->toBe('hi-Latn')
        ->and(Normalizer::language('who is absent today'))->toBe('en');
});
