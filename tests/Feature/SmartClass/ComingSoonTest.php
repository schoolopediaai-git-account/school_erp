<?php

use App\Livewire\SmartClass\ComingSoon;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\LoginControlService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use App\Support\SmartClass\SmartClassModules;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Livewire\Livewire;

/*
| Games and Quiz "Coming soon" (docs/design/smart-class-elibrary-plan.md
| 11.0; E10.1-E10.4): with the licence on and the tick given, the sidebar
| shows the entry as a link with a "Coming soon" badge and the page shows
| only the message; with the licence or the tick off, neither shows.
| SmartClassModules gives the same answer to the sidebar, the page and the
| app.
*/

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
    $this->clerk = User::factory()->create(['role_id' => $role('clerk')->id]);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->parent = User::factory()->create(['role_id' => $role('parent', 'parent')->id]);
});

function comingSoonLicenceWithout(string ...$codes): void
{
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, $codes)),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();
}

it('gives each sub-module with its status, words and route', function () {
    expect(app(SmartClassModules::class)->forUser($this->clerk))->toBe([
        ['code' => 'elibrary', 'label' => 'E-library', 'status' => 'ready', 'badge' => null, 'message' => null, 'route' => 'smartclass.elibrary'],
        ['code' => 'games', 'label' => 'Games', 'status' => 'coming_soon', 'badge' => 'Coming soon',
            'message' => 'Games are coming soon. Your school will be told when the first game is added.', 'route' => 'smartclass.games'],
        ['code' => 'quiz', 'label' => 'Quiz', 'status' => 'coming_soon', 'badge' => 'Coming soon',
            'message' => 'Quiz is coming soon. Your school will be told when the first quiz is added.', 'route' => 'smartclass.quiz'],
    ]);

    // A parent reads with the .child abilities (the app).
    expect(collect(app(SmartClassModules::class)->forUser($this->parent))->pluck('code')->all())->toBe(['elibrary', 'games', 'quiz'])
        ->and(app(SmartClassModules::class)->forUser(null))->toBe([]);
});

it('draws Games and Quiz as links with a Coming soon badge, and opens the message page', function () {
    $html = $this->actingAs($this->clerk)->get(route('dashboard'))->assertOk()->getContent();

    expect($html)->toContain('href="'.route('smartclass.games').'"')
        ->toContain('href="'.route('smartclass.quiz').'"')
        ->toContain('data-coming-soon="games"')
        ->toContain('data-coming-soon="quiz"');

    $this->get(route('smartclass.games'))->assertOk()
        ->assertSee('Games are coming soon. Your school will be told when the first game is added.')
        ->assertSee('data-coming-soon="games"', false);

    $this->get(route('smartclass.quiz'))->assertOk()
        ->assertSee('Quiz is coming soon. Your school will be told when the first quiz is added.');
});

it('shows nothing of Games when its licence code or smart_class is off', function (string $code) {
    comingSoonLicenceWithout($code);

    $html = $this->actingAs($this->clerk)->get(route('dashboard'))->assertOk()->getContent();

    expect($html)->not->toContain('data-coming-soon="games"')
        ->and($html)->not->toContain('href="'.route('smartclass.games').'"')
        ->and(collect(app(SmartClassModules::class)->forUser($this->clerk))->pluck('code')->all())->not->toContain('games');

    $this->get(route('smartclass.games'))->assertForbidden();
})->with(['smart_games', 'smart_class']);

it('keeps Quiz when only Games is off on the licence', function () {
    comingSoonLicenceWithout('smart_games');

    expect(collect(app(SmartClassModules::class)->forUser($this->clerk))->pluck('code')->all())->toBe(['elibrary', 'quiz']);
    $this->actingAs($this->clerk)->get(route('smartclass.quiz'))->assertOk();
});

it('shows nothing of Quiz to someone whose tick is taken away', function () {
    app(LoginControlService::class)->setAbility($this->clerk, 'quiz.view', false, $this->admin);
    app(RoleAbilities::class)->forget();

    $html = $this->actingAs($this->clerk)->get(route('dashboard'))->assertOk()->getContent();

    expect($html)->not->toContain('data-coming-soon="quiz"')
        ->and($html)->toContain('data-coming-soon="games"')
        ->and(collect(app(SmartClassModules::class)->forUser($this->clerk))->pluck('code')->all())->toBe(['elibrary', 'games']);

    $this->get(route('smartclass.quiz'))->assertForbidden();
});

it('has no buttons on the Coming soon page', function () {
    $this->actingAs($this->clerk);

    Livewire::test(ComingSoon::class, ['module' => 'games'])
        ->assertSee('Coming soon')
        ->assertDontSeeHtml('<button');
});
