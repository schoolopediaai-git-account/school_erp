<?php

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StaffRequest;
use App\Http\Requests\StudentRequest;
use App\Models\AcademicSession;
use App\Models\District;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\DistrictService;
use App\Services\StaffImportService;
use App\Services\StaffService;
use App\Services\StudentImportService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\DistrictName;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/*
| District is a choice from a table, filed under its state. Built-in rows
| (school 0) come from database/data/india_districts.json; a school adds its
| own. The record stores the id and keeps the text beside it as a copy.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->other = School::create(['name' => 'Other School', 'board_code' => 'CBSE', 'admission_prefix' => 'OTH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->districts = app(DistrictService::class);
    $this->state = fn (string $code) => app(LookupCatalogue::class)->id('state', $code);
    $this->builtIn = fn (string $code, string $name) => District::query()
        ->where('school_id', 0)->where('state_id', ($this->state)($code))->where('name', $name)->value('id');
});

// ------------------------------------------------------------ the built-in list

it('seeds the built-in districts under their states', function () {
    expect(District::where('school_id', 0)->count())->toBeGreaterThan(700)
        ->and(($this->builtIn)('WB', 'South 24 Parganas'))->not->toBeNull()
        ->and(($this->builtIn)('RJ', 'Kota'))->not->toBeNull()
        // Every state of the list has districts.
        ->and(District::where('school_id', 0)->distinct()->count('state_id'))->toBe(36);
});

it('compares typed names the way a clerk means them', function () {
    expect(DistrictName::key('South 24 PGNS.'))->toBe(DistrictName::key('South 24 Parganas'))
        ->and(DistrictName::key('24 Pgs (S)'))->toBe('south24parganas')
        ->and(DistrictName::key('S. 24 Parganas'))->toBe('south24parganas')
        ->and(DistrictName::key('N 24 pgs'))->toBe('north24parganas')
        ->and(DistrictName::key('  kota  distt. '))->toBe('kota')
        ->and(DistrictName::key(' - '))->toBe('')
        ->and(DistrictName::key(null))->toBe('');
});

// ------------------------------------------------------------ optionsFor

it('offers a state\'s built-in districts and this school\'s own, active, by name', function () {
    $own = District::create(['school_id' => $this->school->id, 'state_id' => ($this->state)('WB'), 'name' => 'Aaa Own']);
    District::create(['school_id' => $this->other->id, 'state_id' => ($this->state)('WB'), 'name' => 'Other School Place']);
    District::create(['school_id' => $this->school->id, 'state_id' => ($this->state)('WB'), 'name' => 'Retired Place', 'is_active' => false]);

    $options = $this->districts->optionsFor('WB');

    expect($options)->toHaveKey($own->id)
        ->and(array_values($options)[0])->toBe('Aaa Own')
        ->and($options)->toContain('South 24 Parganas')
        ->and($options)->not->toContain('Other School Place')
        ->and($options)->not->toContain('Retired Place')
        ->and($options)->not->toContain('Kota')
        ->and($this->districts->optionsFor(null))->toBe([])
        ->and($this->districts->optionsFor('ZZ'))->toBe([]);

    $names = array_values($options);
    $sorted = $names;
    sort($sorted, SORT_STRING | SORT_FLAG_CASE);
    expect($names)->toBe($sorted);
});

// ------------------------------------------------------------ add

it('adds a school\'s own district under a state', function () {
    $added = $this->districts->add('WB', '  Sundarban   Hills ');

    expect($added->school_id)->toBe($this->school->id)
        ->and($added->state_id)->toBe(($this->state)('WB'))
        ->and($added->name)->toBe('Sundarban Hills')
        ->and($this->districts->optionsFor('WB'))->toHaveKey($added->id);
});

it('refuses a district already on the list, an empty or long name, and an unknown state', function () {
    $refusal = function (callable $call): DomainRefusal {
        try {
            $call();
        } catch (DomainRefusal $e) {
            return $e;
        }

        throw new RuntimeException('Expected a refusal.');
    };

    $dup = $refusal(fn () => $this->districts->add('WB', 'south 24 pgns.'));
    expect($dup->field)->toBe('name')
        ->and($dup->getMessage())->toBe('“South 24 Parganas” is already in the list for West Bengal - pick it from the list.');

    $this->districts->add('WB', 'Sundarban Hills');
    expect($refusal(fn () => $this->districts->add('WB', 'SUNDARBAN HILLS'))->field)->toBe('name');

    expect($refusal(fn () => $this->districts->add('WB', '   '))->field)->toBe('name')
        ->and($refusal(fn () => $this->districts->add('WB', str_repeat('x', 81)))->field)->toBe('name')
        ->and($refusal(fn () => $this->districts->add('ZZ', 'Somewhere'))->field)->toBe('state');

    // Kota is Rajasthan's; under Bengal it is a new name.
    expect($this->districts->add('WB', 'Kota')->state_id)->toBe(($this->state)('WB'));
});

it('lets another school add a name this school added', function () {
    $this->districts->add('WB', 'Sundarban Hills');

    app()->instance(SchoolContext::class, new class extends SchoolContext
    {
        public function schoolId(): ?int
        {
            return School::where('name', 'Other School')->value('id');
        }
    });

    $theirs = app(DistrictService::class)->add('WB', 'Sundarban Hills');
    expect($theirs->school_id)->toBe($this->other->id);
});

// ------------------------------------------------------------ match and resolve

it('matches free text to the list within its state', function () {
    $wb = ($this->state)('WB');
    $south = ($this->builtIn)('WB', 'South 24 Parganas');

    expect($this->districts->match($wb, 'South 24 PGNS.')?->id)->toBe($south)
        ->and($this->districts->match($wb, '24 Pgs (S)')?->id)->toBe($south)
        ->and($this->districts->match($wb, 'N. 24 Parganas')?->id)->toBe(($this->builtIn)('WB', 'North 24 Parganas'))
        ->and($this->districts->match($wb, 'howrah')?->id)->toBe(($this->builtIn)('WB', 'Howrah'))
        ->and($this->districts->match(($this->state)('RJ'), 'Kota')?->id)->toBe(($this->builtIn)('RJ', 'Kota'))
        // Not in that state, no state, no text.
        ->and($this->districts->match($wb, 'Kota'))->toBeNull()
        ->and($this->districts->match(null, 'Kota'))->toBeNull()
        ->and($this->districts->match($wb, ''))->toBeNull();
});

it('resolves unmatched text into the school\'s own district, once', function () {
    $wb = ($this->state)('WB');

    $made = $this->districts->resolve($wb, 'Sagar Island');
    expect($made)->not->toBeNull()
        ->and($made->school_id)->toBe($this->school->id)
        ->and($made->name)->toBe('Sagar Island')
        ->and($this->districts->resolve($wb, 'sagar  island')?->id)->toBe($made->id)
        ->and($this->districts->resolve($wb, 'South 24 PGNS.')?->id)->toBe(($this->builtIn)('WB', 'South 24 Parganas'))
        ->and($this->districts->resolve($wb, '  '))->toBeNull()
        ->and($this->districts->resolve(null, 'Sagar Island'))->toBeNull();
});

// ------------------------------------------------------------ the record keeps the text in step

function districtStudent(array $overrides = []): Student
{
    return app(StudentService::class)->admit(array_merge([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => test()->six->id, 'section_id' => test()->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Ranu Das',
        'permanent_state_code' => 'WB', 'status' => 'ACTIVE',
    ], $overrides), test()->admin->id);
}

it('copies the district\'s name into the text and follows a change of district', function () {
    $south = ($this->builtIn)('WB', 'South 24 Parganas');
    $student = districtStudent(['permanent_district_id' => $south]);

    expect($student->permanent_district_id)->toBe($south)
        ->and($student->permanent_district)->toBe('South 24 Parganas')
        ->and($student->permanentDistrict->name)->toBe('South 24 Parganas');

    app(StudentService::class)->update($student, ['permanent_district_id' => (string) ($this->builtIn)('WB', 'Howrah')] + districtFormOf($student), $this->admin->id);
    expect($student->fresh()->permanent_district)->toBe('Howrah');

    // A form that carries only the id leaves the text as the list spells it.
    $student->fresh()->update(['permanent_district' => null]);
    expect($student->fresh()->permanent_district)->toBe('Howrah');

    // Clearing the id clears the copy.
    $student->fresh()->update(['permanent_district_id' => null]);
    expect($student->fresh()->permanent_district)->toBeNull();
});

it('leaves a legacy row\'s text alone and files text-only writes under the list', function () {
    $student = districtStudent();

    // A row from before the list: text, no id. Written straight to the table.
    DB::table('students')->where('id', $student->id)->update(['permanent_district' => 'Old Town Text', 'permanent_district_id' => null]);
    $student->fresh()->update(['first_name' => 'Tushar Kumar']);
    expect($student->fresh()->permanent_district)->toBe('Old Town Text')
        ->and($student->fresh()->permanent_district_id)->toBeNull();

    // Text written without an id (the Parents page, an import): matched.
    $student->fresh()->update(['permanent_district' => 'South 24 PGNS.']);
    expect($student->fresh()->permanent_district_id)->toBe(($this->builtIn)('WB', 'South 24 Parganas'))
        ->and($student->fresh()->permanent_district)->toBe('South 24 Parganas');

    // Unmatched text becomes this school's own district - nothing is lost.
    $student->fresh()->update(['permanent_district' => 'Sagar Island']);
    $fresh = $student->fresh(['permanentDistrict']);
    expect($fresh->permanent_district)->toBe('Sagar Island')
        ->and($fresh->permanentDistrict->school_id)->toBe($this->school->id);
});

it('keeps both staff address districts in step', function () {
    $person = app(StaffService::class)->appoint([
        'role_id' => Role::where('code', 'teacher')->value('id'),
        'designation_code' => 'TGT', 'employment_type_code' => 'PERMANENT',
        'joined_on' => '2020-06-01', 'status_code' => 'ACTIVE', 'is_teaching' => false,
        'first_name' => 'Neha', 'last_name' => 'K', 'dob' => '1990-03-14', 'gender' => 'F', 'mobile' => '9820011223',
        'current_state_code' => 'RJ', 'current_district_id' => ($this->builtIn)('RJ', 'Kota'),
        'permanent_state_code' => 'WB', 'permanent_district' => '24 pgs (s)',
    ], $this->admin->id);

    $person = $person->fresh();
    expect($person->current_district)->toBe('Kota')
        ->and($person->currentDistrict->id)->toBe(($this->builtIn)('RJ', 'Kota'))
        ->and($person->permanent_district_id)->toBe(($this->builtIn)('WB', 'South 24 Parganas'))
        ->and($person->permanent_district)->toBe('South 24 Parganas');
});

/** @return array<string, mixed> what the edit form would send back unchanged */
function districtFormOf(Student $student): array
{
    return ['first_name' => $student->first_name, 'last_name' => $student->last_name, 'school_class_id' => test()->six->id, 'section_id' => test()->a->id];
}

// ------------------------------------------------------------ validation

it('refuses a district from another state, and asks for one when missing', function () {
    $rules = ['permanent_district_id' => StudentRequest::rulesFor()['permanent_district_id']];

    $check = fn (array $data) => Validator::make($data, $rules, StudentRequest::messagesFor(), StudentRequest::attributeNames());

    expect($check(['permanent_state_code' => 'WB', 'permanent_district_id' => ($this->builtIn)('WB', 'Howrah')])->passes())->toBeTrue();

    $wrong = $check(['permanent_state_code' => 'WB', 'permanent_district_id' => ($this->builtIn)('RJ', 'Kota')]);
    expect($wrong->errors()->first('permanent_district_id'))
        ->toBe('That district is not in the chosen state - pick the district again after choosing the state.');

    expect($check(['permanent_state_code' => 'WB', 'permanent_district_id' => null])->errors()->first('permanent_district_id'))
        ->toBe('Pick the district. Not in the list? Use “+ Add a district” under it.');

    // Another school's own district is not one this school can pick.
    $theirs = District::create(['school_id' => $this->other->id, 'state_id' => ($this->state)('WB'), 'name' => 'Theirs']);
    expect($check(['permanent_state_code' => 'WB', 'permanent_district_id' => $theirs->id])->fails())->toBeTrue();
});

it('validates staff districts the same way, under the prefixed form keys', function () {
    $all = StaffRequest::rulesFor(null, 'form.');
    $rules = ['form.current_district_id' => $all['current_district_id'], 'form.permanent_district_id' => $all['permanent_district_id']];

    $ok = Validator::make(['form' => ['current_state_code' => 'RJ', 'current_district_id' => ($this->builtIn)('RJ', 'Kota')]], $rules);
    expect($ok->passes())->toBeTrue();

    $bad = Validator::make(['form' => [
        'current_state_code' => 'MH', 'current_district_id' => ($this->builtIn)('RJ', 'Kota'),
        'permanent_state_code' => '', 'permanent_district_id' => ($this->builtIn)('RJ', 'Kota'),
    ]], $rules);
    expect($bad->errors()->has('form.current_district_id'))->toBeTrue()
        ->and($bad->errors()->first('form.permanent_district_id'))->toBe('Choose the state first, then the district.');
});

// ------------------------------------------------------------ imports

function districtSheet(array $headings, array $rows): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues($headings));
    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();

    return new UploadedFile($path, 'sheet.xlsx', null, null, true);
}

it('files an imported student\'s district text under the list, or as the school\'s own', function () {
    $import = app(StudentImportService::class)->start(districtSheet(
        ['Admission no', 'First name', 'Last name', 'State', 'District'],
        [
            ['', 'Riya', 'Sen', 'West Bengal', 'South 24 PGNS.'],
            ['', 'Anu', 'Roy', 'WB', 'Sagar Island'],
        ],
    ), $this->admin, $this->session->id)->fresh();

    expect($import->created_count)->toBe(2);

    $riya = Student::where('first_name', 'Riya')->firstOrFail();
    $anu = Student::where('first_name', 'Anu')->firstOrFail();

    expect($riya->permanent_district_id)->toBe(($this->builtIn)('WB', 'South 24 Parganas'))
        ->and($riya->permanent_district)->toBe('South 24 Parganas')
        ->and($anu->permanentDistrict?->school_id)->toBe($this->school->id)
        ->and($anu->permanent_district)->toBe('Sagar Island');
});

it('files an imported staff member\'s district text under the list', function () {
    $import = app(StaffImportService::class)->start(districtSheet(
        ['Employee code', 'First name', 'Last name', 'Current state', 'Current district'],
        [['', 'Ravi', 'Sen', 'Rajasthan', 'kota']],
    ), $this->admin)->fresh();

    expect($import->created_count)->toBe(1);

    $ravi = Staff::where('first_name', 'Ravi')->firstOrFail();
    expect($ravi->current_district_id)->toBe(($this->builtIn)('RJ', 'Kota'))
        ->and($ravi->current_district)->toBe('Kota');
});

// ------------------------------------------------------------ the backfill

it('backfills old text on a re-run of the migration, matching or adding', function () {
    $student = districtStudent();
    DB::table('students')->where('id', $student->id)->update(['permanent_district' => 'South 24 PGNS.', 'permanent_district_id' => null]);

    $other = districtStudent(['first_name' => 'Mitu']);
    DB::table('students')->where('id', $other->id)->update(['permanent_district' => 'Ramdashati Block', 'permanent_district_id' => null]);

    $noState = districtStudent(['first_name' => 'Nil']);
    DB::table('students')->where('id', $noState->id)->update(['permanent_district' => 'Somewhere', 'permanent_district_id' => null, 'permanent_state_id' => null]);

    $migration = require database_path('migrations/2026_10_03_210000_create_districts_table.php');
    $migration->up();

    $before = District::count();
    $migration->up();

    expect(District::count())->toBe($before)
        ->and(DB::table('students')->where('id', $student->id)->value('permanent_district_id'))->toBe(($this->builtIn)('WB', 'South 24 Parganas'))
        ->and(DB::table('students')->where('id', $student->id)->value('permanent_district'))->toBe('South 24 Parganas')
        ->and(District::find(DB::table('students')->where('id', $other->id)->value('permanent_district_id'))?->school_id)->toBe($this->school->id)
        ->and(DB::table('students')->where('id', $noState->id)->value('permanent_district_id'))->toBeNull()
        ->and(DB::table('students')->where('id', $noState->id)->value('permanent_district'))->toBe('Somewhere');
});

// ------------------------------------------------------------ the API

it('lists a state\'s districts on the API and still admits with district text', function () {
    Sanctum::actingAs($this->admin, Abilities::for($this->admin));

    $this->getJson('/api/v1/students/form/districts?state=RJ')
        ->assertOk()
        ->assertJsonFragment(['id' => ($this->builtIn)('RJ', 'Kota'), 'name' => 'Kota']);

    $this->getJson('/api/v1/students/form/districts')->assertOk()->assertExactJson(['data' => []]);

    $payload = [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Ishaan', 'last_name' => 'B', 'dob' => '2014-06-11', 'gender' => 'M', 'category_code' => 'GEN',
        'father_name' => 'Rakesh B', 'father_mobile' => '9810012345', 'mother_name' => 'Sunita B',
        'permanent_address' => '14 Rajouri Garden', 'permanent_city' => 'New Delhi',
        'permanent_state_code' => 'DL', 'permanent_pin' => '110027',
    ];

    // An older app: the name as text.
    $this->postJson('/api/v1/students', $payload + ['permanent_district' => 'west delhi'])->assertCreated();
    expect(Student::where('first_name', 'Ishaan')->value('permanent_district_id'))->toBe(($this->builtIn)('DL', 'West Delhi'));

    // A newer one: the id, checked against the state.
    $this->postJson('/api/v1/students', ['first_name' => 'Kavya', 'permanent_district_id' => ($this->builtIn)('RJ', 'Kota')] + $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('permanent_district_id');
});

it('refuses the districts list to someone who cannot admit', function () {
    $viewer = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'nobody'], ['name' => 'Nobody'])->id]);
    Sanctum::actingAs($viewer, Abilities::for($viewer));

    $this->getJson('/api/v1/students/form/districts?state=WB')->assertForbidden();
});
