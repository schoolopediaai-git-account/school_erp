<?php

use App\Livewire\IdCards\StaffCards;
use App\Livewire\IdCards\StudentCards;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\IdCardSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\IdCardService;
use App\Services\StaffService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\IdCardLayout;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Identity cards (M14-05): single-sided, portrait, with the photograph.
|
| Class VI, sections A (Aarav, Bela) and B (Chirag). Aarav and Chirag have a
| photograph; Bela has none, so she is named and left out. Two staff: Asha
| (Mathematics, photo) and Ravi (no photo).
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'principal_name' => 'Dr. Meera Rao']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    $catalogue = app(LookupCatalogue::class);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->b = $b;

    $photo = fn () => UploadedFile::fake()->image('photo.jpg', 300, 375);
    $studentPhoto = $catalogue->firstMappedTo('student_document_type', 'PHOTO');

    $enrol = function (string $name, Section $section, int $roll, bool $withPhoto) use ($photo, $studentPhoto) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Rao']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => app(SchoolContext::class)->sessionId(), 'student_id' => $student->id,
            'school_class_id' => $this->six->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        if ($withPhoto) {
            app(StudentService::class)->attachDocument($student, $studentPhoto, $photo());
        }

        return $student;
    };

    $this->aarav = $enrol('Aarav', $a, 1, true);
    $this->bela = $enrol('Bela', $a, 2, false);
    $this->chirag = $enrol('Chirag', $b, 1, true);

    $this->maths = $catalogue->find('department', $catalogue->codes('department')[0]);
    $this->asha = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Iyer', 'status' => 'ACTIVE', 'department_id' => $this->maths, 'employee_code' => 'EMP/001']);
    $this->ravi = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ravi', 'last_name' => 'Nair', 'status' => 'ACTIVE']);
    app(StaffService::class)->attachDocument($this->asha, $catalogue->firstMappedTo('staff_document_type', 'PHOTO'), $photo());

    $this->cards = app(IdCardService::class);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

it('prints a class or a section, and leaves out whoever has no photograph', function () {
    $class = $this->cards->studentsOfClass($this->six->id);

    expect(collect($class['cards'])->pluck('name')->all())->toBe(['Aarav Rao', 'Chirag Rao'])
        ->and($class['missing']->pluck('first_name')->all())->toBe(['Bela'])
        ->and($class['cards'][0]['photo'])->toStartWith('data:image/png;base64,')
        ->and($class['cards'][0]['subtitle'])->toBe('Class VI — A');

    // The details, in the design's order, without the class (it is the subtitle).
    expect(collect($class['cards'][0]['lines'])->pluck(0)->all())->toContain('Roll no.', 'Admission no.')
        ->and(collect($class['cards'][0]['lines'])->pluck(0)->all())->not->toContain('Class');

    // One section.
    $section = $this->cards->studentsOfClass($this->six->id, $this->b->id);
    expect(collect($section['cards'])->pluck('name')->all())->toBe(['Chirag Rao']);

    // The screen's counts come without drawing a card.
    $roster = $this->cards->rosterOfClass($this->six->id);
    expect($roster['ready'])->toHaveCount(2)->and($roster['missing'])->toHaveCount(1);
});

it('prints the admission number or employee code as a barcode - the library card', function () {
    $aarav = $this->cards->student($this->aarav)['cards'][0];
    $barcode = collect($aarav['lines'])->first(fn ($line) => isset($line['barcode']));

    // On for a new design, last, taking the room of two lines.
    expect($this->cards->settings(IdCardSetting::STUDENT)['fields'])->toContain(IdCardLayout::BARCODE)
        ->and(IdCardLayout::lineCount(IdCardSetting::STUDENT, IdCardLayout::default(IdCardSetting::STUDENT)['fields']))->toBe(IdCardLayout::MAX_LINES)
        ->and(IdCardLayout::lineCount(IdCardSetting::STAFF, IdCardLayout::default(IdCardSetting::STAFF)['fields']))->toBe(IdCardLayout::MAX_LINES)
        ->and($barcode)->not->toBeNull()
        ->and($barcode['text'])->toBe($this->aarav->admission_no)
        ->and($barcode['barcode'])->toStartWith('data:image/png;base64,')
        ->and($barcode['width'])->toBeLessThanOrEqual(48.0)->toBeGreaterThan(10.0);

    $asha = $this->cards->staffMember($this->asha)['cards'][0];
    expect(collect($asha['lines'])->first(fn ($line) => isset($line['barcode']))['text'])->toBe('EMP/001');

    // A design saved before the barcode existed keeps what it had: no barcode.
    IdCardSetting::query()->updateOrCreate(['type' => IdCardSetting::STAFF], ['settings' => ['fields' => ['designation', 'employee_code']]]);
    expect($this->cards->settings(IdCardSetting::STAFF)['fields'])->not->toContain(IdCardLayout::BARCODE)
        ->and(collect($this->cards->staffMember($this->asha)['cards'][0]['lines'])->filter(fn ($l) => isset($l['barcode'])))->toBeEmpty();

    // Moved like a detail; refused when the card has no room for two more lines.
    $this->actingAs($this->admin);
    Livewire::test(StudentCards::class)
        ->call('moveField', IdCardLayout::BARCODE, -1)
        ->call('toggleField', 'house')                    // full: refused
        ->assertDispatched('toast');
    $fields = $this->cards->settings(IdCardSetting::STUDENT)['fields'];
    expect(array_search(IdCardLayout::BARCODE, $fields, true))->toBe(count($fields) - 2)
        ->and($fields)->not->toContain('house');

    Livewire::test(StudentCards::class)
        ->call('toggleField', IdCardLayout::BARCODE)      // off
        ->call('toggleField', 'house')
        ->call('toggleField', 'dob')                      // six lines now
        ->call('toggleField', IdCardLayout::BARCODE)      // no room for two
        ->assertDispatched('toast');
    expect($this->cards->settings(IdCardSetting::STUDENT)['fields'])->not->toContain(IdCardLayout::BARCODE);

    // At 9 pt four lines fit: the barcode and two details.
    $large = $this->cards->save(IdCardSetting::STUDENT, ['detail_size' => '9', 'fields' => ['class', 'barcode', 'roll', 'dob', 'phone']]);
    expect($large['fields'])->toBe(['class', 'barcode', 'roll', 'dob']);

    // The card still prints on one card-sized page with the barcode on it.
    $this->cards->save(IdCardSetting::STUDENT, ['detail_size' => '6.5', 'fields' => IdCardLayout::default(IdCardSetting::STUDENT)['fields']]);
    $pdf = $this->cards->pdf(IdCardSetting::STUDENT, $this->cards->student($this->aarav)['cards'], IdCardService::CARD);
    $pdf->render();
    expect($pdf->getDomPDF()->getCanvas()->get_page_count())->toBe(1);
});

it('gives the PDF on a sheet of A4 or a card a page', function () {
    $this->actingAs($this->admin);

    $this->get(route('students.id-cards.print', ['class' => $this->six->id]))
        ->assertOk()->assertHeader('content-type', 'application/pdf');

    $this->get(route('students.id-cards.print', ['student' => $this->aarav->id, 'format' => 'card']))
        ->assertOk()->assertHeader('content-type', 'application/pdf');

    // A card a page is the card's own size.
    $pdf = $this->cards->pdf(IdCardSetting::STUDENT, $this->cards->student($this->aarav)['cards'], IdCardService::CARD);
    $size = $pdf->getDomPDF()->getPaperSize();
    expect(round(($size[2] - $size[0]) / 72 * 25.4, 1))->toBe(54.0)
        ->and(round(($size[3] - $size[1]) / 72 * 25.4, 1))->toBe(85.6);

    // Nobody with a photograph: nothing to print.
    $this->get(route('students.id-cards.print', ['student' => $this->bela->id]))->assertNotFound();

    // Staff: all, a department, one person.
    $this->get(route('staff.id-cards.print'))->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->get(route('staff.id-cards.print', ['department' => $this->maths]))->assertOk();
    $this->get(route('staff.id-cards.print', ['staff' => $this->ravi->id]))->assertNotFound();

    expect(collect($this->cards->staffOf()['cards'])->pluck('name')->all())->toBe(['Asha Iyer'])
        ->and($this->cards->staffOf()['missing']->pluck('first_name')->all())->toBe(['Ravi']);
});

it('keeps the card design to what fits, and its signature to its own file', function () {
    $saved = $this->cards->save(IdCardSetting::STUDENT, [
        'fields' => ['address', 'bogus', 'roll', 'roll', 'dob', 'father', 'mother', 'phone', 'blood_group', 'house', 'class'],
        'accent' => 'red',
        'signature' => '../../.env',
        'validity' => 'Valid till March 2027',
    ]);

    // Six lines at most; the class prints under the name, so it is kept too.
    expect($saved['fields'])->toBe(['address', 'roll', 'dob', 'father', 'mother', 'phone', 'class'])
        ->and(IdCardLayout::lineCount(IdCardSetting::STUDENT, $saved['fields']))->toBe(IdCardLayout::MAX_LINES)
        ->and($saved['accent'])->toBe(IdCardLayout::DEFAULT_ACCENT)
        ->and($saved['signature'])->toBeNull();

    $withSignature = $this->cards->storeSignature(IdCardSetting::STUDENT, UploadedFile::fake()->image('sign.png', 600, 200));
    Storage::disk('local')->assertExists($withSignature['signature']);

    $frame = $this->cards->frame(IdCardSetting::STUDENT);
    expect($frame['signature'])->toStartWith('data:image/png;base64,')
        ->and($frame['validity'])->toBe('Valid till March 2027');

    $this->cards->removeSignature(IdCardSetting::STUDENT);
    Storage::disk('local')->assertMissing($withSignature['signature']);

    // Larger text fits fewer lines: at 9 pt, four; a size not on the list is the default.
    $large = $this->cards->save(IdCardSetting::STUDENT, ['detail_size' => '9', 'name_size' => '11.5', 'fields' => ['class', 'roll', 'admission_no', 'dob', 'blood_group', 'father', 'phone']]);
    expect($large['fields'])->toBe(['class', 'roll', 'admission_no', 'dob', 'blood_group'])
        ->and($large['detail_size'])->toBe('9')
        ->and($this->cards->frame(IdCardSetting::STUDENT)['detail_size'])->toBe(9.0);

    $odd = $this->cards->save(IdCardSetting::STUDENT, ['detail_size' => '14', 'name_size' => 'huge']);
    expect($odd['detail_size'])->toBe('7')->and($odd['name_size'])->toBe('9.5');

    // The student card says the session when no validity line is set; staff says nothing.
    $this->cards->save(IdCardSetting::STUDENT, ['validity' => '']);
    expect($this->cards->frame(IdCardSetting::STUDENT)['validity'])->toBe('Session 2026-27')
        ->and($this->cards->frame(IdCardSetting::STAFF)['validity'])->toBe('');
});

it('prints a class or one student from the screen, and names who has no photo', function () {
    $this->actingAs($this->admin);

    Livewire::test(StudentCards::class)
        ->set('classId', $this->six->id)
        ->assertSee('Print 2 cards')
        ->assertSee('1 student has no photograph')
        ->assertSee('Bela Rao')
        ->assertSee('Aarav Rao')                           // the preview card
        ->set('sectionId', $this->b->id)
        ->assertSee('Print the card')
        ->call('setMode', 'one')
        ->set('search', 'Bela')
        ->call('pick', $this->bela->id)
        ->assertSee('has no photograph')
        ->assertDontSee('Print the card')
        ->call('pick', $this->aarav->id)
        ->assertSee('Print the card');

    // The design panel saves as it changes. The card is full at seven
    // details, so one comes off before another goes on.
    Livewire::test(StudentCards::class)
        ->call('toggleField', 'house')
        ->assertDispatched('toast')
        ->call('toggleField', 'phone')
        ->call('toggleField', 'house')
        ->call('moveField', 'house', -1);

    $fields = $this->cards->settings(IdCardSetting::STUDENT)['fields'];
    expect($fields)->toContain('house')->not->toContain('phone')
        ->and(array_search('house', $fields, true))->toBe(count($fields) - 2);

    // Staff cards have their own sizes, set on their own screen.
    Livewire::test(StaffCards::class)
        ->assertSee('Details 7 pt')
        ->set('designOpen', true)
        ->assertSee('Details text size')
        ->set('design.detail_size', '8.5')
        ->set('design.name_size', '11.5')
        ->set('designOpen', false)
        ->assertSee('Details 8.5 pt')
        ->assertSee('Name 11.5 pt');
    expect($this->cards->settings(IdCardSetting::STAFF))->toMatchArray(['detail_size' => '8.5', 'name_size' => '11.5'])
        ->and($this->cards->settings(IdCardSetting::STUDENT)['detail_size'])->toBe('7')
        ->and($this->cards->frame(IdCardSetting::STAFF)['name_size'])->toBe(11.5);

    Livewire::test(StaffCards::class)
        ->assertSee('Print the card')
        ->assertSee('1 person has no photograph')
        ->assertSee('Ravi Nair');
});

it('keeps the card screens to those who may print them', function () {
    $teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);

    $this->actingAs($teacher)->get(route('students.id-cards'))->assertForbidden();
    $this->actingAs($teacher)->get(route('staff.id-cards.print'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('students.id-cards'))->assertOk();
    $this->actingAs($this->admin)->get(route('staff.id-cards'))->assertOk();
});
