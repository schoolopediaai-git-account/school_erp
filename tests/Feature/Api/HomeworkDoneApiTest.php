<?php

use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Homework;
use App\Models\HomeworkCompletion;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\HomeworkMarkedDone;
use App\Services\HomeworkService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
| "Done" on homework (M06-01, owner 2026-09-26): a parent marks their child's
| homework done once it is handed in at school, and the teacher who set it is
| told - which child, which class, which parent, and when. Every rule is
| HomeworkService's; /api/v1 repeats none of them (ADR-002, G-3).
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

    // Asha teaches VI A; Bina teaches VI B.
    $teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $teacher = function (string $first, string $last, Section $section) use ($teacherRole) {
        $user = User::factory()->create(['name' => $first.' '.$last, 'role_id' => $teacherRole->id]);
        $staff = Staff::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => $last,
            'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $user->id,
        ]);
        ClassTeacher::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'school_class_id' => $this->six->id, 'section_id' => $section->id, 'staff_id' => $staff->id,
        ]);

        return $user;
    };
    $this->teacher = $teacher('Asha', 'Rao', $this->a);
    $this->otherTeacher = $teacher('Bina', 'Roy', $this->b);

    // Two brothers, VI A and VIII B; a child of another family in VI A and
    // one in VI B.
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
    $stranger = fn (string $first, string $mobile) => [
        'first_name' => $first, 'last_name' => 'Sen', 'father_name' => $first.' Sen Sr', 'father_mobile' => $mobile,
        'mother_name' => 'Rita Sen', 'emergency_name' => $first.' Sen Sr', 'emergency_mobile' => $mobile,
    ];

    $this->tushar = $child($this->six, $this->a);
    $this->tamal = $child($this->eight, $this->b, ['first_name' => 'Tamal', 'sibling_ids' => [$this->tushar->id]]);
    $this->anil = $child($this->six, $this->a, $stranger('Anil', '9830000001'));
    $this->ravi = $child($this->six, $this->b, $stranger('Ravi', '9830000002'));

    Enrollment::query()->where('student_id', $this->tushar->id)->update(['roll_no' => '7']);
    Enrollment::query()->where('student_id', $this->anil->id)->update(['roll_no' => '2']);

    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => Role::where('code', 'parent')->value('id')]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->parent->id]);

    app(TeachingScope::class)->forget();

    // Asha sets it, so Asha is told.
    $this->homework = app(HomeworkService::class)->save($this->teacher, [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Fractions worksheet',
    ]);
    app(TeachingScope::class)->forget();
});

function doneAsParent(): void
{
    Sanctum::actingAs(test()->parent, ['homework.view']);
}

// ------------------------------------------------------------- marking

it('marks a child’s homework done and tells the teacher who set it everything', function () {
    doneAsParent();

    $response = $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])
        ->assertOk()
        ->assertJsonPath('message', 'Marked as done.');

    expect($response->json('data.id'))->toBe($this->homework->id)
        ->and($response->json('data.completion'))->toBe(['done' => true, 'marked_at' => '2026-09-26T14:32:00+05:30', 'marked_by' => 'Subodh Das'])
        ->and($response->json('data.can_mark_done'))->toBeTrue()
        // A parent is never told how the rest of the class is doing.
        ->and($response->json('data'))->not->toHaveKeys(['done_count', 'students_count']);

    $row = HomeworkCompletion::query()->sole();
    expect($row->student_id)->toBe($this->tushar->id)
        ->and($row->marked_by)->toBe($this->parent->id);

    $notice = $this->teacher->notifications()->sole();
    expect($notice->type)->toBe(HomeworkMarkedDone::class)
        ->and($notice->data)->toBe([
            'kind' => 'homework.done',
            'icon' => 'check',
            'accent' => 'success',
            'title' => 'Homework done: Fractions worksheet',
            'body' => 'Tushar Das · Class VI / A · Roll 7 — marked done by Subodh Das on 26 Sep 2026, 14:32',
            'url' => '/homework?homework='.$this->homework->id,
            'homework_id' => $this->homework->id,
            'student_id' => $this->tushar->id,
            'student_name' => 'Tushar Das',
            'class_label' => 'Class VI / A',
            'roll_no' => '7',
            'parent_name' => 'Subodh Das',
            'marked_at' => '2026-09-26T14:32:00+05:30',
        ]);

    // Nobody else is told (the parents' "New homework" is another kind).
    expect(DatabaseNotification::query()->where('data->kind', 'homework.done')->count())->toBe(1);
});

it('leaves the roll out of the notice while the section is unnumbered', function () {
    Enrollment::query()->where('student_id', $this->tushar->id)->update(['roll_no' => null]);
    doneAsParent();

    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();

    expect($this->teacher->notifications()->sole()->data)
        ->toMatchArray(['body' => 'Tushar Das · Class VI / A — marked done by Subodh Das on 26 Sep 2026, 14:32', 'roll_no' => null]);
});

it('is one fact however often it is marked: one row, one notification', function () {
    doneAsParent();

    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();
    $this->travel(5)->minutes();
    $again = $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();

    expect(HomeworkCompletion::query()->count())->toBe(1)
        ->and($this->teacher->notifications()->count())->toBe(1)
        // The first mark's time stands.
        ->and($again->json('data.completion.marked_at'))->toBe('2026-09-26T14:32:00+05:30');
});

it('takes done back, and tells nobody', function () {
    doneAsParent();
    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();

    $response = $this->deleteJson('/api/v1/homework/'.$this->homework->id.'/done?student_id='.$this->tushar->id)
        ->assertOk()
        ->assertJsonPath('message', 'Marked as not done.');

    expect($response->json('data.completion'))->toBe(['done' => false, 'marked_at' => null, 'marked_by' => null])
        ->and(HomeworkCompletion::query()->count())->toBe(0)
        // The first notice stays - it said what happened then - and no second one.
        ->and($this->teacher->notifications()->count())->toBe(1);

    // Marked again after an undo, the teacher is told again: it is a new fact.
    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();
    expect($this->teacher->notifications()->count())->toBe(2);
});

it('refuses another family’s child, even in the same section', function () {
    doneAsParent();

    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->anil->id])
        ->assertStatus(422)
        ->assertJsonPath('code', 'domain_refusal')
        ->assertJsonPath('errors.student_id.0', 'You can mark homework done only for your own child.');

    $this->deleteJson('/api/v1/homework/'.$this->homework->id.'/done?student_id='.$this->anil->id)->assertStatus(422);

    expect(HomeworkCompletion::query()->count())->toBe(0)
        ->and(DatabaseNotification::query()->where('data->kind', 'homework.done')->count())->toBe(0);
});

it('refuses their own child when the homework was set to another section', function () {
    doneAsParent();

    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tamal->id])
        ->assertStatus(422)
        ->assertJsonPath('errors.student_id.0', 'This homework was not set to Tamal Das’s class.');

    expect(HomeworkCompletion::query()->count())->toBe(0);
});

it('refuses staff: done is the parent’s to say', function () {
    Sanctum::actingAs($this->teacher, ['homework.view']);

    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Homework is marked done by the child’s parent.');

    expect(HomeworkCompletion::query()->count())->toBe(0);
});

it('asks which child, and turns away one not on the roll', function () {
    doneAsParent();

    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', [])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('student_id');
    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => 'abc'])->assertStatus(422);
    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => 999999])
        ->assertStatus(422)->assertJsonPath('errors.student_id.0', 'That child is not on the school’s roll.');
    $this->postJson('/api/v1/homework/999999/done', ['student_id' => $this->tushar->id])->assertNotFound();
});

it('needs homework.view on the token', function () {
    Sanctum::actingAs($this->parent, ['notices.view']);

    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertForbidden();
});

it('does not notify a teacher whose login is blocked, and still marks it done', function () {
    $this->teacher->forceFill(['blocked_at' => now()])->save();
    doneAsParent();

    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();

    expect(HomeworkCompletion::query()->count())->toBe(1)
        ->and(DatabaseNotification::query()->where('data->kind', 'homework.done')->count())->toBe(0);
});

// ------------------------------------------------------------ reading

it('gives a parent the child’s completion on the list and on one homework', function () {
    doneAsParent();
    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();

    $list = $this->getJson('/api/v1/homework?student_id='.$this->tushar->id)->assertOk()->json('data.0');
    expect($list['completion'])->toBe(['done' => true, 'marked_at' => '2026-09-26T14:32:00+05:30', 'marked_by' => 'Subodh Das'])
        ->and($list['can_mark_done'])->toBeTrue();

    $one = $this->getJson('/api/v1/homework/'.$this->homework->id.'?student_id='.$this->tushar->id)->assertOk()->json('data');
    expect($one['completion']['done'])->toBeTrue();

    // No child named: no completion, but still told they may mark it.
    $plain = $this->getJson('/api/v1/homework')->assertOk()->json('data.0');
    expect($plain['completion'])->toBeNull()
        ->and($plain['can_mark_done'])->toBeTrue()
        ->and($plain)->not->toHaveKeys(['done_count', 'students_count']);

    // Their other child is not in VI A: the list for him does not hold it,
    // and asked by address it says he cannot mark it.
    $tamal = $this->getJson('/api/v1/homework/'.$this->homework->id.'?student_id='.$this->tamal->id)->assertOk()->json('data');
    expect($tamal['can_mark_done'])->toBeFalse()
        ->and($tamal['completion'])->toBe(['done' => false, 'marked_at' => null, 'marked_by' => null]);
});

it('never tells a parent whether a classmate has done it', function () {
    HomeworkCompletion::create([
        'school_id' => $this->school->id, 'homework_id' => $this->homework->id,
        'student_id' => $this->anil->id, 'marked_at' => now(),
    ]);
    doneAsParent();

    expect($this->getJson('/api/v1/homework/'.$this->homework->id.'?student_id='.$this->anil->id)->assertOk()->json('data.completion'))
        ->toBeNull();
});

it('gives staff done_count and students_count, and never can_mark_done', function () {
    doneAsParent();
    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();

    Sanctum::actingAs($this->teacher, ['homework.view']);

    $item = $this->getJson('/api/v1/homework')->assertOk()->json('data.0');
    expect($item)->toMatchArray(['done_count' => 1, 'students_count' => 2, 'can_mark_done' => false, 'completion' => null]);

    $one = $this->getJson('/api/v1/homework/'.$this->homework->id)->assertOk()->json('data');
    expect($one)->toMatchArray(['done_count' => 1, 'students_count' => 2]);

    // A child who moves section takes the mark along: done never outruns the class.
    Enrollment::query()->where('student_id', $this->tushar->id)->update(['section_id' => $this->b->id]);
    expect($this->getJson('/api/v1/homework')->json('data.0'))->toMatchArray(['done_count' => 0, 'students_count' => 1]);
});

it('lists the section for staff: by roll number, with who marked it and when', function () {
    doneAsParent();
    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();

    Sanctum::actingAs($this->teacher, ['homework.view']);

    $response = $this->getJson('/api/v1/homework/'.$this->homework->id.'/done')->assertOk();

    expect($response->json('meta'))->toBe(['done' => 1, 'total' => 2])
        ->and($response->json('data'))->toBe([
            ['student_id' => $this->anil->id, 'name' => 'Anil Sen', 'roll_no' => '2', 'done' => false, 'marked_at' => null, 'marked_by' => null],
            ['student_id' => $this->tushar->id, 'name' => 'Tushar Das', 'roll_no' => '7', 'done' => true, 'marked_at' => '2026-09-26T14:32:00+05:30', 'marked_by' => 'Subodh Das'],
        ]);
});

it('refuses the list to a teacher of another section, and to a parent', function () {
    Sanctum::actingAs($this->otherTeacher, ['homework.view']);
    $this->getJson('/api/v1/homework/'.$this->homework->id.'/done')
        ->assertStatus(422)->assertJsonPath('message', 'This homework was set to a class you do not teach.');

    doneAsParent();
    $this->getJson('/api/v1/homework/'.$this->homework->id.'/done')->assertStatus(422);
});

// ------------------------------------------------------- notifications

it('lists a person’s notifications newest first, with the unread count', function () {
    doneAsParent();
    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();

    $this->travel(1)->minutes();
    $second = app(HomeworkService::class)->save($this->teacher, [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Read chapter 4',
    ]);
    app(TeachingScope::class)->forget();
    $this->postJson('/api/v1/homework/'.$second->id.'/done', ['student_id' => $this->tushar->id])->assertOk();

    // Only the parent's own: the "New homework" for each, never the teacher's.
    expect($this->getJson('/api/v1/notifications')->assertOk()->json('data.*.kind'))->toBe(['homework.set', 'homework.set']);

    // A token with nothing but homework.view still reads its inbox.
    Sanctum::actingAs($this->teacher, ['homework.view']);
    $response = $this->getJson('/api/v1/notifications')->assertOk();

    expect($response->json('meta'))->toBe(['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 2, 'unread' => 2])
        ->and($response->json('data.0'))->toMatchArray([
            'kind' => 'homework.done',
            'icon' => 'check',
            'title' => 'Homework done: Read chapter 4',
            'read_at' => null,
            'created_at' => '2026-09-26T14:33:00+05:30',
        ])
        ->and($response->json('data.0.data.homework_id'))->toBe($second->id)
        ->and($response->json('data.0.data.parent_name'))->toBe('Subodh Das')
        ->and($response->json('data.1.title'))->toBe('Homework done: Fractions worksheet');

    $id = $response->json('data.1.id');
    $this->postJson('/api/v1/notifications/'.$id.'/read')->assertOk()->assertJsonPath('message', 'Marked as read.');
    expect($this->getJson('/api/v1/notifications')->json('meta.unread'))->toBe(1)
        ->and($this->getJson('/api/v1/notifications')->json('data.1.read_at'))->toBe('2026-09-26T14:33:00+05:30');

    $this->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('message', 'Marked 1 notification read.');
    expect($this->getJson('/api/v1/notifications')->json('meta.unread'))->toBe(0);
    $this->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('message', 'Everything was already read.');
});

it('never opens somebody else’s notification by its id', function () {
    doneAsParent();
    $this->postJson('/api/v1/homework/'.$this->homework->id.'/done', ['student_id' => $this->tushar->id])->assertOk();
    $id = $this->teacher->notifications()->sole()->id;

    // The parent guesses the teacher's notification id.
    $this->postJson('/api/v1/notifications/'.$id.'/read')->assertNotFound();
    expect($this->teacher->notifications()->sole()->read_at)->toBeNull();

    // And without a token there is nothing at all.
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/notifications', ['Authorization' => ''])->assertUnauthorized();
});
