<?php

use App\Livewire\Exams\AdmitCards;
use App\Models\AcademicSession;
use App\Models\AdmitCardSchedule;
use App\Models\AdmitCardSetting;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\ExamPaperRoom;
use App\Models\ExamSubject;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\AdmitCardService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\StudentSubjectService;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Navigation\Menu;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Examination -> Admit cards, the screen (AdmitCards). The rules of a row are
| AdmitCardService's and have their own tests (AdmitCardServiceTest); these
| are what the screen adds: who may open it, Class then Section then Exam,
| the grid saving through the service, a refusal landing on its box, and the
| print links.
|
| Wednesday 9 September 2026. Class VIII runs sections A (Aarav 1, Bela 2)
| and B (Chirag 1); Half Yearly has English and Science for VIII. Class IX
| runs no sections (Dev) and sits Half Yearly in English. Class X sits no
| exam. Asha is VIII A's class teacher and nothing else.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $this->ten = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'X', 'name' => 'Class X', 'sequence' => 100]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $structure->assignSection($this->eight, $this->a);
    $structure->assignSection($this->eight, $this->b);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33, 'type' => 'THEORY']);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English']);
    $this->science = $subject(['code' => 'SCI', 'name' => 'Science']);

    foreach ([$this->eight, $this->nine, $this->ten] as $class) {
        $structure->assignSubject($class, $this->english);
    }
    $structure->assignSubject($this->eight, $this->science);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'classes' => [$this->eight->id, $this->nine->id]], null, $this->admin->id);
    app(MarkDistributionService::class)->save($this->exam, [$this->eight->id, $this->nine->id], [
        ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '100'],
    ]);

    $this->english8 = $exams->includePaper($this->exam, $this->eight, $this->english);
    $this->science8 = $exams->includePaper($this->exam, $this->eight, $this->science);
    $this->english9 = $exams->includePaper($this->exam, $this->nine, $this->english);

    $enrol = function (string $name, SchoolClass $class, ?Section $section, int $roll) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'middle_name' => null, 'last_name' => 'Rao']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section?->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', $this->eight, $this->a, 1);
    $this->bela = $enrol('Bela', $this->eight, $this->a, 2);
    $this->chirag = $enrol('Chirag', $this->eight, $this->b, 1);
    $this->dev = $enrol('Dev', $this->nine, null, 1);

    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $asha = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'status' => 'ACTIVE']);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'staff_id' => $asha->id,
    ]);
});

it('is in the menu under Examination, for teachers and the office but not for everybody', function () {
    $entry = collect(Menu::sections())->flatten(1)->firstWhere('route', 'exams.admit-cards');

    expect($entry)->not->toBeNull()
        ->and($entry['ability'])->toBe('exams.admit-cards')
        ->and($entry['ready'])->toBeTrue()
        ->and(collect(Menu::sections()[__('Examination')])->pluck('route'))->toContain('exams.admit-cards')
        ->and(Abilities::all())->toContain('exams.admit-cards');

    foreach (['teacher', 'class_teacher', 'clerk', 'receptionist', 'accountant', 'principal', 'admin'] as $code) {
        expect(Abilities::defaults($code))->toContain('exams.admit-cards');
    }

    foreach (['security', 'store_keeper', 'auditor', 'parent'] as $code) {
        expect(Abilities::defaults($code))->not->toContain('exams.admit-cards');
    }

    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee(route('exams.admit-cards'), false);
});

it('opens for the admin and turns away a role without it, on the screen and the print', function () {
    $this->actingAs($this->admin)->get(route('exams.admit-cards'))
        ->assertOk()
        ->assertSee('Admit cards')
        ->assertSee('Pick a class first');

    $guard = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'security'], ['name' => 'Security'])->id]);

    $this->actingAs($guard)->get(route('exams.admit-cards'))->assertForbidden();
    $this->actingAs($guard)->get(route('exams.admit-cards.print', ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id]))->assertForbidden();
});

it('gives a teacher only the classes and sections they teach', function () {
    $screen = Livewire::actingAs($this->teacher)->test(AdmitCards::class);

    expect(array_keys($screen->viewData('classes')))->toBe([$this->eight->id]);

    $screen->set('classId', $this->eight->id);
    expect(array_keys($screen->viewData('sections')))->toBe([$this->a->id]);

    // A class they do not teach, typed into the address, is dropped.
    Livewire::actingAs($this->teacher)->withQueryParams(['class' => $this->nine->id])->test(AdmitCards::class)
        ->assertSet('classId', null);

    // So is a section they do not teach.
    Livewire::actingAs($this->teacher)->withQueryParams(['class' => $this->eight->id, 'section' => $this->b->id, 'exam' => $this->exam->id])->test(AdmitCards::class)
        ->assertSet('sectionId', null)
        ->assertViewHas('ready', false);
});

it('asks for the section of a class that runs sections before the grid shows', function () {
    $screen = Livewire::actingAs($this->admin)->test(AdmitCards::class)
        ->set('classId', $this->eight->id)
        ->set('examId', $this->exam->id)
        ->assertViewHas('needsSection', true)
        ->assertViewHas('ready', false)
        ->assertSee('Class VIII has sections');

    $screen->set('sectionId', $this->a->id)
        ->assertViewHas('ready', true)
        ->assertSee('Date, time and room')
        ->assertSee('English')
        ->assertSee('Science')
        ->assertSee('saved for Class VIII section A only');

    expect(array_keys($screen->get('rows')))->toEqualCanonicalizing([$this->english8->id, $this->science8->id]);

    // Changing the class clears the section and the exam.
    $screen->set('classId', $this->nine->id)
        ->assertSet('sectionId', null)
        ->assertSet('examId', null)
        ->assertSet('rows', []);
});

it('works for a class with no sections, with section left empty', function () {
    Livewire::actingAs($this->admin)->test(AdmitCards::class)
        ->set('classId', $this->nine->id)
        ->assertViewHas('sections', [])
        ->set('examId', $this->exam->id)
        ->assertViewHas('ready', true)
        ->assertSee('Dev Rao');
});

it('lists only the picked section’s students, and a Stream filter only where the class has streams', function () {
    $science = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'SCI_AC', 'name' => 'Science']);
    $commerce = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'COM_AC', 'name' => 'Commerce']);
    app(LookupCatalogue::class)->forget();

    // Section A shows its own two, section B its one.
    $screen = Livewire::actingAs($this->admin)->test(AdmitCards::class)
        ->set('classId', $this->eight->id)
        ->set('examId', $this->exam->id)
        ->set('sectionId', $this->a->id)
        ->assertViewHas('streams', []);

    expect($screen->viewData('roster')->pluck('first_name')->all())->toBe(['Aarav', 'Bela']);

    $screen->set('sectionId', $this->b->id);
    expect($screen->viewData('roster')->pluck('first_name')->all())->toBe(['Chirag']);

    // Streams in VIII A: the dropdown offers them, and narrows the list and the print.
    Enrollment::where('student_id', $this->aarav->id)->update(['stream_id' => $science->id]);
    Enrollment::where('student_id', $this->bela->id)->update(['stream_id' => $commerce->id]);

    $screen->set('sectionId', $this->a->id)
        ->assertViewHas('streams', [$commerce->id => 'Commerce', $science->id => 'Science'])
        ->assertSee('All streams')
        ->set('streamId', $science->id);

    expect($screen->viewData('roster')->pluck('first_name')->all())->toBe(['Aarav'])
        ->and($screen->viewData('printQuery'))->toMatchArray(['stream' => $science->id]);

    $cards = app(AdmitCardService::class)->cards($this->exam, $this->eight, $this->a->id, $this->admin, null, 'all', null, $science->id);
    expect($cards)->toHaveCount(1);

    // Another section, or another class, clears the stream.
    $screen->set('sectionId', $this->b->id)->assertSet('streamId', null);
    $screen->set('sectionId', $this->a->id)->set('streamId', $science->id)
        ->set('classId', $this->nine->id)->assertSet('streamId', null);
});

it('lists the subjects Exam subjects shows: those taught in the section, and a stream’s own', function () {
    $session = $this->session->id;
    // Science is taught in VIII A only.
    app(AcademicStructureService::class)->limitSubjectToSections($this->eight, $this->science, [$this->a->id], $session);
    $subjects = fn ($screen) => $screen->viewData('schedule')->pluck('subject')->all();

    $screen = Livewire::actingAs($this->admin)->test(AdmitCards::class)
        ->set('classId', $this->eight->id)->set('examId', $this->exam->id)->set('sectionId', $this->b->id);
    expect($subjects($screen))->toBe(['English']);

    $screen->set('sectionId', $this->a->id);
    expect($subjects($screen))->toBe(['English', 'Science']);

    // Science optional in VIII; only Aarav (Science stream) takes it.
    $sci = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'SCI_AS', 'name' => 'Science']);
    $com = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'COM_AS', 'name' => 'Commerce']);
    app(LookupCatalogue::class)->forget();
    Enrollment::where('student_id', $this->aarav->id)->update(['stream_id' => $sci->id]);
    Enrollment::where('student_id', $this->bela->id)->update(['stream_id' => $com->id]);
    $options = app(StudentSubjectService::class);
    $options->setOptional($this->eight, $this->science, true);
    $options->pick($this->aarav, $this->science);

    $screen->set('streamId', $sci->id);
    expect($subjects($screen))->toBe(['English', 'Science']);

    $screen->set('streamId', $com->id);
    expect($subjects($screen))->toBe(['English'])
        ->and($screen->get('ticked'))->toBe([(string) $this->english->id]);

    // Saved under Commerce: Commerce's own schedule, the stream kept on it (owner, 2026-12-07).
    $screen->set('rows.'.$this->english8->id.'.exam_on', '2026-09-21')->call('save')->assertHasNoErrors();
    $saved = AdmitCardSchedule::query()->sole();
    expect($saved->subject_ids)->toEqualCanonicalizing([$this->english->id])
        ->and((int) $saved->stream_id)->toBe($com->id);

    $cards = app(AdmitCardService::class)->cards($this->exam, $this->eight, $this->a->id, $this->admin, null, 'all', null, $com->id);
    expect($cards)->toHaveCount(1);
});

it('says so when the class has no exam with subjects', function () {
    Livewire::actingAs($this->admin)->test(AdmitCards::class)
        ->set('classId', $this->ten->id)
        ->assertViewHas('exams', [])
        ->assertSee('This class has no exam with subjects yet. Set them up on Exams.');
});

it('saves the date, times and room for the section only (owner, 2026-12-21)', function () {
    $screen = Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->eight->id, 'section' => $this->a->id, 'exam' => $this->exam->id])
        ->test(AdmitCards::class)
        ->assertViewHas('ready', true)
        ->assertViewHas('undated', 2)
        ->assertSee('2 subjects have no date yet');

    $screen->set("rows.{$this->english8->id}.exam_on", '2026-09-14')
        ->set("rows.{$this->english8->id}.starts_at", '10:00')
        ->set("rows.{$this->english8->id}.ends_at", '13:00')
        ->set("rows.{$this->english8->id}.room", 'Room 12')
        ->assertViewHas('dirty', true)
        ->assertSee('Not saved yet')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast')
        ->assertViewHas('dirty', false)
        ->assertViewHas('undated', 1)
        ->assertSee('1 subject has no date yet');

    $slot = ExamPaperRoom::query()->where('exam_subject_id', $this->english8->id)->where('section_id', $this->a->id)->first();
    expect($slot->exam_on->format('Y-m-d'))->toBe('2026-09-14')
        ->and($slot->startsAt())->toBe('10:00')
        ->and($slot->endsAt())->toBe('13:00')
        ->and($slot->room)->toBe('Room 12')
        // The class's paper is not changed.
        ->and(ExamSubject::query()->find($this->english8->id)->exam_on)->toBeNull();

    // Section B keeps its own: nothing yet.
    $screen->set('sectionId', $this->b->id)
        ->assertSet("rows.{$this->english8->id}.exam_on", null)
        ->assertSet("rows.{$this->english8->id}.starts_at", null)
        ->assertSet("rows.{$this->english8->id}.room", null)
        ->assertSee('saved for Class VIII section B only');
});

it('copies one start and end time into every subject, saved by Save exam schedule', function () {
    $screen = Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->eight->id, 'section' => $this->a->id, 'exam' => $this->exam->id])
        ->test(AdmitCards::class)
        ->assertSee('Apply to all subjects')
        ->set('allStartsAt', '09:30')
        ->set('allEndsAt', '12:30')
        ->call('applyTimesToAll')
        ->assertHasNoErrors()
        ->assertSet("rows.{$this->english8->id}.starts_at", '09:30')
        ->assertSet("rows.{$this->science8->id}.ends_at", '12:30')
        ->assertViewHas('dirty', true);

    // Nothing saved until Save exam schedule.
    expect(ExamPaperRoom::query()->count())->toBe(0);

    $screen->set("rows.{$this->english8->id}.exam_on", '2026-09-14')
        ->set("rows.{$this->science8->id}.exam_on", '2026-09-15')
        ->call('save')
        ->assertHasNoErrors();

    expect(ExamPaperRoom::query()->where('exam_subject_id', $this->science8->id)->first()->startsAt())->toBe('09:30');

    // Only the end typed: every start stays; an end before the start is refused.
    $screen->set('allStartsAt', '')->set('allEndsAt', '13:00')->call('applyTimesToAll')
        ->assertSet("rows.{$this->english8->id}.ends_at", '13:00')
        ->set('allStartsAt', '14:00')->set('allEndsAt', '11:00')->call('applyTimesToAll')
        ->assertHasErrors('allEndsAt')
        ->assertSet("rows.{$this->english8->id}.starts_at", '09:30');
});

it('puts a refusal under the box it is about', function () {
    $screen = Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->eight->id, 'section' => $this->a->id, 'exam' => $this->exam->id])
        ->test(AdmitCards::class)
        ->set("rows.{$this->science8->id}.exam_on", '2026-09-15')
        ->set("rows.{$this->science8->id}.starts_at", '13:00')
        ->set("rows.{$this->science8->id}.ends_at", '10:00')
        ->call('save')
        ->assertHasErrors(["rows.{$this->science8->id}.ends_at"])
        ->assertSee('A paper has to end after it starts.');

    // Nothing saved; the typing is kept for correcting.
    expect(ExamPaperRoom::query()->count())->toBe(0);
    $screen->assertSet("rows.{$this->science8->id}.ends_at", '10:00');
});

it('neither checks nor fills an unticked subject (owner, 2026-12-07)', function () {
    $screen = Livewire::actingAs($this->admin)->withQueryParams(['class' => $this->eight->id, 'section' => $this->a->id, 'exam' => $this->exam->id])
        ->test(AdmitCards::class)
        ->set('ticked', [(string) $this->english->id]);

    // Apply to all fills the ticked subject only.
    $screen->set('allStartsAt', '11:30')->set('allEndsAt', '12:30')->call('applyTimesToAll')
        ->assertHasNoErrors()
        ->assertSet("rows.{$this->english8->id}.starts_at", '11:30')
        ->assertSet("rows.{$this->science8->id}.starts_at", null);

    // Science unticked, with a time and no date: saved all the same.
    $screen->set("rows.{$this->english8->id}.exam_on", '2026-09-14')
        ->set("rows.{$this->science8->id}.starts_at", '11:30')
        ->set("rows.{$this->science8->id}.ends_at", '12:30')
        ->call('save')
        ->assertHasNoErrors();

    expect(ExamPaperRoom::query()->where('exam_subject_id', $this->english8->id)->first()->exam_on->toDateString())->toBe('2026-09-14')
        ->and(ExamPaperRoom::query()->where('exam_subject_id', $this->science8->id)->exists())->toBeFalse();
});

it('links to the PDF for the section and for each student', function () {
    $section = ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id];

    Livewire::actingAs($this->admin)->withQueryParams($section)->test(AdmitCards::class)
        ->assertSee('Print all admit cards')
        ->assertSeeHtml(e(route('exams.admit-cards.print', $section)))
        ->assertSeeHtml(e(route('exams.admit-cards.print', [...$section, 'student' => $this->aarav->id])))
        ->assertSeeHtml(e(route('exams.admit-cards.print', [...$section, 'student' => $this->bela->id])))
        ->assertDontSee('Chirag Rao');
});

it('says so when the section has nobody on its roll', function () {
    Enrollment::query()->where('student_id', $this->chirag->id)->delete();

    Livewire::actingAs($this->admin)->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->b->id])
        ->test(AdmitCards::class)
        ->assertSee('No students on the roll of this class and section this session.')
        ->assertDontSee('Print admit cards');
});

it('saves the ticked subjects as an exam schedule, and opens and removes it from its tab', function () {
    $this->science->update(['type' => 'PRACTICAL']);
    app(StudentSubjectService::class)->setOptional($this->eight, $this->science, true);
    app(StudentSubjectService::class)->pick($this->aarav, $this->science);

    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->eight->id, 'section' => $this->a->id, 'exam' => $this->exam->id])
        ->test(AdmitCards::class)
        ->assertSet('ticked', [(string) $this->english->id, (string) $this->science->id])
        ->set('rows.'.$this->english8->id.'.room', 'R1')
        ->set('ticked', [(string) $this->english->id])
        ->assertSee('Not saved yet')
        // Changing the filter keeps what was typed.
        ->set('type', 'practical')
        ->assertSet('rows.'.$this->english8->id.'.room', 'R1')
        ->assertSet('ticked', [(string) $this->science->id])
        ->set('optionalId', $this->science->id)
        ->assertSee('Aarav')->assertDontSee('Bela')
        ->call('save')->assertHasNoErrors()
        ->set('type', 'theory')->set('optionalId', null)
        ->assertSee('Bela')
        ->call('tickAll', false)
        ->call('save')->assertHasErrors('ticked');

    $saved = AdmitCardSchedule::query()->sole();
    expect([$saved->subject_type, (int) $saved->optional_subject_id, $saved->subject_ids])->toBe(['practical', $this->science->id, [$this->science->id]]);

    $screen->call('openTab', 'saved')
        ->assertSee('Half Yearly')->assertSee('Subjects on the card')
        ->assertSee(route('exams.admit-cards.print', ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'type' => 'practical', 'optional' => $this->science->id]), false)
        ->call('openSchedule', $saved->id)
        ->assertSet('tab', 'make')->assertSet('type', 'practical')->assertSet('optionalId', $this->science->id)
        ->call('openTab', 'saved')
        ->set('removing', $saved->id)->assertSee('Remove this exam schedule?')
        ->call('removeSchedule');

    expect(AdmitCardSchedule::query()->count())->toBe(0);
});

// ------------------------------------------- as in the old ERP (2026-12-04)

it('prints the default instructions until the exam setter writes the school’s own', function () {
    $cards = app(AdmitCardService::class);

    expect($cards->wording($this->exam))->toBe([
        'title' => 'Half Yearly',
        'instructions' => AdmitCardService::DEFAULT_INSTRUCTIONS,
        'saved' => false,
    ]);

    Livewire::actingAs($this->admin)->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id])
        ->test(AdmitCards::class)
        ->assertSet('cardTitle', 'Half Yearly')
        ->set('cardTitle', 'Half Yearly Examination 2026')
        // The box shows the points numbered, and numbers them again when it is left.
        ->assertSet('cardInstructions', AdmitCardService::numberedLines(AdmitCardService::DEFAULT_INSTRUCTIONS))
        ->set('cardInstructions', "1. Come on time.\n\n- No phones.\n")
        ->call('numberInstructions')
        ->assertSet('cardInstructions', "1. Come on time.\n2. No phones.")
        ->call('saveWording')
        ->assertHasNoErrors()
        ->assertSet('cardInstructions', "1. Come on time.\n2. No phones.");

    expect($cards->wording($this->exam->fresh()))->toBe([
        'title' => 'Half Yearly Examination 2026',
        'instructions' => ['Come on time.', 'No phones.'],
        'saved' => true,
    ]);

    // Every class of the exam: Class IX's card says the same.
    $card = $cards->cards($this->exam, $this->eight, $this->a->id, $this->admin, $this->aarav->id)[0];
    expect($card['exam'])->toBe('Half Yearly Examination 2026');
});

it('prints no exam name when the box is left empty, and goes back to the usual wording', function () {
    $screen = Livewire::actingAs($this->admin)->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id])
        ->test(AdmitCards::class)
        ->set('cardTitle', '')
        ->call('saveWording');

    $cards = app(AdmitCardService::class);
    expect($cards->wording($this->exam)['title'])->toBe('');

    $screen->call('askResetWording')->assertSee('Back to the usual wording?')->call('confirmResetWording');

    expect($cards->wording($this->exam)['saved'])->toBeFalse()
        ->and(AdmitCardSetting::query()->count())->toBe(0);
});

it('refuses more than ten instructions, and lets only the exam setter change them', function () {
    Livewire::actingAs($this->admin)->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id])
        ->test(AdmitCards::class)
        ->set('cardInstructions', implode("\n", range(1, 11)).' rule')
        ->call('saveWording')
        ->assertHasErrors('cardInstructions');

    Livewire::actingAs($this->teacher)->withQueryParams(['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id])
        ->test(AdmitCards::class)
        ->assertDontSeeHtml('dusk="save-wording"')
        ->set('cardTitle', 'Changed')
        ->call('saveWording');

    expect(AdmitCardSetting::query()->count())->toBe(0);
});

it('prints only the ticked students, in the layout picked', function () {
    $query = ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id];

    Livewire::actingAs($this->admin)->withQueryParams($query)->test(AdmitCards::class)
        ->set('chosen', [(string) $this->bela->id])
        ->set('layout', 'copies')
        ->assertSee('Print 1 ticked card')
        ->assertSeeHtml(e(route('exams.admit-cards.print', [...$query, 'layout' => 'copies', 'students' => (string) $this->bela->id])))
        ->call('chooseAll', true)->assertCount('chosen', 2)
        ->call('chooseAll', false)->assertCount('chosen', 0)
        ->assertSee('Print all admit cards');

    $cards = app(AdmitCardService::class)->cards($this->exam, $this->eight, $this->a->id, $this->admin, [$this->bela->id, $this->chirag->id]);
    expect(array_column($cards, 'name'))->toBe(['Bela Rao']);

    $this->actingAs($this->admin)
        ->get(route('exams.admit-cards.print', [...$query, 'students' => $this->aarav->id.','.$this->bela->id, 'layout' => 'one', 'pdf' => 1]))
        ->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('prints only an exam of the session picked in the top bar', function () {
    // Session rule (owner, 2026-12-06): another session's exam is a 404.
    $query = ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'pdf' => 1];
    $this->actingAs($this->admin)->get(route('exams.admit-cards.print', $query))->assertOk();

    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31',
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    $this->actingAs($this->admin)->get(route('exams.admit-cards.print', $query))->assertNotFound();
});

it('prints the admission no. only while switched on, and the principal’s PNG signature above the Principal line', function () {
    Storage::fake('local');
    $query = ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id];
    $screen = fn () => Livewire::actingAs($this->admin)->withQueryParams($query)->test(AdmitCards::class);

    // Printed until switched off, for every exam of the school.
    $this->actingAs($this->admin)->get(route('exams.admit-cards.print', $query))->assertOk()->assertSee('Admission no.');
    $screen()->assertSet('showAdmissionNo', true)->set('showAdmissionNo', false);
    expect(app(AdmitCardService::class)->options()['show_admission_no'])->toBeFalse();
    $this->actingAs($this->admin)->get(route('exams.admit-cards.print', $query))->assertOk()->assertDontSee('Admission no.')
        // The right-hand facts move up a line: Roll no. sits beside Name, before Class.
        ->assertSeeInOrder(['>Name<', '>Roll no.<', '>Class<', '>Date of birth<', '>Father’s name<', '>Gender<'], false);

    // A PNG only.
    $screen()->set('signatureFile', UploadedFile::fake()->image('sign.jpg'))->assertHasErrors('signatureFile');
    expect(app(AdmitCardService::class)->options()['signature'])->toBeNull();

    $screen()->set('signatureFile', UploadedFile::fake()->image('sign.png', 300, 100))->assertHasNoErrors()
        ->assertSeeHtml('dusk="principal-signature"');
    $path = app(AdmitCardService::class)->options()['signature'];
    expect($path)->not->toBeNull();
    Storage::disk('local')->assertExists($path);

    // On the print view and in the PDF, in the row above the signature lines.
    $this->actingAs($this->admin)->get(route('exams.admit-cards.print', $query))->assertOk()
        ->assertSee('class="sign-images"', false)->assertSee('data:image/png;base64,', false);
    $this->actingAs($this->admin)->get(route('exams.admit-cards.print', $query + ['pdf' => 1]))->assertOk();

    // A teacher cannot change either; removing takes the file away.
    Livewire::actingAs($this->teacher)->withQueryParams($query)->test(AdmitCards::class)->call('removeSignature');
    expect(app(AdmitCardService::class)->options()['signature'])->toBe($path);
    $screen()->call('removeSignature');
    expect(app(AdmitCardService::class)->options()['signature'])->toBeNull();
    Storage::disk('local')->assertMissing($path);
});

it('prints the signature lines ticked, then the principal’s, sharing the width', function () {
    $query = ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id];
    $screen = fn () => Livewire::actingAs($this->admin)->withQueryParams($query)->test(AdmitCards::class);
    $print = fn () => $this->actingAs($this->admin)->get(route('exams.admit-cards.print', $query))->assertOk();

    // All four to begin with, a quarter-ish each.
    expect(app(AdmitCardService::class)->signLines())->toBe(['student', 'class_teacher', 'accounts', 'principal']);
    $print()->assertSeeInOrder(['Student’s Signature', 'Class Teacher', 'Accounts', 'Principal'])
        ->assertSee('width: 21.25%', false);

    // The student's off: Accounts moves into the row of three, 30% each.
    $screen()->assertSet('signs.student', true)->set('signs.student', false)->assertDispatched('toast');
    $print()->assertDontSee('Student’s Signature')
        ->assertSeeInOrder(['Class Teacher', 'Accounts', 'Principal'])
        ->assertSee('width: 30%', false);

    // The class teacher's off too: no line and no border left where it was.
    $screen()->set('signs.class_teacher', false);
    $print()->assertDontSee('Class Teacher')->assertSeeInOrder(['Accounts', 'Principal'])
        ->assertSee('width: 40%', false);

    // Only whoever sets exams up may change them; the principal's has no switch.
    Livewire::actingAs($this->teacher)->withQueryParams($query)->test(AdmitCards::class)
        ->set('signs.accounts', false)->assertSet('signs.accounts', true);
    expect(app(AdmitCardService::class)->signLines())->toBe(['accounts', 'principal']);
    $screen()->set('signs.principal', false);
    expect(app(AdmitCardService::class)->signLines())->toBe(['accounts', 'principal']);

    $this->actingAs($this->admin)->get(route('exams.admit-cards.print', $query + ['pdf' => 1]))->assertOk();
});
