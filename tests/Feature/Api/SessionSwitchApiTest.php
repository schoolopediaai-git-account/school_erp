<?php

use App\Models\AcademicSession;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use Laravel\Sanctum\Sanctum;

/*
| The app's session switch: GET /sessions and POST /sessions/switch, the same
| switch as the web top bar. It writes users.academic_session_id only, so it
| moves this login's view and nobody else's. Staff and parents alike.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->old = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->now = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();

    $this->teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);
    $this->colleague = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);
});

it('lists the school’s sessions newest first, on the default', function () {
    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $this->getJson('/api/v1/sessions')
        ->assertOk()
        ->assertExactJson([
            'data' => [
                ['id' => $this->now->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true, 'is_selected' => true],
                ['id' => $this->old->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false, 'is_selected' => false],
            ],
            'following_default' => true,
        ]);
});

it('switches this login to last year, and nobody else', function () {
    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $res = $this->postJson('/api/v1/sessions/switch', ['academic_session_id' => $this->old->id])->assertOk();

    expect($res->json('following_default'))->toBeFalse()
        ->and($res->json('data.0'))->toMatchArray(['id' => $this->now->id, 'is_current' => true, 'is_selected' => false])
        ->and($res->json('data.1'))->toMatchArray(['id' => $this->old->id, 'is_current' => false, 'is_selected' => true])
        ->and($this->teacher->fresh()->academic_session_id)->toBe($this->old->id)
        ->and($this->colleague->fresh()->academic_session_id)->toBeNull();

    // The list and the profile agree with it afterwards.
    app(SchoolContext::class)->forget();
    $this->getJson('/api/v1/sessions')->assertOk()->assertJsonPath('data.1.is_selected', true)->assertJsonPath('following_default', false);
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.session', ['id' => $this->old->id, 'name' => '2025-26']);
});

it('follows the school default again with null', function () {
    $this->teacher->forceFill(['academic_session_id' => $this->old->id])->save();
    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $this->postJson('/api/v1/sessions/switch', ['academic_session_id' => null])
        ->assertOk()
        ->assertJsonPath('following_default', true)
        ->assertJsonPath('data.0.is_selected', true)
        ->assertJsonPath('data.1.is_selected', false);

    expect($this->teacher->fresh()->academic_session_id)->toBeNull();

    app(SchoolContext::class)->forget();
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.session', ['id' => $this->now->id, 'name' => '2026-27']);
});

it('refuses another school’s session, a missing one, a missing key and a non-number with 422', function () {
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $theirs = AcademicSession::query()->withoutGlobalScopes()->create([ // scope-exempt: test fixture for a second school
        'school_id' => $other->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    foreach ([['academic_session_id' => $theirs->id], ['academic_session_id' => 999999], [], ['academic_session_id' => 'abc']] as $body) {
        $this->postJson('/api/v1/sessions/switch', $body)->assertUnprocessable()->assertJsonValidationErrors('academic_session_id');
    }

    // Nothing moved.
    expect($this->teacher->fresh()->academic_session_id)->toBeNull();

    // Their session is not in the list either.
    expect($this->getJson('/api/v1/sessions')->json('data.*.id'))->toBe([$this->now->id, $this->old->id]);
});

it('lets a parent token switch too', function () {
    $parent = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent'])->id]);
    $family = Family::create(['school_id' => $this->school->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'name' => 'Subodh', 'user_id' => $parent->id]);
    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();

    Sanctum::actingAs($parent, Abilities::for($parent));

    $this->getJson('/api/v1/sessions')->assertOk()->assertJsonPath('following_default', true);
    $this->postJson('/api/v1/sessions/switch', ['academic_session_id' => $this->old->id])
        ->assertOk()
        ->assertJsonPath('data.1.is_selected', true);

    expect($parent->fresh()->academic_session_id)->toBe($this->old->id);
});

it('turns down anybody without a token', function () {
    $this->getJson('/api/v1/sessions')->assertUnauthorized();
    $this->postJson('/api/v1/sessions/switch', ['academic_session_id' => $this->old->id])->assertUnauthorized();
});
