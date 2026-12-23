<?php

use App\Livewire\SmartClass\Elibrary\Manage;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\SmartClass\ElibraryTree;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Manage E-library as a file explorer (docs/design/smart-class-elibrary-plan.md
| 3.3; E15.1): the folder tree (ElibraryTree, sent once and again after a
| change), the open folder in the address bar, the toolbar that follows it,
| the ⋯ menu of every row, empty folders, and who sees which actions.
|
| Class V has Mathematics (Ch 3 Fractions -> Adding fractions) and an empty
| English; Class VI is empty. Novel is a general subject with a chapter and
| PDFs of its own.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->asha = User::factory()->create(['role_id' => $role('teacher')->id]);
    $this->librarian = User::factory()->create(['role_id' => $role('librarian')->id]);

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 1]);
    $this->six = ElibraryClass::factory()->create(['name' => 'Class VI', 'sort_order' => 2]);
    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics', 'sort_order' => 1]);
    $this->english = Subject::factory()->inClass($this->five)->create(['name' => 'English', 'sort_order' => 2]);
    $this->chapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '3', 'name' => 'Fractions']);
    $this->topic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Adding fractions']);
    Document::factory()->onTopic($this->topic)->count(2)->create();
    Document::factory()->wholeChapter($this->chapter)->create(['title' => 'Fractions notes']);

    $this->novel = Subject::factory()->general()->create(['name' => 'Novel']);
    $this->part = Chapter::factory()->create(['subject_id' => $this->novel->id, 'number' => null, 'name' => 'Part one']);
    Document::factory()->create(['subject_id' => $this->novel->id, 'title' => 'Malgudi Days']);
    Document::factory()->create(['subject_id' => $this->novel->id, 'chapter_id' => $this->part->id, 'title' => 'Panchatantra']);

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();
});

// ------------------------------------------------------------------ tree

it('builds each tab’s tree with every PDF under a folder counted', function () {
    $tree = app(ElibraryTree::class)->build(false, true);

    expect(array_column($tree, 'name'))->toBe(['Class V', 'Class VI'])
        ->and($tree[0]['pdfs'])->toBe(3)
        ->and($tree[0]['inside'])->toBe(2)
        ->and($tree[1]['kids'])->toBe([]);

    $maths = Manage::findNode($tree, 'subject', $this->maths->id);
    $chapter = Manage::findNode($tree, 'chapter', $this->chapter->id);
    $topic = Manage::findNode($tree, 'topic', $this->topic->id);
    expect($maths['pdfs'])->toBe(3)->and($maths['k'])->toBe('s'.$this->maths->id)
        ->and($chapter['name'])->toBe('Ch 3 Fractions')->and($chapter['pdfs'])->toBe(3)->and($chapter['inside'])->toBe(1)
        ->and($topic['pdfs'])->toBe(2)->and($topic['on'])->toBeTrue();

    // General: subjects at the top, no class anywhere.
    $general = app(ElibraryTree::class)->build(true, true);
    expect(array_column($general, 'name'))->toBe(['Novel'])
        ->and($general[0]['pdfs'])->toBe(2)
        ->and(array_column($general[0]['kids'], 'name'))->toBe(['Part one']);

    // Without the content tick the tree stops at the subjects; the count stays.
    $short = app(ElibraryTree::class)->build(false, false);
    $maths = Manage::findNode($short, 'subject', $this->maths->id);
    expect($maths['kids'])->toBe([])->and($maths['inside'])->toBe(1);
});

it('puts the tree in the page once, and sends it again only after a change', function () {
    // Classes and subjects; no chapters yet (nothing is open or unfolded).
    $page = Livewire::actingAs($this->admin)->test(Manage::class)
        ->assertSeeHtml('data-elibrary-tree')
        ->assertViewHas('tree', fn ($tree) => is_array($tree)
            && Manage::findNode($tree, 'subject', $this->maths->id)['loaded'] === false
            && Manage::findNode($tree, 'subject', $this->maths->id)['inside'] === 1
            && Manage::findNode($tree, 'chapter', $this->chapter->id) === null);

    // Opening a folder: no tree again.
    $page->call('open', 'class', $this->five->id)
        ->assertViewHas('tree', null)
        ->assertNotDispatched('elibrary-tree');

    // A change: the new tree goes out as an event, the icons drawn, no models.
    $page->call('toggleSubject', $this->english->id)
        ->assertDispatched('elibrary-tree', function (string $name, array $params) {
            $english = Manage::findNode($params['tree'], 'subject', $this->english->id);

            return $english !== null && $english['on'] === false && $english['icon']['src'] === null
                && $english['icon']['main'] !== '' && ! array_key_exists('subject', $english);
        });

    // Another tab: its own tree.
    $page->set('tab', 'general')
        ->assertDispatched('elibrary-tree', fn (string $name, array $params) => array_column($params['tree'], 'name') === ['Novel']);
});

it('loads a subject’s chapters when it is unfolded or searched, and keeps them in the next tree', function () {
    $page = Livewire::actingAs($this->admin)->test(Manage::class);

    $kids = $page->instance()->loadBranch($this->maths->id, app(ElibraryTree::class));
    expect(array_column($kids, 'name'))->toBe(['Ch 3 Fractions'])
        ->and(array_column($kids[0]['kids'], 'name'))->toBe(['Adding fractions']);

    $page->call('loadBranch', $this->maths->id)
        ->assertSet('branches', [$this->maths->id])
        ->call('toggleClass', $this->six->id)
        ->assertDispatched('elibrary-tree', fn (string $name, array $params) => Manage::findNode($params['tree'], 'topic', $this->topic->id) !== null);

    // Search: the subjects with a chapter or topic of that name.
    $found = $page->instance()->searchTree('adding', app(ElibraryTree::class));
    expect(array_keys($found))->toBe([$this->maths->id]);
    expect($page->instance()->searchTree('a', app(ElibraryTree::class)))->toBe([]);

    // A subject of the other tab is not given out.
    expect($page->instance()->loadBranch($this->novel->id, app(ElibraryTree::class)))->toBe([]);

    // Nobody without the content tick gets chapters.
    $clerkRole = Role::firstOrCreate(['code' => 'clerk'], ['name' => 'Clerk', 'scope' => 'staff']);
    app(PermissionService::class)->set($clerkRole, 'smartclass.subjects', true, $this->admin);
    app(RoleAbilities::class)->forget();
    $clerk = User::factory()->create(['role_id' => $clerkRole->id]);
    $clerkPage = Livewire::actingAs($clerk)->test(Manage::class);
    expect($clerkPage->instance()->loadBranch($this->maths->id, app(ElibraryTree::class)))->toBe([])
        ->and($clerkPage->instance()->searchTree('adding', app(ElibraryTree::class)))->toBe([]);
});

// ------------------------------------------------------- address and path

it('keeps the open folder in the address, and drops what does not fit', function () {
    Livewire::withQueryParams(['class' => $this->five->id, 'subject' => $this->maths->id, 'chapter' => $this->chapter->id, 'topic' => $this->topic->id])
        ->actingAs($this->admin)->test(Manage::class)
        ->assertSet('topic', $this->topic->id)
        ->assertSeeInOrder(['E-library', 'Class V', 'Mathematics', 'Ch 3 Fractions', 'Adding fractions']);

    // An old "No chapter" address (chapter=0) opens the subject itself.
    Livewire::withQueryParams(['tab' => 'general', 'subject' => $this->novel->id, 'chapter' => 0])
        ->actingAs($this->admin)->test(Manage::class)
        ->assertSet('subject', $this->novel->id)->assertSet('chapter', null)
        ->assertSee('Malgudi Days');

    // A topic of another chapter.
    $other = Chapter::factory()->create(['subject_id' => $this->maths->id, 'name' => 'Decimals']);
    Livewire::withQueryParams(['class' => $this->five->id, 'subject' => $this->maths->id, 'chapter' => $other->id, 'topic' => $this->topic->id])
        ->actingAs($this->admin)->test(Manage::class)
        ->assertSet('chapter', $other->id)->assertSet('topic', null);
});

it('says so when a folder has gone, and leaves the open one as it was', function () {
    $page = Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'class', $this->five->id);
    $this->six->delete();

    $page->call('open', 'class', $this->six->id)
        ->assertSet('class', $this->five->id)
        ->assertDispatched('toast', fn (string $name, array $params) => $params['variant'] === 'error')
        ->assertDispatched('elibrary-tree');

    // A general subject is not opened on the class tab.
    $page->call('open', 'subject', $this->novel->id)->assertSet('subject', null)->assertSet('class', $this->five->id);
});

// --------------------------------------------------------------- toolbar

it('shows the toolbar actions of the open folder', function () {
    $page = Livewire::actingAs($this->admin)->test(Manage::class)
        ->assertSeeHtml('dusk="new-folder"')->assertSee('New class')
        ->assertDontSeeHtml('dusk="upload-pdf"')->assertDontSeeHtml('dusk="edit-open"');

    $page->call('open', 'class', $this->five->id)
        ->assertSee('New book')->assertDontSeeHtml('dusk="upload-pdf"')
        ->assertSeeHtml('wire:click="editClass('.$this->five->id.')"');

    $page->call('open', 'subject', $this->maths->id)
        ->assertSee('New chapter')->assertDontSeeHtml('dusk="upload-pdf"');

    $page->call('open', 'chapter', $this->chapter->id)
        ->assertSee('New topic')->assertSeeHtml('dusk="upload-pdf"');

    $page->call('open', 'topic', $this->topic->id)
        ->assertDontSeeHtml('dusk="new-folder"')->assertSeeHtml('dusk="upload-pdf"')
        ->assertSeeHtml('wire:click="editTopic('.$this->topic->id.')"');

    // A general subject: New chapter and Upload PDF.
    Livewire::actingAs($this->admin)->test(Manage::class)->set('tab', 'general')
        ->assertSee('New book')
        ->call('open', 'subject', $this->novel->id)
        ->assertSee('New chapter')->assertSeeHtml('dusk="upload-pdf"');
});

it('asks before removing an empty folder, and says what is inside instead of asking', function () {
    Livewire::actingAs($this->admin)->test(Manage::class)
        // Class VI is empty: its menu asks.
        ->assertSeeHtml('Remove the class “Class VI”? It leaves the E-library list.')
        // Class V has subjects: no question - the service's "no" comes back.
        ->assertDontSeeHtml('Remove the class “Class V”?')
        ->call('removeClass', $this->five->id)
        ->assertDispatched('toast', fn (string $name, array $params) => $params['variant'] === 'error' && str_contains($params['message'], '2 books'))
        ->call('removeClass', $this->six->id)
        ->assertDontSee('Class VI');

    expect($this->five->fresh())->not->toBeNull()->and(ElibraryClass::query()->find($this->six->id))->toBeNull();
});

// ------------------------------------------------------------ ⋯ menus

it('offers Open, Edit, Move, Show/Hide and Remove on each row, and they work', function () {
    $page = Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'class', $this->five->id)
        ->assertSeeHtml("open('subject', ".$this->english->id.')')
        ->assertSeeHtml('moveSubject('.$this->english->id.', -1)')
        ->assertDontSeeHtml('moveSubject('.$this->maths->id.', -1)')
        ->assertSeeHtml('toggleSubject('.$this->english->id.')')
        ->assertSee('Hide from readers');

    // Hide, then show again.
    $page->call('toggleSubject', $this->english->id)->assertSee('Show to readers');
    expect($this->english->fresh()->is_active)->toBeFalse();
    $page->call('toggleSubject', $this->english->id);
    expect($this->english->fresh()->is_active)->toBeTrue();

    $page->call('toggleClass', $this->five->id);
    expect($this->five->fresh()->is_active)->toBeFalse();

    $page->call('open', 'chapter', $this->chapter->id)->call('toggleTopic', $this->topic->id);
    expect($this->topic->fresh()->is_active)->toBeFalse();
    $page->call('open', 'subject', $this->maths->id)->call('toggleChapter', $this->chapter->id);
    expect($this->chapter->fresh()->is_active)->toBeFalse();

    // PDF rows: open in a new tab, edit, replace, show/hide, remove (asked).
    $doc = Document::query()->where('title', 'Fractions notes')->firstOrFail();
    $page->call('open', 'chapter', $this->chapter->id)
        ->assertSeeHtml(route('smartclass.elibrary.manage.file', $doc->id))
        ->assertSeeHtml('startReplace('.$doc->id.')')
        ->assertSeeHtml('toggleActive('.$doc->id.')')
        ->assertSeeHtml('Remove “Fractions notes”? Readers will no longer see it.');
});

it('keeps Show/Hide to the people who may change that folder', function () {
    // The teacher: chapters and topics yes, classes and subjects no.
    Livewire::actingAs($this->asha)->test(Manage::class)->call('toggleClass', $this->five->id)->assertForbidden();
    Livewire::actingAs($this->asha)->test(Manage::class)->call('toggleSubject', $this->maths->id)->assertForbidden();
    Livewire::actingAs($this->asha)->test(Manage::class)->call('toggleChapter', $this->chapter->id)->assertHasNoErrors();
    expect($this->chapter->fresh()->is_active)->toBeFalse()->and($this->five->fresh()->is_active)->toBeTrue();

    // The librarian: not a class subject's chapter.
    Livewire::actingAs($this->librarian)->test(Manage::class)->call('toggleTopic', $this->topic->id)->assertForbidden();
    expect($this->topic->fresh()->is_active)->toBeTrue();
});

// ---------------------------------------------------------- empty folders

it('shows an empty folder with the button for what comes next', function () {
    $page = Livewire::actingAs($this->admin)->test(Manage::class)
        ->call('open', 'class', $this->six->id)
        ->assertSee('This folder is empty')->assertSee('Add the first book');

    $page->call('open', 'subject', $this->english->id)->assertSee('Add the first chapter');

    $empty = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Comparing']);
    $page->call('open', 'topic', $empty->id)->assertSee('Upload the first PDF')->assertDontSee('Add the first');

    // Nothing at all, and not allowed to add: who to ask.
    ElibraryClass::query()->get()->each->delete();
    Livewire::actingAs($this->asha)->test(Manage::class)
        ->assertSee('No class yet. Ask the office to add the E-library classes.')
        ->assertDontSee('Add the first class');
});

// ---------------------------------------------------------- who sees what

it('stops the tree at the subjects for somebody with only smartclass.subjects', function () {
    $clerkRole = Role::firstOrCreate(['code' => 'clerk'], ['name' => 'Clerk', 'scope' => 'staff']);
    app(PermissionService::class)->set($clerkRole, 'smartclass.subjects', true, $this->admin);
    app(RoleAbilities::class)->forget();
    $clerk = User::factory()->create(['role_id' => $clerkRole->id]);

    $page = Livewire::actingAs($clerk)->test(Manage::class)
        ->assertViewHas('tree', fn ($tree) => Manage::findNode($tree, 'subject', $this->maths->id)['kids'] === [])
        ->call('open', 'subject', $this->maths->id)
        ->assertSee('Chapters, topics and PDFs need the tick for managing this kind of book.')
        ->assertDontSee('Ch 3 Fractions')
        ->assertDontSee('New chapter')
        ->assertSeeHtml('dusk="edit-open"');

    $page->call('open', 'chapter', $this->chapter->id)->assertForbidden();
});

it('hides the class and subject actions from a teacher, and shows the chapter ones', function () {
    $page = Livewire::actingAs($this->asha)->test(Manage::class)
        ->assertDontSee('New class')
        ->assertDontSeeHtml('editClass(')
        ->call('open', 'class', $this->five->id)
        ->assertDontSeeHtml('dusk="edit-open"')
        ->assertDontSeeHtml('toggleSubject(')
        ->call('open', 'subject', $this->maths->id)
        ->assertSee('New chapter')
        ->assertSeeHtml('editChapter('.$this->chapter->id.')');

    $page->call('open', 'chapter', $this->chapter->id)->assertSeeHtml('dusk="edit-open"');
});

// --------------------------------------------------------- general folders

it('lists a general subject’s chapters as folders and its own PDFs as files', function () {
    Livewire::actingAs($this->librarian)->test(Manage::class)
        ->assertSet('tab', 'general')
        ->call('open', 'subject', $this->novel->id)
        ->assertSeeInOrder(['Part one', 'Malgudi Days'])
        ->assertDontSee('Panchatantra')
        ->call('open', 'chapter', $this->part->id)
        ->assertSee('Panchatantra')
        ->assertDontSee('Malgudi Days');
});
