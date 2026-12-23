<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\ExamList;
use App\Livewire\Settings\LookupMaster;
use App\Livewire\Settings\SchoolProfile;
use App\Livewire\StaffForm;
use App\Livewire\StudentForm;
use App\Models\AcademicSession;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\Room;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\LookupService;
use App\Services\StudentService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Lookups\LookupUsage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Every choice a form offers comes from a list the school manages
| (Settings -> Lists) and is stored as the list row's id. Where the app
| branches on a value, the school's value says which built-in one it behaves
| like, and the record keeps that behaviour beside the id.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->class->sections()->attach($this->section->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->lists = app(LookupService::class);
});

/** @return array<string, mixed> */
function listStudent(array $overrides = []): array
{
    return array_merge([
        'admission_date' => now()->toDateString(),
        'admission_type_code' => 'NEW',
        'school_class_id' => test()->class->id,
        'section_id' => test()->section->id,
        'first_name' => 'Aarav', 'last_name' => 'Sharma', 'dob' => '2014-06-11',
        'gender' => 'M', 'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Rakesh Sharma', 'father_mobile' => '9810012345', 'mother_name' => 'Sunita Sharma',
        'permanent_address' => '14 Rajouri Garden', 'permanent_city' => 'Leh', 'permanent_district_id' => builtInDistrictId('LA', 'Leh'),
        'permanent_state_code' => 'LA', 'permanent_pin' => '194101',
        'emergency_source' => 'FATHER', 'emergency_relationship' => 'FATHER',
    ], $overrides);
}

// ------------------------------------------------------------- the lists

it('ships every state and union territory, and the other lists', function () {
    $catalogue = app(LookupCatalogue::class);

    expect($catalogue->options('state'))->toHaveCount(36)
        ->toHaveKeys(['LA', 'SK', 'MN', 'PY', 'JK', 'AN'])
        ->and($catalogue->options('stream'))->toBe(['SCI' => 'Science', 'COM' => 'Commerce', 'HUM' => 'Humanities'])
        ->and($catalogue->options('exam_term'))->toHaveKeys(['TERM_1', 'TERM_2', 'TERM_3'])
        ->and($catalogue->options('house'))->toBe([])
        ->and(LookupMaster::types())->toHaveKeys([
            'board', 'state', 'stream', 'house', 'concession_type', 'admission_type', 'student_status',
            'student_document_type', 'staff_status', 'staff_document_type', 'exam_kind', 'exam_term', 'room_kind',
        ]);
});

it('stores a student’s choices as list ids, and the class they came from as a class', function () {
    $this->lists->addSchoolValue('house', 'Ganga');

    Livewire::actingAs($this->admin)
        ->test(StudentForm::class)
        ->set('form', listStudent([
            'house_code' => 'GANGA',
            'concession_type_code' => 'STAFF_WARD',
            'prev_board_code' => 'ICSE',
            'prev_class_id' => $this->class->id,
        ]))
        ->call('save')
        ->assertHasNoErrors();

    $student = Student::sole();
    $raw = $student->getAttributes();

    expect($raw['permanent_state_id'])->toBe(app(LookupCatalogue::class)->id('state', 'LA'))
        ->and($student->lookupLabel('permanent_state_code'))->toBe('Ladakh')
        ->and($student->prevClass->is($this->class))->toBeTrue()
        ->and($student->prev_board_code)->toBe('ICSE')
        ->and($student->concession_type_code)->toBe('STAFF_WARD')
        ->and($student->currentEnrollment->house_code)->toBe('GANGA')
        ->and($student->status)->toBe('ACTIVE')
        ->and($student->status_code)->toBe('ACTIVE')
        ->and($student->father->relationship)->toBe('FATHER');
});

it('refuses a house that is not on the list', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentForm::class)
        ->set('form', listStudent(['house_code' => 'Typed in']))
        ->call('save')
        ->assertHasErrors('form.house_code');
});

it('asks for the TC on a school’s own admission type that works as a transfer', function () {
    $this->lists->addSchoolValue('admission_type', 'Lateral entry', 'TRANSFER');

    Livewire::actingAs($this->admin)
        ->test(StudentForm::class)
        ->set('form', listStudent(['admission_type_code' => 'LATERAL_ENTRY']))
        ->call('save')
        ->assertHasErrors(['form.prev_school_name', 'form.tc_number'])
        ->set('form.prev_school_name', 'DPS Leh')
        ->set('form.tc_number', 'TC/77')
        ->call('save')
        ->assertHasNoErrors();

    $student = Student::sole();

    expect($student->admission_type_code)->toBe('LATERAL_ENTRY')
        ->and($student->admission_type)->toBe('TRANSFER');
});

it('keeps a student off the register under a school status that works as inactive', function () {
    $this->lists->addSchoolValue('student_status', 'Long absent', 'INACTIVE');
    $student = app(StudentService::class)->admit(listStudent(['status_code' => 'LONG_ABSENT']));

    expect($student->status)->toBe('INACTIVE')
        ->and($student->lookupLabel('status_code'))->toBe('Long absent');

    // Changing what the value means moves every student who holds it.
    $value = Lookup::where(['type' => 'student_status', 'code' => 'LONG_ABSENT'])->sole();

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'student_status')
        ->call('edit', $value->id)
        ->set('form.maps_to', 'ACTIVE')
        ->call('save')
        ->assertHasNoErrors();

    expect($student->fresh()->status)->toBe('ACTIVE');
});

it('uses the school’s photo document type for the photograph', function () {
    Storage::fake('local');
    $student = app(StudentService::class)->admit(listStudent());
    $this->lists->addSchoolValue('student_document_type', 'ID card photo', 'PHOTO');

    Livewire::actingAs($this->admin)
        ->test(StudentForm::class, ['student' => $student])
        ->set('uploads.type', 'ID_CARD_PHOTO')
        ->set('uploads.file', UploadedFile::fake()->image('me.png', 200, 200))
        ->call('storeDocument')
        ->assertHasNoErrors()
        ->set('uploads.type', 'not_a_type')
        ->call('storeDocument')
        ->assertHasErrors('uploads.type');

    expect($student->fresh()->photo?->typeLabel())->toBe('ID card photo');
});

// ------------------------------------------------------------------ staff

it('lets a school status that works as long leave keep somebody on the roll', function () {
    $this->lists->addSchoolValue('staff_status', 'On deputation', 'ON_LEAVE');
    $this->lists->addSchoolValue('staff_status', 'Moved abroad', 'RESIGNED');

    $person = Staff::factory()->create(['school_id' => $this->school->id]);
    $form = Livewire::actingAs($this->admin)->test(StaffForm::class, ['staff' => $person]);

    $form->set('form.status_code', 'ON_DEPUTATION')->set('form.left_on', null)->call('save')->assertHasNoErrors();
    expect($person->fresh()->status)->toBe('ON_LEAVE');

    $form = Livewire::actingAs($this->admin)->test(StaffForm::class, ['staff' => $person->fresh()]);
    $form->set('form.status_code', 'MOVED_ABROAD')->set('form.left_on', null)->call('save')->assertHasErrors('form.left_on');
});

it('stores a staff member’s states as list ids', function () {
    $person = Staff::factory()->create(['school_id' => $this->school->id, 'current_state_code' => 'SK']);

    expect($person->lookupLabel('current_state_code'))->toBe('Sikkim')
        ->and($person->status_code)->toBe('ACTIVE');
});

// ------------------------------------------------------------------ exams

it('treats a school’s exam kind the way its built-in kind works, and takes terms from the list', function () {
    $this->lists->addSchoolValue('exam_kind', 'Weekly test', 'UNIT_TEST');
    $exams = app(ExamService::class);

    $weekly = $exams->saveExam([
        'name' => 'Weekly 1', 'kind_code' => 'WEEKLY_TEST', 'term_code' => 'TERM_2',
        'starts_on' => '2026-07-06', 'ends_on' => '2026-07-06', 'classes' => [$this->class->id],
    ]);

    expect($weekly->kind)->toBe('UNIT_TEST')
        ->and($weekly->kindLabel())->toBe('Weekly test')
        ->and($weekly->termLabel())->toBe('Term 2');

    // An older caller's number is the built-in term.
    $old = $exams->saveExam([
        'name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1,
        'starts_on' => '2026-09-14', 'ends_on' => '2026-09-20', 'classes' => [$this->class->id],
    ]);
    expect($old->term_code)->toBe('TERM_1')->and($old->kind_code)->toBe('TERM');

    expect(fn () => $exams->saveExam([
        'name' => 'Odd', 'term' => 4,
        'starts_on' => '2026-10-01', 'ends_on' => '2026-10-02', 'classes' => [$this->class->id],
    ]))->toThrow(DomainRefusal::class);
});

it('asks the exam form for no kind or term, and makes a new exam a term exam', function () {
    // The lists stay the school's (an exam set before keeps its values);
    // the form no longer asks for either (owner, 2026-09-23).
    Livewire::actingAs($this->admin)
        ->test(ExamList::class)
        ->call('compose')
        ->assertSet('form', ['name' => '', 'code' => '', 'classes' => [], 'note' => ''])
        ->assertViewMissing('kinds')
        ->assertViewMissing('terms');
});

// -------------------------------------------------------------- timetable

it('matches a school’s own room kind as itself', function () {
    $this->lists->addSchoolValue('room_kind', 'Music room', 'ACTIVITY');
    $setup = app(TimetableSetupService::class);

    $room = $setup->saveRoom(['name' => 'Music 1', 'kind' => 'MUSIC_ROOM']);
    $classroom = $setup->saveRoom(['name' => 'Room 1']);

    $music = app(AcademicStructureService::class)->saveSubject(['code' => 'MUS', 'name' => 'Music']);
    app(AcademicStructureService::class)->assignSubject($this->class, $music);
    $setup->setLoad($this->class, $music, ['periods_per_week' => 2, 'room_kind' => 'MUSIC_ROOM']);

    $row = $setup->timetableSubjects($this->class)->firstWhere('subject.id', $music->id);
    $kind = Lookup::where(['type' => 'room_kind', 'code' => 'MUSIC_ROOM'])->sole();

    expect($room->kind)->toBe('MUSIC_ROOM')
        ->and($room->looksLike())->toBe('ACTIVITY')
        ->and($room->isClassroom())->toBeFalse()
        ->and($classroom->isClassroom())->toBeTrue()
        ->and($row['room_kind'])->toBe('MUSIC_ROOM')
        // Held by the room and by the subject's rule.
        ->and(LookupUsage::count($kind))->toBe(2)
        ->and(Room::query()->ordered()->first()->is($classroom))->toBeTrue();
});

// ------------------------------------------------------------------ school

it('lets a school name its own board and behave like one the app knows', function () {
    $this->lists->addSchoolValue('board', 'IB', 'OTHER');

    Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->assertSet('form.board', 'CBSE')
        ->set('form.board', 'IB')
        ->set('form.state_code', 'KA')
        ->call('save')
        ->assertHasNoErrors();

    $school = $this->school->fresh();

    expect($school->board)->toBe('IB')
        ->and($school->board_code)->toBe('OTHER')
        ->and($school->boardLabel())->toBe('IB')
        ->and($school->locality())->toContain('Karnataka');
});

it('refuses to change the code of a value records already hold', function () {
    $house = $this->lists->addSchoolValue('house', 'Ganga');
    app(StudentService::class)->admit(listStudent(['house_code' => 'GANGA']));

    Livewire::actingAs($this->admin)
        ->test(LookupMaster::class)
        ->set('type', 'house')
        ->call('edit', $house->id)
        ->set('form.code', 'GANGES')
        ->call('save')
        ->assertHasErrors('form.code')
        ->set('form.code', 'GANGA')
        ->set('form.name', 'Ganga House')
        ->call('save')
        ->assertHasNoErrors();

    expect($house->fresh()->name)->toBe('Ganga House');
});
