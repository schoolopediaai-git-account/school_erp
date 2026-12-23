<?php

use App\Models\Guardian;
use App\Models\Role;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The Smart class questions (Data/Topics/SmartClass.php): what is on the
| E-library shelf, which PDFs were opened most, and Games / Quiz - each read
| as the asking person, never more than the E-library pages show them.
|
| Wednesday 9 September 2026 (the chatbot fixture). The teacher teaches VI A,
| but since plan 3.3 that no longer limits what they read: the E-library has
| its own classes, and everybody reads every one.
|
|   E-library class "Class VI"   Mathematics -> Fractions: Worksheet one,
|                                Worksheet two (parents not ticked), Staff key
|                                (staff not ticked), whole chapter Fractions in full
|   E-library class "Class VII"  Mathematics -> Decimals: Decimal sheet
|   E-library class "Nursery"    (no ERP class of that name) Rhymes -> Songs: Twinkle
|   Novel (general):             Story one
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $this->classSix = ElibraryClass::factory()->create(['name' => 'Class VI', 'sort_order' => 6]);
    $this->classSeven = ElibraryClass::factory()->create(['name' => 'Class VII', 'sort_order' => 7]);
    $this->nursery = ElibraryClass::factory()->create(['name' => 'Nursery', 'sort_order' => 0]);

    $sixMaths = Subject::factory()->inClass($this->classSix)->create(['name' => 'Mathematics']);
    $sevenMaths = Subject::factory()->inClass($this->classSeven)->create(['name' => 'Mathematics']);
    $rhymes = Subject::factory()->inClass($this->nursery)->create(['name' => 'Rhymes']);
    $novel = Subject::factory()->general()->create(['name' => 'Novel']);
    $sixChapter = Chapter::factory()->create(['subject_id' => $sixMaths->id, 'number' => '1', 'name' => 'Fractions']);
    $sixTopic = Topic::factory()->create(['chapter_id' => $sixChapter->id, 'name' => 'Adding']);
    $sevenChapter = Chapter::factory()->create(['subject_id' => $sevenMaths->id, 'name' => 'Decimals']);
    $sevenTopic = Topic::factory()->create(['chapter_id' => $sevenChapter->id]);
    $songs = Chapter::factory()->create(['subject_id' => $rhymes->id, 'number' => null, 'name' => 'Songs']);

    $this->docs = [
        'one' => Document::factory()->onTopic($sixTopic)->create(['title' => 'Worksheet one']),
        'two' => Document::factory()->onTopic($sixTopic)->readers(parents: false)->create(['title' => 'Worksheet two']),
        'key' => Document::factory()->onTopic($sixTopic)->readers(staff: false)->create(['title' => 'Staff key']),
        'whole' => Document::factory()->wholeChapter($sixChapter)->create(['title' => 'Fractions in full']),
        'seven' => Document::factory()->onTopic($sevenTopic)->create(['title' => 'Decimal sheet']),
        'twinkle' => Document::factory()->wholeChapter($songs)->create(['title' => 'Twinkle']),
        'novel' => Document::factory()->create(['subject_id' => $novel->id, 'title' => 'Story one']),
    ];

    app(ElibraryScope::class)->forget();

    $this->ask = function (User $user, string $text): ChatReply {
        $this->actingAs($user);
        app(ElibraryScope::class)->forget();
        app(ParentScope::class)->forget();

        return app(ChatbotService::class)->ask($user, $text, null);
    };
});

it('tells a teacher the PDFs of the E-library class they name, staff ticks only, and the general subjects', function () {
    $reply = ($this->ask)($this->teacher, 'how many pdfs are in the e-library for class 6');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:elibrary_shelf')
        // One, two and the whole chapter - not the key that staff are not ticked for.
        ->and($reply->text)->toContain('Class VI: 3 PDFs - Mathematics 3.')
        ->and($reply->text)->toContain('General books (for everybody): 1 PDF - Novel 1.')
        ->and($reply->text)->not->toContain('Class VII');

    expect($reply->links[0]['url'] ?? '')->toContain('class='.$this->classSix->id);
});

it('lets a teacher ask about any E-library class - there are no "own classes" any more', function () {
    expect(($this->ask)($this->teacher, 'how many pdfs are in the e-library for class 7')->text)
        ->toContain('Class VII: 1 PDF - Mathematics 1.');

    // A class the ERP does not have, named by its E-library name.
    expect(($this->ask)($this->teacher, 'how many pdfs are in the e-library for nursery')->text)
        ->toContain('Nursery: 1 PDF - Rhymes 1.')
        ->not->toContain('Class VI:');
});

it('lists every E-library class when none is named, and asks for one when there are many', function () {
    $text = ($this->ask)($this->admin, 'which books are there in the e-library')->text;

    expect($text)->toContain('Nursery: 1 PDF - Rhymes 1.')
        ->toContain('Class VI: 3 PDFs - Mathematics 3.')
        ->toContain('Class VII: 1 PDF - Mathematics 1.')
        ->toContain('Novel 1');

    ElibraryClass::factory()->create(['name' => 'Class VIII', 'sort_order' => 8]);

    expect(($this->ask)($this->admin, 'which books are there in the e-library')->text)
        ->toContain('Name a class')
        ->toContain('Nursery, Class VI, Class VII, Class VIII')
        ->toContain('Novel 1');
});

it('tells a parent about any E-library class they name, parents ticks only - not only their child\'s', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $this->rahulS->fresh()->family_id, 'name' => 'Parent of Rahul', 'user_id' => $parent->id]);

    $six = ($this->ask)($parent, 'e-library pdfs available for class 6');

    expect($six->outcome)->toBe(ChatReply::ANSWERED)
        ->and($six->matchedKey)->toBe('intent:elibrary_shelf')
        // One, the key (parents ticked) and the whole chapter - not two.
        ->and($six->text)->toContain('Class VI: 3 PDFs - Mathematics 3.')
        ->and($six->text)->toContain('Novel 1');

    // Rahul is in VI; VII is open to his parent all the same.
    expect(($this->ask)($parent, 'e-library pdfs available for class 7')->text)->toContain('Class VII: 1 PDF - Mathematics 1.');
});

it('gives the most opened PDFs of a month to whoever has the report, and nobody else', function () {
    $open = fn (Document $doc, User $who, string $at) => DocumentOpen::query()->create([
        'document_id' => $doc->id, 'user_id' => $who->id, 'opened_at' => $at, 'via' => DocumentOpen::WEB,
    ]);
    $open($this->docs['one'], $this->teacher, '2026-09-02 09:00:00');
    $open($this->docs['one'], $this->admin, '2026-09-03 09:00:00');
    $open($this->docs['novel'], $this->teacher, '2026-09-04 09:00:00');
    $open($this->docs['seven'], $this->admin, '2026-08-20 09:00:00');

    $reply = ($this->ask)($this->admin, 'which e-library pdfs were opened most this month');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:elibrary_opened')
        ->and($reply->text)->toContain('In September 2026: 2 PDFs were opened 3 times by 2 people.')
        ->and($reply->text)->toContain('- Worksheet one (Class VI, Mathematics): 2 times')
        ->and($reply->text)->toContain('- Story one (Novel): 1 time')
        ->and($reply->text)->not->toContain('Decimal sheet');

    expect(($this->ask)($this->admin, 'most opened e-library pdfs last month')->text)->toContain('Decimal sheet');

    // A teacher has no E-library report.
    expect(($this->ask)($this->teacher, 'which e-library pdfs were opened most this month')->outcome)->toBe(ChatReply::DENIED);
});

it('says Games and Quiz are coming soon', function () {
    $reply = ($this->ask)($this->teacher, 'when will games open');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:smartclass_coming_soon')
        ->and($reply->text)->toContain('Games: coming soon.')
        ->and($reply->text)->toContain('Quiz: coming soon.');
});

it('leaves "how do I" and "what is" questions to the Smart class help guide', function () {
    config(['chatbot.help_docs' => [...config('chatbot.help_docs'), 'smart-class']]);
    app()->forgetScopedInstances();

    expect((string) ($this->ask)($this->admin, 'how do I upload a chapter pdf in the e-library')->matchedKey)->toStartWith('help:smart-class#')
        ->and((string) ($this->ask)($this->admin, 'what is a general subject in the e-library')->matchedKey)->toStartWith('help:smart-class#');
});

it('answers as AI tools', function () {
    $shelf = app(AnswerTools::class)->run($this->teacher, false, 'elibrary_shelf', ['class_name' => 'Class VII']);

    expect($shelf['ok'])->toBeTrue()
        ->and(json_encode($shelf))->toContain('Class VII: 1 PDF - Mathematics 1.')
        ->and(json_encode(app(AnswerTools::class)->run($this->teacher, false, 'elibrary_shelf', ['class_name' => 'Class IX'])))->toContain('no class called')
        ->and(app(AnswerTools::class)->run($this->admin, false, 'elibrary_opened', [])['ok'])->toBeTrue()
        ->and(app(AnswerTools::class)->run($this->teacher, false, 'smartclass_coming_soon', [])['ok'])->toBeTrue();
});
