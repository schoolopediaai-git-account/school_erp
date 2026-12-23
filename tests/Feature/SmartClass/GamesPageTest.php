<?php

use App\Livewire\SmartClass\Games\GamesPage;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Livewire\Livewire;

/*
| Smart class -> Games on the website (docs/design/smart-class-games-plan.md
| 7 Q1, 9.3): Coming soon until a game is there for the person, then "Games
| play in the phone app" with a short list; a Manage link for managers;
| nothing plays here.
*/

beforeEach(function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->clerk = User::factory()->create(['role_id' => $role('clerk')->id]);

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();

    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $this->maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);
    $this->chapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '3', 'name' => 'Fractions']);
    $this->topic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Adding fractions']);
});

function gamesPageGame(array $attributes = []): Game
{
    return Game::factory()->create([
        'subject_id' => test()->maths->id,
        'chapter_id' => test()->chapter->id,
        'topic_id' => test()->topic->id,
        'title' => 'Fraction Pizza',
        'for_staff' => true,
        ...$attributes,
    ]);
}

it('stays Coming soon while no game is there for the person', function () {
    gamesPageGame(['for_staff' => false]);

    $this->actingAs($this->clerk)->get(route('smartclass.games'))->assertOk()
        ->assertSee('Games are coming soon. Your school will be told when the first game is added.')
        ->assertSee('data-coming-soon="games"', false)
        ->assertDontSee('Manage Games');

    // A manager also gets the way to Manage Games, even before.
    $this->actingAs($this->admin)->get(route('smartclass.games'))->assertOk()
        ->assertSee('data-coming-soon="games"', false)
        ->assertSee(route('smartclass.games.manage'), false);
});

it('says games play in the app and lists the person’s games once there is one', function () {
    gamesPageGame();
    gamesPageGame(['title' => 'Hidden one', 'is_active' => false]);

    $this->actingAs($this->clerk)->get(route('smartclass.games'))->assertOk()
        ->assertSee('Games play in the phone app')
        ->assertSee('Fraction Pizza')
        ->assertSee('Mathematics')
        ->assertSee('Ch 3 Fractions · Adding fractions')
        ->assertDontSee('Hidden one')
        ->assertDontSee('data-coming-soon="games"', false)
        ->assertDontSee('<iframe', false)
        ->assertDontSee(route('smartclass.games.manage'), false);

    Livewire::actingAs($this->admin)->test(GamesPage::class)
        ->assertSee('Games you can play in the app')
        ->assertSee('Manage Games');
});

it('is 403 with the licence for games off', function () {
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['smart_games'])),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();

    $this->actingAs($this->clerk)->get(route('smartclass.games'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('smartclass.games.manage'))->assertForbidden();
});
