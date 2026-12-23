<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\User;
use App\Services\LoginControlService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;

/*
| Who may use Smart class (docs/design/smart-class-elibrary-plan.md 3.1, 8,
| 11.0; E3.1-E3.4, E3.6, E3.8): the eleven abilities with the shipped
| defaults, their tick boxes, the sidebar's Smart class entries (each hidden
| without its ability, the heading with them), a person's own block, the
| licence switching it all off, and the grant migration for roles the
| school already edited.
*/

const SMART_CLASS_ABILITIES = [
    'smartclass.subjects', 'elibrary.view', 'elibrary.manage', 'elibrary.general', 'elibrary.reports',
    'elibrary.settings', 'elibrary.child', 'games.view', 'games.child', 'quiz.view', 'quiz.child',
];

/** Every Smart class menu entry: label, route name (built later by the page agents). */
const SMART_CLASS_ENTRIES = [
    'elibrary.view' => ['E-library', 'smartclass.elibrary'],
    'elibrary.manage' => ['Manage E-library', 'smartclass.elibrary.manage'],
    'games.view' => ['Games', 'smartclass.games'],
    'quiz.view' => ['Quiz', 'smartclass.quiz'],
    'elibrary.reports' => ['E-library report', 'reports.elibrary'],
    'elibrary.settings' => ['E-library settings', 'settings.elibrary'],
];

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);

    $this->roles = [];
    foreach (['teacher', 'class_teacher', 'librarian', 'clerk', 'principal', 'admin', 'vice_principal', 'security'] as $code) {
        $this->roles[$code] = $role($code);
    }
    $this->roles['super_admin'] = $role('super_admin', 'system');
    $this->roles['parent'] = $role('parent', 'parent');

    $this->user = fn (string $code) => User::factory()->create(['role_id' => $this->roles[$code]->id]);
    $this->admin = ($this->user)('admin');
});

/**
 * How many times the sidebar shows one entry: as a link once its page is
 * built, or greyed with "Soon" while it is not (ready => false).
 */
function smartClassEntryCount(string $html, string $label, string $route): int
{
    $soon = substr_count($html, 'x-show="! collapsed" class="flex-1">'.e($label).'</span>');

    return $soon + (Route::has($route) ? substr_count($html, 'href="'.route($route).'"') : 0);
}

/** The licence with every module except these. */
function smartClassLicenceWithout(string ...$codes): void
{
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, $codes)),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();
}

// ------------------------------------------------------------ the defaults

it('ships the plan’s defaults, role by role', function () {
    $all = ['smartclass.subjects', 'elibrary.view', 'elibrary.manage', 'elibrary.general', 'elibrary.reports', 'elibrary.settings', 'games.view', 'quiz.view'];
    $smart = fn (string $code) => collect(Abilities::defaults($code))
        ->filter(fn (string $a) => in_array($a, SMART_CLASS_ABILITIES, true))->sort()->values()->all();
    $sorted = fn (array $list) => collect($list)->sort()->values()->all();

    foreach (['admin', 'principal'] as $code) {
        expect($smart($code))->toBe($sorted($all));
    }

    foreach (['vice_principal', 'coordinator', 'head_of_department'] as $code) {
        expect($smart($code))->toBe($sorted(['elibrary.view', 'elibrary.manage', 'elibrary.general', 'elibrary.reports', 'games.view', 'quiz.view']));
    }

    foreach (['teacher', 'class_teacher'] as $code) {
        expect($smart($code))->toBe($sorted(['elibrary.view', 'elibrary.manage', 'games.view', 'quiz.view']));
    }

    expect($smart('librarian'))->toBe($sorted(['elibrary.view', 'elibrary.general', 'elibrary.reports', 'games.view', 'quiz.view']));

    foreach (['clerk', 'accountant', 'receptionist', 'counsellor', 'lab_assistant', 'nurse', 'transport_incharge',
        'hostel_warden', 'security', 'support_staff', 'store_keeper', 'auditor'] as $code) {
        expect($smart($code))->toBe($sorted(['elibrary.view', 'games.view', 'quiz.view']));
    }

    expect($smart('parent'))->toBe($sorted(['elibrary.child', 'games.child', 'quiz.child']))
        ->and($smart('student'))->toBe($sorted(['elibrary.view', 'games.view', 'quiz.view']));
});

it('knows all eleven abilities, gives super admin every one, and puts the children’s ones on the parents’ app', function () {
    expect(Abilities::all())->toContain(...SMART_CLASS_ABILITIES)
        ->and(Abilities::PARENT_APP)->toContain('elibrary.child', 'games.child', 'quiz.child');

    $super = ($this->user)('super_admin');
    foreach (SMART_CLASS_ABILITIES as $ability) {
        expect(Gate::forUser($super)->allows($ability))->toBeTrue("super admin lacks {$ability}");
    }
});

it('offers a tick box with a plain line for each, in the right box', function () {
    $staff = Abilities::catalogue(false);
    $parents = Abilities::catalogue(true);
    $box = fn (array $catalogue, string $heading) => collect($catalogue[$heading] ?? [])->keyBy('ability');

    $smartClass = $box($staff, 'Smart class');
    expect($smartClass->keys()->sort()->values()->all())
        ->toBe(['elibrary.general', 'elibrary.manage', 'elibrary.view', 'games.general', 'games.manage', 'games.view', 'quiz.view', 'smartclass.subjects'])
        // Manage Games (smart-class-games-plan.md 7 Q9): its own two ticks, and the Game report.
        ->and($smartClass['games.manage']['label'])->toBe('Manage Games: class books')
        ->and($smartClass['games.general']['label'])->toBe('Manage Games: general books')
        ->and($box($staff, 'Reports')->has('games.report'))->toBeTrue()
        ->and($smartClass['elibrary.manage']['label'])->toBe('Manage E-library: class books')
        ->and($smartClass['elibrary.general']['label'])->toBe('Manage E-library: general books')
        ->and($smartClass['smartclass.subjects']['label'])->toBe('Manage E-library: classes and books')
        ->and($box($staff, 'Reports')->has('elibrary.reports'))->toBeTrue()
        ->and($box($staff, 'System')->has('elibrary.settings'))->toBeTrue();

    foreach ($smartClass as $row) {
        expect($row['hint'])->not->toBeEmpty();
    }

    $parentApp = $box($parents, 'Parents’ mobile app');
    foreach (['elibrary.child', 'games.child', 'quiz.child'] as $ability) {
        expect($parentApp->has($ability))->toBeTrue()
            ->and($parentApp[$ability]['hint'])->not->toBeEmpty();
    }
});

// ------------------------------------------------------------ the sidebar

it('shows each Smart class entry only to those who hold its ability', function () {
    $html = fn (User $user) => $this->actingAs($user)->get('/dashboard')->assertOk()->getContent();
    $shows = function (string $page, string $ability) {
        [$label, $route] = SMART_CLASS_ENTRIES[$ability];

        return smartClassEntryCount($page, $label, $route);
    };

    // The admin: every entry, Manage E-library once, under its heading.
    $admin = $html($this->admin);
    foreach (array_keys(SMART_CLASS_ENTRIES) as $ability) {
        expect($shows($admin, $ability))->toBe(1, "admin should see {$ability}");
    }
    expect($admin)->toContain('<span class="flex-1">Smart class</span>');

    // A teacher: reading, managing class subjects, Games, Quiz - no subjects, report or settings.
    $teacher = $html(($this->user)('teacher'));
    foreach (['elibrary.view' => 1, 'elibrary.manage' => 1, 'games.view' => 1, 'quiz.view' => 1,
        'elibrary.reports' => 0, 'elibrary.settings' => 0] as $ability => $count) {
        expect($shows($teacher, $ability))->toBe($count, "teacher and {$ability}");
    }

    // The librarian manages general subjects only: Manage E-library shows once, from that tick.
    $librarian = $html(($this->user)('librarian'));
    expect($shows($librarian, 'elibrary.manage'))->toBe(1)
        ->and($shows($librarian, 'elibrary.reports'))->toBe(1);

    // A clerk reads, and manages nothing.
    $clerk = $html(($this->user)('clerk'));
    expect($shows($clerk, 'elibrary.view'))->toBe(1)
        ->and($shows($clerk, 'elibrary.manage'))->toBe(0);

    // Smart class -> Subjects was folded into Manage E-library (plan 3.3):
    // no Subjects entry for anybody, and the classes-and-subjects tick alone
    // opens Manage E-library - once.
    expect(Route::has('smartclass.subjects'))->toBeFalse();
    app(PermissionService::class)->set($this->roles['clerk'], 'smartclass.subjects', true, $this->admin);
    app(RoleAbilities::class)->forget();
    expect($shows($html(($this->user)('clerk')), 'elibrary.manage'))->toBe(1);
});

it('hides the whole Smart class heading when nothing under it is left', function () {
    $security = $this->roles['security'];

    foreach (['elibrary.view', 'games.view', 'quiz.view'] as $ability) {
        app(PermissionService::class)->set($security, $ability, false, $this->admin);
    }

    $guard = ($this->user)('security');

    expect(Gate::forUser($guard)->allows('elibrary.view'))->toBeFalse();

    $page = $this->actingAs($guard)->get('/dashboard')->assertOk()->getContent();

    expect($page)->not->toContain('<span class="flex-1">Smart class</span>')
        ->and(smartClassEntryCount($page, 'E-library', 'smartclass.elibrary'))->toBe(0);
});

it('blocks one person apart from their role, and lets them back in', function () {
    $teacher = ($this->user)('teacher');
    $other = ($this->user)('teacher');
    $control = app(LoginControlService::class);

    $control->setAbility($teacher, 'elibrary.view', false, $this->admin);
    app(RoleAbilities::class)->forget();

    expect(Gate::forUser($teacher)->allows('elibrary.view'))->toBeFalse()
        ->and(Gate::forUser($other)->allows('elibrary.view'))->toBeTrue()
        // The rest of their Smart class is untouched.
        ->and(Gate::forUser($teacher)->allows('elibrary.manage'))->toBeTrue();

    $page = $this->actingAs($teacher)->get('/dashboard')->assertOk()->getContent();
    expect(smartClassEntryCount($page, 'E-library', 'smartclass.elibrary'))->toBe(0);

    $control->setAbility($teacher, 'elibrary.view', true, $this->admin);
    app(RoleAbilities::class)->forget();

    expect(Gate::forUser($teacher)->allows('elibrary.view'))->toBeTrue();
});

// ------------------------------------------------------------ the licence

it('takes every Smart class ability, entry and tick box away when smart_class is off', function () {
    smartClassLicenceWithout('smart_class');

    foreach (SMART_CLASS_ABILITIES as $ability) {
        expect(Abilities::for($this->admin))->not->toContain($ability);
    }

    $offered = collect(Abilities::catalogue())->flatten(1)->pluck('ability');
    expect($offered->intersect(SMART_CLASS_ABILITIES)->values()->all())->toBe([]);

    $page = $this->actingAs($this->admin)->get('/dashboard')->assertOk()->getContent();
    expect($page)->not->toContain('<span class="flex-1">Smart class</span>');
});

it('keeps Smart class subjects, Games and Quiz when only the E-library is off', function () {
    smartClassLicenceWithout('smart_elibrary');

    $held = Abilities::for($this->admin);

    expect($held)->toContain('smartclass.subjects', 'games.view', 'quiz.view')
        ->and(collect($held)->filter(fn (string $a) => str_starts_with($a, 'elibrary.'))->all())->toBe([]);
});

// ------------------------------------------------------------ the grant migration

describe('grant_elibrary_abilities', function () {
    beforeEach(function () {
        $this->migration = fn () => (require database_path('migrations/2026_11_14_510000_grant_elibrary_abilities.php'))->up();

        $this->roles['driver'] = Role::firstOrCreate(['code' => 'driver'], ['name' => 'Driver', 'scope' => 'staff']);
        $this->roles['gardener'] = Role::firstOrCreate(['code' => 'gardener'], ['name' => 'Gardener', 'scope' => 'staff']);

        // The school has edited each of these on Settings -> Permissions;
        // the gardener is the school's own role and never edited.
        foreach (['teacher', 'principal', 'librarian', 'clerk', 'parent', 'driver'] as $code) {
            $this->roles[$code]->forceFill(['abilities_configured_at' => now()])->save();
            RoleAbility::create(['role_id' => $this->roles[$code]->id, 'ability' => 'students.view']);
        }
    });

    it('gives edited roles their default Smart class ticks', function () {
        ($this->migration)();

        $held = fn (string $code) => RoleAbility::where('role_id', $this->roles[$code]->id)
            ->whereIn('ability', SMART_CLASS_ABILITIES)->orderBy('ability')->pluck('ability')->all();

        expect($held('teacher'))->toBe(['elibrary.manage', 'elibrary.view', 'games.view', 'quiz.view'])
            ->and($held('principal'))->toBe(['elibrary.general', 'elibrary.manage', 'elibrary.reports', 'elibrary.settings', 'elibrary.view', 'games.view', 'quiz.view', 'smartclass.subjects'])
            ->and($held('librarian'))->toBe(['elibrary.general', 'elibrary.reports', 'elibrary.view', 'games.view', 'quiz.view'])
            ->and($held('clerk'))->toBe(['elibrary.view', 'games.view', 'quiz.view'])
            ->and($held('driver'))->toBe(['elibrary.view', 'games.view', 'quiz.view'])
            ->and($held('parent'))->toBe(['elibrary.child', 'games.child', 'quiz.child'])
            // Never edited: it follows the defaults, nothing is stored.
            ->and($held('gardener'))->toBe([]);
    });

    it('adds them to phones already signed in, once, and leaves "*" alone', function () {
        $teacher = ($this->user)('teacher');
        $parent = ($this->user)('parent');
        $gardener = User::factory()->create(['role_id' => $this->roles['gardener']->id]);
        $star = ($this->user)('clerk');

        $teacherPhone = $teacher->createToken('phone', ['students.view'])->accessToken;
        $parentPhone = $parent->createToken('phone', ['students.view'])->accessToken;
        $gardenerPhone = $gardener->createToken('phone', ['todo.use'])->accessToken;
        $starPhone = $star->createToken('phone', ['*'])->accessToken;

        ($this->migration)();
        ($this->migration)();

        expect($teacherPhone->fresh()->abilities)->toBe(['students.view', 'elibrary.view', 'games.view', 'quiz.view', 'elibrary.manage'])
            ->and($parentPhone->fresh()->abilities)->toBe(['students.view', 'elibrary.child', 'games.child', 'quiz.child'])
            ->and($gardenerPhone->fresh()->abilities)->toBe(['todo.use'])
            ->and($starPhone->fresh()->abilities)->toBe(['*'])
            ->and(RoleAbility::where('role_id', $this->roles['teacher']->id)->where('ability', 'elibrary.view')->count())->toBe(1);
    });
});
