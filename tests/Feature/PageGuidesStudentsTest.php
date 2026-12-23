<?php

use App\Livewire\Homework\HomeworkList;
use App\Livewire\ParentList;
use App\Livewire\Parents\ParentLogins;
use App\Livewire\StudentList;
use App\Livewire\Students\IncompleteData;
use App\Livewire\Students\Photographs;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Services\HomeworkService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The "Show me how" walk-throughs on the Students, Parents and Homework pages,
| and in every panel and box those pages open: each is handed to its view,
| drawn under its own id with a "Show me how", and every balloon points at
| something really on the page for an admin with a little data. A panel's or
| a box's guide answers only its own button (`only`).
|
| A balloon about a button the person is not given (New admission, Import,
| Export, Erase, Redo roll numbers before a section is picked, Parent logins,
| Save on a read-only family, Assign homework, Edit / Remove) is left out of
| their guide altogether - the guide's text is in the page, so it must not
| name what they cannot do.
|
| Targets that are on screen only in some states (the guide skips them):
|   - students-list, parents-list: row-actions, tick (a row on the list)
|   - students-list-erase: erase-keep (a student linked to other records)
|   - students-incomplete: table and count (somebody on the roll; count only
|     while a detail is missing)
|   - students-photos: add-photo, parent-photo (first row only)
|   - parent-logins: tick, row-open (a parent on the list), bulk-bar
|     (somebody ticked), result (after an action)
|   - homework-list: homework-row / done / row-actions (homework on the
|     list); a parent's child (two or more children)
|   - homework-list-view: hw-view-material (a file or a link)
| Each is shown here in the state that draws it.
*/

beforeEach(function () {
    Storage::fake('local');
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->six->sections()->attach([
        $this->a->id => ['school_id' => $this->school->id, 'is_active' => true],
        $this->b->id => ['school_id' => $this->school->id, 'is_active' => true],
    ]);
    $this->maths = Subject::create([
        'school_id' => $this->school->id, 'code' => 'MATH', 'name' => 'Mathematics',
        'category' => 'SCHOLASTIC', 'modules' => ['homework'],
    ]);
    $this->maths->schoolClasses()->attach($this->six->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $admit = fn (array $o) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_email' => 'subodh.das@family.test',
        'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o), $this->admin->id);

    // Two brothers in VI A and VI B, one family.
    $this->tushar = $admit([]);
    $this->tamal = $admit(['first_name' => 'Tamal', 'section_id' => $this->b->id, 'sibling_ids' => [$this->tushar->id]]);

    app(TeachingScope::class)->forget();
});

/**
 * A guide is handed to the view, drawn under its id with a "Show me how", and
 * every balloon's target is in the HTML.
 *
 * @param  string  $key  the view variable holding the steps
 * @param  list<string>  $absent  targets this state deliberately does not draw
 * @param  list<string>  $either  targets that may or may not be drawn here
 * @return list<array{target?: string, title: string, body: string}>
 */
function assertGuide(Testable $page, string $key, string $id, array $absent = [], array $either = []): array
{
    $guide = $page->viewData($key);
    $html = $page->html();

    expect($guide)->toBeArray()->not->toBeEmpty()
        ->and(count($guide))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(10)
        ->and($html)->toContain('Show me how')
        ->and($html)->toContain('wire:key="guide-'.$id.'"')
        // The first balloon is about something always there.
        ->and($guide[0]['target'] ?? null)->not->toBeIn(array_map(fn ($t) => '[data-guide="'.$t.'"]', $absent));

    foreach ($guide as $step) {
        expect($step['title'])->not->toBe('')->and($step['body'])->not->toBe('');

        if (! isset($step['target'])) {
            continue;
        }

        preg_match('/^\[data-guide="([a-z-]+)"\]$/', $step['target'], $m);
        expect($m)->not->toBeEmpty();

        if (in_array($m[1], $either, true)) {
            continue;
        }

        in_array($m[1], $absent, true)
            ? expect($html)->not->toContain('data-guide="'.$m[1].'"')
            : expect($html)->toContain('data-guide="'.$m[1].'"');
    }

    return $guide;
}

/** A drawer's or a box's guide answers only its own "Show me how". */
function assertOwnGuide(Testable $page, string $id): void
{
    expect(str_replace('&#039;', "'", $page->html()))->toContain("guide-start', { id: '{$id}' }");
}

// ------------------------------------------------------------ Students

it('walks an admin through Students, every button explained', function () {
    $page = Livewire::actingAs($this->admin)->test(StudentList::class)->assertOk();

    $guide = assertGuide($page, 'guide', 'students-list');

    expect(array_column($guide, 'title'))->toBe([
        'Pick a class', 'Find a student', 'Open a student', 'More in Actions',
        'Erase for good', 'What is still missing', 'Add a new student', 'Add many at once', 'Get the list in Excel',
    ])->and($page->html())->not->toContain('Redo roll numbers');

    // Redo roll numbers, and its balloon, come once a class and a section are picked.
    $page->set('class', $this->six->id)->set('section', $this->a->id);
    expect(array_column(assertGuide($page, 'guide', 'students-list'), 'title'))->toContain('Redo roll numbers');
});

it('leaves out of the Students guide what a teacher is not given', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $page = Livewire::actingAs($teacher)->test(StudentList::class)->assertOk();
    $titles = array_column($page->viewData('guide'), 'title');

    expect($titles)->toContain('Find a student')
        ->not->toContain('Get the list in Excel')
        ->not->toContain('Add many at once')
        ->not->toContain('Erase for good')
        ->and($page->html())->not->toContain('Export to Excel')->not->toContain('Quick edit');
});

it('skips the row menu on Students while nothing matches', function () {
    $page = Livewire::actingAs($this->admin)->test(StudentList::class)->set('search', 'nobody-at-all');

    assertGuide($page, 'guide', 'students-list', absent: ['row-actions', 'tick']);
});

it('guides the student panel, Quick edit and the three boxes on Students', function () {
    $page = Livewire::actingAs($this->admin)->test(StudentList::class);

    $page->call('view', $this->tushar->id);
    assertGuide($page, 'viewGuide', 'students-list-view');
    assertOwnGuide($page, 'students-list-view');
    $page->call('closeView');

    $page->call('openQuickEdit', $this->tushar->id);
    assertGuide($page, 'quickGuide', 'students-list-quick-edit');
    assertOwnGuide($page, 'students-list-quick-edit');
    $page->call('closeQuickEdit');

    $page->call('confirmDelete', $this->tushar->id);
    assertGuide($page, 'removeGuide', 'students-list-remove');
    $page->call('cancelDelete');

    $page->set('class', $this->six->id)->set('section', $this->a->id)->call('confirmRenumber');
    assertGuide($page, 'renumberGuide', 'students-list-renumber');
    $page->call('cancelRenumber');

    // "Who must stay" shows only when a student is linked to other records.
    $page->call('askErase', $this->tushar->id);
    assertGuide($page, 'eraseGuide', 'students-list-erase', either: ['erase-keep']);
    assertOwnGuide($page, 'students-list-erase');
});

// ------------------------------------------------------------ Incomplete data, Photographs

it('walks an admin through Incomplete data', function () {
    $page = Livewire::actingAs($this->admin)->test(IncompleteData::class)->assertOk();

    // The admission above leaves details out (blood group, Aadhaar...), so a
    // number links to students.
    assertGuide($page, 'guide', 'students-incomplete');
});

it('walks an admin through Photographs', function () {
    $page = Livewire::actingAs($this->admin)->test(Photographs::class)->assertOk();

    assertGuide($page, 'guide', 'students-photos');
});

// ------------------------------------------------------------ Parents

it('walks an admin through Parents and the family panel', function () {
    $page = Livewire::actingAs($this->admin)->test(ParentList::class)->assertOk();

    expect(array_column(assertGuide($page, 'guide', 'parents-list'), 'title'))->toContain('Login access');

    $page->call('edit', $this->tushar->family_id);
    $family = assertGuide($page, 'familyGuide', 'parents-list-family', absent: ['family-close']);
    assertOwnGuide($page, 'parents-list-family');
    expect(array_column($family, 'title'))->toContain('Save for all children');
});

it('walks an admin through Parent logins, the buttons and the box', function () {
    $page = Livewire::actingAs($this->admin)->test(ParentLogins::class)->assertOk();

    // The buttons show once somebody is ticked, the note after an action.
    assertGuide($page, 'guide', 'parent-logins', absent: ['bulk-bar', 'result']);

    $father = $this->tushar->fresh()->family->father;
    $page->set('selected', [$father->id]);
    assertGuide($page, 'guide', 'parent-logins', absent: ['result']);

    $page->call('ask', 'on');
    assertGuide($page, 'confirmGuide', 'parent-logins-confirm');
    assertOwnGuide($page, 'parent-logins-confirm');
});

// ------------------------------------------------------------ Homework

it('walks staff through Homework, its panels and the box', function () {
    $homework = app(HomeworkService::class)->save($this->admin, [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Chapter 4, exercise 2',
    ]);

    $page = Livewire::actingAs($this->admin)->test(HomeworkList::class)->assertOk();
    expect(array_column(assertGuide($page, 'guide', 'homework-list'), 'title'))->toContain('Set new homework');

    $page->call('compose');
    $new = assertGuide($page, 'formGuide', 'homework-list-form');
    assertOwnGuide($page, 'homework-list-form');
    expect(array_column($new, 'title'))->not->toContain('Remove homework');
    $page->call('closePanel');

    $page->call('edit', $homework->id);
    expect(array_column(assertGuide($page, 'formGuide', 'homework-list-form'), 'title'))->toContain('Remove homework');
    $page->call('closePanel');

    // No file or link on this one: its Material section is not drawn.
    $page->call('view', $homework->id);
    assertGuide($page, 'viewGuide', 'homework-list-view', absent: ['hw-view-material']);
    assertOwnGuide($page, 'homework-list-view');
    $page->call('closePanel');

    $page->call('confirmRemove', $homework->id);
    assertGuide($page, 'removeGuide', 'homework-list-remove');
    assertOwnGuide($page, 'homework-list-remove');
});

it('walks a parent through their own homework and its panel', function () {
    $homework = app(HomeworkService::class)->save($this->admin, [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Chapter 4, exercise 2',
        'link_url' => 'https://example.test/worksheet',
    ]);

    // The father, with a login: two children, so the child buttons show.
    $parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => Role::where('code', 'parent')->value('id')]);
    $this->tushar->fresh()->family->father->update(['user_id' => $parent->id]);
    app(TeachingScope::class)->forget();

    $page = Livewire::actingAs($parent)->test(HomeworkList::class)->assertOk();
    $mine = assertGuide($page, 'guide', 'homework-list');
    expect(array_column($mine, 'title'))->toContain('Tell the teacher it is done')
        ->not->toContain('Set new homework')
        ->and($page->html())->not->toContain('Assign homework');

    $page->call('view', $homework->id);
    assertGuide($page, 'viewGuide', 'homework-list-view');
});
