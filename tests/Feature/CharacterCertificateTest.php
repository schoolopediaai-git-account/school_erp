<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Settings\LookupMaster;
use App\Livewire\StudentList;
use App\Livewire\Students\CharacterCertificates;
use App\Models\AcademicSession;
use App\Models\CertificateTemplate;
use App\Models\CharacterCertificate;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\CharacterCertificateService;
use App\Services\PermissionService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Lookups\LookupUsage;
use App\Support\Printing\CharacterCertificateLayout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Character certificates (M14-04), kept simple (owner, 2026-12-12). The
| wording has {tokens} and may be typed for each certificate; issuing fills
| them in for the student, numbers the certificate and freezes it - a later
| change to the template or to the student never changes one already issued,
| and a reprint is the same PDF. Edit changes the wording, conduct and dates
| of an issued one, keeping its number.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-01 10:00'));
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'city' => 'Kolkata']);
    $this->session = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $structure = app(AcademicStructureService::class);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $structure->assignSection($this->eight, $this->a);
    $structure->assignSection($this->eight, $this->b);
    $structure->assignSection($this->nine, $this->a);

    $n = 0;
    $this->admit = function (string $first, string $last, ?string $gender, ?Section $section = null, ?SchoolClass $class = null) use (&$n) {
        $n++;
        $mobile = '98043490'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);

        return app(StudentService::class)->admit([
            'admission_date' => '2019-04-12', 'admission_type_code' => 'NEW',
            'school_class_id' => ($class ?? $this->eight)->id, 'section_id' => ($section ?? $this->a)->id,
            'first_name' => $first, 'last_name' => $last, 'dob' => '2012-06-26', 'gender' => $gender,
            'category_code' => 'GEN', 'nationality' => 'IN',
            'father_name' => 'Father of '.$first, 'father_mobile' => $mobile, 'mother_name' => 'Mother of '.$first,
            'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
            'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
            'emergency_name' => 'Father of '.$first, 'emergency_relationship' => 'FATHER', 'emergency_mobile' => $mobile,
            'status' => 'ACTIVE',
        ], $this->admin->id);
    };

    $this->riya = ($this->admit)('Riya', 'Sharma', 'F');
    $this->aarav = ($this->admit)('Aarav', 'Mehta', 'M');
    $this->kiran = ($this->admit)('Kiran', 'Das', null);
    $this->bina = ($this->admit)('Bina', 'Roy', 'F', $this->b);

    $this->certificates = app(CharacterCertificateService::class);
});

/** The certificate's printed wording, as one string of plain text. */
function certificateText(CharacterCertificate $certificate): string
{
    return collect([...$certificate->data['body'], ...$certificate->data['closing']])
        ->map(fn (array $lines) => collect($lines)->map(fn (array $runs) => collect($runs)->pluck('text')->implode(''))->implode("\n"))
        ->implode("\n\n");
}

/** A clerk-like user holding exactly these abilities. */
function characterUserWith(array $abilities, string $roleCode = 'clerk'): User
{
    $role = Role::where('code', $roleCode)->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, array_values(array_diff(Abilities::all(), $abilities)), false);
    $permissions->setMany($role, $abilities, true);
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

// ============================================================ the template

it('starts every school on a built-in template that reads right', function () {
    $design = $this->certificates->template();

    expect($design['title'])->toBe('CHARACTER CERTIFICATE')
        ->and($design['body'])->toContain('{student_name}', '{son_daughter}', '{conduct}', '{His_Her}')
        ->and(array_column($design['signatories'], 'label'))->toBe(['Class Teacher', 'Principal'])
        ->and($design['show_letterhead'])->toBeTrue()
        ->and(CharacterCertificateLayout::unknownTokens($design['title'], $design['body'], $design['closing'], $design['place']))->toBe([]);
});

it('prints the wording typed for one certificate as text, never as HTML', function () {
    $certificate = $this->certificates->issue($this->riya, [
        'conduct' => 'GOOD',
        'body' => "Hello <b>{student_name}</b> <script>alert(1)</script>\r\n\r\n\r\nSecond **bold** para {studnet_name}",
    ], $this->admin);

    // The typo prints as typed; the markup prints as the characters it is.
    expect(certificateText($certificate))->toContain('Hello <b>Riya Sharma</b> <script>alert(1)</script>')
        ->and(certificateText($certificate))->toContain('{studnet_name}')
        ->and($certificate->body)->toStartWith('Hello <b>{student_name}</b>');

    $html = view('pdf.character-certificate', ['pages' => [[
        'cert' => $certificate->data, 'images' => $certificate->images, 'letterhead' => $certificate->letterhead,
    ]]])->render();

    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->and($html)->not->toContain('<script>alert(1)')
        ->and($html)->toContain('&lt;b&gt;Riya Sharma&lt;/b&gt;')
        // The one piece of formatting the wording has.
        ->and($html)->toContain('<b>bold</b>');
});

it('refuses an empty or too long wording and a date of issue in the future', function () {
    expect(fn () => $this->certificates->issue($this->riya, ['conduct' => 'GOOD', 'body' => '   '], $this->admin))
        ->toThrow(DomainRefusal::class, 'Write the certificate’s wording');

    expect(fn () => $this->certificates->issue($this->riya, ['conduct' => 'GOOD', 'body' => str_repeat('word ', 700)], $this->admin))
        ->toThrow(DomainRefusal::class, 'under '.CharacterCertificateLayout::MAX_BODY.' characters');

    expect(fn () => $this->certificates->issue($this->riya, ['conduct' => 'GOOD', 'issue_date' => '2026-09-02'], $this->admin))
        ->toThrow(DomainRefusal::class, 'date of issue cannot be in the future');

    expect(CharacterCertificate::query()->count())->toBe(0);

    // A date in the past is printed and kept.
    $certificate = $this->certificates->issue($this->riya, ['conduct' => 'GOOD', 'issue_date' => '2026-08-15'], $this->admin);
    expect($certificate->issue_date->toDateString())->toBe('2026-08-15')
        ->and($certificate->data['issue_date'])->toBe('15/08/2026');
});

it('reads paragraphs and bold only, and a lone ** or a star in a name changes nothing', function () {
    $runs = CharacterCertificateLayout::compose("First **{student_name}** line\nnext line\n\n\nSecond ** alone", ['student_name' => 'A**B']);

    expect($runs)->toHaveCount(2)
        ->and($runs[0])->toHaveCount(2)
        ->and($runs[0][0])->toBe([
            ['text' => 'First ', 'bold' => false],
            ['text' => 'A**B', 'bold' => true],
            ['text' => ' line', 'bold' => false],
        ])
        ->and($runs[1][0])->toBe([['text' => 'Second ** alone', 'bold' => false]])
        // A value with nothing on the record prints a line to fill by hand.
        ->and(CharacterCertificateLayout::fill('{father_name}', ['father_name' => '']))->toBe(CharacterCertificateLayout::BLANK);
});

// ============================================================ tokens

it('writes he, she or the student from the student’s gender', function () {
    $girl = certificateText($this->certificates->issue($this->riya, ['conduct' => 'VERY_GOOD'], $this->admin));
    $boy = certificateText($this->certificates->issue($this->aarav, ['conduct' => 'EXCELLENT'], $this->admin));
    $unknown = certificateText($this->certificates->issue($this->kiran, ['conduct' => 'GOOD'], $this->admin));

    expect($girl)->toContain('Riya Sharma, daughter of Father of Riya, Admission No. '.$this->riya->admission_no)
        ->and($girl)->toContain('since 12/04/2019, and was in Class VIII during the session 2026-27')
        ->and($girl)->toContain('Her date of birth, as recorded in the admission register of the school, is 26/06/2012 (Twenty Sixth June Two Thousand Twelve)')
        ->and($girl)->toContain('she bears a good moral character. Her conduct during her stay in this school has been Very good.')
        ->and($girl)->toContain('We wish her every success in life.')
        ->and($boy)->toContain('Aarav Mehta, son of Father of Aarav')
        ->and($boy)->toContain('he bears a good moral character. His conduct during his stay')
        ->and($boy)->toContain('We wish him every success')
        ->and($unknown)->toContain('Kiran Das, child of Father of Kiran')
        ->and($unknown)->toContain('The student’s date of birth')
        ->and($unknown)->toContain('the student bears a good moral character. The student’s conduct during the student’s stay')
        ->and($unknown)->toContain('We wish the student every success');
});

it('fills every token the screen offers', function () {
    $values = $this->certificates->valuesFor($this->riya, ['conduct' => 'GOOD', 'leaving_date' => '2026-08-31', 'issue_date' => '2026-09-01']);

    expect(array_keys($values))->toEqualCanonicalizing(array_keys(CharacterCertificateLayout::tokens()))
        ->and($values['study_period'])->toBe('from 12/04/2019 to 31/08/2026')
        ->and($values['date_of_leaving'])->toBe('31/08/2026')
        ->and($values['section'])->toBe('A')
        ->and($values['school_name'])->toBe('Test School')
        ->and($values['school_place'])->toBe('Kolkata')
        ->and($values['today'])->toBe('01/09/2026')
        ->and($values['conduct'])->toBe('Good');
});

it('takes the date of leaving from the student’s issued TC', function () {
    TransferCertificate::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $this->aarav->id,
        'format' => 'standard', 'status' => 'ISSUED', 'serial' => 1, 'number' => '0001', 'data' => ['values' => []],
        'issue_date' => '2026-08-20', 'issued_at' => now(),
    ]);

    expect($this->certificates->leavingDateFor($this->aarav))->toBe('2026-08-20')
        ->and($this->certificates->leavingDateFor($this->riya))->toBeNull();

    Livewire::test(CharacterCertificates::class)
        ->call('start', $this->aarav->id)
        ->assertSet('leavingDate', '2026-08-20')
        ->assertSet('studentId', $this->aarav->id)
        ->assertSee('from 12/04/2019 to 20/08/2026');
});

// ============================================================ issue

it('numbers each certificate and freezes it: a later template or record change never touches it', function () {
    $first = $this->certificates->issue($this->riya, ['conduct' => 'GOOD', 'remarks' => 'A cheerful and helpful girl.'], $this->admin);
    $second = $this->certificates->issue($this->aarav, ['conduct' => 'GOOD'], $this->admin);

    expect($first->number)->toBe('0001')
        ->and($second->number)->toBe('0002')
        ->and($first->school_class_id)->toBe($this->eight->id)
        ->and($first->section_id)->toBe($this->a->id)
        ->and(certificateText($first))->toContain('A cheerful and helpful girl.')
        ->and(certificateText($first))->not->toContain('We wish')
        ->and($first->conduct_id)->toBe(app(LookupCatalogue::class)->id('conduct', 'GOOD'));

    $before = certificateText($first->fresh());
    $pdf = $this->certificates->printFor($first->fresh(), $this->admin);

    // A template saved (as one from before the page went), the student renamed.
    $design = $this->certificates->template();
    $design['title'] = 'CONDUCT CERTIFICATE';
    $design['body'] = 'Something else entirely about {student_name}.';
    CertificateTemplate::query()->updateOrCreate(['kind' => CertificateTemplate::CHARACTER], ['design' => $design]);
    $this->riya->update(['first_name' => 'Renamed']);
    $this->travel(400)->days();

    $again = $first->fresh();

    expect(certificateText($again))->toBe($before)
        ->and($again->data['title'])->toBe('CHARACTER CERTIFICATE')
        ->and($this->certificates->printFor($again, $this->admin))->toBe($pdf)
        ->and($again->fresh()->reprint_count)->toBe(1);

    // And the model refuses to change what was printed.
    expect(fn () => $again->update(['data' => ['title' => 'x']]))->toThrow(LogicException::class)
        ->and(fn () => $again->delete())->toThrow(LogicException::class);
});

it('gives a student one standing certificate a session, and another after a cancel', function () {
    $first = $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);

    expect(fn () => $this->certificates->issue($this->riya, ['conduct' => 'EXCELLENT'], $this->admin))
        ->toThrow(DomainRefusal::class, 'already has character certificate 0001');

    expect(fn () => $this->certificates->cancel($first, 'no', $this->admin))
        ->toThrow(DomainRefusal::class, 'Write why');

    $this->certificates->cancel($first, 'Conduct was entered wrongly', $this->admin);

    expect($first->fresh()->status)->toBe('CANCELLED')
        ->and($first->fresh()->number)->toBe('0001')
        ->and($first->fresh()->cancel_reason)->toBe('Conduct was entered wrongly');

    $second = $this->certificates->issue($this->riya, ['conduct' => 'EXCELLENT'], $this->admin);
    expect($second->number)->toBe('0002');

    // A cancelled certificate is not printed.
    $this->get(route('students.character.print', $first))->assertStatus(409);
    $this->get(route('students.character.print', $second))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('refuses a conduct not on the list and a date of leaving in the future', function () {
    expect(fn () => $this->certificates->issue($this->riya, ['conduct' => 'SAINTLY'], $this->admin))
        ->toThrow(DomainRefusal::class, 'Pick the student’s conduct');

    expect(fn () => $this->certificates->issue($this->riya, ['conduct' => 'GOOD', 'leaving_date' => '2026-12-01'], $this->admin))
        ->toThrow(DomainRefusal::class, 'cannot be in the future');

    expect(CharacterCertificate::query()->count())->toBe(0);
});

it('counts the first print and every reprint', function () {
    $certificate = $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);

    $this->get(route('students.character.print', $certificate))->assertOk();
    expect($certificate->fresh()->first_printed_at)->not->toBeNull()
        ->and($certificate->fresh()->reprint_count)->toBe(0);

    $this->get(route('students.character.print', $certificate))->assertOk();
    $this->get(route('students.character.print', $certificate))->assertOk();
    expect($certificate->fresh()->reprint_count)->toBe(2);
});

// ============================================================ editing

it('changes an issued certificate and keeps its number, photo and letterhead', function () {
    $certificate = $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);
    $this->certificates->printFor($certificate->fresh(), $this->admin);
    $letterhead = $certificate->letterhead;

    $form = $this->certificates->formFor($certificate);
    expect($form['conduct'])->toBe('GOOD')
        ->and($form['body'])->toContain('{student_name}')
        ->and($form['issue_date'])->toBe('2026-09-01');

    $this->travel(5)->days();
    $edited = $this->certificates->edit($certificate, [
        'conduct' => 'EXCELLENT',
        'body' => 'Certified that **{student_name}** behaved {conduct}.',
        'remarks' => 'All the best.',
        'leaving_date' => '2026-09-03',
        'issue_date' => '2026-09-04',
    ], $this->admin)->fresh();

    expect($edited->number)->toBe('0001')
        ->and($edited->id)->toBe($certificate->id)
        ->and(certificateText($edited))->toBe("Certified that Riya Sharma behaved Excellent.\n\nAll the best.")
        ->and($edited->conduct_id)->toBe(app(LookupCatalogue::class)->id('conduct', 'EXCELLENT'))
        ->and($edited->leaving_date->toDateString())->toBe('2026-09-03')
        ->and($edited->data['issue_date'])->toBe('04/09/2026')
        ->and($edited->data['title'])->toBe('CHARACTER CERTIFICATE')
        ->and($edited->letterhead)->toBe($letterhead)
        ->and($edited->edited_by)->toBe($this->admin->id)
        ->and($edited->edited_at)->not->toBeNull()
        ->and($edited->reprint_count)->toBe(0)
        ->and(CharacterCertificate::query()->count())->toBe(1);

    // The next print is the new wording.
    $this->get(route('students.character.print', $edited))->assertOk();
    expect($edited->fresh()->reprint_count)->toBe(1);

    // Still refused outside an edit, and refused on a cancelled one.
    expect(fn () => $edited->fresh()->update(['conduct_id' => null]))->toThrow(LogicException::class);

    $this->certificates->cancel($edited, 'Issued by mistake', $this->admin);
    expect(fn () => $this->certificates->edit($edited->fresh(), ['conduct' => 'GOOD'], $this->admin))
        ->toThrow(DomainRefusal::class, 'is cancelled');
});

it('edits from the screen: Edit, change, confirm, save', function () {
    $certificate = $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);

    Livewire::test(CharacterCertificates::class)
        ->call('open', $certificate->id)
        ->assertSee('Edit')
        ->call('startEdit')
        ->assertSet('editing', true)
        ->assertSet('conduct', 'GOOD')
        ->set('body', 'Plainly, {student_name} was {conduct}.')
        ->set('conduct', 'VERY_GOOD')
        ->assertSee('Plainly, Riya Sharma was Very good.')
        ->set('body', ' ')
        ->call('confirmEdit')
        ->assertHasErrors('body')
        ->call('resetBody')
        ->set('body', 'Plainly, {student_name} was {conduct}.')
        ->call('confirmEdit')
        ->assertSet('confirmingEdit', true)
        ->assertSee('Save changes to certificate no. 0001?')
        ->call('saveEdit')
        ->assertSet('editing', false)
        ->assertSet('certificateId', $certificate->id)
        ->assertSee('Last changed');

    expect(certificateText($certificate->fresh()))->toStartWith('Plainly, Riya Sharma was Very good.')
        ->and($certificate->fresh()->number)->toBe('0001');
});

// ============================================================ the screens

it('issues one from the screen: conduct, preview, confirm, issue', function () {
    Livewire::test(CharacterCertificates::class)
        ->set('findClass', $this->eight->id)
        ->assertSee('Riya Sharma')
        ->assertSee('Bina Roy')
        ->set('findSection', $this->b->id)
        ->assertDontSee('Riya Sharma')
        ->set('findClass', $this->eight->id)
        ->call('start', $this->riya->id)
        ->assertSee('Gets no. 0001 when issued')
        ->assertSee(', daughter of Father of Riya')
        ->assertSet('issueDate', '2026-09-01')
        ->set('body', 'A good student, {student_name}. Conduct: **{conduct}**.')
        ->call('confirmIssue')
        ->assertHasErrors('conduct')
        ->set('conduct', 'EXCELLENT')
        ->assertSee('Conduct: <b>Excellent</b>', false)
        ->set('remarks', 'Best wishes from all of us.')
        ->call('confirmIssue')
        ->assertSet('confirmingIssue', true)
        ->call('issue')
        ->assertSet('studentId', null)
        ->assertSee('As printed')
        ->assertSee('Best wishes from all of us.');

    $certificate = CharacterCertificate::query()->sole();
    expect($certificate->number)->toBe('0001')
        ->and($certificate->remarks)->toBe('Best wishes from all of us.')
        ->and(certificateText($certificate))->toStartWith('A good student, Riya Sharma. Conduct: Excellent.');

    // The student's own button: their standing certificate opens.
    Livewire::withQueryParams(['student' => $this->riya->id])->test(CharacterCertificates::class)
        ->assertSet('certificateId', $certificate->id);
});

it('sorts the register by its headings', function () {
    foreach ([$this->kiran, $this->riya, $this->aarav] as $student) {
        $this->certificates->issue($student, ['conduct' => 'GOOD'], $this->admin);
    }
    ($this->admit)('Zoya', 'Khan', 'F', $this->a, $this->nine);
    $this->certificates->issue(Student::query()->where('first_name', 'Zoya')->sole(), ['conduct' => 'GOOD'], $this->admin);

    $order = fn ($test) => $test->viewData('register')->getCollection()->map(fn ($c) => $c->student->first_name)->all();

    $screen = Livewire::test(CharacterCertificates::class);
    expect($order($screen))->toBe(['Zoya', 'Aarav', 'Riya', 'Kiran']);

    $screen->call('sortOn', 'student');
    expect($order($screen))->toBe(['Aarav', 'Kiran', 'Riya', 'Zoya']);

    $screen->call('sortOn', 'student');
    expect($order($screen))->toBe(['Zoya', 'Riya', 'Kiran', 'Aarav']);

    $screen->call('sortOn', 'class');
    expect($order($screen)[3])->toBe('Zoya');

    $screen->call('sortOn', 'number');
    expect($order($screen))->toBe(['Kiran', 'Riya', 'Aarav', 'Zoya'])
        ->and($screen->get('sort'))->toBe('number');

    // A column that is not one is ignored.
    $screen->call('sortOn', 'secret');
    expect($screen->get('sort'))->toBe('number');
});

it('filters the register by class and section', function () {
    $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);
    $this->certificates->issue($this->bina, ['conduct' => 'GOOD'], $this->admin);

    Livewire::test(CharacterCertificates::class)
        ->set('class', $this->eight->id)
        ->set('section', $this->b->id)
        ->assertSee('Bina Roy')
        ->assertDontSee('Riya Sharma');
});

// ============================================================ who may

it('turns away anybody without the page, on the screens and the PDFs', function () {
    $certificate = $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);
    $this->actingAs(characterUserWith(['students.view', 'students.all']));

    $this->get(route('students.character'))->assertForbidden();
    $this->get(route('students.character.print', $certificate))->assertForbidden();
});

it('gives a View-only role the register and reprints, and nothing that changes anything', function () {
    $certificate = $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);
    $this->actingAs(characterUserWith(['students.character', 'students.view', 'students.all']));

    Livewire::test(CharacterCertificates::class)
        ->assertSee('Riya Sharma')
        ->assertDontSee('Issue a certificate')
        ->call('start', $this->aarav->id)
        ->assertSet('studentId', null)
        ->assertDispatched('toast')
        ->call('open', $certificate->id)
        ->call('startEdit')
        ->assertSet('editing', false)
        ->call('confirmCancel', $certificate->id)
        ->assertSet('cancellingId', null);

    $this->get(route('students.character.print', $certificate))->assertOk();

    expect(CharacterCertificate::query()->count())->toBe(1);
});

it('keeps a teacher given the page to the classes they teach', function () {
    $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);
    $teacher = characterUserWith(['students.character', 'students.view'], 'teacher');
    app(TeachingScope::class)->forget();
    $this->actingAs($teacher);

    Livewire::test(CharacterCertificates::class)->assertDontSee('Riya Sharma');
    $this->get(route('students.character.print', CharacterCertificate::query()->sole()))->assertForbidden();
});

it('never lets a parent in, even when the school ticks the page for parents', function () {
    $certificate = $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);
    $role = Role::where('code', 'parent')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['students.view', 'students.character', 'students.character:add', 'students.character:edit'], true);
    app(RoleAbilities::class)->forget();

    $parent = User::factory()->create(['role_id' => $role->id]);
    $this->riya->father->update(['user_id' => $parent->id]);
    app(ParentScope::class)->forget();

    $this->actingAs($parent);
    expect(app(ParentScope::class)->isParent($parent))->toBeTrue();

    $this->get(route('students.character'))->assertForbidden();
    $this->get(route('students.character.print', $certificate))->assertForbidden();
    expect($this->certificates->visibleTo($parent)->count())->toBe(0);
});

it('offers the certificate from the student register only to those who may open it', function () {
    Livewire::test(StudentList::class)->assertSee(route('students.character', ['student' => $this->riya->id]), false);

    $this->actingAs(characterUserWith(['students.view', 'students.all']));
    Livewire::test(StudentList::class)->assertDontSee(route('students.character', ['student' => $this->riya->id]), false);
});

it('gives the page and its actions to the roles that should have them', function () {
    $defaults = fn (string $code) => Abilities::defaults($code);

    expect($defaults('principal'))->toContain('students.character', 'students.character:add', 'students.character:edit', 'students.character:delete')
        ->and($defaults('clerk'))->toContain('students.character')
        ->and($defaults('clerk'))->not->toContain('students.character:add')
        ->and($defaults('teacher'))->not->toContain('students.character')
        ->and($defaults('parent'))->not->toContain('students.character');
});

it('keeps conduct as a school list that knows it is in use', function () {
    expect(LookupMaster::types())->toHaveKey('conduct')
        ->and(app(LookupCatalogue::class)->options('conduct'))->toBe([
            'EXCELLENT' => 'Excellent', 'VERY_GOOD' => 'Very good', 'GOOD' => 'Good', 'SATISFACTORY' => 'Satisfactory',
        ]);

    $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);

    expect(LookupUsage::count(Lookup::query()->where('type', 'conduct')->where('code', 'GOOD')->sole()))->toBe(1);
});

it('keeps the register and its counts to the session picked in the top bar', function () {
    // Session rule (owner, 2026-12-06).
    $certificate = $this->certificates->issue($this->riya, ['conduct' => 'GOOD'], $this->admin);
    $old = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31']);

    Livewire::actingAs($this->admin)->test(CharacterCertificates::class)
        ->assertViewHas('register', fn ($page) => $page->total() === 1)
        ->assertViewHas('counts', fn (array $c) => $c['ISSUED'] === 1 && $c['session'] === 1);

    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)->test(CharacterCertificates::class)
        ->assertViewHas('register', fn ($page) => $page->total() === 0)
        ->assertViewHas('counts', fn (array $c) => $c['ISSUED'] === 0 && $c['CANCELLED'] === 0 && $c['session'] === 0);

    // Its own print is judged in its own session.
    expect($this->certificates->allows($this->admin, $certificate))->toBeTrue();
});
