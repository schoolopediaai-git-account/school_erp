<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\FrontDesk\VisitorBook;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Models\Visitor;
use App\Services\VisitorService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| The visitor book (front-desk-module.md §5; M23-29, M23-30, M23-31): the
| service's rules (out never before in, only the last 4 of an ID, a returning
| visitor's name from the mobile), the page (tabs with counts, Mark out,
| filters, the drawer, remove as a soft delete, the guide), the photo and
| the printed register, and who may open it.
|
| The clock is pinned to Sunday 11 October 2026, 11:00 IST.
*/

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-11 11:00:00'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-11 11:00:00'));
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->classV = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->sectionA = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->classV->sections()->attach($this->sectionA->id, ['is_active' => true, 'school_id' => $this->school->id]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->user = fn (string $role) => User::factory()->create(['role_id' => Role::query()->where('code', $role)->value('id')]);
    $this->admin = ($this->user)('super_admin');
    $this->actingAs($this->admin);

    $this->service = app(VisitorService::class);
    $this->entry = fn (array $over = []) => [
        'name' => 'Ramesh Kumar', 'mobile' => '9876543210', 'people_count' => 1, 'purpose' => 'MEETING',
        'visited_on' => '2026-10-11', 'in_time' => '10:30', 'out_time' => '', 'note' => '', ...$over,
    ];
});

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

// ------------------------------------------------------------ the service (M23-29)

it('writes a visitor in on the school clock, stored on the school clock', function () {
    $visitor = $this->service->checkIn(($this->entry)(), $this->admin);

    expect($visitor->visited_on->toDateString())->toBe('2026-10-11')
        ->and($visitor->fresh()->getRawOriginal('in_at'))->toStartWith('2026-10-11 10:30')
        ->and($visitor->inLabel())->toBe('10:30')
        ->and($visitor->out_at)->toBeNull()
        ->and($visitor->created_by)->toBe($this->admin->id)
        ->and($visitor->school_id)->toBe($this->school->id)
        ->and($this->service->counts())->toBe(['inside' => 1, 'today' => 1, 'all' => 1]);
});

it('lists and counts All visits of the session picked in the top bar, the gate tabs stay live', function () {
    $this->service->checkIn(($this->entry)(), $this->admin);

    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    expect($this->service->counts())->toBe(['inside' => 1, 'today' => 1, 'all' => 0])
        ->and($this->service->browse(VisitorService::TAB_ALL)->count())->toBe(0)
        ->and($this->service->browse(VisitorService::TAB_INSIDE)->count())->toBe(1);
});

it('never lets the out time be before the in time', function () {
    expect(fn () => $this->service->checkIn(($this->entry)(['in_time' => '10:30', 'out_time' => '10:00'])))
        ->toThrow(DomainRefusal::class, 'The out time cannot be before the in time.');

    $visitor = $this->service->checkIn(($this->entry)());

    expect(fn () => $this->service->update($visitor, ($this->entry)(['out_time' => '09:59'])))
        ->toThrow(DomainRefusal::class, 'The out time cannot be before the in time.')
        ->and(fn () => $this->service->markOut($visitor, CarbonImmutable::parse('2026-10-11 09:30:00')))
        ->toThrow(DomainRefusal::class);

    expect($visitor->fresh()->out_at)->toBeNull();

    // The database refuses it too, whatever writes the row.
    expect(fn () => DB::table('visitors')->where('id', $visitor->id)->update(['out_at' => '2026-10-11 04:00:00']))
        ->toThrow(QueryException::class);
});

it('refuses an in or out time later than now', function () {
    expect(fn () => $this->service->checkIn(($this->entry)(['in_time' => '13:00'])))
        ->toThrow(DomainRefusal::class, 'The in time cannot be later than now.')
        ->and(fn () => $this->service->checkIn(($this->entry)(['out_time' => '12:00'])))
        ->toThrow(DomainRefusal::class, 'The out time cannot be later than now.')
        ->and(fn () => $this->service->checkIn(($this->entry)(['visited_on' => '2026-10-12', 'in_time' => '09:00'])))
        ->toThrow(DomainRefusal::class);
});

it('keeps only the last 4 of an ID number - a full Aadhaar is never saved anywhere', function () {
    $visitor = $this->service->checkIn(($this->entry)(['id_proof' => '1234 5678 9012']));

    expect($visitor->id_proof_last4)->toBe('9012');

    $everything = json_encode([
        DB::table('visitors')->get()->all(),
        ActivityLog::query()->get()->toArray(),
    ]);

    expect($everything)->not->toContain('123456789012')
        ->and($everything)->not->toContain('5678');

    // Fewer than 4 identifies nobody.
    expect(fn () => $this->service->checkIn(($this->entry)(['id_proof' => '12'])))
        ->toThrow(DomainRefusal::class, 'Write at least the last 4 digits of the ID.');

    // An edit with the box empty keeps what was held.
    $this->service->update($visitor, ($this->entry)(['id_proof' => '', 'name' => 'Ramesh K']));
    expect($visitor->fresh()->id_proof_last4)->toBe('9012')
        ->and(VisitorService::last4('ABCD-1234-XY9Z'))->toBe('XY9Z');
});

it('finds a returning visitor by mobile - the newest visit gives the name', function () {
    $this->service->checkIn(($this->entry)(['name' => 'Old Name', 'in_time' => '08:00', 'out_time' => '08:30']));
    $this->service->checkIn(($this->entry)(['name' => 'Ramesh Kumar', 'in_time' => '09:00']));

    expect($this->service->lastByMobile('9876543210')?->name)->toBe('Ramesh Kumar')
        ->and($this->service->lastByMobile('98765'))->toBeNull()
        ->and($this->service->lastByMobile('9000000000'))->toBeNull();
});

it('marks out once - a second press changes nothing', function () {
    $visitor = $this->service->checkIn(($this->entry)());

    $this->service->markOut($visitor);
    $first = $visitor->fresh()->out_at;

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-11 11:15:00'));
    $this->service->markOut($visitor->fresh());

    expect($first)->not->toBeNull()
        ->and($visitor->fresh()->out_at->equalTo($first))->toBeTrue()
        ->and($visitor->fresh()->durationLabel())->toBe('30 min')
        ->and($this->service->counts()['inside'])->toBe(0);
});

it('checks the purpose against the visit purpose list and the staff and student against the school', function () {
    expect(fn () => $this->service->checkIn(($this->entry)(['purpose' => 'PICNIC'])))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->checkIn(($this->entry)(['mobile' => '12345'])))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->checkIn(($this->entry)(['meet_staff_id' => 999999])))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->checkIn(($this->entry)(['student_id' => 999999])))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->checkIn(($this->entry)(['name' => ''])))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->checkIn(($this->entry)(['people_count' => 0])))->toThrow(DomainRefusal::class);

    expect(Visitor::query()->count())->toBe(0);
});

it('keeps another school’s visitors out of every list', function () {
    $this->service->checkIn(($this->entry)(['name' => 'Ours']));

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $theirs = Visitor::query()->create([
        'school_id' => $other->id, 'name' => 'Theirs', 'people_count' => 1,
        'purpose_id' => app(LookupCatalogue::class)->id('visit_purpose', 'MEETING'),
        'visited_on' => '2026-10-11', 'in_at' => '2026-10-11 04:00:00',
    ]);

    expect(Visitor::query()->pluck('name')->all())->toBe(['Ours'])
        ->and($this->service->counts()['all'])->toBe(1);

    $this->get(route('frontdesk.visitors.photo', $theirs->id))->assertNotFound();
});

// ------------------------------------------------------------ the page (M23-30)

it('writes a visitor in from the drawer - mobile first, the name fills itself for a returning visitor', function () {
    $this->service->checkIn(($this->entry)(['name' => 'Ramesh Kumar', 'in_time' => '08:00', 'out_time' => '08:20']));

    Livewire::test(VisitorBook::class)
        ->call('start')
        ->assertSet('showForm', true)
        ->assertSet('form.in_time', '11:00')
        ->assertSet('form.visited_on', '2026-10-11')
        ->set('form.mobile', '9876543210')
        ->assertSet('form.name', 'Ramesh Kumar')
        ->assertSee('Came before on 11/10/2026')
        ->set('form.visitor_type', 'GUEST')
        ->set('form.purpose', 'MEETING')
        ->set('form.people_count', '2')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success')
        ->assertSet('showForm', false);

    expect(Visitor::query()->whereNull('out_at')->first()?->people_count)->toBe(2);
});

it('shows each field’s problem in the drawer', function () {
    Livewire::test(VisitorBook::class)
        ->call('start')
        ->set('form.name', '')
        ->set('form.purpose', '')
        ->set('form.mobile', '123')
        ->call('save')
        ->assertHasErrors(['form.name', 'form.purpose', 'form.mobile', 'form.visitor_type']);

    Livewire::test(VisitorBook::class)
        ->call('start')
        ->set('form.name', 'Sita')
        ->set('form.visitor_type', 'VENDOR')
        ->set('form.purpose', 'DELIVERY')
        ->set('form.id_proof', '12')
        ->call('save')
        ->assertHasErrors(['form.id_proof']);

    expect(Visitor::query()->count())->toBe(0);
});

it('lists the tabs with counts and marks a visitor out', function () {
    $inside = $this->service->checkIn(($this->entry)(['name' => 'Inside Person', 'mobile' => '9111111111']));
    $this->service->checkIn(($this->entry)(['name' => 'Left Person', 'mobile' => '9222222222', 'in_time' => '09:00', 'out_time' => '09:40']));
    Carbon::setTestNow(Carbon::parse('2026-10-09 11:00:00'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-09 11:00:00'));
    $this->service->checkIn(($this->entry)(['name' => 'Friday Person', 'visited_on' => '2026-10-09', 'in_time' => '10:00', 'mobile' => '']));
    Carbon::setTestNow(Carbon::parse('2026-10-11 11:00:00'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-11 11:00:00'));

    $page = Livewire::test(VisitorBook::class)
        ->assertViewHas('counts', ['inside' => 1, 'today' => 2, 'all' => 3])
        ->assertSee('Inside Person')
        ->assertDontSee('Left Person')
        ->assertDontSee('Friday Person')
        ->assertSee('Mark out');

    $page->call('showTab', 'today')->assertSee('Left Person')->assertSee('40 min')->assertDontSee('Friday Person');
    $page->call('showTab', 'all')->assertSee('Friday Person')->assertSee('Not marked out')
        ->set('date', '2026-10-09')->assertSee('Friday Person')->assertDontSee('Left Person')
        ->set('date', '')->set('search', '92222')->assertSee('Left Person')->assertDontSee('Inside Person')
        ->set('search', 'friday')->assertSee('Friday Person')->assertDontSee('Left Person');

    Livewire::test(VisitorBook::class)
        ->call('markOut', $inside->id)
        ->assertDispatched('toast', variant: 'success')
        ->assertViewHas('counts', ['inside' => 0, 'today' => 2, 'all' => 3])
        ->assertSee('Nobody inside');

    expect($inside->fresh()->out_at)->not->toBeNull();
});

it('filters by purpose from the visit purpose list', function () {
    $this->service->checkIn(($this->entry)(['name' => 'Delivery Boy', 'purpose' => 'DELIVERY', 'mobile' => '9333333333']));
    $this->service->checkIn(($this->entry)(['name' => 'Interview Candidate', 'purpose' => 'INTERVIEW', 'mobile' => '9444444444']));

    Livewire::test(VisitorBook::class)
        ->set('purpose', 'DELIVERY')
        ->assertSee('Delivery Boy')
        ->assertDontSee('Interview Candidate')
        ->call('clearFilters')
        ->assertSee('Interview Candidate');
});

it('picks the child with Class and Section as two dropdowns', function () {
    $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Riya', 'last_name' => 'Sharma']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
        'school_class_id' => $this->classV->id, 'section_id' => $this->sectionA->id, 'status' => 'ACTIVE',
    ]);
    $teacher = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);

    Livewire::test(VisitorBook::class)
        ->call('start')
        ->assertViewHas('formIsParent', false)
        ->assertDontSee('Pick a class')
        ->set('form.visitor_type', 'PARENT')
        ->assertViewHas('formIsParent', true)
        ->assertViewHas('students', [])
        ->set('form.class_id', (string) $this->classV->id)
        ->assertViewHas('students', [])
        ->assertViewHas('sections', [$this->sectionA->id => 'A'])
        ->set('form.section_id', (string) $this->sectionA->id)
        ->assertViewHas('students', fn ($s) => isset($s[$student->id]))
        ->assertViewHas('staff', fn ($s) => str_starts_with($s[$teacher->id] ?? '', 'Asha'))
        ->set('form.name', 'Mr Sharma')
        ->set('form.purpose', 'PARENT_MEETING')
        ->set('form.student_id', (string) $student->id)
        ->set('form.meet_staff_id', (string) $teacher->id)
        ->call('save')
        ->assertHasNoErrors();

    $visitor = Visitor::query()->firstOrFail();
    expect($visitor->student_id)->toBe($student->id)->and($visitor->meet_staff_id)->toBe($teacher->id);

    // Editing brings the class and section back from the child's enrolment.
    Livewire::test(VisitorBook::class)
        ->call('edit', $visitor->id)
        ->assertSet('form.visitor_type', 'PARENT')
        ->assertSet('form.class_id', (string) $this->classV->id)
        ->assertSet('form.section_id', (string) $this->sectionA->id)
        ->assertSet('form.student_id', (string) $student->id)
        ->assertSet('form.id_proof', '');
});

it('asks a parent for class, section and child - and keeps no child for any other visitor', function () {
    $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Riya', 'last_name' => 'Sharma', 'is_rte' => true]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
        'school_class_id' => $this->classV->id, 'section_id' => $this->sectionA->id, 'status' => 'ACTIVE', 'roll_no' => '7',
    ]);
    $sectionB = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->classV->sections()->attach($sectionB->id, ['is_active' => true, 'school_id' => $this->school->id]);

    // A parent with no child picked: each of the three is asked for, in easy words.
    Livewire::test(VisitorBook::class)
        ->call('start')
        ->set('form.name', 'Mr Sharma')
        ->set('form.visitor_type', 'PARENT')
        ->set('form.purpose', 'PARENT_MEETING')
        ->call('save')
        ->assertHasErrors(['form.class_id', 'form.section_id', 'form.student_id'])
        ->assertSee('A parent: pick the child’s class.')
        ->assertSee('A parent: pick the child.')
        // The child list: name, roll number, RTE.
        ->set('form.class_id', (string) $this->classV->id)
        ->set('form.section_id', (string) $this->sectionA->id)
        ->assertViewHas('students', fn ($s) => ($s[$student->id] ?? '') === 'Riya Sharma · Roll 7 · RTE')
        ->set('form.student_id', (string) $student->id)
        ->call('save')
        ->assertHasNoErrors();

    $parentVisit = Visitor::query()->with('visitorType')->firstOrFail();
    expect($parentVisit->visitorType?->code)->toBe('PARENT')
        ->and($parentVisit->student_id)->toBe($student->id);

    // The list shows the type and the child with the RTE badge.
    Livewire::test(VisitorBook::class)
        ->assertSee('Parent')
        ->assertSee('Child: Riya Sharma')
        ->assertSeeHtml('data-rte');

    // Picked as a parent, then changed to a guest: the three empty and hide.
    Livewire::test(VisitorBook::class)
        ->call('start')
        ->set('form.name', 'Guest Person')
        ->set('form.mobile', '9000000001')
        ->set('form.visitor_type', 'PARENT')
        ->set('form.class_id', (string) $this->classV->id)
        ->set('form.section_id', (string) $this->sectionA->id)
        ->set('form.student_id', (string) $student->id)
        ->set('form.visitor_type', 'GUEST')
        ->assertSet('form.class_id', '')
        ->assertSet('form.section_id', '')
        ->assertSet('form.student_id', '')
        ->assertViewHas('formIsParent', false)
        ->set('form.purpose', 'MEETING')
        ->call('save')
        ->assertHasNoErrors();

    expect(Visitor::query()->where('name', 'Guest Person')->value('student_id'))->toBeNull();

    // The server keeps no child for a non-parent, whatever the form sends.
    $vendor = $this->service->checkIn(($this->entry)([
        'visitor_type' => 'VENDOR', 'class_id' => $this->classV->id, 'section_id' => $this->sectionA->id, 'student_id' => $student->id,
    ]), $this->admin, VisitorService::VIA_DESK);
    expect($vendor->student_id)->toBeNull();

    // A child who is not in the class and section picked is refused.
    expect(fn () => $this->service->checkIn(($this->entry)([
        'visitor_type' => 'PARENT', 'class_id' => $this->classV->id, 'section_id' => $sectionB->id, 'student_id' => $student->id,
    ]), $this->admin, VisitorService::VIA_DESK))->toThrow(DomainRefusal::class, 'This child is not in the class and section picked.');

    // And the page asks for the visitor type.
    expect(fn () => $this->service->checkIn(($this->entry)(), $this->admin, VisitorService::VIA_DESK))
        ->toThrow(DomainRefusal::class, 'Pick who the visitor is.');
});

it('takes a photo, keeps it on the private disk and serves it only through its route', function () {
    Livewire::test(VisitorBook::class)
        ->call('start')
        ->set('form.name', 'Courier')
        ->set('form.visitor_type', 'VENDOR')
        ->set('form.purpose', 'DELIVERY')
        ->set('photo', UploadedFile::fake()->image('camera.jpg', 640, 480))
        ->call('save')
        ->assertHasNoErrors();

    $visitor = Visitor::query()->firstOrFail();

    expect($visitor->photo_path)->toStartWith('visitors/2026-10/')
        ->and($visitor->photo_disk)->toBe(config('uploads.disk', 'local'));
    Storage::disk($visitor->photo_disk)->assertExists($visitor->photo_path);

    $this->get($visitor->photoUrl())->assertOk();

    // Not a picture: refused as soon as it is picked.
    Livewire::test(VisitorBook::class)
        ->call('start')
        ->set('photo', UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))
        ->assertHasErrors(['photo']);
});

it('edits a visit - the out time written later - and removes it as a soft delete after asking', function () {
    $visitor = $this->service->checkIn(($this->entry)());

    Livewire::test(VisitorBook::class)
        ->call('edit', $visitor->id)
        ->assertSet('form.in_time', '10:30')
        // Written before visitor types: the page asks for one now.
        ->assertSet('form.visitor_type', '')
        ->set('form.visitor_type', 'GUEST')
        ->set('form.out_time', '10:15')
        ->call('save')
        ->assertHasErrors(['form.out_time'])
        ->set('form.out_time', '10:50')
        ->call('save')
        ->assertHasNoErrors();

    expect($visitor->fresh()->outLabel())->toBe('10:50');

    Livewire::test(VisitorBook::class)
        ->call('showTab', 'today')
        ->call('confirmRemove', $visitor->id)
        ->assertSee('Remove this visit?')
        ->assertSee('The record is kept, not erased.')
        ->call('remove')
        ->assertDispatched('toast', variant: 'success')
        ->assertDontSee('Ramesh Kumar');

    expect(Visitor::query()->count())->toBe(0)
        ->and(Visitor::withTrashed()->find($visitor->id)?->trashed())->toBeTrue();
});

it('offers Make an enquiry for a purpose that works as Admission, to those who may write enquiries', function () {
    $admission = $this->service->checkIn(($this->entry)(['name' => 'New Parent', 'purpose' => 'ADMISSION']));
    $this->service->checkIn(($this->entry)(['name' => 'Courier', 'purpose' => 'DELIVERY', 'mobile' => '9555555555']));

    $link = route('admissions.enquiries', ['visitor' => $admission->id]);

    Livewire::test(VisitorBook::class)
        ->call('showTab', 'today')
        ->assertSeeHtml('href="'.e($link).'"')
        ->assertSeeInOrder(['New Parent', 'Make an enquiry'])
        ->call('edit', $admission->id)
        ->assertSee('This visitor came about admission.');

    expect(substr_count(Livewire::test(VisitorBook::class)->call('showTab', 'today')->html(), 'admissions/enquiries?visitor='))
        ->toBeGreaterThanOrEqual(1);

    // Security keeps the gate, and has no enquiries: no link.
    $this->actingAs(($this->user)('security'));
    Livewire::test(VisitorBook::class)
        ->call('showTab', 'today')
        ->assertSee('New Parent')
        ->assertDontSee('Make an enquiry');
});

it('has a Show me how walk-through whose balloons point at things on the page', function () {
    $this->service->checkIn(($this->entry)());

    $page = Livewire::test(VisitorBook::class);
    $guide = $page->viewData('guide');

    expect(count($guide))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(10);
    $page->assertSee('Show me how')->assertSeeHtml('guide:visitor-book');

    foreach ($guide as $step) {
        expect($step['title'])->not->toBe('')->and($step['body'])->not->toBe('');
        preg_match('/\[data-guide="([^"]+)"\]/', $step['target'], $m);
        $page->assertSeeHtml('data-guide="'.$m[1].'"');
    }

    $page->call('start')->assertSeeHtml('guide:visitor-form');
    foreach ($page->viewData('formGuide') as $step) {
        preg_match('/\[data-guide="([^"]+)"\]/', $step['target'], $m);
        $page->assertSeeHtml('data-guide="'.$m[1].'"');
    }
});

// ------------------------------------------------------------ print (M23-31)

it('prints today’s register as an A4 PDF', function () {
    $this->service->checkIn(($this->entry)(['id_proof' => '123456789012']));

    $response = $this->get(route('frontdesk.visitors.print', ['pdf' => 1]))->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');

    $this->get(route('frontdesk.visitors.print', ['date' => '2026-10-01']))->assertOk();
    $this->get(route('frontdesk.visitors.print', ['date' => 'nonsense']))->assertOk();
});

it('renders the register with the visits of the day, the ID masked', function () {
    $this->service->checkIn(($this->entry)(['id_proof' => '123456789012']));
    $rows = $this->service->browse(VisitorService::TAB_ALL, '', '2026-10-11')->get();

    $html = view('pdf.visitor-register', [
        'school' => $this->school, 'letterhead' => [], 'day' => CarbonImmutable::parse('2026-10-11'),
        'rows' => $rows, 'purpose' => fn ($v) => 'Meeting', 'people' => 1,
    ])->render();

    expect($html)->toContain('Ramesh Kumar')->toContain('XXXX9012')->toContain('10:30')
        ->toContain('Not marked out')->not->toContain('123456789012');
});

// ------------------------------------------------------------ who may (M23-28 / Q6)

it('is refused, as a 403 on the page, the print and the photo, to somebody without the visitor book', function () {
    $visitor = $this->service->checkIn(($this->entry)());
    $this->actingAs(($this->user)('teacher'));

    $this->get(route('frontdesk.visitors'))->assertForbidden();
    $this->get(route('frontdesk.visitors.print'))->assertForbidden();
    $this->get(route('frontdesk.visitors.photo', $visitor->id))->assertForbidden();
    Livewire::test(VisitorBook::class)->assertForbidden();
});

it('lets security keep the gate - the visitor book, not complaints or enquiries - and not remove a visit', function () {
    $visitor = $this->service->checkIn(($this->entry)());
    $security = ($this->user)('security');
    $this->actingAs($security);

    $page = $this->get(route('frontdesk.visitors'))->assertOk();
    $page->assertSee(route('frontdesk.visitors'), false)
        ->assertDontSee(route('frontdesk.complaints'), false)
        ->assertDontSee(route('admissions.enquiries'), false);

    $this->get(route('frontdesk.complaints'))->assertForbidden();
    $this->get(route('admissions.enquiries'))->assertForbidden();

    Livewire::test(VisitorBook::class)
        ->call('start')->assertSet('showForm', true)
        ->call('markOut', $visitor->id)->assertDispatched('toast', variant: 'success')
        ->call('confirmRemove', $visitor->id)->assertSet('removingId', null)
        ->call('remove')->assertDispatched('toast', variant: 'error');

    expect(Visitor::query()->count())->toBe(1);
});

it('belongs to the front_desk licence module - switched off, the visitor book goes', function () {
    expect(LicenseModules::isOff('frontdesk.visitors', ['front_desk']))->toBeTrue()
        ->and(LicenseModules::isOff('frontdesk.visitors:add', ['front_desk']))->toBeTrue()
        ->and(LicenseModules::isOff('frontdesk.visitors', ['admissions', 'library']))->toBeFalse()
        ->and(LicenseModules::strip(['frontdesk.visitors', 'frontdesk.visitors:add', 'students.view'], ['front_desk']))->toBe(['students.view']);
});
