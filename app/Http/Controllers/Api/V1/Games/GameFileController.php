<?php

namespace App\Http\Controllers\Api\V1\Games;

use App\Http\Controllers\Api\V1\Games\Concerns\ReadsGames;
use App\Http\Controllers\Controller;
use App\Models\SmartClass\Game;
use App\Services\SmartClass\GameCatalogue;
use App\Services\SmartClass\GameFiles;
use App\Services\SmartClass\SubjectIcons;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * A game's zip, its cover and a book's picture for the app
 * (docs/design/smart-class-games-plan.md 9.2a, 9.4), by Bearer token. A
 * game the person may not play is 404, the same as one that never existed.
 *
 * Files are only ever streamed, with a fixed MIME type and
 * X-Content-Type-Options: nosniff - never run, never sniffed.
 */
class GameFileController extends Controller
{
    use ReadsGames;

    public function __construct(
        private readonly GameCatalogue $catalogue,
        private readonly GameFiles $files,
    ) {}

    /**
     * GET /games/{game}/zip - the zip exactly as it was stored (its SHA-256
     * is the game's sha256), application/zip, as a download.
     */
    public function zip(Request $request, int $game): BinaryFileResponse
    {
        $found = $this->catalogue->playableGame($this->player($request), $game);
        $path = $this->files->zipPath($found);

        if ($path === null || ! is_file($path)) {
            throw (new ModelNotFoundException)->setModel(Game::class, [$game]);
        }

        $response = new BinaryFileResponse($path, 200, ['Content-Type' => 'application/zip'], false);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'game-'.$found->id.'.zip');
        $response->headers->set('Cache-Control', 'private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /** GET /games/{game}/cover - the cover picture (WebP), or 404 when it has none. */
    public function cover(Request $request, int $game): BinaryFileResponse
    {
        $found = $this->catalogue->playableGame($this->player($request), $game);
        $path = $this->files->coverPath($found);
        $mime = $found->cover_path ? GameFiles::mimeFor($found->cover_path) : null;

        if ($path === null || $mime === null || ! is_file($path)) {
            throw (new ModelNotFoundException)->setModel(Game::class, [$game]);
        }

        $response = new BinaryFileResponse($path, 200, ['Content-Type' => $mime], false);
        $response->headers->set('Cache-Control', 'private, max-age=3600');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * GET /games/books/{subject}/icon - the book's picture (its logo, or the
     * flat book in its colour), for a book that holds a game this person
     * may play. The same picture as the E-library's, under /games so a
     * player without the E-library gets it too.
     */
    public function bookIcon(Request $request, int $subject, SubjectIcons $icons): BinaryFileResponse
    {
        $book = $this->playableBook($this->player($request), $subject);
        $image = $icons->imageFor($book);

        $response = new BinaryFileResponse($image['path'], 200, ['Content-Type' => $image['type']], false, null, true);
        $response->headers->set('Cache-Control', 'private, max-age=86400');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->isNotModified($request);

        return $response;
    }
}
