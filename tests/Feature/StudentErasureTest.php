<?php

use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentErasureService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Students -> Erase forever: the admin deletes a student entered by mistake,
| one or ticked many, only when nothing else in the school points at them.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->admit = fn (array $o = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062',
        'mother_name' => 'Ranu Das', 'mother_mobile' => '9804349063',
        'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o), $this->admin->id);
});

it('erases one student and their enrolment, keeping a family that has another child', function () {
    $tushar = ($this->admit)();
    $tamal = ($this->admit)(['first_name' => 'Tamal', 'sibling_ids' => [$tushar->id]]);

    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('askErase', $tushar->id)
        ->assertSee('Erase this student forever?')
        ->call('erase')
        ->assertSet('erasing', null);

    expect(Student::withTrashed()->find($tushar->id))->toBeNull()
        ->and(Enrollment::where('student_id', $tushar->id)->exists())->toBeFalse()
        ->and(Family::find($tamal->family_id))->not->toBeNull()
        ->and(Guardian::where('family_id', $tamal->family_id)->count())->toBeGreaterThan(0);
});

it('takes the family and its parents with its last child', function () {
    $tushar = ($this->admit)();
    $family = $tushar->family_id;

    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('askErase', $tushar->id)
        ->call('erase');

    expect(Family::find($family))->toBeNull()
        ->and(Guardian::where('family_id', $family)->exists())->toBeFalse();
});

it('refuses a student something else points at, and names it in the dialog', function () {
    $tushar = ($this->admit)();
    $other = ($this->admit)(['first_name' => 'Rohit', 'father_mobile' => '9804349070']);

    DB::table('student_attendances')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => app(SchoolContext::class)->sessionId(),
        'student_id' => $tushar->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'date' => now()->toDateString(), 'status' => 'P', 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Both ticked: the dialog offers Rohit and keeps Tushar, saying why.
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->set('selected', [$tushar->id, $other->id])
        ->call('askErase')
        ->assertSee('Erase this student forever?')
        ->assertSee('Has attendance')
        ->assertSee('Attendance days')
        ->assertSee('Linked record')
        ->call('erase');

    expect(Student::find($tushar->id))->not->toBeNull()
        ->and(DB::table('student_attendances')->where('student_id', $tushar->id)->exists())->toBeTrue()
        ->and(Student::withTrashed()->find($other->id))->toBeNull();
});

it('ticks the whole list, every page of it', function () {
    $ids = collect(range(1, 3))->map(fn ($i) => ($this->admit)(['first_name' => "Kid{$i}", 'father_mobile' => "980434900{$i}"])->id);

    Livewire::actingAs($this->admin)->test(StudentList::class, ['perPage' => 2])
        ->call('togglePage', $ids->take(2)->all())
        ->assertSee('Select all 3 students')
        ->call('selectAllMatching')
        ->assertCount('selected', 3)
        ->call('askErase')
        ->assertSee('Erase 3 students forever?')
        ->call('erase');

    expect(Student::withTrashed()->whereKey($ids)->count())->toBe(0);
});

it('is the admin’s alone: the principal is offered no erasing and cannot erase', function () {
    $tushar = ($this->admit)();
    $principal = User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]);
    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    Livewire::actingAs($admin)->test(StudentList::class)
        ->assertSee('Select every student on this page');

    // The principal still ticks rows - to mark them LWTC (students.lwtc) -
    // but nothing on the list erases.
    Livewire::actingAs($principal)->test(StudentList::class)
        ->assertDontSee('Erase forever')
        ->set('selected', [$tushar->id])
        ->assertDontSee('Erase selected forever')
        ->call('askErase', $tushar->id)
        ->assertSet('erasing', null)
        ->set('erasing', $tushar->id)
        // Refused by #[Can]: the method never runs, a toast says why.
        ->call('erase');

    expect(Student::find($tushar->id))->not->toBeNull();
});

it('lists every table that holds a student, with how many rows each has', function () {
    $tushar = ($this->admit)();
    $sessionId = app(SchoolContext::class)->sessionId();

    foreach (['2026-07-01', '2026-07-02'] as $day) {
        DB::table('student_attendances')->insert([
            'school_id' => $this->school->id, 'academic_session_id' => $sessionId,
            'student_id' => $tushar->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
            'date' => $day, 'status' => 'P', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $rows = app(StudentErasureService::class)->holdings([$tushar->id])[$tushar->id];

    expect($rows)->toContain(['label' => 'attendance', 'name' => 'Attendance days', 'table' => 'student_attendances', 'count' => 2])
        ->and(app(StudentErasureService::class)->blockers([$tushar->id])[$tushar->id])->toContain('attendance');
});

it('lets the super admin erase a held student with every linked record, after ticking the box', function () {
    $tushar = ($this->admit)();
    $sessionId = app(SchoolContext::class)->sessionId();

    DB::table('student_attendances')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => $sessionId,
        'student_id' => $tushar->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'date' => '2026-07-01', 'status' => 'P', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('character_certificates')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => $sessionId, 'student_id' => $tushar->id,
        'serial' => 1, 'number' => 'CC-1', 'issue_date' => '2026-07-02', 'data' => '{}',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $family = $tushar->family_id;

    $page = Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('askErase', $tushar->id)
        ->assertSee('Nothing can be erased')
        ->assertSee('Erase with linked records')
        // Not without the tick.
        ->call('eraseWithLinks');
    expect(Student::find($tushar->id))->not->toBeNull();

    $page->set('eraseLinksConfirmed', true)->call('eraseWithLinks')->assertSet('erasing', null);

    expect(Student::withTrashed()->find($tushar->id))->toBeNull()
        ->and(DB::table('student_attendances')->where('student_id', $tushar->id)->exists())->toBeFalse()
        ->and(DB::table('character_certificates')->where('student_id', $tushar->id)->exists())->toBeFalse()
        ->and(DB::table('enrollments')->where('student_id', $tushar->id)->exists())->toBeFalse()
        ->and(Family::find($family))->toBeNull();
});

it('offers erasing with linked records to the super admin only', function () {
    $tushar = ($this->admit)();
    DB::table('student_attendances')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => app(SchoolContext::class)->sessionId(),
        'student_id' => $tushar->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'date' => '2026-07-01', 'status' => 'P', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    Livewire::actingAs($admin)->test(StudentList::class)
        ->call('askErase', $tushar->id)
        ->assertSee('Nothing can be erased')
        ->assertDontSee('Erase with linked records')
        ->set('eraseLinksConfirmed', true)
        ->call('eraseWithLinks')
        ->assertForbidden();

    expect(Student::find($tushar->id))->not->toBeNull();
});
