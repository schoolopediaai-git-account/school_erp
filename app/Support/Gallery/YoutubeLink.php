<?php

namespace App\Support\Gallery;

/**
 * A YouTube link pasted into a Gallery video post
 * (docs/design/gallery-plan.md 9): finds the 11-character video id in every
 * usual shape of link, and builds the watch and thumbnail links back from it.
 *
 * Understood: youtube.com/watch?v=ID (any order of extra parameters),
 * youtu.be/ID, youtube.com/shorts/ID, youtube.com/embed/ID, youtube.com/v/ID,
 * youtube.com/live/ID, the m., www. and music. hosts, youtube-nocookie.com,
 * with or without https://. Anything else - another site, a channel or
 * playlist link, a broken id - gives null.
 */
final class YoutubeLink
{
    private const ID = '/^[A-Za-z0-9_-]{11}$/';

    private const HOSTS = [
        'youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com',
        'youtube-nocookie.com', 'www.youtube-nocookie.com',
    ];

    private const SHORT_HOSTS = ['youtu.be', 'www.youtu.be'];

    private const PATH_PREFIXES = ['shorts', 'embed', 'v', 'live', 'e'];

    public static function videoId(string $url): ?string
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 500) {
            return null;
        }

        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.ltrim($url, '/');
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $segments = array_values(array_filter(explode('/', $parts['path'] ?? ''), fn ($s) => $s !== ''));

        if (in_array($host, self::SHORT_HOSTS, true)) {
            return self::clean($segments[0] ?? null);
        }

        if (! in_array($host, self::HOSTS, true)) {
            return null;
        }

        if (($segments[0] ?? null) === 'watch') {
            parse_str($parts['query'] ?? '', $query);

            return self::clean(is_string($query['v'] ?? null) ? $query['v'] : null);
        }

        if (isset($segments[0], $segments[1]) && in_array(strtolower($segments[0]), self::PATH_PREFIXES, true)) {
            return self::clean($segments[1]);
        }

        return null;
    }

    public static function thumbnailUrl(string $id): string
    {
        return 'https://i.ytimg.com/vi/'.rawurlencode($id).'/hqdefault.jpg';
    }

    public static function watchUrl(string $id): string
    {
        return 'https://www.youtube.com/watch?v='.rawurlencode($id);
    }

    private static function clean(?string $id): ?string
    {
        return $id !== null && preg_match(self::ID, $id) ? $id : null;
    }
}
