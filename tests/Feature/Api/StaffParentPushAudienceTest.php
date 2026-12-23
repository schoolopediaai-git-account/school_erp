<?php

use App\Jobs\SendPushMessages;
use App\Livewire\Communication\NoticeBoard;
use App\Models\AcademicSession;
use App\Models\Device;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AttendancePushService;
use App\Services\GuardianLoginService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Access\ViewAs;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Notifications\AssignedKinds;
use App\Support\Push\Notify;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| `for` on every push and bell row (parent or staff), and GET /notifications
| following the Staff / Parent view of a login that can switch.
|
| Asha teaches and is linked to the family of Riya (VI A). Subodh is the
| plain parent of Kabir (VI A). Bikram is a teacher with no child here.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-16 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $enrol = function (string $name, Family $family) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Das', 'family_id' => $family->id, 'status' => 'ACTIVE']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE',
        ]);

        return $student;
    };
    $ashaFamily = Family::create(['school_id' => $this->school->id]);
    $subodhFamily = Family::create(['school_id' => $this->school->id]);
    $this->riya = $enrol('Riya', $ashaFamily);
    $this->kabir = $enrol('Kabir', $subodhFamily);

    $this->subodh = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $subodhFamily->id, 'name' => 'Subodh', 'relationship' => 'FATHER', 'user_id' => $this->subodh->id]);
    $mother = Guardian::create(['school_id' => $this->school->id, 'family_id' => $ashaFamily->id, 'name' => 'Asha Das', 'relationship' => 'MOTHER']);

    $teacherRole = Role::where('code', 'teacher')->value('id');
    $makeStaff = function (string $first) use ($teacherRole) {
        $user = User::factory()->create(['role_id' => $teacherRole, 'name' => "{$first} Rao"]);
        Staff::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Rao', 'is_teaching' => true,
            'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole, 'user_id' => $user->id,
        ]);

        return $user;
    };
    $this->asha = $makeStaff('Asha');
    $this->bikram = $makeStaff('Bikram');

    app(GuardianLoginService::class)->linkStaff($mother, $this->asha);

    // Push on, and a phone for each of them.
    $this->key = storage_path('framework/testing-audience-push-key.json');
    @mkdir(dirname($this->key), 0777, true);
    file_put_contents($this->key, json_encode(['project_id' => 'audience-test']));
    config(['push.enabled' => true, 'push.project_id' => 'audience-test', 'firebase.projects.app.credentials' => $this->key]);
    Push::forget();

    foreach ([$this->asha, $this->subodh, $this->bikram] as $user) {
        Device::create(['user_id' => $user->id, 'token' => 'aud-tok-'.$user->id, 'platform' => 'android']);
    }

    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();
    app(RoleAbilities::class)->forget();

    Bus::fake();
});

afterEach(function () {
    @unlink($this->key);
    Push::forget();
});

/** @return Collection<int, array<string, mixed>> every push sent so far, as SendPushMessages got them */
function pushesSent(): Collection
{
    app(Push::class)->flush();

    return collect(Bus::dispatchedSync(SendPushMessages::class))->flatMap(fn ($job) => $job->messages)->values();
}

/** @return Collection<int, array<string, mixed>> */
function bellRows(User $user): Collection
{
    return DB::table('notifications')->where('notifiable_id', $user->id)->orderBy('created_at')->get()
        ->map(fn ($row) => json_decode($row->data, true));
}

it('marks an attendance push for the parent, the linked staff member included', function () {
    app(AttendancePushService::class)->registerSaved(now(), [$this->riya->id => AttendanceStatus::ABSENT, $this->kabir->id => AttendanceStatus::PRESENT]);

    $pushes = pushesSent()->keyBy('user_id');

    expect($pushes->keys()->sort()->values()->all())->toBe(collect([$this->asha->id, $this->subodh->id])->sort()->values()->all())
        ->and($pushes[$this->asha->id]['for'])->toBe('parent')
        ->and($pushes[$this->asha->id]['body'])->toContain('Riya')
        ->and($pushes[$this->subodh->id]['for'])->toBe('parent')
        ->and($pushes[$this->subodh->id]['body'])->toContain('Kabir');

    // In the FCM data the app reads.
    expect(PushMessage::fromArray($pushes[$this->asha->id])->data())->toMatchArray(['for' => 'parent', 'type' => 'attendance']);
});

it('marks work given to a member of staff for staff, on the bell row and the push', function () {
    Notify::make(AssignedKinds::COMPLAINT)->title('A complaint for you')->body('Look into it')->send($this->asha);
    Notify::make(AssignedKinds::ENQUIRY)->forStaff()->title('New enquiry')->body('Call back')->send($this->asha);

    expect(bellRows($this->asha)->pluck('for')->all())->toBe(['staff', 'staff'])
        ->and(pushesSent()->pluck('for')->all())->toBe(['staff', 'staff']);
});

it('decides an unknown kind by the person, and forParents() says parent', function () {
    Notify::make('something.new')->title('Hello')->body('There')->send([$this->subodh, $this->bikram, $this->asha]);

    expect(bellRows($this->subodh)->first()['for'])->toBe('parent')
        ->and(bellRows($this->bikram)->first()['for'])->toBe('staff')
        // A linked member of staff is staff unless the sender says otherwise.
        ->and(bellRows($this->asha)->first()['for'])->toBe('staff');

    Notify::make('something.new')->forParents()->title('Hello')->body('Again')->send($this->asha);
    expect(bellRows($this->asha)->firstWhere('body', 'Again')['for'])->toBe('parent')
        ->and(pushesSent()->where('user_id', $this->asha->id)->firstWhere('body', 'Again')['for'])->toBe('parent');
});

it('tells a staff notice to staff, and a class notice to its parents with the child’s name', function () {
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]));

    Livewire::test(NoticeBoard::class)->call('compose')->set('form.title', 'Staff meeting')->set('form.audience', 'ALL')
        ->call('saveAndPublish')->assertHasNoErrors();

    expect(bellRows($this->asha)->pluck('for')->all())->toBe(['staff'])
        ->and(bellRows($this->subodh))->toBeEmpty();

    Livewire::test(NoticeBoard::class)->call('compose')->set('form.title', 'Class trip')->set('form.audience', 'CLASSES')
        ->set('chosenClasses', [$this->six->id.':'.$this->a->id])
        ->call('saveAndPublish')->assertHasNoErrors();

    expect(bellRows($this->subodh)->pluck('for')->all())->toBe(['parent'])
        // Asha: the staff notice as staff, the class notice as Riya's mother.
        ->and(bellRows($this->asha)->pluck('for', 'title')->all())->toEqualCanonicalizing(['Staff meeting' => 'staff', 'Class trip' => 'parent'])
        ->and(bellRows($this->bikram)->pluck('for')->all())->toBe(['staff']);

    $trip = pushesSent()->filter(fn (array $p) => $p['type'] === 'notice.published' && $p['body'] === 'Class trip')->keyBy('user_id');

    expect($trip[$this->subodh->id])->toMatchArray(['for' => 'parent', 'title' => 'Kabir: New notice'])
        ->and($trip[$this->asha->id])->toMatchArray(['for' => 'parent', 'title' => 'Riya: New notice']);
});

it('lists each view’s own notifications for a login that can switch', function () {
    Notify::make(AssignedKinds::COMPLAINT)->title('Complaint')->body('Hidden from the list: Assigned screen')->send($this->asha);
    Notify::make('leave.decided')->title('Leave approved')->body('Your leave')->send($this->asha);
    Notify::make('homework.set')->title('Homework')->body('Riya: maths')->send($this->asha);
    Notify::make('attendance')->title('Attendance')->body('Riya was absent')->send($this->asha);
    // A row from before `for` existed reads as staff.
    $old = $this->asha->notifications()->get()->first(fn ($n) => $n->data['kind'] === 'attendance');
    DB::table('notifications')->where('id', $old->id)->update(['data' => json_encode(['kind' => 'old.thing', 'title' => 'Old', 'body' => 'From before'])]);

    $token = $this->asha->createToken('phone', Abilities::granted($this->asha))->plainTextToken;
    $as = function (?string $view) use ($token) {
        app('auth')->forgetGuards();

        return array_filter(['Authorization' => "Bearer {$token}", ViewAs::HEADER => $view]);
    };

    $staff = $this->getJson('/api/v1/notifications', $as(null))->assertOk();
    expect(collect($staff->json('data'))->pluck('title')->sort()->values()->all())->toBe(['Leave approved', 'Old'])
        ->and($staff->json('meta.total'))->toBe(2)
        ->and($staff->json('meta.unread'))->toBe(2);

    $parent = $this->getJson('/api/v1/notifications', $as('parent'))->assertOk();
    expect(collect($parent->json('data'))->pluck('title')->all())->toBe(['Homework'])
        ->and($parent->json('meta.total'))->toBe(1)
        ->and($parent->json('meta.unread'))->toBe(1);

    // Read all in the Parent view reads only the parent rows.
    $this->postJson('/api/v1/notifications/read-all', [], $as('parent'))->assertOk();
    expect($this->getJson('/api/v1/notifications', $as(null))->json('meta.unread'))->toBe(2)
        ->and($this->getJson('/api/v1/notifications', $as('parent'))->json('meta.unread'))->toBe(0);
});

it('leaves a plain parent’s and a plain teacher’s list as it was', function () {
    Notify::make('something.new')->forStaff()->title('One')->body('A')->send($this->subodh);
    Notify::make('something.new')->forParents()->title('Two')->body('B')->send($this->subodh);

    $token = $this->subodh->createToken('phone', Abilities::granted($this->subodh))->plainTextToken;
    app('auth')->forgetGuards();

    $this->getJson('/api/v1/notifications', ['Authorization' => "Bearer {$token}", ViewAs::HEADER => 'parent'])
        ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.unread', 2);
});
