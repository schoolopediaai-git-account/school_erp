<?php

namespace App\Http\Controllers\SmartClass;

use App\Http\Controllers\Controller;
use App\Models\SmartClass\Game;
use App\Services\SmartClass\GameFiles;
use App\Services\SmartClass\GameManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Manage Games' own look at a game's cover picture
 * (docs/design/smart-class-games-plan.md 9.3) - for whoever may manage that
 * game, switched on or not. Streamed from the private disk as WebP (covers
 * are always made WebP by GameFiles::storeCover).
 */
class GameManageController extends Controller
{
    public function cover(Request $request, int $game, GameManager $manager, GameFiles $files): BinaryFileResponse
    {
        $row = Game::query()->findOrFail($game);
        $manager->assertManagesGame($request->user(), $row);

        $path = $files->coverPath($row);
        abort_if($path === null, 404);

        return response()->file($path, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
