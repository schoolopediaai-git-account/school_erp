<?php

use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\GamePlay;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\SmartClass\GameCatalogue;
use App\Services\SmartClass\GamePlays;
use App\Support\Access\Abilities;
use App\Support\Access\GamesScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\SmartClass\SmartClassModules;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Who may play and manage games, what the catalogue counts, Games "Coming
| soon" or ready, and saving a play (docs/design/smart-class-games-plan.md
| 7 Q1, Q6, Q9, 8, 9.2). canRead() and readableGames() must agree.
|
| E-library classes V (on) and IX (switched off). Mathematics of V has
| chapter Fractions with topic Adding; Story Books is general.
| The parent's child is student 501; student 502 is someone else's.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 11:00'));

    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);
    $this->student = User::factory()->create(['role_id' => $role('student', 'student')->id]);
    $this->parent = User::factory()->create(['role_id' => $role('parent', 'parent')->id]);

    $parentId = $this->parent->id;
    $parents = Mockery::mock(ParentScope::class)->makePartial();
    $parents->shouldReceive('childIds')->andReturnUsing(fn (?User $u) => $u?->id === $parentId ? [501] : null);
    $this->app->instance(ParentScope::class, $parents);
    $this->app->forgetInstance(GamesScope::class);
    app(RoleAbilities::class)->forget();

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 5]);
    $this->nine = ElibraryClass::factory()->create(['name' => 'Class IX', 'sort_order' => 9, 'is_active' => false]);
    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $nineMaths = Subject::factory()->inClass($this->nine)->create(['name' => 'Mathematics']);
    $this->stories = Subject::factory()->general()->create(['name' => 'Story Books']);
    $this->chapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'name' => 'Fractions']);
    $this->topic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Adding']);
    $offTopic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'is_active' => false]);
    $nineTopic = Topic::factory()->create(['chapter_id' => Chapter::factory()->create(['subject_id' => $nineMaths->id])->id]);

    $this->games = [
        'topic' => Game::factory()->onTopic($this->topic)->create(),
        'whole' => Game::factory()->wholeChapter($this->chapter)->create(),
        'story' => Game::factory()->create(['subject_id' => $this->stories->id]),
        'noParents' => Game::factory()->onTopic($this->topic)->readers(parents: false)->create(),
        'noStudents' => Game::factory()->onTopic($this->topic)->readers(students: false)->create(),
        'off' => Game::factory()->onTopic($this->topic)->inactive()->create(),
        'offTopic' => Game::factory()->onTopic($offTopic)->create(),
        'offClass' => Game::factory()->onTopic($nineTopic)->create(),
    ];

    $this->scope = app(GamesScope::class);
});

/** The games a person may play, asked one by one and in SQL - the two must agree. */
function gamesReadable(User $user): array
{
    $scope = app(GamesScope::class);
    $oneByOne = collect(test()->games)->filter(fn (Game $g) => $scope->canRead($user, $g))->keys()->sort()->values()->all();
    $ids = $scope->readableGames(Game::query(), $user)->pluck('id')->all();
    $inSql = collect(test()->games)->filter(fn (Game $g) => in_array($g->id, $ids, true))->keys()->sort()->values()->all();

    expect($inSql)->toBe($oneByOne);

    return $oneByOne;
}

it('lets staff, students and parents play by their own tick, only what is switched on', function () {
    expect(gamesReadable($this->teacher))->toBe(['noParents', 'noStudents', 'story', 'topic', 'whole'])
        ->and(gamesReadable($this->student))->toBe(['noParents', 'story', 'topic', 'whole'])
        ->and(gamesReadable($this->parent))->toBe(['noStudents', 'story', 'topic', 'whole'])
        ->and($this->scope->readAbility($this->parent))->toBe(Abilities::CHILD_GAMES)
        ->and($this->scope->readAbility($this->student))->toBe('games.view')
        ->and($this->scope->tickColumn($this->student))->toBe('for_students');

    $this->games['story']->delete();
    expect($this->scope->canRead($this->teacher, $this->games['story']))->toBeFalse();
});

it('lets only staff with games.manage / games.general manage', function () {
    expect($this->scope->canManageClassBooks($this->admin))->toBeTrue()
        ->and($this->scope->canManageGeneral($this->admin))->toBeTrue()
        ->and($this->scope->canManageGame($this->admin, $this->games['story']))->toBeTrue()
        ->and($this->scope->canManageClassBooks($this->teacher))->toBeFalse()
        ->and($this->scope->canManageAny($this->teacher))->toBeFalse()
        ->and($this->scope->canManageAny($this->parent))->toBeFalse()
        ->and(Abilities::allows($this->admin, 'games.report'))->toBeTrue()
        ->and(in_array('games.manage', Abilities::all(), true))->toBeTrue();
});

it('counts in the catalogue only what the person may play', function () {
    $catalogue = app(GameCatalogue::class);

    expect($catalogue->classes($this->student)->pluck('name')->all())->toBe(['Class V'])
        ->and($catalogue->hasGeneral($this->student))->toBeTrue()
        ->and($catalogue->classBooks($this->student, $this->five->id)->map(fn ($b) => [$b->name, $b->game_count])->all())->toBe([['Mathematics', 3]])
        ->and($catalogue->generalBooks($this->student)->map(fn ($b) => [$b->name, $b->game_count, $b->book_game_count])->all())->toBe([['Story Books', 1, 1]]);

    $chapters = $catalogue->chapters($this->student, $this->maths);
    expect($chapters)->toHaveCount(1)
        ->and($chapters[0]->game_count)->toBe(1)
        ->and($chapters[0]->games_total)->toBe(3)
        ->and($chapters[0]->topics->map(fn ($t) => [$t->name, $t->game_count])->all())->toBe([['Adding', 2]]);

    expect($catalogue->games($this->student, $this->maths->id, $this->chapter->id, $this->topic->id)->pluck('id')->all())
        ->toBe([$this->games['topic']->id, $this->games['noParents']->id])
        ->and($catalogue->countFor($this->student))->toBe(4)
        ->and($catalogue->countForChapter($this->student, $this->chapter))->toBe(1)
        ->and($catalogue->countForTopic($this->parent, $this->topic))->toBe(2)
        ->and($catalogue->playableGame($this->student, $this->games['topic']->id)->id)->toBe($this->games['topic']->id);

    expect(fn () => $catalogue->playableGame($this->student, $this->games['noStudents']->id))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => $catalogue->playableGame($this->student, $this->games['off']->id))
        ->toThrow(ModelNotFoundException::class);
});

it('shows Games as Coming soon until the person has a game to play', function () {
    $modules = fn (User $user) => collect(app(SmartClassModules::class)->forUser($user))->keyBy('code');

    expect($modules($this->student)['games']['status'])->toBe(SmartClassModules::READY)
        ->and($modules($this->student)['games']['badge'])->toBeNull()
        ->and($modules($this->student)['quiz']['status'])->toBe(SmartClassModules::COMING_SOON);

    Game::query()->update(['is_active' => false]);
    $this->app->forgetInstance(SmartClassModules::class);

    expect($modules($this->student)['games']['status'])->toBe(SmartClassModules::COMING_SOON)
        ->and($modules($this->student)['games']['badge'])->toBe('Coming soon');
});

it('saves a parent’s play for their own child, cleaned, and never a staff or student login’s', function () {
    $plays = app(GamePlays::class);
    $game = $this->games['topic'];

    $play = $plays->record($this->parent, $game, 501, ['score' => '12', 'max' => 10, 'stars' => 9, 'started_at' => '2026-11-20T10:55:00+05:30']);

    expect($play)->toBeInstanceOf(GamePlay::class)
        ->and($play->fresh()->score)->toBe('10.00')
        ->and($play->fresh()->max_score)->toBe('10.00')
        ->and($play->fresh()->stars)->toBe(5)
        ->and($play->fresh()->started_at->format('Y-m-d H:i'))->toBe('2026-11-20 10:55')
        ->and($play->fresh()->finished_at->format('Y-m-d H:i'))->toBe('2026-11-20 11:00')
        ->and($play->user_id)->toBe($this->parent->id);

    $odd = $plays->record($this->parent, $game, 501, ['score' => -4, 'max' => 'lots', 'stars' => -1, 'started_at' => '2030-01-01']);
    expect($odd->fresh()->score)->toBe('0.00')
        ->and($odd->fresh()->max_score)->toBeNull()
        ->and($odd->fresh()->stars)->toBe(0)
        ->and($odd->fresh()->started_at)->toBeNull();

    $huge = $plays->record($this->parent, $game, 501, ['score' => 1e12, 'max' => 1e12]);
    expect($huge->fresh()->score)->toBe('999999.99');

    // Staff and student logins: nothing saved.
    expect($plays->record($this->teacher, $game, 501, ['score' => 5]))->toBeNull()
        ->and($plays->record($this->student, $game, 501, ['score' => 5]))->toBeNull()
        ->and($plays->record($this->parent, $game, null, ['score' => 5]))->toBeNull()
        ->and(GamePlay::query()->count())->toBe(3);

    // Someone else's child: 403. A game they may not play: 404.
    expect(fn () => $plays->record($this->parent, $game, 502, ['score' => 5]))
        ->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(403));
    expect(fn () => $plays->record($this->parent, $this->games['noParents'], 501, ['score' => 5]))
        ->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(404));
});

it('keeps at most 100 plays of one game for one student in one day', function () {
    $game = $this->games['topic'];
    GamePlay::factory()->count(99)->create(['game_id' => $game->id, 'student_id' => 501, 'user_id' => $this->parent->id, 'finished_at' => now()->subHour()]);
    // Yesterday's plays do not count.
    GamePlay::factory()->count(5)->create(['game_id' => $game->id, 'student_id' => 501, 'user_id' => $this->parent->id, 'finished_at' => now()->subDay()]);

    $plays = app(GamePlays::class);

    expect($plays->record($this->parent, $game, 501, ['score' => 1]))->toBeInstanceOf(GamePlay::class)
        ->and($plays->record($this->parent, $game, 501, ['score' => 1]))->toBeNull()
        // Another game the same day is its own count.
        ->and($plays->record($this->parent, $this->games['whole'], 501, ['score' => 1]))->toBeInstanceOf(GamePlay::class);

    $this->travel(1)->days();
    expect($plays->record($this->parent, $game, 501, ['score' => 1]))->toBeInstanceOf(GamePlay::class);
});

it('keeps plays of a removed game, and still names the game', function () {
    $play = GamePlay::factory()->create(['game_id' => $this->games['story']->id, 'student_id' => 501, 'user_id' => $this->parent->id]);

    $this->games['story']->delete();

    expect(GamePlay::query()->find($play->id)?->game?->title)->toBe($this->games['story']->title)
        ->and(GamePlay::query()->find($play->id)?->game?->trashed())->toBeTrue();
});
