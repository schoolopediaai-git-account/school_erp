<?php

use App\Livewire\FrontDesk\VisitorReport;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Models\Visitor;
use App\Services\VisitorReportService;
use App\Services\VisitorService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Navigation\Menu;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Front desk -> Visitor report (gate visitor, owner 2026-11-11): the filters
| (dates, visitor type, purpose, staff met, class + section on the day of
| the visit, inside or out), the four figures, the RTE badge on a child,
| Excel (no print), and who may open it - the desk, not the gate.
|
| The clock is pinned to Wednesday 11 November 2026, 17:00 IST.
*/

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-11 17:00:00'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-11 17:00:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->classV = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->sectionA = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->sectionB = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->classV->sections()->attach($this->sectionA->id, ['is_active' => true, 'school_id' => $this->school->id]);
    $this->classV->sections()->attach($this->sectionB->id, ['is_active' => true, 'school_id' => $this->school->id]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->user = fn (string $role) => User::factory()->create(['role_id' => Role::query()->where('code', $role)->value('id')]);
    $this->desk = ($this->user)('receptionist');
    $this->actingAs($this->desk);

    $this->riya = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Riya', 'last_name' => 'Sharma', 'is_rte' => true]);
    $this->aman = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Aman', 'last_name' => 'Gupta', 'is_rte' => false]);
    foreach ([[$this->riya, $this->sectionA, '7'], [$this->aman, $this->sectionB, '3']] as [$student, $section, $roll]) {
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->classV->id, 'section_id' => $section->id, 'status' => 'ACTIVE', 'roll_no' => $roll,
        ]);
    }

    $this->asha = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $this->ravi = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ravi', 'last_name' => 'Das', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);

    $visit = fn (array $over) => app(VisitorService::class)->checkIn([
        'name' => 'Someone', 'mobile' => '', 'people_count' => 1, 'visitor_type' => 'GUEST', 'purpose' => 'MEETING',
        'visited_on' => '2026-11-11', 'in_time' => '10:00', 'out_time' => '', 'note' => '', ...$over,
    ], $this->desk, VisitorService::VIA_DESK);

    // Riya's mother, 10:00-10:30, met Asha.
    $visit(['name' => 'Mrs Sharma', 'visitor_type' => 'PARENT', 'purpose' => 'PARENT_MEETING', 'meet_staff_id' => $this->asha->id,
        'class_id' => $this->classV->id, 'section_id' => $this->sectionA->id, 'student_id' => $this->riya->id, 'out_time' => '10:30', 'people_count' => 2,
        'note' => 'Report card']);
    // Aman's father, still inside, met Ravi.
    $visit(['name' => 'Mr Gupta', 'visitor_type' => 'PARENT', 'purpose' => 'PARENT_MEETING', 'meet_staff_id' => $this->ravi->id,
        'class_id' => $this->classV->id, 'section_id' => $this->sectionB->id, 'student_id' => $this->aman->id, 'in_time' => '11:00']);
    // A courier, 12:00-13:30.
    $visit(['name' => 'Courier Boy', 'visitor_type' => 'VENDOR', 'purpose' => 'DELIVERY', 'in_time' => '12:00', 'out_time' => '13:30']);
    // Last month: outside this month's range.
    $visit(['name' => 'October Guest', 'visited_on' => '2026-10-05', 'in_time' => '09:00', 'out_time' => '09:10']);
});

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('lists this month’s visits with the four figures on top', function () {
    Livewire::test(VisitorReport::class)
        ->assertSet('from', '2026-11-01')
        ->assertSet('to', '2026-11-11')
        ->assertViewHas('summary', ['visitors' => 3, 'people' => 4, 'inside' => 1, 'average_minutes' => 60])
        ->assertSee('Mrs Sharma')
        ->assertSee('Courier Boy')
        ->assertDontSee('October Guest')
        // The child: class-section, roll and the RTE badge.
        ->assertSee('Riya Sharma')
        ->assertSee('Class V - A')
        ->assertSee('Roll 7')
        ->assertSeeHtml('data-rte')
        ->assertSee('Vendor / Delivery')
        ->assertSee('Asha Rao')
        ->assertSee('Report card')
        ->assertSee('1 h');
});

it('narrows by dates, type, purpose, staff, class and section, and inside or out', function () {
    $page = Livewire::test(VisitorReport::class);

    $page->set('from', '2026-10-01')->assertSee('October Guest')->assertViewHas('summary', fn ($s) => $s['visitors'] === 4);
    $page->call('clearFilters')->assertDontSee('October Guest');

    $page->set('type', 'PARENT')->assertSee('Mrs Sharma')->assertSee('Mr Gupta')->assertDontSee('Courier Boy');
    $page->set('type', '')->set('purpose', 'DELIVERY')->assertSee('Courier Boy')->assertDontSee('Mrs Sharma');
    $page->set('purpose', '')->set('staff', $this->ravi->id)->assertSee('Mr Gupta')->assertDontSee('Mrs Sharma');

    $page->set('staff', null)->set('class', $this->classV->id)
        ->assertSee('Mrs Sharma')->assertSee('Mr Gupta')->assertDontSee('Courier Boy')
        ->set('section', $this->sectionB->id)
        ->assertSee('Mr Gupta')->assertDontSee('Mrs Sharma');

    // A new class always empties the section.
    $page->set('class', null)->assertSet('section', null);

    $page->set('status', 'inside')->assertSee('Mr Gupta')->assertDontSee('Courier Boy')
        ->assertViewHas('summary', fn ($s) => $s['visitors'] === 1 && $s['inside'] === 1 && $s['average_minutes'] === null);
    $page->set('status', 'out')->assertDontSee('Mr Gupta')->assertSee('Courier Boy');

    // Nonsense in the address is dropped, not obeyed.
    Livewire::withQueryParams(['type' => 'NOPE', 'from' => '2026-13-45', 'status' => 'gone'])
        ->test(VisitorReport::class)
        ->assertSet('type', '')
        ->assertSet('from', '2026-11-01')
        ->assertSet('status', '');

    // Nothing matches: says so.
    Livewire::test(VisitorReport::class)->set('type', 'OFFICIAL')->assertSee('No visitor matches these dates and filters.');
});

it('puts a child in the class they were in on the day of the visit', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $classIV = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IV', 'name' => 'Class IV', 'sequence' => 40]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $old->id, 'student_id' => $this->riya->id,
        'school_class_id' => $classIV->id, 'section_id' => $this->sectionA->id, 'status' => 'ACTIVE', 'roll_no' => '12',
    ]);
    Visitor::query()->create([
        'school_id' => $this->school->id, 'name' => 'Last March', 'people_count' => 1,
        'visitor_type_id' => app(LookupCatalogue::class)->id('visitor_type', 'PARENT'),
        'purpose_id' => app(LookupCatalogue::class)->id('visit_purpose', 'MEETING'),
        'student_id' => $this->riya->id, 'visited_on' => '2026-03-10', 'in_at' => '2026-03-10 10:00:00',
    ]);

    Livewire::test(VisitorReport::class)
        ->set('from', '2026-03-01')->set('to', '2026-03-31')
        ->assertSee('Last March')
        ->assertSee('Class IV - A')
        ->assertSee('Roll 12')
        ->set('class', $this->classV->id)
        ->assertDontSee('Last March')
        ->set('class', $classIV->id)
        ->assertSee('Last March');
});

it('downloads Excel and has no print', function () {
    $service = app(VisitorReportService::class);
    $filters = $service->normalise([]);
    $lines = iterator_to_array($service->lines($filters), false);

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toBe([
            '11/11/2026', 'Mrs Sharma', null, 2, 'Parent', 'Parent meeting', 'Asha Rao',
            'Riya Sharma', 'Class V - A', '7', 'Yes', 'Report card', '10:00', '10:30', 30, $this->desk->name,
        ]);

    Livewire::test(VisitorReport::class)->call('export')->assertFileDownloaded('visitor-report-2026-11-01-to-2026-11-11.xlsx');
    Livewire::test(VisitorReport::class)->assertDontSeeHtml('printList');
    expect(method_exists(VisitorReport::class, 'printList'))->toBeFalse();
});

it('is the desk’s page - a 403 for the gate and a teacher, in the Front desk menu', function () {
    $this->get(route('frontdesk.visitors.report'))->assertOk()->assertSee('Visitor report');

    foreach (['admin', 'principal', 'clerk', 'receptionist', 'vice_principal'] as $role) {
        expect(Abilities::defaults($role))->toContain('frontdesk.visitors.report');
    }
    expect(Abilities::defaults('security'))->not->toContain('frontdesk.visitors.report')
        ->and(Abilities::defaults('security'))->toContain('frontdesk.visitors')
        ->and(Abilities::all())->toContain('frontdesk.visitors.report');

    foreach (['security', 'teacher'] as $role) {
        $this->actingAs(($this->user)($role));
        $this->get(route('frontdesk.visitors.report'))->assertForbidden();
        Livewire::test(VisitorReport::class)->assertForbidden();
    }

    $item = collect(Menu::sections())->flatten(1)->firstWhere('route', 'frontdesk.visitors.report');
    expect($item['ability'] ?? null)->toBe('frontdesk.visitors.report')
        ->and(collect(Abilities::catalogue())->flatten(1)->firstWhere('ability', 'frontdesk.visitors.report')['hint'] ?? '')
        ->toContain('Download in Excel');
});
