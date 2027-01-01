<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\AdmitCards;
use App\Models\AcademicSession;
use App\Models\AdmitCardRelease;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Notifications\AdmitCardReady;
use App\Services\AcademicStructureService;
use App\Services\AdmitCardService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Audience;
use App\Support\Push\PushMessage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Admit cards on the parents' app (owner, 2026-11-12): the office shows an
| exam's cards to a class's parents, and can hide them again; a parent then
| sees their own child's card on the app and opens the same PDF the school
| prints.
|
| Thursday 12 November 2026. Class VIII, sections A (Aarav roll 2, Bela roll 1)
| and B (Chirag). Half Yearly has English and Science for VIII; English is on
| Wednesday 2 December, 9 to 12, in Room 4 for section A. Class IX sits Half
| Yearly too, but has no subjects in it yet. Mohan is Aarav's father with a
| parent login; Rekha is Bela's mother with one. Asha teaches VIII A.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(Carbon::parse('2026-11-12 14:30'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();

    $structure = app(AcademicStructureService::class);
    $this->exams = app(ExamService::class);
    $this->admit = app(AdmitCardService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $structure->assignSection($this->eight, $this->a);
    $structure->assignSection($this->eight, $this->b);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33, 'type' => 'THEORY']);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English']);
    $this->science = $subject(['code' => 'SCI', 'name' => 'Science']);

    foreach ([$this->english, $this->science] as $s) {
        $structure->assignSubject($this->eight, $s);
        $structure->assignSubject($this->nine, $s);
    }

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->exam = $this->exams->saveExam([
        'name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1,
        'classes' => [$this->eight->id, $this->nine->id],
    ], null, $this->admin->id);

    app(MarkDistributionService::class)->save($this->exam, [$this->eight->id], [
        ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '100'],
    ]);

    $this->paperEnglish = $this->exams->includePaper($this->exam, $this->eight, $this->english);
    $this->paperScience = $this->exams->includePaper($this->exam, $this->eight, $this->science);

    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [
        $this->paperEnglish->id => ['exam_on' => '2026-12-02', 'starts_at' => '09:00', 'ends_at' => '12:00', 'room' => 'Room 4'],
    ], $this->admin);

    $enrol = function (string $name, Section $section, ?int $roll) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'middle_name' => null, 'last_name' => 'Rao', 'dob' => '2013-05-04']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', $this->a, 2);
    $this->bela = $enrol('Bela', $this->a, 1);
    $this->chirag = $enrol('Chirag', $this->b, 1);

    $parentRole = Role::where('code', 'parent')->value('id');
    $family = function (Student $child, string $relationship, string $name, string $mobile) use ($parentRole) {
        $family = app(StudentService::class)->newFamily($this->school->id);
        $child->update(['family_id' => $family->id]);
        $login = User::factory()->create(['name' => $name, 'role_id' => $parentRole]);
        Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => $relationship, 'name' => $name, 'mobile' => $mobile, 'user_id' => $login->id]);

        return $login;
    };

    $this->mohan = $family($this->aarav, 'FATHER', 'Mohan Rao', '9830000001');
    $this->rekha = $family($this->bela, 'MOTHER', 'Rekha Rao', '9830000002');

    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $asha = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'status' => 'ACTIVE']);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'staff_id' => $asha->id,
    ]);

    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();
});

/** The admit card notifications a login holds. */
function admitCardNotes(User $user): Collection
{
    return DatabaseNotification::query()
        ->where('notifiable_id', $user->id)
        ->where('type', AdmitCardReady::class)
        ->get();
}

// ---------------------------------------------------------------- abilities

it('gives showing to the heads and the admit cards screen to parents', function () {
    foreach (['admin', 'principal', 'vice_principal'] as $code) {
        expect(Abilities::defaults($code))->toContain('exams.admit-cards.release');
    }

    foreach (['teacher', 'class_teacher', 'clerk', 'parent'] as $code) {
        expect(Abilities::defaults($code))->not->toContain('exams.admit-cards.release');
    }

    expect(Abilities::PARENT_APP)->toContain(Abilities::CHILD_ADMIT_CARDS)
        ->and(Abilities::CHILD_ADMIT_CARDS)->toBe('admit-cards.child')
        ->and(Abilities::defaults('parent'))->toContain('admit-cards.child')
        ->and(Abilities::all())->toContain('exams.admit-cards.release', 'admit-cards.child');

    $labels = collect(Abilities::catalogue())->flatten(1)->keyBy('ability');
    expect($labels['exams.admit-cards.release']['label'])->toBe('Show admit cards to parents')
        ->and($labels['admit-cards.child']['label'])->toBe('Admit cards of my children');
});

it('gives the new abilities to roles the school already edited, and to parents’ phones, once', function () {
    $edit = function (string $code, array $abilities) {
        $role = Role::where('code', $code)->firstOrFail();
        $role->forceFill(['abilities_configured_at' => now()])->save();
        RoleAbility::where('role_id', $role->id)->delete();

        foreach ($abilities as $ability) {
            RoleAbility::create(['role_id' => $role->id, 'ability' => $ability]);
        }

        return $role;
    };

    $principal = $edit('principal', ['exams.admit-cards', 'exams.setup']);
    $clerk = $edit('clerk', ['exams.admit-cards']);
    $parent = $edit('parent', ['students.view', 'exams.child']);
    $phone = $this->mohan->createToken('phone', ['students.view', 'exams.child'])->accessToken;
    $oldPhone = $this->rekha->createToken('phone', ['students.view'])->accessToken;

    $migration = require database_path('migrations/2026_11_12_210100_grant_admit_card_release.php');
    $migration->up();
    $migration->up();

    $held = fn (Role $role) => RoleAbility::where('role_id', $role->id)->pluck('ability')->all();

    expect($held($principal))->toContain('exams.admit-cards.release')
        ->and($held($clerk))->not->toContain('exams.admit-cards.release')
        ->and($held($parent))->toContain('admit-cards.child')
        ->and(RoleAbility::where('role_id', $parent->id)->where('ability', 'admit-cards.child')->count())->toBe(1)
        ->and($phone->fresh()->abilities)->toBe(['students.view', 'exams.child', 'admit-cards.child'])
        // A phone kept off exams stays off admit cards.
        ->and($oldPhone->fresh()->abilities)->toBe(['students.view']);
});

// ------------------------------------------------------------ show and hide

it('shows a class’s cards to its parents, tells each parent once by the child’s name, and hides them again', function () {
    expect($this->admit->isReleased($this->exam, $this->eight))->toBeFalse()
        ->and($this->admit->release($this->exam, $this->eight, $this->admin))->toBeTrue();

    $release = AdmitCardRelease::sole();
    expect($release->released_by)->toBe($this->admin->id)
        ->and($release->academic_session_id)->toBe($this->session->id)
        ->and($release->released_at->format('Y-m-d H:i'))->toBe('2026-11-12 14:30')
        ->and($this->admit->isReleased($this->exam, $this->eight))->toBeTrue();

    $note = admitCardNotes($this->mohan)->sole();
    expect($note->data)->toMatchArray([
        'kind' => 'admit_card',
        'title' => 'Admit card ready',
        'body' => 'Half Yearly admit card for Aarav Rao is ready. Open the app to see it.',
        'exam_id' => $this->exam->id,
        'student_id' => $this->aarav->id,
    ])->and(admitCardNotes($this->rekha))->toHaveCount(1)
        ->and(admitCardNotes($this->rekha)->sole()->data['student_id'])->toBe($this->bela->id)
        // Staff are never told.
        ->and(admitCardNotes($this->teacher))->toHaveCount(0);

    // Shown again: nothing changes, nobody is told twice.
    expect($this->admit->release($this->exam, $this->eight, $this->admin))->toBeFalse()
        ->and(AdmitCardRelease::count())->toBe(1)
        ->and(admitCardNotes($this->mohan))->toHaveCount(1);

    // Hidden, then shown again: still one message a parent.
    expect($this->admit->hide($this->exam, $this->eight, $this->admin))->toBeTrue()
        ->and(AdmitCardRelease::count())->toBe(0)
        ->and($this->admit->hide($this->exam, $this->eight, $this->admin))->toBeFalse()
        ->and($this->admit->release($this->exam, $this->eight, $this->admin))->toBeTrue()
        ->and(admitCardNotes($this->mohan))->toHaveCount(1)
        ->and(admitCardNotes($this->rekha))->toHaveCount(1);
});

it('puts the exam and a first name on the phone, and the app’s route in the push data', function () {
    $push = (new AdmitCardReady($this->exam, $this->aarav))->toFcm($this->mohan);

    expect($push)->toBe([
        'title' => 'Admit card ready',
        'body' => 'Half Yearly admit card for Aarav is ready. Open the app to see it.',
        'route' => '/more/admit-card',
        'type' => 'admit_card',
        'id' => (string) $this->exam->id,
        'extra' => ['exam_id' => (string) $this->exam->id, 'student_id' => (string) $this->aarav->id],
    ]);

    $message = new PushMessage(1, $push['title'], $push['body'], $push['route'], $push['type'], $push['id'], $push['extra'], Audience::resolve($this->mohan, new AdmitCardReady($this->exam, $this->aarav), AdmitCardReady::KIND));
    expect($message->data())->toBe([
        'exam_id' => (string) $this->exam->id, 'student_id' => (string) $this->aarav->id,
        'route' => '/more/admit-card', 'type' => 'admit_card', 'for' => 'parent', 'id' => (string) $this->exam->id,
    ]);
});

it('refuses to show a class that has no subjects in the exam', function () {
    expect(fn () => $this->admit->release($this->exam, $this->nine, $this->admin))
        ->toThrow(DomainRefusal::class, 'Class IX has no subjects in Half Yearly yet, so there is no admit card to show. Add them on Exam subjects first.');

    expect(AdmitCardRelease::count())->toBe(0);
});

it('shows every class that has subjects at once, leaving out the ones without', function () {
    expect($this->admit->releaseAll($this->exam, $this->admin))->toBe(1)
        ->and($this->admit->releasedClassIds($this->exam))->toBe([$this->eight->id])
        // Again: nothing more to show.
        ->and($this->admit->releaseAll($this->exam, $this->admin))->toBe(0)
        ->and(admitCardNotes($this->mohan))->toHaveCount(1);

    $empty = $this->exams->saveExam(['name' => 'Unit Test', 'kind' => 'TERM', 'term' => 1, 'classes' => [$this->eight->id]], null, $this->admin->id);
    expect(fn () => $this->admit->releaseAll($empty, $this->admin))->toThrow(DomainRefusal::class);
});

it('lets only a person with the ability show or hide', function () {
    expect(fn () => $this->admit->release($this->exam, $this->eight, $this->teacher))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->admit->hide($this->exam, $this->eight, $this->teacher))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->admit->releaseAll($this->exam, $this->teacher))->toThrow(AuthorizationException::class)
        ->and(AdmitCardRelease::count())->toBe(0);
});

// ---------------------------------------------------------------- the app

it('gives a parent nothing until the card is shown, then their own child’s card', function () {
    Sanctum::actingAs($this->mohan, ['students.view', Abilities::CHILD_ADMIT_CARDS]);

    $this->getJson('/api/v1/admit-cards?student_id='.$this->aarav->id)->assertOk()->assertExactJson(['data' => []]);
    $this->getJson("/api/v1/admit-cards/{$this->exam->id}?student_id={$this->aarav->id}")->assertNotFound();

    $this->admit->release($this->exam, $this->eight, $this->admin);
    app(TeachingScope::class)->forget();

    $response = $this->getJson('/api/v1/admit-cards?student_id='.$this->aarav->id)->assertOk();
    $card = $response->json('data.0');

    expect($response->json('data'))->toHaveCount(1)
        ->and($card['exam'])->toBe(['id' => $this->exam->id, 'name' => 'Half Yearly'])
        ->and($card['session'])->toBe('2026-27')
        ->and($card['released_at'])->toBe('2026-11-12T14:30:00+05:30')
        ->and($card['student'])->toBe(['id' => $this->aarav->id, 'name' => 'Aarav Rao', 'admission_no' => $this->aarav->admission_no, 'is_rte' => false])
        ->and($card['class_label'])->toBe('VIII / A')
        ->and($card['roll_no'])->toBe('2')
        ->and($card['father_name'])->toBe('Mohan Rao')
        ->and($card['mother_name'])->toBeNull()
        ->and($card['dob'])->toBe('2013-05-04')
        ->and($card['photo_url'])->toBeNull()
        ->and($card['papers'])->toBe([
            ['subject' => 'English', 'code' => 'ENG', 'exam_on' => '2026-12-02', 'exam_on_label' => 'Wed, 02/12/2026', 'starts_at' => '09:00', 'ends_at' => '12:00', 'time_label' => '9:00 am – 12:00 pm', 'room' => 'Room 4'],
            ['subject' => 'Science', 'code' => 'SCI', 'exam_on' => null, 'exam_on_label' => null, 'starts_at' => null, 'ends_at' => null, 'time_label' => null, 'room' => null],
        ])
        ->and($card['pdf_url'])->toContain('/admit-card-files/'.$this->exam->id.'/'.$this->aarav->id)->toContain('signature=');

    $this->getJson("/api/v1/admit-cards/{$this->exam->id}?student_id={$this->aarav->id}")
        ->assertOk()
        ->assertJsonPath('data.exam.id', $this->exam->id)
        ->assertJsonPath('data.class_label', 'VIII / A');
});

it('is a 404 for another family’s child, an exam not shown, and an exam that is not there', function () {
    $this->admit->release($this->exam, $this->eight, $this->admin);
    $other = $this->exams->saveExam(['name' => 'Annual', 'kind' => 'TERM', 'term' => 2, 'classes' => [$this->eight->id]], null, $this->admin->id);
    $this->exams->includePaper($other, $this->eight, $this->english);
    app(TeachingScope::class)->forget();

    Sanctum::actingAs($this->mohan, ['students.view', Abilities::CHILD_ADMIT_CARDS]);

    $this->getJson('/api/v1/admit-cards?student_id='.$this->bela->id)->assertNotFound();
    $this->getJson("/api/v1/admit-cards/{$this->exam->id}?student_id={$this->bela->id}")->assertNotFound();
    $this->getJson("/api/v1/admit-cards/{$other->id}?student_id={$this->aarav->id}")->assertNotFound();
    $this->getJson("/api/v1/admit-cards/999999?student_id={$this->aarav->id}")->assertNotFound();
    $this->getJson('/api/v1/admit-cards')->assertStatus(422);

    // Only the exam shown is listed.
    $this->getJson('/api/v1/admit-cards?student_id='.$this->aarav->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.exam.id', $this->exam->id);
});

it('refuses a parent whose role does not have admit cards', function () {
    $this->admit->release($this->exam, $this->eight, $this->admin);
    Sanctum::actingAs($this->mohan, ['students.view', Abilities::CHILD_EXAMS]);

    $this->getJson('/api/v1/admit-cards?student_id='.$this->aarav->id)->assertForbidden();
    $this->getJson("/api/v1/admit-cards/{$this->exam->id}?student_id={$this->aarav->id}")->assertForbidden();
});

it('opens the same printed card as a PDF from the signed address, and not once it is hidden or tampered with', function () {
    $this->admit->release($this->exam, $this->eight, $this->admin);
    app(TeachingScope::class)->forget();

    Sanctum::actingAs($this->mohan, ['students.view', Abilities::CHILD_ADMIT_CARDS]);
    $url = $this->getJson('/api/v1/admit-cards?student_id='.$this->aarav->id)->json('data.0.pdf_url');

    // The app opens it in a browser: no login, no token.
    auth()->forgetGuards();
    app(SchoolContext::class)->forget();
    app(TeachingScope::class)->forget();

    $response = $this->get($url)->assertOk();
    expect($response->headers->get('content-type'))->toBe('application/pdf')
        ->and($response->headers->get('content-disposition'))->toContain('admit-card-half-yearly-aarav-rao.pdf');

    // Another child under the same signature, or no signature at all.
    $this->get(str_replace('/'.$this->aarav->id.'?', '/'.$this->bela->id.'?', $url))->assertForbidden();
    $this->get(route('admit-card.child-pdf', ['exam' => $this->exam->id, 'student' => $this->aarav->id, 'user' => $this->mohan->id]))->assertForbidden();

    // Hidden since: the address is good, the card is gone.
    $this->admit->hide($this->exam, $this->eight, $this->admin);
    $this->get($url)->assertNotFound();

    // Expired after 30 minutes.
    $this->admit->release($this->exam, $this->eight, $this->admin);
    $this->travel(31)->minutes();
    $this->get($url)->assertForbidden();
});

it('makes the PDF from the very cards the office prints', function () {
    $this->admit->release($this->exam, $this->eight, $this->admin);
    app(TeachingScope::class)->forget();

    $card = $this->admit->childCard($this->exam, $this->aarav, $this->mohan);
    $office = collect($this->admit->cards($this->exam, $this->eight, $this->a->id, $this->admin))->firstWhere('id', $this->aarav->id);

    expect($card['card'])->toBe($office);
});

// ---------------------------------------------------------- the web page

it('shows the status and the Show button to a person who may show', function () {
    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->eight->id, 'section' => $this->a->id, 'exam' => $this->exam->id])
        ->test(AdmitCards::class)
        ->assertSee('Parents can’t see it yet')
        ->assertSee('Show to parents')
        ->assertDontSee('Show to parents for all classes');

    $screen->call('ask', 'show')
        ->assertSee('Show admit cards to parents?')
        ->assertSee('Parents of every student in Class VIII will see the Half Yearly admit card on the mobile app, and get a message about it.')
        ->call('cancelConfirm')
        ->assertDontSee('Show admit cards to parents?');

    expect(AdmitCardRelease::count())->toBe(0);

    $screen->call('ask', 'show')->call('confirmRelease')
        ->assertSee('Parents can see it')
        ->assertSee('since 12 Nov, 2:30 pm')
        ->assertSee('Hide from parents');

    expect(AdmitCardRelease::count())->toBe(1)
        ->and(admitCardNotes($this->mohan))->toHaveCount(1);

    $screen->call('ask', 'hide')
        ->assertSee('Hide admit cards from parents?')
        ->call('confirmRelease')
        ->assertSee('Parents can’t see it yet');

    expect(AdmitCardRelease::count())->toBe(0);
});

it('offers Show for all classes when more than one class can be shown', function () {
    $this->exams->includePaper($this->exam, $this->nine, $this->english);

    Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->eight->id, 'section' => $this->a->id, 'exam' => $this->exam->id])
        ->test(AdmitCards::class)
        ->assertSee('0 of 2 classes in Half Yearly can see it.')
        ->call('ask', 'show-all')
        ->assertSee('Show admit cards to parents of all classes?')
        ->call('confirmRelease')
        ->assertSee('Parents can see it')
        ->assertDontSee('Show to parents for all classes');

    expect($this->admit->releasedClassIds($this->exam))->toEqualCanonicalizing([$this->eight->id, $this->nine->id]);
});

it('lets a teacher print and see the status, but not show or hide', function () {
    $this->admit->release($this->exam, $this->eight, $this->admin);
    app(TeachingScope::class)->forget();

    $query = ['class' => $this->eight->id, 'section' => $this->a->id, 'exam' => $this->exam->id];

    Livewire::actingAs($this->teacher)->withQueryParams($query)->test(AdmitCards::class)
        ->assertSee('Parents can see it')
        ->assertDontSee('Hide from parents')
        ->assertDontSee('Show to parents')
        ->call('ask', 'hide')
        ->assertForbidden();

    Livewire::actingAs($this->teacher)->withQueryParams($query)->test(AdmitCards::class)
        ->set('confirming', 'hide')
        ->call('confirmRelease')
        ->assertForbidden();

    expect(AdmitCardRelease::count())->toBe(1);

    $this->actingAs($this->teacher)->get(route('exams.admit-cards.print', $query))->assertOk();
});

it('shows parents only the subjects ticked in the saved exam schedule, as the print does', function () {
    $this->admit->release($this->exam, $this->eight, $this->admin);
    $section = (int) $this->aarav->enrollments()->value('section_id');
    $this->admit->saveSchedule($this->exam, $this->eight, $section, [], $this->admin, ['type' => 'all', 'optional' => null, 'subjects' => [$this->english->id]]);
    app(TeachingScope::class)->forget();

    Sanctum::actingAs($this->mohan, ['students.view', Abilities::CHILD_ADMIT_CARDS]);
    $this->getJson("/api/v1/admit-cards/{$this->exam->id}?student_id={$this->aarav->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data.papers')
        ->assertJsonPath('data.papers.0.subject', 'English');

    $child = $this->admit->childCard($this->exam, $this->aarav, $this->mohan);
    expect(collect($child['card']['papers'])->pluck('subject')->all())->toBe(['English']);
});
