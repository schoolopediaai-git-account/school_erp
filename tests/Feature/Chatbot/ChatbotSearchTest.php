<?php

use App\Livewire\Chatbot\ChatDrawer;
use App\Models\ChatLog;
use App\Models\KbQuestion;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\HelpAnswers;
use App\Services\Chatbot\HelpLibrary;
use App\Services\Chatbot\KnowledgeIndex;
use App\Support\Chatbot\ChatReply;
use Livewire\Livewire;

/*
| The chatbot searches like a search engine (owner, 2026-10-22): words are
| matched by their root, a sure answer carries related answers, a respelt
| question says what it was read as, a weak match is a list rather than "I do
| not know", and the box suggests answers while the person types - each only
| what the person may open.
*/

require_once __DIR__.'/fixture.php';

beforeEach(function () {
    chatbotSchool($this);
    $this->bot = app(ChatbotService::class);
});

function searchAsk(User $user, string $text): ChatReply
{
    test()->actingAs($user);

    return app(ChatbotService::class)->ask($user, $text);
}

it('matches a word by its root', function (string $a, string $b) {
    expect(KnowledgeIndex::root($a))->toBe(KnowledgeIndex::root($b));
})->with([
    ['adding', 'add'],
    ['added', 'add'],
    ['adds', 'add'],
    ['making', 'make'],
    ['issued', 'issue'],
    ['issuing', 'issue'],
    ['cancelled', 'cancel'],
    ['classes', 'class'],
    ['stopped', 'stop'],
    ['using', 'use'],
    ['entries', 'entry'],
]);

it('leaves short words, words ending in -us or -ss, and tokens with digits alone', function () {
    expect(KnowledgeIndex::root('fee'))->toBe('fee')
        ->and(KnowledgeIndex::root('status'))->toBe('status')
        ->and(KnowledgeIndex::root('class'))->toBe('class')
        ->and(KnowledgeIndex::root('dt20260912'))->toBe('dt20260912');
});

it('finds the same article whatever form of the verb is typed', function () {
    foreach (['how do I add a new student', 'adding a new student', 'added new students'] as $question) {
        expect(searchAsk($this->admin, $question))
            ->outcome->toBe(ChatReply::ANSWERED)
            ->matchedKey->toBe('help:students#add-a-new-student');
    }
});

it('puts related answers under a sure one - never the answer itself, only what the person may open', function () {
    $reply = searchAsk($this->admin, 'how do I add a new student');
    $keys = array_column($reply->related, 'key');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->related)->not->toBeEmpty()
        ->and(count($reply->related))->toBeLessThanOrEqual(3)
        ->and($keys)->not->toContain($reply->matchedKey);

    $help = app(HelpAnswers::class);

    foreach ($keys as $key) {
        expect(str_starts_with($key, 'help:') || str_starts_with($key, 'menu:'))->toBeTrue()
            ->and($help->allows($this->admin, $key))->toBeTrue();
    }

    foreach ($reply->related as $result) {
        expect($result['label'])->not->toBe('')->not->toBe($result['key']);
    }
});

it('says what a misspelt question was read as', function () {
    // "attendanse" is respelt by the fuzzy step. (A common misspelling the
    // synonym list already knows, such as "atendance", is not a respelling.)
    $reply = searchAsk($this->admin, 'how do I mark attendanse');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->correctedTo)->toBe('how do i mark attendance');

    expect(searchAsk($this->admin, 'how to colect fees')->correctedTo)->toBe('how to collect fees');

    expect(searchAsk($this->admin, 'how do I mark attendance')->correctedTo)->toBeNull();
});

it('offers a list for a weak match rather than “I do not know”', function () {
    // "calendar colour" shares only a weak word or two with the docs.
    $reply = searchAsk($this->admin, 'calendar colour');

    expect($reply->outcome)->toBe(ChatReply::SUGGESTED)
        ->and($reply->suggestions)->not->toBeEmpty()
        ->and(count($reply->suggestions))->toBeLessThanOrEqual((int) config('chatbot.suggestions'));

    expect(searchAsk($this->admin, 'guava tree')->outcome)->toBe(ChatReply::UNANSWERED);
});

it('opens a result by its key, logs it, and learns nothing from it', function () {
    $before = KbQuestion::count();

    $reply = $this->bot->open($this->admin, 'help:students#add-a-new-student');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->steps)->not->toBeEmpty()
        ->and($reply->logId)->not->toBeNull()
        ->and(KbQuestion::count())->toBe($before)
        ->and(ChatLog::find($reply->logId)->matched_key)->toBe('help:students#add-a-new-student');
});

it('will not open an answer outside the person’s role', function () {
    $help = app(HelpAnswers::class);
    $hidden = collect(app(HelpLibrary::class)->articles())
        ->first(fn (array $a) => ! $help->allows($this->teacher, $a['key']));

    expect($hidden)->not->toBeNull();

    $reply = $this->bot->open($this->teacher, $hidden['key']);

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->steps)->toBe([]);

    // Nor a key that does not exist.
    expect($this->bot->open($this->teacher, 'help:nothing#here')->outcome)->toBe(ChatReply::DENIED);
});

it('suggests answers while the person types, the last word half-typed', function () {
    $this->actingAs($this->admin);

    $labels = array_column($this->bot->autocomplete($this->admin, 'add a new stu'), 'label');

    expect($labels)->toContain('Add a new student')
        ->and(count($labels))->toBeLessThanOrEqual(5)
        ->and(count($labels))->toBe(count(array_unique($labels)));
});

it('suggests nothing for a short box, another language, or somebody who may not use the bot', function () {
    $this->actingAs($this->admin);

    expect($this->bot->autocomplete($this->admin, 'ad'))->toBe([])
        ->and($this->bot->autocomplete($this->admin, 'नया छात्र'))->toBe([])
        ->and($this->bot->autocomplete($this->admin, 'naya student kaise add karein'))->toBe([]);
});

it('suggests only answers the person may open', function () {
    $this->actingAs($this->teacher);
    $help = app(HelpAnswers::class);

    foreach (['add', 'fees coll', 'mark attend', 'library bo'] as $typed) {
        foreach ($this->bot->autocomplete($this->teacher, $typed) as $hint) {
            expect($help->allows($this->teacher, $hint['key']))->toBeTrue("{$hint['key']} for “{$typed}”");
        }
    }
});

it('shows suggestions under the box as the person types, and opens one', function () {
    $component = Livewire::actingAs($this->admin)->test(ChatDrawer::class)
        ->call('openChat')
        ->set('draft', 'add a new stu')
        ->assertSee('Suggested answers')
        ->assertSee('Add a new student')
        ->call('openHint', 'help:students#add-a-new-student')
        ->assertSet('draft', '');

    $messages = $component->get('messages');

    expect($messages[0]['from'])->toBe('user')
        ->and($messages[0]['text'])->toBe('Add a new student')
        ->and($messages[1]['outcome'])->toBe(ChatReply::ANSWERED)
        ->and($messages[1]['steps'])->not->toBeEmpty();
});

it('ignores a suggestion that was not offered for what is in the box', function () {
    Livewire::actingAs($this->admin)->test(ChatDrawer::class)
        ->call('openChat')
        ->set('draft', 'add a new stu')
        ->call('openHint', 'help:somewhere#else')
        ->assertSet('messages', []);
});

it('shows related answers under an answer, and opens one as a result', function () {
    $component = Livewire::actingAs($this->admin)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'how do I add a new student')
        ->assertSee('Related answers');

    $reply = $component->get('messages')[1];
    $first = $reply['related'][0];

    $component->call('openResult', $reply['id'], $first['key']);
    $messages = $component->get('messages');

    expect($messages)->toHaveCount(4)
        ->and($messages[2]['text'])->toBe($first['label'])
        ->and($messages[3]['from'])->toBe('bot');

    // A key that was not among that answer's results does nothing.
    $component->call('openResult', $reply['id'], 'help:somewhere#else');
    expect($component->get('messages'))->toHaveCount(4);
});

it('shows what a misspelt question was read as', function () {
    Livewire::actingAs($this->admin)->test(ChatDrawer::class)
        ->call('openChat')
        ->call('ask', 'how do I mark attendanse')
        ->assertSee('Showing results for:')
        ->assertSee('how do i mark attendance');
});
