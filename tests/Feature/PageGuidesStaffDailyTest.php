<?php

use App\Livewire\Attendance\StaffAttendance;
use App\Livewire\IdCards\StaffCards;
use App\Livewire\Staff\Leave;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\LeaveService;
use App\Services\PermissionService;
use App\Services\StaffService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| "Show me how" on Staff ID cards, Staff attendance and Leave: every page
| hands its view a walk-through, shows the button, and every balloon points
| at something that is really on the page (x-guide skips one that is not, so
| a typo in a target would silently drop a step).
|
| Targets that are conditional on purpose, and so may be missing:
| - staff-id-cards: card-missing (somebody has no photo - Ravi here),
|   card-print (somebody has one - Asha here); its design panel guide shows
|   only while the panel is open.
| - staff-attendance: not-holiday (the day is a declared holiday).
| - staff-leave: leave-apply-form (Apply for leave pressed), leave-decide and
|   leave-take-back (an application is waiting); balances: leave-give (a kind
|   with a yearly limit); types: leave-type-form (Add a kind or Edit pressed).
|
| The clock is pinned to Wednesday 9 September 2026, a working day.
*/

if (! function_exists('guideTargetsOnPage')) {
    /**
     * Assert the page has a walk-through with the given id, the "Show me how"
     * button, and every step's `data-guide` target in its HTML - except the
     * ones listed as shown only in another state.
     *
     * @param  list<string>  $conditional
     * @param  ?list<array{target?: string, title: string, body: string}>  $guide  the page's own when null
     * @return list<string> the targets the guide names
     */
    function guideTargetsOnPage(Testable $page, string $id, array $conditional = [], ?array $guide = null): array
    {
        $guide ??= $page->viewData('guide');

        expect($guide)->toBeArray()->not->toBeEmpty()
            ->and(count($guide))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(10);

        $page->assertSee('Show me how')->assertSeeHtml('guide:'.$id);

        $targets = [];

        foreach ($guide as $step) {
            expect($step['title'] ?? '')->not->toBe('')
                ->and($step['body'] ?? '')->not->toBe('');

            if (! isset($step['target'])) {
                continue;
            }

            expect(preg_match('/\[data-guide="([^"]+)"\]/', $step['target'], $m))->toBe(1);
            $targets[] = $m[1];

            if (! in_array($m[1], $conditional, true)) {
                $page->assertSeeHtml('data-guide="'.$m[1].'"');
            }
        }

        // The first balloon is about the page, or at something always there.
        expect($guide[0]['target'] ?? null)->not->toBeIn(array_map(fn ($t) => '[data-guide="'.$t.'"]', $conditional));

        return $targets;
    }
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'city' => 'Kolkata']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    // Asha has a photograph, Ravi has none.
    $this->asha = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Iyer', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);
    $this->ravi = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ravi', 'last_name' => 'Nair', 'status' => 'ACTIVE', 'joined_on' => '2021-06-01']);
    app(StaffService::class)->attachDocument(
        $this->asha,
        app(LookupCatalogue::class)->firstMappedTo('staff_document_type', 'PHOTO'),
        UploadedFile::fake()->image('photo.jpg', 300, 375),
    );

    $this->leave = app(LeaveService::class);
    $this->casual = $this->leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 3, 'is_paid' => true, 'half_day_allowed' => true]);
    $this->leave->allotYear();
});

/** A View-only role: these pages open, not one Add, Edit or Delete on them or on holidays. */
function staffDailyViewer(): User
{
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $pages = ['staff.id-cards', 'attendance.staff.mark', 'leave.manage'];
    $permissions->setMany($role, $pages, true);
    $permissions->setMany($role, PageActions::forPages([...$pages, 'settings.holidays']), false);
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

// ------------------------------------------------------- staff ID cards

it('walks through Staff ID cards and its design panel', function () {
    $page = Livewire::test(StaffCards::class);
    $targets = guideTargetsOnPage($page, 'staff-id-cards');

    expect($targets)->toBe(['card-mode', 'card-which', 'card-missing', 'card-preview', 'card-design', 'design-open', 'card-print-on', 'card-print']);

    // The design panel opened: its own guide, answering only its own button.
    $page->set('designOpen', true);
    guideTargetsOnPage($page, 'staff-id-cards-design', guide: $page->viewData('designGuide'));
    expect($page->html())->toContain('show-me-how-staff-id-cards-design');

    // One person with no photo: nothing to print, the guide still starts on the tabs.
    $one = Livewire::test(StaffCards::class)->call('setMode', 'one')->call('pick', $this->ravi->id);
    guideTargetsOnPage($one, 'staff-id-cards', ['card-missing', 'card-print']);
});

it('leaves the design steps out of Staff ID cards for a View-only role', function () {
    $page = Livewire::actingAs(staffDailyViewer())->test(StaffCards::class);
    $titles = array_column($page->viewData('guide'), 'title');

    expect($titles)->not->toContain('Change size & design')->toContain('Print');
    expect(array_column($page->viewData('designGuide'), 'title'))->not->toContain('Remove signature');

    // Forced open, the panel stays the summary and its guide is not on the page.
    $page->set('designOpen', true);
    expect($page->html())->not->toContain('guide:staff-id-cards-design');
});

// --------------------------------------------------- staff attendance

it('walks through marking the staff register', function () {
    $page = Livewire::test(StaffAttendance::class);
    $targets = guideTargetsOnPage($page, 'staff-attendance', ['not-holiday']);

    expect($targets)->toBe(['day', 'declare-holiday', 'not-holiday', 'tally', 'all-present', 'register', 'status', 'same-times', 'save-bar']);
});

it('shows Not a holiday on a declared holiday', function () {
    $page = Livewire::test(StaffAttendance::class)
        ->set('declaring', true)
        ->set('holidayReason', 'Heavy rain')
        ->call('declareHoliday')
        ->assertHasNoErrors();

    expect($page->html())->toContain('data-guide="not-holiday"');
});

it('shows a View-only role how to read the staff register, not mark it', function () {
    // A marked day, so the read-only register is there to point at.
    Livewire::test(StaffAttendance::class)->call('save', [$this->asha->id => 'P', $this->ravi->id => 'A'])->assertReturned(true);

    $page = Livewire::actingAs(staffDailyViewer())->test(StaffAttendance::class);
    $targets = guideTargetsOnPage($page, 'staff-attendance');
    $titles = array_column($page->viewData('guide'), 'title');

    expect($targets)->toBe(['day', 'tally', 'not-present', 'register'])
        ->and($titles)->not->toContain('Declare holiday')->not->toContain('All present or all absent')->not->toContain('It saves by itself');
});

// ---------------------------------------------------------------- leave

it('walks through the leave applications', function () {
    $page = Livewire::test(Leave::class);
    $targets = guideTargetsOnPage($page, 'staff-leave', ['leave-apply-form', 'leave-decide', 'leave-take-back']);

    expect($targets)->toBe(['leave-stats', 'leave-apply', 'leave-apply-form', 'leave-tabs', 'leave-filter', 'leave-decide', 'leave-take-back']);

    // The form opened, and an application waiting.
    $this->leave->apply([
        'staff_id' => $this->asha->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-10', 'to_date' => '2026-09-10', 'half_day' => null, 'reason' => 'Family function',
    ], $this->admin->id);

    $page = Livewire::test(Leave::class)->call('openApply');
    expect($page->html())->toContain('data-guide="leave-apply-form"')
        ->toContain('data-guide="leave-decide"')
        ->toContain('data-guide="leave-take-back"');
});

it('walks through what is left and the kinds of leave, a guide for each tab', function () {
    $balances = Livewire::test(Leave::class)->set('tab', 'balances');
    $targets = guideTargetsOnPage($balances, 'staff-leave-balances');
    expect($targets)->toBe(['leave-balance-person', 'leave-balance-list', 'leave-give', 'leave-allot-year', 'leave-tabs']);

    $types = Livewire::test(Leave::class)->set('tab', 'types');
    $targets = guideTargetsOnPage($types, 'staff-leave-types', ['leave-type-form']);
    expect($targets)->toBe(['leave-types', 'leave-type-add', 'leave-type-form', 'leave-type-edit', 'leave-type-remove', 'leave-tabs']);

    $types->call('newType');
    expect($types->html())->toContain('data-guide="leave-type-form"');
});

it('leaves the leave steps a View-only role cannot use out of its guides', function () {
    $viewer = staffDailyViewer();
    $titles = fn (string $tab) => array_column(Livewire::actingAs($viewer)->test(Leave::class)->set('tab', $tab)->viewData('guide'), 'title');

    expect($titles('requests'))->not->toContain('Apply for leave')->not->toContain('Decide')->not->toContain('Take back')->toContain('What to show')
        ->and($titles('balances'))->not->toContain('Change the days given')->not->toContain('Give everybody the year')->toContain('Taken and left')
        ->and($titles('types'))->not->toContain('Add a kind')->not->toContain('Fill it in')->not->toContain('Edit')->not->toContain('Remove')->toContain('The list');

    foreach (['requests', 'balances', 'types'] as $tab) {
        expect(count($titles($tab)))->toBeGreaterThanOrEqual(3);
    }
});
