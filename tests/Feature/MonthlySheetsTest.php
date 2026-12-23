<?php

use App\Livewire\Exams\MonthlySheets;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/*
| Exam reports -> Academic sheet and Activity sheet: monthly sheets a class
| teacher fills by hand, a page a section.
|
| Class XI, sections Science and Commerce. English (theory) is taught in
| both, Physics only in Science, Accountancy only in Commerce; Physics also
| has a practical subject of the same name, and Art is graded - neither is a
| column of its own.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);

    $this->eleven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'XI', 'name' => 'XI', 'sequence' => 110]);
    $this->science = Section::create(['school_id' => $this->school->id, 'name' => 'Science']);
    $this->commerce = Section::create(['school_id' => $this->school->id, 'name' => 'Commerce']);
    $structure->assignSection($this->eleven, $this->science);
    $structure->assignSection($this->eleven, $this->commerce);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English Core', 'type' => 'THEORY']);
    $this->physics = $subject(['code' => 'PHY-TH', 'name' => 'Physics', 'type' => 'THEORY']);
    $this->physicsPr = $subject(['code' => 'PHY-PR', 'name' => 'Physics', 'type' => 'PRACTICAL']);
    $this->accounts = $subject(['code' => 'ACC', 'name' => 'Accountancy', 'type' => 'THEORY']);
    $this->art = $subject(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

    foreach ([$this->english, $this->physics, $this->physicsPr, $this->accounts, $this->art] as $s) {
        $structure->assignSubject($this->eleven, $s);
    }

    $structure->limitSubjectToSections($this->eleven, $this->physics, [$this->science->id], $this->session->id);
    $structure->limitSubjectToSections($this->eleven, $this->accounts, [$this->commerce->id], $this->session->id);

    $enrol = function (string $name, Section $section, int $roll) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Test']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eleven->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);
    };

    $enrol('Bina', $this->science, 2);
    $enrol('Asha', $this->science, 1);
    $enrol('Chitra', $this->commerce, 1);

    $this->principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    $this->sheet = fn (string $kind, array $params = []) => route('exams.reports.monthly', ['kind' => $kind] + $params + [
        'class' => $this->eleven->id, 'section' => $this->science->id, 'month' => '2026-12',
    ]);
});

it('prints the academic sheet: the section’s theory subjects, a learning outcome box each, roll order', function () {
    $html = $this->actingAs($this->principal)->get(($this->sheet)('academic', ['html' => 1]))->assertOk()->getContent();

    expect($html)->toContain('Academics for the month of December 2026')->toContain('Class : XI - Science')
        ->toContain('English Core')->toContain('Physics')->toContain('Learning outcome')->toContain('Remarks')
        ->toContain('Name of activity')
        // Commerce's subject, the graded one, and Physics only once.
        ->not->toContain('Accountancy')->not->toContain('Art Education')
        ->and(substr_count($html, '>Physics<'))->toBe(1)
        // Roll order: Asha (1) before Bina (2).
        ->and(strpos($html, 'Asha Test'))->toBeLessThan(strpos($html, 'Bina Test'))
        ->and($html)->not->toContain('Chitra Test');
});

it('prints a page a section for the whole class, each with its own subjects', function () {
    $html = $this->actingAs($this->principal)->get(($this->sheet)('academic', ['section' => 0, 'html' => 1]))->assertOk()->getContent();

    expect($html)->toContain('Class : XI - Science')->toContain('Class : XI - Commerce')
        ->toContain('Accountancy')->toContain('Chitra Test');
});

it('prints the activity sheet from the activity areas, the ticked ones only when some are', function () {
    $html = $this->actingAs($this->principal)->get(($this->sheet)('activity', ['html' => 1]))->assertOk()->getContent();

    expect($html)->toContain('Co-scholastic activities for life skills : December 2026')
        ->toContain('Competition')->toContain('Vocational courses')->toContain('Life skills');

    $assembly = app(LookupCatalogue::class)->id('activity_area', 'ASSEMBLY');
    $html = $this->actingAs($this->principal)->get(($this->sheet)('activity', ['picked' => [$assembly], 'html' => 1]))->assertOk()->getContent();

    expect($html)->toContain('Assembly')->not->toContain('Competition');
});

it('leaves out an activity area the school switched off', function () {
    Lookup::query()->where(['type' => 'activity_area', 'code' => 'COMPETITION'])->update(['is_active' => false]);
    app(LookupCatalogue::class)->forget();

    $html = $this->actingAs($this->principal)->get(($this->sheet)('activity', ['html' => 1]))->assertOk()->getContent();

    expect($html)->not->toContain('Competition')->toContain('Assembly');
});

it('downloads the sheet as Excel with the name of activity row first', function () {
    $response = $this->actingAs($this->principal)->get(($this->sheet)('academic', ['format' => 'xlsx']))->assertOk();

    $file = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
    file_put_contents($file, $response->streamedContent());
    $reader = new XlsxReader;
    $reader->open($file);
    $rows = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
        break;
    }

    $reader->close();
    @unlink($file);

    $at = collect($rows)->search(fn ($r) => ($r[0] ?? null) === 'Sr. No.');
    expect($at)->not->toBeFalse()
        ->and($rows[$at])->toContain('English Core - Learning outcome')->toContain('Remarks')
        ->and($rows[$at + 1][1])->toBe('Name of activity')
        ->and($rows[$at + 2][1])->toBe('Asha Test');
});

it('refuses a month outside the session, in words', function () {
    $this->actingAs($this->principal)->get(($this->sheet)('academic', ['month' => '2025-12']))
        ->assertStatus(422)->assertSee('Pick a month of the session');
});

it('picks class, then section, then the month, and opens the sheet', function () {
    $page = Livewire\Livewire::actingAs($this->principal)->test(MonthlySheets::class, ['kind' => 'academic'])
        ->assertSet('month', '2026-12')
        ->assertSee('Academic sheet');

    expect($page->viewData('open'))->toBeNull();

    $page->set('classId', $this->eleven->id)->set('sectionId', $this->science->id);

    expect($page->viewData('columnOptions'))->toBe([$this->english->id => 'English Core', $this->physics->id => 'Physics'])
        ->and($page->viewData('open'))->toContain('/exams/reports/monthly/academic')->toContain('month=2026-12');

    // A new class empties the section.
    $page->set('sectionId', $this->commerce->id)->set('classId', $this->eleven->id);
    expect($page->get('sectionId'))->toBeNull();

    Livewire\Livewire::actingAs($this->principal)->test(MonthlySheets::class, ['kind' => 'activity'])
        ->assertSee('Activity sheet')->assertSee('Competition');
});
