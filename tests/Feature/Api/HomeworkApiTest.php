<?php

use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Homework;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\StudentDocument;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Services\HomeworkService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
| /api/v1/homework (M06-01): a teacher sets homework from the app to a section
| she teaches, and a parent reads their own children's. Every rule below is
| HomeworkService's - the controller repeats none of them (ADR-002, G-3).
|
| Saturday 26 September 2026.
*/

const HOMEWORK_TEACHER = ['homework.view', 'homework.view:add', 'homework.view:edit', 'homework.view:delete'];

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-26 10:00'));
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

    $this->maths = Subject::create([
        'school_id' => $this->school->id, 'code' => 'MATH', 'name' => 'Mathematics',
        'category' => 'SCHOLASTIC', 'modules' => ['homework'],
    ]);
    $this->maths->schoolClasses()->attach($this->six->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    // Asha is VI A's class teacher, and teaches nothing else.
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

    // Two brothers, VI A and VIII B, and a child of another family in VI B.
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

    $this->tushar = $child($this->six, $this->a);
    $this->tamal = $child($this->eight, $this->b, ['first_name' => 'Tamal', 'sibling_ids' => [$this->tushar->id]]);
    $this->ravi = $child($this->six, $this->b, ['first_name' => 'Ravi', 'last_name' => 'Sen', 'father_name' => 'Amit Sen',
        'father_mobile' => '9830000000', 'mother_name' => 'Rita Sen', 'emergency_name' => 'Amit Sen', 'emergency_mobile' => '9830000000']);

    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => Role::where('code', 'parent')->value('id')]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->parent->id]);

    app(TeachingScope::class)->forget();
});

/** Homework written straight through the service, as the screen would. */
function setHomework(SchoolClass $class, Section $section, string $title, ?UploadedFile $file = null): Homework
{
    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    return app(HomeworkService::class)->save($admin, [
        'school_class_id' => $class->id, 'section_id' => $section->id, 'title' => $title,
    ], $file);
}

// ------------------------------------------------------------ the form

it('offers a teacher only the sections she teaches, with the class’s homework subjects', function () {
    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $data = $this->getJson('/api/v1/homework/form')->assertOk()->json('data');

    expect($data['can_assign'])->toBeTrue()
        ->and($data['children'])->toBe([])
        ->and($data['max_attachment_kb'])->toBe(10240)
        ->and($data['attachment_types'])->toBe(['pdf', 'doc', 'docx'])
        ->and($data['classes'])->toHaveCount(1)
        ->and($data['classes'][0]['code'])->toBe('VI')
        ->and($data['classes'][0]['sections'])->toBe([['id' => $this->a->id, 'name' => 'A', 'subjects' => [['id' => $this->maths->id, 'name' => 'Mathematics']], 'subject_required' => false]])
        ->and($data['classes'][0]['subjects'])->toBe([['id' => $this->maths->id, 'name' => 'Mathematics']]);
});

it('lets a subject teacher set, see and change only their own subject’s homework', function () {
    $science = Subject::create([
        'school_id' => $this->school->id, 'code' => 'SCI', 'name' => 'Science',
        'category' => 'SCHOLASTIC', 'modules' => ['homework'],
    ]);
    $science->schoolClasses()->attach($this->six->id, ['school_id' => $this->school->id, 'is_active' => true]);

    // Asha teaches Science in VI B, where she is not class teacher.
    SubjectTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->b->id,
        'subject_id' => $science->id, 'staff_id' => $this->teacher->staff->id,
    ]);
    app(TeachingScope::class)->forget();

    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $maths = app(HomeworkService::class)->save($admin, ['school_class_id' => $this->six->id, 'section_id' => $this->b->id, 'subject_id' => $this->maths->id, 'title' => 'Fractions']);
    app(HomeworkService::class)->save($admin, ['school_class_id' => $this->six->id, 'section_id' => $this->b->id, 'subject_id' => $science->id, 'title' => 'Plants']);

    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $form = $this->getJson('/api/v1/homework/form')->assertOk()->json('data.classes.0.sections');
    expect(collect($form)->firstWhere('id', $this->b->id)['subjects'])->toBe([['id' => $science->id, 'name' => 'Science']])
        ->and(collect($form)->firstWhere('id', $this->b->id)['subject_required'])->toBeTrue()
        ->and(collect($form)->firstWhere('id', $this->a->id)['subject_required'])->toBeFalse()
        // Her own section: every subject.
        ->and(collect(collect($form)->firstWhere('id', $this->a->id)['subjects'])->pluck('name')->all())->toBe(['Mathematics', 'Science']);

    $titles = collect($this->getJson('/api/v1/homework?section_id='.$this->b->id)->assertOk()->json('data'))->pluck('title')->all();
    expect($titles)->toBe(['Plants']);

    $this->postJson('/api/v1/homework', ['school_class_id' => $this->six->id, 'section_id' => $this->b->id, 'subject_id' => $science->id, 'title' => 'Seeds'])->assertCreated();
    $this->postJson('/api/v1/homework', ['school_class_id' => $this->six->id, 'section_id' => $this->b->id, 'subject_id' => $this->maths->id, 'title' => 'Decimals'])->assertStatus(422);
    $this->postJson('/api/v1/homework', ['school_class_id' => $this->six->id, 'section_id' => $this->b->id, 'title' => 'Read a story'])->assertStatus(422);

    expect(app(HomeworkService::class)->canSetFor($this->teacher, $this->six->id, $this->b->id, $maths->subject_id))->toBeFalse();
});

it('gives a parent their children to switch between, and no way to assign', function () {
    Sanctum::actingAs($this->parent, ['homework.view']);

    $data = $this->getJson('/api/v1/homework/form')->assertOk()->json('data');

    expect($data['can_assign'])->toBeFalse()
        ->and($data['classes'])->toBe([])
        ->and(collect($data['children'])->pluck('name')->all())->toBe(['Tamal Das', 'Tushar Das'])
        ->and(collect($data['children'])->firstWhere('id', $this->tamal->id))->toMatchArray([
            'class' => 'Class VIII', 'section' => 'B', 'school_class_id' => $this->eight->id, 'section_id' => $this->b->id,
        ]);
});

it('gives each child their roll number and a photograph only their parent can open', function () {
    Storage::fake('local');
    Storage::disk('local')->put('students/tushar.webp', 'photo-bytes');
    StudentDocument::create([
        'school_id' => $this->school->id, 'student_id' => $this->tushar->id,
        'type_id' => app(LookupCatalogue::class)->idsMappedTo('student_document_type', 'PHOTO')[0],
        'disk' => 'local', 'path' => 'students/tushar.webp', 'original_name' => 'tushar.webp',
        'mime' => 'image/webp', 'extension' => 'webp', 'bytes' => 11,
        'original_bytes' => 11, 'original_mime' => 'image/webp',
    ]);
    $this->tushar->currentEnrollment->update(['roll_no' => 7]);

    Sanctum::actingAs($this->parent, ['homework.view', 'students.view']);

    $children = collect($this->getJson('/api/v1/homework/form')->assertOk()->json('data.children'))->keyBy('id');

    expect($children[$this->tushar->id]['roll_no'])->toBe('7')
        ->and($children[$this->tushar->id]['photo_url'])->toEndWith('/api/v1/students/'.$this->tushar->id.'/photo')
        // No photograph uploaded: null, and the app draws the initial.
        ->and($children[$this->tamal->id]['photo_url'])->toBeNull();

    $this->get('/api/v1/students/'.$this->tushar->id.'/photo')->assertOk();
    // Somebody else's child is not theirs to look at.
    $this->get('/api/v1/students/'.$this->ravi->id.'/photo')->assertForbidden();
});

it('counts each child’s homework, and how much of it is still pending', function () {
    Carbon::setTestNow('2026-09-26');

    // Tushar's section (VI / A): due ahead, due today, no date set this week
    // (all pending), and one already past its date.
    foreach ([['2026-09-30', null], ['2026-09-26', null], [null, '2026-09-22'], ['2026-09-20', '2026-09-15']] as $i => [$due, $set]) {
        setHomework($this->six, $this->a, 'Tushar '.$i)->update(['due_on' => $due, 'assigned_on' => $set ?? '2026-09-25']);
    }
    // No date, set three weeks ago: done with, not pending.
    setHomework($this->six, $this->a, 'Old')->update(['assigned_on' => '2026-09-01']);
    // Another section's homework counts for nobody here.
    setHomework($this->six, $this->b, 'Ravi’s');

    Sanctum::actingAs($this->parent, ['homework.view']);

    $children = collect($this->getJson('/api/v1/homework/form')->assertOk()->json('data.children'))->keyBy('id');

    expect($children[$this->tushar->id])->toMatchArray(['homework_count' => 5, 'pending_count' => 3])
        ->and($children[$this->tamal->id])->toMatchArray(['homework_count' => 0, 'pending_count' => 0]);

    // ?pending=1 lists exactly what pending_count counted - the same rule -
    // so the parent home's "Homework due" card and its number agree.
    $pending = $this->getJson('/api/v1/homework?pending=1&student_id='.$this->tushar->id)->assertOk();
    expect(collect($pending->json('data'))->pluck('title')->sort()->values()->all())->toBe(['Tushar 0', 'Tushar 1', 'Tushar 2'])
        ->and($pending->json('meta.total'))->toBe($children[$this->tushar->id]['pending_count']);

    // Without it, everything set to the section, past and pending alike.
    expect($this->getJson('/api/v1/homework?student_id='.$this->tushar->id)->json('meta.total'))->toBe(5)
        ->and($this->getJson('/api/v1/homework?pending=0&student_id='.$this->tushar->id)->json('meta.total'))->toBe(5)
        ->and($this->getJson('/api/v1/homework?pending=1&student_id='.$this->tamal->id)->json('data'))->toBe([]);

    Carbon::setTestNow();
});

it('words each due date from the school’s today, so the phone never reads its clock', function () {
    // Saturday 26 September 2026.
    foreach (['Today' => '2026-09-26', 'Tomorrow' => '2026-09-27', 'Later' => '2026-09-30', 'Past' => '2026-09-20', 'Next year' => '2027-01-02', 'Open' => null] as $title => $due) {
        setHomework($this->six, $this->a, $title)->update(['due_on' => $due, 'assigned_on' => '2026-09-15']);
    }

    Sanctum::actingAs($this->parent, ['homework.view']);

    $rows = collect($this->getJson('/api/v1/homework?per_page=50&student_id='.$this->tushar->id)->assertOk()->json('data'))->keyBy('title');

    $said = $rows->map(fn (array $row) => [$row['due_in_days'], $row['due_label']])->all();

    expect($said)->toMatchArray([
        'Today' => [0, 'Due today'],
        'Tomorrow' => [1, 'Due tomorrow'],
        'Later' => [4, 'Due 30/09/2026'],
        'Past' => [-6, 'Was due 20/09/2026'],
        'Next year' => [98, 'Due 02/01/2027'],
        'Open' => [null, null],
    ]);
});

it('says a teacher cannot assign when her token lacks Add', function () {
    Sanctum::actingAs($this->teacher, ['homework.view']);

    expect($this->getJson('/api/v1/homework/form')->assertOk()->json('data.can_assign'))->toBeFalse();
});

// ------------------------------------------------------------ setting

it('lets a teacher set homework with a PDF and a link to her own section', function () {
    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $response = $this->post('/api/v1/homework', [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'subject_id' => $this->maths->id,
        'title' => 'Fractions worksheet', 'description' => 'Do all of page 42.',
        'due_on' => '2026-09-30', 'link_url' => 'youtube.com/watch?v=abc',
        'attachment' => UploadedFile::fake()->create('fractions.pdf', 240, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertCreated();

    $data = $response->json('data');

    expect($response->json('message'))->toBe('Homework set.')
        ->and($data['title'])->toBe('Fractions worksheet')
        ->and($data['class'])->toBe(['id' => $this->six->id, 'name' => 'Class VI', 'code' => 'VI'])
        ->and($data['section'])->toBe(['id' => $this->a->id, 'name' => 'A'])
        ->and($data['class_label'])->toBe('VI / A')
        ->and($data['subject'])->toBe(['id' => $this->maths->id, 'name' => 'Mathematics'])
        ->and($data['assigned_on'])->toBe('2026-09-26')
        ->and($data['due_on'])->toBe('2026-09-30')
        ->and($data['link_url'])->toBe('https://youtube.com/watch?v=abc')
        ->and($data['attachment']['name'])->toBe('fractions.pdf')
        ->and($data['attachment']['mime'])->toBe('application/pdf')
        ->and($data['attachment']['bytes'])->toBe(240 * 1024)
        ->and($data['attachment']['label'])->toBe('PDF · 240 KB')
        ->and($data['attachment']['url'])->toContain('/homework-files/')->toContain('signature=')
        ->and($data['set_by'])->toBe('Asha Rao')
        ->and($data['can_edit'])->toBeTrue()
        ->and($data['can_delete'])->toBeTrue()
        ->and($data['created_at'])->not->toBeNull();

    $homework = Homework::findOrFail($data['id']);
    Storage::disk($homework->attachment_disk)->assertExists($homework->attachment_path);
});

it('refuses a section the teacher does not teach, naming the field', function () {
    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $this->postJson('/api/v1/homework', [
        'school_class_id' => $this->six->id, 'section_id' => $this->b->id, 'title' => 'Fractions',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'domain_refusal')
        ->assertJsonPath('errors.section_id.0', 'You can set homework only to a class you teach.');

    expect(Homework::count())->toBe(0);
});

it('refuses a file that is not a PDF or a Word file, on the attachment field', function () {
    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $this->post('/api/v1/homework', [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Fractions',
        'attachment' => UploadedFile::fake()->create('setup.exe', 20, 'application/x-msdownload'),
    ], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('errors.attachment.0', 'Attach a PDF or a Word file.');

    expect(Homework::count())->toBe(0);
});

it('refuses a file over the size limit before reading it', function () {
    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $this->post('/api/v1/homework', [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Fractions',
        'attachment' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['attachment']]);
});

it('says what is missing in the service’s own words', function () {
    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $this->postJson('/api/v1/homework', ['section_id' => $this->a->id, 'title' => 'x'])
        ->assertStatus(422)->assertJsonPath('errors.school_class_id.0', 'Choose the class.');

    $this->postJson('/api/v1/homework', ['school_class_id' => $this->six->id, 'section_id' => $this->a->id])
        ->assertStatus(422)->assertJsonPath('errors.title.0', 'Homework needs a title.');

    $this->postJson('/api/v1/homework', [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'x', 'due_on' => '2026-09-20',
    ])->assertStatus(422)->assertJsonPath('errors.due_on.0', 'Homework cannot be due before the day it is set.');
});

it('will not let a parent set homework, whatever the token says', function () {
    Sanctum::actingAs($this->parent, ['homework.view']);

    $this->postJson('/api/v1/homework', [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'x',
    ])->assertForbidden()->assertJsonPath('code', 'missing_ability');

    // Even a token that somehow carries Add is refused by the service.
    Sanctum::actingAs($this->parent, ['homework.view', 'homework.view:add']);

    $this->postJson('/api/v1/homework', [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'x',
    ])->assertStatus(422)->assertJsonPath('message', 'Homework is set by the teachers.');

    expect(Homework::count())->toBe(0);
});

// ------------------------------------------------------------ reading

it('shows a parent only their children’s sections, and one child with student_id', function () {
    setHomework($this->six, $this->a, 'VI A fractions');
    setHomework($this->eight, $this->b, 'VIII B essay');
    setHomework($this->six, $this->b, 'VI B map work');

    Sanctum::actingAs($this->parent, ['homework.view']);

    $titles = fn (string $query = '') => collect($this->getJson('/api/v1/homework'.$query)->assertOk()->json('data'))->pluck('title')->sort()->values()->all();

    expect($titles())->toBe(['VI A fractions', 'VIII B essay'])
        ->and($titles('?student_id='.$this->tamal->id))->toBe(['VIII B essay'])
        ->and($titles('?student_id='.$this->ravi->id))->toBe([]);

    $row = $this->getJson('/api/v1/homework')->json('data.0');
    expect($row['can_edit'])->toBeFalse()->and($row['can_delete'])->toBeFalse();
});

it('shows a teacher only her own sections, filters by section, and pages', function () {
    setHomework($this->six, $this->a, 'VI A fractions');
    setHomework($this->six, $this->b, 'VI B map work');

    foreach (range(1, 4) as $i) {
        setHomework($this->six, $this->a, 'Drill '.$i);
    }

    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $page = $this->getJson('/api/v1/homework?per_page=2&class_id='.$this->six->id.'&section_id='.$this->a->id)->assertOk();

    expect($page->json('meta.total'))->toBe(5)
        ->and($page->json('meta.per_page'))->toBe(2)
        ->and($page->json('meta.last_page'))->toBe(3)
        ->and($page->json('links.next'))->toContain('page=2')
        ->and(collect($page->json('data'))->pluck('title')->all())->not->toContain('VI B map work');

    expect($this->getJson('/api/v1/homework?search=fractions')->json('meta.total'))->toBe(1)
        ->and($this->getJson('/api/v1/homework?section_id='.$this->b->id)->json('meta.total'))->toBe(0)
        ->and($this->getJson('/api/v1/homework?per_page=500')->json('meta.per_page'))->toBe(50);
});

it('refuses one homework to somebody it was not set for, rather than hiding it', function () {
    $mine = setHomework($this->six, $this->a, 'VI A fractions');
    $other = setHomework($this->six, $this->b, 'VI B map work');

    Sanctum::actingAs($this->parent, ['homework.view']);

    $this->getJson('/api/v1/homework/'.$mine->id)->assertOk()->assertJsonPath('data.title', 'VI A fractions');
    $this->getJson('/api/v1/homework/'.$other->id)->assertStatus(422)->assertJsonPath('code', 'domain_refusal');
    $this->getJson('/api/v1/homework/999999')->assertNotFound();
});

it('turns away a token without homework.view', function () {
    Sanctum::actingAs($this->teacher, ['students.view']);

    $this->getJson('/api/v1/homework')->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson('/api/v1/homework/form')->assertForbidden();
});

// ------------------------------------------------------------ changing

it('changes only what is sent, and replaces then removes the file', function () {
    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $id = $this->post('/api/v1/homework', [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Fractions',
        'description' => 'Page 42', 'due_on' => '2026-09-30',
        'attachment' => UploadedFile::fake()->create('one.pdf', 50, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    $first = Homework::findOrFail($id)->attachment_path;

    $data = $this->post('/api/v1/homework/'.$id, [
        'title' => 'Fractions, again',
        'attachment' => UploadedFile::fake()->create('two.docx', 30, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('message', 'Homework saved.')->json('data');

    expect($data['title'])->toBe('Fractions, again')
        ->and($data['description'])->toBe('Page 42')
        ->and($data['due_on'])->toBe('2026-09-30')
        ->and($data['class_label'])->toBe('VI / A')
        ->and($data['attachment']['name'])->toBe('two.docx')
        ->and($data['attachment']['label'])->toBe('DOCX · 30 KB');

    $disk = Storage::disk(config('uploads.disk', 'local'));
    $disk->assertMissing($first);
    $second = Homework::findOrFail($id)->attachment_path;

    $data = $this->post('/api/v1/homework/'.$id, ['remove_attachment' => '1', 'description' => ''], ['Accept' => 'application/json'])
        ->assertOk()->json('data');

    expect($data['attachment'])->toBeNull()->and($data['description'])->toBeNull()->and($data['title'])->toBe('Fractions, again');
    $disk->assertMissing($second);
});

it('will not let a teacher change or remove another section’s homework', function () {
    $other = setHomework($this->six, $this->b, 'VI B map work');

    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $this->postJson('/api/v1/homework/'.$other->id, ['title' => 'Mine now'])->assertStatus(422);
    $this->deleteJson('/api/v1/homework/'.$other->id)->assertStatus(422);

    expect($other->fresh()->title)->toBe('VI B map work')->and($other->fresh()->trashed())->toBeFalse();
});

it('needs Edit to change and Delete to remove', function () {
    $mine = setHomework($this->six, $this->a, 'VI A fractions');

    Sanctum::actingAs($this->teacher, ['homework.view', 'homework.view:add']);

    $this->postJson('/api/v1/homework/'.$mine->id, ['title' => 'x'])->assertForbidden();
    $this->deleteJson('/api/v1/homework/'.$mine->id)->assertForbidden();

    $this->getJson('/api/v1/homework/'.$mine->id)
        ->assertJsonPath('data.can_edit', false)->assertJsonPath('data.can_delete', false);
});

it('removes homework softly: gone from every list, the row kept', function () {
    $mine = setHomework($this->six, $this->a, 'VI A fractions');

    Sanctum::actingAs($this->teacher, HOMEWORK_TEACHER);

    $this->deleteJson('/api/v1/homework/'.$mine->id)->assertOk()->assertJsonPath('message', 'Homework removed.');

    expect(Homework::withTrashed()->find($mine->id)?->trashed())->toBeTrue();
    $this->getJson('/api/v1/homework')->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/homework/'.$mine->id)->assertNotFound();
});

// ------------------------------------------------------------ the file

it('downloads the attachment by its signed address, and not without the signature', function () {
    $homework = setHomework($this->six, $this->a, 'Fractions', UploadedFile::fake()->create('fractions.pdf', 12, 'application/pdf'));

    Sanctum::actingAs($this->parent, ['homework.view']);
    $url = $this->getJson('/api/v1/homework/'.$homework->id)->assertOk()->json('data.attachment.url');

    $this->get($url)->assertOk()->assertDownload('fractions.pdf');
    $this->get(route('homework.attachment', $homework))->assertForbidden();

    // Removed homework is gone for everybody, signature or not.
    $homework->delete();
    $this->get($url)->assertNotFound();
});
