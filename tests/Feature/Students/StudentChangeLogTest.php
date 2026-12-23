<?php

use App\Livewire\Students\ChangeLog;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Family;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentChangeLogService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Students -> Student change log (owner, 2026-12-08): which student record
| changed, by whom, when and on which page - parents' changes shown against
| every child of the family.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->old = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false]);
    $this->session = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->seven->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['name' => 'Office Admin', 'role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->students = app(StudentService::class);
});

/** @return array<string, mixed> */
function changeLogStudent(array $overrides = []): array
{
    return array_merge([
        'admission_date' => '2026-04-01',
        'admission_type_code' => 'NEW',
        'school_class_id' => test()->six->id,
        'section_id' => test()->a->id,
        'roll_no' => '1',
        'first_name' => 'Aarav',
        'last_name' => 'Sharma',
        'dob' => '2014-06-11',
        'gender' => 'M',
        'category_code' => 'OBC',
        'nationality' => 'IN',
        'father_name' => 'Rakesh Sharma',
        'father_mobile' => '9810012345',
        'mother_name' => 'Sunita Sharma',
        'mother_mobile' => '9810054321',
        'permanent_address' => '14 Rajouri Garden',
        'permanent_city' => 'New Delhi',
        'permanent_district_id' => builtInDistrictId('DL', 'West Delhi'),
        'permanent_state_code' => 'DL',
        'permanent_pin' => '110027',
        'emergency_name' => 'Rakesh Sharma',
        'emergency_relationship' => 'FATHER',
        'emergency_mobile' => '9810012345',
        'status' => 'ACTIVE',
    ], $overrides);
}

it('is closed to somebody without the ability', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->actingAs($teacher)->get('/students/change-log')->assertForbidden();
    $this->actingAs($this->admin)->get('/students/change-log')->assertOk()->assertSee('Student change log');
});

it('shows an edit with the student, the field, and the old and new names of a lookup', function () {
    $student = $this->students->admit(changeLogStudent());
    $this->students->update($student->fresh(), changeLogStudent(['category_code' => 'SC', 'first_name' => 'Aaru']), $this->admin->id);

    $row = ActivityLog::where('subject_type', 'Student')->where('subject_id', $student->id)->where('action', 'updated')->latest('id')->first();

    expect($row)->not->toBeNull();

    $changes = collect(app(StudentChangeLogService::class)->changes($row))->keyBy('field');

    expect($changes['Category']['from'])->toBe('OBC')
        ->and($changes['Category']['to'])->toBe('SC')
        ->and($changes['First name']['from'])->toBe('Aarav')
        ->and($changes['First name']['to'])->toBe('Aaru')
        // Who saved it is noise on this page.
        ->and($changes->has('Updated by'))->toBeFalse();

    Livewire::test(ChangeLog::class)
        ->assertSee('Aaru Sharma')
        ->assertSee($student->admission_no)
        ->assertSee('Student details')
        ->assertSee('Office Admin')
        ->call('toggle', $row->id)
        ->assertSee('Old value')
        ->assertSee('OBC')
        ->assertSee('SC');
});

it('shows a parent mobile change against every child of the family', function () {
    $elder = $this->students->admit(changeLogStudent(['first_name' => 'Riya']));
    $younger = $this->students->admit(changeLogStudent(['first_name' => 'Kabir', 'school_class_id' => $this->seven->id]));
    $younger->forceFill(['family_id' => $elder->family_id])->saveQuietly();

    $this->students->updateFamily(Family::findOrFail($elder->family_id), ['father_name' => 'Rakesh Sharma', 'father_mobile' => '9999900000'], $this->admin->id);

    $row = ActivityLog::where('subject_type', 'Guardian')->where('action', 'updated')->latest('id')->first();
    $about = app(StudentChangeLogService::class)->studentsFor([$row], $this->session->id, $this->admin)[$row->id];

    expect($about->pluck('id')->all())->toEqualCanonicalizing([$elder->id, $younger->id]);

    Livewire::test(ChangeLog::class, ['record' => 'parents'])
        ->assertSee('Riya Sharma')
        ->assertSee('Kabir Sharma')
        ->assertSee('Father: Rakesh Sharma')
        ->assertSee('Mobile number');
});

it('logs a parent being removed, and still names the children', function () {
    $student = $this->students->admit(changeLogStudent(['first_name' => 'Riya']));

    $this->students->updateFamily(Family::findOrFail($student->family_id), ['mother_name' => ''], $this->admin->id);

    $row = ActivityLog::where('subject_type', 'Guardian')->where('action', 'deleted')->latest('id')->first();

    expect($row)->not->toBeNull()
        ->and($row->subject_label)->toBe('Mother: Sunita Sharma')
        ->and(data_get($row->changed_fields, 'family_id.from'))->toBe($student->family_id);

    $about = app(StudentChangeLogService::class)->studentsFor([$row], $this->session->id, $this->admin)[$row->id];
    expect($about->pluck('id')->all())->toBe([$student->id]);

    // The class filter still finds it through the family the removal kept.
    Livewire::test(ChangeLog::class, ['class' => $this->six->id, 'record' => 'parents'])
        ->assertSee('Removed')
        ->assertSee('Mother: Sunita Sharma');
});

it('narrows to one class and section', function () {
    $this->students->admit(changeLogStudent(['first_name' => 'Riya']));
    $this->students->admit(changeLogStudent(['first_name' => 'Kabir', 'school_class_id' => $this->seven->id]));

    Livewire::test(ChangeLog::class, ['class' => $this->seven->id, 'section' => $this->a->id])
        ->assertSee('Kabir Sharma')
        ->assertDontSee('Riya Sharma');

    // A new class always empties the section.
    Livewire::test(ChangeLog::class, ['class' => $this->seven->id, 'section' => $this->a->id])
        ->set('class', $this->six->id)
        ->assertSet('section', null)
        ->assertSee('Riya Sharma')
        ->assertDontSee('Kabir Sharma');
});

it('shows only the rows written in the session picked in the top bar', function () {
    $student = $this->students->admit(changeLogStudent(['first_name' => 'Riya']));

    ActivityLog::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->old->id,
        'user_id' => $this->admin->id, 'user_name' => 'Last Year Clerk', 'action' => 'updated',
        'subject_type' => 'Student', 'subject_id' => $student->id, 'subject_label' => 'Riya Sharma',
        'summary' => 'Changed student', 'changed_fields' => ['first_name' => ['from' => 'Ria', 'to' => 'Riya']],
        'created_at' => now(),
    ]);

    Livewire::test(ChangeLog::class)
        ->assertSee('Riya Sharma')
        ->assertDontSee('Last Year Clerk');
});

it('narrows to the person who made the change', function () {
    $student = $this->students->admit(changeLogStudent(['first_name' => 'Riya']));

    $clerk = User::factory()->create(['name' => 'Desk Clerk', 'role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($clerk);
    $this->students->quickUpdate($student->fresh(), ['last_name' => 'Verma'], $clerk->id);
    $this->actingAs($this->admin);

    // Both names are in the Done by list, so the rows themselves are read.
    $doneBy = fn (int $userId) => Livewire::test(ChangeLog::class, ['user' => $userId])
        ->viewData('rows')->getCollection()->pluck('user_name')->unique()->values()->all();

    expect($doneBy($clerk->id))->toBe(['Desk Clerk'])
        ->and($doneBy($this->admin->id))->toBe(['Office Admin']);
});

it('names the page a change came from', function () {
    $service = app(StudentChangeLogService::class);
    $row = fn (?string $page, ?string $method = null, string $action = 'updated') => new ActivityLog(['page' => $page, 'method' => $method, 'action' => $action, 'subject_type' => 'Student']);

    expect($service->screenLabel($row('Students · Bulk edit', 'save')))->toBe('Bulk edit')
        ->and($service->screenLabel($row('Student form', 'save')))->toBe('Edit student')
        ->and($service->screenLabel($row('Student form', 'save', 'created')))->toBe('Add student')
        ->and($service->screenLabel($row('Student list', 'saveQuickEdit')))->toBe('Students list – Quick edit')
        ->and($service->screenLabel($row('Parent list', 'save')))->toBe('Parents')
        ->and($service->screenLabel($row('Students · Incomplete data', 'save')))->toBe('Incomplete data')
        ->and($service->screenLabel($row('default.livewire.update', 'importNext')))->toBe('Import')
        ->and($service->screenLabel($row('console')))->toBe('System')
        ->and($service->screenLabel($row('Something new', 'go')))->toBe('Something new');
});

it('shows a document added to and removed from a student', function () {
    Storage::fake('local');
    $student = $this->students->admit(changeLogStudent(['first_name' => 'Riya']));

    $document = $this->students->attachDocument($student, 'BIRTH_CERTIFICATE', UploadedFile::fake()->image('bc.png', 400, 300));
    $this->students->removeDocument($document);

    $rows = ActivityLog::where('subject_type', 'StudentDocument')->where('subject_id', $document->id)->orderBy('id')->pluck('summary');

    expect($rows->all())->toBe(['Added document Birth certificate', 'Removed document Birth certificate']);

    Livewire::test(ChangeLog::class, ['record' => 'documents', 'class' => $this->six->id])
        ->assertSee('Riya Sharma')
        ->assertSee('Removed document Birth certificate');
});
