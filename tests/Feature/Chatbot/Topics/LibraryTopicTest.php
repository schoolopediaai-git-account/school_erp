<?php

use App\Models\Guardian;
use App\Models\Library\Library;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibrarySetupService;
use App\Support\Access\LibraryScope;
use App\Support\Chatbot\ChatReply;
use Illuminate\Support\Carbon;

require_once __DIR__.'/../fixture.php';

/*
| The library's chatbot questions (Data/Topics/Library). Two libraries:
| Primary (class VI, librarian Asha) and Senior (class VII, librarian Mohan).
| On Wednesday 9 September 2026:
|
|   Primary  Godan (2 copies)        - Rahul Sharma has one, 5 days late
|            Harry Potter (1 copy)   - Bela Singh has it, due back today
|   Senior   Wings of Fire (1 copy)  - Chirag Rao has it, 5 days late
*/

beforeEach(function () {
    chatbotSchool($this);
    // The library's help article too, as on a live school (help_docs '*').
    config(['chatbot.help_docs' => [...config('chatbot.help_docs'), 'library']]);
    app(DataTopics::class)->forget();
    $this->actingAs($this->admin);

    $librarian = Role::where('code', 'librarian')->value('id');
    $this->asha = chatbotStaffUser($this, $librarian);
    $this->mohan = chatbotStaffUser($this, $librarian);

    $setup = app(LibrarySetupService::class);
    $this->primary = $setup->save(null, ['name' => 'Primary Library', 'code' => 'P', ...Library::RULE_DEFAULTS, 'is_active' => true], [$this->six->id], [$this->asha->staff->id]);
    $this->senior = $setup->save(null, ['name' => 'Senior Library', 'code' => 'S', ...Library::RULE_DEFAULTS, 'is_active' => true], [$this->seven->id], [$this->mohan->staff->id]);

    $books = app(LibraryBookService::class);
    $godan = $books->addCopies($books->save(null, ['library_id' => $this->primary->id, 'title' => 'Godan', 'author' => 'Premchand']), 2)->values();
    $harry = $books->addCopies($books->save(null, ['library_id' => $this->primary->id, 'title' => 'Harry Potter and the Philosopher’s Stone']), 1)->first();
    $wings = $books->addCopies($books->save(null, ['library_id' => $this->senior->id, 'title' => 'Wings of Fire']), 1)->first();

    $members = app(LibraryMembershipService::class);
    $desk = app(LibraryCirculationService::class);

    $this->travelTo(Carbon::parse('2026-08-20 10:00'));
    $desk->issue($members->memberFor($this->primary, $this->rahulS), [$godan[0]]);
    $desk->issue($members->memberFor($this->senior, $this->chirag), [$wings]);

    $this->travelTo(Carbon::parse('2026-09-09 09:00'));
    $desk->issue($members->memberFor($this->primary, $this->bela), [$harry], Carbon::parse('2026-09-09'));

    $this->travelTo(Carbon::parse('2026-09-09 10:00'));
    app(LibraryScope::class)->forget();
});

if (! function_exists('libraryTopicAsk')) {
    function libraryTopicAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);
        app(LibraryScope::class)->forget();

        return app(ChatbotService::class)->ask($user, $text);
    }
}

it('says whether a book is on the shelf, and when a given-out one comes back', function () {
    $godan = libraryTopicAsk($this->asha, 'is the book godan available');
    $harry = libraryTopicAsk($this->asha, 'is harry potter book available');

    expect($godan->outcome)->toBe(ChatReply::ANSWERED)
        ->and($godan->matchedKey)->toBe('intent:library_book_available')
        ->and($godan->text)->toContain('Godan by Premchand: yes - 1 of 2 copies on the shelf')
        ->and($harry->matchedKey)->toBe('intent:library_book_available')
        ->and($harry->text)->toContain('not now - all 1 copy is given out, the first is due back on 09/09/2026')
        ->and(libraryTopicAsk($this->asha, 'is the book Gitanjali available')->text)->toContain('could not find a book called “gitanjali”');
});

it('lists the late books of the librarian’s own library only', function () {
    $asha = libraryTopicAsk($this->asha, 'which library books are overdue');
    $mohan = libraryTopicAsk($this->mohan, 'which library books are overdue');

    expect($asha->matchedKey)->toBe('intent:library_overdue')
        ->and($asha->text)->toContain('1 book is late', 'Rahul Sharma (VI / A) - Godan, 5 days late')
        ->not->toContain('Chirag', 'Wings of Fire')
        ->and($mohan->text)->toContain('Chirag Rao', 'Wings of Fire')
        ->not->toContain('Rahul', 'Godan')
        ->and(collect($asha->links)->pluck('label'))->toContain('Open Late books');

    // The admin sees every library, each named.
    expect(libraryTopicAsk($this->admin, 'overdue library books')->text)->toContain('Primary Library: 1 book is late', 'Senior Library: 1 book is late');
});

it('lists the books due back today', function () {
    $reply = libraryTopicAsk($this->asha, 'library books due today');

    expect($reply->matchedKey)->toBe('intent:library_due_today')
        ->and($reply->text)->toContain('1 book due back today', 'Bela Singh (VI / B) - Harry Potter')
        ->not->toContain('Godan');

    expect(libraryTopicAsk($this->mohan, 'library books due today')->text)->toBe('No library books are due back today.');
});

it('tells the books a borrower has, inside the librarian’s libraries', function () {
    $reply = libraryTopicAsk($this->asha, 'books issued to Rahul Sharma');

    expect($reply->matchedKey)->toBe('intent:library_member_books')
        ->and($reply->text)->toContain('Rahul Sharma (VI / A', 'has 1 library book', 'Godan - was due on 04/09/2026, 5 days late');

    // Mohan's library never lent to Rahul: not even found.
    expect(libraryTopicAsk($this->mohan, 'which books has Rahul Sharma borrowed')->text)->toContain('could not find “rahul sharma”')->not->toContain('Godan');
});

it('gives today’s figures of the librarian’s library', function () {
    $reply = libraryTopicAsk($this->asha, 'how many books are in the library');

    expect($reply->matchedKey)->toBe('intent:library_summary')
        ->and($reply->text)->toContain('Primary Library: 2 books (3 copies).', 'Today: 1 given out, 0 taken back.', 'Out now: 2, of which 1 past the return date.')
        ->not->toContain('Senior');

    // No name: the day's figures, not a borrower's books.
    expect(libraryTopicAsk($this->asha, 'how many books issued today')->text)->toContain('Today: 1 given out');
});

it('refuses the desk questions to a role without the library pages', function () {
    $reply = libraryTopicAsk($this->teacher, 'which library books are overdue');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->matchedKey)->toBe('intent:library_overdue')
        ->and($reply->text)->not->toContain('Rahul');

    expect(libraryTopicAsk($this->teacher, 'books issued to Rahul Sharma')->outcome)->toBe(ChatReply::DENIED);
});

it('leaves “how do I issue a book” to the help articles', function () {
    expect((string) libraryTopicAsk($this->asha, 'how do I issue a book')->matchedKey)->not->toStartWith('intent:library_');
});

it('tells a parent the books their own child has out', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $this->rahulS->fresh()->family_id, 'name' => 'Mahesh Sharma', 'user_id' => $parent->id]);

    $reply = libraryTopicAsk($parent, 'which library books has my child borrowed');

    expect($reply->matchedKey)->toBe('intent:library_child_books')
        ->and($reply->text)->toContain('Rahul has 1 library book', 'Godan - was due on 04/09/2026, 5 days late')
        ->not->toContain('Bela', 'Harry', 'Chirag');

    // The catalogue of the child's library, and not another's.
    expect(libraryTopicAsk($parent, 'is godan book available')->text)->toContain('1 of 2 copies')
        ->and(libraryTopicAsk($parent, 'is wings of fire book available')->text)->toContain('could not find');
});

it('answers the AI tool the same way, in the person’s libraries', function () {
    $this->actingAs($this->mohan);
    $run = app(AnswerTools::class)->run($this->mohan, false, 'library_book_available', ['name' => 'Wings of Fire']);

    expect($run['ok'])->toBeTrue()
        ->and($run['text'])->toContain('Wings of Fire: not now');

    $this->actingAs($this->teacher);
    expect(app(AnswerTools::class)->run($this->teacher, false, 'library_overdue', [])['ok'])->toBeFalse();
});
