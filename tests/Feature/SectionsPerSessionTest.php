<?php

use App\Livewire\Academics\ClassTeachers;
use App\Livewire\Settings\ClassMaster;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\SchoolSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Sections per academic session (docs/design/sections-per-session-plan.md):
| which sections a class runs belongs to one session, and the ERP adds, edits
| and shows the session picked in the top bar.
*/

beforeEach(function () {
    $this->seed(SchoolSeeder::class);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->structure = app(AcademicStructureService::class);
    $this->current = app(SchoolContext::class)->defaultSession();

    $this->six = SchoolClass::create(['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['name' => 'A']);
    $this->b = Section::create(['name' => 'B']);
    $this->c = Section::create(['name' => 'C']);
    $this->structure->assignSection($this->six, $this->a);
    $this->structure->assignSection($this->six, $this->b);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
});

/** A user looking at another year from the top bar. */
function viewSession(User $user, AcademicSession $session): void
{
    app(SchoolContext::class)->switchTo($user, $session);
    test()->actingAs($user);
    app(SchoolContext::class)->forget();
}

it('writes the sections into the current session', function () {
    expect(DB::table('school_class_section')->where('school_class_id', $this->six->id)->pluck('academic_session_id')->unique()->all())
        ->toBe([$this->current->id]);
});

it('opens a new session with a copy of the default session’s sections, then edits each on its own', function () {
    DB::table('school_class_section')->where('section_id', $this->b->id)->update(['capacity' => 35]);

    $next = $this->structure->saveSession(['name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']);

    $row = DB::table('school_class_section')->where('academic_session_id', $next->id)->where('section_id', $this->b->id)->first();
    expect(DB::table('school_class_section')->where('academic_session_id', $next->id)->count())->toBe(2)
        ->and($row->capacity)->toBe(35);

    // Section C only in the new year.
    viewSession($this->admin, $next);
    $this->structure->assignSection($this->six, $this->c);
    expect(app(ClassSectionOptions::class)->sections($this->six->id))->toBe([$this->a->id => 'A', $this->b->id => 'B', $this->c->id => 'C']);

    // The current year is untouched.
    viewSession($this->admin, $this->current);
    expect(app(ClassSectionOptions::class)->sections($this->six->id))->toBe([$this->a->id => 'A', $this->b->id => 'B']);
});

it('takes a section off only the year picked in the top bar', function () {
    $next = $this->structure->saveSession(['name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']);

    viewSession($this->admin, $next);
    $this->structure->detachSection($this->six, $this->b);

    expect(app(ClassSectionOptions::class)->sections($this->six->id))->toBe([$this->a->id => 'A']);
    expect($this->six->sectionsIn($this->current->id)->pluck('sections.id')->all())->toBe([$this->a->id, $this->b->id]);
});

it('shows Class teachers the sections of the year picked in the top bar', function () {
    $next = $this->structure->saveSession(['name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']);
    viewSession($this->admin, $next);
    $this->structure->detachSection($this->six, $this->b);

    Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->six->id])
        ->test(ClassTeachers::class)
        ->assertViewHas('sectionOptions', [$this->a->id => 'A'])
        ->assertViewHas('sections', fn ($rows) => $rows->pluck('key')->all() === [$this->a->id]);

    viewSession($this->admin, $this->current);

    Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->six->id])
        ->test(ClassTeachers::class)
        ->assertViewHas('sectionOptions', [$this->a->id => 'A', $this->b->id => 'B']);
});

it('ticks sections on Settings → Classes for the picked year, and not in a closed one', function () {
    $next = $this->structure->saveSession(['name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']);
    viewSession($this->admin, $next);

    Livewire::actingAs($this->admin)->withQueryParams(['selected' => $this->six->id])
        ->test(ClassMaster::class)
        ->assertSee('Sections run by Class VI in 2027-28')
        ->call('toggleSection', $this->c->id);

    expect($this->six->sectionsIn($next->id)->pluck('sections.id')->all())->toContain($this->c->id)
        ->and($this->six->sectionsIn($this->current->id)->pluck('sections.id')->all())->not->toContain($this->c->id);

    $next->update(['is_locked' => true]);
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)->withQueryParams(['selected' => $this->six->id])
        ->test(ClassMaster::class)
        ->call('toggleSection', $this->a->id)
        ->assertDispatched('toast', variant: 'error');

    expect($this->six->sectionsIn($next->id)->pluck('sections.id')->all())->toContain($this->a->id);
});

it('copies a year only once, and a class removed takes every year’s sections with it', function () {
    $next = $this->structure->saveSession(['name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']);

    expect($this->structure->copyClassSections($this->current->id, $next->id))->toBe(0); // already copied; safe again

    $this->structure->deleteClass($this->six);

    expect(DB::table('school_class_section')->where('school_class_id', $this->six->id)->count())->toBe(0);
});
