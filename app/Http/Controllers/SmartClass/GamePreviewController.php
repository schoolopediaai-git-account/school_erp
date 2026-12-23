<?php

namespace App\Http\Controllers\SmartClass;

use App\Http\Controllers\Controller;
use App\Models\SmartClass\Game;
use App\Services\SmartClass\GameFiles;
use App\Support\Context\SchoolContext;
use App\Support\SmartClass\GamePreviewToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * A game's web Preview on Manage Games (docs/design/smart-class-games-plan.md
 * 9.2a, 9.3). The game is code from outside the school, so it is treated as
 * untrusted:
 *
 *  - The route runs with no session, no cookies, no sign-in and no CSRF (the
 *    web group is taken off): the token in the address (GamePreviewToken) is
 *    the only proof. A wrong, old or someone-else's token is a 404.
 *  - Only files from the game's own unpacked folder are sent, through
 *    GameFiles::filePath() (the safe join) with the fixed MIME type of
 *    GameFiles::mimeFor() (null: 404) and nosniff. Nothing is ever run here.
 *  - The Content-Security-Policy starts with `sandbox allow-scripts`: even
 *    opened straight in a tab, the page has an opaque origin, cannot reach
 *    the ERP's cookies or pages, cannot connect anywhere, cannot post a form.
 *  - The start page gets a small SchoolGame stub at the top of <head>: the
 *    school's name and logo, and start()/finish() that only tell the Manage
 *    page (postMessage) so it can show "Score: x / y".
 */
class GamePreviewController extends Controller
{
    /** The sites a game may load scripts, styles and fonts from (GameZip::ALLOWED_HOSTS). */
    private const SCRIPT_HOSTS = 'https://cdnjs.cloudflare.com https://cdn.jsdelivr.net https://unpkg.com';

    /** A logo bigger than this is left out of the stub (the game falls back to its own header). */
    private const LOGO_MAX_BYTES = 300 * 1024;

    public function __invoke(Request $request, string $token, GameFiles $files, SchoolContext $context, ?string $path = null): Response|BinaryFileResponse|RedirectResponse
    {
        $game = GamePreviewToken::resolve($token);
        abort_if($game === null, 404);

        // The start page always opens at its own address, so the names it
        // uses for its pictures and sounds (relative to it) are found.
        if ($path === null || $path === '') {
            return redirect()->to(self::url($token, $game->entry_path))
                ->withHeaders(self::headers($request));
        }

        if (GameFiles::mimeFor($path) === null) {
            abort(404);
        }

        $absolute = $files->filePath($game, $path);
        abort_if($absolute === null, 404);

        $mime = (string) GameFiles::mimeFor($path);
        $headers = ['Content-Type' => $mime] + self::headers($request);

        if (ltrim(rawurldecode($path), '/') === $game->entry_path) {
            $html = (string) file_get_contents($absolute);

            return response(self::inject($html, self::stub($game, $context, $request)), 200, $headers);
        }

        return response()->file($absolute, $headers);
    }

    /** The Preview address of one file of the game. */
    public static function url(string $token, string $relative): string
    {
        $encoded = implode('/', array_map('rawurlencode', explode('/', $relative)));

        return route('smartclass.games.preview', ['token' => $token]).'/'.$encoded;
    }

    /**
     * Every Preview answer's headers (plan 9.2a, 9.3).
     *
     * @return array<string, string>
     */
    public static function headers(Request $request): array
    {
        // 'self' plus the site's own address: a sandboxed page has an opaque
        // origin, and not every browser lets 'self' stand for the site then.
        $self = "'self' ".$request->getSchemeAndHttpHost();

        return [
            'Content-Security-Policy' => implode('; ', [
                'sandbox allow-scripts',
                "default-src {$self} 'unsafe-inline' data: blob:",
                "script-src {$self} 'unsafe-inline' 'unsafe-eval' ".self::SCRIPT_HOSTS,
                "style-src {$self} 'unsafe-inline' https://fonts.googleapis.com",
                "font-src {$self} data: https://fonts.gstatic.com",
                "img-src {$self} data: blob:",
                "media-src {$self} data: blob:",
                "connect-src 'none'",
                "form-action 'none'",
                "frame-src 'none'",
                "child-src 'none'",
                "worker-src 'none'",
                "object-src 'none'",
                "base-uri 'none'",
                "frame-ancestors 'self'",
            ]),
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, max-age=300',
            // The page's origin is opaque, so its own fonts and module
            // scripts come back cross-origin. These are the game's own files,
            // behind the token, sent with no cookie: nothing private.
            'Access-Control-Allow-Origin' => '*',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ];
    }

    /** The SchoolGame stub, first thing in <head> (or as near the top as the page allows). */
    public static function inject(string $html, string $script): string
    {
        $tag = '<script>'.$script.'</script>';

        foreach (['#<head\b[^>]*>#i', '#<html\b[^>]*>#i', '#<!doctype\b[^>]*>#i'] as $pattern) {
            if (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE) === 1) {
                $at = (int) $m[0][1] + strlen($m[0][0]);

                return substr($html, 0, $at).$tag.substr($html, $at);
            }
        }

        return $tag.$html;
    }

    /**
     * window.SchoolGame for the Preview: the school's name and logo (a data:
     * picture), no student, and start()/finish() that only post a message
     * to the Manage page - {type: 'school-game', event, score, max, stars}.
     */
    public static function stub(Game $game, SchoolContext $context, Request $request): string
    {
        $school = $context->school();
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

        $data = json_encode([
            'school' => ['name' => (string) ($school->name ?? 'Schoolopedia'), 'logo' => self::logo($context)],
            'student' => ['name' => ''],
        ], $flags);
        $origin = json_encode($request->getSchemeAndHttpHost(), $flags);
        $gameId = (int) $game->id;

        return <<<JS
(function(){var g={$data};var o={$origin};function n(v){v=Number(v);return isFinite(v)?v:null}function p(m){m.type='school-game';m.game={$gameId};try{window.parent.postMessage(m,o)}catch(e){}}g.start=function(){p({event:'start'})};g.finish=function(r){r=r||{};p({event:'finish',score:n(r.score),max:n(r.max),stars:n(r.stars)})};window.SchoolGame=g;})();
JS;
    }

    /** The school logo as a data: picture, or null (none, missing, too big). */
    private static function logo(SchoolContext $context): ?string
    {
        $school = $context->school();

        if ($school === null || $school->logo_path === null) {
            return null;
        }

        try {
            $disk = Storage::disk($school->logo_disk ?: 'local');

            if (! $disk->exists($school->logo_path) || $disk->size($school->logo_path) > self::LOGO_MAX_BYTES) {
                return null;
            }

            $bytes = (string) $disk->get($school->logo_path);
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

            if (! in_array($mime, ['image/webp', 'image/png', 'image/jpeg', 'image/gif'], true)) {
                return null;
            }

            return 'data:'.$mime.';base64,'.base64_encode($bytes);
        } catch (Throwable) {
            return null;
        }
    }

    /** Used by tests and the Manage page: the start page's Preview address for this person. */
    public static function entryUrl(Game $game, string $token): string
    {
        return self::url($token, $game->entry_path);
    }
}
