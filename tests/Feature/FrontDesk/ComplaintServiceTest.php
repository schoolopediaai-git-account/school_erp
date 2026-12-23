<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Dashboard;
use App\Models\AcademicSession;
use App\Models\Concerns\BelongsToSchool;
use App\Models\FrontDesk\Complaint;
use App\Models\FrontDesk\ComplaintFile;
use App\Models\FrontDesk\ComplaintUpdate;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\ComplaintAssigned;
use App\Services\ComplaintService;
use App\Services\StudentService;
use App\Support\Access\ComplaintScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Complaints (M23-32, M23-33, M23-35): the rules of a complaint and who sees
| it. ComplaintService and ComplaintScope, below the screen.
|
| Saturday 10 October 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 10:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $person = function (string $role, string $first, string $last, string $mobile) {
        $roleRow = Role::firstOrCreate(['code' => $role], ['name' => ucfirst($role)]);
        $user = User::factory()->create(['name' => "{$first} {$last}", 'role_id' => $roleRow->id]);
        $staff = Staff::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => $last, 'mobile' => $mobile,
            'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $roleRow->id, 'user_id' => $user->id,
        ]);

        return [$user, $staff];
    };

    [$this->desk, $this->deskStaff] = $person('receptionist', 'Rina', 'Pal', '9000000001');
    [$this->teacher, $this->teacherStaff] = $person('teacher', 'Asha', 'Rao', '9000000002');
    [$this->other, $this->otherStaff] = $person('teacher', 'Bina', 'Roy', '9000000003');
    [$this->head, $this->headStaff] = $person('principal', 'Meera', 'Sen', '9000000004');
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $this->service = app(ComplaintService::class);

    $this->write = fn (array $more = [], ?User $by = null) => $this->service->save($by ?? $this->desk, array_merge([
        'complainant_type' => 'OTHER',
        'complainant_name' => 'Ramesh Kumar',
        'mobile' => '9876543210',
        'type' => 'TRANSPORT',
        'source' => 'PHONE',
        'description' => 'The bus came 40 minutes late.',
    ], $more));
});

// ------------------------------------------------------------- writing

it('writes a complaint as Open with a first line of history', function () {
    $c = ($this->write)();

    expect($c->status)->toBe(Complaint::OPEN)
        ->and($c->complained_on->toDateString())->toBe('2026-10-10')
        ->and($c->type_id)->toBe(app(LookupCatalogue::class)->id('complaint_type', 'TRANSPORT'))
        ->and($c->updates()->count())->toBe(1)
        ->and($c->updates()->first()->status_to)->toBe(Complaint::OPEN);
});

it('needs a name, a type and the complaint itself', function (array $bad, string $field) {
    expect(fn () => ($this->write)($bad))->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe($field));
})->with([
    'no name' => [['complainant_name' => ''], 'complainant_name'],
    'no type' => [['type' => ''], 'type'],
    'unknown type' => [['type' => 'NOPE'], 'type'],
    'no words' => [['description' => '  '], 'description'],
    'short mobile' => [['mobile' => '98765'], 'mobile'],
    'future date' => [['complained_on' => '2026-10-11'], 'complained_on'],
    'unknown kind' => [['complainant_type' => 'ALIEN'], 'complainant_type'],
]);

it('fills the name and mobile from a picked staff member and a student’s family', function () {
    $c = ($this->write)(['complainant_type' => 'STAFF', 'complainant_id' => $this->otherStaff->id, 'complainant_name' => '', 'mobile' => '']);
    expect($c->complainant_name)->toBe('Bina Roy')->and($c->complainant_staff_id)->toBe($this->otherStaff->id);

    $student = app(StudentService::class)->admit([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2014-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $this->admin->id);

    expect($this->service->complainant('STUDENT', $student->id))->toBe(['name' => 'Tushar Das', 'mobile' => '9804349062'])
        ->and($this->service->studentOptions($this->six->id, $this->a->id))->toHaveKey($student->id);

    $father = $student->fresh()->father;
    expect($this->service->searchParents('Subodh'))->toHaveCount(1)
        ->and($this->service->complainant('PARENT', $father->id)['mobile'])->toBe('9804349062');

    expect(fn () => ($this->write)(['complainant_type' => 'PARENT', 'complainant_id' => 999999]))
        ->toThrow(DomainRefusal::class, 'Find and pick the parent.');
});

it('keeps a photo with the complaint and refuses a file that is not one', function () {
    $c = ($this->write)([], null);
    $withFile = $this->service->save($this->desk, [
        'complainant_type' => 'OTHER', 'complainant_name' => 'Ramesh', 'type' => 'PROPERTY', 'description' => 'Broken window.',
    ], UploadedFile::fake()->image('window.jpg'));

    expect($withFile->files)->toHaveCount(1)
        ->and(Storage::disk(config('uploads.disk', 'local'))->exists($withFile->files->first()->attachment_path))->toBeTrue();

    expect(fn () => $this->service->save($this->desk, [
        'complainant_type' => 'OTHER', 'complainant_name' => 'Ramesh', 'type' => 'PROPERTY', 'description' => 'x',
    ], UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload')))->toThrow(DomainRefusal::class);

    expect(ComplaintFile::count())->toBe(1)->and($c->files)->toHaveCount(0);
});

// ------------------------------------------------------------- status

it('will not mark a complaint solved without what was done', function () {
    $c = ($this->write)();

    expect(fn () => $this->service->update($this->head, $c, ['status' => 'RESOLVED', 'resolution' => '']))
        ->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('resolution'));

    expect($c->fresh()->status)->toBe(Complaint::OPEN);

    $done = $this->service->update($this->head, $c, ['status' => 'RESOLVED', 'resolution' => 'Spoke to the driver; new timing from Monday.']);

    expect($done->status)->toBe(Complaint::RESOLVED)
        ->and($done->resolution)->toBe('Spoke to the driver; new timing from Monday.')
        ->and($done->closed_at)->not->toBeNull()
        ->and($done->updates()->first()->status_from)->toBe(Complaint::OPEN)
        ->and($done->updates()->first()->status_to)->toBe(Complaint::RESOLVED);
});

it('will not close a complaint without a reason, and opening again clears it', function () {
    $c = ($this->write)();

    expect(fn () => $this->service->update($this->head, $c, ['status' => 'CLOSED']))
        ->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('note'));

    $closed = $this->service->update($this->head, $c, ['status' => 'CLOSED', 'note' => 'Parent did not come back.']);
    expect($closed->status)->toBe(Complaint::CLOSED)->and($closed->closed_at)->not->toBeNull();

    $again = $this->service->update($this->head, $closed, ['status' => 'OPEN', 'note' => 'Parent came again.']);
    expect($again->status)->toBe(Complaint::OPEN)->and($again->closed_at)->toBeNull()->and($again->resolution)->toBeNull();
});

it('lets the desk move it to being worked on, but not solve or close it', function () {
    $c = ($this->write)();

    $working = $this->service->update($this->desk, $c, ['status' => 'IN_PROGRESS']);
    expect($working->status)->toBe(Complaint::IN_PROGRESS);

    expect(fn () => $this->service->update($this->desk, $working, ['status' => 'RESOLVED', 'resolution' => 'Done']))
        ->toThrow(DomainRefusal::class, 'Only the person it is given to');
    expect(fn () => $this->service->update($this->desk, $working, ['status' => 'CLOSED', 'note' => 'x']))
        ->toThrow(DomainRefusal::class);
});

it('lets the person it is given to solve it even without the resolve ability', function () {
    $c = ($this->write)(['assigned_staff_id' => $this->teacherStaff->id]);

    $done = $this->service->update($this->teacher, $c, ['status' => 'RESOLVED', 'resolution' => 'Talked to the class.']);

    expect($done->status)->toBe(Complaint::RESOLVED);
});

it('needs a note when the status does not move', function () {
    $c = ($this->write)();

    expect(fn () => $this->service->update($this->desk, $c, ['note' => '']))
        ->toThrow(fn (DomainRefusal $e) => expect($e->field)->toBe('note'));

    $this->service->update($this->desk, $c, ['note' => 'Called the transport office.']);
    expect($c->updates()->count())->toBe(2);
});

it('refuses a change made on a status somebody else has already moved', function () {
    $c = ($this->write)();
    $this->service->update($this->head, $c, ['status' => 'IN_PROGRESS']);

    expect(fn () => $this->service->update($this->head, $c, ['status' => 'CLOSED', 'note' => 'x', 'seen_status' => 'OPEN']))
        ->toThrow(DomainRefusal::class, 'Somebody else changed this complaint');
});

it('never changes or deletes a line of history', function () {
    $c = ($this->write)();
    $line = $c->updates()->first();

    expect(fn () => $line->update(['note' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $line->delete())->toThrow(LogicException::class)
        ->and(ComplaintUpdate::find($line->id)->note)->toBe('Complaint written.');
});

it('removes a complaint as a soft delete, and only with the delete action', function () {
    $c = ($this->write)();

    expect(fn () => $this->service->delete($this->desk, $c))->toThrow(DomainRefusal::class);

    $this->service->delete($this->head, $c);

    expect(Complaint::find($c->id))->toBeNull()
        ->and(Complaint::withTrashed()->find($c->id))->not->toBeNull()
        ->and(ComplaintUpdate::where('complaint_id', $c->id)->count())->toBe(1);
});

// ------------------------------------------------------------ assigning

it('tells the person a complaint is given to, once, in the bell', function () {
    Notification::fake();

    $c = ($this->write)(['assigned_staff_id' => $this->teacherStaff->id]);

    Notification::assertSentTo($this->teacher, ComplaintAssigned::class, function (ComplaintAssigned $n) use ($c) {
        $data = $n->toDatabase($this->teacher);

        return $data['complaint_id'] === $c->id
            && str_contains($data['url'], '/front-desk/complaints/given-to-me')
            && str_contains($data['title'], 'Rina Pal');
    });

    // Saving again without changing who it is given to tells nobody again.
    $this->service->save($this->desk, [
        'complainant_type' => 'OTHER', 'complainant_name' => 'Ramesh Kumar', 'type' => 'TRANSPORT',
        'description' => 'The bus came 40 minutes late, again.', 'assigned_staff_id' => $this->teacherStaff->id,
    ], null, $c);

    Notification::assertSentToTimes($this->teacher, ComplaintAssigned::class, 1);

    $this->service->assign($this->desk, $c->fresh(), $this->otherStaff->id);
    Notification::assertSentToTimes($this->other, ComplaintAssigned::class, 1);

    expect($c->fresh()->assigned_staff_id)->toBe($this->otherStaff->id)
        ->and($c->updates()->whereNotNull('assigned_staff_id')->count())->toBe(2);

    expect(fn () => $this->service->assign($this->desk, $c->fresh(), $this->otherStaff->id))->toThrow(DomainRefusal::class);
    expect(fn () => $this->service->assign($this->teacher, $c->fresh(), $this->teacherStaff->id))->toThrow(DomainRefusal::class);
});

it('stores the bell notification for the desk with a link to the desk page', function () {
    $c = ($this->write)(['assigned_staff_id' => $this->deskStaff->id], $this->head);

    $note = $this->desk->notifications()->first();

    expect($note)->not->toBeNull()
        ->and($note->data['kind'])->toBe('complaint.assigned')
        ->and($note->data['url'])->toContain('/front-desk/complaints?complaint='.$c->id);
});

it('pushes a complaint to the phone of the person it is given to, and shows it on their dashboard', function () {
    $c = ($this->write)(['assigned_staff_id' => $this->teacherStaff->id]);

    $push = (new ComplaintAssigned($c, 'Rina Pal', 'Transport'))->toFcm($this->teacher);

    expect($push['type'])->toBe('complaint.assigned')
        ->and($push['id'])->toBe((string) $c->id)
        ->and($push['route'])->toBe('/assigned')
        ->and($push['extra'])->toBe(['tab' => 'complaints'])
        ->and($push['body'])->toContain('Rina Pal')->toContain('Transport')
        // Never what the complaint says, nor who made it, on a lock screen.
        ->and($push['body'])->not->toContain('bus')->not->toContain('Ramesh');

    $this->actingAs($this->teacher);
    Livewire::test(Dashboard::class)
        ->assertSee('Complaints given to you')
        ->assertSee('1 still open')
        ->assertSee(route('frontdesk.complaints.mine'), false);

    // Solved: gone from the dashboard.
    $c->forceFill(['status' => 'RESOLVED'])->saveQuietly();
    Livewire::test(Dashboard::class)->assertDontSee('Complaints given to you');
});

// --------------------------------------------------------------- scope

it('shows a teacher only the complaints given to them', function () {
    $mine = ($this->write)(['assigned_staff_id' => $this->teacherStaff->id, 'complainant_name' => 'Mine']);
    $theirs = ($this->write)(['assigned_staff_id' => $this->otherStaff->id, 'complainant_name' => 'Theirs']);
    $nobody = ($this->write)(['complainant_name' => 'Nobody']);

    $scope = app(ComplaintScope::class);

    expect($this->service->query($this->teacher)->pluck('id')->all())->toBe([$mine->id])
        ->and($this->service->find($this->teacher, $theirs->id))->toBeNull()
        ->and($this->service->find($this->teacher, $nobody->id))->toBeNull()
        ->and($scope->mayOpen($this->teacher))->toBeTrue()
        ->and($this->service->query($this->desk)->count())->toBe(3)
        ->and($this->service->counts($this->teacher))->toBe(['OPEN' => 1, 'IN_PROGRESS' => 0, 'RESOLVED' => 0, 'CLOSED' => 0]);

    // A teacher given nothing cannot open the page at all.
    $theirs->forceFill(['assigned_staff_id' => null])->saveQuietly();
    expect($scope->mayOpen($this->other))->toBeFalse();

    // Nor write on, or solve, somebody else's.
    expect(fn () => $this->service->update($this->other, $mine, ['note' => 'peek']))->toThrow(DomainRefusal::class);
});

it('keeps complaints to their own school', function () {
    $c = ($this->write)();

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $context = app(SchoolContext::class);
    (fn () => $this->school = $other)->call($context);

    expect(Complaint::query()->count())->toBe(0)
        ->and(Complaint::query()->find($c->id))->toBeNull()
        ->and(ComplaintUpdate::query()->count())->toBe(0)
        ->and(class_uses_recursive(ComplaintFile::class))->toHaveKey(BelongsToSchool::class);
});

it('filters by type, given to, dates and words', function () {
    ($this->write)(['complainant_name' => 'Ramesh', 'type' => 'TRANSPORT', 'complained_on' => '2026-10-01']);
    ($this->write)(['complainant_name' => 'Suresh', 'type' => 'CANTEEN', 'description' => 'Cold food', 'assigned_staff_id' => $this->teacherStaff->id]);

    $q = fn (array $f) => $this->service->query($this->desk, $f)->pluck('complainant_name')->all();

    expect($q(['type' => 'CANTEEN']))->toBe(['Suresh'])
        ->and($q(['assigned' => 'none']))->toBe(['Ramesh'])
        ->and($q(['assigned' => (string) $this->teacherStaff->id]))->toBe(['Suresh'])
        ->and($q(['from' => '2026-10-05']))->toBe(['Suresh'])
        ->and($q(['to' => '2026-10-05']))->toBe(['Ramesh'])
        ->and($q(['search' => 'cold']))->toBe(['Suresh'])
        ->and($q(['search' => '98765']))->toHaveCount(2);
});

it('counts the days a complaint has been open, red from seven', function () {
    $c = ($this->write)(['complained_on' => '2026-10-03']);

    expect($c->daysOpen())->toBe(7)->and($c->isLate())->toBeTrue();

    $fresh = ($this->write)(['complained_on' => '2026-10-05']);
    expect($fresh->daysOpen())->toBe(5)->and($fresh->isLate())->toBeFalse();

    $solved = $this->service->update($this->head, $c, ['status' => 'RESOLVED', 'resolution' => 'Fixed']);
    expect($solved->daysOpen())->toBeNull();
});
