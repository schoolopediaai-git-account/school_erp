<?php

use App\Livewire\Reports\StudentAttendanceReports;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| Picking a class, and then its section.
|
| Several screens are drawn for one class-section and hold it as a single
| "3-7". One dropdown of every combination is forty-eight entries in a school
| of twelve classes; two dropdowns are twelve and four. The value stays one
| string, so everything that reads it - a CSV name, a drill-in, the URL - is
| untouched, and these tests hold that line.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);

    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    // Class VI runs two sections, Class VII runs one.
    foreach ([[$this->six, $this->a], [$this->six, $this->b], [$this->seven, $this->a]] as [$class, $section]) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'category_code' => 'GEN']);

        Enrollment::create([
            'school_id' => $this->school->id,
            'academic_session_id' => $this->session->id,
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'section_id' => $section->id,
            'status' => 'ACTIVE',
        ]);
    }
});

function reports(array $query = []): Testable
{
    return Livewire::actingAs(test()->user)->withQueryParams($query)->test(StudentAttendanceReports::class);
}

it('offers the classes and the sections as two lists', function () {
    $screen = reports();

    // Both dropdowns are drawn from the one map the screen already had.
    $screen->assertSee('Class')->assertSee('Section');

    expect($screen->instance()->classSectionOptions('for'))
        ->toHaveKey($this->six->id.'-'.$this->a->id)
        ->toHaveKey($this->six->id.'-'.$this->b->id);
});

it('takes the first section of the class that was chosen', function () {
    $screen = reports()->call('pickClass', 'for', (string) $this->seven->id);

    expect($screen->get('for'))->toBe($this->seven->id.'-'.$this->a->id);

    $screen->call('pickClass', 'for', (string) $this->six->id);

    expect($screen->get('for'))->toBe($this->six->id.'-'.$this->a->id);
});

it('takes the section that was chosen', function () {
    $wanted = $this->six->id.'-'.$this->b->id;

    expect(reports()->call('pickSection', 'for', $wanted)->get('for'))->toBe($wanted);
});

it('refuses a class or a section the screen does not offer', function () {
    $screen = reports();
    $was = $screen->get('for');

    $screen->call('pickClass', 'for', '9999')->assertSet('for', $was);
    $screen->call('pickSection', 'for', '9999-1')->assertSet('for', $was);
    // Nor a property of its own it never offered a list for.
    $screen->call('pickClass', 'report', (string) $this->six->id)->assertSet('report', 'month');
});

it('keeps “every section” at the top of the class list on the year report', function () {
    $screen = reports(['report' => 'year'])->assertSet('scope', 'all');

    expect($screen->instance()->classSectionOptions('scope'))->toHaveKey('all');

    // Chosen as it stands, rather than being read as a class.
    $screen->call('pickClass', 'scope', (string) $this->six->id);
    expect($screen->get('scope'))->toBe($this->six->id.'-'.$this->a->id);

    $screen->call('pickClass', 'scope', 'all')->assertSet('scope', 'all');
});

it('goes through the screen’s own setter, so its rules still run', function () {
    // setScope also moves the month report to the section being looked at.
    $key = $this->six->id.'-'.$this->b->id;

    reports(['report' => 'year'])
        ->call('pickSection', 'scope', $key)
        ->assertSet('scope', $key)
        ->assertSet('for', $key);
});

it('leaves the value a single string, so what reads it is untouched', function () {
    $key = $this->six->id.'-'.$this->b->id;

    $screen = reports()->call('pickSection', 'for', $key);

    // One string, the same shape the URL and every reader of it expect.
    expect($screen->get('for'))->toBeString()->toBe($key);
    expect($screen->instance()->classSectionOptions('for'))->toHaveKey($key);
});
