<?php

use App\Livewire\Settings\Licence;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Chatbot\Data\Topics\SmartClass;
use App\Services\Chatbot\HelpLibrary;
use App\Support\Access\Abilities;
use App\Support\Access\AppCatalogue;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use App\Support\SmartClass\SmartClassModules;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Smart class - E-library, Games and Quiz - is out of the ERP (owner,
| 2026-12-30; config erp.withdrawn_modules): with every module on in the licence, nobody - super
| admin too - has it in the menu, by address, on the app, on Permissions,
| on Settings -> Licence or in the school assistant. What was uploaded stays stored.
*/

beforeEach(function () {
    // As shipped; tests/Pest.php switches it on for the module's own tests.
    config(['erp.withdrawn_modules' => LicenseModules::WITHDRAWN]);

    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $user = fn (string $code, string $scope) => User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope])->id,
    ]);
    $this->super = $user('super_admin', 'system');
    $this->teacher = $user('teacher', 'staff');
    $this->parent = $user('parent', 'parent');
});

$isGone = fn (string $ability) => Str::startsWith($ability, ['smartclass.', 'elibrary.', 'games.', 'quiz.']);

it('gives nobody a Smart class ability', function () use ($isGone) {
    foreach ([$this->super, $this->teacher, $this->parent] as $user) {
        expect(array_filter(Abilities::for($user), $isGone))->toBe([])
            ->and(array_column(app(SmartClassModules::class)->forUser($user), 'code'))->toBe([]);
    }
});

it('has no menu entry and opens no Smart class page, for the super admin too', function () {
    $html = $this->actingAs($this->super)->get(route('dashboard'))->assertOk()->getContent();

    foreach ([
        'smartclass.elibrary', 'smartclass.elibrary.manage', 'reports.elibrary', 'settings.elibrary',
        'smartclass.games', 'smartclass.games.manage', 'smartclass.quiz', 'reports.games', 'settings.games',
    ] as $route) {
        expect($html)->not->toContain('href="'.route($route).'"');
        $this->get(route($route))->assertForbidden();
    }

    expect($html)->not->toContain('<span class="flex-1">Smart class</span>');
});

it('is off on the app: not in the modules list, and its calls say the module is off', function () {
    Sanctum::actingAs($this->teacher, ['*']);

    expect($this->getJson('/api/v1/smart-class/modules')->assertOk()->json('data.modules.*.code'))->toBe([]);

    foreach (['/api/v1/elibrary/home', '/api/v1/games/home'] as $address) {
        $this->getJson($address)->assertForbidden()
            ->assertJsonPath('code', 'module_disabled')
            ->assertJsonPath('details.module', 'smart_class');
    }
});

it('has no tick on Permissions, on either tab, for staff or parents', function () use ($isGone) {
    foreach ([true, false] as $forParents) {
        $catalogue = Abilities::catalogue($forParents);
        $rows = collect([$catalogue, AppCatalogue::app($catalogue, $forParents)])->flatMap(fn (array $groups) => collect($groups)->flatten(1));

        expect($rows->pluck('ability')->filter($isGone)->all())->toBe([])
            ->and($rows->pluck('hint')->filter(fn (?string $hint) => preg_match('/\b(Smart class|E-library|Games|Quiz)\b/', (string) $hint) === 1)->all())->toBe([]);
    }
});

it('is not on Settings -> Licence or among the school assistant\'s questions', function () {
    expect(LicenseModules::offered())->toContain('library', 'gallery')->not->toContain('smart_class', 'smart_elibrary', 'smart_games', 'smart_quiz')
        ->and(app(SmartClass::class)->questions())->toBe([])
        ->and(collect(app(HelpLibrary::class)->articles())
            ->filter(fn (array $article) => str_starts_with($article['file'], 'smart-class') && $article['ability'] !== '' && ! LicenseModules::isOff($article['ability'], []))
            ->pluck('title')->all())->toBe([]);

    Livewire::actingAs($this->super)->test(Licence::class)
        ->assertSee('Gallery')
        ->assertDontSee('Smart class');
});
