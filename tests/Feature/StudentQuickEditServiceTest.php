<?php

use App\Events\StudentRteChanged;
use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\LookupService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->class2 = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->sectionA = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->sectionB = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    // VI runs A only; VII runs A and B.
    $this->class->sections()->attach($this->sectionA->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->class2->sections()->attach($this->sectionA->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->class2->sections()->attach($this->sectionB->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->user);

    $this->house = app(LookupService::class)->addSchoolValue('house', 'Ganga')->code;
    app(LookupCatalogue::class)->forget();

    $this->students = app(StudentService::class);
});

/** @return array<string, mixed> */
function quickEditStudent(array $overrides = []): array
{
    return array_merge([
        'admission_date' => '2026-04-01',
        'admission_type_code' => 'NEW',
        'school_class_id' => test()->class->id,
        'section_id' => test()->sectionA->id,
        'roll_no' => '7',
        'house_code' => test()->house,
        'first_name' => 'Aarav',
        'last_name' => 'Sharma',
        'dob' => '2014-06-11',
        'gender' => 'M',
        'category_code' => 'OBC',
        'nationality' => 'IN',
        'place_of_birth' => 'Delhi',
        'allergies' => 'Peanuts',
        'father_name' => 'Rakesh Sharma',
        'father_mobile' => '9810012345',
        'father_email' => 'rakesh@example.com',
        'father_occupation' => 'Engineer',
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

function quickEditErrors(callable $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    throw new RuntimeException('Expected a ValidationException, nothing was refused.');
}

it('changes only the fields sent and leaves the rest of the record alone', function () {
    $student = $this->students->admit(quickEditStudent(['emergency_name' => 'Uncle Vijay', 'emergency_relationship' => 'OTHER', 'emergency_mobile' => '9899998888']));
    $this->students->attachDocument($student, 'BIRTH_CERTIFICATE', UploadedFile::fake()->image('bc.png', 400, 300));

    $before = $student->fresh()->getAttributes();
    $enrolBefore = $student->fresh()->currentEnrollment->getAttributes();

    $saved = $this->students->quickUpdate($student->fresh(), ['first_name' => 'Aaru', 'last_name' => 'Verma', 'roll_no' => '12'], $this->user->id);

    expect($saved->first_name)->toBe('Aaru')
        ->and($saved->last_name)->toBe('Verma')
        ->and($saved->currentEnrollment->roll_no)->toBe('12');

    // updated_at is left out: a save in the same second as the admission
    // leaves it as it was, and the test would pass or fail on the clock.
    $diff = fn (array $after, array $before) => array_values(array_diff(array_keys(array_diff_assoc(
        array_map(fn ($v) => (string) $v, $after),
        array_map(fn ($v) => (string) $v, $before),
    )), ['updated_at']));

    expect($diff($saved->fresh()->getAttributes(), $before))->toEqualCanonicalizing(['first_name', 'last_name', 'updated_by']);

    expect($diff($saved->currentEnrollment->fresh()->getAttributes(), $enrolBefore))
        ->toEqualCanonicalizing(['roll_no'])
        ->and($saved->currentEnrollment->house_code)->toBe($this->house)
        ->and($saved->mother->name)->toBe('Sunita Sharma')
        ->and($saved->mother->mobile)->toBe('9810054321')
        ->and($saved->father->email)->toBe('rakesh@example.com')
        ->and($saved->father->occupation)->toBe('Engineer')
        ->and($saved->emergency_name)->toBe('Uncle Vijay')
        ->and(StudentDocument::where('student_id', $student->id)->count())->toBe(1);
});

it('does not write the enrolment when nothing on it changed', function () {
    $student = $this->students->admit(quickEditStudent());
    $enrolment = $student->currentEnrollment;

    $this->travel(5)->minutes();
    $this->students->quickUpdate($student->fresh(), [
        'first_name' => 'Aaru', 'school_class_id' => $this->class->id, 'section_id' => $this->sectionA->id, 'roll_no' => '7',
    ]);

    expect($enrolment->fresh()->updated_at->equalTo($enrolment->updated_at))->toBeTrue();
});

it('moves a student to another class and section, and refuses a section the class does not run', function () {
    $student = $this->students->admit(quickEditStudent());

    $saved = $this->students->quickUpdate($student->fresh(), ['school_class_id' => $this->class2->id, 'section_id' => $this->sectionB->id]);

    expect($saved->currentEnrollment->school_class_id)->toBe($this->class2->id)
        ->and($saved->currentEnrollment->section_id)->toBe($this->sectionB->id)
        ->and($saved->currentEnrollment->roll_no)->toBe('7')
        ->and(Enrollment::where('student_id', $student->id)->count())->toBe(1);

    // Class VI does not run section B.
    try {
        $this->students->quickUpdate($saved->fresh(), ['school_class_id' => $this->class->id, 'section_id' => $this->sectionB->id]);
        $this->fail('A section the class does not run was accepted.');
    } catch (DomainRefusal $refusal) {
        expect($refusal->field)->toBe('section_id');
    }

    expect($saved->currentEnrollment->fresh()->school_class_id)->toBe($this->class2->id);
});

it('refuses a class or roll change in a closed session, but still saves a name', function () {
    $student = $this->students->admit(quickEditStudent());
    $this->session->update(['is_locked' => true]);
    app(SchoolContext::class)->forget();

    expect(fn () => $this->students->quickUpdate($student->fresh(), ['roll_no' => '30']))
        ->toThrow(DomainRefusal::class, 'is closed');

    $saved = $this->students->quickUpdate($student->fresh(), ['first_name' => 'Aaru', 'roll_no' => '7']);
    expect($saved->first_name)->toBe('Aaru')
        ->and($saved->currentEnrollment->roll_no)->toBe('7');
});

it('marks RTE the way the full edit does - the fees hear about it', function () {
    $student = $this->students->admit(quickEditStudent());
    Event::fake([StudentRteChanged::class]);

    $this->students->quickUpdate($student->fresh(), ['is_rte' => true]);

    expect($student->fresh()->is_rte)->toBeTrue();
    Event::assertDispatched(StudentRteChanged::class, fn ($e) => $e->studentId === $student->id && $e->isRte === true);

    // Nothing about RTE sent: nothing announced, the flag stays.
    Event::fake([StudentRteChanged::class]);
    $this->students->quickUpdate($student->fresh(), ['first_name' => 'Aaru']);
    expect($student->fresh()->is_rte)->toBeTrue();
    Event::assertNotDispatched(StudentRteChanged::class);
});

it('changes the family father, so a brother or sister shows it too, and the emergency contact follows', function () {
    $elder = $this->students->admit(quickEditStudent());
    $younger = $this->students->admit(quickEditStudent(['first_name' => 'Diya', 'gender' => 'F', 'sibling_ids' => [$elder->id]]));
    expect($younger->fresh()->family_id)->toBe($elder->fresh()->family_id);

    $this->students->quickUpdate($younger->fresh(), ['father_name' => 'Rakesh Kumar Sharma', 'father_mobile' => '9876543210']);

    expect($elder->fresh()->father->name)->toBe('Rakesh Kumar Sharma')
        ->and($elder->fresh()->father->mobile)->toBe('9876543210')
        ->and($younger->fresh()->father->mobile)->toBe('9876543210')
        // One father for the family, not a copy.
        ->and($elder->fresh()->father->id)->toBe($younger->fresh()->father->id)
        ->and($younger->fresh()->family_id)->toBe($elder->fresh()->family_id)
        // The emergency contact was the father: it calls him at the new number.
        ->and($younger->fresh()->emergency_mobile)->toBe('9876543210')
        ->and($younger->fresh()->emergency_name)->toBe('Rakesh Kumar Sharma');
});

it('changes the admission number, board and date of birth in a quick edit', function () {
    $student = $this->students->admit(quickEditStudent());

    $saved = $this->students->quickUpdate($student->fresh(), ['admission_no' => ' OLD/0042 ', 'dob' => '2014-07-01', 'board_code' => 'CBSE', 'middle_name' => '']);

    expect($saved->admission_no)->toBe('OLD/0042')
        ->and($saved->dob->toDateString())->toBe('2014-07-01')
        ->and($saved->board_code)->toBe('CBSE')
        ->and($saved->middle_name)->toBeNull();
});

it('refuses bad values with the field keys', function () {
    $student = $this->students->admit(quickEditStudent());
    $other = $this->students->admit(quickEditStudent(['first_name' => 'Diya']));

    $errors = quickEditErrors(fn () => $this->students->quickUpdate($student->fresh(), [
        'father_mobile' => '1234567890',
        'dob' => now()->addDay()->toDateString(),
        'first_name' => '',
        'admission_no' => $other->admission_no,
        'board_code' => 'NOPE',
    ]));

    expect(array_keys($errors))->toEqualCanonicalizing(['father_mobile', 'dob', 'first_name', 'admission_no', 'board_code'])
        ->and($errors['father_mobile'][0])->toBe('An Indian mobile number starts with 6, 7, 8 or 9.')
        ->and($errors['dob'][0])->toBe('Date of birth cannot be in the future.')
        ->and($errors['admission_no'][0])->toContain('Another student already has admission number');

    // Born after the day they were admitted (01/04/2026).
    $errors = quickEditErrors(fn () => $this->students->quickUpdate($student->fresh(), ['dob' => '2026-05-01']));
    expect($errors['dob'][0])->toContain('after the date of admission');

    expect($student->fresh()->first_name)->toBe('Aarav');
});

it('gives the screen the same rules, under its prefix', function () {
    $student = $this->students->admit(quickEditStudent());
    $rules = StudentRequest::quickRules($student, 'quick.');

    expect(array_keys($rules))->toEqual(array_map(fn ($f) => 'quick.'.$f, StudentRequest::QUICK_FIELDS));
});

it('ignores keys that are not quick-edit fields', function () {
    $student = $this->students->admit(quickEditStudent());

    $this->students->quickUpdate($student->fresh(), ['first_name' => 'Aaru', 'allergies' => 'None', 'mother_email' => '']);

    expect($student->fresh()->allergies)->toBe('Peanuts')
        ->and($student->fresh()->mother->name)->toBe('Sunita Sharma');
});
