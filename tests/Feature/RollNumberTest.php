<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\RollNumberService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use Livewire\Livewire;

/*
| Students -> Redo roll numbers: one section, 1..n by first name then surname,
| closing the gap a TC leaves mid-session.
*/

beforeEach(function () {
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
    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $n = 0;
    $this->admit = function (string $first, string $last, int $roll, ?int $section = null) use (&$n) {
        $n++;
        $student = app(StudentService::class)->admit([
            'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
            'school_class_id' => $this->six->id, 'section_id' => $section ?? $this->a->id, 'roll_no' => (string) $roll,
            'first_name' => $first, 'last_name' => $last, 'dob' => '2016-06-11', 'gender' => 'M',
            'category_code' => 'GEN', 'nationality' => 'IN',
            'father_name' => 'Father '.$last, 'father_mobile' => '98043490'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'mother_name' => 'Mother '.$last, 'mother_mobile' => '97043490'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
            'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
            'emergency_name' => 'Father '.$last, 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '98043490'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'status' => 'ACTIVE',
        ], $this->admin->id);

        return $student;
    };

    $this->roll = fn ($student) => Enrollment::where('student_id', $student->id)->value('roll_no');
});

it('numbers a section by first name, then surname, closing the gap a TC leaves', function () {
    $das = ($this->admit)('Tanmay', 'Das', 1);
    $left = ($this->admit)('Arjun', 'Sen', 2);
    $bose = ($this->admit)('Tanmay', 'Bose', 3);
    $amit = ($this->admit)('amit', 'Roy', 4);
    $otherSection = ($this->admit)('Aaron', 'Paul', 7, $this->b->id);

    // Arjun takes a TC mid-session.
    Enrollment::where('student_id', $left->id)->update(['status' => 'LEFT']);

    expect(app(RollNumberService::class)->renumber($this->six->id, $this->a->id))->toBe(3)
        // Case does not decide the order: "amit" before "Tanmay".
        ->and(($this->roll)($amit))->toBe('1')
        ->and(($this->roll)($bose))->toBe('2')
        ->and(($this->roll)($das))->toBe('3')
        // Whoever left keeps the number on their TC; another section is untouched.
        ->and(($this->roll)($left))->toBe('2')
        ->and(($this->roll)($otherSection))->toBe('7');
});

it('renumbers from the Students page, after showing the new order', function () {
    $das = ($this->admit)('Tanmay', 'Das', 1);
    $bose = ($this->admit)('Tanmay', 'Bose', 2);

    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->assertDontSee('Redo roll numbers')
        ->set('class', $this->six->id)
        // A class with sections: one must be picked, each counts from 1.
        ->assertDontSee('Redo roll numbers')
        ->set('section', $this->a->id)
        ->assertSee('Redo roll numbers')
        ->call('confirmRenumber')
        ->assertSet('renumbering', true)
        ->assertSeeInOrder(['Tanmay Bose', 'Tanmay Das'])
        ->call('renumber')
        ->assertSet('renumbering', false)
        ->assertDispatched('toast');

    expect(($this->roll)($bose))->toBe('1')->and(($this->roll)($das))->toBe('2');
});

it('leaves a closed session alone', function () {
    $das = ($this->admit)('Tanmay', 'Das', 5);
    $this->session->forceFill(['is_locked' => true])->save();
    app(SchoolContext::class)->forget();

    expect(fn () => app(RollNumberService::class)->renumber($this->six->id, $this->a->id))
        ->toThrow(DomainRefusal::class);
    expect(($this->roll)($das))->toBe('5');
});

it('is not offered to someone who may not edit students', function () {
    ($this->admit)('Tanmay', 'Das', 5);
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    Livewire::actingAs($teacher)
        ->test(StudentList::class)
        ->set('class', $this->six->id)
        ->set('section', $this->a->id)
        ->assertDontSee('Redo roll numbers')
        // #[Can] refuses with a toast; nothing is written.
        ->call('renumber')
        ->assertDispatched('toast');

    expect(Enrollment::value('roll_no'))->toBe('5');
});
