<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\SmartClass\SubjectIcons;
use App\Support\Access\Abilities;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use App\Support\SmartClass\MainNames;
use Illuminate\Support\Facades\Storage;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\Sanctum;

/*
| /api/v1/smart-class/modules and /api/v1/elibrary/* (docs/design/smart-
| class-elibrary-plan.md 3.3, 10B; E11.1-E11.9, E11.16, E11.17, E13.10): the
| shapes the Flutter app is built against, every word from the server, and
| the same scope as the web - every reader sees every E-library class, the
| who-can-read ticks decide, a PDF one may not open is a 404.
|
| E-library classes V, VI and IX (the E-library's own list, not the ERP's).
| Mathematics is a class subject of V and of IX; Novel is a general subject
| with PDFs on the subject and on a chapter / topic.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $user = fn (string $code, string $scope = 'staff') => User::factory()->create(['role_id' => $role($code, $scope)->id]);

    $this->principal = $user('principal');
    $this->bina = $user('teacher');
    $this->parent = $user('parent', 'parent');
    $this->student = $user('student', 'student');

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 5]);
    $this->six = ElibraryClass::factory()->create(['name' => 'Class VI', 'sort_order' => 6]);
    $this->nine = ElibraryClass::factory()->create(['name' => 'Class IX', 'sort_order' => 9]);

    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $this->nineMaths = Subject::factory()->inClass($this->nine)->create(['name' => 'Mathematics']);
    $this->fiveChapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '3', 'name' => 'Fractions']);
    $this->fiveTopic = Topic::factory()->create(['chapter_id' => $this->fiveChapter->id, 'name' => 'Adding fractions']);
    $this->nineTopic = Topic::factory()->create(['chapter_id' => Chapter::factory()->create(['subject_id' => $this->nineMaths->id])->id]);

    $this->novel = Subject::factory()->general()->create(['name' => 'Novel']);
    $this->novelChapter = Chapter::factory()->create(['subject_id' => $this->novel->id, 'number' => null, 'name' => 'Short stories']);
    $this->novelTopic = Topic::factory()->create(['chapter_id' => $this->novelChapter->id, 'name' => 'Animal tales']);

    $this->docs = [
        'five' => Document::factory()->onTopic($this->fiveTopic)->create(['title' => 'Adding fractions', 'file_size' => 2516582]),
        'fiveWhole' => Document::factory()->wholeChapter($this->fiveChapter)->create(),
        'fiveNoParents' => Document::factory()->onTopic($this->fiveTopic)->readers(parents: false)->create(),
        'fiveOff' => Document::factory()->onTopic($this->fiveTopic)->inactive()->create(),
        'nine' => Document::factory()->onTopic($this->nineTopic)->create(),
        'novel' => Document::factory()->create(['subject_id' => $this->novel->id, 'title' => 'Malgudi Days', 'author' => 'R K Narayan']),
        'novel2' => Document::factory()->create(['subject_id' => $this->novel->id, 'title' => 'Panchatantra']),
        'novelChapter' => Document::factory()->wholeChapter($this->novelChapter)->create(['title' => 'Stories for all']),
        'novelTopic' => Document::factory()->onTopic($this->novelTopic)->create(['title' => 'The clever fox']),
    ];

    elibraryApiForget();
});

function elibraryApiForget(): void
{
    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();
    app(MainNames::class)->forget();
}

function elibrarySignIn(User $user): void
{
    Sanctum::actingAs($user, Abilities::for($user));
}

function elibraryLicenceWithout(string ...$codes): void
{
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, $codes)),
        catalogue: LicenseModules::CODES,
    ));
    elibraryApiForget();
}

// ------------------------------------------------------------ smart class modules

it('lists the Smart class sub-modules: E-library ready, Games and Quiz coming soon', function () {
    elibrarySignIn($this->principal);

    $data = $this->getJson('/api/v1/smart-class/modules')->assertOk()->json('data');

    expect($data['title'])->toBe('Smart class')
        ->and(collect($data['modules'])->pluck('code')->all())->toBe(['elibrary', 'games', 'quiz'])
        ->and($data['modules'][0])->toBe(['code' => 'elibrary', 'label' => 'E-library', 'status' => 'ready', 'badge' => null, 'message' => null])
        ->and($data['modules'][1]['status'])->toBe('coming_soon')
        ->and($data['modules'][1]['badge'])->toBe('Coming soon')
        ->and($data['modules'][1]['message'])->toBeString()->not->toBe('');
});

it('leaves a sub-module out when its licence is off, and everything when smart_class is off', function () {
    elibraryLicenceWithout('smart_games');
    elibrarySignIn($this->principal);
    expect(collect($this->getJson('/api/v1/smart-class/modules')->assertOk()->json('data.modules'))->pluck('code')->all())
        ->toBe(['elibrary', 'quiz']);

    elibraryLicenceWithout('smart_class');
    elibrarySignIn($this->principal);
    expect($this->getJson('/api/v1/smart-class/modules')->assertOk()->json('data.modules'))->toBe([]);
});

// ------------------------------------------------------------ home

it('gives everybody the home: every label, both tabs and the same E-library class picker', function () {
    $expectedPicker = [
        'kind' => 'class', 'label' => 'Class',
        'options' => [
            ['id' => $this->five->id, 'label' => 'Class V'],
            ['id' => $this->six->id, 'label' => 'Class VI'],
            ['id' => $this->nine->id, 'label' => 'Class IX'],
        ],
        'selected_id' => $this->five->id,
    ];

    foreach ([$this->principal, $this->bina, $this->parent, $this->student] as $who) {
        elibrarySignIn($who);

        $data = $this->getJson('/api/v1/elibrary/home')->assertOk()->json('data');

        expect(array_keys($data['labels']))->toBe([
            'title', 'search', 'subjects', 'chapters', 'topics', 'whole_chapter', 'open', 'pages',
            'author', 'language', 'loading', 'empty_subjects', 'empty_documents', 'error_open', 'download',
            'subject_pdfs', 'contents', 'open_in_book', 'page', 'loading_book', 'error_book',
            'zoom_in', 'zoom_out', 'fit_page',
        ]);
        foreach ($data['labels'] as $word) {
            expect($word)->toBeString()->not->toBe('');
        }
        expect($data['labels']['title'])->toBe('E-library')
            ->and($data['labels']['subject_pdfs'])->toBe('PDFs of this book')
            ->and($data['tabs'])->toBe([['code' => 'class', 'label' => 'Class books'], ['code' => 'general', 'label' => 'General books']])
            ->and($data['picker'])->toBe($expectedPicker)
            ->and($data['can_download'])->toBeFalse();

        elibraryApiForget();
    }
});

it('leaves a switched-off class out of the picker, and the class tab out when no class subject is left', function () {
    $this->six->forceFill(['is_active' => false])->save();
    elibrarySignIn($this->parent);

    expect($this->getJson('/api/v1/elibrary/home')->assertOk()->json('data.picker.options.*.id'))
        ->toBe([$this->five->id, $this->nine->id]);

    ElibraryClass::query()->update(['is_active' => false]);
    $data = $this->getJson('/api/v1/elibrary/home')->assertOk()->json('data');
    expect($data['tabs'])->toBe([['code' => 'general', 'label' => 'General books']])
        ->and($data['picker']['options'])->toBe([])
        ->and($data['picker']['selected_id'])->toBeNull();
});

it('lists the E-library classes alone on /elibrary/classes', function () {
    elibrarySignIn($this->student);

    $this->getJson('/api/v1/elibrary/classes')->assertOk()->assertExactJson([
        'data' => [
            ['id' => $this->five->id, 'label' => 'Class V'],
            ['id' => $this->six->id, 'label' => 'Class VI'],
            ['id' => $this->nine->id, 'label' => 'Class IX'],
        ],
        'meta' => ['label' => 'Class', 'selected_id' => $this->five->id],
    ]);
});

it('speaks the app language: labels in Hindi when the app locale is Hindi', function () {
    app()->setLocale('hi');
    elibrarySignIn($this->principal);

    $data = $this->getJson('/api/v1/elibrary/home')->assertOk()->json('data');

    expect($data['labels']['title'])->toBe('ई-लाइब्रेरी')
        // Hindi is switched off (2026-11-17) and lang/hi.json is not kept up: the 2026-11-20
        // "book" words have no Hindi line, so a label without one falls back to English.
        ->and($data['labels']['chapters'])->toBe('अध्याय')
        ->and($data['labels']['subject_pdfs'])->toBe('PDFs of this book')
        ->and($data['tabs'][0]['label'])->toBe('Class books');
});

// ------------------------------------------------------------ subjects

it('lists a class’s subjects with chapter and PDF counts of what the reader may open', function () {
    elibrarySignIn($this->principal);

    $this->getJson('/api/v1/elibrary/subjects?kind=class&class_id='.$this->five->id)
        ->assertOk()
        ->assertExactJson(['data' => [[
            'id' => $this->maths->id, 'name' => 'Mathematics',
            'short_name' => $this->maths->short_name, 'colour' => $this->maths->colour,
            'icon_url' => url('/api/v1/elibrary/subjects/'.$this->maths->id.'/icon?v='.$this->maths->updated_at->getTimestamp().'.'.SubjectIcons::VERSION),
            // five, fiveWhole, fiveNoParents - not the switched-off one.
            'chapters_count' => 1, 'documents_count' => 3,
        ]]]);

    // A class with no subject.
    $this->getJson('/api/v1/elibrary/subjects?kind=class&class_id='.$this->six->id)->assertOk()->assertExactJson(['data' => []]);
});

it('lets a parent and a student read any class, by their tick', function () {
    elibrarySignIn($this->parent);
    // fiveNoParents is not for parents.
    expect($this->getJson('/api/v1/elibrary/subjects?kind=class&class_id='.$this->five->id)->assertOk()->json('data.0.documents_count'))->toBe(2)
        ->and($this->getJson('/api/v1/elibrary/subjects?kind=class&class_id='.$this->nine->id)->assertOk()->json('data.0.documents_count'))->toBe(1);

    elibraryApiForget();
    elibrarySignIn($this->student);
    expect($this->getJson('/api/v1/elibrary/subjects?kind=class&class_id='.$this->five->id)->assertOk()->json('data.0.documents_count'))->toBe(3);
});

it('lists general subjects for everybody, with chapter and PDF counts', function () {
    foreach ([$this->principal, $this->bina, $this->parent, $this->student] as $who) {
        elibrarySignIn($who);
        $this->getJson('/api/v1/elibrary/subjects?kind=general')->assertOk()->assertExactJson(['data' => [[
            'id' => $this->novel->id, 'name' => 'Novel',
            'short_name' => $this->novel->short_name, 'colour' => $this->novel->colour,
            'icon_url' => url('/api/v1/elibrary/subjects/'.$this->novel->id.'/icon?v='.$this->novel->updated_at->getTimestamp().'.'.SubjectIcons::VERSION),
            // Two on the subject, one on the chapter, one on the topic.
            'chapters_count' => 1, 'documents_count' => 4, 'subject_documents_count' => 2,
        ]]]);
        elibraryApiForget();
    }
});

it('asks for a class and a kind, and answers 404 for a class not on the list', function () {
    elibrarySignIn($this->bina);

    $this->getJson('/api/v1/elibrary/subjects?kind=class')->assertStatus(422)->assertJsonValidationErrors('class_id');
    $this->getJson('/api/v1/elibrary/subjects')->assertStatus(422)->assertJsonValidationErrors('kind');
    $this->getJson('/api/v1/elibrary/subjects?kind=class&class_id=abc')->assertStatus(422)->assertJsonValidationErrors('class_id');
    $this->getJson('/api/v1/elibrary/subjects?kind=class&class_id=999999')->assertNotFound()->assertJson(['code' => 'not_found']);

    $this->nine->forceFill(['is_active' => false])->save();
    $this->getJson('/api/v1/elibrary/subjects?kind=class&class_id='.$this->nine->id)->assertNotFound();

    // child_id is gone: it is not a class.
    $this->getJson('/api/v1/elibrary/subjects?kind=class&child_id='.$this->five->id)->assertStatus(422)->assertJsonValidationErrors('class_id');
});

// ------------------------------------------------------------ chapters and documents

it('lists a class subject’s chapters with the label, topics and counts, class_id not needed', function () {
    elibrarySignIn($this->principal);

    $expected = ['data' => [[
        'id' => $this->fiveChapter->id, 'number' => '3', 'name' => 'Fractions',
        'label' => 'Ch 3 · Fractions', 'whole_chapter_count' => 1, 'book_links' => [],
        'topics' => [['id' => $this->fiveTopic->id, 'name' => 'Adding fractions', 'documents_count' => 2, 'book_links' => []]],
    ]]];

    $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters')->assertOk()->assertExactJson($expected);
    $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters?class_id='.$this->five->id)->assertOk()->assertExactJson($expected);
    // Another class's id for this subject: not found.
    $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters?class_id='.$this->nine->id)->assertNotFound();
});

it('lists a general subject’s chapters and their PDFs', function () {
    elibrarySignIn($this->parent);

    $this->getJson('/api/v1/elibrary/subjects/'.$this->novel->id.'/chapters?class_id='.$this->five->id)
        ->assertOk()
        ->assertExactJson(['data' => [[
            'id' => $this->novelChapter->id, 'number' => null, 'name' => 'Short stories',
            'label' => 'Short stories', 'whole_chapter_count' => 1, 'book_links' => [],
            'topics' => [['id' => $this->novelTopic->id, 'name' => 'Animal tales', 'documents_count' => 1, 'book_links' => []]],
        ]]]);

    expect($this->getJson('/api/v1/elibrary/chapters/'.$this->novelChapter->id.'/documents')->assertOk()->json('data.*.title'))
        ->toBe(['Stories for all'])
        ->and($this->getJson('/api/v1/elibrary/topics/'.$this->novelTopic->id.'/documents')->assertOk()->json('data.*.title'))
        ->toBe(['The clever fox']);
});

it('gives the topic’s PDFs and the whole-chapter PDFs, in the document shape', function () {
    elibrarySignIn($this->principal);

    $topic = $this->getJson('/api/v1/elibrary/topics/'.$this->fiveTopic->id.'/documents')->assertOk()->json('data');
    $doc = $this->docs['five'];

    expect(collect($topic)->pluck('id')->all())->toEqualCanonicalizing([$doc->id, $this->docs['fiveNoParents']->id])
        ->and(collect($topic)->firstWhere('id', $doc->id))->toBe([
            'id' => $doc->id, 'title' => 'Adding fractions', 'author' => null, 'language' => null,
            'format' => 'pdf',
            'cover_url' => url('/api/v1/elibrary/documents/'.$doc->id.'/cover'),
            'page_count' => 4, 'size_label' => '2.4 MB',
            'added_label' => 'Added on '.$doc->created_at->format('j M Y'),
            'file_url' => url('/api/v1/elibrary/documents/'.$doc->id.'/file'),
            'book_url' => null,
            'can_download' => false,
        ]);

    expect(collect($this->getJson('/api/v1/elibrary/chapters/'.$this->fiveChapter->id.'/documents')->assertOk()->json('data'))->pluck('id')->all())
        ->toBe([$this->docs['fiveWhole']->id]);
});

it('answers 404 for a subject, chapter or topic switched off, removed, or under a class switched off', function () {
    elibrarySignIn($this->parent);

    // Any class is open to a parent - their own tick decides the PDFs.
    expect($this->getJson('/api/v1/elibrary/topics/'.$this->fiveTopic->id.'/documents')->assertOk()->json('data.*.id'))
        ->toBe([$this->docs['five']->id]);
    $this->getJson('/api/v1/elibrary/topics/'.$this->nineTopic->id.'/documents')->assertOk();

    $this->nine->forceFill(['is_active' => false])->save();
    $this->getJson('/api/v1/elibrary/topics/'.$this->nineTopic->id.'/documents')->assertNotFound()->assertJson(['code' => 'not_found']);
    $this->getJson('/api/v1/elibrary/chapters/'.$this->nineTopic->chapter_id.'/documents')->assertNotFound();
    $this->getJson('/api/v1/elibrary/subjects/'.$this->nineMaths->id.'/chapters')->assertNotFound();

    $this->novelChapter->forceFill(['is_active' => false])->save();
    $this->getJson('/api/v1/elibrary/chapters/'.$this->novelChapter->id.'/documents')->assertNotFound();
    $this->getJson('/api/v1/elibrary/topics/'.$this->novelTopic->id.'/documents')->assertNotFound();

    $this->maths->delete();
    $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters')->assertNotFound();
    $this->getJson('/api/v1/elibrary/subjects/999999/chapters')->assertNotFound();
});

it('pages and searches a general subject’s own PDFs - not those under a chapter', function () {
    elibrarySignIn($this->parent);

    $all = $this->getJson('/api/v1/elibrary/subjects/'.$this->novel->id.'/documents?per_page=1')->assertOk();
    expect($all->json('meta.total'))->toBe(2)
        ->and($all->json('meta.last_page'))->toBe(2)
        ->and($all->json('data'))->toHaveCount(1);

    expect($this->getJson('/api/v1/elibrary/subjects/'.$this->novel->id.'/documents?q=narayan')->assertOk()->json('data.*.title'))
        ->toBe(['Malgudi Days'])
        ->and($this->getJson('/api/v1/elibrary/subjects/'.$this->novel->id.'/documents?q=fox')->assertOk()->json('data'))
        ->toBe([]);

    // Not a general subject.
    $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/documents')->assertNotFound();
});

// ------------------------------------------------------------ the file and the cover

it('streams the PDF and logs the open once, via the app', function () {
    Storage::fake('local');
    $doc = $this->docs['five'];
    Storage::disk('local')->put($doc->file_path, "%PDF-1.4\n%test\n");
    elibrarySignIn($this->parent);

    $response = $this->get('/api/v1/elibrary/documents/'.$doc->id.'/file')->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline');

    $this->get('/api/v1/elibrary/documents/'.$doc->id.'/file')->assertOk();

    expect(DocumentOpen::query()->where('document_id', $doc->id)->get())
        ->toHaveCount(1)
        ->first()->via->toBe(DocumentOpen::APP);
});

it('answers 404 for a PDF the reader may not open, and for a file gone from disk', function () {
    Storage::fake('local');
    foreach ($this->docs as $doc) {
        Storage::disk('local')->put($doc->file_path, "%PDF-1.4\n");
    }
    elibrarySignIn($this->parent);

    $this->getJson('/api/v1/elibrary/documents/'.$this->docs['fiveNoParents']->id.'/file')->assertNotFound();
    $this->getJson('/api/v1/elibrary/documents/'.$this->docs['nine']->id.'/file')->assertOk();
    $this->getJson('/api/v1/elibrary/documents/'.$this->docs['fiveOff']->id.'/file')->assertNotFound();
    $this->getJson('/api/v1/elibrary/documents/999999/file')->assertNotFound();

    // Its E-library class switched off.
    $this->nine->forceFill(['is_active' => false])->save();
    $this->getJson('/api/v1/elibrary/documents/'.$this->docs['nine']->id.'/file')->assertNotFound();

    Storage::disk('local')->delete($this->docs['five']->file_path);
    $this->getJson('/api/v1/elibrary/documents/'.$this->docs['five']->id.'/file')->assertNotFound();

    expect(DocumentOpen::query()->where('document_id', '!=', $this->docs['nine']->id)->count())->toBe(0);
});

it('serves the cover, or 404 when the PDF has none', function () {
    Storage::fake('local');
    elibrarySignIn($this->principal);

    $this->getJson('/api/v1/elibrary/documents/'.$this->docs['novel']->id.'/cover')->assertNotFound();

    Storage::disk('local')->put('smartclass/covers/x.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    $this->docs['novel']->forceFill(['cover_path' => 'smartclass/covers/x.png'])->save();

    $this->get('/api/v1/elibrary/documents/'.$this->docs['novel']->id.'/cover')->assertOk();
});

// ------------------------------------------------------------ licence and abilities

it('answers 403 module_disabled when the licence leaves the E-library out', function () {
    elibraryLicenceWithout('smart_elibrary');
    Sanctum::actingAs($this->principal, ['elibrary.view']);

    $this->getJson('/api/v1/elibrary/home')->assertForbidden()
        ->assertJson(['code' => 'module_disabled', 'details' => ['module' => 'smart_elibrary']]);

    elibraryLicenceWithout('smart_class', 'smart_elibrary');
    Sanctum::actingAs($this->principal, ['elibrary.view']);

    $this->getJson('/api/v1/elibrary/documents/'.$this->docs['novel']->id.'/file')->assertForbidden()
        ->assertJson(['code' => 'module_disabled', 'details' => ['module' => 'smart_class']]);
});

it('answers 403 missing_ability without elibrary.view on the token or the role', function () {
    Sanctum::actingAs($this->principal, ['dashboard.view']);
    $this->getJson('/api/v1/elibrary/home')->assertForbidden()->assertJson(['code' => 'missing_ability']);

    // A token minted with elibrary.child, for a member of staff: the role decides.
    Sanctum::actingAs($this->principal, ['elibrary.child']);
    $this->getJson('/api/v1/elibrary/subjects?kind=general')->assertForbidden()->assertJson(['code' => 'missing_ability']);

    // A parent's token without elibrary.child.
    Sanctum::actingAs($this->parent, ['elibrary.view']);
    $this->getJson('/api/v1/elibrary/home')->assertForbidden()->assertJson(['code' => 'missing_ability']);
});

// ------------------------------------------------------------ subject icon (E14.1)

it('serves a subject icon: the flat book in the subject’s colour as PNG when it has no logo, drawn once', function () {
    Storage::fake('local');
    $this->maths->forceFill(['colour' => '#2E7D32'])->save();
    elibrarySignIn($this->student);

    $first = $this->get('/api/v1/elibrary/subjects/'.$this->maths->id.'/icon?v=1')->assertOk()
        ->assertHeader('Content-Type', 'image/png');
    expect($first->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=86400')
        ->and($first->headers->get('ETag'))->not->toBeEmpty();

    $png = (string) file_get_contents($first->baseResponse->getFile()->getPathname());
    $info = getimagesizefromstring($png);
    expect($info[0])->toBe(256)->and($info[1])->toBe(256)->and($info['mime'])->toBe('image/png');

    // The book is in the subject's colour; the corner is see-through.
    $image = imagecreatefromstring($png);
    $at = fn (int $x, int $y) => imagecolorsforindex($image, imagecolorat($image, $x, $y));
    expect($at(140, 100))->toMatchArray(['red' => 0x2E, 'green' => 0x7D, 'blue' => 0x32, 'alpha' => 0])
        ->and($at(2, 2)['alpha'])->toBe(127);

    // Drawn once per colour and kept on the private disk.
    expect(Storage::disk('local')->allFiles('smartclass/elibrary/subject-icons/default'))
        ->toBe(['smartclass/elibrary/subject-icons/default/book-v'.SubjectIcons::VERSION.'-2e7d32.png']);

    // The same ETag again: 304.
    $this->get('/api/v1/elibrary/subjects/'.$this->maths->id.'/icon?v=1', ['If-None-Match' => $first->headers->get('ETag')])
        ->assertStatus(304);

    // No colour: the theme copper.
    $this->get('/api/v1/elibrary/subjects/'.$this->novel->id.'/icon')->assertOk()->assertHeader('Content-Type', 'image/png');
    Storage::disk('local')->assertExists('smartclass/elibrary/subject-icons/default/book-v'.SubjectIcons::VERSION.'-'.ltrim(SubjectIcons::COPPER, '#').'.png');
});

it('serves the subject’s own logo as WebP, and icon_url changes when the subject does', function () {
    Storage::fake('local');
    $image = imagecreatetruecolor(30, 20);
    ob_start();
    imagewebp($image);
    Storage::disk('local')->put('smartclass/elibrary/subject-icons/2026/11/logo.webp', (string) ob_get_clean());

    elibrarySignIn($this->principal);
    $before = $this->getJson('/api/v1/elibrary/subjects?kind=general')->json('data.0.icon_url');

    $this->travel(5)->minutes();
    $this->novel->forceFill(['icon_path' => 'smartclass/elibrary/subject-icons/2026/11/logo.webp'])->save();

    $after = $this->getJson('/api/v1/elibrary/subjects?kind=general')->json('data.0.icon_url');
    expect($after)->not->toBe($before)->toStartWith(url('/api/v1/elibrary/subjects/'.$this->novel->id.'/icon?v='));

    $this->get($after)->assertOk()->assertHeader('Content-Type', 'image/webp');
});

it('guards the subject icon like the rest of the E-library API', function () {
    Storage::fake('local');

    // Not signed in.
    $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/icon')->assertUnauthorized();

    // Unknown or switched-off subject, or its class switched off: 404.
    elibrarySignIn($this->parent);
    $this->getJson('/api/v1/elibrary/subjects/999999/icon')->assertNotFound();
    $this->nineMaths->forceFill(['is_active' => false])->save();
    $this->getJson('/api/v1/elibrary/subjects/'.$this->nineMaths->id.'/icon')->assertNotFound();
    $this->six->forceFill(['is_active' => false])->save();
    $sixSubject = Subject::factory()->inClass($this->six)->create(['name' => 'Science']);
    $this->getJson('/api/v1/elibrary/subjects/'.$sixSubject->id.'/icon')->assertNotFound();

    // A token without the E-library ability.
    Sanctum::actingAs($this->student, ['students.view']);
    $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/icon')->assertForbidden();

    // E-library not in the licence.
    elibraryLicenceWithout('smart_elibrary');
    elibrarySignIn($this->student);
    $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/icon')->assertForbidden();
});
