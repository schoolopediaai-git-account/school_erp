<?php

use App\Http\Controllers\SmartClass\GamePreviewController;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\Subject;
use App\Models\User;
use App\Services\SmartClass\GameManager;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\SmartClass\GamePreviewToken;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;

/*
| A game's web Preview (docs/design/smart-class-games-plan.md 9.2a, 9.3):
| served with no session from a signed address, only the game's own files,
| with a sandboxing CSP, nosniff and no cookie - and the SchoolGame stub put
| at the top of the start page's <head>.
*/

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();

    $school = School::create(['name' => 'Green Valley School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);

    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);
    $chapter = Chapter::factory()->create(['subject_id' => $maths->id, 'name' => 'Fractions']);

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();

    $path = tempnam(sys_get_temp_dir(), 'gp');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('pizza/index.html', '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Pizza</title></head><body><img src="img/slice.png"><script>requestAnimationFrame(()=>{});</script></body></html>');
    $zip->addFromString('pizza/img/slice.png', "\x89PNG\r\n\x1a\nfake");
    $zip->addFromString('pizza/game.js', 'let score = 3;');
    $zip->close();
    $file = UploadedFile::fake()->createWithContent('pizza.zip', (string) file_get_contents($path));
    @unlink($path);

    $place = ['subject_id' => $maths->id, 'chapter_id' => $chapter->id, 'topic_id' => null];
    $readers = ['for_staff' => true, 'for_parents' => true, 'for_students' => true];
    $this->game = app(GameManager::class)->upload($this->admin, $place, [['file' => $file, 'title' => '']], $readers)->sole();
    $this->token = GamePreviewToken::make($this->game, $this->admin);
});

function previewUrl(string $token, string $path = ''): string
{
    return route('smartclass.games.preview', ['token' => $token]).($path === '' ? '' : '/'.$path);
}

it('sends the start page with the SchoolGame stub first in <head>, a sandboxing CSP and no cookie', function () {
    // Signed out on purpose: the Preview needs no session.
    $response = $this->get(previewUrl($this->token, 'pizza/index.html'))->assertOk();

    $csp = (string) $response->headers->get('Content-Security-Policy');
    expect($csp)->toStartWith('sandbox allow-scripts;')
        ->toContain("connect-src 'none'")
        ->toContain("form-action 'none'")
        ->toContain("frame-ancestors 'self'")
        // The same walls as the app's game CSP (frames, workers, plugins).
        ->toContain("frame-src 'none'")
        ->toContain("child-src 'none'")
        ->toContain("worker-src 'none'")
        ->toContain("object-src 'none'")
        ->toContain('https://cdnjs.cloudflare.com')
        ->toContain('https://fonts.gstatic.com');

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Content-Type', 'text/html; charset=utf-8')
        ->assertHeaderMissing('Set-Cookie');
    expect((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=300')
        ->and($response->headers->getCookies())->toBe([]);

    $html = $response->getContent();
    expect($html)->toContain('<head><script>(function(){var g={"school":{"name":"Green Valley School","logo":null}')
        ->toContain('window.SchoolGame=g')
        ->toContain("type='school-game'")
        ->toContain('<title>Pizza</title>');
});

it('opens the start page from the bare address', function () {
    $this->get(previewUrl($this->token))->assertRedirect(previewUrl($this->token, 'pizza/index.html'));
});

it('sends the game’s other files untouched, with their own type', function () {
    $this->get(previewUrl($this->token, 'pizza/img/slice.png'))->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeaderMissing('Set-Cookie');

    $js = $this->get(previewUrl($this->token, 'pizza/game.js'))->assertOk()
        ->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
    expect(file_get_contents($js->baseResponse->getFile()->getPathname()))->toBe('let score = 3;');
});

it('is a 404 for an old, broken or tampered token', function () {
    $old = GamePreviewToken::make($this->game, $this->admin, now()->subMinute()->getTimestamp());
    $this->get(previewUrl($old, 'pizza/index.html'))->assertNotFound();

    $this->get(previewUrl('abc.def', 'pizza/index.html'))->assertNotFound();

    // Another game id under the same signature.
    [$head, $mac] = explode('.', $this->token);
    $payload = base64_decode(strtr($head, '-_', '+/'));
    $other = preg_replace('/^\d+/', (string) ($this->game->id + 1), $payload);
    $forged = rtrim(strtr(base64_encode($other), '+/', '-_'), '=').'.'.$mac;
    $this->get(previewUrl($forged, 'pizza/index.html'))->assertNotFound();

    expect(GamePreviewToken::resolve($this->token)?->id)->toBe($this->game->id)
        ->and(GamePreviewToken::resolve($forged))->toBeNull()
        ->and(GamePreviewToken::resolve($old))->toBeNull();
});

it('lives 10 minutes, and is a 404 once the login is blocked or kept to the phone app', function () {
    expect(GamePreviewToken::MINUTES)->toBe(10);

    $this->travel(11)->minutes();
    $this->get(previewUrl($this->token, 'pizza/index.html'))->assertNotFound();
    $this->travelBack();

    $fresh = GamePreviewToken::make($this->game, $this->admin);
    $this->get(previewUrl($fresh, 'pizza/index.html'))->assertOk();

    $this->admin->forceFill(['web_access' => false])->save();
    $this->get(previewUrl($fresh, 'pizza/index.html'))->assertNotFound();

    $this->admin->forceFill(['web_access' => true, 'blocked_at' => now()])->save();
    $this->get(previewUrl($fresh, 'pizza/index.html'))->assertNotFound();
    expect(GamePreviewToken::resolve($fresh))->toBeNull();
});

it('is a 404 once the game is removed, or for somebody who may not manage it', function () {
    $teacherToken = GamePreviewToken::make($this->game, $this->teacher);
    $this->get(previewUrl($teacherToken, 'pizza/index.html'))->assertNotFound();

    $this->game->delete();
    $this->get(previewUrl($this->token, 'pizza/index.html'))->assertNotFound();
});

it('never leaves the game’s own files, and sends no file kind outside the list', function () {
    foreach (['../game.zip', 'pizza/../../game.zip', '%2e%2e/game.zip', '..%2fgame.zip', 'pizza/missing.png', 'C:/Windows/win.ini'] as $path) {
        $this->get(previewUrl($this->token, $path))->assertNotFound();
    }

    // A kind GameFiles::mimeFor() does not know is never sent, even if it were there.
    Storage::disk('local')->put(dirname($this->game->file_path).'/files/pizza/notes.txt', 'hello');
    $this->get(previewUrl($this->token, 'pizza/notes.txt'))->assertNotFound();
    Storage::disk('local')->put(dirname($this->game->file_path).'/files/pizza/x.php', '<?php echo 1;');
    $this->get(previewUrl($this->token, 'pizza/x.php'))->assertNotFound();
});

it('puts the stub as high as the page allows', function () {
    expect(GamePreviewController::inject('<html><head><title>x</title></head></html>', 'S'))->toBe('<html><head><script>S</script><title>x</title></head></html>')
        ->and(GamePreviewController::inject('<!DOCTYPE html><html lang="en"><body></body></html>', 'S'))->toBe('<!DOCTYPE html><html lang="en"><script>S</script><body></body></html>')
        ->and(GamePreviewController::inject('<div>hi</div>', 'S'))->toBe('<script>S</script><div>hi</div>');
});

it('runs without the session, cookie and CSRF middleware', function () {
    $route = app('router')->getRoutes()->getByName('smartclass.games.preview');
    $middleware = app('router')->gatherRouteMiddleware($route);

    expect($middleware)->not->toContain(StartSession::class)
        ->not->toContain(EncryptCookies::class)
        ->not->toContain(AddQueuedCookiesToResponse::class)
        ->not->toContain(ValidateCsrfToken::class);

    // An ordinary web page does set a cookie (XSRF-TOKEN), so "no cookie" above means something.
    expect($this->get(route('login'))->headers->getCookies())->not->toBe([]);
});

it('still keeps to the licence: refused when it is not valid, 404 with Games switched off', function () {
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['smart_games'])),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();
    $this->get(previewUrl($this->token, 'pizza/index.html'))->assertNotFound();

    License::fake(new LicenseState(reason: 'expired'));
    app(RoleAbilities::class)->forget();
    $response = $this->get(previewUrl($this->token, 'pizza/index.html'));
    expect($response->status())->not->toBe(200)
        ->and((string) $response->getContent())->not->toContain('SchoolGame');
});
