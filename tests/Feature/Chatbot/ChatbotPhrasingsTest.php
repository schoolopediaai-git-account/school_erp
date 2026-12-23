<?php

use App\Models\ChatbotQueryPhrasing;
use App\Models\ChatbotSavedQuery;
use App\Models\ChatLog;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Saved\PhrasingChecker;
use App\Services\Chatbot\Saved\SavedQueries;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/saved-query-fixture.php';

/*
| Phrasings (chatbot-rag-plan.md §7): the other ways of asking a saved query
| Claude writes are checked before any is kept - same slots, no word that
| flips the meaning, no clash with another saved query - and a question is
| matched exactly, or closely (≥ 0.85, "Showing results for"), or offered
| as "Did you mean"; a choice answered 👍 becomes a phrasing of its own.
*/

beforeEach(function () {
    savedQuerySchool($this);
});

/** The phrasings kept on, by language => texts. */
function phrasingsOn(): array
{
    return ChatbotQueryPhrasing::query()->where('status', ChatbotQueryPhrasing::ON)->orderBy('id')->get()
        ->groupBy('language')->map(fn ($rows) => $rows->pluck('phrasing')->all())->all();
}

it('drops a phrasing whose slots differ from the query’s', function () {
    keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this, ['phrasings' => [
        ['language' => 'en', 'text' => 'absent students in {class} {section} {date}'],
        ['language' => 'en', 'text' => 'absent students in {class} {date}'],
        ['language' => 'en', 'text' => 'absent students {date}'],
        ['language' => 'en', 'text' => 'absent students in {class} {section} {month}'],
        ['language' => 'hi-Latn', 'text' => '{class} mein kaun absent tha'],
    ]]));

    expect(phrasingsOn())->toBe([
        'en' => ['who was absent in 6 A today', 'absent students in {class} {section} {date}'],
    ]);
});

it('drops a phrasing with a word that flips the meaning, in every language', function () {
    keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this, ['phrasings' => [
        ['language' => 'en', 'text' => 'who was present in {class} {section} {date}'],
        ['language' => 'en', 'text' => 'which girls were absent in {class} {section} {date}'],
        ['language' => 'en', 'text' => 'absentees of {class} {section} {date}'],
        ['language' => 'hi-Latn', 'text' => '{class} {section} mein {date} kaun hazir tha'],
        ['language' => 'hi-Latn', 'text' => '{class} {section} mein {date} kaun gayab tha'],
        ['language' => 'hi', 'text' => '{class} {section} में {date} कौन उपस्थित था'],
        ['language' => 'hi', 'text' => '{class} {section} में {date} कौन अनुपस्थित था'],
    ]]));

    expect(phrasingsOn())->toBe([
        'en' => ['who was absent in 6 A today', 'absentees of {class} {section} {date}'],
        'hi-Latn' => ['{class} {section} mein {date} kaun gayab tha'],
        'hi' => ['{class} {section} में {date} कौन अनुपस्थित था'],
    ]);

    $checker = app(PhrasingChecker::class);
    expect($checker->sameMeaning($checker->polarity('fee dues of class 6'), $checker->polarity('{class} ki bakaya fees')))->toBeTrue()
        ->and($checker->sameMeaning($checker->polarity('fee dues of class 6'), $checker->polarity('{class} की जमा फीस')))->toBeFalse()
        ->and($checker->sameMeaning($checker->polarity('students below 75 percent'), $checker->polarity('students above {number} percent')))->toBeFalse()
        ->and($checker->sameMeaning($checker->polarity('how many students'), $checker->polarity('how many boys')))->toBeFalse();
});

it('keeps neither phrasing when two saved queries share one, and shows the clash', function () {
    keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this, ['phrasings' => [
        ['language' => 'en', 'text' => 'attendance problems {class} {section} {date}'],
    ]]));

    // Another query (late students) whose phrasing is the same words.
    keepQuery($this->admin, 'who came late in 6 A today', absentQuery($this, [
        'sql' => "SELECT a.name FROM ds_attendance a WHERE a.class_id = :class_id AND a.section_id = :section_id AND a.date = :date AND a.status = 'L' LIMIT 100",
        'hash' => sha1('late-by-section-day'),
        'english' => 'who came late in 6 A today',
        'phrasings' => [['language' => 'en', 'text' => 'attendance problems in {class} {section} {date}']],
    ]));

    $clashing = ChatbotQueryPhrasing::query()->where('normalized', 'attendance problem {class} {section} {date}')->get();

    expect(ChatbotSavedQuery::query()->count())->toBe(2)
        ->and($clashing)->toHaveCount(2)
        ->and($clashing->pluck('status')->unique()->all())->toBe([ChatbotQueryPhrasing::OFF])
        ->and($clashing->pluck('saved_query_id')->unique())->toHaveCount(2);
});

it('matches exactly, then closely with “Showing results for”, only among approved queries', function () {
    approvedQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));
    $saved = app(SavedQueries::class);

    // Word order and stop words do not matter for the exact form.
    $exact = $saved->match($this->admin, 'list of absentees 6 B today', 'en');
    expect($exact)->not->toBeNull()
        ->and($exact->score)->toBe(1.0)
        ->and($exact->slots)->toBe(['class_id' => $this->six->id, 'section_id' => $this->b->id, 'date' => 'today']);

    // Fewer words than any phrasing: close, not the same.
    $close = $saved->match($this->admin, 'absentees 6 B today', 'en');
    expect($close)->not->toBeNull()
        ->and($close->score)->toBeGreaterThanOrEqual(0.85)->toBeLessThan(1.0);

    $reply = $saved->replay($this->admin, $close);
    expect($reply->correctedTo)->toBe('Absent students in Class VI B today')
        ->and(collect($reply->table['rows'])->flatten()->all())->toContain('Bela Singh');

    // A different slot set, or the opposite word, is never a match.
    expect($saved->match($this->admin, 'list of absentees 6 B', 'en'))->toBeNull()
        ->and($saved->match($this->admin, 'list of present students 6 B today', 'en'))->toBeNull();
});

it('offers a near saved query as “Did you mean”, and learns the question from a 👍 on the choice', function () {
    approvedQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));
    $bot = app(ChatbotService::class);

    $question = 'kids gone 6 B today';
    $asked = savedAsk($this->admin, $question);
    $choice = collect($asked->suggestions)->first(fn (array $s) => str_starts_with($s['key'], 'sq:'));

    expect($asked->outcome)->toBe(ChatReply::SUGGESTED)
        ->and($choice)->not->toBeNull()
        ->and($choice['key'])->toContain('section_id='.$this->b->id);

    $picked = $bot->pick($this->admin, $asked->logId, $choice['key']);
    expect($picked->matchedKey)->toStartWith('sq:')
        ->and(collect($picked->table['rows'] ?? [])->flatten()->all())->toContain('Bela Singh')
        ->and(ChatLog::query()->find($asked->logId)->picked_key)->toBe($choice['key']);

    $bot->feedback($this->admin, $asked->logId, true);

    expect(ChatbotQueryPhrasing::query()->where('phrasing', $question)->where('source', ChatbotQueryPhrasing::SOURCE_ASKED)->value('status'))->toBe(ChatbotQueryPhrasing::ON);

    // Asked again - now an exact match, answered at once.
    $again = savedAsk($this->admin, 'kids gone 6 A today');
    expect($again->matchedKey)->toStartWith('sq:')
        ->and(collect($again->table['rows'] ?? [])->flatten()->all())->toContain('Rahul Sharma');
});

it('offers saved queries while typing, to the same role only', function () {
    approvedQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));

    $typed = app(ChatbotService::class)->autocomplete($this->admin, 'absentees 6 B tod');
    $mine = collect($typed)->first(fn (array $s) => str_starts_with($s['key'], 'sq:'));

    expect($mine)->not->toBeNull()
        ->and($mine['label'])->toContain('Class VI')
        ->and(collect(app(ChatbotService::class)->autocomplete($this->teacher, 'absentees 6 B tod'))->pluck('key')->filter(fn ($k) => str_starts_with($k, 'sq:'))->all())->toBe([]);

    $opened = app(ChatbotService::class)->open($this->admin, $mine['key']);
    expect($opened->matchedKey)->toStartWith('sq:');
});
