<?php

use App\Livewire\SmartClass\Elibrary;
use App\Models\AcademicSession;
use App\Models\ElibrarySetting;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\LoginControlService;
use App\Services\SmartClass\ElibraryFiles;
use App\Services\SmartClass\ElibraryOpens;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\SmartClass\MainNames;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| E-library, the read screen and the file route (smart-class-elibrary-plan.md
| 3.3, 7, 9.3, 13; E7.1-E7.9, E13.7).
|
| E-library classes V and VI - the E-library's own list, the same for every
| reader. Mathematics is a class subject of each; Novel is a general subject
| with PDFs on the subject and under a chapter and topic. The PDFs are real
| files on a faked private disk.
*/

beforeEach(function () {
    Storage::fake(ElibraryFiles::DISK);

    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $user = fn (string $code, string $scope = 'staff') => User::factory()->create(['role_id' => $role($code, $scope)->id]);

    $this->asha = $user('teacher');
    $this->clerk = $user('clerk');
    $this->principal = $user('principal');
    $this->student = $user('student', 'student');
    $this->parent = $user('parent', 'parent');

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 5]);
    $this->six = ElibraryClass::factory()->create(['name' => 'Class VI', 'sort_order' => 6]);

    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $this->sixMaths = Subject::factory()->inClass($this->six)->create(['name' => 'Mathematics VI']);
    $this->fiveChapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '3', 'name' => 'Fractions']);
    $this->fiveTopic = Topic::factory()->create(['chapter_id' => $this->fiveChapter->id, 'name' => 'Adding fractions']);
    $sixChapter = Chapter::factory()->create(['subject_id' => $this->sixMaths->id]);
    $sixTopic = Topic::factory()->create(['chapter_id' => $sixChapter->id]);

    $this->novel = Subject::factory()->general()->create(['name' => 'Novel']);
    $this->novelChapter = Chapter::factory()->create(['subject_id' => $this->novel->id, 'number' => '1', 'name' => 'Short stories']);
    $novelTopic = Topic::factory()->create(['chapter_id' => $this->novelChapter->id, 'name' => 'Animal tales']);

    $this->docs = [
        'five' => Document::factory()->onTopic($this->fiveTopic)->create(['title' => 'Fraction worksheet']),
        'fiveWhole' => Document::factory()->wholeChapter($this->fiveChapter)->create(['title' => 'Fractions full chapter']),
        'fiveNoParents' => Document::factory()->onTopic($this->fiveTopic)->readers(parents: false)->create(['title' => 'Teacher answer key']),
        'fiveNoStaff' => Document::factory()->onTopic($this->fiveTopic)->readers(staff: false)->create(['title' => 'Home practice']),
        'fiveOff' => Document::factory()->onTopic($this->fiveTopic)->inactive()->create(['title' => 'Draft sheet']),
        'six' => Document::factory()->onTopic($sixTopic)->create(['title' => 'Decimals sheet']),
        'novel' => Document::factory()->create(['subject_id' => $this->novel->id, 'title' => 'The Jungle Book', 'author' => 'Rudyard Kipling']),
        'novelChapter' => Document::factory()->wholeChapter($this->novelChapter)->create(['title' => 'Stories for all']),
        'novelTopic' => Document::factory()->onTopic($novelTopic)->create(['title' => 'The clever fox']),
    ];

    foreach ($this->docs as $doc) {
        Storage::disk(ElibraryFiles::DISK)->put($doc->file_path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();
    app(MainNames::class)->forget();
});

function elibraryFile(Document $doc): string
{
    return route('smartclass.elibrary.file', $doc);
}

// ----------------------------------------------------------- the file route

it('sends somebody not signed in to the sign-in page', function () {
    $this->get(elibraryFile($this->docs['novel']))->assertRedirect(route('login'));
    $this->get(route('smartclass.elibrary.document', $this->docs['novel']))->assertRedirect(route('login'));
    $this->get(route('smartclass.elibrary'))->assertRedirect(route('login'));

    expect(DocumentOpen::query()->count())->toBe(0);
});

it('streams a PDF inline to a reader', function () {
    $response = $this->actingAs($this->asha)->get(elibraryFile($this->docs['five']));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
    expect($response->headers->get('Content-Disposition'))->toStartWith('inline;');
});

it('lets every reader open a PDF of any E-library class', function () {
    // Nobody is kept to a class (plan 3.3): staff, parents and students alike.
    $this->actingAs($this->asha)->get(elibraryFile($this->docs['six']))->assertOk();
    $this->actingAs($this->parent)->get(elibraryFile($this->docs['six']))->assertOk();
    $this->actingAs($this->student)->get(elibraryFile($this->docs['six']))->assertOk();
    $this->actingAs($this->parent)->get(elibraryFile($this->docs['novelTopic']))->assertOk();
});

it('refuses a PDF whose E-library class is switched off', function () {
    $this->six->forceFill(['is_active' => false])->save();

    $this->actingAs($this->clerk)->get(elibraryFile($this->docs['six']))->assertForbidden();
    $this->actingAs($this->student)->get(route('smartclass.elibrary.document', $this->docs['six']))->assertForbidden();
    // Whoever manages class subjects still checks it.
    $this->actingAs($this->principal)->get(elibraryFile($this->docs['six']))->assertOk();
});

it('keeps a PDF from parents when its parents tick is off', function () {
    $this->actingAs($this->parent)->get(elibraryFile($this->docs['fiveNoParents']))->assertForbidden();
    // Staff still read it.
    $this->actingAs($this->asha)->get(elibraryFile($this->docs['fiveNoParents']))->assertOk();
});

it('answers 404 for a removed PDF, even to whoever manages it', function () {
    $doc = $this->docs['five'];
    $doc->delete();

    $this->actingAs($this->principal)->get(elibraryFile($doc))->assertNotFound();
    $this->actingAs($this->principal)->get(route('smartclass.elibrary.document', $doc))->assertNotFound();
    $this->actingAs($this->asha)->get(elibraryFile($doc))->assertNotFound();
    $this->actingAs($this->asha)->get(route('smartclass.elibrary.file', ['document' => 999999]))->assertNotFound();
});

it('lets whoever manages a PDF open one switched off, and nobody else', function () {
    $this->actingAs($this->principal)->get(elibraryFile($this->docs['fiveOff']))->assertOk();
    $this->actingAs($this->clerk)->get(elibraryFile($this->docs['fiveOff']))->assertForbidden();
});

it('refuses everything once the reading tick is taken away', function () {
    app(LoginControlService::class)->setAbility($this->clerk, 'elibrary.view', false, $this->principal);
    app(RoleAbilities::class)->forget();
    app(ElibraryScope::class)->forget();

    $this->actingAs($this->clerk)->get(elibraryFile($this->docs['novel']))->assertForbidden();
    $this->actingAs($this->clerk)->get(route('smartclass.elibrary'))->assertForbidden();
});

it('answers 404 when the file is gone from the disk', function () {
    Storage::disk(ElibraryFiles::DISK)->delete($this->docs['novel']->file_path);

    $this->actingAs($this->clerk)->get(elibraryFile($this->docs['novel']))->assertNotFound();
});

it('sends a cover to whoever may open the PDF, and 404 without one', function () {
    $doc = $this->docs['fiveNoParents'];
    Storage::disk(ElibraryFiles::DISK)->put('smartclass/elibrary/covers/2026/11/c.webp', 'not-really-a-picture');
    $doc->forceFill(['cover_path' => 'smartclass/elibrary/covers/2026/11/c.webp'])->save();

    $this->actingAs($this->asha)->get(route('smartclass.elibrary.cover', $doc))->assertOk();
    $this->actingAs($this->parent)->get(route('smartclass.elibrary.cover', $doc))->assertForbidden();
    $this->actingAs($this->asha)->get(route('smartclass.elibrary.cover', $this->docs['fiveWhole']))->assertNotFound();

    // A cover is not an open.
    expect(DocumentOpen::query()->count())->toBe(0);
});

// ------------------------------------------------------------- the open log

it('writes one open per person per 30 minutes', function () {
    $doc = $this->docs['five'];
    $count = fn (?User $user = null) => DocumentOpen::query()->where('document_id', $doc->id)
        ->when($user, fn ($q) => $q->where('user_id', $user->id))->count();

    $this->actingAs($this->asha)->get(elibraryFile($doc))->assertOk();
    $this->actingAs($this->asha)->get(elibraryFile($doc))->assertOk();
    // A range read further into the file is the same open.
    $this->actingAs($this->asha)->get(elibraryFile($doc), ['Range' => 'bytes=10-20']);

    expect($count($this->asha))->toBe(1)
        ->and(DocumentOpen::query()->where('document_id', $doc->id)->value('via'))->toBe(DocumentOpen::WEB);

    // Somebody else is their own open.
    $this->actingAs($this->clerk)->get(elibraryFile($doc))->assertOk();
    expect($count())->toBe(2);

    // 29 minutes on: still the same reading.
    $this->travel(29)->minutes();
    $this->actingAs($this->asha)->get(elibraryFile($doc))->assertOk();
    expect($count($this->asha))->toBe(1);

    // Past 30 minutes from the open: a new one.
    $this->travel(2)->minutes();
    $this->actingAs($this->asha)->get(elibraryFile($doc))->assertOk();
    expect($count($this->asha))->toBe(2);
});

it('counts an app open and a web open of the same PDF as one within 30 minutes', function () {
    $opens = app(ElibraryOpens::class);
    $doc = $this->docs['novel'];

    $opens->record($doc, $this->parent, DocumentOpen::APP);
    $opens->record($doc, $this->parent, DocumentOpen::WEB);

    expect(DocumentOpen::query()->where('user_id', $this->parent->id)->pluck('via')->all())->toBe([DocumentOpen::APP]);
});

it('refuses an unknown open source', function () {
    app(ElibraryOpens::class)->record($this->docs['novel'], $this->clerk, 'fax');
})->throws(InvalidArgumentException::class);

// ------------------------------------------------------------- the viewer

it('shows the viewer, with download and print only when the setting allows', function () {
    $doc = $this->docs['novel'];

    $this->actingAs($this->clerk)->get(route('smartclass.elibrary.document', $doc))
        ->assertOk()
        ->assertSee('The Jungle Book')
        ->assertSee(route('smartclass.elibrary.file', $doc), false)
        ->assertDontSee('data-print', false)
        ->assertDontSee('viewer-download', false);

    // Opening the viewer page alone is not an open; the file is.
    expect(DocumentOpen::query()->count())->toBe(0);

    ElibrarySetting::current()->forceFill(['allow_download' => true])->save();

    $this->actingAs($this->clerk)->get(route('smartclass.elibrary.document', $doc))
        ->assertOk()
        ->assertSee('data-print', false)
        ->assertSee('viewer-download', false);
});

it('names the E-library class above a class subject PDF in the viewer', function () {
    $this->actingAs($this->asha)->get(route('smartclass.elibrary.document', $this->docs['five']))
        ->assertOk()
        ->assertSee('Class V / Mathematics / Ch 3 Fractions / Adding fractions');
});

// ------------------------------------------------------------ the read screen

it('opens on the first E-library class and lists only what the reader may read', function () {
    $this->actingAs($this->asha)->get(route('smartclass.elibrary'))->assertOk()->assertSee('E-library');

    $page = Livewire::actingAs($this->asha)->test(Elibrary::class)
        ->assertSet('classId', $this->five->id)
        ->assertSee('Class VI')
        ->assertSee('Mathematics')
        ->assertDontSee('Mathematics VI')
        ->assertDontSee('Novel');

    $page->call('openSubject', $this->maths->id)
        ->assertSee('Fractions')
        ->call('openChapter', $this->fiveChapter->id)
        ->assertSee('Class V')
        ->assertSee('Whole chapter')
        ->assertSee('Fractions full chapter')
        ->assertSee('Adding fractions')
        ->assertSee('Fraction worksheet')
        ->assertSee('Teacher answer key')
        // Not for staff, and switched off.
        ->assertDontSee('Home practice')
        ->assertDontSee('Draft sheet')
        ->assertDontSee('Decimals sheet');
});

it('gives a student the same class list, by the students tick', function () {
    Livewire::actingAs($this->student)->test(Elibrary::class)
        ->assertSet('classId', $this->five->id)
        ->set('classId', $this->six->id)
        ->assertSee('Mathematics VI')
        ->call('openSubject', $this->sixMaths->id)
        ->call('openChapter', Chapter::query()->where('subject_id', $this->sixMaths->id)->value('id'))
        ->assertSee('Decimals sheet');
});

it('drops a class from the address that is switched off or unknown', function () {
    $this->six->forceFill(['is_active' => false])->save();

    Livewire::withQueryParams(['class' => $this->six->id, 'subject' => $this->sixMaths->id])
        ->actingAs($this->asha)
        ->test(Elibrary::class)
        ->assertSet('classId', $this->five->id)
        ->assertDontSee('Decimals sheet');

    Livewire::withQueryParams(['class' => 999999])
        ->actingAs($this->asha)
        ->test(Elibrary::class)
        ->assertSet('classId', $this->five->id);
});

it('empties subject and chapter on a new class, and keeps a subject to its class', function () {
    Livewire::actingAs($this->clerk)->test(Elibrary::class)
        ->call('openSubject', $this->maths->id)
        ->call('openChapter', $this->fiveChapter->id)
        ->set('classId', $this->six->id)
        ->assertSet('subjectId', null)
        ->assertSet('chapterId', null)
        // Class V's subject asked for under class VI: nothing opens.
        ->call('openSubject', $this->maths->id)
        ->assertDontSee('Fractions');
});

it('shows a general subject with its chapters and its own PDFs as a cover grid', function () {
    Livewire::actingAs($this->asha)->test(Elibrary::class)
        ->call('setTab', 'general')
        ->assertSee('Novel')
        ->assertDontSee('Mathematics')
        ->call('openSubject', $this->novel->id)
        ->assertSee('Chapters')
        ->assertSee('Short stories')
        ->assertSee('PDFs of this book')
        ->assertSee('The Jungle Book')
        ->assertSee('Rudyard Kipling')
        ->assertSee(route('smartclass.elibrary.document', $this->docs['novel']), false)
        // Under the chapter, not on the subject.
        ->assertDontSee('Stories for all')
        ->call('openChapter', $this->novelChapter->id)
        ->assertSee('General books')
        ->assertSee('Stories for all')
        ->assertSee('Animal tales')
        ->assertSee('The clever fox')
        ->assertDontSee('The Jungle Book');
});

it('shows a general subject without chapters as a plain cover grid', function () {
    $poems = Subject::factory()->general()->create(['name' => 'Poems']);
    Document::factory()->create(['subject_id' => $poems->id, 'title' => 'Twinkle twinkle']);

    Livewire::actingAs($this->asha)->test(Elibrary::class)
        ->call('setTab', 'general')
        ->call('openSubject', $poems->id)
        ->assertSee('Twinkle twinkle')
        ->assertDontSee('PDFs of this book');
});

it('searches titles on the open tab only', function () {
    $page = Livewire::actingAs($this->asha)->test(Elibrary::class)
        ->set('search', 'fraction')
        ->assertSee('Fraction worksheet')
        ->assertSee('Fractions full chapter')
        ->assertDontSee('The Jungle Book')
        ->assertDontSee('Home practice');

    // Class VI has no fractions.
    $page->set('classId', $this->six->id)
        ->set('search', 'fraction')
        ->assertSee('Nothing found');

    $page->call('setTab', 'general')
        ->assertSet('search', '')
        ->set('search', 'the')
        ->assertSee('The Jungle Book')
        // A general PDF under a topic is found too.
        ->assertSee('The clever fox')
        ->assertDontSee('Fraction worksheet')
        ->set('search', '%')
        ->assertSee('Nothing found');
});

it('says so when there is no E-library class, and keeps the general shelf open', function () {
    ElibraryClass::query()->update(['is_active' => false]);

    Livewire::actingAs($this->asha)->test(Elibrary::class)
        ->assertSet('classId', null)
        ->assertSee('The school has not added any E-library class yet')
        ->call('setTab', 'general')
        ->assertSee('Novel');
});

it('opens the place a new-PDF notification links to (tab, class, subject, chapter, topic)', function () {
    // The bell link: /smart-class/elibrary?tab=class&class=&subject=&chapter=&topic=
    $url = route('smartclass.elibrary', [
        'tab' => 'class', 'class' => $this->five->id, 'subject' => $this->maths->id,
        'chapter' => $this->fiveChapter->id, 'topic' => $this->fiveTopic->id,
    ]);
    $this->actingAs($this->asha)->get($url)
        ->assertOk()
        ->assertSee('Fraction worksheet')
        ->assertSee('data-focused-topic', false);

    Livewire::withQueryParams(['tab' => 'class', 'class' => $this->five->id, 'subject' => $this->maths->id, 'chapter' => $this->fiveChapter->id, 'topic' => $this->fiveTopic->id])
        ->actingAs($this->asha)->test(Elibrary::class)
        ->assertSet('classId', $this->five->id)
        ->assertSet('topicId', $this->fiveTopic->id)
        ->assertViewHas('focusTopicId', $this->fiveTopic->id)
        ->assertSee('Fraction worksheet')
        // Moving on clears the pointer.
        ->call('backTo', 'chapters')
        ->assertSet('topicId', null);

    // General: no class; the chapter is worked out from the topic when only the topic is given.
    $topic = Topic::query()->where('chapter_id', $this->novelChapter->id)->firstOrFail();
    Livewire::withQueryParams(['tab' => 'general', 'subject' => $this->novel->id, 'topic' => $topic->id])
        ->actingAs($this->student)->test(Elibrary::class)
        ->assertSet('chapterId', $this->novelChapter->id)
        ->assertSee('The clever fox')
        ->assertSee('data-focused-topic', false);

    // A general subject with no chapter: the subject's own PDFs.
    Livewire::withQueryParams(['tab' => 'general', 'subject' => $this->novel->id])
        ->actingAs($this->parent)->test(Elibrary::class)
        ->assertSee('The Jungle Book');

    // An unknown topic is dropped, not an error.
    Livewire::withQueryParams(['tab' => 'general', 'subject' => $this->novel->id, 'topic' => 999999])
        ->actingAs($this->asha)->test(Elibrary::class)
        ->assertSet('topicId', null)
        ->assertSee('The Jungle Book');
});

it('shows the menu entry as a link', function () {
    $this->actingAs($this->clerk)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('href="'.route('smartclass.elibrary').'"', false);
});
