<?php

use App\Exceptions\LedgerIsAppendOnly;
use App\Livewire\Settings\ActivityLog as ActivityLogScreen;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\FeeStructureService;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Who did what, when, on which screen (M01-21, M22-06). Append-only, secrets
| redacted, and a logging failure never takes down the thing being logged.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create([
        'name' => 'School Admin',
        'role_id' => Role::where('code', 'super_admin')->value('id'),
    ]);

    $this->actingAs($this->admin);
});

it('records a record being made, with who made it', function () {
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $row = ActivityLog::where('subject_type', 'SchoolClass')->where('subject_id', $class->id)->first();

    expect($row)->not->toBeNull();
    expect($row->action)->toBe('created');
    expect($row->user_id)->toBe($this->admin->id);
    expect($row->user_name)->toBe('School Admin');
    expect($row->summary)->toContain('Class V');
});

it('records only the fields that actually moved, with their old and new values', function () {
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $class->update(['name' => 'Class Five', 'sequence' => 50]);

    $row = ActivityLog::where('action', 'updated')->latest('id')->first();

    expect($row->changed_fields)->toHaveKey('name');
    expect($row->changed_fields)->not->toHaveKey('sequence');   // set, but unchanged
    expect($row->changed_fields['name']['from'])->toBe('Class V');
    expect($row->changed_fields['name']['to'])->toBe('Class Five');
    expect($row->summary)->toContain('name');
});

it('writes nothing when a save changes nothing', function () {
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $before = ActivityLog::count();
    $class->update(['name' => 'Class V']);

    expect(ActivityLog::count())->toBe($before);
});

it('never writes a password into the log', function () {
    $user = User::factory()->create(['name' => 'Cashier']);

    $user->update(['password' => bcrypt('a-new-secret'), 'name' => 'Head Cashier']);

    $row = ActivityLog::where('subject_type', 'User')->where('action', 'updated')->latest('id')->first();

    expect($row->changed_fields)->toHaveKey('password');
    expect($row->changed_fields['password']['to'])->toBe('•••');
    expect(json_encode($row->changed_fields))->not->toContain('a-new-secret');
    // The ordinary field beside it is still readable.
    expect($row->changed_fields['name']['to'])->toBe('Head Cashier');
});

it('records a deletion and keeps what the record was called', function () {
    $head = app(FeeStructureService::class)->saveHead([
        'code' => 'BUS', 'name' => 'Bus fee', 'kind_code' => 'TRANSPORT',
    ]);

    $head->delete();

    $row = ActivityLog::where('action', 'deleted')->latest('id')->first();

    expect($row->subject_type)->toBe('FeeHead');
    expect($row->subject_label)->toBe('Bus fee');
    expect($row->summary)->toContain('Bus fee');
});

it('names the screen an action came from', function () {
    app(ActivityLogger::class)->log('test.action', 'Something happened');

    $row = ActivityLog::where('action', 'test.action')->first();

    expect($row)->not->toBeNull();
    expect($row->summary)->toBe('Something happened');
});

it('lets a command or a seeder name the screen it stands in for', function () {
    // The context is one per request (AppServiceProvider). A fresh instance
    // per resolve would drop this and every row would read "console".
    app(ActivityContext::class)->on('demo seed');

    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);

    expect(ActivityLog::latest('id')->value('page'))->toBe('demo seed');
});

it('can never be edited or deleted', function () {
    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $row = ActivityLog::latest('id')->first();

    expect(fn () => $row->update(['summary' => 'Nothing to see here']))->toThrow(LedgerIsAppendOnly::class);
    expect(fn () => $row->delete())->toThrow(LedgerIsAppendOnly::class);
});

it('keeps working when the log itself cannot be written', function () {
    // Drop the table under it: the class must still be created.
    Schema::drop('activity_logs');

    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);

    expect($class->exists)->toBeTrue();
    expect(SchoolClass::find($class->id))->not->toBeNull();
});

it('shows the log, filtered by person and by area', function () {
    $cashier = User::factory()->create(['name' => 'Ravi Cashier']);

    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $this->actingAs($cashier);
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Meera', 'last_name' => 'Rao']);
    $this->actingAs($this->admin);

    Livewire::test(ActivityLogScreen::class)
        ->assertSee('Class V')
        ->assertSee('Meera')
        ->set('user', $cashier->id)
        ->assertSee('Meera')
        ->assertDontSee('Class V')
        ->set('user', null)
        ->set('area', 'settings')
        ->assertSee('Class V')
        ->assertDontSee('Meera');
});

it('shows only the rows written in the session picked in the top bar', function () {
    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);

    Livewire::test(ActivityLogScreen::class)
        ->assertSee('Class IX')
        ->assertDontSee('Class V');
});

it('opens one row to show field-by-field what changed', function () {
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $class->update(['name' => 'Class Five']);

    $row = ActivityLog::where('action', 'updated')->latest('id')->first();

    expect($row)->not->toBeNull();
    expect($row->changeCount())->toBe(1);

    // The field-by-field panel is behind the toggle, not on every row.
    Livewire::test(ActivityLogScreen::class)
        ->assertDontSee('What moved')
        ->call('toggle', $row->id)
        ->assertSee('What moved')
        ->call('toggle', $row->id)
        ->assertDontSee('What moved');
});

it('is closed to somebody without the ability', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->actingAs($teacher)->get('/settings/activity')->assertForbidden();
    $this->actingAs($this->admin)->get('/settings/activity')->assertOk();
});
