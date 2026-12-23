<?php

use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\GamePlay;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\ElibraryScope;
use App\Support\Access\GamesScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use App\Support\SmartClass\MainNames;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\Sanctum;

/*
| /api/v1/games/* (docs/design/smart-class-games-plan.md 9.4, 9.2a): the
| shapes the Flutter app (agent D) is built against - every list wrapped in
| {"data": [...]}, game_count meanings, sha256 of the exact zip bytes, the
| school's name and logo - and the score: a parent's own child 201, another
| child 403, staff 204. A game one may not play is 404.
|
| E-library class V holds Mathematics (chapter Fractions: one game on the
| whole chapter, two on topic Adding - one of them not for parents); class IX
| holds nothing. Story Books (general) has a game on the book and one on a
| chapter. The parent's child is student 501; 502 is somebody else's.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 11:00'));
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->principal = User::factory()->create(['role_id' => $role('principal')->id]);
    $this->parent = User::factory()->create(['role_id' => $role('parent', 'parent')->id]);
    $this->student = User::factory()->create(['role_id' => $role('student', 'student')->id]);

    $parentId = $this->parent->id;
    $parents = Mockery::mock(ParentScope::class)->makePartial();
    $parents->shouldReceive('childIds')->andReturnUsing(fn (?User $u) => $u?->id === $parentId ? [501] : null);
    $this->app->instance(ParentScope::class, $parents);
    gamesApiForget();

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 5]);
    $this->nine = ElibraryClass::factory()->create(['name' => 'Class IX', 'sort_order' => 9]);
    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $this->chapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '3', 'name' => 'Fractions']);
    $this->topic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Adding']);
    $this->emptyTopic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Taking away']);
    $this->stories = Subject::factory()->general()->create(['name' => 'Story Books']);
    $this->storyChapter = Chapter::factory()->create(['subject_id' => $this->stories->id, 'number' => null, 'name' => 'Animal tales']);

    $this->games = [
        'whole' => Game::factory()->wholeChapter($this->chapter)->create(['title' => 'Fraction race']),
        'topic' => Game::factory()->onTopic($this->topic)->create(['title' => 'Add them up']),
        'staffOnly' => Game::factory()->onTopic($this->topic)->readers(parents: false, students: false)->create(['title' => 'Teacher demo']),
        'story' => Game::factory()->create(['subject_id' => $this->stories->id, 'title' => 'Story quiz']),
        'storyChapter' => Game::factory()->wholeChapter($this->storyChapter)->create(['title' => 'Fox and crow']),
        'off' => Game::factory()->onTopic($this->topic)->inactive()->create(['title' => 'Switched off']),
    ];
});

function gamesApiForget(): void
{
    app()->forgetInstance(ElibraryScope::class);
    app()->forgetInstance(GamesScope::class);
    app(TeachingScope::class)->forget();
    app(RoleAbilities::class)->forget();
    app(MainNames::class)->forget();
}

function gamesSignIn(User $user): void
{
    Sanctum::actingAs($user, Abilities::for($user));
}

function gamesLicenceWithout(string ...$codes): void
{
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, $codes)),
        catalogue: LicenseModules::CODES,
    ));
    gamesApiForget();
}

/** A real zip on the fake disk, the game pointing at it; returns its bytes. */
function gamesStoreZip(Game $game): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'gz');
    $zip = new ZipArchive;
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('index.html', '<!doctype html><title>Game</title><p>Play</p>');
    $zip->close();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    $path = 'smartclass/games/'.str_repeat('a', 39).$game->id.'/game.zip';
    Storage::disk('local')->put($path, $bytes);
    $game->forceFill(['file_path' => $path, 'sha256' => hash('sha256', $bytes), 'file_size' => strlen($bytes)])->save();

    return $bytes;
}

// ------------------------------------------------------------ home, books, chapters

it('gives the home: only classes with a playable game, and has_general', function () {
    gamesSignIn($this->parent);

    $this->getJson('/api/v1/games/home')->assertOk()->assertExactJson(['data' => [
        'classes' => [['id' => $this->five->id, 'name' => 'Class V']],
        'has_general' => true,
    ]]);
});

it('lists class books and general books wrapped in data, with game_count of everything under the book', function () {
    gamesSignIn($this->parent);

    $books = $this->getJson('/api/v1/games/books?class_id='.$this->five->id)->assertOk()->json();
    expect(array_keys($books))->toBe(['data'])
        ->and($books['data'])->toHaveCount(1)
        ->and($books['data'][0])->toMatchArray(['id' => $this->maths->id, 'name' => 'Mathematics', 'game_count' => 2, 'book_game_count' => 0])
        ->and($books['data'][0]['icon_url'])->toContain('/api/v1/games/books/'.$this->maths->id.'/icon');

    $general = $this->getJson('/api/v1/games/books?general=1')->assertOk()->json('data');
    expect($general)->toHaveCount(1)
        ->and($general[0])->toMatchArray(['id' => $this->stories->id, 'game_count' => 2, 'book_game_count' => 1]);

    // Staff see the staff-only game too.
    gamesSignIn($this->principal);
    expect($this->getJson('/api/v1/games/books?class_id='.$this->five->id)->assertOk()->json('data.0.game_count'))->toBe(3);
});

it('answers 422 without a class or general, and 404 for a class that does not exist', function () {
    gamesSignIn($this->parent);

    $this->getJson('/api/v1/games/books')->assertStatus(422);
    $this->getJson('/api/v1/games/books?class_id=999999')->assertNotFound()->assertJson(['code' => 'not_found']);
    // A class with no games: an empty list, still wrapped.
    $this->getJson('/api/v1/games/books?class_id='.$this->nine->id)->assertOk()->assertExactJson(['data' => []]);
});

it('lists a book’s chapters: chapter game_count is the whole chapter only, topics only those with a game', function () {
    gamesSignIn($this->parent);

    $this->getJson('/api/v1/games/books/'.$this->maths->id.'/chapters')->assertOk()->assertExactJson(['data' => [[
        'id' => $this->chapter->id, 'number' => '3', 'name' => 'Fractions', 'label' => 'Ch 3 · Fractions',
        'game_count' => 1, 'games_total' => 2,
        'topics' => [['id' => $this->topic->id, 'name' => 'Adding', 'game_count' => 1]],
    ]]]);

    $this->getJson('/api/v1/games/books/999999/chapters')->assertNotFound();
});

it('serves the book icon under /games, 404 for a book with no playable game', function () {
    gamesSignIn($this->student);

    $this->get('/api/v1/games/books/'.$this->maths->id.'/icon')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $empty = Subject::factory()->inClass($this->five)->create();
    $this->get('/api/v1/games/books/'.$empty->id.'/icon')->assertNotFound();
});

// ------------------------------------------------------------ games

it('lists the games at exactly the level asked, with book, chapter and topic as {id, name}', function () {
    gamesSignIn($this->parent);

    $topic = $this->getJson('/api/v1/games?subject_id='.$this->maths->id.'&chapter_id='.$this->chapter->id.'&topic_id='.$this->topic->id)->assertOk()->json();
    expect(array_keys($topic))->toBe(['data'])
        ->and($topic['data'])->toHaveCount(1)
        ->and($topic['data'][0])->toBe([
            'id' => $this->games['topic']->id,
            'title' => 'Add them up',
            'cover_url' => null,
            'book' => ['id' => $this->maths->id, 'name' => 'Mathematics'],
            'chapter' => ['id' => $this->chapter->id, 'name' => 'Fractions'],
            'topic' => ['id' => $this->topic->id, 'name' => 'Adding'],
            'updated_at' => '2026-11-20T11:00:00+05:30',
        ]);

    expect($this->getJson('/api/v1/games?subject_id='.$this->maths->id.'&chapter_id='.$this->chapter->id)->assertOk()->json('data.*.id'))
        ->toBe([$this->games['whole']->id]);

    $book = $this->getJson('/api/v1/games?subject_id='.$this->stories->id)->assertOk()->json('data');
    expect(array_column($book, 'id'))->toBe([$this->games['story']->id])
        ->and($book[0]['chapter'])->toBeNull()
        ->and($book[0]['topic'])->toBeNull();

    $this->getJson('/api/v1/games')->assertStatus(422);
    $this->getJson('/api/v1/games?subject_id='.$this->maths->id.'&topic_id='.$this->topic->id)->assertStatus(422);
});

it('gives one game to play: zip_url, sha256, file_size, entry_path and the school’s name and logo', function () {
    $game = $this->games['topic'];
    $bytes = gamesStoreZip($game);
    gamesSignIn($this->parent);

    $data = $this->getJson('/api/v1/games/'.$game->id)->assertOk()->json('data');

    expect(array_keys($data))->toBe(['id', 'title', 'cover_url', 'zip_url', 'sha256', 'file_size', 'entry_path', 'school', 'updated_at'])
        ->and($data['id'])->toBe($game->id)
        ->and($data['zip_url'])->toEndWith('/api/v1/games/'.$game->id.'/zip')
        ->and($data['sha256'])->toBe(hash('sha256', $bytes))
        ->and($data['file_size'])->toBe(strlen($bytes))
        ->and($data['entry_path'])->toBe('index.html')
        ->and($data['school'])->toBe(['name' => 'Test School', 'logo_url' => null]);

    // With a logo: the existing /api/v1/sign-in/logo address.
    $this->school->forceFill(['logo_path' => 'logos/school.webp'])->save();
    app(SchoolContext::class)->forget();
    expect($this->getJson('/api/v1/games/'.$game->id)->assertOk()->json('data.school.logo_url'))->toContain('/api/v1/sign-in/logo');
});

it('streams the zip with exactly the bytes sha256 names, as application/zip, private and nosniff', function () {
    $game = $this->games['whole'];
    $bytes = gamesStoreZip($game);
    gamesSignIn($this->student);

    $sha = $this->getJson('/api/v1/games/'.$game->id)->json('data.sha256');
    $response = $this->get('/api/v1/games/'.$game->id.'/zip')->assertOk()
        ->assertHeader('Content-Type', 'application/zip')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $served = $response->streamedContent();
    expect($served)->toBe($bytes)
        ->and(hash('sha256', $served))->toBe($sha)
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

it('serves the cover as a picture, and 404 when the game has none', function () {
    $game = $this->games['topic'];
    gamesSignIn($this->parent);
    $this->get('/api/v1/games/'.$game->id.'/cover')->assertNotFound();

    Storage::disk('local')->put('smartclass/games/covers/2026/11/c.webp', 'RIFF....WEBP');
    $game->forceFill(['cover_path' => 'smartclass/games/covers/2026/11/c.webp'])->save();

    expect($this->getJson('/api/v1/games?subject_id='.$this->maths->id.'&chapter_id='.$this->chapter->id.'&topic_id='.$this->topic->id)->json('data.0.cover_url'))
        ->toContain('/api/v1/games/'.$game->id.'/cover');
    $this->get('/api/v1/games/'.$game->id.'/cover')->assertOk()
        ->assertHeader('Content-Type', 'image/webp')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('answers 404 for a game the person may not play, switched off, removed or unknown', function () {
    gamesStoreZip($this->games['staffOnly']);
    gamesSignIn($this->parent);

    foreach (['', '/zip', '/cover'] as $tail) {
        $this->get('/api/v1/games/'.$this->games['staffOnly']->id.$tail, ['Accept' => 'application/json'])->assertNotFound()->assertJson(['code' => 'not_found']);
    }
    $this->getJson('/api/v1/games/'.$this->games['off']->id)->assertNotFound();
    $this->getJson('/api/v1/games/999999')->assertNotFound();

    $this->games['topic']->delete();
    $this->getJson('/api/v1/games/'.$this->games['topic']->id)->assertNotFound();
    $this->postJson('/api/v1/games/'.$this->games['staffOnly']->id.'/plays', ['student_id' => 501, 'score' => 3])->assertNotFound();
});

// ------------------------------------------------------------ plays

it('saves a parent’s play for their own child: 201 {data: {id}}, numbers clamped', function () {
    gamesSignIn($this->parent);

    $response = $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', [
        'student_id' => 501, 'score' => 12, 'max' => 10, 'stars' => 9, 'started_at' => '2026-11-20T10:05:09',
    ])->assertCreated();

    $play = GamePlay::query()->findOrFail($response->json('data.id'));
    expect($response->json())->toBe(['data' => ['id' => $play->id]])
        ->and($play->student_id)->toBe(501)
        ->and($play->user_id)->toBe($this->parent->id)
        ->and((float) $play->score)->toBe(10.0)
        ->and($play->stars)->toBe(5)
        ->and($play->started_at?->format('Y-m-d H:i:s'))->toBe('2026-11-20 10:05:09');

    // A game that sent no score: still saved.
    $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', ['student_id' => 501])->assertCreated();
});

it('refuses another family’s child with 403, and keeps nothing', function () {
    gamesSignIn($this->parent);

    $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', ['student_id' => 502, 'score' => 5])->assertForbidden();
    expect(GamePlay::query()->count())->toBe(0);
});

it('answers 204 and keeps nothing for staff, a student login, or a parent who sent no child', function () {
    gamesSignIn($this->principal);
    $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', ['student_id' => 501, 'score' => 5])->assertNoContent();

    gamesSignIn($this->student);
    $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', ['score' => 5])->assertNoContent();

    gamesSignIn($this->parent);
    $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', ['score' => 5])->assertNoContent();

    expect(GamePlay::query()->count())->toBe(0);
});

it('validates the play body', function () {
    gamesSignIn($this->parent);

    $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', ['student_id' => 'x', 'score' => 'lots', 'stars' => 2.5, 'started_at' => 'yesterday-ish'])
        ->assertStatus(422);
});

it('throttles the play route to 30 a minute', function () {
    $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->getName() === 'api.games.plays');

    expect($route->gatherMiddleware())->toContain('throttle:30,1');

    gamesSignIn($this->principal);
    foreach (range(1, 30) as $i) {
        $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', [])->assertNoContent();
    }
    $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', [])->assertStatus(429);
});

// ------------------------------------------------------------ licence and abilities

it('answers 403 module_disabled when the licence leaves Games out', function () {
    gamesLicenceWithout('smart_games');
    Sanctum::actingAs($this->principal, ['games.view']);

    $this->getJson('/api/v1/games/home')->assertForbidden()
        ->assertJson(['code' => 'module_disabled', 'details' => ['module' => 'smart_games']]);

    gamesLicenceWithout('smart_class', 'smart_games');
    Sanctum::actingAs($this->parent, ['games.child']);
    $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', ['student_id' => 501])->assertForbidden()
        ->assertJson(['code' => 'module_disabled', 'details' => ['module' => 'smart_class']]);
});

it('answers 403 missing_ability without the right ability on the token or the role', function () {
    Sanctum::actingAs($this->principal, ['dashboard.view']);
    $this->getJson('/api/v1/games/home')->assertForbidden()->assertJson(['code' => 'missing_ability']);

    // A parent's token with games.view: a parent plays with games.child.
    Sanctum::actingAs($this->parent, ['games.view']);
    $this->getJson('/api/v1/games/home')->assertForbidden()->assertJson(['code' => 'missing_ability']);
});

// ------------------------------------------------------------ Games apart from E-library (plan 7a)

it('lets a parent whose role has games.child only - no E-library - play and save a score', function () {
    $role = Role::create(['code' => 'games_parent', 'name' => 'Games parent', 'scope' => 'parent', 'abilities_configured_at' => now()]);
    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'games.child']);
    $gamesParent = User::factory()->create(['role_id' => $role->id]);

    $ids = [$this->parent->id, $gamesParent->id];
    $parents = Mockery::mock(ParentScope::class)->makePartial();
    $parents->shouldReceive('childIds')->andReturnUsing(fn (?User $u) => in_array($u?->id, $ids, true) ? [501] : null);
    $this->app->instance(ParentScope::class, $parents);
    gamesApiForget();

    expect(Abilities::allows($gamesParent, 'elibrary.child'))->toBeFalse();

    gamesSignIn($gamesParent);
    $this->getJson('/api/v1/games/home')->assertOk()->assertJsonPath('data.classes.0.id', $this->five->id);
    $this->getJson('/api/v1/games/'.$this->games['topic']->id)->assertOk();
    $this->postJson('/api/v1/games/'.$this->games['topic']->id.'/plays', ['student_id' => 501, 'score' => 3, 'max' => 5])->assertCreated();

    // ... and the E-library stays shut to them.
    $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters')->assertForbidden();
});

it('keeps Games working with smart_elibrary off and smart_games on', function () {
    gamesLicenceWithout('smart_elibrary');
    gamesSignIn($this->parent);

    $this->getJson('/api/v1/games/home')->assertOk()->assertJsonPath('data.has_general', true);
    $this->getJson('/api/v1/games/books?class_id='.$this->five->id)->assertOk()->assertJsonPath('data.0.id', $this->maths->id);
    $this->getJson('/api/v1/games/books/'.$this->maths->id.'/chapters')->assertOk();
    $this->getJson('/api/v1/games?subject_id='.$this->stories->id)->assertOk()->assertJsonPath('data.0.title', 'Story quiz');
});

it('puts no game counts on the E-library: games open only from Games', function () {
    gamesSignIn($this->parent);

    $chapter = $this->getJson('/api/v1/elibrary/subjects/'.$this->maths->id.'/chapters')->assertOk()->json('data.0');

    expect($chapter)->not->toHaveKey('game_count')
        ->and($chapter['topics'][0])->not->toHaveKey('game_count');
});
