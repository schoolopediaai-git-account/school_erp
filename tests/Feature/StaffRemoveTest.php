<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\StaffList;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\StaffService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Staff -> Remove: one person, or every ticked one. A class teacher or a
| subject teacher of this session cannot be removed - no menu entry, no tick
| box, and the service refuses too (owner, 2026-10-31).
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->maths = Subject::create(['school_id' => $this->school->id, 'code' => 'MATH', 'name' => 'Mathematics', 'category' => 'SCHOLASTIC', 'sort_order' => 1]);

    $make = fn (string $first) => Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => $first]);
    $this->classTeacher = $make('Kavita');
    $this->subjectTeacher = $make('Suresh');
    $this->free = $make('Ramesh');
    $this->alsoFree = $make('Pooja');

    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $this->classTeacher->id,
    ]);
    SubjectTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'subject_id' => $this->maths->id, 'staff_id' => $this->subjectTeacher->id,
    ]);
});

it('says which people are class or subject teachers this session', function () {
    $blocks = app(StaffService::class)->removalBlocks([$this->classTeacher->id, $this->subjectTeacher->id, $this->free->id]);

    expect($blocks)->toHaveKeys([$this->classTeacher->id, $this->subjectTeacher->id])
        ->and($blocks)->not->toHaveKey($this->free->id)
        ->and($blocks[$this->classTeacher->id])->toBe('class teacher this session')
        ->and($blocks[$this->subjectTeacher->id])->toBe('subject teacher this session');
});

it('lets last session\'s teacher go', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $old->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $this->free->id,
    ]);

    expect(app(StaffService::class)->removalBlocks([$this->free->id]))->toBe([]);
});

it('refuses to remove a class teacher in the service', function () {
    app(StaffService::class)->delete($this->classTeacher);
})->throws(DomainRefusal::class);

it('offers Remove only for people who are not teaching a class this session', function () {
    Livewire::actingAs($this->user)
        ->test(StaffList::class)
        ->assertSee('confirmDelete('.$this->free->id.')', false)
        ->assertDontSee('confirmDelete('.$this->classTeacher->id.')', false)
        ->assertDontSee('confirmDelete('.$this->subjectTeacher->id.')', false)
        ->assertSee('data-guide="tick"', false);
});

it('will not open the dialog for a class teacher', function () {
    Livewire::actingAs($this->user)
        ->test(StaffList::class)
        ->call('confirmDelete', $this->classTeacher->id)
        ->assertSet('confirmingId', null);

    expect(Staff::find($this->classTeacher->id))->not->toBeNull();
});

it('ticks the whole page except the teachers, and removes them all together', function () {
    $ids = [$this->classTeacher->id, $this->subjectTeacher->id, $this->free->id, $this->alsoFree->id];

    $page = Livewire::actingAs($this->user)
        ->test(StaffList::class)
        ->call('togglePage', $ids);

    expect(array_map('intval', $page->get('selected')))->toEqualCanonicalizing([$this->free->id, $this->alsoFree->id]);

    $page->call('askRemoveTicked')
        ->assertSet('removingTicked', true)
        ->assertSee('Remove 2 people?')
        ->call('delete')
        ->assertSet('selected', [])
        ->assertSet('removingTicked', false);

    expect(Staff::find($this->free->id))->toBeNull()
        ->and(Staff::find($this->alsoFree->id))->toBeNull()
        ->and(Staff::withTrashed()->find($this->free->id))->not->toBeNull()
        ->and(Staff::find($this->classTeacher->id))->not->toBeNull()
        ->and(Staff::find($this->subjectTeacher->id))->not->toBeNull();
});

it('ticks everybody the filters leave on every page, but never a teacher', function () {
    $page = Livewire::actingAs($this->user)
        ->test(StaffList::class)
        ->call('selectAllMatching');

    expect(array_map('intval', $page->get('selected')))->toEqualCanonicalizing([$this->free->id, $this->alsoFree->id]);
});

it('keeps somebody made a class teacher after they were ticked', function () {
    $page = Livewire::actingAs($this->user)
        ->test(StaffList::class)
        ->call('togglePage', [$this->free->id, $this->alsoFree->id]);

    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => null, 'staff_id' => $this->alsoFree->id,
    ]);

    $page->call('askRemoveTicked')->call('delete');

    expect(Staff::find($this->free->id))->toBeNull()
        ->and(Staff::find($this->alsoFree->id))->not->toBeNull();
});

it('gives no tick boxes to somebody who may not remove staff', function () {
    $this->actingAs($this->user);
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['staff.view'], true);
    $permissions->setMany($role, PageActions::EVERYDAY, false);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    Livewire::actingAs($viewer)
        ->test(StaffList::class)
        ->assertSee('Ramesh')
        ->assertDontSee('data-guide="tick"', false)
        ->call('togglePage', [$this->free->id])
        ->assertSet('selected', []);
});
