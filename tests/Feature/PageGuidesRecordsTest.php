<?php

use App\Livewire\IdCards\StudentCards;
use App\Livewire\Settings\ClassMaster;
use App\Livewire\Settings\SectionMaster;
use App\Livewire\Settings\SubjectMaster;
use App\Livewire\Students\CharacterCertificates;
use App\Livewire\Students\TransferCertificates;
use App\Models\AcademicSession;
use App\Models\CharacterCertificate;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\PermissionService;
use App\Services\StudentService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| "Show me how" on Student ID cards, Transfer certificates, Character
| certificates, Classes, Sections and Subjects - the page's walk-through and
| one for every side panel, form and confirm box the page opens. Each guide is
| there, its "Show me how" is shown, and every balloon points at a thing that
| is really on the screen (x-guide skips one that is not, so a typo in a
| target would silently drop a step).
|
| Targets that are conditional on purpose, and so may be missing:
| - student-id-cards: card-missing (a class with a student without a photo is
|   picked - tested below), card-print (there is a card to print).
| - transfer-certificates: tc-match (a search found students), tc-row-actions
|   (the register has a row); draft panel: tc-d-dues (fees are due); issued
|   panel: tc-v-cancelled (it is cancelled), tc-v-print / tc-v-cancel (it is
|   issued, not cancelled); issue box: tc-i-dues (fees are due).
| - character-certificates: cc-match (a class is picked), cc-row-actions
|   likewise; issued panel: cc-v-cancelled.
| - subjects: subject-tools / subject-result / subject-classes / subject-actions
|   (a subject exists - the setup has one); form: sbf-pass (the subject is
|   marked and decides pass or fail).
| Steps with no target are about the whole box, mostly in confirm boxes whose
| buttons belong to x-confirm.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-01 10:00'));
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'city' => 'Kolkata']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $structure = app(AcademicStructureService::class);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $structure->assignSection($this->six, $this->a);
    $this->english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'pass_percent' => 33]);
    $structure->assignSubject($this->six, $this->english);

    // No photograph, so she is on the "no photograph" list of the ID cards.
    $this->bela = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Bela', 'last_name' => 'Rao']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => app(SchoolContext::class)->sessionId(), 'student_id' => $this->bela->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'roll_no' => 1, 'status' => 'ACTIVE',
    ]);

    // A whole record, for a TC and a character certificate.
    $this->riya = app(StudentService::class)->admit([
        'admission_date' => '2019-04-12', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Riya', 'last_name' => 'Sharma', 'dob' => '2012-06-26', 'gender' => 'F',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Mohan Sharma', 'father_mobile' => '9804349062', 'mother_name' => 'Geeta Sharma',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Mohan Sharma', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $this->admin->id);
});

/**
 * The guide `$id` is on the screen with its "Show me how", it has 3 to 10
 * steps, and every target not named in `$conditional` is in the HTML.
 *
 * @param  list<array{target?: string, title: string, body: string}>  $steps
 * @param  list<string>  $conditional
 */
function assertRecordsGuide(Testable $page, string $id, array $steps, array $conditional = []): void
{
    $html = $page->html();

    expect($html)->toContain('guide:'.$id)
        ->and($html)->toContain('Show me how')
        ->and(count($steps))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(10);

    foreach ($steps as $step) {
        expect($step['title'] ?? '')->not->toBe('')
            ->and($step['body'] ?? '')->not->toBe('');

        if (! isset($step['target'])) {
            continue;
        }

        expect($step['target'])->toMatch('/^\[data-guide="[a-z-]+"\]$/');
        $name = (string) preg_replace('/^\[data-guide="([a-z-]+)"\]$/', '$1', $step['target']);

        if (! in_array($name, $conditional, true)) {
            expect($html)->toContain('data-guide="'.$name.'"');
        }
    }
}

/** @return array<string, list<array{target?: string, title: string, body: string}>> */
function guidesOf(Testable $page): array
{
    return $page->viewData('guides');
}

it('walks through Student ID cards and its design panel', function () {
    $page = Livewire::test(StudentCards::class);
    assertRecordsGuide($page, 'student-id-cards', $page->viewData('guide'), ['card-missing', 'card-print']);

    // A class picked, with a student who has no photograph.
    $page->set('classId', $this->six->id);
    expect($page->html())->toContain('data-guide="card-missing"');

    // The design panel opened: its own guide, answering only its own button.
    $page->set('designOpen', true);
    assertRecordsGuide($page, 'student-id-cards-design', $page->viewData('designGuide'));
    expect($page->html())->toContain('show-me-how-student-id-cards-design');
});

it('walks through Transfer certificates: the page, the draft, the issue box, the issued TC and cancelling', function () {
    $page = Livewire::test(TransferCertificates::class)->set('find', 'Riya');
    assertRecordsGuide($page, 'transfer-certificates', guidesOf($page)['page'], ['tc-row-actions']);
    expect($page->html())->toContain('data-guide="tc-match"');

    $page->call('prepare', $this->riya->id);
    expect($page->get('tcId'))->not->toBeNull();
    assertRecordsGuide($page, 'transfer-certificates-draft', guidesOf($page)['draft'], ['tc-d-dues']);
    expect($page->html())->toContain('data-guide="tc-row-actions"');

    $page->set('confirmingDiscard', true);
    assertRecordsGuide($page, 'transfer-certificates-discard', guidesOf($page)['discard']);
    $page->set('confirmingDiscard', false);

    $page->call('save')->call('confirmIssue')->assertSet('confirmingIssue', true);
    assertRecordsGuide($page, 'transfer-certificates-issue', guidesOf($page)['issue'], ['tc-i-dues']);

    $page->call('issue')->assertHasNoErrors();
    expect(TransferCertificate::sole()->status)->toBe('ISSUED');
    assertRecordsGuide($page, 'transfer-certificates-issued', guidesOf($page)['issued'], ['tc-v-cancelled']);
    expect($page->html())->toContain('data-guide="tc-v-print"')->toContain('data-guide="tc-v-cancel"');

    $page->call('confirmCancel', TransferCertificate::sole()->id);
    assertRecordsGuide($page, 'transfer-certificates-cancel', guidesOf($page)['cancel']);
});

it('walks through Character certificates: the page, a new one, the issue box, an issued one, editing and cancelling', function () {
    $page = Livewire::test(CharacterCertificates::class)->set('findClass', $this->six->id);
    assertRecordsGuide($page, 'character-certificates', guidesOf($page)['page'], ['cc-row-actions']);
    expect($page->html())->toContain('data-guide="cc-match"');

    $page->call('start', $this->riya->id)->set('conduct', 'EXCELLENT');
    assertRecordsGuide($page, 'character-certificates-new', guidesOf($page)['new']);

    $page->call('confirmIssue')->assertSet('confirmingIssue', true);
    assertRecordsGuide($page, 'character-certificates-confirm', guidesOf($page)['confirm']);

    $page->call('issue');
    $issued = CharacterCertificate::sole();
    assertRecordsGuide($page, 'character-certificates-issued', guidesOf($page)['issued'], ['cc-v-cancelled']);
    expect($page->html())->toContain('data-guide="cc-v-print"')->toContain('data-guide="cc-v-cancel"');

    expect($page->html())->toContain('data-guide="cc-v-edit"');

    $page->call('startEdit');
    assertRecordsGuide($page, 'character-certificates-edit', guidesOf($page)['edit']);

    $page->call('confirmEdit')->assertSet('confirmingEdit', true);
    assertRecordsGuide($page, 'character-certificates-confirm-edit', guidesOf($page)['confirm-edit']);

    $page->call('cancelEdit');
    $page->call('confirmCancel', $issued->id);
    assertRecordsGuide($page, 'character-certificates-cancel', guidesOf($page)['cancel']);
});

it('walks through Classes, its form and the remove box', function () {
    $page = Livewire::test(ClassMaster::class);
    assertRecordsGuide($page, 'classes', guidesOf($page)['page']);

    $page->call('startAddingClass');
    assertRecordsGuide($page, 'classes-form', guidesOf($page)['form']);

    $page->call('resetClassForm')->set('confirmingClass', $this->six->id);
    assertRecordsGuide($page, 'classes-delete', guidesOf($page)['delete']);
});

it('walks through Sections, its form and the remove box', function () {
    $page = Livewire::test(SectionMaster::class);
    assertRecordsGuide($page, 'sections', guidesOf($page)['page']);

    $page->call('startAdding');
    assertRecordsGuide($page, 'sections-form', guidesOf($page)['form']);

    $page->call('resetForm')->set('confirmingDelete', $this->a->id);
    assertRecordsGuide($page, 'sections-delete', guidesOf($page)['delete']);
});

it('walks through Subjects, its form, the classes panel and the remove box', function () {
    $page = Livewire::test(SubjectMaster::class);
    assertRecordsGuide($page, 'subjects', guidesOf($page)['page']);

    $page->call('startAdding');
    assertRecordsGuide($page, 'subjects-form', guidesOf($page)['form'], ['sbf-pass']);

    $page->call('resetForm')->call('select', $this->english->id);
    assertRecordsGuide($page, 'subjects-classes', guidesOf($page)['classes']);

    $page->call('closeClasses')->set('confirmingDelete', $this->english->id);
    assertRecordsGuide($page, 'subjects-delete', guidesOf($page)['delete']);
});

it('leaves the steps about buttons a View-only role does not have out of its guides', function () {
    // View on these pages, and not one Add, Edit or Delete.
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $pages = ['classes.manage', 'sections.manage', 'subjects.manage', 'students.tc', 'students.character', 'students.view', 'students.all'];
    $permissions->setMany($role, $pages, true);
    $permissions->setMany($role, collect($pages)->flatMap(fn ($p) => PageActions::forPages([$p]))->all(), false);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    $titles = fn (string $component, string $guide) => array_column(guidesOf(Livewire::actingAs($viewer)->test($component))[$guide], 'title');

    expect($titles(ClassMaster::class, 'page'))->not->toContain('Add a class')->not->toContain('Edit a class')->not->toContain('Delete a class')->toContain('Pick a class')
        ->and($titles(SectionMaster::class, 'page'))->not->toContain('Add a section')->not->toContain('Delete a section')
        ->and($titles(SubjectMaster::class, 'page'))->not->toContain('Add a subject')->not->toContain('Delete a subject')
        ->and($titles(SubjectMaster::class, 'classes'))->not->toContain('All or None')->toContain('The classes')
        ->and($titles(TransferCertificates::class, 'page'))->not->toContain('Make TC')->not->toContain('Cancel a TC')
        ->and($titles(TransferCertificates::class, 'draft'))->not->toContain('Issue TC')->not->toContain('Save draft')->not->toContain('Delete draft')
        ->and($titles(TransferCertificates::class, 'issued'))->not->toContain('Cancel TC')
        ->and($titles(CharacterCertificates::class, 'page'))->not->toContain('A whole class at once')->not->toContain('Change the words')
        ->and($titles(CharacterCertificates::class, 'issued'))->not->toContain('Cancel certificate');

    // ... and the admin's do.
    expect(array_column(guidesOf(Livewire::actingAs($this->admin)->test(ClassMaster::class))['page'], 'title'))->toContain('Add a class')->toContain('Delete a class')
        ->and(array_column(guidesOf(Livewire::actingAs($this->admin)->test(TransferCertificates::class))['draft'], 'title'))->toContain('Issue TC');
});

it('names every page guide after its page', function () {
    foreach ([
        'student-id-cards' => StudentCards::class,
        'transfer-certificates' => TransferCertificates::class,
        'character-certificates' => CharacterCertificates::class,
        'classes' => ClassMaster::class,
        'sections' => SectionMaster::class,
        'subjects' => SubjectMaster::class,
    ] as $id => $component) {
        expect(Livewire::test($component)->html())->toContain('guide:'.$id);
    }
});
