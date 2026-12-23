<?php

use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Access;
use App\Services\Chatbot\HelpAnswers;
use App\Services\Chatbot\HelpLibrary;
use App\Services\Chatbot\KnowledgeIndex;
use App\Services\Chatbot\Normalizer;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/fixture.php';

/*
| The help library for two audiences: English articles read from the docs,
| "done by" naming the roles, and parent articles kept apart from staff
| ones. English only (owner, 2026-10-22): a hinglish/ folder left behind is
| not read. Fixture docs in a folder of their own, so docs being written
| today cannot change what these tests expect.
*/

beforeEach(function () {
    chatbotSchool($this);

    $this->docs = sys_get_temp_dir().'/erp-help-'.uniqid();
    File::ensureDirectoryExists($this->docs.'/hinglish');

    helpDoc($this->docs.'/guide.md', <<<'MD'
        ---
        title: Guide
        abilities: [students.view]
        keywords:
          - signature
        ---

        # Guide

        ## Sign the register

        1. Open **Academics → Students** and pick the register.
        2. Write the remark for the register entry.
        3. Sign the register entry at the bottom. <!-- step-ability: chatbottest.sign -->

        Signed registers cannot be changed.

        ## Things that go wrong

        - The register entry has no remark field — pick the register again and write the remark.
        - Another unrelated problem with photographs uploading slowly.
        MD);

    helpDoc($this->docs.'/hinglish/guide.md', <<<'MD'
        ---
        title: Guide
        abilities: [students.view]
        keywords:
          - signature
        ---

        # Guide

        ## Register par dastakhat karein

        1. **Academics → Students** kholein aur register chunein.
        2. Register entry ka remark likhein.
        3. Neeche register entry par dastakhat karein. <!-- step-ability: chatbottest.sign -->

        Dastakhat wale register badle nahi ja sakte.

        ## Kya galat ho sakta hai

        - Register entry mein remark ka khana nahi hai — register dobara chunein aur remark likhein.
        - Photographs dheere upload hone ki ek alag pareshani.
        MD);

    helpDoc($this->docs.'/family.md', "---\ntitle: For parents\nabilities: []\naudience: parent\n---\n\n## See your child's homework\n\n1. Open Homework from the menu.\n");
    helpDoc($this->docs.'/staffnotes.md', "---\ntitle: Notes\nabilities: []\naudience: teacher, principal, parent\n---\n\n## Write a staff note\n\n1. Open the notes and write one.\n");

    config(['chatbot.help_path' => $this->docs, 'chatbot.help_docs' => ['*']]);
    app()->forgetScopedInstances();
});

afterEach(function () {
    File::deleteDirectory($this->docs);
});

function helpDoc(string $path, string $markdown): void
{
    File::put($path, $markdown);
}

/** A parent's login for Rahul Sharma's family. */
function helpParent(object $test): User
{
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    $test->rahulS->father->update(['user_id' => $parent->id]);
    app(ParentScope::class)->forget();
    app(TeachingScope::class)->forget();
    app(RoleAbilities::class)->forget();

    return $parent->fresh();
}

it('reads an article from the English doc, and ignores a hinglish folder', function () {
    $article = app(HelpLibrary::class)->find('help:guide#sign-the-register');

    expect($article['title'])->toBe('Sign the register')
        ->and(array_column($article['steps'], 'text'))->toBe([
            'Open Academics → Students and pick the register.',
            'Write the remark for the register entry.',
            'Sign the register entry at the bottom.',
        ])
        ->and($article['body'])->toBe('Signed registers cannot be changed.')
        ->and($article['tips'])->toHaveCount(1)
        ->and($article['tips'][0])->toStartWith('The register entry has no remark field')
        ->and($article['ability'])->toBe('students.view')
        ->and($article['steps'][0]['route'])->toBe('students.index')
        ->and($article['steps'][2]['ability'])->toBe('chatbottest.sign')
        ->and($article)->not->toHaveKeys(['title_hg', 'body_hg', 'tips_hg']);

    // The hinglish/guide.md twin made no article of its own.
    expect(array_column(app(HelpLibrary::class)->articles(), 'title'))->not->toContain('Register par dastakhat karein');

    $reply = app(HelpAnswers::class)->answer($this->admin, 'help:guide#sign-the-register', 'en');
    expect($reply)->not->toBeNull()
        ->and($reply->text)->toContain('Sign the register')
        ->and($reply->steps[0]['text'])->toBe('Open Academics → Students and pick the register.')
        ->and($reply->steps[0]['url'])->toBe(route('students.index'))
        ->and($reply->tips[0])->toStartWith('The register entry has no remark field');
});

it('names the roles that do a step that is someone else’s job', function () {
    chatbotRole('chatsigner', ['chatbottest.sign']);
    chatbotRole('chatchecker', ['chatbottest.sign', 'students.view']);

    expect(app(Access::class)->rolesWith('chatbottest.sign'))->toBe(['Chatchecker', 'Chatsigner']);

    $en = app(HelpAnswers::class)->steps($this->admin, 'help:guide#sign-the-register');
    expect($en[2]['url'])->toBeNull()
        ->and($en[2]['text'])->toStartWith('(Done by Chatchecker, Chatsigner) ')
        ->and($en[2]['text'])->toEndWith('Sign the register entry at the bottom.')
        ->and($en[2]['text'])->not->toContain('Super admin');

    // The checker holds the ability: the step is theirs, plain.
    $checker = chatbotStaffUser($this, Role::where('code', 'chatchecker')->value('id'));
    expect(app(HelpAnswers::class)->steps($checker, 'help:guide#sign-the-register')[2]['text'])->toBe('Sign the register entry at the bottom.');
});

it('names the permission when no role holds the ability', function () {
    expect(app(Access::class)->rolesWith('chatbottest.sign'))->toBe([]);

    $steps = app(HelpAnswers::class)->steps($this->admin, 'help:guide#sign-the-register');

    expect($steps[2]['text'])->toStartWith('(Done by someone with the');
});

it('shows a parent the parent articles only', function () {
    $parent = helpParent($this);
    $help = app(HelpAnswers::class);

    expect($help->allows($parent, 'help:family#see-your-childs-homework'))->toBeTrue()
        ->and($help->answer($parent, 'help:family#see-your-childs-homework', 'en'))->not->toBeNull()
        // A staff doc that mentions parents is still a staff doc.
        ->and($help->allows($parent, 'help:staffnotes#write-a-staff-note'))->toBeFalse()
        ->and($help->answer($parent, 'help:staffnotes#write-a-staff-note', 'en'))->toBeNull()
        ->and($help->steps($parent, 'help:staffnotes#write-a-staff-note'))->toBe([]);
});

it('does not show staff the parent articles', function () {
    $help = app(HelpAnswers::class);

    expect($help->allows($this->admin, 'help:family#see-your-childs-homework'))->toBeFalse()
        ->and($help->answer($this->admin, 'help:family#see-your-childs-homework', 'en'))->toBeNull()
        ->and($help->allows($this->admin, 'help:staffnotes#write-a-staff-note'))->toBeTrue();
});

it('finds an article from an English question', function () {
    $normalizer = app(Normalizer::class);
    $index = app(KnowledgeIndex::class);
    $top = fn (string $q) => $index->rank($normalizer->words($q), null, 0.6)[0]['key'] ?? null;

    expect($top('how do I sign the register'))->toBe('help:guide#sign-the-register')
        ->and($top('how do I see my child homework'))->toBe('help:family#see-your-childs-homework');
});

it('keeps a real doc’s tips section out of the articles', function () {
    // docs/help/attendance.md ends on "When something does not work",
    // academic-sessions.md on "Things that go wrong": tips, not articles.
    config(['chatbot.help_path' => null, 'chatbot.help_docs' => ['attendance', 'academic-sessions']]);
    app()->forgetScopedInstances();

    $articles = app(HelpLibrary::class)->articles();

    expect($articles)->not->toBeEmpty()
        ->and(array_column($articles, 'key'))->not->toContain('help:attendance#when-something-does-not-work')
        ->and(array_column($articles, 'key'))->not->toContain('help:academic-sessions#things-that-go-wrong')
        ->and(collect($articles)->first(fn (array $a) => $a['tips'] !== []))->not->toBeNull();

    foreach ($articles as $article) {
        expect($article['title'].' '.implode(' ', array_column($article['steps'], 'text')))->not->toMatch('/\p{Devanagari}/u');
    }
});
