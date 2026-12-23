<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\LeaveService;
use App\Support\Access\Abilities;
use App\Support\Access\AppCatalogue;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

/*
| The approver's leave list on the app (GET /api/v1/leave/approvals), the
| "Leave to decide" home card only for Approve leave, and the view-only
| ticks staying read-only over the API (owner, 2026-12-13).
|
| Wednesday 9 September 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $teacherRole = Role::where('code', 'teacher')->firstOrFail();

    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $teacherRole->id]);
    $this->teacherStaff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->teacher->id,
    ]);

    $this->colleague = User::factory()->create(['name' => 'Bikram Sen', 'role_id' => $teacherRole->id]);
    $this->colleagueStaff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Bikram', 'last_name' => 'Sen',
        'status' => 'ACTIVE', 'joined_on' => '2021-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->colleague->id,
    ]);

    $this->principal = User::factory()->create(['name' => 'Head', 'role_id' => Role::where('code', 'principal')->value('id')]);

    $this->leave = app(LeaveService::class);
    $this->casual = $this->leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 12]);
    $this->leave->allotYear();

    $apply = fn (Staff $staff, string $from, string $reason) => $this->leave->apply([
        'staff_id' => $staff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => $from, 'to_date' => $from, 'reason' => $reason,
    ], $this->teacher->id);

    $this->waiting = $apply($this->teacherStaff, '2026-09-11', 'Family function');
    $this->colleagueWaiting = $apply($this->colleagueStaff, '2026-09-14', 'Fever');
    $this->approved = $this->leave->approve($apply($this->colleagueStaff, '2026-09-21', 'Wedding'), $this->principal->id, 'Enjoy');
    $this->refused = $this->leave->reject($apply($this->teacherStaff, '2026-09-22', 'Trip'), $this->principal->id, 'Exams that week');
});

it('asks for Approve leave, not My leave', function () {
    Sanctum::actingAs($this->teacher, ['leave.apply']);

    $this->getJson('/api/v1/leave/approvals')->assertForbidden()->assertJsonPath('code', 'missing_ability');
});

it('lists everybody\'s waiting applications by default, in the same shape as My leave', function () {
    Sanctum::actingAs($this->principal, ['leave.approve']);

    $response = $this->getJson('/api/v1/leave/approvals')->assertOk();

    expect(collect($response->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->waiting->id, $this->colleagueWaiting->id])->sort()->values()->all());

    $item = collect($response->json('data'))->firstWhere('id', $this->colleagueWaiting->id);

    expect(array_keys($item))->toBe([
        'id', 'staff', 'type', 'from_date', 'to_date', 'half_day', 'days', 'reason', 'attachment',
        'status', 'status_label', 'dates_label', 'can_cancel', 'can_decide', 'decision',
    ])
        ->and($item['staff']['name'])->toBe('Bikram Sen')
        ->and($item['type']['name'])->toBe('Casual leave')
        ->and($item['from_date'])->toBe('2026-09-14')
        ->and($item['days'])->toEqual(1)
        ->and($item['reason'])->toBe('Fever')
        ->and($item['attachment'])->toBeNull()
        ->and($item['status'])->toBe('PENDING')
        ->and($item['can_decide'])->toBeTrue()
        ->and($item['decision'])->toBeNull();

    // My leave answers with the very same item.
    Sanctum::actingAs($this->colleague, ['leave.apply']);
    $mine = collect($this->getJson('/api/v1/leave/requests')->assertOk()->json('data'))->firstWhere('id', $this->colleagueWaiting->id);

    expect(array_keys($mine))->toBe(array_keys($item))
        ->and($mine['can_decide'])->toBeFalse();
});

it('narrows by status and says who decided', function () {
    Sanctum::actingAs($this->principal, ['leave.approve']);

    $approved = $this->getJson('/api/v1/leave/approvals?status=APPROVED')->assertOk()->json('data');
    expect($approved)->toHaveCount(1)
        ->and($approved[0]['id'])->toBe($this->approved->id)
        ->and($approved[0]['decision']['by'])->toBe('Head')
        ->and($approved[0]['decision']['note'])->toBe('Enjoy')
        ->and($approved[0]['can_decide'])->toBeFalse();

    $refused = $this->getJson('/api/v1/leave/approvals?status=REJECTED')->assertOk()->json('data');
    expect(collect($refused)->pluck('id')->all())->toBe([$this->refused->id])
        ->and($refused[0]['decision']['note'])->toBe('Exams that week');

    expect($this->getJson('/api/v1/leave/approvals?status=ALL')->assertOk()->json('data'))->toHaveCount(4);

    $this->getJson('/api/v1/leave/approvals?status=CANCELLED')->assertStatus(422)->assertJsonValidationErrors('status');
    $this->getJson('/api/v1/leave/approvals?status=nonsense')->assertStatus(422);
});

it('puts Leave to decide on the home only with Approve leave', function () {
    $base = ['dashboard.view', 'dashboard.leave'];

    Sanctum::actingAs($this->principal, $base);
    expect($this->getJson('/api/v1/dashboard')->assertOk()->json('data'))->not->toHaveKey('leave');

    Sanctum::actingAs($this->principal, [...$base, 'leave.approve']);
    $home = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');
    expect($home)->toHaveKey('leave')
        ->and($home['leave']['waiting'])->toBe(2);
});

it('marks results, approve leave and staff as built on the app', function () {
    $rows = collect(AppCatalogue::app(Abilities::catalogue(false), false))->flatten(1)->keyBy('ability');

    foreach (['exams.results', 'leave.approve', 'staff.view'] as $ability) {
        expect($rows[$ability]['ready'] ?? null)->toBeTrue();
    }
});

it('keeps a view-only tick read-only over the API, and tells the app the action ticks', function () {
    Sanctum::actingAs($this->teacher, ['homework.view']);
    $this->postJson('/api/v1/homework', ['title' => 'x'])->assertForbidden()->assertJsonPath('code', 'missing_ability');

    Sanctum::actingAs($this->teacher, ['exam.marks.register']);
    $this->postJson('/api/v1/marks/sheet', [])->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->postJson('/api/v1/marks/sheet/submit', [])->assertForbidden()->assertJsonPath('code', 'missing_ability');

    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));
    expect($this->getJson('/api/v1/auth/me')->assertOk()->json('data.abilities'))
        ->toContain('homework.view', 'homework.view:add', 'homework.view:edit', 'homework.view:delete')
        ->toContain('exam.marks.register', 'exam.marks.register:edit');
});
