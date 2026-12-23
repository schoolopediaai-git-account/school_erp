<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page the mobile app plays a Gallery YouTube video in (gallery-plan.md
 * §5, owner 2026-11-26).
 *
 * YouTube refuses its player inside an app's web view unless the request
 * names a real embedding site (error 153, "API Client Identity"). Played
 * from this page, the player is embedded by the school's own domain, the
 * way any website embeds a video, so YouTube plays it.
 *
 * The page holds nothing of the school's: no session, no cookie, no
 * sign-in (the route takes the web group off). The video id is checked by
 * the route (11 letters, digits, "-" or "_") and is the only thing put in
 * the page. The app drives the player through `window.galleryPlayer` and
 * hears it on the `GalleryPlayer` channel; the page draws no controls.
 */
class GalleryPlayerController extends Controller
{
    public function __invoke(Request $request, string $video): Response
    {
        $start = max(0, (int) $request->query('start', 0));

        return response()
            ->view('gallery.player', [
                'video' => $video,
                'muted' => $request->boolean('mute'),
                'start' => $start,
            ])
            ->withHeaders([
                // YouTube reads the embedding site from the Referer: send the
                // school's origin, never the full address.
                'Referrer-Policy' => 'strict-origin-when-cross-origin',
                'Content-Security-Policy' => implode('; ', [
                    "default-src 'none'",
                    "script-src 'unsafe-inline' https://www.youtube.com https://s.ytimg.com",
                    'frame-src https://www.youtube.com https://www.youtube-nocookie.com',
                    "style-src 'unsafe-inline'",
                    'img-src https://i.ytimg.com',
                    "base-uri 'none'",
                    "form-action 'none'",
                ]),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'public, max-age=3600',
            ]);
    }
}
