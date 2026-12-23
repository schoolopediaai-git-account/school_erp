<?php

use App\Livewire\Reports\StudentClassWiseReport;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\AttendanceService;
use App\Services\BoardProfileService;
use App\Services\Reports\Breakdowns\AttendanceBreakdown;
use App\Services\Reports\Breakdowns\Breakdowns;
use App\Services\Reports\StudentBreakdownService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Navigation\Menu;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/*
| Reports -> Students · class-wise: the students on this session's roll split
| by one detail of Incomplete data, class by class, then section by section,
| then the students behind a count.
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

    $this->tushar = $admit([]);                                                                    // VI A, boy
    $this->asha = $admit(['first_name' => 'Asha', 'last_name' => 'Roy', 'gender' => null,
        'father_name' => 'Ravi Roy', 'father_mobile' => '9804349072', 'mother_name' => 'Mita Roy']);   // VI A, gender blank
    $this->kabir = $admit(['first_name' => 'Kabir', 'last_name' => 'Rao', 'section_id' => $this->b->id,
        'father_name' => 'Anil Rao', 'father_mobile' => '9804349070', 'mother_name' => 'Uma Rao']);    // VI B, boy
    $this->meera = $admit(['first_name' => 'Meera', 'last_name' => 'Sen', 'school_class_id' => $this->seven->id, 'gender' => 'F',
        'father_name' => 'Amit Sen', 'father_mobile' => '9804349071', 'mother_name' => 'Rita Sen']);   // VII A, girl

    $this->male = (string) app(LookupCatalogue::class)->id('gender', 'M');
    $this->female = (string) app(LookupCatalogue::class)->id('gender', 'F');
});

it('counts the students class by class for each gender, with Not filled', function () {
    $service = app(StudentBreakdownService::class);

    expect($service->counts($this->admin, 'gender', null, null, 'class'))->toEqual([
        $this->six->id => [$this->male => 2, 'blank' => 1],
        $this->seven->id => [$this->female => 1],
    ]);

    // Every gender of the school's list, by its own label, Not filled last.
    $values = $service->values('gender');
    $catalogue = app(LookupCatalogue::class);
    expect($values[$this->male])->toBe($catalogue->label((int) $this->male))
        ->and($values[$this->female])->toBe($catalogue->label((int) $this->female))
        ->and(array_key_last($values))->toBe('blank')
        ->and(count($values))->toBe(count($catalogue->options('gender')) + 1);

    Livewire::actingAs($this->admin)
        ->test(StudentClassWiseReport::class)
        ->assertOk()
        ->assertViewHas('groups', [$this->six->id => 'Class VI', $this->seven->id => 'Class VII'])
        ->assertViewHas('grand', 4)
        ->assertViewHas('barSpec', function (array $spec) {
            $series = collect($spec['series'])->keyBy('id');

            return $spec['unit'] === 'count' && $spec['palette'] === 'categorical'
                && $spec['categories'] === ['VI', 'VII']
                && $spec['ids'] === [$this->six->id, $this->seven->id]
                && $series[$this->male]['data'] === [2, 0]
                && $series[$this->female]['data'] === [0, 1]
                && $series['blank']['data'] === [1, 0] && $series['blank']['muted'] === true
                && $series[$this->male]['stack'] === 'all';
        })
        ->assertSee('Not filled')
        ->assertSee($catalogue->label((int) $this->female));
});

it('offers only details that split a class into groups', function () {
    expect(array_keys(StudentBreakdownService::details()))->toBe([
        'gender', 'category', 'religion', 'mother_tongue', 'admission_type', 'stream', 'house', 'blood_group',
    ]);

    // A detail that is only ever filled in or not is not a split: back to gender.
    foreach (['aadhaar', 'rte', 'photo', 'dob'] as $detail) {
        Livewire::actingAs($this->admin)
            ->withQueryParams(['report' => 'details', 'f' => ['detail' => $detail]])
            ->test(StudentClassWiseReport::class)
            ->assertSet('report', 'details')
            ->assertSet('f', ['detail' => 'gender']);
    }
});

it('opens a class as a section-by-section breakup and a donut', function () {
    $page = Livewire::actingAs($this->admin)
        ->test(StudentClassWiseReport::class)
        ->call('chartClick', 'by-class', $this->six->id, null)
        ->assertSet('class', $this->six->id)
        ->assertSet('value', '')
        ->assertViewHas('groups', [$this->a->id => 'A', $this->b->id => 'B'])
        ->assertViewHas('counts', [
            $this->a->id => [$this->male => 1, 'blank' => 1],
            $this->b->id => [$this->male => 1],
        ])
        ->assertViewHas('donutSpec', fn (array $spec) => $spec['ids'] === [$this->male, 'blank']
            && $spec['series'][0]['data'] === [2, 1]
            && $spec['series'][0]['muted'] === [false, true])
        ->assertSee('Section by section');

    // A section from the dropdown narrows it; a crumb goes back to every class.
    $page->set('section', $this->b->id)
        ->assertViewHas('counts', [$this->b->id => [$this->male => 1]])
        ->call('back', 'all')
        ->assertSet('class', null)->assertSet('section', null);
});

it('lists exactly the students behind a count', function () {
    // A bar segment of a class: VI's boys.
    Livewire::actingAs($this->admin)
        ->test(StudentClassWiseReport::class)
        ->call('chartClick', 'by-class', $this->six->id, $this->male)
        ->assertSet('class', $this->six->id)
        ->assertSet('value', $this->male)
        ->assertViewHas('students', fn ($list) => collect($list->items())->pluck('id')->all() === [$this->tushar->id, $this->kabir->id])
        ->assertSee('Tushar')->assertSee('Kabir')->assertDontSee('Asha')->assertDontSee('Meera')
        // The donut's Not filled slice of VI.
        ->call('back', 'class')
        ->call('chartClick', 'breakup', 'blank', null)
        ->assertSet('value', 'blank')
        ->assertSee('Asha')->assertDontSee('Kabir');

    // From the URL, a value the detail does not have is dropped.
    Livewire::actingAs($this->admin)
        ->withQueryParams(['f' => ['detail' => 'gender'], 'value' => 'filled'])
        ->test(StudentClassWiseReport::class)
        ->assertSet('value', '');

    // The totals row: every girl, in every class.
    Livewire::actingAs($this->admin)
        ->test(StudentClassWiseReport::class)
        ->call('openValue', $this->female)
        ->assertSet('class', null)
        ->assertSee('Meera')->assertDontSee('Tushar');
});

it('keeps class and section but clears the value when the detail changes', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentClassWiseReport::class)
        ->call('openClass', $this->six->id, $this->male)
        ->set('f.detail', 'category')
        ->assertSet('f', ['detail' => 'category'])
        ->assertSet('class', $this->six->id)
        ->assertSet('value', '')
        ->assertViewHas('columns', fn (array $columns) => count($columns) > 1 && array_key_last($columns) === 'blank'
            && in_array('General', $columns, true));
});

it('counts only live students on this session’s roll', function () {
    $left = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Left', 'status' => 'TRANSFERRED']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $left->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'status' => 'LEFT']);

    $inactive = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Idle', 'status' => 'INACTIVE']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $inactive->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE']);

    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $lastYear = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Past', 'status' => 'ACTIVE']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $old->id, 'student_id' => $lastYear->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE']);

    $counts = app(StudentBreakdownService::class)->counts($this->admin, 'gender', null, null, 'class');

    expect(array_sum($counts[$this->six->id]))->toBe(3)
        ->and(array_sum($counts[$this->seven->id]))->toBe(1);
});

it('shows a teacher only the classes and sections they teach', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'class_teacher')->value('id')]);
    UserAbility::create(['user_id' => $teacher->id, 'ability' => 'students.incomplete', 'granted' => true]);
    app(RoleAbilities::class)->forget();
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    Livewire::actingAs($teacher)
        ->test(StudentClassWiseReport::class)
        ->assertOk()
        ->assertViewHas('groups', [$this->six->id => 'Class VI'])
        ->assertViewHas('counts', [$this->six->id => [$this->male => 1, 'blank' => 1]])
        // Class VII is not theirs: a click on it is ignored.
        ->call('openClass', $this->seven->id)
        ->assertSet('class', null)
        ->call('openValue', $this->male)
        ->assertSee('Tushar')->assertDontSee('Kabir');

    Livewire::actingAs($teacher)
        ->withQueryParams(['class' => $this->seven->id])
        ->test(StudentClassWiseReport::class)
        ->assertSet('class', null);
});

it('is never a parent’s page, and turns away anybody without Incomplete data', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    Guardian::query()->where('family_id', $this->tushar->family_id)->first()->update(['user_id' => $parent->id]);
    UserAbility::create(['user_id' => $parent->id, 'ability' => 'students.incomplete', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($parent)->test(StudentClassWiseReport::class)->assertForbidden();

    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->actingAs($teacher)->get(route('reports.students.classwise'))->assertForbidden();
    Livewire::actingAs($teacher)->test(StudentClassWiseReport::class)->assertForbidden();

    $this->actingAs($this->admin)->get(route('reports.students.classwise'))
        ->assertOk()->assertSee('Students · class-wise');
});

it('is on the Reports menu, with a Show me how', function () {
    $entry = collect(Menu::sections()[__('Reports')])->firstWhere('route', 'reports.students.classwise');

    expect($entry)->not->toBeNull()
        ->and($entry['ability'])->toBe('students.incomplete')
        ->and($entry['ready'])->toBeTrue()
        ->and(route('reports.students.classwise', absolute: false))->toBe('/reports/students/class-wise');

    $page = Livewire::actingAs($this->admin)->test(StudentClassWiseReport::class);
    $html = $page->html();

    expect($html)->toContain('Show me how')->toContain('wire:key="guide-reports-students-classwise"');

    foreach ($page->viewData('guide') as $step) {
        if (isset($step['target'])) {
            preg_match('/^\[data-guide="([a-z-]+)"\]$/', $step['target'], $m);
            expect($html)->toContain('data-guide="'.$m[1].'"');
        }
    }
});

// ------------------------------------------------------------ report kinds

/**
 * September attendance: Tushar 10 of 10 (100%), Asha 8 of 10 (80%), Kabir
 * 6 present, a half day and 3 absent (65%); Meera never marked.
 */
function markSeptember(): void
{
    $marks = [
        test()->tushar->id => array_fill(1, 10, 'P'),
        test()->asha->id => array_fill(1, 8, 'P') + [9 => 'A', 10 => 'A'],
        test()->kabir->id => array_fill(1, 6, 'P') + [7 => 'H', 8 => 'A', 9 => 'A', 10 => 'A'],
    ];

    foreach ($marks as $studentId => $days) {
        $enrollment = Enrollment::query()->where('student_id', $studentId)->firstOrFail();

        foreach ($days as $day => $status) {
            StudentAttendance::create([
                'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
                'student_id' => $studentId, 'enrollment_id' => $enrollment->id,
                'school_class_id' => $enrollment->school_class_id, 'section_id' => $enrollment->section_id,
                'date' => sprintf('2026-09-%02d', $day), 'status' => $status,
            ]);
        }
    }
}

it('lists the reports in order and falls back to Student details for an unknown one', function () {
    $keys = array_keys(Breakdowns::all());

    expect(array_slice($keys, 0, 2))->toBe(['details', 'attendance'])
        ->and(array_values(array_intersect(array_keys(Breakdowns::KINDS), $keys)))->toBe($keys);

    Livewire::actingAs($this->admin)
        ->withQueryParams(['report' => 'nonsense', 'f' => ['from' => 'x']])
        ->test(StudentClassWiseReport::class)
        ->assertSet('report', 'details')
        ->assertSet('f', ['detail' => 'gender'])
        ->assertSee('Student details');
});

it('still opens an old detail= link as Student details', function () {
    Livewire::actingAs($this->admin)
        ->withQueryParams(['detail' => 'category'])
        ->test(StudentClassWiseReport::class)
        ->assertSet('report', 'details')
        ->assertSet('f', ['detail' => 'category'])
        ->assertSet('detail', '')
        ->assertViewHas('columns', fn (array $columns) => in_array('General', $columns, true));
});

it('cleans report filters: a select must be an option, a date a real date', function () {
    $attendance = Breakdowns::get('attendance');

    expect(Breakdowns::clean($attendance, ['from' => '2026-09-01', 'to' => '2026-02-30', 'junk' => '1']))
        ->toBe(['from' => '2026-09-01', 'to' => $attendance->defaults()['to']])
        ->and($attendance->defaults())->toBe(['from' => '2026-04-01', 'to' => now()->toDateString()])
        ->and(Breakdowns::clean(Breakdowns::get('details'), ['detail' => 'house']))->toBe(['detail' => 'house'])
        ->and(Breakdowns::clean(Breakdowns::get('details'), ['detail' => ['x']]))->toBe(['detail' => 'gender']);
});

it('bands each student by attendance, with the same arithmetic as the attendance report', function () {
    markSeptember();
    $kind = app(AttendanceBreakdown::class);
    $filters = ['from' => '2026-09-01', 'to' => '2026-09-30'];

    expect($kind->values($filters))->toBe([
        'good' => '90% and above', 'ok' => '75% to 89%', 'low' => 'Below 75%', 'none' => 'No attendance marked',
    ])->and($kind->mutedValues())->toBe(['none']);

    // Class by class, then section by section.
    expect($kind->counts($this->admin, $filters, null, null, 'class'))->toEqual([
        $this->six->id => ['good' => 1, 'ok' => 1, 'low' => 1],
        $this->seven->id => ['none' => 1],
    ])->and($kind->counts($this->admin, $filters, $this->six->id, null, 'section'))->toEqual([
        $this->a->id => ['good' => 1, 'ok' => 1],
        $this->b->id => ['low' => 1],
    ]);

    // The attendance report's own figures agree.
    $report = app(AttendanceService::class)->studentTotals(Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'))
        ->mapWithKeys(fn ($row) => [$row['student']->id => $row['percent']])->all();
    expect($report)->toEqual([$this->tushar->id => 100.0, $this->asha->id => 80.0, $this->kabir->id => 65.0]);

    // The list and its columns.
    $low = $kind->students($this->admin, $filters, 'low', null, null)->get();
    expect($low->pluck('id')->all())->toBe([$this->kabir->id])
        ->and($kind->listColumns($filters, $low))->toBe([
            'Days present' => [$this->kabir->id => '6.5'],
            'Days marked' => [$this->kabir->id => '10'],
            'Attendance %' => [$this->kabir->id => '65%'],
        ])
        ->and($kind->students($this->admin, $filters, 'none', null, null)->get()->pluck('id')->all())->toBe([$this->meera->id])
        ->and($kind->students($this->admin, $filters, 'bogus', null, null)->count())->toBe(0);

    // Only the days between the dates count: from the 9th, Asha is 0 of 2.
    expect($kind->counts($this->admin, ['from' => '2026-09-09', 'to' => '2026-09-30'], null, null, 'class')[$this->six->id])
        ->toEqual(['good' => 1, 'low' => 2]);
});

it('takes the attendance line from the board profile when the school has set one', function () {
    markSeptember();
    app(BoardProfileService::class)->save([
        'board' => $this->school->fresh()->board_id,
        'effective_from' => '2026-04-01',
        'reference' => 'Test circular',
        'rules' => ['min_attendance' => 85],
    ]);

    $kind = app(AttendanceBreakdown::class);
    $filters = ['from' => '2026-09-01', 'to' => '2026-09-30'];

    expect($kind->threshold())->toBe(85)
        ->and($kind->values($filters))->toBe([
            'good' => '90% and above', 'ok' => '85% to 89%', 'low' => 'Below 85%', 'none' => 'No attendance marked',
        ])
        // Asha's 80% is now below the line.
        ->and($kind->counts($this->admin, $filters, null, null, 'class')[$this->six->id])->toEqual(['good' => 1, 'low' => 2]);
});

it('switches to Attendance from the URL and the dropdown, keeping class and section', function () {
    markSeptember();

    Livewire::actingAs($this->admin)
        ->withQueryParams(['report' => 'attendance', 'f' => ['from' => '2026-09-01', 'to' => '2026-09-30']])
        ->test(StudentClassWiseReport::class)
        ->assertSet('report', 'attendance')
        ->assertSet('f', ['from' => '2026-09-01', 'to' => '2026-09-30'])
        ->assertViewHas('what', 'Attendance, 01/09/2026 – 30/09/2026')
        ->assertSee('Attendance, 01/09/2026 – 30/09/2026, class by class')
        ->assertViewHas('barSpec', function (array $spec) {
            $series = collect($spec['series'])->keyBy('id');

            return $series['good']['data'] === [1, 0] && $series['low']['data'] === [1, 0]
                && $series['none']['data'] === [0, 1] && $series['none']['muted'] === true
                && $series['none']['name'] === 'No attendance marked';
        })
        // Down to VI's low band: Kabir, with his days.
        ->call('chartClick', 'by-class', $this->six->id, 'low')
        ->assertSet('value', 'low')
        ->assertSee('Kabir')->assertDontSee('Tushar')
        ->assertSee('Days present')->assertSee('6.5')->assertSee('65%');

    // The dropdown: a new report starts from its own defaults, no value, same class.
    Livewire::actingAs($this->admin)
        ->test(StudentClassWiseReport::class)
        ->call('openClass', $this->six->id, $this->male)
        ->set('report', 'attendance')
        ->assertSet('class', $this->six->id)
        ->assertSet('value', '')
        ->assertSet('f', ['from' => '2026-04-01', 'to' => now()->toDateString()])
        ->assertViewHas('donutSpec', fn (array $spec) => $spec['ids'] === ['good', 'ok', 'low'] && $spec['series'][0]['data'] === [1, 1, 1])
        // A date outside the session is pulled back into it.
        ->set('f.from', '2020-01-01')
        ->assertViewHas('counts', fn (array $counts) => array_sum(array_map('array_sum', $counts)) === 3)
        // Back to Student details: gender again.
        ->set('report', 'details')
        ->assertSet('f', ['detail' => 'gender']);
});

it('exports the class-by-class table to Excel with its totals, and every student of an open number', function () {
    $catalogue = app(LookupCatalogue::class);
    $maleLabel = $catalogue->label((int) $this->male);
    $femaleLabel = $catalogue->label((int) $this->female);
    $this->tushar->forceFill(['is_rte' => true])->save();

    // Every class, with the current filters: one row a class, then Total.
    $page = Livewire::actingAs($this->admin)
        ->test(StudentClassWiseReport::class)
        ->assertSee('Export to Excel')
        ->call('export')
        ->assertFileDownloaded();

    expect((string) data_get($page->effects, 'download.name'))->toStartWith('students-class-wise-')->toEndWith('.xlsx');

    $file = downloadedWorkbook($page);
    $sheets = workbookSheets($file);
    @unlink($file);

    $table = $sheets['Classes'];
    $heading = $table[0];
    $m = array_search($maleLabel, $heading, true);
    $f = array_search($femaleLabel, $heading, true);
    $blank = array_search('Not filled', $heading, true);
    $total = count($heading) - 1;

    expect($heading[0])->toBe('Class')
        ->and($heading[$total])->toBe('Total')
        ->and($m)->not->toBeFalse()->and($f)->not->toBeFalse()->and($blank)->not->toBeFalse()
        ->and($table)->toHaveCount(4)
        ->and($table[1][0])->toBe('Class VI')
        ->and($table[1][$m])->toEqual(2)->and($table[1][$blank])->toEqual(1)->and($table[1][$total])->toEqual(3)
        ->and($table[2][0])->toBe('Class VII')
        ->and($table[2][$f])->toEqual(1)->and($table[2][$total])->toEqual(1)
        ->and($table[3][0])->toBe('Total')
        ->and($table[3][$m])->toEqual(2)->and($table[3][$f])->toEqual(1)->and($table[3][$blank])->toEqual(1)
        ->and($table[3][$total])->toEqual(4)
        ->and($sheets)->not->toHaveKey('Students')
        ->and($sheets)->toHaveKey('Filters');

    // A number opened: the class's sections, and the students behind it.
    $page = Livewire::actingAs($this->admin)
        ->test(StudentClassWiseReport::class)
        ->call('chartClick', 'by-class', $this->six->id, $this->male)
        ->call('export')
        ->assertFileDownloaded();

    $file = downloadedWorkbook($page);
    $sheets = workbookSheets($file);
    @unlink($file);

    $sections = $sheets['Sections'];
    expect($sections[0][0])->toBe('Section')
        ->and(array_column($sections, 0))->toBe(['Section', 'A', 'B', 'Total'])
        ->and($sections[3][count($sections[0]) - 1])->toEqual(3);

    $students = $sheets['Students'];
    expect(array_slice($students[0], 0, 7))->toBe(['Student', 'Admission no', 'RTE', 'Class', 'Section', 'Roll no', 'Group'])
        ->and($students)->toHaveCount(3)
        ->and(array_column($students, 0))->toBe(['Student', 'Tushar Das', 'Kabir Rao'])
        ->and($students[1][2])->toBe('Yes')
        ->and($students[2][2])->toBe('No')
        ->and($students[1][3])->toBe('Class VI')
        ->and([$students[1][4], $students[2][4]])->toBe(['A', 'B'])
        ->and($students[1][6])->toBe($maleLabel);
});

it('refuses the Excel file without Incomplete data', function () {
    $page = Livewire::actingAs($this->admin)->test(StudentClassWiseReport::class);

    Gate::before(fn ($user, string $ability) => $ability === 'students.incomplete' ? false : null);

    $page->call('export')->assertNoFileDownloaded()->assertDispatched('toast');
});
