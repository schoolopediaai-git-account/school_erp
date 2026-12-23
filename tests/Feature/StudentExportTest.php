<?php

use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentExportService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Livewire\Livewire;

/*
| Students -> Export to Excel: every student the filters leave, with parents.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->seven->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $admit = fn (array $o) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN', 'aadhaar' => '123412341234',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_occupation' => 'Service',
        'mother_name' => 'Ranu Das', 'mother_mobile' => '9804349063',
        'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o), $this->admin->id);

    $this->tushar = $admit([]);
    $this->tamal = $admit(['first_name' => 'Tamal', 'school_class_id' => $this->seven->id, 'sibling_ids' => [$this->tushar->id]]);
});

it('writes every detail with both parents, one row per student', function () {
    $export = app(StudentExportService::class);
    $headings = $export->headings();
    $rows = iterator_to_array($export->rows(Student::query()->orderBy('id')), false);
    $row = array_combine($headings, $rows[0]);

    expect($rows)->toHaveCount(2)
        ->and($row['Admission no'])->toBe('SPH-00001')
        ->and($row['Class'])->toBe('Class VI')
        ->and($row['Parent ID'])->toBe('SPH-PAR-00001')
        ->and($row['Father name'])->toBe('Subodh Das')
        ->and($row['Father mobile'])->toBe('9804349062')
        ->and($row['Father occupation'])->toBe('Service')
        ->and($row['Mother name'])->toBe('Ranu Das')
        ->and($row['State'])->toBe('West Bengal')
        ->and($row['Brothers and sisters'])->toBe('Tamal Das (SPH-00002)')
        // Masked, as on every screen.
        ->and($row['Aadhaar (masked)'])->not->toContain('12341234');
});

it('downloads an Excel file of the students the filters leave', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->set('class', $this->seven->id)
        ->call('export')
        ->assertFileDownloaded('students-'.now()->format('Y-m-d').'.xlsx');
});

it('offers the export only to a role given it', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    Livewire::actingAs($teacher)
        ->test(StudentList::class)
        ->assertDontSee('Export to Excel')
        ->call('export')
        ->assertForbidden();

    Livewire::actingAs($this->admin)
        ->test(StudentList::class)
        ->assertSee('Export to Excel');
});

it('marks the columns the admission form requires, and still reads them back', function () {
    $export = app(StudentExportService::class);
    $file = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
    Sheet::write($file, 'Students', $export->headings(), [], $export->requiredPositions());
    $header = iterator_to_array(Sheet::rows($file), false)[0];
    @unlink($file);

    expect($header)->toContain('First name *', 'Class *', 'Father mobile *', 'Admission no', 'Section')
        ->and($header)->not->toContain('Admission no *', 'Section *')
        ->and(array_values(Sheet::columnsOf($header, $export->labels(), $export->headings())))
        ->toBe($export->labels());
});
