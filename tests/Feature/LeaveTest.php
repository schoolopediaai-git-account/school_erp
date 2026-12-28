<?php

use App\Livewire\NotificationBell;
use App\Livewire\Staff\Leave as LeaveScreen;
use App\Models\AcademicSession;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Staff leave: the kinds a school gives, what each person has left, and an
| application from asking to approving.
|
| The clock is pinned to Wednesday 9 September 2026, so "a Sunday", "three
| working days" and "already gone" mean the same thing on every run.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->leave = app(LeaveService::class);

    $this->asha = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01',
    ]);
    $this->bikram = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Bikram', 'last_name' => 'Sen',
        'status' => 'ACTIVE', 'joined_on' => '2021-06-01',
    ]);

    $this->casual = $this->leave->saveType([
        'code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 3,
        'is_paid' => true, 'half_day_allowed' => true,
    ]);
    $this->earned = $this->leave->saveType([
        'code' => 'EL', 'name' => 'Earned leave', 'days_per_year' => 10,
        'is_paid' => true, 'half_day_allowed' => false,
    ]);
    $this->unpaid = $this->leave->saveType([
        'code' => 'LWP', 'name' => 'Leave without pay', 'days_per_year' => null,
        'is_paid' => false, 'half_day_allowed' => true,
    ]);

    $this->leave->allotYear();
});

/** Apply, with everything that is usually the same filled in. */
function ask(array $overrides = []): LeaveRequest
{
    return app(LeaveService::class)->apply(array_merge([
        'staff_id' => test()->asha->id,
        'leave_type_id' => test()->casual->id,
        'from_date' => '2026-09-10',
        'to_date' => '2026-09-10',
        'reason' => 'Bank work.',
    ], $overrides));
}

// ---------------------------------------------------------------- the kinds

it('gives every kind of leave a code of its own', function () {
    expect(fn () => $this->leave->saveType(['code' => 'cl', 'name' => 'Compensatory leave']))
        ->toThrow(RuntimeException::class, 'CL');
});

it('treats a kind with no yearly figure as having no limit', function () {
    expect($this->unpaid->isUnlimited())->toBeTrue()
        ->and($this->casual->isUnlimited())->toBeFalse();
});

it('refuses to remove a kind of leave people have taken', function () {
    ask();

    expect(fn () => $this->leave->deleteType($this->casual))
        ->toThrow(RuntimeException::class, 'Casual leave');

    $this->leave->deleteType($this->earned);
    expect(LeaveType::query()->where('code', 'EL')->exists())->toBeFalse();
});

// ----------------------------------------------------------------- the days

it('allots the year to everybody, and only what is missing', function () {
    // Three limited kinds each, for two people, from beforeEach.
    expect(LeaveBalance::count())->toBe(4)
        ->and($this->leave->allotYear())->toBe(0);
});

it('counts only the days the school was open', function () {
    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-11', 'name' => 'Founder’s Day']);

    // Thursday 10th to Monday 14th: the 11th is a holiday, the 13th a Sunday.
    expect($this->leave->workingDays(
        Carbon::parse('2026-09-10'), Carbon::parse('2026-09-14')
    ))->toBe(3.0);
});

it('counts a half day as half, and only on one day', function () {
    expect(ask(['half_day' => 'FIRST'])->days)->toEqual(0.5);

    expect(fn () => ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-15', 'half_day' => 'FIRST']))
        ->toThrow(RuntimeException::class, 'one day only');
});

it('refuses a half day of a kind that is whole days only', function () {
    expect(fn () => ask(['leave_type_id' => $this->earned->id, 'half_day' => 'SECOND']))
        ->toThrow(RuntimeException::class, 'half day');
});

it('refuses leave that is all holidays', function () {
    // Sunday 13 September, on its own.
    expect(fn () => ask(['from_date' => '2026-09-13', 'to_date' => '2026-09-13']))
        ->toThrow(RuntimeException::class, 'shut');
});

it('refuses dates outside the session', function () {
    expect(fn () => ask(['from_date' => '2027-04-05', 'to_date' => '2027-04-05']))
        ->toThrow(RuntimeException::class, 'outside this session');
});

it('refuses a last day before the first', function () {
    expect(fn () => ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-10']))
        ->toThrow(RuntimeException::class, 'before the first');
});

// --------------------------------------------------------------- the clashes

it('refuses two leaves over the same day, waiting or approved', function () {
    ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-16']);

    expect(fn () => ask(['from_date' => '2026-09-16', 'to_date' => '2026-09-17', 'leave_type_id' => $this->earned->id]))
        ->toThrow(RuntimeException::class, 'already has');

    // Somebody else on the same days is nobody's business but their own.
    $other = ask(['staff_id' => $this->bikram->id, 'from_date' => '2026-09-16', 'to_date' => '2026-09-16']);
    expect($other->exists)->toBeTrue();
});

it('frees the days again when an application is refused or taken back', function () {
    $first = ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-14']);
    $this->leave->reject($first);

    $second = ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-14']);
    expect($second->exists)->toBeTrue();
});

// -------------------------------------------------------------- the balances

it('refuses leave the person does not have left', function () {
    // Three days of casual leave a year, and this asks for four.
    expect(fn () => ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-17']))
        ->toThrow(RuntimeException::class, 'this asks for 4');
});

it('lets unlimited leave run past any balance', function () {
    $request = ask(['leave_type_id' => $this->unpaid->id, 'from_date' => '2026-09-14', 'to_date' => '2026-09-25']);

    expect((float) $request->days)->toBe(11.0);
});

it('counts days taken from approved applications only', function () {
    $waiting = ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-15']);

    expect($this->leave->used($this->asha, $this->casual))->toBe(0.0);

    $this->leave->approve($waiting);
    expect($this->leave->used($this->asha, $this->casual))->toBe(2.0);

    // Cancelling gives them back - nothing stored to go stale.
    $this->leave->cancel($waiting->fresh());
    expect($this->leave->used($this->asha, $this->casual))->toBe(0.0);
});

it('checks the balance again at approval, not only when applying', function () {
    $first = ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-16']);

    // The office hands the same three days out by editing the allotment down
    // while the application waits.
    $this->leave->allot($this->asha, $this->casual, 1);

    expect(fn () => $this->leave->approve($first))
        ->toThrow(RuntimeException::class, 'left');

    expect($first->fresh()->status)->toBe(LeaveRequest::PENDING);
});

it('shows given, taken and left, kind by kind', function () {
    $this->leave->approve(ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-15']));

    $casual = $this->leave->balances($this->asha)->firstWhere(fn ($row) => $row['type']->code === 'CL');
    $unpaid = $this->leave->balances($this->asha)->firstWhere(fn ($row) => $row['type']->code === 'LWP');

    expect($casual['total'])->toBe(3.0)
        ->and($casual['used'])->toBe(2.0)
        ->and($casual['left'])->toBe(1.0)
        ->and($unpaid['left'])->toBeNull();
});

// ------------------------------------------------------------- the register

it('marks the register for the days of an approved leave that have gone', function () {
    // Monday 7th to Thursday 10th: two days behind us, tomorrow still ahead.
    $request = ask(['leave_type_id' => $this->unpaid->id, 'from_date' => '2026-09-07', 'to_date' => '2026-09-10']);
    $this->leave->approve($request, null, 'Approved.');

    $marks = StaffAttendance::query()->where('staff_id', $this->asha->id)->pluck('status', 'date');

    expect($marks)->toHaveCount(3)
        ->and($marks['2026-09-07'])->toBe('LV')
        ->and($marks['2026-09-09'])->toBe('LV')
        ->and($marks->has('2026-09-10'))->toBeFalse();
});

it('leaves the rest of the staff alone when one person is approved', function () {
    $this->leave->approve(ask(['from_date' => '2026-09-09', 'to_date' => '2026-09-09']));

    expect(StaffAttendance::query()->where('staff_id', $this->bikram->id)->count())->toBe(0);
});

it('starts somebody with approved leave on leave in the staff register', function () {
    $this->leave->approve(ask(['from_date' => '2026-09-09', 'to_date' => '2026-09-09']));

    $counts = app(AttendanceService::class)->saveStaff(Carbon::parse('2026-09-09'), [], null);

    expect($counts['LV'])->toBe(1)->and($counts['P'])->toBe(1);
    expect(StaffAttendance::query()
        ->where('staff_id', $this->asha->id)->whereDate('date', '2026-09-09')->value('status'))->toBe('LV');
});

it('carries the approved leave on the staff roster', function () {
    $this->leave->approve(ask(['from_date' => '2026-09-10', 'to_date' => '2026-09-10']));

    $roster = app(AttendanceService::class)->staffRoster(Carbon::parse('2026-09-10'));

    expect($roster->firstWhere('staff.id', $this->asha->id)['leave']?->leaveType->code)->toBe('CL')
        ->and($roster->firstWhere('staff.id', $this->bikram->id)['leave'])->toBeNull();
});

it('says who is away on a day', function () {
    $this->leave->approve(ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-16']));

    expect($this->leave->onLeaveOn(Carbon::parse('2026-09-15')))->toHaveKey($this->asha->id)
        ->and($this->leave->onLeaveOn(Carbon::parse('2026-09-17')))->toBeEmpty();
});

// --------------------------------------------------------------- decisions

it('only decides an application that is waiting', function () {
    $request = ask();
    $this->leave->approve($request);

    expect(fn () => $this->leave->approve($request->fresh()))
        ->toThrow(RuntimeException::class, 'waiting');
    expect(fn () => $this->leave->reject($request->fresh()))
        ->toThrow(RuntimeException::class, 'waiting');
});

it('will not take back an application that is already closed', function () {
    $request = ask();
    $this->leave->reject($request);

    expect(fn () => $this->leave->cancel($request->fresh()))
        ->toThrow(RuntimeException::class, 'already closed');
});

// ------------------------------------------------------------------ screen

it('shows the queue and decides from it', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $request = ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-15']);

    Livewire::actingAs($user)->test(LeaveScreen::class)
        ->assertSee('Asha')
        ->assertSee('Casual leave')
        ->call('approve', $request->id)
        ->assertHasNoErrors();

    expect($request->fresh()->status)->toBe(LeaveRequest::APPROVED);
});

it('applies from the screen and says why it cannot', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    Livewire::actingAs($user)->test(LeaveScreen::class)
        ->set('form.staff_id', $this->asha->id)
        ->set('form.leave_type_id', $this->casual->id)
        ->set('form.from_date', '2026-09-14')
        ->set('form.to_date', '2026-09-18')
        ->call('apply');

    // Five days asked for against three: nothing is written.
    expect(LeaveRequest::count())->toBe(0);

    Livewire::actingAs($user)->test(LeaveScreen::class)
        ->set('form.staff_id', $this->asha->id)
        ->set('form.leave_type_id', $this->casual->id)
        ->set('form.from_date', '2026-09-14')
        ->set('form.to_date', '2026-09-15')
        ->call('apply');

    expect(LeaveRequest::count())->toBe(1);
});

it('adds a kind from the apply form and chooses it', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $screen = Livewire::actingAs($user)->test(LeaveScreen::class)
        ->call('openApply')
        ->call('openQuickType')
        ->assertSee('Add a kind of leave')
        ->call('saveQuickType')
        ->assertHasErrors('quickName')
        ->set('quickName', '  Marriage   leave ')
        ->call('saveQuickType')
        ->assertHasNoErrors()
        ->assertSet('quickOpen', false);

    $type = LeaveType::where('name', 'Marriage leave')->sole();
    expect($type->code)->toBe('ML')
        ->and($type->is_paid)->toBeTrue()
        ->and($type->isUnlimited())->toBeTrue();

    // Chosen, and good to apply with at once.
    $screen->assertSet('form.leave_type_id', $type->id)
        ->set('form.staff_id', $this->asha->id)
        ->set('form.from_date', '2026-09-14')
        ->set('form.to_date', '2026-09-14')
        ->call('apply');
    expect(LeaveRequest::where('leave_type_id', $type->id)->count())->toBe(1);
});

it('gives back a kind already on the list, and a free code to a new one', function () {
    expect($this->leave->quickType('casual LEAVE')->id)->toBe($this->casual->id)
        // CL is Casual leave's.
        ->and($this->leave->quickType('Compensatory leave')->code)->toBe('CL2')
        ->and(LeaveType::count())->toBe(4);

    $this->earned->update(['is_active' => false]);
    expect(fn () => $this->leave->quickType('Earned leave'))
        ->toThrow(RuntimeException::class, 'The school does not give Earned leave now.');
});

// ----------------------------------------------------------- notifications

/** A principal who can approve, and Asha with a login of her own. */
function withLogins(): array
{
    $principal = User::factory()->create([
        'name' => 'Kavita Menon',
        'role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id,
    ]);

    $clerk = User::factory()->create([
        'name' => 'Office',
        'role_id' => Role::firstOrCreate(['code' => 'clerk'], ['name' => 'Office clerk'])->id,
    ]);

    $asha = User::factory()->create([
        'name' => 'Asha Rao',
        'role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id,
    ]);
    test()->asha->update(['user_id' => $asha->id]);

    return [$principal, $clerk, $asha];
}

it('tells the people who can approve, and nobody else', function () {
    [$principal, $clerk, $asha] = withLogins();

    ask();

    expect($principal->unreadNotifications()->count())->toBe(1)
        ->and($clerk->unreadNotifications()->count())->toBe(0)
        ->and($asha->unreadNotifications()->count())->toBe(0);

    $notice = $principal->unreadNotifications()->first()->data;
    expect($notice['title'])->toContain('Asha Rao')
        ->and($notice['body'])->toContain('Casual leave')
        ->and($notice['url'])->toContain('/staff/leave');
});

it('does not tell the approver about their own application', function () {
    [$principal] = withLogins();

    app(LeaveService::class)->apply([
        'staff_id' => $this->bikram->id,
        'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-10',
        'to_date' => '2026-09-10',
    ], $principal->id);

    expect($principal->unreadNotifications()->count())->toBe(0);
});

it('tells the person who asked what was decided', function () {
    [$principal, $clerk, $asha] = withLogins();

    $request = ask();
    $this->leave->approve($request, $principal->id, 'Manage karenge.');

    $notice = $asha->unreadNotifications()->first();
    expect($notice->data['title'])->toBe('Your leave is approved')
        ->and($notice->data['body'])->toContain('Manage karenge.');

    // And a refusal says so, with the reason.
    $second = ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-14']);
    $this->leave->reject($second, $principal->id, 'Class cover nahi hai.');

    // Both notices are written inside the same frozen second, so which one
    // comes back "first" is not a thing to assert on - the set is.
    expect($asha->unreadNotifications()->count())->toBe(2)
        ->and($asha->unreadNotifications()->get()->pluck('data.title')->all())
        ->toContain('Your leave was not approved');
});

it('says nothing to somebody who has no login yet', function () {
    [$principal] = withLogins();

    // Bikram has no user account - approving must not fall over.
    $request = ask(['staff_id' => $this->bikram->id]);
    $this->leave->approve($request, $principal->id);

    expect($request->fresh()->status)->toBe(LeaveRequest::APPROVED);
});

it('counts the unread on the bell and marks them read', function () {
    [$principal] = withLogins();

    ask();
    ask(['from_date' => '2026-09-14', 'to_date' => '2026-09-14', 'staff_id' => $this->bikram->id]);

    $bell = Livewire::actingAs($principal)->test(NotificationBell::class)
        ->assertViewHas('unread', 2)
        ->assertSee('asked for leave');

    $bell->call('markAllRead')->assertViewHas('unread', 0);
});

it('never reads somebody else\'s notification', function () {
    [$principal, $clerk] = withLogins();

    ask();
    $id = $principal->unreadNotifications()->first()->id;

    Livewire::actingAs($clerk)->test(NotificationBell::class)->call('markRead', $id);

    expect($principal->unreadNotifications()->count())->toBe(1);
});

// ------------------------------------------------------ figures as links

it('opens the applications behind each figure, and the kinds from the last', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    Livewire::actingAs($user)->test(LeaveScreen::class)
        ->assertSeeHtml('href="'.e(route('staff.leave', ['tab' => 'requests', 'show' => 'PENDING'])).'" wire:navigate')
        ->assertSeeHtml('href="'.e(route('staff.leave', ['tab' => 'requests', 'show' => 'AWAY_TODAY'])).'" wire:navigate')
        ->assertSeeHtml('href="'.e(route('staff.leave', ['tab' => 'requests', 'show' => 'THIS_MONTH'])).'" wire:navigate')
        ->assertSeeHtml('href="'.e(route('staff.leave', ['tab' => 'types'])).'" wire:navigate');
});

it('narrows the applications to exactly what each figure counts', function () {
    // Away today: approved, and today is inside it.
    $this->leave->approve(ask(['from_date' => '2026-09-09', 'to_date' => '2026-09-09', 'reason' => 'Out today.']));
    // Approved for later this month: not away today.
    $this->leave->approve(ask(['staff_id' => $this->bikram->id, 'from_date' => '2026-09-14', 'to_date' => '2026-09-15', 'reason' => 'Later this month.']));
    // Approved, but starting next month.
    $this->leave->approve(ask(['staff_id' => $this->bikram->id, 'leave_type_id' => $this->earned->id, 'from_date' => '2026-10-05', 'to_date' => '2026-10-06', 'reason' => 'Next month.']));
    // Still waiting.
    ask(['from_date' => '2026-09-21', 'to_date' => '2026-09-21', 'reason' => 'Still waiting.']);

    $summary = $this->leave->summary();
    $reasons = fn (string $show) => $this->leave->requests($show)->pluck('reason')->sort()->values()->all();

    expect($summary['away_today'])->toBe(1)
        ->and($reasons('AWAY_TODAY'))->toBe(['Out today.'])
        ->and($summary['this_month'])->toBe(3.0)
        ->and($reasons('THIS_MONTH'))->toBe(['Later this month.', 'Out today.'])
        ->and($this->leave->requests('THIS_MONTH')->sum('days'))->toEqual(3)
        ->and($summary['waiting'])->toBe(1)
        ->and($reasons('PENDING'))->toBe(['Still waiting.']);

    $user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    // The screen reads the same slice from its address, and says which it is.
    Livewire::actingAs($user)->withQueryParams(['show' => 'AWAY_TODAY'])->test(LeaveScreen::class)
        ->assertSet('show', 'AWAY_TODAY')
        ->assertSee('Out today.')
        ->assertDontSee('Later this month.')
        ->assertDontSee('Still waiting.');
});

it('fills the application dates with a day inside the session picked in the top bar', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    Livewire::actingAs($user)->test(LeaveScreen::class)
        ->assertSet('form.from_date', '2026-09-09')
        ->assertSet('form.to_date', '2026-09-09');

    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $user->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($user)->test(LeaveScreen::class)
        ->assertSet('form.from_date', '2026-03-31')
        ->assertSet('form.to_date', '2026-03-31');
});
