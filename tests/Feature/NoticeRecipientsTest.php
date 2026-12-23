<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Communication\Notices;
use App\Livewire\NotificationCenter;
use App\Models\AcademicSession;
use App\Models\Notice;
use App\Models\NoticeRecipient;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Notifications\NoticePublished;
use App\Services\NoticeService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| A notice addressed to chosen people (owner, 2026-09-26): one or many roles,
| members of staff and students, in any mix. A student's notice is read by
| that student's parents; a parent reads nothing else on the board.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    foreach ([$this->six, $this->eight] as $class) {
        $class->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
        $class->sections()->attach($this->b->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->notices = app(NoticeService::class);

    $role = fn (string $code) => Role::where('code', $code)->firstOrFail();

    $this->principal = User::factory()->create(['name' => 'The Principal', 'role_id' => $role('principal')->id]);

    $member = function (string $first, string $roleCode, bool $teaching, string $code) use ($role) {
        $user = User::factory()->create(['name' => $first, 'role_id' => $role($roleCode)->id]);
        $staff = Staff::factory()->create([
            'school_id' => $this->school->id, 'user_id' => $user->id, 'first_name' => $first, 'last_name' => 'Rao',
            'employee_code' => $code, 'status' => 'ACTIVE', 'is_teaching' => $teaching, 'role_id' => $role($roleCode)->id,
        ]);

        return [$user->fresh(), $staff];
    };

    [$this->teacher, $this->teacherStaff] = $member('Asha', 'teacher', true, 'EMP-001');
    [$this->otherTeacher, $this->otherTeacherStaff] = $member('Bina', 'teacher', true, 'EMP-002');
    [$this->accountant, $this->accountantStaff] = $member('Chitra', 'accountant', false, 'EMP-003');
    [$this->clerk, $this->clerkStaff] = $member('Deepa', 'clerk', false, 'EMP-004');

    $admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $child = fn (SchoolClass $class, Section $section, array $overrides = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $class->id, 'section_id' => $section->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_email' => 'subodh@example.com',
        'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $admin->id);

    // Two brothers (Das), and a child of another family (Sen) in the younger
    // brother's class.
    $this->tushar = $child($this->six, $this->a);
    $this->tamal = $child($this->eight, $this->b, ['first_name' => 'Tamal', 'sibling_ids' => [$this->tushar->id]]);
    $this->ravi = $child($this->six, $this->a, ['first_name' => 'Ravi', 'last_name' => 'Sen', 'father_name' => 'Amit Sen', 'father_mobile' => '9830000000',
        'father_email' => 'amit@example.com', 'mother_name' => 'Rita Sen', 'emergency_name' => 'Amit Sen', 'emergency_mobile' => '9830000000']);

    $parentRole = $role('parent');
    $this->dasParent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => $parentRole->id]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->dasParent->id]);
    $this->dasMother = User::factory()->create(['name' => 'Ranu Das', 'role_id' => $parentRole->id]);
    $this->tushar->fresh()->family->mother->update(['user_id' => $this->dasMother->id]);
    $this->senParent = User::factory()->create(['name' => 'Amit Sen', 'role_id' => $parentRole->id]);
    $this->ravi->fresh()->family->father->update(['user_id' => $this->senParent->id]);

    $this->teacherRole = $role('teacher');
    $this->accountantRole = $role('accountant');
    $this->parentRole = $parentRole;
});

/** Save and publish a notice as the principal. */
function noticeFor(array $overrides = []): Notice
{
    $service = app(NoticeService::class);

    return $service->publish($service->save(array_merge([
        'title' => 'A notice for some',
        'audience' => Notice::CUSTOM,
        'publish_on' => '2026-09-09',
    ], $overrides), null, test()->principal->id), test()->principal->id);
}

/** @return list<int> ids of the notices this person sees on the board */
function noticeBoardOf(User $user): array
{
    app(TeachingScope::class)->forget();

    return app(NoticeService::class)->forUser($user->fresh(), null)->pluck('id')->all();
}

// -------------------------------------------------------------- saving

it('saves a notice for roles, for staff, for students, and for a mix', function () {
    $roles = $this->notices->save(['title' => 'R', 'audience' => 'CUSTOM', 'recipients' => ['roles' => [$this->teacherRole->id]]]);
    $staff = $this->notices->save(['title' => 'S', 'audience' => 'CUSTOM', 'recipients' => ['staff' => [$this->clerkStaff->id, $this->accountantStaff->id]]]);
    $students = $this->notices->save(['title' => 'T', 'audience' => 'CUSTOM', 'recipients' => ['students' => [$this->tushar->id]]]);
    $mixed = $this->notices->save(['title' => 'M', 'audience' => 'CUSTOM', 'recipients' => [
        'roles' => [$this->teacherRole->id, (string) $this->teacherRole->id], // a repeat is kept once
        'staff' => [$this->clerkStaff->id],
        'students' => [$this->tushar->id, $this->ravi->id],
    ]]);

    $rows = fn (Notice $n) => NoticeRecipient::query()->where('notice_id', $n->id)->orderBy('recipient_type')->orderBy('id')
        ->get()->map(fn ($r) => $r->recipient_type.':'.$r->recipientId())->all();

    expect($roles->audience)->toBe('CUSTOM')
        ->and($rows($roles))->toBe(['ROLE:'.$this->teacherRole->id])
        ->and($rows($staff))->toHaveCount(2)
        ->and($rows($students))->toBe(['STUDENT:'.$this->tushar->id])
        ->and($rows($mixed))->toHaveCount(4)
        ->and(NoticeRecipient::query()->where('notice_id', $mixed->id)->value('school_id'))->toBe($this->school->id);
});

it('refuses a chosen-people notice with nobody chosen', function () {
    expect(fn () => $this->notices->save(['title' => 'Nobody', 'audience' => 'CUSTOM', 'recipients' => ['roles' => [], 'staff' => [], 'students' => []]]))
        ->toThrow(DomainRefusal::class, 'Choose at least one class, role, member of staff or student.');

    try {
        $this->notices->save(['title' => 'Nobody', 'audience' => 'CUSTOM']);
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('recipients');
    }

    expect(Notice::query()->count())->toBe(0);
});

it('refuses a reader who is not in the school, or super admin, and writes nothing', function () {
    $superAdmin = Role::where('code', 'super_admin')->value('id');
    $gone = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE']);
    $gone->delete();

    foreach ([['roles' => [$superAdmin]], ['staff' => [$gone->id]], ['students' => [999999]], ['roles' => [999999]]] as $recipients) {
        expect(fn () => $this->notices->save(['title' => 'X', 'audience' => 'CUSTOM', 'recipients' => $recipients]))
            ->toThrow(DomainRefusal::class);
    }

    expect(Notice::query()->count())->toBe(0)->and(NoticeRecipient::query()->count())->toBe(0);
});

it('replaces the readers on edit, and clears them when the notice goes back to a group', function () {
    $notice = $this->notices->save(['title' => 'E', 'audience' => 'CUSTOM', 'recipients' => ['roles' => [$this->teacherRole->id], 'students' => [$this->tushar->id]]]);

    $notice = $this->notices->save(['title' => 'E', 'audience' => 'CUSTOM', 'recipients' => ['staff' => [$this->clerkStaff->id]]], $notice);

    expect($notice->recipients()->pluck('recipient_type')->all())->toBe(['STAFF']);

    $notice = $this->notices->save(['title' => 'E', 'audience' => 'TEACHING', 'recipients' => ['staff' => [$this->clerkStaff->id]]], $notice);

    expect($notice->audience)->toBe('TEACHING')->and($notice->recipients()->count())->toBe(0);
});

it('gives the edit form its readers back, labelled', function () {
    $notice = $this->notices->save(['title' => 'E', 'audience' => 'CUSTOM', 'recipients' => [
        'roles' => [$this->teacherRole->id], 'staff' => [$this->clerkStaff->id], 'students' => [$this->tushar->id],
    ]]);

    $back = $this->notices->recipientsOf($notice);

    expect($back['roles'])->toBe([['id' => $this->teacherRole->id, 'name' => $this->teacherRole->name, 'label' => $this->teacherRole->name]])
        ->and($back['staff'][0]['id'])->toBe($this->clerkStaff->id)
        ->and($back['staff'][0]['label'])->toContain('Deepa Rao')->toContain('EMP-004')
        ->and($back['students'][0]['id'])->toBe($this->tushar->id)
        ->and($back['students'][0]['label'])->toContain('Tushar Das')->toContain('VI / A')->toContain($this->tushar->admission_no);
});

// ---------------------------------------------------------- who sees it

it('shows a role notice to that role and to nobody else', function () {
    $notice = noticeFor(['recipients' => ['roles' => [$this->teacherRole->id]]]);

    expect(noticeBoardOf($this->teacher))->toBe([$notice->id])
        ->and(noticeBoardOf($this->otherTeacher))->toBe([$notice->id])
        ->and(noticeBoardOf($this->accountant))->toBe([])
        ->and(noticeBoardOf($this->dasParent))->toBe([])
        ->and($this->notices->sees($this->teacher, $notice))->toBeTrue()
        ->and($this->notices->sees($this->accountant, $notice))->toBeFalse();
});

it('shows a staff notice to the chosen member of staff only', function () {
    $notice = noticeFor(['recipients' => ['staff' => [$this->teacherStaff->id]]]);

    expect(noticeBoardOf($this->teacher))->toBe([$notice->id])
        ->and(noticeBoardOf($this->otherTeacher))->toBe([])
        ->and($this->notices->sees($this->otherTeacher, $notice))->toBeFalse();
});

it('shows a student notice to that child’s parents, and not another child’s', function () {
    $notice = noticeFor(['recipients' => ['students' => [$this->tamal->id]]]);

    expect(noticeBoardOf($this->dasParent))->toBe([$notice->id])
        ->and(noticeBoardOf($this->dasMother))->toBe([$notice->id])
        ->and(noticeBoardOf($this->senParent))->toBe([])
        ->and(noticeBoardOf($this->teacher))->toBe([])
        ->and($this->notices->sees($this->dasParent->fresh(), $notice))->toBeTrue()
        ->and($this->notices->sees($this->senParent->fresh(), $notice))->toBeFalse();

    // The web Notices page, and the Notices tab of Notifications.
    Livewire::actingAs($this->dasParent)->test(Notices::class)->assertSee('A notice for some');
    Livewire::actingAs($this->senParent)->test(Notices::class)->assertDontSee('A notice for some');
    $this->actingAs($this->dasParent)->get(route('notifications.index', ['show' => 'notices']))
        ->assertOk()->assertSee('A notice for some');
    Livewire::actingAs($this->dasParent)->test(NotificationCenter::class, ['show' => 'notices'])->assertSet('show', 'notices');
});

it('gives a parent the notice on the API, and refuses another parent', function () {
    $notice = noticeFor(['recipients' => ['students' => [$this->tushar->id, $this->ravi->id]]]);

    Sanctum::actingAs($this->dasParent, ['notices.view']);
    $this->getJson('/api/v1/notices')->assertOk()
        ->assertJsonPath('data.0.id', $notice->id)
        ->assertJsonPath('data.0.audience', 'CUSTOM')
        // Counted, not named: the Das father is not told the Sen child’s name.
        ->assertJsonPath('data.0.audience_label', '2 students');
    $this->getJson('/api/v1/notices/'.$notice->id)->assertOk()->assertJsonPath('data.title', 'A notice for some');

    $other = noticeFor(['title' => 'Only for Tamal', 'recipients' => ['students' => [$this->tamal->id]]]);
    app(TeachingScope::class)->forget();
    Sanctum::actingAs($this->senParent, ['notices.view']);
    $this->getJson('/api/v1/notices')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $notice->id);
    $this->getJson('/api/v1/notices/'.$other->id)->assertStatus(422);
});

it('never shows a parent an all-staff, teaching, office or heads notice', function () {
    foreach (['ALL', 'TEACHING', 'OFFICE', 'HEADS'] as $audience) {
        noticeFor(['title' => $audience, 'audience' => $audience]);
    }

    $all = Notice::query()->where('audience', 'ALL')->first();

    expect(noticeBoardOf($this->dasParent))->toBe([])
        ->and($this->notices->sees($this->dasParent->fresh(), $all))->toBeFalse()
        ->and(noticeBoardOf($this->teacher))->toHaveCount(2); // ALL and TEACHING

    Sanctum::actingAs($this->dasParent, ['notices.view']);
    $this->getJson('/api/v1/notices')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/notices/'.$all->id)->assertStatus(422);
});

it('shows a notice for the Parent role to every parent, and to no member of staff', function () {
    $notice = noticeFor(['recipients' => ['roles' => [$this->parentRole->id]]]);

    expect(noticeBoardOf($this->dasParent))->toBe([$notice->id])
        ->and(noticeBoardOf($this->senParent))->toBe([$notice->id])
        ->and(noticeBoardOf($this->teacher))->toBe([]);
});

it('keeps the staff groups working beside chosen-people notices', function () {
    $all = noticeFor(['title' => 'Everyone', 'audience' => 'ALL']);
    $mine = noticeFor(['recipients' => ['staff' => [$this->accountantStaff->id]]]);

    expect(noticeBoardOf($this->accountant))->toEqualCanonicalizing([$all->id, $mine->id])
        ->and(noticeBoardOf($this->clerk))->toBe([$all->id]);
});

// ------------------------------------------------------------ telling

it('notifies exactly the chosen people once each, never the author or a blocked login', function () {
    Notification::fake();

    $this->otherTeacher->forceFill(['blocked_at' => now()])->save();
    // The author is a teacher too, and is left out.
    $author = $this->teacher;

    $service = app(NoticeService::class);
    $notice = $service->save(['title' => 'Mixed', 'audience' => 'CUSTOM', 'publish_on' => '2026-09-09', 'recipients' => [
        'roles' => [$this->teacherRole->id],
        // Asha is also a teacher: chosen twice, told once.
        'staff' => [$this->teacherStaff->id, $this->accountantStaff->id],
        'students' => [$this->tushar->id],
    ]], null, $author->id);
    $service->publish($notice, $author->id);

    Notification::assertSentTo([$this->accountant, $this->dasParent, $this->dasMother], NoticePublished::class, fn ($n, $channels) => true);
    Notification::assertNotSentTo([$author, $this->otherTeacher, $this->clerk, $this->senParent, $this->principal], NoticePublished::class);
    Notification::assertSentTimes(NoticePublished::class, 3);
});

it('does not ring a parent’s bell for a staff notice', function () {
    Notification::fake();

    noticeFor(['title' => 'Staff meeting', 'audience' => 'ALL']);

    Notification::assertNotSentTo([$this->dasParent, $this->senParent], NoticePublished::class);
    Notification::assertSentTo([$this->teacher, $this->clerk], NoticePublished::class);
});

// --------------------------------------------------------- choosing

it('offers every role that signs in except super admin, the parent role included', function () {
    $codes = collect($this->notices->recipientRoles())->pluck('code');

    expect($codes)->toContain('teacher', 'accountant', 'parent', 'admin')
        ->not->toContain('super_admin', 'student')
        ->and($this->notices->recipientRoles()[0])->toHaveKeys(['id', 'name', 'code']);
});

it('finds staff by name and employee code, leaving out the chosen and those who left', function () {
    Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Left', 'status' => 'LEFT']);

    expect(collect($this->notices->searchStaff('asha'))->pluck('id')->all())->toBe([$this->teacherStaff->id])
        ->and(collect($this->notices->searchStaff('EMP-003'))->pluck('id')->all())->toBe([$this->accountantStaff->id])
        ->and($this->notices->searchStaff('Rao', 20, [$this->teacherStaff->id]))->toHaveCount(3)
        ->and($this->notices->searchStaff('Rao', 2))->toHaveCount(2)
        ->and($this->notices->searchStaff('asha')[0]['label'])->toContain('Asha Rao')->toContain('EMP-001');
});

it('finds students by name and admission number, in a class and section, leaving out the chosen', function () {
    expect(collect($this->notices->searchStudents('Das'))->pluck('id')->all())->toEqualCanonicalizing([$this->tushar->id, $this->tamal->id])
        ->and(collect($this->notices->searchStudents('', $this->six->id))->pluck('id')->all())->toEqualCanonicalizing([$this->tushar->id, $this->ravi->id])
        ->and(collect($this->notices->searchStudents('', $this->eight->id, $this->b->id))->pluck('id')->all())->toBe([$this->tamal->id])
        ->and(collect($this->notices->searchStudents('', $this->eight->id, $this->a->id))->all())->toBe([])
        ->and(collect($this->notices->searchStudents('', null, null, 20, [$this->tushar->id]))->pluck('id')->all())->toEqualCanonicalizing([$this->tamal->id, $this->ravi->id])
        ->and(collect($this->notices->searchStudents($this->ravi->admission_no))->pluck('id')->all())->toBe([$this->ravi->id]);

    $label = $this->notices->searchStudents('Tamal')[0]['label'];
    expect($label)->toStartWith('Tamal Das · VIII / B')->toContain($this->tamal->admission_no);
});

it('does not offer a student who is removed', function () {
    Student::query()->whereKey($this->ravi->id)->first()->delete();

    expect(collect($this->notices->searchStudents('Ravi'))->all())->toBe([]);
});

// ------------------------------------------------------------ labels

it('summarises the readers: names for one or two of a kind, counts beyond', function () {
    $notice = $this->notices->save(['title' => 'L', 'audience' => 'CUSTOM', 'recipients' => [
        'roles' => [$this->teacherRole->id, $this->accountantRole->id],
        'staff' => [$this->teacherStaff->id, $this->accountantStaff->id, $this->clerkStaff->id],
        'students' => [$this->tushar->id],
    ]]);

    $label = Notice::query()->with(Notice::RECIPIENT_RELATIONS)->find($notice->id)->audienceLabel();

    expect($label)->toContain($this->teacherRole->name)->toContain($this->accountantRole->name)
        ->toContain('3 staff')->toContain('Tushar Das')
        ->and($notice->audienceLabel(false))->toContain('1 student')->not->toContain('Tushar');

    expect((new Notice(['audience' => 'ALL']))->audienceLabel())->toBe('All staff');
});
