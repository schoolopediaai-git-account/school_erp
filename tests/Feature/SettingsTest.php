<?php

use App\Livewire\SessionSwitcher;
use App\Livewire\Settings\AcademicSessionMaster;
use App\Livewire\Settings\ClassMaster;
use App\Livewire\Settings\SchoolProfile;
use App\Livewire\Settings\SectionMaster;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->s2526 = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    $this->s2627 = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();

    // The principal: every Add, Edit and Delete, and the System pages
    // (School details, Sessions). The admin lost the System pages by
    // default on 2026-12-07; they are ticks of their own since then.
    $this->user = User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]);
    $this->other = User::factory()->create();
});

// ------------------------------------------------------------ class master

it('adds a class', function () {
    Livewire::actingAs($this->user)
        ->test(ClassMaster::class)
        ->set('classForm', ['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60, 'stream_code' => '', 'is_active' => true])
        ->call('saveClass')
        ->assertHasNoErrors();

    expect(SchoolClass::where('code', 'VI')->exists())->toBeTrue();
});

it('refuses a duplicate class code', function () {
    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI']);

    Livewire::actingAs($this->user)
        ->test(ClassMaster::class)
        ->set('classForm', ['code' => 'VI', 'name' => 'Another', 'sequence' => 10, 'stream_code' => '', 'is_active' => true])
        ->call('saveClass')
        ->assertHasErrors(['classForm.code']);
});

it('orders classes by teaching sequence, not alphabetically', function () {
    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'X', 'name' => 'Class X', 'sequence' => 100]);
    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'II', 'name' => 'Class II', 'sequence' => 20]);

    expect(SchoolClass::query()->ordered()->pluck('code')->all())->toBe(['II', 'X']);
});

it('will not delete a class that has students enrolled', function () {
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI']);
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->s2627->id,
        'student_id' => $student->id,
        'school_class_id' => $class->id,
    ]);

    Livewire::actingAs($this->user)
        ->test(ClassMaster::class)
        ->set('confirmingClass', $class->id)
        ->call('deleteClass');

    expect(SchoolClass::find($class->id))->not->toBeNull();
});

// ---------------------------------------------------------- section master

it('adds a section on its own master', function () {
    Livewire::actingAs($this->user)
        ->test(SectionMaster::class)
        ->set('form', ['name' => 'A', 'is_active' => true])
        ->call('save')
        ->assertHasNoErrors();

    expect(Section::where('name', 'A')->exists())->toBeTrue();
});

it('refuses a duplicate section name', function () {
    Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    Livewire::actingAs($this->user)
        ->test(SectionMaster::class)
        ->set('form', ['name' => 'A', 'is_active' => true])
        ->call('save')
        ->assertHasErrors(['form.name']);
});

it('shows which classes run a section', function () {
    $section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI']);
    $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);

    // The link read from the section's side - the same foreign key.
    Livewire::actingAs($this->user)
        ->test(SectionMaster::class)
        ->assertSee('VI');
});

it('will not delete a section that has students in it', function () {
    $section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI']);
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->s2627->id,
        'student_id' => $student->id,
        'school_class_id' => $class->id,
        'section_id' => $section->id,
    ]);

    Livewire::actingAs($this->user)
        ->test(SectionMaster::class)
        ->set('confirmingDelete', $section->id)
        ->call('delete');

    expect(Section::find($section->id))->not->toBeNull();
});

it('removes an unused section and its class links', function () {
    $section = Section::create(['school_id' => $this->school->id, 'name' => 'D']);
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI']);
    $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);

    Livewire::actingAs($this->user)
        ->test(SectionMaster::class)
        ->set('confirmingDelete', $section->id)
        ->call('delete');

    expect(Section::find($section->id))->toBeNull()
        ->and($class->fresh()->sections)->toHaveCount(0);
});

// -------------------------------------------------- class-section assignment

it('assigns and removes a section on a class', function () {
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI']);
    $section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $component = Livewire::actingAs($this->user)
        ->test(ClassMaster::class)
        ->set('selected', $class->id)
        ->call('toggleSection', $section->id);

    expect($class->fresh()->sections)->toHaveCount(1);

    $component->call('toggleSection', $section->id);

    expect($class->fresh()->sections)->toHaveCount(0);
});

it('will not unassign a section that has students in it', function () {
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI']);
    $section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->s2627->id,
        'student_id' => $student->id,
        'school_class_id' => $class->id,
        'section_id' => $section->id,
    ]);

    Livewire::actingAs($this->user)
        ->test(ClassMaster::class)
        ->set('selected', $class->id)
        ->call('toggleSection', $section->id);

    expect($class->fresh()->sections)->toHaveCount(1);
});

// --------------------------------------------------------- session master

it('adds a session and can edit a previous one', function () {
    $component = Livewire::actingAs($this->user)
        ->test(AcademicSessionMaster::class)
        ->set('form', [
            'name' => '2027-28', 'code' => '', 'starts_on' => '2027-04-01',
            'ends_on' => '2028-03-31', 'note' => '', 'is_current' => false, 'is_locked' => false,
        ])
        ->call('save')
        ->assertHasNoErrors();

    expect(AcademicSession::where('name', '2027-28')->exists())->toBeTrue();

    $component->call('edit', $this->s2526->id)
        ->set('form.note', 'Closed at year end')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->s2526->fresh()->note)->toBe('Closed at year end');
});

it('refuses a session that ends before it starts', function () {
    Livewire::actingAs($this->user)
        ->test(AcademicSessionMaster::class)
        ->set('form', [
            'name' => '2028-29', 'code' => '', 'starts_on' => '2028-04-01',
            'ends_on' => '2027-03-31', 'note' => '', 'is_current' => false, 'is_locked' => false,
        ])
        ->call('save')
        ->assertHasErrors(['form.ends_on']);
});

it('keeps exactly one school default', function () {
    Livewire::actingAs($this->user)
        ->test(AcademicSessionMaster::class)
        ->set('confirmingDefault', $this->s2526->id)
        ->call('makeDefault');

    expect(AcademicSession::where('is_current', true)->count())->toBe(1)
        ->and($this->s2526->fresh()->is_current)->toBeTrue()
        ->and($this->s2627->fresh()->is_current)->toBeFalse();
});

it('will not delete the default session', function () {
    Livewire::actingAs($this->user)
        ->test(AcademicSessionMaster::class)
        ->set('confirmingDelete', $this->s2627->id)
        ->call('delete');

    expect(AcademicSession::find($this->s2627->id))->not->toBeNull();
});

// ------------------------------------------------ per-user session switching

it('defaults a user to the school default session', function () {
    $this->actingAs($this->user);
    app(SchoolContext::class)->forget();

    expect(app(SchoolContext::class)->sessionId())->toBe($this->s2627->id)
        ->and(app(SchoolContext::class)->isFollowingDefault())->toBeTrue();
});

it('switches one user without touching anybody else', function () {
    // The whole point: an accountant opening last year must not move the
    // ground under a teacher marking today's attendance.
    Livewire::actingAs($this->user)
        ->test(SessionSwitcher::class)
        ->call('switchTo', $this->s2526->id);

    expect($this->user->fresh()->academic_session_id)->toBe($this->s2526->id)
        ->and($this->other->fresh()->academic_session_id)->toBeNull();

    $this->actingAs($this->user);
    app(SchoolContext::class)->forget();
    expect(app(SchoolContext::class)->sessionId())->toBe($this->s2526->id);

    $this->actingAs($this->other);
    app(SchoolContext::class)->forget();
    expect(app(SchoolContext::class)->sessionId())->toBe($this->s2627->id);
});

it('lets a user go back to following the school default', function () {
    Livewire::actingAs($this->user)
        ->test(SessionSwitcher::class)
        ->call('switchTo', $this->s2526->id)
        ->call('followDefault');

    expect($this->user->fresh()->academic_session_id)->toBeNull();

    $this->actingAs($this->user);
    app(SchoolContext::class)->forget();
    expect(app(SchoolContext::class)->sessionId())->toBe($this->s2627->id);
});

it('changing the school default does not move a user who chose their own', function () {
    Livewire::actingAs($this->user)
        ->test(SessionSwitcher::class)
        ->call('switchTo', $this->s2526->id);

    Livewire::actingAs($this->other)
        ->test(AcademicSessionMaster::class)
        ->set('confirmingDefault', $this->s2526->id)
        ->call('makeDefault');

    // The chooser still points where they pointed; the follower moved.
    expect($this->user->fresh()->academic_session_id)->toBe($this->s2526->id)
        ->and($this->other->fresh()->academic_session_id)->toBeNull();
});

it('shows a user only the enrolments of their own session', function () {
    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI']);
    $classLast = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V']);
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->s2627->id,
        'student_id' => $student->id, 'school_class_id' => $class->id,
    ]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->s2526->id,
        'student_id' => $student->id, 'school_class_id' => $classLast->id,
    ]);

    $this->actingAs($this->user);
    app(SchoolContext::class)->forget();
    expect($student->fresh()->currentEnrollment->schoolClass->code)->toBe('VI');

    $this->user->forceFill(['academic_session_id' => $this->s2526->id])->save();
    $this->actingAs($this->user->fresh());
    app(SchoolContext::class)->forget();
    expect($student->fresh()->currentEnrollment->schoolClass->code)->toBe('V');
});

// ----------------------------------------------------------- school profile

it('saves the school details', function () {
    Livewire::actingAs($this->user)
        ->test(SchoolProfile::class)
        ->set('form.name', 'Schoolopedia Public School')
        ->set('form.board', 'ICSE')
        ->set('form.udise_code', '09876543210')
        ->set('form.city', 'New Delhi')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->school->fresh()->name)->toBe('Schoolopedia Public School')
        ->and($this->school->fresh()->board_code)->toBe('ICSE');
});

it('checks the UDISE code length and the established year', function () {
    Livewire::actingAs($this->user)
        ->test(SchoolProfile::class)
        ->set('form.udise_code', '123')
        ->set('form.established_year', now()->year + 5)
        ->call('save')
        ->assertHasErrors(['form.udise_code', 'form.established_year']);
});

it('stores the logo through the shared upload handler', function () {
    Storage::fake('local');

    Livewire::actingAs($this->user)
        ->test(SchoolProfile::class)
        ->set('logo', UploadedFile::fake()->image('logo.png', 800, 800))
        ->call('save')
        ->assertHasNoErrors();

    $school = $this->school->fresh();

    // Same handler as every other file: WebP, private disk.
    expect($school->logo_path)->toEndWith('.webp')
        ->and($school->hasLogo())->toBeTrue();

    Storage::disk('local')->assertExists($school->logo_path);
});

it('serves the placeholder when the logo file has gone missing', function () {
    Storage::fake('local');

    $this->school->forceFill(['logo_disk' => 'local', 'logo_path' => 'logos/gone.webp'])->save();
    app(SchoolContext::class)->forget();

    $response = $this->actingAs($this->user)->get(route('files.logo'));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('image/svg+xml');
});

it('removes the logo and deletes the file', function () {
    Storage::fake('local');

    $component = Livewire::actingAs($this->user)
        ->test(SchoolProfile::class)
        ->set('logo', UploadedFile::fake()->image('logo.png', 400, 400))
        ->call('save');

    $path = $this->school->fresh()->logo_path;

    $component->call('removeLogo');

    expect($this->school->fresh()->logo_path)->toBeNull();
    Storage::disk('local')->assertMissing($path);
});
