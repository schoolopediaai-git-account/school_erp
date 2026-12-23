<?php

use App\Models\AcademicSession;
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
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
| The gate app's visitor book (/api/v1/frontdesk/visitors - gate visitor,
| owner 2026-11-11): writing a visitor in with a photo (required), the
| parent rule (class, section and child only for a type that works as
| Parent), marking out once, who may, and another school's visit as a 404.
|
| The clock is pinned to Wednesday 11 November 2026, 10:00 IST.
*/

const GATE_ALL = ['frontdesk.visitors', 'frontdesk.visitors:add', 'frontdesk.visitors:edit'];

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-11 10:00:00'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-11 10:00:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->classV = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->sectionA = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->sectionB = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->classV->sections()->attach($this->sectionA->id, ['is_active' => true, 'school_id' => $this->school->id]);
    $this->classV->sections()->attach($this->sectionB->id, ['is_active' => true, 'school_id' => $this->school->id]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->guard = User::factory()->create(['name' => 'Gate Guard', 'role_id' => Role::query()->where('code', 'security')->value('id')]);

    $this->child = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Riya', 'last_name' => 'Sharma', 'is_rte' => true]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $this->child->id,
        'school_class_id' => $this->classV->id, 'section_id' => $this->sectionA->id, 'status' => 'ACTIVE', 'roll_no' => '7',
    ]);
    $this->teacher = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);

    $lookups = app(LookupCatalogue::class);
    $this->type = fn (string $code) => $lookups->id('visitor_type', $code);
    $this->purpose = fn (string $code) => $lookups->id('visit_purpose', $code);

    $this->entry = fn (array $over = []) => [
        'photo' => UploadedFile::fake()->image('face.jpg', 640, 480),
        'name' => 'Ramesh Kumar',
        'mobile' => '9876543210',
        'people_count' => 2,
        'visitor_type_id' => ($this->type)('GUEST'),
        'purpose_id' => ($this->purpose)('MEETING'),
        'meet_staff_id' => $this->teacher->id,
        'note' => 'To meet the principal about the annual day.',
        ...$over,
    ];
});

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('writes a visitor in from the gate with a photo, at the server’s time', function () {
    Sanctum::actingAs($this->guard, GATE_ALL);

    $response = $this->post('/api/v1/frontdesk/visitors', ($this->entry)([
        // A time sent by the app is ignored: the server's clock decides.
        'visited_on' => '2026-01-01', 'in_time' => '08:00',
    ]), ['Accept' => 'application/json'])->assertCreated();

    $response->assertJsonPath('message', 'Visitor is in.')
        ->assertJsonPath('data.name', 'Ramesh Kumar')
        ->assertJsonPath('data.people_count', 2)
        ->assertJsonPath('data.visitor_type.code', 'GUEST')
        ->assertJsonPath('data.visitor_type.is_parent', false)
        ->assertJsonPath('data.purpose.code', 'MEETING')
        ->assertJsonPath('data.meet_staff.name', 'Asha Rao')
        ->assertJsonPath('data.student', null)
        ->assertJsonPath('data.visited_on', '2026-11-11')
        ->assertJsonPath('data.in_at', '2026-11-11T10:00:00+05:30')
        ->assertJsonPath('data.out_at', null)
        ->assertJsonPath('data.inside', true)
        ->assertJsonPath('data.minutes_inside', 0)
        ->assertJsonPath('data.created_by.name', 'Gate Guard');

    $visitor = Visitor::query()->firstOrFail();
    expect($visitor->photo_path)->toEndWith('.webp')
        ->and($response->json('data.photo_url'))->toContain('/api/v1/frontdesk/visitors/'.$visitor->id.'/photo');

    // The photo, with the bearer token only.
    $this->get($response->json('data.photo_url'))->assertOk();
});

it('refuses a gate entry without a photo, a staff member or a note', function () {
    Sanctum::actingAs($this->guard, GATE_ALL);

    $entry = ($this->entry)();
    unset($entry['photo']);

    $this->postJson('/api/v1/frontdesk/visitors', [...$entry, 'meet_staff_id' => null, 'note' => ''])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.photo.0', 'Take the visitor’s photo.')
        ->assertJsonPath('errors.meet_staff_id.0', 'Pick the staff member they came to meet.')
        ->assertJsonPath('errors.note.0', 'Write why they came to meet.');

    // Not a picture.
    $this->post('/api/v1/frontdesk/visitors', ($this->entry)(['photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['photo']]);

    // A visitor type id from another list is no visitor type.
    $this->post('/api/v1/frontdesk/visitors', ($this->entry)(['visitor_type_id' => ($this->purpose)('MEETING')]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['visitor_type_id']]);

    expect(Visitor::query()->count())->toBe(0);
});

it('asks a parent for class, section and child - and keeps none for anybody else', function () {
    Sanctum::actingAs($this->guard, GATE_ALL);

    $this->post('/api/v1/frontdesk/visitors', ($this->entry)(['visitor_type_id' => ($this->type)('PARENT')]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.class_id.0', 'A parent: pick the child’s class.')
        ->assertJsonPath('errors.section_id.0', 'A parent: pick the child’s section.')
        ->assertJsonPath('errors.student_id.0', 'A parent: pick the child.');

    // A child of another section is refused.
    $this->post('/api/v1/frontdesk/visitors', ($this->entry)([
        'visitor_type_id' => ($this->type)('PARENT'),
        'class_id' => $this->classV->id, 'section_id' => $this->sectionB->id, 'student_id' => $this->child->id,
    ]), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'domain_refusal')
        ->assertJsonPath('errors.student_id.0', 'This child is not in the class and section picked.');

    $this->post('/api/v1/frontdesk/visitors', ($this->entry)([
        'visitor_type_id' => ($this->type)('PARENT'),
        'class_id' => $this->classV->id, 'section_id' => $this->sectionA->id, 'student_id' => $this->child->id,
    ]), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.visitor_type.is_parent', true)
        ->assertJsonPath('data.student.name', 'Riya Sharma')
        ->assertJsonPath('data.student.roll_no', '7')
        ->assertJsonPath('data.student.class', 'Class V')
        ->assertJsonPath('data.student.section', 'A')
        ->assertJsonPath('data.student.is_rte', true);

    // A vendor brings no child, whatever the app sends.
    $this->post('/api/v1/frontdesk/visitors', ($this->entry)([
        'name' => 'Courier', 'visitor_type_id' => ($this->type)('VENDOR'),
        'class_id' => $this->classV->id, 'section_id' => $this->sectionA->id, 'student_id' => $this->child->id,
    ]), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.student', null);

    expect(Visitor::query()->where('name', 'Courier')->value('student_id'))->toBeNull();
});

it('marks a visitor out once - the second press is told when they left', function () {
    Sanctum::actingAs($this->guard, GATE_ALL);
    $id = $this->post('/api/v1/frontdesk/visitors', ($this->entry)(), ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    Carbon::setTestNow(Carbon::parse('2026-11-11 16:35:00'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-11 16:35:00'));

    $this->postJson("/api/v1/frontdesk/visitors/{$id}/out")
        ->assertOk()
        ->assertJsonPath('message', 'Marked out at 4:35 pm.')
        ->assertJsonPath('data.inside', false)
        ->assertJsonPath('data.out_at', '2026-11-11T16:35:00+05:30')
        ->assertJsonPath('data.minutes_inside', 395);

    $this->postJson("/api/v1/frontdesk/visitors/{$id}/out")
        ->assertStatus(422)
        ->assertJsonPath('code', 'domain_refusal')
        ->assertJsonPath('message', 'Already marked out at 4:35 pm.');
});

it('lists who is inside and today, with counts, and reads the form’s lists', function () {
    Sanctum::actingAs($this->guard, GATE_ALL);
    $this->post('/api/v1/frontdesk/visitors', ($this->entry)(), ['Accept' => 'application/json'])->assertCreated();
    $left = $this->post('/api/v1/frontdesk/visitors', ($this->entry)(['name' => 'Left Early', 'mobile' => '9111111111']), ['Accept' => 'application/json'])->json('data.id');
    $this->postJson("/api/v1/frontdesk/visitors/{$left}/out")->assertOk();

    $this->getJson('/api/v1/frontdesk/visitors')
        ->assertOk()
        ->assertJsonPath('counts', ['inside' => 1, 'today' => 2])
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Ramesh Kumar')
        ->assertJsonStructure(['meta', 'links']);

    $this->getJson('/api/v1/frontdesk/visitors?tab=today&q=left')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Left Early');

    $options = $this->getJson('/api/v1/frontdesk/visitors/form-options')->assertOk()->json();
    expect(collect($options['visitor_types'])->firstWhere('code', 'PARENT'))->toMatchArray(['label' => 'Parent', 'is_parent' => true])
        ->and(collect($options['visitor_types'])->firstWhere('code', 'GUEST')['is_parent'])->toBeFalse()
        ->and(collect($options['purposes'])->pluck('code'))->toContain('MEETING')
        ->and(collect($options['staff'])->firstWhere('id', $this->teacher->id)['name'])->toBe('Asha Rao')
        ->and($options['classes'])->toBe([['id' => $this->classV->id, 'name' => 'Class V']]);

    $this->getJson('/api/v1/frontdesk/visitors/sections?class_id='.$this->classV->id)
        ->assertOk()->assertJsonCount(2, 'data');

    $this->getJson('/api/v1/frontdesk/visitors/students?class_id='.$this->classV->id.'&section_id='.$this->sectionA->id)
        ->assertOk()
        ->assertJsonPath('data.0', ['id' => $this->child->id, 'name' => 'Riya Sharma', 'roll_no' => '7', 'class' => 'Class V', 'section' => 'A', 'is_rte' => true]);
    $this->getJson('/api/v1/frontdesk/visitors/students?class_id='.$this->classV->id.'&section_id='.$this->sectionB->id)
        ->assertOk()->assertJsonCount(0, 'data');

    $this->getJson('/api/v1/frontdesk/visitors/returning?mobile=9876543210')
        ->assertOk()
        ->assertJsonPath('data.name', 'Ramesh Kumar')
        ->assertJsonPath('data.visitor_type_id', ($this->type)('GUEST'))
        ->assertJsonPath('data.purpose_id', ($this->purpose)('MEETING'))
        ->assertJsonPath('data.last_visit_on', '2026-11-11');
    $this->getJson('/api/v1/frontdesk/visitors/returning?mobile=9000000000')->assertOk()->assertJsonPath('data', null);
});

it('needs the visitor book to read, its Add to write in and its Edit to mark out', function () {
    Sanctum::actingAs($this->guard, GATE_ALL);
    $id = $this->post('/api/v1/frontdesk/visitors', ($this->entry)(), ['Accept' => 'application/json'])->json('data.id');

    Sanctum::actingAs($this->guard, ['frontdesk.visitors']);
    $this->getJson('/api/v1/frontdesk/visitors')->assertOk();
    $this->post('/api/v1/frontdesk/visitors', ($this->entry)(), ['Accept' => 'application/json'])->assertForbidden();
    $this->postJson("/api/v1/frontdesk/visitors/{$id}/out")->assertForbidden();

    Sanctum::actingAs($this->guard, ['students.view']);
    $this->getJson('/api/v1/frontdesk/visitors')->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson('/api/v1/frontdesk/visitors/form-options')->assertForbidden();
    $this->getJson("/api/v1/frontdesk/visitors/{$id}/photo")->assertForbidden();

    $this->getJson('/api/v1/frontdesk/visitors')->assertForbidden();
    expect(Visitor::query()->count())->toBe(1)->and(Visitor::query()->value('out_at'))->toBeNull();
});

it('answers 404 for another school’s visit', function () {
    Sanctum::actingAs($this->guard, GATE_ALL);

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $theirs = Visitor::query()->create([
        'school_id' => $other->id, 'name' => 'Theirs', 'people_count' => 1,
        'purpose_id' => ($this->purpose)('MEETING'), 'photo_disk' => 'local', 'photo_path' => 'visitors/x.webp',
        'visited_on' => '2026-11-11', 'in_at' => '2026-11-11 09:00:00',
    ]);

    $this->postJson("/api/v1/frontdesk/visitors/{$theirs->id}/out")->assertNotFound();
    $this->getJson("/api/v1/frontdesk/visitors/{$theirs->id}/photo")->assertNotFound();
    $this->getJson('/api/v1/frontdesk/visitors?tab=today')->assertOk()->assertJsonCount(0, 'data');

    expect($theirs->fresh()->out_at)->toBeNull();
});

it('uses the same service as the page - a gate visitor is in the visitor book', function () {
    Sanctum::actingAs($this->guard, GATE_ALL);
    $this->post('/api/v1/frontdesk/visitors', ($this->entry)(), ['Accept' => 'application/json'])->assertCreated();

    expect(app(VisitorService::class)->counts())->toBe(['inside' => 1, 'today' => 1, 'all' => 1]);
});

it('lists the today tab for a date range, and refuses dates after today or the wrong way round', function () {
    Sanctum::actingAs($this->guard, GATE_ALL);
    $id = $this->post('/api/v1/frontdesk/visitors', ($this->entry)(), ['Accept' => 'application/json'])->json('data.id');
    // The same visit, moved to last week.
    Visitor::query()->whereKey($id)->update(['visited_on' => '2026-11-05', 'in_at' => '2026-11-05 04:30:00', 'out_at' => '2026-11-05 05:00:00']);

    $this->getJson('/api/v1/frontdesk/visitors?tab=today')
        ->assertOk()->assertJsonCount(0, 'data')
        ->assertJsonPath('range', ['from' => '2026-11-11', 'to' => '2026-11-11', 'is_today' => true, 'count' => 0]);

    $this->getJson('/api/v1/frontdesk/visitors?tab=today&from=2026-11-01&to=2026-11-11')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.visited_on', '2026-11-05')
        ->assertJsonPath('range', ['from' => '2026-11-01', 'to' => '2026-11-11', 'is_today' => false, 'count' => 1]);

    $this->getJson('/api/v1/frontdesk/visitors?tab=today&from=2026-11-06&to=2026-11-10')->assertOk()->assertJsonCount(0, 'data');

    $this->getJson('/api/v1/frontdesk/visitors?tab=today&from=2026-11-12')->assertUnprocessable()->assertJsonValidationErrors('from');
    $this->getJson('/api/v1/frontdesk/visitors?tab=today&from=2026-11-10&to=2026-11-05')->assertUnprocessable()->assertJsonValidationErrors('to');
    $this->getJson('/api/v1/frontdesk/visitors?tab=today&from=2025-01-01&to=2026-11-11')->assertUnprocessable()->assertJsonValidationErrors('from');
});

it('keeps each visit with its school, session, gatekeeper and time - and a parent’s child is always this session’s', function () {
    // The gatekeeper has last year open: the child list and the session
    // written stay the school's current ones.
    $lastYear = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $oldChild = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Old', 'last_name' => 'Boy']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $lastYear->id, 'student_id' => $oldChild->id,
        'school_class_id' => $this->classV->id, 'section_id' => $this->sectionA->id, 'status' => 'ACTIVE', 'roll_no' => '3',
    ]);
    $this->guard->forceFill(['academic_session_id' => $lastYear->id])->save();
    app(SchoolContext::class)->forget();
    Sanctum::actingAs($this->guard, GATE_ALL);

    $this->getJson('/api/v1/frontdesk/visitors/students?class_id='.$this->classV->id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Riya Sharma');

    // Last year's child is refused; this year's is kept.
    $this->post('/api/v1/frontdesk/visitors', ($this->entry)([
        'visitor_type_id' => ($this->type)('PARENT'), 'class_id' => $this->classV->id,
        'section_id' => $this->sectionA->id, 'student_id' => $oldChild->id,
    ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('student_id');

    $this->post('/api/v1/frontdesk/visitors', ($this->entry)([
        'visitor_type_id' => ($this->type)('PARENT'), 'class_id' => $this->classV->id,
        'section_id' => $this->sectionA->id, 'student_id' => $this->child->id,
    ]), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.academic_session', ['id' => $this->session->id, 'name' => '2026-27'])
        ->assertJsonPath('data.created_by', ['id' => $this->guard->id, 'name' => 'Gate Guard']);

    $row = Visitor::query()->firstOrFail();
    expect($row->school_id)->toBe($this->school->id)
        ->and($row->academic_session_id)->toBe($this->session->id)
        ->and($row->created_by)->toBe($this->guard->id)
        ->and($row->getRawOriginal('in_at'))->toStartWith('2026-11-11 10:00')
        ->and($row->created_at)->not->toBeNull();
});
