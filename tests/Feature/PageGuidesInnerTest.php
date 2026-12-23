<?php

use App\Livewire\Parents\LoginAccess as ParentLoginAccess;
use App\Livewire\Staff\LoginAccess as StaffLoginAccess;
use App\Livewire\StudentForm;
use App\Livewire\StudentImports;
use App\Livewire\Students\MissingData;
use App\Livewire\Timetable\RoutineGenerator;
use App\Livewire\Timetable\TeacherLoads;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\StudentService;
use App\Services\TimetableGenerator;
use App\Services\TimetableService;
use App\Services\TimetableSetupService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\SchoolSeeder;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The "Show me how" walk-throughs on the inner pages of the Students and
| Timetable menus - Admission form / Edit student (one guide per step),
| Import students, Missing data, Character certificate design, Parent and
| Staff Login access (one guide per tab, and for "no login yet"), Make
| the timetable (before a run, running, with a draft) and Teacher load - and
| the guides inside their drawers and dialogs, which answer only their own
| "Show me how" (`only`).
|
| Every balloon must point at something that is really on the page. Targets
| that are conditional on purpose (the guide skips a missing one):
|   - student-form-*: save (header) - always drawn, hidden below lg on a
|     new admission; save-first only on a new admission's Documents step;
|     upload / upload-button / attached only on Edit's Documents step
|   - students-missing-data: missing-table and sort while somebody is
|     missing the detail, nothing-missing while nobody is; export with
|     students.export
|   - parent-login-* / staff-login-*: handover just after a login is given,
|     unblock on a blocked login, block unless blocked / own / super admin,
|     back-to-role once a page is changed for the person, sign-in-list and
|     sign-out-everywhere while they are signed in somewhere, children
|     (parents only)
|   - timetable-generate*: tt-generate, tt-generate-again, tt-runs-from,
|     tt-publish, tt-discard with timetable.setup:edit; tt-see-routine with
|     timetable.view; tt-versions once a timetable exists; tt-unplaced when
|     a period could not fit
|   - timetable-teachers-teacher: tl-save with timetable.teachers:edit
| Each is shown here in the state that draws it, or asserted absent.
*/

beforeEach(function () {
    Storage::fake('local');
    Storage::fake(config('uploads.disk', 'local'));
});

/** A school with Class VI A and two children of one family, for the Students pages. */
function innerGuideSchool(): void
{
    test()->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH', 'city' => 'Kolkata']);
    AcademicSession::create([
        'school_id' => test()->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    test()->six = SchoolClass::create(['school_id' => test()->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    test()->a = Section::create(['school_id' => test()->school->id, 'name' => 'A']);
    test()->six->sections()->attach(test()->a->id, ['school_id' => test()->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();
    app(RoleAbilities::class)->forget();

    test()->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $admit = fn (array $o) => app(StudentService::class)->admit(array_merge([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => test()->six->id, 'section_id' => test()->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_email' => 'subodh@family.test',
        'mother_name' => 'Ranu Das', 'mother_mobile' => '9804349063',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o), test()->admin->id);

    test()->tushar = $admit([]);
    test()->tamal = $admit(['first_name' => 'Tamal', 'sibling_ids' => [test()->tushar->id]]);
    test()->family = test()->tushar->fresh()->family;

    app(TeachingScope::class)->forget();
}

/** A small school that can build a routine: one bell, Class VI A, one teacher. */
function innerGuideTimetable(): void
{
    test()->seed(SchoolSeeder::class);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $setup = app(TimetableSetupService::class);
    $structure = app(AcademicStructureService::class);

    $setup->saveSchedule([
        'name' => 'Main school',
        'days' => [1 => 4, 2 => 4, 3 => 4, 4 => 4, 5 => 4],
        'slots' => [
            ['kind' => 'PERIOD', 'starts_at' => '08:00', 'ends_at' => '08:40'],
            ['kind' => 'PERIOD', 'starts_at' => '08:40', 'ends_at' => '09:20'],
            ['kind' => 'BREAK', 'label' => 'Break', 'starts_at' => '09:20', 'ends_at' => '09:40'],
            ['kind' => 'PERIOD', 'starts_at' => '09:40', 'ends_at' => '10:20'],
            ['kind' => 'PERIOD', 'starts_at' => '10:20', 'ends_at' => '11:00'],
        ],
    ]);

    $class = SchoolClass::create(['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = Section::create(['name' => 'A']);
    $structure->assignSection($class, $a);
    $maths = $structure->saveSubject(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);
    $structure->assignSubject($class, $maths);
    $setup->setLoad($class, $maths, ['periods_per_week' => 6, 'max_per_day' => 2]);
    $setup->setHomeRoom($class, $a, $setup->saveRoom(['name' => 'Room 1']));

    test()->anita = Staff::factory()->create(['first_name' => 'Anita', 'status' => 'ACTIVE', 'is_teaching' => true]);
    $setup->setSubjectTeacher($class, $a, $maths, test()->anita);
    $setup->setLimits(test()->anita, ['max_per_day' => 6, 'max_per_week' => 30, 'max_in_a_row' => 4]);

    test()->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
}

/**
 * A guide is drawn under its id, has 3 to 10 balloons with words, and every
 * balloon's target is in the HTML - or, for one named in $absent, is not.
 *
 * @param  list<array{target?: string, title: string, body: string}>  $guide
 * @param  list<string>  $absent  targets this state deliberately does not draw
 * @return list<string> the balloon titles, in order
 */
function innerGuideCheck(string $html, string $id, array $guide, array $absent = []): array
{
    expect($guide)->toBeArray()
        ->and(count($guide))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(10)
        ->and($html)->toContain('wire:key="guide-'.$id.'"');

    // The first balloon is about the screen, or about something always there.
    if (isset($guide[0]['target'])) {
        expect($guide[0]['target'])->not->toBeIn(array_map(fn ($t) => '[data-guide="'.$t.'"]', $absent));
    }

    foreach ($guide as $step) {
        expect($step['title'])->not->toBe('')->and($step['body'])->not->toBe('');

        if (! isset($step['target'])) {
            continue;
        }

        preg_match('/^\[data-guide="([a-z0-9-]+)"\]$/', $step['target'], $m);
        expect($m)->not->toBeEmpty();

        in_array($m[1], $absent, true)
            ? expect($html)->not->toContain('data-guide="'.$m[1].'"')
            : expect($html)->toContain('data-guide="'.$m[1].'"');
    }

    return array_column($guide, 'title');
}

/** The page's own guide: "Show me how" in the header starts it. */
function innerPageGuide(Testable $page, string $id, array $absent = []): array
{
    $html = $page->html();

    expect($html)->toContain('dusk="show-me-how"')
        ->and($html)->toContain("\$dispatch('guide-start')");

    return innerGuideCheck($html, $id, $page->viewData('guide'), $absent);
}

/**
 * A drawer's or a dialog's guide: its own "Show me how" names it, and it
 * answers only that - never the page's plain guide-start.
 */
function innerOnlyGuide(string $html, string $id, array $guide, array $absent = []): array
{
    // Alpine attributes on <x-button> are printed as they are, not escaped.
    expect($html)->toContain("\$dispatch('guide-start', { id: '{$id}' })")
        ->and(preg_match('/'.preg_quote($id, '/').'\S* : false\) (&|&amp;){2} start\(\)/', $html))->toBe(1);

    return innerGuideCheck($html, $id, $guide, $absent);
}

// ------------------------------------------------------- admission form

it('walks a new admission through every step of the form', function () {
    innerGuideSchool();
    $form = Livewire::actingAs($this->admin)->test(StudentForm::class)->assertOk();

    expect(innerPageGuide($form, 'student-form-admission'))->toBe([
        'Seven short steps', 'Admission number', 'Date, type and class', 'Board numbers', 'Continue', 'Admit student', 'Cancel',
    ]);

    foreach ([2 => 'student', 3 => 'parents', 4 => 'address', 5 => 'previous', 6 => 'health'] as $step => $key) {
        $form->set('step', $step);
        $titles = innerPageGuide($form, 'student-form-'.$key);
        expect($titles)->toContain('Back')->toContain('Continue')->not->toContain('Save changes');
    }

    $form->set('step', 7);
    expect(innerPageGuide($form, 'student-form-documents', absent: ['upload', 'upload-button', 'attached']))
        ->toBe(['Save first', 'Admit student', 'Back']);
});

it('walks Edit student through the steps, and says the number can be corrected', function () {
    innerGuideSchool();
    $form = Livewire::actingAs($this->admin)->test(StudentForm::class, ['student' => $this->tushar])->assertOk();

    $titles = innerPageGuide($form, 'student-form-admission');
    expect($titles)->toContain('Edit a student')->toContain('Correct the admission number')->toContain('Save changes')
        ->not->toContain('Admit student');

    $form->set('step', 3);
    expect(innerPageGuide($form, 'student-form-parents'))->toContain('Find and Link')->toContain('Save changes');

    $form->set('step', 7);
    expect(innerPageGuide($form, 'student-form-documents', absent: ['save-first']))
        ->toBe(['Upload a document', 'Upload document', 'Attached documents', 'Back', 'Save changes']);
});

// ------------------------------------------------------ import students

it('walks Import students through the sheet, the upload and the not-imported rows', function () {
    innerGuideSchool();
    $page = Livewire::actingAs($this->admin)->test(StudentImports::class)->assertOk();

    expect(innerPageGuide($page, 'students-import'))->toBe([
        'How it works', 'Download an empty sheet', 'Upload a sheet', 'What happens next', 'Rows not imported', 'Back to students',
    ]);
});

// --------------------------------------------------------- missing data

it('walks Missing data through picking, filling and exporting', function () {
    innerGuideSchool();
    // Nobody above has a blood group, so both children are on the list.
    $page = Livewire::actingAs($this->admin)->test(MissingData::class, ['field' => 'blood_group'])->assertOk();

    expect(innerPageGuide($page, 'students-missing-data', absent: ['nothing-missing']))
        ->toContain('Fill it in')->toContain('Export to Excel');

    // Nobody by that name: the list gives way to "Nothing missing".
    $page->set('search', 'nobody-at-all');
    innerPageGuide($page, 'students-missing-data', absent: ['missing-table', 'sort']);
});

// ------------------------------------------------- parent login access

it('walks Parent login access with no login, then each tab, then the remove dialog', function () {
    innerGuideSchool();
    $father = $this->family->father;

    $page = Livewire::actingAs($this->admin)->test(ParentLoginAccess::class, ['family' => $this->family])
        ->call('pickParent', $father->id)
        ->assertOk();

    $none = innerPageGuide($page, 'parent-login-none');
    expect($none)->toBe(['Pick a parent', 'Their children', 'Email', 'First password', 'Suggest', 'Give login'])
        ->and($page->viewData('guide')[3]['body'])->toContain('Password@123');

    $page->set('form.password', 'school-gate-26')->call('create')->assertHasNoErrors();

    expect(innerPageGuide($page, 'parent-login-sign-in', absent: ['unblock']))
        ->toBe(['Tabs', 'Give these to them', 'Unblock', 'Sign-in details', 'Where they can sign in from', 'Reset password', 'Block login', 'Remove login']);

    $page->call('show', 'pages');
    expect(innerPageGuide($page, 'parent-login-pages', absent: ['back-to-role']))->toContain('Only their children');

    $page->call('show', 'sessions');
    innerPageGuide($page, 'parent-login-sessions', absent: ['sign-in-list', 'sign-out-everywhere']);

    // The remove-login dialog: its own guide, started only by its own button.
    $page->call('show', 'sign-in')->set('confirmingRevoke', true);
    expect(innerOnlyGuide($page->html(), 'parent-login-remove', $page->viewData('removeGuide')))
        ->toBe(['Remove the login?', 'Remove login', 'Cancel']);
});

it('walks Staff login access with no login, then with one', function () {
    innerGuideSchool();
    $jyoti = Staff::factory()->create(['first_name' => 'Jyoti', 'last_name' => 'Verma', 'email' => 'jyoti@school.test', 'user_id' => null]);

    $page = Livewire::actingAs($this->admin)->test(StaffLoginAccess::class, ['staff' => $jyoti])->assertOk();

    expect(innerPageGuide($page, 'staff-login-none'))->toBe(['Whose login', 'Email', 'Role', 'Password', 'Suggest', 'Give login']);

    $page->set('form.password', 'chalk-and-duster')->call('create')->assertHasNoErrors();
    innerPageGuide($page, 'staff-login-sign-in', absent: ['unblock']);

    $page->call('show', 'pages');
    expect(innerPageGuide($page, 'staff-login-pages', absent: ['back-to-role']))->not->toContain('Only their children');

    $page->call('show', 'sign-in')->set('confirmingRevoke', true);
    innerOnlyGuide($page->html(), 'staff-login-remove', $page->viewData('removeGuide'));
});

it('leaves Block and Remove out of the guide on your own login, as the page does', function () {
    innerGuideSchool();
    $me = Staff::factory()->create(['first_name' => 'Asha', 'user_id' => $this->admin->id]);

    $page = Livewire::actingAs($this->admin)->test(StaffLoginAccess::class, ['staff' => $me])->assertOk()
        ->assertDontSee('Remove login');

    expect(innerPageGuide($page, 'staff-login-sign-in', absent: ['handover', 'unblock']))
        ->not->toContain('Block login')->not->toContain('Remove login');
});

// ---------------------------------------------- generate the timetable

it('walks Make the timetable before a run, while it runs, and with a new one', function () {
    innerGuideTimetable();

    $page = Livewire::actingAs($this->admin)->test(RoutineGenerator::class)->assertOk();
    expect(innerPageGuide($page, 'timetable-generate', absent: ['tt-versions']))
        ->toBe(['Three steps', 'Ready or not', 'Make the timetable', 'All timetables', 'Timetable setup']);

    $page->call('start')->assertSet('running', true);
    innerPageGuide($page, 'timetable-generate-running');

    $guard = 0;
    while ($page->get('running') && $guard++ < 20) {
        $page->call('tick');
    }

    // Six periods of Maths fit in a week of twenty: nothing left over.
    expect(innerPageGuide($page->assertSet('running', false), 'timetable-generate-draft', absent: ['tt-unplaced']))
        ->toContain('Start using it')->toContain('Delete');

    // "Delete this new timetable?": its own guide, started only by its own button.
    $page->set('confirmingDiscard', true);
    expect(innerOnlyGuide($page->html(), 'timetable-generate-discard', $page->viewData('discardGuide')))
        ->toBe(['Delete this new timetable?', 'Delete', 'Cancel']);
});

it('shows All timetables on Make the timetable once one exists', function () {
    innerGuideTimetable();
    $first = app(TimetableGenerator::class)->generate('First');
    app(TimetableService::class)->publish($first, today(), $this->admin->id);

    innerPageGuide(Livewire::actingAs($this->admin)->test(RoutineGenerator::class)->assertOk(), 'timetable-generate');
});

// -------------------------------------------------------- teacher load

it('walks Teacher load, and one teacher in the drawer', function () {
    innerGuideTimetable();

    $page = Livewire::actingAs($this->admin)->test(TeacherLoads::class)->assertOk();
    expect(innerPageGuide($page, 'timetable-teachers'))
        ->toBe(['Load in numbers', 'Find', 'Show', 'Each teacher', 'Timetable setup'])
        ->and($page->html())->not->toContain('guide-timetable-teachers-teacher');

    $page->call('open', $this->anita->id);
    expect(innerOnlyGuide($page->html(), 'timetable-teachers-teacher', $page->viewData('teacherGuide')))
        ->toBe(['One teacher', 'Limits', 'Never free', 'Can teach', 'This session', 'Save', 'Close']);
});
