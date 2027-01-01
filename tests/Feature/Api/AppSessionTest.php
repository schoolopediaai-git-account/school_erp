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
| The app has no session switch (owner, 2026-12-31): every /api/v1 request
| works in the school's current session, whatever the user picked on the web.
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
});

it('works in the school’s current session for staff, whatever they picked on the website', function () {
    $this->teacher->forceFill(['academic_session_id' => $this->old->id])->save();
    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $this->getJson('/api/v1/auth/me')->assertOk()
        ->assertJsonPath('data.session', ['id' => $this->now->id, 'name' => '2026-27']);

    // What every session-bound query of that request read.
    expect(app(SchoolContext::class)->sessionId())->toBe($this->now->id)
        // Their pick on the website is left alone.
        ->and($this->teacher->fresh()->academic_session_id)->toBe($this->old->id);
});

it('does the same for a parent', function () {
    $parent = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent'])->id]);
    $family = Family::create(['school_id' => $this->school->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'name' => 'Subodh', 'user_id' => $parent->id]);
    $parent->forceFill(['academic_session_id' => $this->old->id])->save();
    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();

    Sanctum::actingAs($parent, Abilities::for($parent));

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.session.id', $this->now->id);
    expect(app(SchoolContext::class)->sessionId())->toBe($this->now->id);
});

it('moves the app on when the school starts a new year', function () {
    $next = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31', 'is_current' => false,
    ]);
    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    // A coming session that is only on the list is not used.
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.session.id', $this->now->id);

    $this->now->update(['is_current' => false]);
    $next->update(['is_current' => true]);
    app(SchoolContext::class)->forget();

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.session.id', $next->id);
});

it('keeps the website on the session the user picked', function () {
    $this->teacher->forceFill(['academic_session_id' => $this->old->id])->save();
    $this->actingAs($this->teacher);
    app(SchoolContext::class)->forget();

    expect(app(SchoolContext::class)->sessionId())->toBe($this->old->id);
});

it('has no session list or switch, so an older app hides its own', function () {
    Sanctum::actingAs($this->teacher, ['attendance.mark']);

    $this->getJson('/api/v1/sessions')->assertNotFound();
    $this->postJson('/api/v1/sessions/switch', ['academic_session_id' => $this->old->id])->assertNotFound();

    expect($this->teacher->fresh()->academic_session_id)->toBeNull();
});
