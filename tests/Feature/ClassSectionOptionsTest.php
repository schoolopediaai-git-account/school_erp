<?php

use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;

/*
| The Class and Section dropdowns every screen shares: classes in school
| order, then only the chosen class's running sections - and, for a teacher,
| only what they teach.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    // Made out of order: the list must follow the school's sequence.
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->c = Section::create(['school_id' => $this->school->id, 'name' => 'C']);

    $this->six->sections()->attach([
        $this->b->id => ['school_id' => $this->school->id, 'is_active' => true],
        $this->a->id => ['school_id' => $this->school->id, 'is_active' => true],
        // Switched off for Class VI: never offered.
        $this->c->id => ['school_id' => $this->school->id, 'is_active' => false],
    ]);
    $this->seven->sections()->attach($this->c->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(TeachingScope::class)->forget();

    $this->dropdowns = app(ClassSectionOptions::class);
});

it('lists the classes the school runs, in school order', function () {
    expect($this->dropdowns->classes())->toBe([$this->six->id => 'Class VI', $this->seven->id => 'Class VII']);

    // A class switched off is not offered.
    $this->seven->update(['is_active' => false]);

    expect($this->dropdowns->classes())->toBe([$this->six->id => 'Class VI']);
});

it('lists only the chosen class’s running sections, by name, and none without a class', function () {
    expect($this->dropdowns->sections($this->six->id))->toBe([$this->a->id => 'A', $this->b->id => 'B'])
        ->and($this->dropdowns->sections($this->seven->id))->toBe([$this->c->id => 'C'])
        ->and($this->dropdowns->sections(null))->toBe([])
        ->and($this->dropdowns->sections(0))->toBe([]);
});

it('narrows both lists to what a teacher teaches', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    expect($this->dropdowns->classes($teacher))->toBe([$this->six->id => 'Class VI'])
        ->and($this->dropdowns->sections($this->six->id, $teacher))->toBe([$this->a->id => 'A'])
        ->and($this->dropdowns->sections($this->seven->id, $teacher))->toBe([]);
});
