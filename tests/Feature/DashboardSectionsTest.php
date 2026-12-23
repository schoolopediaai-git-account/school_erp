<?php

use App\Livewire\Dashboard;
use App\Livewire\Settings\Permissions;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\PermissionService;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Dashboard\DashboardSections;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Every section of the dashboard is a permission of its own (dashboard.*),
| and a section shows - on the web dashboard, the family dashboard and the
| app's home alike - only when it is on AND the page behind it is held
| (Support\Dashboard\DashboardSections).
|
| Wednesday 9 September 2026, a school day.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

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

    $this->permissions = app(PermissionService::class);
    $this->teacherRole = Role::where('code', 'teacher')->firstOrFail();
    $this->parentRole = Role::where('code', 'parent')->firstOrFail();

    $this->admin = User::factory()->create(['name' => 'Office Admin', 'role_id' => Role::where('code', 'admin')->value('id')]);
    // Settings -> Permissions is a System page: the principal's by default
    // since 2026-12-07, not the admin's.
    $this->head = User::factory()->create(['name' => 'School Head', 'role_id' => Role::where('code', 'principal')->value('id')]);

    // One class teacher a section: Asha has VI A, Bina teaches nothing yet.
    $makeTeacher = function (string $first, bool $classTeacher) {
        $user = User::factory()->create(['name' => $first.' Rao', 'role_id' => $this->teacherRole->id]);
        $staff = Staff::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Rao',
            'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $this->teacherRole->id, 'user_id' => $user->id,
        ]);
        if ($classTeacher) {
            ClassTeacher::create([
                'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
                'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
            ]);
        }

        return $user;
    };
    $this->teacher = $makeTeacher('Asha', true);
    $this->otherTeacher = $makeTeacher('Bina', false);

    $this->tushar = app(StudentService::class)->admit([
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

    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => $this->parentRole->id]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->parent->id]);

    app(TeachingScope::class)->forget();
});

/** The web dashboard's HTML for this person. */
function dashboardHtml(User $user): string
{
    app(RoleAbilities::class)->forget();

    return Livewire::actingAs($user)->test(Dashboard::class)->html();
}

/** The app's home for this person, over a token minted as login mints it. */
function appHome(User $user, ?array $abilities = null): array
{
    app(RoleAbilities::class)->forget();
    Sanctum::actingAs($user, $abilities ?? Abilities::for($user));

    return test()->getJson('/api/v1/dashboard')->assertOk()->json('data');
}

function shownOn(string $html, string $section): bool
{
    return str_contains($html, 'data-section="'.$section.'"');
}

// ------------------------------------------------------------ the defaults

it('shows a fresh teacher what a teacher saw before, and no fee panel', function () {
    $html = dashboardHtml($this->teacher);

    foreach (['dashboard.welcome', 'dashboard.todos', 'dashboard.figure-students', 'dashboard.figure-attendance', 'dashboard.figure-staff-attendance', 'dashboard.figure-leave', 'dashboard.attendance-chart',
        'dashboard.to-mark', 'dashboard.events', 'dashboard.notices'] as $section) {
        expect(shownOn($html, $section))->toBeTrue($section.' should show');
    }

    // Sections on, pages not held: fees, receipts, admissions stay off.
    foreach (['dashboard.fees', 'dashboard.receipts', 'dashboard.admissions'] as $section) {
        expect(shownOn($html, $section))->toBeFalse($section.' should not show');
    }

    expect($html)->toContain('Attendance today')->toContain('Notice board')->toContain('Coming up');

    $home = appHome($this->teacher);

    // `dashboard.figures` is derived, for app builds from before the split.
    expect($home['sections'])->toBe([
        'dashboard.welcome', 'dashboard.figures', 'dashboard.figure-students', 'dashboard.figure-attendance', 'dashboard.figure-staff-attendance', 'dashboard.figure-leave', 'dashboard.leave-notes', 'dashboard.attendance-chart', 'dashboard.to-mark',
        'dashboard.periods', 'dashboard.notices', 'dashboard.events', 'dashboard.todos', 'dashboard.quick-services',
    ])
        ->and($home)->toHaveKeys(['greeting', 'me', 'roll', 'attendance', 'periods', 'notices', 'events', 'todos'])
        ->and($home)->not->toHaveKeys(['admissions', 'leave', 'staff'])
        ->and($home['attendance']['sections'])->toHaveCount(1);
});

it('shows the admin every section of the staff dashboard', function () {
    $html = dashboardHtml($this->admin);

    foreach (['dashboard.welcome', 'dashboard.todos', 'dashboard.figure-students', 'dashboard.figure-attendance', 'dashboard.figure-staff-attendance', 'dashboard.figure-leave', 'dashboard.attendance-chart', 'dashboard.fees',
        'dashboard.to-mark', 'dashboard.admissions', 'dashboard.events', 'dashboard.receipts', 'dashboard.notices'] as $section) {
        expect(shownOn($html, $section))->toBeTrue($section.' should show');
    }

    expect($html)->toContain('Fee collection, this session')->toContain('Latest fee receipts')->toContain('Recent admissions');

    $home = appHome($this->admin);

    expect($home)->toHaveKeys(['sections', 'roll', 'attendance', 'staff', 'admissions', 'leave', 'notices', 'events', 'todos'])
        ->and($home['sections'])->toContain('dashboard.fees', 'dashboard.receipts', 'dashboard.leave', 'dashboard.quick-services')
        // Not a parent: nothing of "my children" on a staff login.
        ->and($home['sections'])->not->toContain('dashboard.children');
});

it('shows a parent their family dashboard as before', function () {
    Livewire::actingAs($this->parent)->test(Dashboard::class)
        ->assertViewIs('livewire.dashboard-family')
        ->assertSeeHtml('data-section="dashboard.welcome"')
        ->assertSeeHtml('data-section="dashboard.children"')
        ->assertSee('Tushar Das');

    $home = appHome($this->parent);

    expect($home['sections'])->toBe([
        'dashboard.welcome', 'dashboard.figures', 'dashboard.figure-students', 'dashboard.figure-attendance', 'dashboard.figure-staff-attendance', 'dashboard.figure-leave', 'dashboard.notices', 'dashboard.events',
        'dashboard.quick-services', 'dashboard.children', 'dashboard.child-fees', 'dashboard.child-homework',
        'dashboard.child-appointments',
    ])->and($home)->toHaveKeys(['roll', 'notices', 'events']);
});

it('defines a Gate for every section, and offers them on the permissions screen', function () {
    foreach (DashboardSections::abilities() as $section) {
        expect(Gate::has($section))->toBeTrue()
            ->and(Abilities::all())->toContain($section)
            ->and(Abilities::all())->toContain($section);

        // Every staff role starts with every section but the money cards,
        // which are admin's, the principal's, the director's and the
        // accountant's, and Waive off approvals (the principal's and the
        // accountant's, 2026-12-23).
        if ($section === DashboardSections::RELIEF) {
            expect(Abilities::defaults('teacher'))->not->toContain($section)
                ->and(Abilities::defaults('director'))->not->toContain($section)
                ->and(Abilities::defaults('principal'))->toContain($section)
                ->and(Abilities::defaults('accountant'))->toContain($section);
        } elseif (! in_array($section, DashboardSections::MONEY, true)) {
            expect(Abilities::defaults('teacher'))->toContain($section)
                ->and(Abilities::defaults('security'))->toContain($section);
        } else {
            expect(Abilities::defaults('teacher'))->not->toContain($section)
                ->and(Abilities::defaults('admin'))->toContain($section);
        }
    }

    $group = collect(Abilities::catalogue())->filter(fn ($rows, $heading) => str_starts_with($heading, 'Dashboard ·'))->flatten(1)->all();

    expect(collect(array_column($group, 'ability'))->sort()->values()->all())->toBe(collect(DashboardSections::abilities())->sort()->values()->all())
        ->and(collect($group)->pluck('locked')->unique()->all())->toBe([false])
        ->and(Abilities::ALWAYS)->toContain('dashboard.view');
});

// ------------------------------------------------------------ switching off

it('takes a section off a role on the web and on the app', function () {
    $this->permissions->set($this->teacherRole, 'dashboard.notices', false);

    $html = dashboardHtml($this->teacher);

    expect(shownOn($html, 'dashboard.notices'))->toBeFalse()
        ->and($html)->not->toContain('All notices')
        // Only that one: the diary is its own section.
        ->and(shownOn($html, 'dashboard.events'))->toBeTrue();

    $home = appHome($this->teacher);

    expect($home)->not->toHaveKey('notices')
        ->and($home)->toHaveKey('events')
        ->and($home['sections'])->not->toContain('dashboard.notices');
});

it('keeps the figures and drops the list when only "still to mark" is off', function () {
    $this->permissions->set($this->teacherRole, 'dashboard.to-mark', false);

    expect(shownOn(dashboardHtml($this->teacher), 'dashboard.to-mark'))->toBeFalse();

    $home = appHome($this->teacher);

    expect($home['attendance'])->toHaveKeys(['pending', 'marked', 'total', 'percent'])
        ->and($home['attendance']['sections'])->toBe([])
        ->and($home['sections'])->not->toContain('dashboard.to-mark');
});

it('hides a section that is on when the page behind it is not held', function () {
    // On by default; the teacher has no fee page, so no fee panel.
    expect(Abilities::allows($this->teacher, 'dashboard.fees'))->toBeTrue()
        ->and(shownOn(dashboardHtml($this->teacher), 'dashboard.fees'))->toBeFalse();

    // Give the role Fee dues and it appears.
    $this->permissions->set($this->teacherRole, 'fees.dues', true);
    expect(shownOn(dashboardHtml($this->teacher), 'dashboard.fees'))->toBeTrue();

    // Take "Read notices" away and the board goes, though its section is on.
    $this->permissions->set($this->teacherRole, 'notices.view', false);
    $html = dashboardHtml($this->teacher);

    expect(Abilities::allows($this->teacher, 'dashboard.notices'))->toBeTrue()
        ->and(shownOn($html, 'dashboard.notices'))->toBeFalse()
        ->and(shownOn($html, 'dashboard.events'))->toBeFalse()
        ->and(appHome($this->teacher))->not->toHaveKeys(['notices', 'events']);
});

it('takes a section away from one person only', function () {
    UserAbility::create(['user_id' => $this->teacher->id, 'ability' => 'dashboard.todos', 'granted' => false]);

    expect(shownOn(dashboardHtml($this->teacher), 'dashboard.todos'))->toBeFalse()
        ->and(appHome($this->teacher))->not->toHaveKey('todos')
        ->and(shownOn(dashboardHtml($this->otherTeacher), 'dashboard.todos'))->toBeTrue()
        ->and(appHome($this->otherTeacher))->toHaveKey('todos');
});

it('gates the family dashboard a section at a time', function () {
    $this->permissions->set($this->parentRole, 'dashboard.children', false);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($this->parent)->test(Dashboard::class)
        ->assertViewIs('livewire.dashboard-family')
        ->assertSeeHtml('data-section="dashboard.welcome"')
        ->assertDontSeeHtml('data-section="dashboard.children"')
        ->assertDontSee('Tushar Das');

    $this->permissions->set($this->parentRole, 'dashboard.welcome', false);
    app(RoleAbilities::class)->forget();

    // Nothing left: the page says so rather than going blank.
    Livewire::actingAs($this->parent)->test(Dashboard::class)
        ->assertDontSeeHtml('data-section="dashboard.welcome"')
        ->assertSee('Nothing is switched on for your dashboard.');

    expect(appHome($this->parent)['sections'])->not->toContain('dashboard.children', 'dashboard.welcome');
});

it('says so, rather than showing a blank page, when every section is off', function () {
    $this->permissions->setMany($this->teacherRole, DashboardSections::abilities(), false);

    $html = dashboardHtml($this->teacher);

    expect($html)->toContain('Nothing is switched on for your dashboard.');

    foreach (DashboardSections::abilities() as $section) {
        expect(shownOn($html, $section))->toBeFalse();
    }

    $home = appHome($this->teacher);

    expect($home['sections'])->toBe([])
        ->and(array_keys($home))->toBe(['greeting', 'me', 'today', 'school', 'license', 'sections']);
});

// ------------------------------------------------------------ old tokens

it('reads a token minted before the sections existed against the person as they are now', function () {
    // What a phone signed in last week carries: everything but dashboard.*.
    $old = array_values(array_diff(Abilities::for($this->teacher), DashboardSections::abilities()));

    $home = appHome($this->teacher, $old);

    expect($home['sections'])->toContain('dashboard.welcome', 'dashboard.notices', 'dashboard.todos')
        ->and($home)->toHaveKeys(['notices', 'events', 'todos', 'attendance']);

    // The school turns the notice board off for teachers: the old token
    // follows the role, so it goes from that phone too.
    $this->permissions->set($this->teacherRole, 'dashboard.notices', false);

    $home = appHome($this->teacher, $old);

    expect($home)->not->toHaveKey('notices')
        ->and($home['sections'])->not->toContain('dashboard.notices');
});

it('never lets the fallback reach data the old token lacked', function () {
    // An old, narrow token: the dashboard and nothing else.
    $home = appHome($this->teacher, ['dashboard.view']);

    expect(array_keys($home))->toBe(['greeting', 'me', 'today', 'school', 'license', 'sections'])
        ->and($home['sections'])->toBe(['dashboard.welcome', 'dashboard.figures', 'dashboard.figure-students', 'dashboard.figure-attendance', 'dashboard.figure-staff-attendance', 'dashboard.figure-leave', 'dashboard.quick-services']);
});

it('reads a token that carries sections exactly as it is', function () {
    $home = appHome($this->teacher, ['dashboard.view', 'notices.view', 'todo.use', 'dashboard.welcome', 'dashboard.todos']);

    expect($home['sections'])->toBe(['dashboard.welcome', 'dashboard.todos'])
        ->and($home)->toHaveKey('todos')
        ->and($home)->not->toHaveKeys(['notices', 'events']);
});

// ------------------------------------------------------------ the screen

it('lists the sections on Settings → Permissions and saves a change', function () {
    Livewire::actingAs($this->head)
        ->withUrlParams(['role' => $this->teacherRole->id])
        ->test(Permissions::class)
        ->assertSee('Dashboard')->assertSee('fees')
        ->assertSee('Fee collection')
        ->assertSee('Shows only with Fee dues or Collect fees as well.')
        ->call('toggle', 'dashboard.events')
        ->assertHasNoErrors();

    app(RoleAbilities::class)->forget();

    expect(Abilities::allows($this->teacher, 'dashboard.events'))->toBeFalse()
        ->and(shownOn(dashboardHtml($this->teacher), 'dashboard.events'))->toBeFalse();

    Livewire::actingAs($this->head)
        ->withUrlParams(['role' => $this->teacherRole->id])
        ->test(Permissions::class)
        ->call('setGroup', 'Dashboard · school news', true);

    app(RoleAbilities::class)->forget();

    expect(Abilities::allows($this->teacher, 'dashboard.events'))->toBeTrue();
});

// ------------------------------------------------------------ the migration

it('gives roles the school already edited their sections, and can run twice', function () {
    // One more page each, so both roles are "edited" and off the defaults.
    $this->permissions->set($this->teacherRole, 'staff.view', true);
    $this->permissions->set($this->parentRole, 'timetable.view', true);
    RoleAbility::query()->where('ability', 'like', 'dashboard.%')->delete();
    app(RoleAbilities::class)->forget();

    expect(Abilities::allows($this->teacher, 'dashboard.welcome'))->toBeFalse();

    $migration = require database_path('migrations/2026_09_29_160000_grant_dashboard_sections.php');
    $migration->up();
    $migration->up();
    // The split of 2026-10-03 follows: figures become a section each, and
    // the money cards go to admin, principal and accountant only.
    $split = require database_path('migrations/2026_10_03_200000_split_dashboard_cards.php');
    $split->up();
    // The Library card came later, with its own grant.
    $library = require database_path('migrations/2026_10_08_530500_grant_library_dashboard_card.php');
    $library->up();
    $library->up();
    // And the inventory Low stock card (M19-29), the same way.
    $inventory = require database_path('migrations/2026_10_08_920000_grant_inventory_dashboard_card.php');
    $inventory->up();
    $inventory->up();
    // And the enquiries' Follow ups today figure (M23-25), the same way.
    $enquiries = require database_path('migrations/2026_10_11_210300_grant_enquiry_dashboard_tile.php');
    $enquiries->up();
    $enquiries->up();
    // And a parent's fees and Homework due cards, the same way.
    $childCards = require database_path('migrations/2026_10_21_100000_grant_parent_child_cards.php');
    $childCards->up();
    $childCards->up();
    // And the two appointment cards (appointments-plan.md §7), the same way.
    $appointments = require database_path('migrations/2026_11_10_200400_grant_appointment_abilities.php');
    $appointments->up();
    $appointments->up();
    // And Leave notes waiting, for the roles that decide leave notes.
    $leaveNotes = require database_path('migrations/2026_11_12_200200_grant_leave_notes_dashboard.php');
    $leaveNotes->up();
    $leaveNotes->up();
    // And Store: waiting for you (owner, 2026-12-13), the same way.
    $storeWaiting = require database_path('migrations/2026_12_13_100000_grant_store_waiting_dashboard_card.php');
    $storeWaiting->up();
    $storeWaiting->up();
    // And the child's Today card (2026-12-23) - staff roles only, never the parent role.
    $childToday = require database_path('migrations/2026_12_23_110000_add_child_today_dashboard_card.php');
    $childToday->up();
    $childToday->up();
    app(RoleAbilities::class)->forget();

    $teacher = RoleAbility::query()->where('role_id', $this->teacherRole->id)->where('ability', 'like', 'dashboard.%')->pluck('ability')->all();
    $parent = RoleAbility::query()->where('role_id', $this->parentRole->id)->where('ability', 'like', 'dashboard.%')->pluck('ability')->all();

    expect($teacher)->toEqualCanonicalizing(array_values(array_diff(DashboardSections::abilities(), [...DashboardSections::MONEY, DashboardSections::RELIEF])))
        ->and($parent)->toEqualCanonicalizing(DashboardSections::PARENT);
});

it('lists the school\'s own admissions, the same on the web and the app', function () {
    $html = dashboardHtml($this->admin);

    expect($html)->toContain('Tushar Das')
        ->toContain('1 admitted this session')
        ->not->toContain('Design preview')
        ->not->toContain('Ishaan Bandyopadhyay');

    $home = appHome($this->admin);

    expect($home['admissions']['session'])->toBe(1)
        ->and($home['admissions']['recent'][0]['name'])->toBe('Tushar Das')
        ->and($home['admissions']['recent'][0]['admitted_label'])->toBe('1 Apr');
});

it('boxes every card once on the Permissions screen, in the dashboard\'s order', function () {
    $grouped = collect(DashboardSections::GROUPS)->flatten();

    expect($grouped->duplicates()->all())->toBe([])
        ->and($grouped->sort()->values()->all())->toBe(collect(DashboardSections::abilities())->sort()->values()->all());

    $headings = array_keys(Abilities::catalogue());

    expect($headings)->toContain('Dashboard · key figures', 'Dashboard · collection and expenses')
        ->not->toContain('Dashboard sections');
});

it('closes the gaps when cards are switched off', function () {
    $figuresRow = function (string $html): string {
        preg_match('/<section class="([^"]*)" aria-label="Key figures"/', $html, $m);

        return $m[1] ?? '';
    };

    // Every figure on: four columns, five in a row, or six as two rows of three.
    $html = dashboardHtml($this->admin);
    $all = collect([...DashboardSections::FIGURES, ...DashboardSections::LATER_FIGURES])->filter(fn ($s) => shownOn($html, $s))->count();
    expect($figuresRow($html))->toContain(match ($all) {
        6 => 'lg:grid-cols-3',
        5 => '2xl:grid-cols-5',
        default => 'xl:grid-cols-4',
    });

    // Two figures off for one teacher: their row is two columns, no hole.
    foreach (['dashboard.figure-staff-attendance', 'dashboard.figure-leave'] as $off) {
        UserAbility::create(['user_id' => $this->teacher->id, 'ability' => $off, 'granted' => false]);
    }
    $html = dashboardHtml($this->teacher);
    $tiles = collect(DashboardSections::FIGURES)->filter(fn ($s) => shownOn($html, $s))->count();
    // Leave notes waiting is a figure too - a teacher decides their section's.
    $tiles += collect(DashboardSections::LATER_FIGURES)->filter(fn ($s) => shownOn($html, $s))->count();

    expect($tiles)->toBeLessThanOrEqual(3)
        ->and($figuresRow($html))->not->toContain('xl:grid-cols-4');

    if ($tiles === 2 || $tiles === 3) {
        expect($figuresRow($html))->toContain('sm:grid-cols-'.$tiles);
    }

    // Admissions and events off: still-to-mark has the lower row to itself.
    foreach (['dashboard.admissions', 'dashboard.events'] as $off) {
        UserAbility::create(['user_id' => $this->teacher->id, 'ability' => $off, 'granted' => false]);
    }
    $html = dashboardHtml($this->teacher);

    expect(shownOn($html, 'dashboard.to-mark'))->toBeTrue()
        ->and($html)->not->toMatch('/class="grid grid-cols-1 gap-6 lg:grid-cols-2[^"]*">\s*(<!--[^>]*-->\s*)*\{?\{?--/');
});

it('ticks every dashboard card of a role from the one Dashboard panel', function () {
    Livewire::actingAs($this->head)
        ->withUrlParams(['role' => $this->teacherRole->id])
        ->test(Permissions::class)
        ->call('setPanel', 'Dashboard', false);

    app(RoleAbilities::class)->forget();

    // The app-only and parents' cards sit on the App tab of Permissions, not
    // in this panel (permissions-web-app split).
    $appOnly = [...DashboardSections::GROUPS['Dashboard · mobile app only'], ...DashboardSections::GROUPS['Dashboard · parents']];
    foreach (array_diff(DashboardSections::abilities(), $appOnly) as $section) {
        expect(Abilities::allows($this->teacher, $section))->toBeFalse($section.' should be off');
    }

    Livewire::actingAs($this->head)
        ->withUrlParams(['role' => $this->teacherRole->id])
        ->test(Permissions::class)
        ->call('setPanel', 'Dashboard', true);

    app(RoleAbilities::class)->forget();

    expect(Abilities::allows($this->teacher, 'dashboard.events'))->toBeTrue();
});

// ------------------------------------------------------------ a parent's fees and homework cards

it('boxes a parent’s fees and Homework due cards with the parents’ dashboard', function () {
    expect(DashboardSections::GROUPS['Dashboard · parents'])->toBe(['dashboard.children', 'dashboard.child-today', 'dashboard.child-fees', 'dashboard.child-homework', 'dashboard.child-appointments'])
        ->and(DashboardSections::SECTIONS['dashboard.child-fees'][0])->toBe('My children’s fees')
        ->and(DashboardSections::SECTIONS['dashboard.child-homework'][0])->toBe('Homework due')
        ->and(DashboardSections::SECTIONS['dashboard.child-homework'][2])->toBe(['homework.view'])
        ->and(Abilities::defaults('parent'))->toContain('dashboard.child-fees', 'dashboard.child-homework');
});

it('keeps the child’s Today card off a parent until it is ticked', function () {
    expect(Abilities::defaults('parent'))->not->toContain(DashboardSections::CHILD_TODAY)
        ->and(appHome($this->parent)['sections'])->not->toContain(DashboardSections::CHILD_TODAY);

    // Ticked for the parents' role on Permissions: there it is.
    $this->permissions->set($this->parentRole, DashboardSections::CHILD_TODAY, true);
    app(RoleAbilities::class)->forget();
    expect(appHome($this->parent->fresh())['sections'])->toContain(DashboardSections::CHILD_TODAY);

    // A member of staff with no child: never, whatever is ticked.
    expect(appHome($this->teacher)['sections'])->not->toContain(DashboardSections::CHILD_TODAY);
});

it('lists the fees and homework cards for a parent only', function () {
    expect(appHome($this->parent)['sections'])->toContain('dashboard.child-fees', 'dashboard.child-homework')
        ->and(appHome($this->admin)['sections'])->not->toContain('dashboard.child-fees')
        ->and(appHome($this->admin)['sections'])->not->toContain('dashboard.child-homework');

    // Ticked off: gone from the list.
    $this->permissions->set($this->parentRole, 'dashboard.child-fees', false);

    $sections = appHome($this->parent)['sections'];
    expect($sections)->not->toContain('dashboard.child-fees')
        ->and($sections)->toContain('dashboard.child-homework');

    // Homework due needs Homework behind it as well.
    $this->permissions->set($this->parentRole, 'homework.view', false);

    expect(appHome($this->parent)['sections'])->not->toContain('dashboard.child-homework');
});

it('keeps both cards on a phone signed in before they were sections', function () {
    // Last week's token: every section of the day, none of the two new ones.
    $old = array_values(array_diff(Abilities::for($this->parent), DashboardSections::CHILD_CARDS));

    expect(appHome($this->parent, $old)['sections'])->toContain('dashboard.child-fees', 'dashboard.child-homework');

    // It follows the role as it is now, so a card ticked off goes.
    $this->permissions->set($this->parentRole, 'dashboard.child-homework', false);

    expect(appHome($this->parent, $old)['sections'])->not->toContain('dashboard.child-homework');
});

it('gives an edited parent role both cards, and can run twice', function () {
    // Edited on Permissions, then the two cards missing - as on a live school.
    $this->permissions->set($this->parentRole, 'timetable.view', true);
    RoleAbility::query()->whereIn('ability', DashboardSections::CHILD_CARDS)->delete();
    app(RoleAbilities::class)->forget();

    expect(Abilities::allows($this->parent, 'dashboard.child-fees'))->toBeFalse();

    $migration = require database_path('migrations/2026_10_21_100000_grant_parent_child_cards.php');
    $migration->up();
    $migration->up();
    app(RoleAbilities::class)->forget();

    $rows = RoleAbility::query()->where('role_id', $this->parentRole->id)->whereIn('ability', DashboardSections::CHILD_CARDS);

    expect($rows->pluck('ability')->sort()->values()->all())->toBe(['dashboard.child-fees', 'dashboard.child-homework'])
        // What the school ticked before is untouched.
        ->and(Abilities::allows($this->parent, 'timetable.view'))->toBeTrue()
        ->and(appHome($this->parent)['sections'])->toContain('dashboard.child-fees', 'dashboard.child-homework');
});
