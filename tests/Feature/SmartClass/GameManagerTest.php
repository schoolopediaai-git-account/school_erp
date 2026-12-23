<?php

use App\Exceptions\DomainRefusal;
use App\Models\GameSetting;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Notifications\GameAdded;
use App\Services\SmartClass\ElibraryManager;
use App\Services\SmartClass\GameFiles;
use App\Services\SmartClass\GameManager;
use App\Support\Access\Abilities;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Manage Games, the service (docs/design/smart-class-games-plan.md 7, 9.2):
| uploading game zips to a place in the E-library tree, the place rules, the
| "who can play it" ticks, the files kept (zip + unpacked copy), and the
| "new game" notification sent once.
|
| E-library class V: Mathematics with chapter 3 Fractions and its topic
| Adding fractions. Story Books is a general book. The admin manages both
| kinds (shipped defaults); "Games desk" has games.general only; a teacher
| none.
*/

if (! function_exists('gameUpload')) {
    /** An uploaded game zip holding a clean index.html with this <title>, plus $more files. */
    function gameUpload(string $name = 'pizza.zip', ?string $title = 'Fraction Pizza', array $more = []): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'gu').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $head = $title === null ? '' : "<title>{$title}</title>";
        $zip->addFromString('pizza/index.html', "<!DOCTYPE html><html><head>{$head}</head><body><canvas></canvas><script>requestAnimationFrame(()=>{});</script></body></html>");
        $zip->addFromString('pizza/img/slice.png', 'png');

        foreach ($more as $file => $bytes) {
            $zip->addFromString($file, $bytes);
        }

        $zip->close();

        return new UploadedFile($path, $name, 'application/zip', null, true);
    }
}

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();

    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);
    $this->student = User::factory()->create(['role_id' => $role('student', 'student')->id]);
    $this->parent = User::factory()->create(['role_id' => $role('parent', 'parent')->id]);

    $desk = $role('games_desk');
    $desk->forceFill(['abilities_configured_at' => now()])->save();

    foreach (['games.view', 'games.general'] as $ability) {
        RoleAbility::query()->create(['role_id' => $desk->id, 'ability' => $ability]);
    }

    $this->desk = User::factory()->create(['role_id' => $desk->id]);

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $this->stories = Subject::factory()->general()->create(['name' => 'Story Books']);
    $this->chapter = Chapter::factory()->create(['subject_id' => $this->maths->id, 'number' => '3', 'name' => 'Fractions']);
    $this->topic = Topic::factory()->create(['chapter_id' => $this->chapter->id, 'name' => 'Adding fractions']);
    $this->otherChapter = Chapter::factory()->create(['subject_id' => Subject::factory()->inClass($this->five)->create()->id]);

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->manager = app(GameManager::class);
    $this->all = ['for_staff' => true, 'for_parents' => true, 'for_students' => true];
    $this->onTopic = ['subject_id' => $this->maths->id, 'chapter_id' => $this->chapter->id, 'topic_id' => $this->topic->id];
});

it('uploads a game zip to a topic, keeps the zip and an unpacked copy, and names it from <title>', function () {
    $games = $this->manager->upload($this->admin, $this->onTopic, [['file' => gameUpload(), 'title' => '']], $this->all);

    /** @var Game $game */
    $game = $games->sole();
    $files = app(GameFiles::class);

    expect($game->title)->toBe('Fraction Pizza')
        ->and($game->entry_path)->toBe('pizza/index.html')
        ->and($game->file_count)->toBe(2)
        ->and($game->original_name)->toBe('pizza.zip')
        ->and($game->file_path)->toMatch('#^smartclass/games/[A-Za-z0-9]{40}/game\.zip$#')
        ->and(strlen($game->sha256))->toBe(64)
        ->and($game->uploaded_by)->toBe($this->admin->id)
        ->and($files->zipPath($game))->not->toBeNull()
        ->and($files->filePath($game, 'pizza/index.html'))->not->toBeNull()
        ->and($files->filePath($game, 'pizza/img/slice.png'))->not->toBeNull()
        // The safe join never leaves the game's own files/ folder.
        ->and($files->filePath($game, '../game.zip'))->toBeNull()
        ->and($files->filePath($game, 'pizza/../../game.zip'))->toBeNull()
        ->and($files->filePath($game, '%2e%2e/game.zip'))->toBeNull()
        ->and($files->filePath($game, 'pizza/missing.png'))->toBeNull()
        ->and($files->filePath($game, 'C:/Windows/win.ini'))->toBeNull();
});

it('takes the typed name first, then <title>, then the file name', function () {
    $games = $this->manager->upload($this->admin, $this->onTopic, [
        ['file' => gameUpload('a.zip'), 'title' => '  My own name  '],
        ['file' => gameUpload('b.zip'), 'title' => null],
        ['file' => gameUpload('Shapes Quest.zip', null), 'title' => ''],
    ], $this->all);

    expect($games->pluck('title')->all())->toBe(['My own name', 'Fraction Pizza', 'Shapes Quest'])
        ->and($games->pluck('sort_order')->all())->toBe([1, 2, 3]);
});

it('keeps the place rules: a class book needs a chapter of its own; a general book may sit on the book', function () {
    $zip = fn () => [['file' => gameUpload(), 'title' => 'G']];

    expect(fn () => $this->manager->upload($this->admin, ['subject_id' => $this->maths->id], $zip(), $this->all))
        ->toThrow(DomainRefusal::class, 'Choose a chapter of Mathematics.');
    expect(fn () => $this->manager->upload($this->admin, ['subject_id' => $this->maths->id, 'chapter_id' => $this->otherChapter->id], $zip(), $this->all))
        ->toThrow(DomainRefusal::class, 'Choose a chapter of Mathematics.');
    expect(fn () => $this->manager->upload($this->admin, ['subject_id' => $this->stories->id, 'topic_id' => $this->topic->id], $zip(), $this->all))
        ->toThrow(DomainRefusal::class, 'A topic needs its chapter.');

    $whole = $this->manager->upload($this->admin, ['subject_id' => $this->maths->id, 'chapter_id' => $this->chapter->id], $zip(), $this->all)->sole();
    $shelf = $this->manager->upload($this->admin, ['subject_id' => $this->stories->id], $zip(), $this->all)->sole();

    expect($whole->isWholeChapter())->toBeTrue()
        ->and($shelf->isGeneral())->toBeTrue()
        ->and($shelf->chapter_id)->toBeNull();
});

it('needs games.manage for class books and games.general for general books', function () {
    $zip = fn () => [['file' => gameUpload(), 'title' => 'G']];

    expect(fn () => $this->manager->upload($this->teacher, $this->onTopic, $zip(), $this->all))
        ->toThrow(DomainRefusal::class, 'not allowed to add games to class books');
    expect(fn () => $this->manager->upload($this->desk, $this->onTopic, $zip(), $this->all))
        ->toThrow(DomainRefusal::class, 'not allowed to add games to class books');

    $game = $this->manager->upload($this->desk, ['subject_id' => $this->stories->id], $zip(), $this->all)->sole();

    // The general-books desk cannot touch a class book's game.
    $classGame = Game::factory()->onTopic($this->topic)->create();
    expect(fn () => $this->manager->removeGame($this->desk, $classGame))->toThrow(HttpException::class);

    $this->manager->removeGame($this->desk, $game);
    expect(Game::query()->find($game->id))->toBeNull()
        ->and(Game::withTrashed()->find($game->id))->not->toBeNull()
        // Removed keeps the files, so the report still names it.
        ->and(app(GameFiles::class)->zipPath(Game::withTrashed()->findOrFail($game->id)))->not->toBeNull();
});

it('needs at least one tick, at most 10 zips, and refuses the whole set when one zip is wrong', function () {
    expect(fn () => $this->manager->upload($this->admin, $this->onTopic, [['file' => gameUpload(), 'title' => 'G']], ['for_staff' => false, 'for_parents' => false, 'for_students' => false]))
        ->toThrow(DomainRefusal::class, 'Tick at least one');

    $eleven = array_map(fn () => ['file' => gameUpload(), 'title' => 'G'], range(1, 11));
    expect(fn () => $this->manager->upload($this->admin, $this->onTopic, $eleven, $this->all))
        ->toThrow(DomainRefusal::class, 'Up to 10 game zips');

    expect(fn () => $this->manager->upload($this->admin, $this->onTopic, [
        ['file' => gameUpload('good.zip'), 'title' => 'Good'],
        ['file' => gameUpload('bad.zip', 'Bad', ['pizza/notes.pdf' => '%PDF-1.4']), 'title' => 'Bad'],
    ], $this->all))->toThrow(DomainRefusal::class, 'notes.pdf');

    expect(Game::withTrashed()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('smartclass/games'))->toBe([]);
});

it('tells players once: on upload, by their tick, never the uploader, and not again on a switch', function () {
    $game = $this->manager->upload($this->admin, $this->onTopic, [['file' => gameUpload(), 'title' => '']], [
        'for_staff' => true, 'for_parents' => false, 'for_students' => true,
    ])->sole();

    expect($game->fresh()->notified_at)->not->toBeNull();

    Notification::assertSentTo($this->teacher, GameAdded::class, fn (GameAdded $n) => $n->body() === 'Mathematics · Class V · Ch 3 Fractions · Adding fractions: Fraction Pizza (game)'
        && $n->ids() === ['subject_id' => $this->maths->id, 'class_id' => $this->five->id, 'chapter_id' => $this->chapter->id, 'topic_id' => $this->topic->id]);
    Notification::assertSentTo($this->student, GameAdded::class);
    Notification::assertNotSentTo($this->parent, GameAdded::class);
    Notification::assertNotSentTo($this->admin, GameAdded::class);

    $this->manager->setActive($this->admin, $game, false);
    $this->manager->setActive($this->admin, $game, true);

    Notification::assertSentToTimes($this->teacher, GameAdded::class, 1);
});

it('tells nobody about a game saved switched off, until it is first switched on', function () {
    $game = $this->manager->upload($this->admin, $this->onTopic, [['file' => gameUpload(), 'title' => 'Later']], [...$this->all, 'is_active' => false])->sole();

    Notification::assertNothingSent();
    expect($game->fresh()->notified_at)->toBeNull();

    $this->manager->setActive($this->admin, $game, true);

    Notification::assertSentToTimes($this->teacher, GameAdded::class, 1);
    Notification::assertSentTo($this->parent, GameAdded::class);
});

it('changes the name, ticks, cover and place; replaces the file; moves', function () {
    [$a, $b] = $this->manager->upload($this->admin, $this->onTopic, [
        ['file' => gameUpload('a.zip'), 'title' => 'A'],
        ['file' => gameUpload('b.zip'), 'title' => 'B'],
    ], $this->all)->all();
    $oldZip = $a->file_path;

    $cover = UploadedFile::fake()->image('cover.png', 1200, 900);
    $this->manager->updateGame($this->admin, $a, ['title' => 'Pizza Party', 'for_staff' => true, 'for_parents' => false, 'for_students' => true,
        'subject_id' => $this->maths->id, 'chapter_id' => $this->chapter->id, 'topic_id' => null], $cover);

    $a->refresh();
    expect($a->title)->toBe('Pizza Party')
        ->and($a->for_parents)->toBeFalse()
        ->and($a->topic_id)->toBeNull()
        ->and($a->cover_path)->toEndWith('.webp')
        ->and(app(GameFiles::class)->coverPath($a))->not->toBeNull();

    expect(fn () => $this->manager->updateGame($this->admin, $a, ['title' => ' ', ...$this->all]))->toThrow(DomainRefusal::class, 'needs a name');

    $this->manager->replaceFile($this->admin, $a, gameUpload('new.zip', 'New title'));
    $a->refresh();
    expect($a->title)->toBe('Pizza Party')
        ->and($a->original_name)->toBe('new.zip')
        ->and($a->file_path)->not->toBe($oldZip)
        ->and(Storage::disk('local')->exists($oldZip))->toBeFalse();

    $this->manager->moveGame($this->admin, $b->fresh(), -1);
    expect($b->fresh()->sort_order)->toBe(2);

    $c = $this->manager->upload($this->admin, $this->onTopic, [['file' => gameUpload('c.zip'), 'title' => 'C']], $this->all)->sole();
    $this->manager->moveGame($this->admin, $c, -1);
    expect($c->fresh()->sort_order)->toBe(1)->and($b->fresh()->sort_order)->toBe(2);
});

it('checks every zip against the Games setting', function () {
    GameSetting::current()->forceFill(['max_game_mb' => 1])->save();

    expect(app(GameFiles::class)->maxLabel())->toBe('1 MB');
    expect(fn () => $this->manager->upload($this->admin, $this->onTopic, [['file' => gameUpload('big.zip', 'Big', ['pizza/img/big.png' => random_bytes(1100 * 1024)]), 'title' => '']], $this->all))
        ->toThrow(DomainRefusal::class, 'A game file can be at most 1 MB');
});

it('keeps Manage E-library from removing a chapter or topic that still has games', function () {
    Game::factory()->onTopic($this->topic)->create();

    $elibrary = app(ElibraryManager::class);

    expect(fn () => $elibrary->removeTopic($this->admin, $this->topic))->toThrow(DomainRefusal::class, 'This topic still has 1 game.');

    Game::query()->delete();
    $elibrary->removeTopic($this->admin, $this->topic);
    expect(Topic::query()->find($this->topic->id))->toBeNull();

    Game::factory()->wholeChapter($this->otherChapter)->count(2)->create();
    expect(fn () => $elibrary->removeChapter($this->admin, $this->otherChapter))->toThrow(DomainRefusal::class, 'This chapter still has 2 games.');
});

// ------------------------------------------------- Games apart from E-library (plan 7a)

it('lets a role with only games.manage - no E-library tick - open Manage Games and upload, also with smart_elibrary off', function () {
    $role = Role::create(['code' => 'games_only', 'name' => 'Games only', 'scope' => 'staff', 'abilities_configured_at' => now()]);
    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'games.manage']);
    $gamesOnly = User::factory()->create(['role_id' => $role->id]);
    app(RoleAbilities::class)->forget();

    expect(collect(Abilities::for($gamesOnly))->filter(fn ($a) => str_starts_with($a, 'elibrary.'))->all())->toBe([]);

    $this->actingAs($gamesOnly)->get(route('smartclass.games.manage'))->assertOk();
    $this->actingAs($gamesOnly)->get(route('smartclass.elibrary.manage'))->assertForbidden();
    $this->manager->upload($gamesOnly, $this->onTopic, [['file' => gameUpload(), 'title' => '']], $this->all);

    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['smart_elibrary'])),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();

    $this->actingAs($gamesOnly)->get(route('smartclass.games.manage'))->assertOk();
    $this->manager->upload($gamesOnly, $this->onTopic, [['file' => gameUpload('b.zip'), 'title' => 'Second']], $this->all);

    expect(Game::query()->where('uploaded_by', $gamesOnly->id)->count())->toBe(2);
});
