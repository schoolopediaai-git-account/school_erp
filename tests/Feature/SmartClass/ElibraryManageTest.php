<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\SmartClass\Elibrary\Manage;
use App\Models\AcademicSession;
use App\Models\ElibrarySetting;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\SmartClass\ElibraryManager;
use App\Services\SmartClass\ElibraryNotifier;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Manage E-library: chapters, topics and PDFs (docs/design/smart-class-
| elibrary-plan.md 3.3, 6.2, 9.2, 10A.1; E13.4, E13.5, E5, E6).
|
| E-library classes V and VI (typed by hand). Mathematics is a class subject
| of V, with chapter 3 Fractions and its topic; Mathematics of VI is its own
| subject with its own chapter. Novel is a general subject. The admin manages
| everything; the librarian general subjects only; Asha (a teacher)
| class subjects of every class; a clerk nothing.
*/

function manageTestPdf(string $name = 'Fractions.pdf', string $tag = ''): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Page >> endobj\n%{$tag}\n%%EOF\n");
}

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->user = fn (string $code) => User::factory()->create(['role_id' => $role($code)->id]);

    $this->admin = ($this->user)('admin');
    $this->librarian = ($this->user)('librarian');
    $this->clerk = ($this->user)('clerk');
    $this->asha = ($this->user)('teacher');

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 1]);
    $this->six = ElibraryClass::factory()->create(['name' => 'Class VI', 'sort_order' => 2]);
    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $this->sixMaths = Subject::factory()->inClass($this->six)->create(['name' => 'Mathematics']);
    $this->novel = Subject::factory()->general()->create(['name' => 'Novel']);
    $this->chapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '3', 'name' => 'Fractions']);
    $this->topic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Adding fractions']);
    $this->sixChapter = Chapter::factory()->create(['subject_id' => $this->sixMaths->id, 'name' => 'Decimals']);

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->notifier = Mockery::spy(ElibraryNotifier::class);
    $this->app->instance(ElibraryNotifier::class, $this->notifier);

    $this->manager = app(ElibraryManager::class);
    $this->readers = ['for_staff' => true, 'for_parents' => true, 'for_students' => true];
});

/** The Manage page with Class V -> Mathematics -> Ch 3 open, or one of its topics when given. */
function manageClassPage(User $user, ?int $topic = null)
{
    $page = Livewire::actingAs($user)->test(Manage::class)->call('open', 'chapter', test()->chapter->id);

    return $topic === null ? $page : $page->call('open', 'topic', $topic);
}

// ---------------------------------------------------------------- access

it('opens for elibrary.manage, elibrary.general or smartclass.subjects, and is 403 without all three', function () {
    $this->actingAs($this->admin)->get(route('smartclass.elibrary.manage'))->assertOk()->assertSee('Class books')->assertSee('General books');
    $this->actingAs($this->librarian)->get(route('smartclass.elibrary.manage'))->assertOk();
    $this->actingAs($this->asha)->get(route('smartclass.elibrary.manage'))->assertOk();
    $this->actingAs($this->clerk)->get(route('smartclass.elibrary.manage'))->assertForbidden();

    Livewire::actingAs($this->clerk)->test(Manage::class)->assertForbidden();

    // The old Smart class -> Subjects address lands here.
    $this->actingAs($this->admin)->get('/smart-class/subjects')->assertRedirect('/smart-class/elibrary/manage');
});

it('shows a person only the tab they may work on', function () {
    // The librarian (general only) lands on General subjects, and cannot switch.
    Livewire::actingAs($this->librarian)->test(Manage::class)
        ->assertSet('tab', 'general')
        ->assertDontSee('Class books')
        ->set('tab', 'class')
        ->assertSet('tab', 'general');

    // The teacher (manage only) never gets General subjects.
    Livewire::actingAs($this->asha)->test(Manage::class)
        ->assertSet('tab', 'class')
        ->assertDontSee('General books')
        ->set('tab', 'general')
        ->assertSet('tab', 'class');
});

it('gives a teacher every E-library class, with no class limit', function () {
    $page = Livewire::actingAs($this->asha)->test(Manage::class);
    expect(array_column($page->viewData('tree'), 'name'))->toBe(['Class V', 'Class VI']);

    // Class VI too: a chapter, a topic and a PDF.
    $topic = $this->manager->saveTopic($this->asha, $this->sixChapter, ['name' => 'Tenths']);
    expect($topic->chapter_id)->toBe($this->sixChapter->id);
    Livewire::actingAs($this->asha)->test(Manage::class)->call('editChapter', $this->sixChapter->id)->assertSet('drawer', 'chapter');
});

it('opens a folder with its whole path, and drops a path that does not fit', function () {
    // Nothing is opened for the person.
    $page = Livewire::actingAs($this->admin)->test(Manage::class)
        ->assertSet('class', null)->assertSee('Class V')->assertSee('Class VI');

    // A topic opens with its chapter, subject and class.
    $page->call('open', 'topic', $this->topic->id)
        ->assertSet('class', $this->five->id)->assertSet('subject', $this->maths->id)
        ->assertSet('chapter', $this->chapter->id)->assertSet('topic', $this->topic->id);

    // Up, one folder at a time; and back to the top.
    $page->call('openUp')->assertSet('topic', null)->assertSet('chapter', $this->chapter->id)
        ->call('openUp')->assertSet('chapter', null)->assertSet('subject', $this->maths->id)
        ->call('openTop')->assertSet('class', null)->assertSet('subject', null);

    // Another class: what was under the old one goes.
    $page->call('open', 'chapter', $this->chapter->id)->call('open', 'class', $this->six->id)
        ->assertSet('class', $this->six->id)->assertSet('subject', null)->assertSet('chapter', null);

    // A subject of another class from the address bar is dropped.
    Livewire::withQueryParams(['class' => $this->five->id, 'subject' => $this->sixMaths->id])
        ->actingAs($this->admin)->test(Manage::class)
        ->assertSet('class', $this->five->id)->assertSet('subject', null);
});

// -------------------------------------------------------------- chapters

it('adds, edits, re-orders and removes chapters', function () {
    $page = manageClassPage($this->admin)
        ->call('addChapter')
        ->set('chapterForm.number', '4')
        ->set('chapterForm.name', 'Decimals')
        ->call('saveChapter')
        ->assertHasNoErrors()
        ->assertSet('drawer', null);

    $new = Chapter::query()->where('name', 'Decimals')->where('subject_id', $this->maths->id)->firstOrFail();
    expect($new->number)->toBe('4')->and($new->created_by)->toBe($this->admin->id)
        ->and($new->sort_order)->toBeGreaterThan($this->chapter->sort_order);
    // The tree is sent again, with the new chapter in it.
    $page->assertDispatched('elibrary-tree', fn (string $name, array $params) => Manage::findNode($params['tree'], 'chapter', $new->id) !== null);

    $page->call('editChapter', $new->id)->set('chapterForm.name', 'Decimal numbers')->call('saveChapter');
    expect($new->fresh()->name)->toBe('Decimal numbers');

    $page->call('moveChapter', $new->id, -1);
    expect(Chapter::query()->where('subject_id', $this->maths->id)->ordered()->pluck('id')->all())
        ->toBe([$new->id, $this->chapter->id]);

    $page->call('removeChapter', $new->id);
    expect(Chapter::query()->find($new->id))->toBeNull()
        ->and(Chapter::withTrashed()->find($new->id))->not->toBeNull();
});

it('needs a chapter name', function () {
    manageClassPage($this->admin)->call('addChapter')->set('chapterForm.name', '')->call('saveChapter')
        ->assertHasErrors(['chapterForm.name' => 'required']);
});

it('does not remove a chapter while topics or PDFs are under it', function () {
    manageClassPage($this->admin)->call('removeChapter', $this->chapter->id)->assertDispatched('toast');

    expect($this->chapter->fresh())->not->toBeNull();
});

it('switches a chapter off from its drawer, and refuses an edit across subjects', function () {
    manageClassPage($this->admin)->call('editChapter', $this->chapter->id)
        ->assertSet('chapterForm.is_active', true)
        ->set('chapterForm.is_active', false)
        ->call('saveChapter')->assertHasNoErrors();
    expect($this->chapter->fresh()->is_active)->toBeFalse();

    manageClassPage($this->admin)->call('editTopic', $this->topic->id)
        ->set('topicForm.is_active', false)->call('saveTopic')->assertHasNoErrors();
    expect($this->topic->fresh()->is_active)->toBeFalse();

    // A chapter of Mathematics VI cannot be saved as Mathematics V's.
    expect(fn () => $this->manager->saveChapter($this->admin, $this->maths->id, ['name' => 'x'], $this->sixChapter))
        ->toThrow(DomainRefusal::class, 'not of the chosen book');
});

it('shows why a chapter cannot be removed yet, instead of the Remove button', function () {
    manageClassPage($this->admin)->call('editChapter', $this->chapter->id)
        ->assertSee('This chapter still has 1 topic and no PDFs. Remove them first.')
        ->assertViewHas('removeNote', fn ($note) => $note !== null);

    manageClassPage($this->admin)->call('editChapter', $this->chapter->id)->call('removeChapter', $this->chapter->id);
    expect($this->chapter->fresh())->not->toBeNull();
});

// ---------------------------------------------------------------- topics

it('adds, edits, re-orders and removes topics; a topic with PDFs stays', function () {
    $page = manageClassPage($this->admin)
        ->call('addTopic')->set('topicForm.name', 'Subtracting fractions')->call('saveTopic')->assertHasNoErrors();

    $new = Topic::query()->where('name', 'Subtracting fractions')->firstOrFail();
    expect($new->chapter_id)->toBe($this->chapter->id);

    $page->call('editTopic', $new->id)->set('topicForm.name', 'Taking away fractions')->call('saveTopic');
    expect($new->fresh()->name)->toBe('Taking away fractions');

    $page->call('moveTopic', $new->id, -1);
    expect(Topic::query()->where('chapter_id', $this->chapter->id)->ordered()->pluck('id')->all())->toBe([$new->id, $this->topic->id]);

    Document::factory()->onTopic($this->topic)->create();
    $page->call('removeTopic', $this->topic->id)->assertDispatched('toast');
    expect($this->topic->fresh())->not->toBeNull();

    $page->call('removeTopic', $new->id);
    expect(Topic::query()->find($new->id))->toBeNull();
});

// ----------------------------------------------------------------- PDFs

it('uploads several PDFs into a topic at once, titles from the file names, and tells readers once', function () {
    $page = manageClassPage($this->admin, $this->topic->id)
        ->call('startUpload')
        ->set('files', [manageTestPdf('Adding_fractions part 1.pdf', 'a'), manageTestPdf('Worksheet.PDF', 'b')])
        ->assertSet('titles', ['Adding fractions part 1', 'Worksheet'])
        ->set('titles.1', 'Practice sheet')
        ->set('doc.for_parents', false)
        ->call('saveUpload')
        ->assertHasNoErrors()
        ->assertSet('drawer', null)
        // Back to the list of the folder the PDFs went into, the toast flashed.
        ->assertRedirect(route('smartclass.elibrary.manage', [
            'class' => $this->topic->chapter->subject->sc_class_id,
            'subject' => $this->topic->chapter->subject_id,
            'chapter' => $this->topic->chapter_id,
            'topic' => $this->topic->id,
        ]));
    expect(session('status'))->toBe('2 PDFs uploaded.');

    $docs = Document::query()->where('topic_id', $this->topic->id)->ordered()->get();
    expect($docs->pluck('title')->all())->toBe(['Adding fractions part 1', 'Practice sheet'])
        ->and($docs->every(fn (Document $d) => $d->chapter_id === $this->chapter->id && $d->subject_id === $this->maths->id))->toBeTrue()
        ->and($docs->every(fn (Document $d) => $d->for_staff && ! $d->for_parents && $d->for_students && $d->is_active))->toBeTrue()
        ->and($docs->every(fn (Document $d) => $d->uploaded_by === $this->admin->id && $d->notified_at === null))->toBeTrue();

    $this->notifier->shouldHaveReceived('added')->once()
        ->withArgs(fn ($saved) => $saved->pluck('id')->sort()->values()->all() === $docs->pluck('id')->sort()->values()->all());

    // The page the upload sends back to lists them.
    manageClassPage($this->admin, $this->topic->id)->assertSee('Adding fractions part 1')->assertSee('Practice sheet');
});

it('opens the upload as a small box with only the file picker, and its settings in their own drawer', function () {
    manageClassPage($this->admin, $this->topic->id)
        ->call('startUpload')
        ->assertSee('Choose PDF files')
        ->assertSee('For Staff, Parents, Students')
        ->assertDontSee('Cover photo (optional)')
        // Its Upload button saves through saveUpload - never $wire.upload(), which is Livewire's own file upload.
        ->assertSeeHtml('wire:click="saveUpload"')
        ->assertDontSeeHtml('$wire.upload()')
        ->call('uploadSettings')
        ->assertSet('drawer', 'settings')
        ->assertSet('settingsForm', ['for_staff' => true, 'for_parents' => true, 'for_students' => true, 'is_active' => true]);
});

it('keeps the upload settings for this login and uses them on the next upload', function () {
    manageClassPage($this->admin, $this->topic->id)
        ->call('uploadSettings')
        ->set('settingsForm.for_parents', false)
        ->set('settingsForm.is_active', false)
        ->call('saveUploadSettings')
        ->assertHasNoErrors()
        ->assertSet('drawer', null);

    expect(session(Manage::UPLOAD_SETTINGS))->toBe(['for_staff' => true, 'for_parents' => false, 'for_students' => true, 'is_active' => false]);

    manageClassPage($this->admin, $this->topic->id)
        ->call('startUpload')
        ->assertSee('For Staff, Students')
        ->set('files', [manageTestPdf('Nouns.pdf')])
        ->call('saveUpload')
        ->assertHasNoErrors();

    $doc = Document::query()->where('title', 'Nouns')->firstOrFail();
    expect($doc->for_parents)->toBeFalse()->and($doc->for_staff)->toBeTrue()->and($doc->is_active)->toBeFalse();
});

it('refuses upload settings with nobody ticked to read', function () {
    manageClassPage($this->admin, $this->topic->id)
        ->call('uploadSettings')
        ->set('settingsForm.for_staff', false)
        ->set('settingsForm.for_parents', false)
        ->set('settingsForm.for_students', false)
        ->call('saveUploadSettings')
        ->assertHasErrors('settingsForm.readers')
        ->assertSet('drawer', 'settings');

    expect(session(Manage::UPLOAD_SETTINGS))->toBeNull();
});

it('takes a PDF of only 1 KB (there is no smallest size), and refuses an empty file', function () {
    $body = '%PDF-1.4
1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj
2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj
3 0 obj << /Type /Page /Parent 2 0 R >> endobj
';
    $pdf = UploadedFile::fake()->createWithContent('Tiny.pdf', str_pad($body, 1024 - 6).'%%EOF
');
    expect($pdf->getSize())->toBe(1024);

    manageClassPage($this->admin, $this->topic->id)
        ->call('startUpload')
        ->set('files', [$pdf])
        ->call('saveUpload')
        ->assertHasNoErrors();

    expect(Document::query()->where('title', 'Tiny')->firstOrFail()->file_size)->toBe(1024);

    manageClassPage($this->admin, $this->topic->id)
        ->call('startUpload')
        ->set('files', [UploadedFile::fake()->createWithContent('Empty.pdf', '')])
        ->call('saveUpload')
        ->assertHasErrors('files');
    expect(Document::query()->where('title', 'Empty')->exists())->toBeFalse();
});

it('uploads a whole-chapter PDF (no topic) when the chapter itself is open', function () {
    manageClassPage($this->admin)
        ->call('startUpload')
        ->assertSee('Class V · Mathematics · Ch 3 Fractions')
        ->set('files', [manageTestPdf('Fractions full chapter.pdf')])
        ->call('saveUpload')
        ->assertHasNoErrors();

    $doc = Document::query()->firstOrFail();
    expect($doc->chapter_id)->toBe($this->chapter->id)->and($doc->topic_id)->toBeNull()->and($doc->isWholeChapter())->toBeTrue();
});

it('refuses a renamed program, saving none of the set', function () {
    manageClassPage($this->admin, $this->topic->id)
        ->call('startUpload')
        ->set('files', [manageTestPdf('good.pdf'), UploadedFile::fake()->createWithContent('setup.pdf', "MZ\x90\x00".str_repeat("\x00", 200))])
        ->call('saveUpload')
        ->assertHasErrors('files');

    expect(Document::query()->count())->toBe(0);
    $this->notifier->shouldNotHaveReceived('added');
});

it('refuses a PDF over the E-library size', function () {
    ElibrarySetting::current()->forceFill(['max_upload_mb' => 1])->save();
    $big = UploadedFile::fake()->createWithContent('big.pdf', "%PDF-1.4\n".str_repeat('x', 1024 * 1024 + 50));

    manageClassPage($this->admin, $this->topic->id)->call('startUpload')->set('files', [$big])->call('saveUpload')
        ->assertHasErrors('files.0');

    expect(Document::query()->count())->toBe(0);
});

it('needs at least one reader ticked and a title', function () {
    manageClassPage($this->admin, $this->topic->id)->call('startUpload')
        ->set('files', [manageTestPdf()])
        ->set('doc.for_staff', false)->set('doc.for_parents', false)->set('doc.for_students', false)
        ->call('saveUpload')
        ->assertHasErrors('doc.readers')
        ->set('doc.for_staff', true)
        ->set('titles.0', '')
        ->call('saveUpload')
        ->assertHasErrors('titles.0');

    expect(Document::query()->count())->toBe(0);
});

it('keeps an upload hidden when it is not shown yet, and tells readers when it is switched on - once', function () {
    $page = manageClassPage($this->admin, $this->topic->id)->call('startUpload')
        ->set('files', [manageTestPdf()])
        ->set('doc.is_active', false)
        ->call('saveUpload');

    $doc = Document::query()->firstOrFail();
    expect($doc->is_active)->toBeFalse();
    $this->notifier->shouldNotHaveReceived('added');

    $page->call('toggleActive', $doc->id);
    expect($doc->fresh()->is_active)->toBeTrue();
    $this->notifier->shouldHaveReceived('added')->once()->withArgs(fn ($docs) => $docs->pluck('id')->all() === [$doc->id]);

    // The notifier marked it: off and on again tells nobody a second time.
    $doc->fresh()->forceFill(['notified_at' => now()])->save();
    $page->call('toggleActive', $doc->id)->call('toggleActive', $doc->id);
    $this->notifier->shouldHaveReceived('added')->once();
});

it('edits a PDF’s title and readers, replaces its file without telling anyone, re-orders and removes it', function () {
    $first = Document::factory()->onTopic($this->topic)->create(['title' => 'Old title', 'sort_order' => 1]);
    $second = Document::factory()->onTopic($this->topic)->create(['sort_order' => 2]);

    $page = manageClassPage($this->admin, $this->topic->id)
        ->call('editDocument', $first->id)
        ->assertSet('doc.title', 'Old title')
        ->set('doc.title', 'Adding fractions')
        ->set('doc.for_students', false)
        ->call('saveDocument')
        ->assertHasNoErrors();

    $first->refresh();
    expect($first->title)->toBe('Adding fractions')->and($first->for_students)->toBeFalse();

    $oldPath = $first->file_path;
    $page->call('startReplace', $first->id)->set('replacement', manageTestPdf('corrected.pdf', 'new'))->call('replaceFile')->assertHasNoErrors();
    $first->refresh();
    expect($first->file_path)->not->toBe($oldPath)->and($first->original_name)->toBe('corrected.pdf')->and($first->title)->toBe('Adding fractions');
    $this->notifier->shouldNotHaveReceived('added');

    $page->call('moveDocument', $second->id, -1);
    expect(Document::query()->where('topic_id', $this->topic->id)->ordered()->pluck('id')->all())->toBe([$second->id, $first->id]);

    $page->call('removeDocument', $first->id);
    expect(Document::query()->find($first->id))->toBeNull()->and(Document::withTrashed()->find($first->id))->not->toBeNull();
    Storage::disk('local')->assertExists($first->file_path);
});

it('refuses a replacement that is not a PDF', function () {
    $doc = Document::factory()->onTopic($this->topic)->create();

    manageClassPage($this->admin)->call('startReplace', $doc->id)
        ->set('replacement', UploadedFile::fake()->createWithContent('virus.pdf', "MZ\x90\x00".str_repeat("\x00", 100)))
        ->call('replaceFile')
        ->assertHasErrors('replacement');

    expect($doc->fresh()->file_path)->toBe($doc->file_path);
});

// ---------------------------------------------------------- save checks

it('checks where a class subject PDF goes (plan 3.3)', function () {
    $file = [['file' => manageTestPdf(), 'title' => 'x']];
    $otherChapter = Chapter::factory()->create(['subject_id' => $this->maths->id]);

    // A topic of another chapter.
    expect(fn () => $this->manager->upload($this->admin, ['subject_id' => $this->maths->id, 'chapter_id' => $otherChapter->id, 'topic_id' => $this->topic->id], $file, $this->readers))
        ->toThrow(DomainRefusal::class, 'not of the chosen chapter');

    // A chapter of another subject - Mathematics of class VI.
    expect(fn () => $this->manager->upload($this->admin, ['subject_id' => $this->maths->id, 'chapter_id' => $this->sixChapter->id], $file, $this->readers))
        ->toThrow(DomainRefusal::class, 'Choose a chapter of Mathematics');

    // A class subject PDF with no chapter.
    expect(fn () => $this->manager->upload($this->admin, ['subject_id' => $this->maths->id], $file, $this->readers))
        ->toThrow(DomainRefusal::class, 'Choose a chapter of Mathematics');

    expect(Document::query()->count())->toBe(0);
});

// ------------------------------------------------------ general subjects

it('uploads general subject PDFs straight under the subject, with author and language, no class anywhere', function () {
    Livewire::actingAs($this->librarian)->test(Manage::class)
        ->call('open', 'subject', $this->novel->id)
        ->assertDontSee('Class books')
        ->assertSee('Upload the first PDF')
        ->call('startUpload')
        ->set('files', [manageTestPdf('Malgudi Days.pdf', '1'), manageTestPdf('Panchatantra.pdf', '2')])
        ->set('doc.author', 'R. K. Narayan')
        ->set('doc.language', 'English')
        ->call('saveUpload')
        ->assertHasNoErrors();

    $docs = Document::query()->where('subject_id', $this->novel->id)->get();
    expect($docs)->toHaveCount(2)
        ->and($docs->every(fn (Document $d) => $d->chapter_id === null && $d->topic_id === null && $d->isGeneral()))->toBeTrue()
        ->and($docs->first()->author)->toBe('R. K. Narayan')
        ->and($docs->first()->language)->toBe('English');
    $this->notifier->shouldHaveReceived('added')->once();
});

it('gives a general subject optional chapters and topics, with PDFs on a chapter or a topic', function () {
    $page = Livewire::actingAs($this->librarian)->test(Manage::class)
        ->call('open', 'subject', $this->novel->id)
        ->call('addChapter')->set('chapterForm.name', 'Part one')->call('saveChapter')->assertHasNoErrors();

    // The new chapter shows in the open subject; nothing else is opened.
    $part = Chapter::query()->where('subject_id', $this->novel->id)->firstOrFail();
    $page->assertSet('chapter', null)->assertSee('Part one')
        ->call('open', 'chapter', $part->id)
        ->call('addTopic')->set('topicForm.name', 'Story 1')->call('saveTopic')->assertHasNoErrors();
    $story = Topic::query()->where('chapter_id', $part->id)->firstOrFail();

    // On the chapter (the whole chapter).
    $page->call('startUpload')
        ->set('files', [manageTestPdf('Part one.pdf', 'p')])->call('saveUpload')->assertHasNoErrors();
    // On the topic.
    $page->call('open', 'topic', $story->id)->call('startUpload')
        ->set('files', [manageTestPdf('Story 1.pdf', 's')])->call('saveUpload')->assertHasNoErrors();

    expect(Document::query()->where('title', 'Part one')->firstOrFail()->only(['chapter_id', 'topic_id']))->toBe(['chapter_id' => $part->id, 'topic_id' => null])
        ->and(Document::query()->where('title', 'Story 1')->firstOrFail()->only(['chapter_id', 'topic_id']))->toBe(['chapter_id' => $part->id, 'topic_id' => $story->id]);

    // The service: a chapter of another subject, a topic without its chapter, a topic of another chapter.
    $file = fn () => [['file' => manageTestPdf(), 'title' => 'x']];
    expect(fn () => $this->manager->upload($this->admin, ['subject_id' => $this->novel->id, 'chapter_id' => $this->chapter->id], $file(), $this->readers))
        ->toThrow(DomainRefusal::class, 'Choose a chapter of Novel');
    expect(fn () => $this->manager->upload($this->admin, ['subject_id' => $this->novel->id, 'topic_id' => $story->id], $file(), $this->readers))
        ->toThrow(DomainRefusal::class, 'A topic needs its chapter');
    expect(fn () => $this->manager->upload($this->admin, ['subject_id' => $this->novel->id, 'chapter_id' => $part->id, 'topic_id' => $this->topic->id], $file(), $this->readers))
        ->toThrow(DomainRefusal::class, 'not of the chosen chapter');

    // A teacher (class subjects only) cannot add a chapter to a general subject.
    expect(fn () => $this->manager->saveChapter($this->asha, $this->novel->id, ['name' => 'Nope']))->toThrow(HttpException::class);
});

it('keeps manage-only and general-only people to their own kind', function () {
    $file = fn () => [['file' => manageTestPdf(), 'title' => 'x']];

    // The teacher (elibrary.manage) cannot upload to a general subject...
    expect(fn () => $this->manager->upload($this->asha, ['subject_id' => $this->novel->id], $file(), $this->readers))
        ->toThrow(DomainRefusal::class, 'not allowed to upload PDFs to general books');
    Livewire::actingAs($this->asha)->test(Manage::class)
        ->set('tab', 'general')->call('open', 'subject', $this->novel->id)
        ->assertSet('subject', null)
        ->call('startUpload')->set('files', [manageTestPdf()])->call('saveUpload');
    expect(Document::query()->where('subject_id', $this->novel->id)->count())->toBe(0);

    // ... nor change one.
    $novelDoc = Document::factory()->create(['subject_id' => $this->novel->id]);
    Livewire::actingAs($this->asha)->test(Manage::class)->call('editDocument', $novelDoc->id)->assertForbidden();

    // The librarian (elibrary.general) cannot touch class subjects.
    expect(fn () => $this->manager->upload($this->librarian, ['subject_id' => $this->maths->id, 'chapter_id' => $this->chapter->id], $file(), $this->readers))
        ->toThrow(HttpException::class);
    $topicDoc = Document::factory()->onTopic($this->topic)->create();
    Livewire::actingAs($this->librarian)->test(Manage::class)->call('removeDocument', $topicDoc->id)->assertForbidden();
    expect($topicDoc->fresh())->not->toBeNull();

    // And the teacher may, for any class.
    expect($this->manager->upload($this->asha, ['subject_id' => $this->maths->id, 'chapter_id' => $this->chapter->id, 'topic_id' => $this->topic->id], $file(), $this->readers))
        ->toHaveCount(1);
});

// -------------------------------------------------------- the manage file

it('streams a PDF and its cover to whoever may manage it, even switched off; 403 to others', function () {
    $doc = Document::factory()->onTopic($this->topic)->inactive()->create();
    Storage::disk('local')->put($doc->file_path, "%PDF-1.4\n%%EOF\n");

    $this->actingAs($this->asha)->get(route('smartclass.elibrary.manage.file', $doc->id))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->actingAs($this->librarian)->get(route('smartclass.elibrary.manage.file', $doc->id))->assertForbidden();
    $this->actingAs($this->clerk)->get(route('smartclass.elibrary.manage.file', $doc->id))->assertForbidden();

    $this->actingAs($this->asha)->get(route('smartclass.elibrary.manage.cover', $doc->id))->assertNotFound();
});

it('lists a chapter’s topics as folders and its whole-chapter PDFs as files; a topic its own PDFs', function () {
    Document::factory()->wholeChapter($this->chapter)->create(['title' => 'Whole Fractions chapter']);
    Document::factory()->onTopic($this->topic)->create(['title' => 'Adding worksheet', 'uploaded_by' => $this->admin->id]);

    manageClassPage($this->admin)
        ->assertSeeInOrder(['Adding fractions', 'Whole Fractions chapter'])
        ->assertDontSee('Adding worksheet')
        ->call('open', 'topic', $this->topic->id)
        ->assertSee('Adding worksheet')
        ->assertSee('Uploaded by '.$this->admin->name)
        ->assertDontSee('Whole Fractions chapter');
});
