<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Services\GuardianLoginService;
use App\Services\LoginExportService;
use App\Services\ParentLoginBulkService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Auth\DefaultPassword;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Hash;

/*
| Parents -> Parent logins, the service side: every parent's login on one
| list, filtered like the Parents page, and the same change made to many at
| once - make, on, off, reset - each through the one-parent services.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->six->sections()->attach($this->b->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->eight->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $child = fn (SchoolClass $class, array $overrides = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $class->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_email' => 'subodh@example.com',
        'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $this->admin->id);

    // The Das brothers in VI A and VIII A; the Sens in VI A, the mother
    // given the father's email; the Boses in VI B, with no email at all.
    $this->tushar = $child($this->six);
    $this->tamal = $child($this->eight, ['first_name' => 'Tamal', 'sibling_ids' => [$this->tushar->id]]);
    $this->ravi = $child($this->six, ['first_name' => 'Ravi', 'last_name' => 'Sen', 'father_name' => 'Amit Sen', 'father_mobile' => '9830000000',
        'father_email' => 'amit@example.com', 'mother_name' => 'Rita Sen', 'mother_email' => 'amit@example.com',
        'emergency_name' => 'Amit Sen', 'emergency_mobile' => '9830000000']);
    $this->kiran = $child($this->six, ['first_name' => 'Kiran', 'last_name' => 'Bose', 'section_id' => $this->b->id,
        'father_name' => 'Arun Bose', 'father_mobile' => '9831111111', 'father_email' => null, 'mother_name' => 'Mita Bose',
        'emergency_name' => 'Arun Bose', 'emergency_mobile' => '9831111111']);

    $this->das = $this->tushar->fresh()->family;
    $this->sen = $this->ravi->fresh()->family;
    $this->bose = $this->kiran->fresh()->family;

    $this->subodh = $this->das->father;
    $this->ranu = $this->das->mother;
    $this->amit = $this->sen->father;
    $this->rita = $this->sen->mother;
    $this->arun = $this->bose->father;
    $this->mita = $this->bose->mother;

    // Amit already signs in, with a password of his own.
    app(GuardianLoginService::class)->create($this->amit, 'amit@example.com', 'school-gate-26');

    $this->bulk = app(ParentLoginBulkService::class);
});

/** @return list<string> the parents' names the filters leave, in order */
function parentLoginNames(array $filters, ?User $for = null): array
{
    return test()->bulk->query($filters, $for ?? test()->admin)->pluck('name')->all();
}

/** A teacher who is class teacher of VIII A, and teaches nothing else. */
function parentLoginsTeacher(): User
{
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $staff = Staff::factory()->create(['school_id' => test()->school->id, 'user_id' => $teacher->id, 'status' => 'ACTIVE']);
    ClassTeacher::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'school_class_id' => test()->eight->id, 'section_id' => test()->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    return $teacher;
}

/** @return list<array<string, string|null>> the export's rows, keyed by heading */
function parentLoginRows(array $filters = [], ?User $for = null): array
{
    $export = app(LoginExportService::class);
    $for ??= test()->admin;

    return array_map(
        fn (array $r) => array_combine($export->parentHeadings(), $r),
        iterator_to_array($export->parentRows(test()->bulk->query($filters, $for), $for), false),
    );
}

// ------------------------------------------------------------ the list

it('lists one row a parent, by Parent ID, the father before the mother', function () {
    expect(parentLoginNames([]))->toBe(['Subodh Das', 'Ranu Das', 'Amit Sen', 'Rita Sen', 'Arun Bose', 'Mita Bose']);
});

it('finds parents by their own name, mobile and email, the Parent ID, or a child', function () {
    expect(parentLoginNames(['search' => 'Ranu']))->toBe(['Ranu Das'])
        ->and(parentLoginNames(['search' => '98311']))->toBe(['Arun Bose'])
        ->and(parentLoginNames(['search' => 'amit@example']))->toBe(['Amit Sen', 'Rita Sen'])
        ->and(parentLoginNames(['search' => $this->sen->code]))->toBe(['Amit Sen', 'Rita Sen'])
        ->and(parentLoginNames(['search' => 'Tamal']))->toBe(['Subodh Das', 'Ranu Das'])
        ->and(parentLoginNames(['search' => (string) $this->kiran->admission_no]))->toBe(['Arun Bose', 'Mita Bose'])
        ->and(parentLoginNames(['search' => 'Nobody at all']))->toBe([]);
});

it('filters by a child’s class and section this session, and by relationship', function () {
    expect(parentLoginNames(['class' => $this->eight->id]))->toBe(['Subodh Das', 'Ranu Das'])
        ->and(parentLoginNames(['class' => (string) $this->six->id, 'section' => (string) $this->b->id]))->toBe(['Arun Bose', 'Mita Bose'])
        ->and(parentLoginNames(['class' => $this->six->id, 'section' => $this->a->id]))->toBe(['Subodh Das', 'Ranu Das', 'Amit Sen', 'Rita Sen'])
        ->and(parentLoginNames(['relationship' => 'MOTHER']))->toBe(['Ranu Das', 'Rita Sen', 'Mita Bose'])
        ->and(parentLoginNames(['relationship' => 'father', 'class' => $this->eight->id]))->toBe(['Subodh Das'])
        ->and(parentLoginNames(['relationship' => 'NO_SUCH_THING']))->toBe([]);
});

it('filters by login status: none, on, off, and still on the first password', function () {
    $this->bulk->apply(ParentLoginBulkService::MAKE, $this->bulk->targets([], [$this->subodh->id], $this->admin), $this->admin);

    expect(parentLoginNames(['status' => 'none']))->toBe(['Ranu Das', 'Rita Sen', 'Arun Bose', 'Mita Bose'])
        ->and(parentLoginNames(['status' => 'on']))->toBe(['Subodh Das', 'Amit Sen'])
        ->and(parentLoginNames(['status' => 'first']))->toBe(['Subodh Das'])
        ->and(parentLoginNames(['status' => 'off']))->toBe([]);

    $this->amit->fresh()->user->forceFill(['blocked_at' => now()])->save();

    expect(parentLoginNames(['status' => 'off']))->toBe(['Amit Sen'])
        ->and(parentLoginNames(['status' => 'on']))->toBe(['Subodh Das']);
});

it('shows a teacher only the parents of the children they teach', function () {
    $teacher = parentLoginsTeacher();

    expect(parentLoginNames([], $teacher))->toBe(['Subodh Das', 'Ranu Das'])
        // A child they do not teach is not a way in, by search or by class.
        ->and(parentLoginNames(['search' => 'Ravi'], $teacher))->toBe([])
        ->and(parentLoginNames(['class' => $this->six->id], $teacher))->toBe([]);

    $nobody = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    expect(parentLoginNames([], $nobody))->toBe([]);
});

// ------------------------------------------------------------ the actions

it('makes logins with the first password, and skips parents with no email or a shared one, saying why', function () {
    $result = $this->bulk->apply(ParentLoginBulkService::MAKE, $this->bulk->targets([], null, $this->admin), $this->admin);

    expect($result['done'])->toBe(1)
        ->and($result['skipped'])->toBe(5);

    $user = $this->subodh->fresh()->user;

    expect($user)->not->toBeNull()
        ->and($user->email)->toBe('subodh@example.com')
        ->and($user->role->code)->toBe('parent')
        ->and($user->name)->toBe('Subodh Das')
        ->and(Hash::check(DefaultPassword::value(), $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeTrue();

    $skips = collect($result['skips'])->keyBy('name');

    expect($skips->keys()->all())->toBe(['Ranu Das', 'Amit Sen', 'Rita Sen', 'Arun Bose', 'Mita Bose'])
        ->and($skips['Ranu Das']['reason'])->toBe("Needs an email on the parent's record.")
        ->and($skips['Ranu Das']['code'])->toBe($this->das->code)
        ->and($skips['Amit Sen']['reason'])->toBe('Already has a login.')
        ->and($skips['Rita Sen']['reason'])->toContain('Shares this email with the father (Amit Sen)')
        ->and($this->ranu->fresh()->user_id)->toBeNull()
        ->and($this->rita->fresh()->user_id)->toBeNull();

    // Made once: a second run makes nothing new.
    expect($this->bulk->apply(ParentLoginBulkService::MAKE, $this->bulk->targets([], null, $this->admin), $this->admin)['done'])->toBe(0);
});

it('says plainly why no login can be made for a parent', function () {
    $logins = app(GuardianLoginService::class);
    $this->arun->update(['email' => 'not an email']);
    $this->mita->update(['email' => 'office@school.test']);
    User::factory()->create(['email' => 'office@school.test']);

    expect($logins->whyNoDefaultLogin($this->subodh->fresh()))->toBeNull()
        ->and($logins->whyNoDefaultLogin($this->amit->fresh()))->toBe('Already has a login.')
        ->and($logins->whyNoDefaultLogin($this->ranu->fresh()))->toBe("Needs an email on the parent's record.")
        ->and($logins->whyNoDefaultLogin($this->arun->fresh()))->toContain('not a valid address')
        ->and($logins->whyNoDefaultLogin($this->mita->fresh()))->toBe('Another login already uses this email.')
        ->and($logins->makeDefaultLogin($this->arun->fresh()))->toContain('not a valid address')
        ->and($this->arun->fresh()->user_id)->toBeNull();
});

it('turns logins off and on, skipping those already so and those with none', function () {
    $amit = $this->amit->fresh()->user;
    $amit->createToken('Pixel 8');

    $off = $this->bulk->apply(ParentLoginBulkService::TURN_OFF, $this->bulk->targets([], [$this->amit->id, $this->ranu->id], $this->admin), $this->admin);

    expect($off['done'])->toBe(1)
        ->and($off['skips'][0]['reason'])->toBe('Has no login. Use "Make logins" first.')
        ->and($amit->fresh()->isBlocked())->toBeTrue()
        ->and($amit->fresh()->blocked_reason)->toBe('Turned off on Parent logins.')
        ->and($amit->tokens()->count())->toBe(0);

    $again = $this->bulk->apply(ParentLoginBulkService::TURN_OFF, $this->bulk->targets([], [$this->amit->id], $this->admin), $this->admin);
    expect($again['skips'][0]['reason'])->toBe('Already off.');

    $on = $this->bulk->apply(ParentLoginBulkService::TURN_ON, $this->bulk->targets([], [$this->amit->id], $this->admin), $this->admin);
    expect($on['done'])->toBe(1)->and($amit->fresh()->isBlocked())->toBeFalse();

    $onAgain = $this->bulk->apply(ParentLoginBulkService::TURN_ON, $this->bulk->targets([], [$this->amit->id], $this->admin), $this->admin);
    expect($onAgain['skips'][0]['reason'])->toBe('Already on.');
});

it('resets passwords to the first password, to be changed at the next sign-in', function () {
    $amit = $this->amit->fresh()->user;
    $amit->createToken('Pixel 8');

    $result = $this->bulk->apply(ParentLoginBulkService::RESET, $this->bulk->targets(['search' => $this->sen->code], null, $this->admin), $this->admin);

    $amit->refresh();

    expect($result['done'])->toBe(1)
        ->and($result['skips'][0]['name'])->toBe('Rita Sen')
        ->and(Hash::check(DefaultPassword::value(), $amit->password))->toBeTrue()
        ->and($amit->must_change_password)->toBeTrue()
        ->and($amit->tokens()->count())->toBe(0);
});

it('never turns off or resets your own login', function () {
    // The admin is a parent at the school too.
    $this->arun->update(['user_id' => $this->admin->id]);
    $before = $this->admin->password;

    $off = $this->bulk->apply(ParentLoginBulkService::TURN_OFF, $this->bulk->targets([], [$this->arun->id], $this->admin), $this->admin);
    $reset = $this->bulk->apply(ParentLoginBulkService::RESET, $this->bulk->targets([], [$this->arun->id], $this->admin), $this->admin);

    expect($off['skips'][0]['reason'])->toBe('This is your own login. You cannot turn it off.')
        ->and($reset['skips'][0]['reason'])->toBe('This is your own login. Change your own password from your profile.')
        ->and($this->admin->fresh()->isBlocked())->toBeFalse()
        ->and($this->admin->fresh()->password)->toBe($before);
});

it('holds ticked ids to the filters and to the classes the person may see', function () {
    // Ticked, but outside the class filter: nobody is changed.
    $outside = $this->bulk->apply(ParentLoginBulkService::TURN_OFF, $this->bulk->targets(['class' => $this->eight->id], [$this->amit->id], $this->admin), $this->admin);

    expect($outside['done'] + $outside['skipped'])->toBe(0)
        ->and($this->amit->fresh()->user->isBlocked())->toBeFalse();

    // Ticked by a teacher who does not teach Ravi: nobody is changed either.
    $teacher = parentLoginsTeacher();
    $notTheirs = $this->bulk->apply(ParentLoginBulkService::RESET, $this->bulk->targets([], [$this->amit->id], $teacher), $teacher);

    expect($notTheirs['done'] + $notTheirs['skipped'])->toBe(0)
        ->and($this->amit->fresh()->user->must_change_password)->toBeFalse()
        // And nothing ticked is nobody, not everybody.
        ->and($this->bulk->targets([], [], $this->admin)->count())->toBe(0)
        ->and($this->bulk->targets([], null, $this->admin)->count())->toBe(6);
});

it('refuses an action it does not know', function () {
    $this->bulk->apply('delete', $this->bulk->targets([], null, $this->admin), $this->admin);
})->throws(DomainRefusal::class);

it('reports when each login was last used, the staff page’s own way', function () {
    $amit = $this->amit->fresh()->user;
    $token = $amit->createToken('Pixel 8');
    $token->accessToken->forceFill(['last_used_at' => now()->subHour()])->save();

    expect(array_keys($this->bulk->lastSeen([$amit->id, $this->admin->id])))->toBe([$amit->id])
        ->and($this->bulk->lastSeen([]))->toBe([]);
});

// ------------------------------------------------------------ the export

it('exports one row a parent, with whether each still has the first password, and why some have no login', function () {
    $this->bulk->apply(ParentLoginBulkService::MAKE, $this->bulk->targets([], null, $this->admin), $this->admin);

    $rows = collect(parentLoginRows())->keyBy('Name');

    expect($rows->keys()->all())->toBe(['Subodh Das', 'Ranu Das', 'Amit Sen', 'Rita Sen', 'Arun Bose', 'Mita Bose'])
        ->and($rows['Subodh Das']['Parent ID'])->toBe($this->das->code)
        ->and($rows['Subodh Das']['Relationship'])->toBe('Father')
        ->and($rows['Subodh Das']['Mobile'])->toBe('9804349062')
        ->and($rows['Subodh Das']['Children'])->toBe('Tushar Das (Class VI A); Tamal Das (Class VIII A)')
        ->and($rows['Subodh Das']['Login email'])->toBe('subodh@example.com')
        ->and($rows['Subodh Das']['Login'])->toBe('On')
        ->and($rows['Subodh Das']['Password'])->toBe(DefaultPassword::value().' (not changed yet)')
        ->and($rows['Subodh Das']['Last seen'])->toBe('Never')
        ->and($rows['Subodh Das']['Why no login'])->toBeNull()
        ->and($rows['Amit Sen']['Password'])->toBe('Changed')
        ->and($rows['Ranu Das']['Relationship'])->toBe('Mother')
        ->and($rows['Ranu Das']['Login'])->toBe('No login')
        ->and($rows['Ranu Das']['Login email'])->toBeNull()
        ->and($rows['Ranu Das']['Why no login'])->toBe("Needs an email on the parent's record.")
        ->and($rows['Rita Sen']['Why no login'])->toContain('Shares this email with the father');

    expect(collect(parentLoginRows(['relationship' => 'FATHER', 'status' => 'none']))->pluck('Name')->all())->toBe(['Arun Bose']);
});

it('names on the export only the children the exporter may see', function () {
    $rows = parentLoginRows([], parentLoginsTeacher());

    expect(array_column($rows, 'Name'))->toBe(['Subodh Das', 'Ranu Das'])
        ->and($rows[0]['Children'])->toBe('Tamal Das (Class VIII A)');
});

it('streams a workbook for download', function () {
    $response = app(LoginExportService::class)->downloadParents($this->bulk->query([], $this->admin), $this->admin, 'parent-logins.xlsx');

    expect($response->headers->get('content-disposition'))->toContain('parent-logins.xlsx');
});
