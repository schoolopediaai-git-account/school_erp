<?php

use App\Livewire\Admissions\EnquiryList;
use App\Livewire\Admissions\EnquiryReport;
use App\Livewire\Dashboard;
use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\AdmissionEnquiry;
use App\Models\Role;
use App\Models\UserAbility;
use App\Services\EnquiryService;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

require_once __DIR__.'/EnquiryHelpers.php';

/*
| The Enquiries page and the Enquiry report (M23-19 to M23-22, M23-25,
| M23-27, M23-36): who may open them, the tabs and the strip, the drawer's
| add / follow up / make application, the visitor hand-over, the guide's
| targets, the Dashboard tile and the Excel file.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-11 10:00'));
    enquirySetup($this);
});

it('opens for the receptionist and refuses a teacher, on the page and the report', function () {
    $this->actingAs($this->receptionist)->get(route('admissions.enquiries'))->assertOk()->assertSee('New enquiry');
    $this->actingAs($this->teacher)->get(route('admissions.enquiries'))->assertForbidden();
    $this->actingAs($this->teacher)->get(route('admissions.enquiries.report'))->assertForbidden();
    // The report is for the heads; the receptionist does not have it.
    $this->actingAs($this->receptionist)->get(route('admissions.enquiries.report'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('admissions.enquiries.report'))->assertOk();
});

it('shows an empty list that says what to do', function () {
    Livewire::actingAs($this->receptionist)->test(EnquiryList::class)
        ->assertSee('Nothing yet. When a family asks about admission')
        ->assertSee('No follow ups for today');
});

it('adds an enquiry from the drawer and opens it', function () {
    $page = Livewire::actingAs($this->receptionist)->test(EnquiryList::class)
        ->call('startAdding')
        ->assertSet('showForm', true)
        ->set('form.child_name', 'Meera Jain')
        ->set('form.guardian_name', 'Sunil Jain')
        ->set('form.mobile', '9876543210')
        ->set('form.school_class_id', (string) $this->nursery->id)
        ->set('form.source_code', 'HOARDING')
        ->set('form.next_follow_up_on', '2026-10-11')
        ->call('save')
        ->assertHasNoErrors();

    $enquiry = AdmissionEnquiry::query()->sole();
    expect($enquiry->child_name)->toBe('Meera Jain')
        ->and($enquiry->status)->toBe('NEW')
        ->and($enquiry->created_by)->toBe($this->receptionist->id);

    $page->assertSet('viewingId', $enquiry->id)
        ->assertSee('Talks with the family')
        ->assertSee('1 family to call today');
});

it('shows the errors under the boxes when the needed fields are empty', function () {
    Livewire::actingAs($this->receptionist)->test(EnquiryList::class)
        ->call('startAdding')
        ->set('form.mobile', '12345')
        ->call('save')
        ->assertHasErrors(['form.child_name', 'form.guardian_name', 'form.mobile', 'form.school_class_id', 'form.source_code']);

    expect(AdmissionEnquiry::query()->count())->toBe(0);
});

it('says when the mobile has asked before, with a link to that enquiry', function () {
    $old = makeEnquiry(['child_name' => 'Older Child']);

    Livewire::actingAs($this->receptionist)->test(EnquiryList::class)
        ->call('startAdding')
        ->set('form.mobile', '9810012345')
        ->assertSee('This mobile number asked before: Older Child')
        ->assertSee(route('admissions.enquiries', ['enquiry' => $old->id]), false);
});

it('writes a follow up, moves the tab counts, and shows it at the top of the history', function () {
    $enquiry = makeEnquiry();

    $page = Livewire::actingAs($this->receptionist)->test(EnquiryList::class)
        ->call('view', $enquiry->id)
        ->assertViewHas('counts', ['NEW' => 1])
        ->set('followUp.mode_code', 'PHONE')
        ->set('followUp.note', 'Father will visit on Monday.')
        ->set('followUp.next_follow_up_on', '2026-10-13')
        ->call('saveFollowUp')
        ->assertHasNoErrors()
        ->assertViewHas('counts', ['FOLLOW_UP' => 1])
        ->assertSee('Father will visit on Monday.');

    expect($enquiry->fresh()->status)->toBe('FOLLOW_UP');

    // Not joining without a reason is stopped on the screen.
    $page->set('followUp.status', 'REJECTED')
        ->set('followUp.note', 'Too far.')
        ->call('saveFollowUp')
        ->assertHasErrors(['followUp.reject_reason_code']);

    expect($enquiry->fresh()->status)->toBe('FOLLOW_UP');
});

it('filters to the follow ups due today from the strip', function () {
    makeEnquiry(['child_name' => 'Due Today', 'next_follow_up_on' => '2026-10-11', 'mobile' => '9810000001']);
    makeEnquiry(['child_name' => 'Missed One', 'enquired_on' => '2026-10-01', 'next_follow_up_on' => '2026-10-03', 'mobile' => '9810000002']);
    makeEnquiry(['child_name' => 'Later One', 'next_follow_up_on' => '2026-10-30', 'mobile' => '9810000003']);

    Livewire::actingAs($this->receptionist)->test(EnquiryList::class)
        ->assertSee('1 family to call today')
        ->assertSee('1 missed before')
        ->call('showDue', 'today')
        ->assertSee('Due Today')
        ->assertDontSee('Missed One')
        ->assertDontSee('Later One')
        ->call('showDue', 'late')
        ->assertSee('Missed One')
        ->assertDontSee('Due Today');
});

it('makes an application and takes the office to it', function () {
    $enquiry = makeEnquiry();

    Livewire::actingAs($this->admin)->test(EnquiryList::class)
        ->call('view', $enquiry->id)
        ->call('makeApplication')
        ->assertRedirect(route('admissions.review', AdmissionApplication::query()->sole()));

    expect($enquiry->fresh()->status)->toBe('REGISTRATION');
});

it('makes an application for someone who cannot open Applications, without taking them there', function () {
    $enquiry = makeEnquiry();
    $role = Role::where('code', 'receptionist')->firstOrFail();
    app(PermissionService::class)->set($role, 'admissions.applications', false);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($this->receptionist)->test(EnquiryList::class)
        ->call('view', $enquiry->id)
        ->call('makeApplication')
        ->assertNoRedirect()
        ->assertDispatched('toast');

    expect(AdmissionApplication::query()->count())->toBe(1);
});

it('removes softly after asking, and only with Delete', function () {
    $enquiry = makeEnquiry();

    // The receptionist has no Delete: refused on the server, not only hidden.
    Livewire::actingAs($this->receptionist)->test(EnquiryList::class)
        ->call('confirmRemove', $enquiry->id)
        ->assertSet('confirmingId', null)
        ->set('confirmingId', $enquiry->id)
        ->call('remove');
    expect($enquiry->fresh()->deleted_at)->toBeNull();

    Livewire::actingAs($this->admin)->test(EnquiryList::class)
        ->call('confirmRemove', $enquiry->id)
        ->assertSee('Remove the enquiry for Aarav Sharma?')
        ->call('remove');

    expect(AdmissionEnquiry::query()->count())->toBe(0)
        ->and(AdmissionEnquiry::withTrashed()->count())->toBe(1);
});

it('opens the drawer filled from a visitor, and empty when there is none', function () {
    if (Schema::hasTable('visitors')) {
        $id = DB::table('visitors')->insertGetId(array_filter([
            'school_id' => $this->school->id,
            'name' => 'Kiran Rao',
            'mobile' => '9898989898',
            'note' => 'Wants Class VI',
            'people_count' => Schema::hasColumn('visitors', 'people_count') ? 1 : null,
            'visited_on' => Schema::hasColumn('visitors', 'visited_on') ? '2026-10-11' : null,
            'in_at' => Schema::hasColumn('visitors', 'in_at') ? '2026-10-11 09:00:00' : null,
            'purpose_id' => Schema::hasColumn('visitors', 'purpose_id') ? DB::table('lookups')->where('type', 'visit_purpose')->value('id') : null,
            'created_at' => now(),
            'updated_at' => now(),
        ], fn ($v) => $v !== null));

        Livewire::withQueryParams(['visitor' => $id])->actingAs($this->receptionist)->test(EnquiryList::class)
            ->assertSet('showForm', true)
            ->assertSet('form.guardian_name', 'Kiran Rao')
            ->assertSet('form.mobile', '9898989898')
            ->assertSet('form.note', 'Wants Class VI')
            ->assertSet('form.source_code', 'WALKIN');
    }

    Livewire::withQueryParams(['visitor' => 999999])->actingAs($this->receptionist)->test(EnquiryList::class)
        ->assertSet('showForm', true)
        ->assertSet('form.guardian_name', '');
});

it('walks through the page, every balloon pointing at something there', function () {
    makeEnquiry();
    $page = Livewire::actingAs($this->receptionist)->test(EnquiryList::class);
    $html = $page->html();

    expect($page->viewData('guide'))->toHaveCount(5);
    foreach ($page->viewData('guide') as $step) {
        $name = preg_replace('/^\[data-guide="([a-z-]+)"\]$/', '$1', $step['target']);
        expect($html)->toContain('data-guide="'.$name.'"');
    }

    $report = Livewire::actingAs($this->admin)->test(EnquiryReport::class);
    foreach ($report->viewData('guide') as $step) {
        $name = preg_replace('/^\[data-guide="([a-z-]+)"\]$/', '$1', $step['target']);
        expect($report->html())->toContain('data-guide="'.$name.'"');
    }
});

it('shows the report with the list’s counts and downloads it as Excel', function () {
    makeEnquiry(['mobile' => '9810000001']);
    $no = makeEnquiry(['source_code' => 'SOCIAL', 'mobile' => '9810000002']);
    app(EnquiryService::class)->followUp($no, ['followed_on' => '2026-10-11', 'note' => 'No', 'status' => 'REJECTED', 'reject_reason_code' => 'SEAT_FULL'], $this->admin->id);

    $page = Livewire::actingAs($this->admin)->test(EnquiryReport::class)
        ->assertSee('Newspaper')
        ->assertSee('No seat')
        ->assertSee('2 enquiries');

    $page->call('export')->assertFileDownloaded('enquiry-report-2026-10-11.xlsx');
});

it('puts Follow ups today on the dashboard, matching the strip', function () {
    makeEnquiry(['next_follow_up_on' => '2026-10-11', 'mobile' => '9810000001']);
    makeEnquiry(['enquired_on' => '2026-10-01', 'next_follow_up_on' => '2026-10-02', 'mobile' => '9810000002']);
    // The section by itself, whatever the role's defaults say.
    UserAbility::create(['user_id' => $this->receptionist->id, 'ability' => 'dashboard.figure-enquiries', 'granted' => true]);
    UserAbility::create(['user_id' => $this->teacher->id, 'ability' => 'dashboard.figure-enquiries', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    $stats = collect(Livewire::actingAs($this->receptionist)->test(Dashboard::class)->viewData('stats'));
    $tile = $stats->firstWhere('section', 'dashboard.figure-enquiries');

    expect($tile)->not->toBeNull()
        ->and($tile['value'])->toBe('1')
        ->and($tile['meta'])->toBe('1 missed before')
        ->and($tile['href'])->toBe(route('admissions.enquiries', ['due' => 'today']));

    // A teacher, without the Enquiries page, never gets it, even with the section.
    $teacherStats = collect(Livewire::actingAs($this->teacher)->test(Dashboard::class)->viewData('stats'));
    expect($teacherStats->firstWhere('section', 'dashboard.figure-enquiries'))->toBeNull();
});

it('lists, counts and reports the enquiries of the session picked in the top bar', function () {
    // Session rule (owner, 2026-12-06).
    $next = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31',
    ]);
    makeEnquiry(['next_follow_up_on' => today()->toDateString()]);
    makeEnquiry(['child_name' => 'Zoya Khan', 'mobile' => '9810012399', 'academic_session_id' => $next->id, 'next_follow_up_on' => today()->toDateString()]);

    Livewire::actingAs($this->admin)->test(EnquiryList::class)
        ->assertSee('Aarav Sharma')->assertDontSee('Zoya Khan')
        ->assertViewHas('counts', fn (array $c) => array_sum($c) === 1)
        ->assertViewHas('dueCounts', fn (array $d) => $d['today'] === 1);

    Livewire::actingAs($this->admin)->test(EnquiryReport::class)
        ->assertSet('session', $this->session->id)
        ->assertSee('1 enquiry')
        ->set('session', null)
        ->assertSee('2 enquiries')
        ->call('clearFilters')
        ->assertSet('session', $this->session->id);

    $this->admin->forceFill(['academic_session_id' => $next->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)->test(EnquiryList::class)
        ->assertSee('Zoya Khan')->assertDontSee('Aarav Sharma');
});
