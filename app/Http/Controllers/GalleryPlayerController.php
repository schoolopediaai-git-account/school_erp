<?php

namespace App\Http\Controllers;

use App\Models\Gallery\GalleryMedia;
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
 * the page. An MP4 post plays from the same address with its own page
 * (file()), so the app has one player for both. The app drives the player through `window.galleryPlayer` and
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

    /** An MP4: only while its post shows, and only with the token the API gave. */
    public function file(Request $request, int $media, string $token): Response
    {
        $video = GalleryMedia::query()->with('post')->find($media);

        abort_unless($video !== null
            && $video->isMp4()
            && hash_equals($video->playerToken(), $token)
            && $video->post !== null
            && ! $video->post->trashed()
            && ! $video->post->isEnded(), 404);

        $url = (string) $video->url();
        $parts = parse_url($url);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        return response()
            ->view('gallery.player-file', [
                'url' => $url,
                'muted' => $request->boolean('mute'),
                'start' => max(0, (int) $request->query('start', 0)),
            ])
            ->withHeaders([
                'Referrer-Policy' => 'strict-origin-when-cross-origin',
                'Content-Security-Policy' => implode('; ', [
                    "default-src 'none'",
                    "script-src 'unsafe-inline'",
                    "style-src 'unsafe-inline'",
                    // A link may lead on to another address of its own site.
                    'media-src '.($video->isLink() ? 'https:' : $origin),
                    "base-uri 'none'",
                    "form-action 'none'",
                ]),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, max-age=600',
            ]);
    }
}
