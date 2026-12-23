<?php

use App\Livewire\Homework\HomeworkList;
use App\Livewire\NotificationBell;
use App\Livewire\NotificationCenter;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\HomeworkCompletion;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Services\HomeworkService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| "Done" on the Homework screen (M06-01, owner 2026-09-26): a parent marks a
| child's homework done, the teacher who set it sees it in the bell and on the
| Notifications page, and the link opens that homework. Staff read "1 / 2" on
| the list and who it was in the side panel. Every rule is HomeworkService's.
|
| Saturday 26 September 2026, 14:32 in Kolkata.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-26 14:32:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    foreach ([$this->six, $this->eight] as $class) {
        foreach ([$this->a, $this->b] as $section) {
            $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
        }
    }

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $teacherRole->id]);
    $staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->teacher->id,
    ]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);

    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $child = fn (SchoolClass $class, Section $section, array $overrides = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $class->id, 'section_id' => $section->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2014-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $admin->id);

    // Tushar (VI A) and his brother Tamal (VIII B); Anil, another family's, in VI A.
    $this->tushar = $child($this->six, $this->a);
    $this->tamal = $child($this->eight, $this->b, ['first_name' => 'Tamal', 'sibling_ids' => [$this->tushar->id]]);
    $this->anil = $child($this->six, $this->a, ['first_name' => 'Anil', 'last_name' => 'Sen', 'father_name' => 'Amit Sen',
        'father_mobile' => '9830000000', 'mother_name' => 'Rita Sen', 'emergency_name' => 'Amit Sen', 'emergency_mobile' => '9830000000']);
    Enrollment::query()->where('student_id', $this->tushar->id)->update(['roll_no' => '7']);
    Enrollment::query()->where('student_id', $this->anil->id)->update(['roll_no' => '2']);

    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => Role::where('code', 'parent')->value('id')]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->parent->id]);
    app(TeachingScope::class)->forget();

    $this->homework = app(HomeworkService::class)->save($this->teacher, [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Fractions worksheet',
    ]);
    app(TeachingScope::class)->forget();
});

it('lets a parent mark a child’s homework done from the list, and says who was told', function () {
    Livewire::actingAs($this->parent)->test(HomeworkList::class)
        ->assertSee('Mark as done')
        ->call('markDone', $this->homework->id, $this->tushar->id)
        ->assertDispatched('toast', message: 'Marked done for Tushar. Asha Rao is told.', variant: 'success')
        ->assertDontSee('Mark as done')
        ->assertSee('Done');

    expect(HomeworkCompletion::query()->sole()->student_id)->toBe($this->tushar->id)
        ->and($this->teacher->notifications()->count())->toBe(1);
});

it('shows when and by whom in the side panel, with Undo', function () {
    app(HomeworkService::class)->markDone($this->parent, $this->homework, $this->tushar);

    Livewire::actingAs($this->parent)->withQueryParams(['homework' => $this->homework->id])->test(HomeworkList::class)
        ->assertSet('viewingId', $this->homework->id)
        ->assertSee('Tushar Das')
        ->assertSee('26 Sep 2026, 14:32')
        ->assertSee('by Subodh Das')
        ->assertSee('Undo')
        ->call('undoDone', $this->homework->id, $this->tushar->id)
        ->assertSee('Mark as done')
        ->assertDontSee('26 Sep 2026, 14:32');

    expect(HomeworkCompletion::query()->count())->toBe(0);
});

it('offers the button only for the child in that section, following the child chip', function () {
    // Tamal's own homework, VIII B.
    $eighth = app(HomeworkService::class)->save(User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]), [
        'school_class_id' => $this->eight->id, 'section_id' => $this->b->id, 'title' => 'Map work',
    ]);
    app(TeachingScope::class)->forget();

    $screen = Livewire::actingAs($this->parent)->test(HomeworkList::class)
        ->assertSee('Mark as done for Tushar Das')
        ->assertSee('Mark as done for Tamal Das');

    $screen->set('student', $this->tamal->id)
        ->assertSee('Map work')
        ->assertDontSee('Fractions worksheet')
        ->assertSee('Mark as done for Tamal Das')
        ->assertDontSee('Mark as done for Tushar Das');

    expect($eighth->id)->toBeInt();
});

it('refuses a hand-made call for another family’s child, with a toast rather than a crash', function () {
    Livewire::actingAs($this->parent)->test(HomeworkList::class)
        ->call('markDone', $this->homework->id, $this->anil->id)
        ->assertDispatched('toast', message: 'You can mark homework done only for your own child.', variant: 'error');

    expect(HomeworkCompletion::query()->count())->toBe(0);
});

it('gives staff no button: the list says 1 / 2 and the panel lists the section by roll', function () {
    app(HomeworkService::class)->markDone($this->parent, $this->homework, $this->tushar);

    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->assertDontSee('Mark as done')
        ->assertSeeInOrder(['Done', '1 / 2'])
        ->call('view', $this->homework->id)
        ->assertSee('Who has done it')
        ->assertSeeInOrder(['Anil Sen', 'Not yet', 'Tushar Das', 'Done', '26 Sep 2026, 14:32', 'by Subodh Das'])
        ->call('markDone', $this->homework->id, $this->tushar->id)
        ->assertDispatched('toast', message: 'Homework is marked done by the child’s parent.', variant: 'error');

    // The teacher's hand-made call changed nothing.
    expect(HomeworkCompletion::query()->count())->toBe(1);
});

it('shows the teacher the notice in the bell and on the page, and opens that homework', function () {
    app(HomeworkService::class)->markDone($this->parent, $this->homework, $this->tushar);
    $notice = $this->teacher->notifications()->sole();

    Livewire::actingAs($this->teacher)->test(NotificationBell::class)
        ->assertSee('Homework done: Fractions worksheet')
        ->assertSee('Tushar Das · Class VI / A · Roll 7 — marked done by Subodh Das on 26 Sep 2026, 14:32')
        // Success accent: the green bar, not the default amber.
        ->assertSeeHtml('bg-success');

    Livewire::actingAs($this->teacher)->test(NotificationCenter::class)
        ->assertSee('Homework done: Fractions worksheet')
        ->assertSee('marked done by Subodh Das')
        ->call('open', $notice->id)
        ->assertRedirect('/homework?homework='.$this->homework->id);

    // Where it points opens the homework's panel for her.
    $this->actingAs($this->teacher)->get('/homework?homework='.$this->homework->id)
        ->assertOk()
        ->assertSee('Who has done it');
});
