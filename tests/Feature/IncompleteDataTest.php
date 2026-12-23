<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\StudentList;
use App\Livewire\Students\IncompleteData;
use App\Livewire\Students\MissingData;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\IncompleteDataService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Students\MissingFields;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Students -> Incomplete data: a count per detail per class of the students on
| this session's roll who lack it, and the list behind each count, where the
| gap is filled in one cell at a time.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->six->sections()->attach([
        $this->a->id => ['school_id' => $this->school->id, 'is_active' => true],
        $this->b->id => ['school_id' => $this->school->id, 'is_active' => true],
    ]);
    $this->seven->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $admit = fn (array $o) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062',
        'mother_name' => 'Ranu Das',
        'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o), $this->admin->id);

    $this->tushar = $admit([]);                                                                  // VI A
    $this->kabir = $admit(['first_name' => 'Kabir', 'last_name' => 'Rao', 'section_id' => $this->b->id,
        'father_name' => 'Anil Rao', 'father_mobile' => '9804349070', 'mother_name' => 'Uma Rao']);  // VI B
    $this->meera = $admit(['first_name' => 'Meera', 'last_name' => 'Sen', 'school_class_id' => $this->seven->id,
        'father_name' => 'Amit Sen', 'father_mobile' => '9804349071', 'mother_name' => 'Rita Sen',
        'blood_group' => 'A+']);                                                                  // VII A
});

it('counts, class by class, the students on the roll missing each detail', function () {
    $counts = app(IncompleteDataService::class)->counts($this->admin);

    expect($counts)->toHaveKeys(MissingFields::keys())
        ->and($counts['blood_group'])->toBe([$this->six->id => 2])       // Meera has hers
        ->and($counts['dob'])->toBe([])                                    // everybody has one
        ->and($counts['mother_mobile'])->toBe([$this->six->id => 2, $this->seven->id => 1])
        ->and($counts['photo'])->toBe([$this->six->id => 2, $this->seven->id => 1]);

    Livewire::actingAs($this->admin)
        ->test(IncompleteData::class)
        ->assertOk()
        ->assertViewHas('counts', fn ($c) => $c['blood_group'] === [$this->six->id => 2])
        ->assertViewHas('onRoll', [$this->six->id => 2, $this->seven->id => 1])
        ->assertSee('Class VI')->assertSee('Class VII')
        ->assertSee(route('students.incomplete.list', ['field' => 'blood_group', 'class' => $this->six->id]));
});

it('counts only live students on this session’s roll', function () {
    // Removed from the register, left with a TC, and marked inactive: none of
    // them is anybody's work today.
    $gone = app(StudentService::class)->admit([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Gone', 'last_name' => 'Away', 'father_name' => 'X', 'mother_name' => 'Y', 'status' => 'ACTIVE',
    ], $this->admin->id);
    app(StudentService::class)->delete($gone);

    $left = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Left', 'status' => 'TRANSFERRED']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $left->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'status' => 'LEFT']);

    $inactive = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Idle', 'status' => 'INACTIVE']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $inactive->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE']);

    expect(app(IncompleteDataService::class)->counts($this->admin)['blood_group'])->toBe([$this->six->id => 2])
        ->and(app(IncompleteDataService::class)->rollCounts($this->admin))->toBe([$this->six->id => 2, $this->seven->id => 1]);
});

it('narrows the counts to a section of the chosen class', function () {
    Livewire::actingAs($this->admin)
        ->test(IncompleteData::class)
        ->assertViewHas('sections', [])
        ->set('class', $this->six->id)
        ->assertViewHas('sections', [$this->a->id => 'A', $this->b->id => 'B'])
        ->assertViewHas('columns', [$this->six->id => 'Class VI'])
        ->assertViewHas('counts', fn ($c) => $c['blood_group'] === [$this->six->id => 2])
        ->set('section', $this->b->id)
        ->assertViewHas('counts', fn ($c) => $c['blood_group'] === [$this->six->id => 1])
        ->assertViewHas('onRoll', [$this->six->id => 1])
        // A class that does not run B drops it.
        ->set('class', $this->seven->id)
        ->assertSet('section', null);
});

it('lists only the students missing the detail', function () {
    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'blood_group'])
        ->assertSee('Tushar')->assertSee('Kabir')->assertDontSee('Meera')
        ->set('class', $this->six->id)
        ->set('section', $this->b->id)
        ->assertDontSee('Tushar')->assertSee('Kabir')
        ->set('field', 'dob')
        ->assertDontSee('Kabir')
        ->assertSee('Nothing missing');
});

it('saves a cell on change, and keeps the row, green, until the page is opened again', function () {
    $page = Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'blood_group', 'class' => $this->six->id])
        ->set("values.{$this->tushar->id}.value", 'B+')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success', message: 'Blood group saved for Tushar Das.');

    $tushar = $this->tushar->fresh();
    expect($tushar->blood_group)->toBe('B+')
        ->and($tushar->updated_by)->toBe($this->admin->id)
        // Only that one detail: the class and the flags are untouched.
        ->and($tushar->currentEnrollment->school_class_id)->toBe($this->six->id)
        ->and($tushar->dob->format('Y-m-d'))->toBe('2016-06-11');

    $page->assertSee('Tushar')->assertSee('Saved')->assertSet('kept', [$this->tushar->id]);

    // The count is live on its next render; a fresh visit drops the row.
    expect(app(IncompleteDataService::class)->counts($this->admin)['blood_group'])->toBe([$this->six->id => 1]);
    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'blood_group', 'class' => $this->six->id])
        ->assertDontSee('Tushar')->assertSee('Kabir');
});

it('refuses what the admission form refuses, and saves nothing', function (string $field, string $part, string $value, string $message) {
    // Kabir's PIN is gone, so he is on the address list too.
    Student::query()->whereKey($this->kabir->id)->update(['permanent_pin' => null]);

    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => $field])
        ->set("values.{$this->kabir->id}.{$part}", $value)
        ->assertHasErrors(["values.{$this->kabir->id}.{$part}"])
        ->assertSee($message)
        ->assertNotDispatched('toast');
})->with([
    'short Aadhaar' => ['aadhaar', 'value', '1234', 'must be 12 digits'],
    'landline as a mobile' => ['mother_mobile', 'value', '2224567890', 'starts with 6, 7, 8 or 9'],
    'mobile too short' => ['mother_mobile', 'value', '98765', 'must be 10 digits'],
    'not an email' => ['parent_email', 'value', 'subodh-at-home', 'must be a valid email'],
    'short PIN' => ['address', 'pin', '7000', 'must be 6 digits'],
    'unknown blood group' => ['blood_group', 'value', 'Z+', 'is invalid'],
    'nothing at all' => ['pen', 'value', '   ', 'is required'],
]);

it('refuses a date of birth in the future', function () {
    Student::query()->whereKey($this->kabir->id)->update(['dob' => null]);

    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'dob'])
        ->set("values.{$this->kabir->id}.value", now()->addDay()->toDateString())
        ->assertHasErrors(["values.{$this->kabir->id}.value"])
        ->assertSee('Date of birth cannot be in the future.');

    expect($this->kabir->fresh()->dob)->toBeNull();
});

it('writes a parent’s number on the family, for every child in it', function () {
    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'mother_mobile'])
        ->set("values.{$this->kabir->id}.value", '9830011122')
        ->assertHasNoErrors();

    expect($this->kabir->fresh()->mother->mobile)->toBe('9830011122')
        ->and($this->kabir->fresh()->mother->name)->toBe('Uma Rao');
});

it('says so when there is no parent to give the number to', function () {
    Guardian::query()->where('family_id', $this->kabir->family_id)
        ->where('relationship_id', app(LookupCatalogue::class)->id('relationship', 'MOTHER'))->delete();

    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'mother_mobile'])
        ->assertSee('No mother added.')
        ->set("values.{$this->kabir->id}.value", '9830011122')
        ->assertHasErrors(["values.{$this->kabir->id}.value"]);

    expect(Guardian::query()->where('mobile', '9830011122')->exists())->toBeFalse();
});

it('fills the address and its PIN each on its own', function () {
    Student::query()->whereKey($this->kabir->id)->update(['permanent_address' => null, 'permanent_pin' => null]);

    $page = Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'address'])
        ->set("values.{$this->kabir->id}.address", '4 Park Street');

    expect($this->kabir->fresh()->permanent_address)->toBe('4 Park Street')
        ->and(MissingFields::isBlank($this->kabir->fresh(), 'address'))->toBeTrue();

    $page->set("values.{$this->kabir->id}.pin", '700016')->assertHasNoErrors();

    expect($this->kabir->fresh()->permanent_pin)->toBe('700016')
        ->and(MissingFields::isBlank($this->kabir->fresh(), 'address'))->toBeFalse();
});

it('writes roll number and house on this session’s enrolment', function () {
    // Houses are the school's own list; this one has a single house.
    Lookup::create(['school_id' => $this->school->id, 'type' => 'house', 'code' => 'TAGORE', 'name' => 'Tagore']);
    app(LookupCatalogue::class)->forget();
    $house = array_key_first(app(LookupCatalogue::class)->options('house'));

    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'roll_no'])
        ->set("values.{$this->kabir->id}.value", '14')
        ->assertHasNoErrors();

    expect($house)->not->toBeNull();
    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'house'])
        ->set("values.{$this->kabir->id}.value", $house)
        ->assertHasNoErrors();

    $enrolment = $this->kabir->fresh()->currentEnrollment;
    expect($enrolment->roll_no)->toBe('14')
        ->and($enrolment->house_code)->toBe($house);
});

it('stores a photograph chosen in the row', function () {
    Storage::fake('local');

    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'photo'])
        ->set("photos.{$this->kabir->id}", UploadedFile::fake()->image('kabir.jpg', 300, 400))
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    expect($this->kabir->fresh()->photo)->not->toBeNull()
        ->and(app(IncompleteDataService::class)->counts($this->admin)['photo'][$this->six->id])->toBe(1);
});

it('lets View read the list but only Edit fill it', function () {
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);

    Livewire::actingAs($clerk)
        ->test(MissingData::class, ['field' => 'blood_group'])
        ->assertOk()
        ->assertSee('You can only read the list')
        ->assertSee('Missing')
        // Pressed from the browser console all the same: refused, in a toast.
        ->set("values.{$this->kabir->id}.value", 'O+')
        ->assertDispatched('toast', variant: 'error')
        ->call('save', $this->kabir->id)
        ->assertDispatched('toast', variant: 'error');

    expect($this->kabir->fresh()->blood_group)->toBeNull();
});

it('shows a teacher only the classes and sections they teach', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'class_teacher')->value('id')]);
    UserAbility::create(['user_id' => $teacher->id, 'ability' => 'students.incomplete:edit', 'granted' => true]);
    app(RoleAbilities::class)->forget();
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    Livewire::actingAs($teacher)
        ->test(IncompleteData::class)
        ->assertViewHas('columns', [$this->six->id => 'Class VI'])
        ->assertViewHas('counts', fn ($c) => $c['blood_group'] === [$this->six->id => 1])
        ->set('class', $this->six->id)
        ->assertViewHas('sections', [$this->a->id => 'A']);

    // Class VII in the URL is not theirs: dropped, not obeyed.
    Livewire::actingAs($teacher)
        ->withQueryParams(['field' => 'blood_group', 'class' => $this->seven->id])
        ->test(MissingData::class)
        ->assertSet('class', null)
        ->assertSee('Tushar')->assertDontSee('Kabir')->assertDontSee('Meera');

    // Kabir (VI B) is not in their list, so his row cannot be saved from it.
    expect(fn () => Livewire::actingAs($teacher)
        ->test(MissingData::class, ['field' => 'blood_group'])
        ->set("values.{$this->kabir->id}.value", 'O+'))
        ->toThrow(ModelNotFoundException::class);
    expect($this->kabir->fresh()->blood_group)->toBeNull();
});

it('is never a parent’s page, whatever they are given', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    Guardian::query()->where('family_id', $this->tushar->family_id)->first()->update(['user_id' => $parent->id]);
    UserAbility::create(['user_id' => $parent->id, 'ability' => 'students.incomplete', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($parent)->test(IncompleteData::class)->assertForbidden();
    Livewire::actingAs($parent)->test(MissingData::class)->assertForbidden();
});

it('turns away anybody without the page', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->actingAs($teacher)->get(route('students.incomplete'))->assertForbidden();
    $this->actingAs($teacher)->get(route('students.incomplete.list', ['field' => 'dob']))->assertForbidden();
    $this->actingAs($this->admin)->get(route('students.incomplete'))->assertOk()->assertSee('Incomplete data');
    $this->actingAs($this->admin)->get(route('students.incomplete.list', ['field' => 'photo']))->assertOk();
});

it('changes nothing in a closed session', function () {
    $this->session->update(['is_locked' => true, 'closed_at' => now()]);
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'blood_group'])
        ->assertSee('A closed session cannot be changed')
        ->set("values.{$this->kabir->id}.value", 'O+')
        ->assertNotDispatched('toast');

    expect($this->kabir->fresh()->blood_group)->toBeNull();

    // And the service refuses a closed year's roll number whoever calls it.
    expect(fn () => app(StudentService::class)->updateDetails($this->kabir, ['roll_no' => '9']))
        ->toThrow(DomainRefusal::class);
});

it('leads to the page from the Students header', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->assertSee(route('students.incomplete'));
});

it('lists students with no board or no RTE answer, and fills them in', function () {
    $board = app(LookupCatalogue::class)->find('board', 'CBSE');
    Student::query()->whereKey([$this->kabir->id, $this->meera->id])->update(['board_id' => $board, 'is_rte' => false]);
    Student::query()->whereKey($this->tushar->id)->update(['board_id' => null, 'is_rte' => null]);

    // No (false) is an answer: only the empty one is missing.
    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'rte'])
        ->assertSee('Tushar')->assertDontSee('Kabir')->assertDontSee('Meera')
        ->set("values.{$this->tushar->id}.value", '0')
        ->assertHasNoErrors();

    expect($this->tushar->fresh()->is_rte)->toBeFalse();

    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'board'])
        ->assertSee('Tushar')->assertDontSee('Kabir')
        ->assertViewHas('options', fn (array $options) => array_keys($options) === ['CBSE'])
        ->set("values.{$this->tushar->id}.value", 'CBSE')
        ->assertHasNoErrors();

    expect($this->tushar->fresh()->board_code)->toBe('CBSE');
});
