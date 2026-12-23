<?php

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\Validator;

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);

    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    $this->class = SchoolClass::create([
        'school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60,
    ]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->class->sections()->attach($this->section->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->user);
    $this->students = app(StudentService::class);
});

/** @return array<string, mixed> */
function admissionNoStudent(array $overrides = []): array
{
    return array_merge([
        'admission_date' => now()->toDateString(),
        'admission_type_code' => 'NEW',
        'school_class_id' => test()->class->id,
        'section_id' => test()->section->id,
        'first_name' => 'Aarav',
        'last_name' => 'Sharma',
        'dob' => '2014-06-11',
        'gender' => 'M',
        'category_code' => 'GEN',
        'nationality' => 'IN',
        'father_name' => 'Rakesh Sharma',
        'father_mobile' => '9810012345',
        'mother_name' => 'Sunita Sharma',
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

function admissionNoRefusal(callable $call): DomainRefusal
{
    try {
        $call();
    } catch (DomainRefusal $refusal) {
        return $refusal;
    }

    throw new RuntimeException('Expected a DomainRefusal, nothing was refused.');
}

it('changes the admission number, trims it and says who changed it', function () {
    $student = $this->students->admit(admissionNoStudent());
    expect($student->admission_no)->toBe('SPH-00001');

    $other = User::factory()->create(['role_id' => $this->user->role_id]);
    $this->students->changeAdmissionNumber($student, '  2019/0142 ', $other->id);

    expect($student->fresh()->admission_no)->toBe('2019/0142')
        ->and($student->fresh()->updated_by)->toBe($other->id);
});

it('refuses a number another student has', function () {
    $first = $this->students->admit(admissionNoStudent());
    $second = $this->students->admit(admissionNoStudent(['first_name' => 'Diya']));

    $refusal = admissionNoRefusal(fn () => $this->students->changeAdmissionNumber($second, $first->admission_no));

    expect($refusal->field)->toBe('admission_no')
        ->and($refusal->getMessage())->toBe('Another student already has admission number SPH-00001.')
        ->and($second->fresh()->admission_no)->toBe('SPH-00002');
});

it('refuses the number of a removed student, and says the student was removed', function () {
    $removed = $this->students->admit(admissionNoStudent());
    $this->students->delete($removed);
    $student = $this->students->admit(admissionNoStudent(['first_name' => 'Diya']));

    $refusal = admissionNoRefusal(fn () => $this->students->changeAdmissionNumber($student, 'SPH-00001'));

    expect($refusal->field)->toBe('admission_no')
        ->and($refusal->getMessage())->toContain('belongs to a removed student');

    // The screen's rule says the same before the save is tried.
    $validator = Validator::make(['admission_no' => 'SPH-00001'], ['admission_no' => StudentRequest::admissionNoRules($student)]);
    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('admission_no'))->toContain('belongs to a removed student');
});

it('refuses a blank number and a number in a bad shape', function (string $number) {
    $student = $this->students->admit(admissionNoStudent());

    $refusal = admissionNoRefusal(fn () => $this->students->changeAdmissionNumber($student, $number));

    expect($refusal->field)->toBe('admission_no')
        ->and($student->fresh()->admission_no)->toBe('SPH-00001');
})->with(['', '   ', 'SPH 001', '-001', '001-', 'SPH--001', 'A#1', str_repeat('9', 31)]);

it('accepts every shape the school issues or an old register holds, and refuses a bad one by rule', function () {
    $student = $this->students->admit(admissionNoStudent());
    $passes = fn (string $number) => Validator::make(['admission_no' => $number], ['admission_no' => StudentRequest::admissionNoRules($student)], StudentRequest::admissionNoMessages())->passes();

    expect($passes('SPH-00009'))->toBeTrue()
        ->and($passes('00009'))->toBeTrue()
        ->and($passes('2026/0001'))->toBeTrue()
        ->and($passes('A-12/3'))->toBeTrue()
        // The student's own number always passes, as it is.
        ->and($passes('SPH-00001'))->toBeTrue()
        ->and($passes('SPH 9'))->toBeFalse()
        ->and($passes(''))->toBeFalse();

    $validator = Validator::make(['admission_no' => 'SPH 9'], ['admission_no' => StudentRequest::admissionNoRules($student)], StudentRequest::admissionNoMessages());
    $validator->fails();
    expect($validator->errors()->first('admission_no'))->toBe('Use letters, numbers, - and / only.');
});

it('writes nothing when the number is unchanged', function () {
    $student = $this->students->admit(admissionNoStudent(), $this->user->id);
    $before = $student->fresh()->updated_at;

    $this->travel(5)->minutes();
    $this->students->changeAdmissionNumber($student, 'SPH-00001', 999);

    expect($student->fresh()->updated_by)->toBe($this->user->id)
        ->and($student->fresh()->updated_at->equalTo($before))->toBeTrue();
});

it('changes the number through update() when the form sends one, and leaves it when it does not', function () {
    $student = $this->students->admit(admissionNoStudent());

    $this->students->update($student, admissionNoStudent(['first_name' => 'Aaru']));
    expect($student->fresh()->admission_no)->toBe('SPH-00001')
        ->and($student->fresh()->first_name)->toBe('Aaru');

    $this->students->update($student->fresh(), admissionNoStudent(['admission_no' => '']));
    expect($student->fresh()->admission_no)->toBe('SPH-00001');

    $this->students->update($student->fresh(), admissionNoStudent(['admission_no' => 'OLD-0007', 'last_name' => 'Verma']));
    expect($student->fresh()->admission_no)->toBe('OLD-0007')
        ->and($student->fresh()->last_name)->toBe('Verma');
});

it('refuses the whole Edit save when the new number is taken', function () {
    $this->students->admit(admissionNoStudent());
    $student = $this->students->admit(admissionNoStudent(['first_name' => 'Diya']));

    admissionNoRefusal(fn () => $this->students->update($student, admissionNoStudent(['first_name' => 'Changed', 'admission_no' => 'SPH-00001'])));

    expect($student->fresh()->first_name)->toBe('Diya')
        ->and($student->fresh()->admission_no)->toBe('SPH-00002');
});

it('carries the series on from a number changed to a higher one', function () {
    $student = $this->students->admit(admissionNoStudent());
    $this->students->changeAdmissionNumber($student, 'SPH-00500');

    expect($this->students->previewNextAdmissionNumber())->toBe('SPH-00501');

    $next = $this->students->admit(admissionNoStudent(['first_name' => 'Diya']));
    expect($next->admission_no)->toBe('SPH-00501');

    // A number outside the series does not move it.
    $this->students->changeAdmissionNumber($next, '2026/9999');
    expect($this->students->admit(admissionNoStudent(['first_name' => 'Ishaan']))->admission_no)->toBe('SPH-00501');
});

it('saves a full Edit from the record as loaded, with a new number, and changes nothing else', function () {
    $student = $this->students->admit(admissionNoStudent(['place_of_birth' => 'Delhi', 'allergies' => 'Peanuts']));
    $form = $this->students->formData($student->fresh());

    $saved = $this->students->update($student->fresh(), ['admission_no' => 'SPH-00077'] + $form, $this->user->id);

    expect($saved->admission_no)->toBe('SPH-00077')
        ->and($saved->place_of_birth)->toBe('Delhi')
        ->and($saved->allergies)->toBe('Peanuts')
        ->and($saved->currentEnrollment->section_id)->toBe($this->section->id)
        ->and($saved->father->mobile)->toBe('9810012345')
        ->and(collect($this->students->formData($saved->fresh()))->except('admission_no')->all())
        ->toEqual(collect($form)->except('admission_no')->all());
});
