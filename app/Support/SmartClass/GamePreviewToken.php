<?php

namespace App\Support\SmartClass;

use App\Models\SmartClass\Game;
use App\Models\User;
use App\Support\Access\GamesScope;

/**
 * The address of a game's web Preview on Manage Games
 * (docs/design/smart-class-games-plan.md 9.2a, 9.3).
 *
 * The Preview is served with no session and no sign-in (so the game, which
 * comes from outside the school, never runs next to the ERP's cookies). The
 * token in its address is the proof instead: an HMAC-SHA256, keyed with the
 * app key, over the game id, the user id and an expiry 10 minutes ahead (security review, 2026-11-20).
 *
 *   token = base64url("<game>.<user>.<expires>") "." base64url(hmac)
 *
 * resolve() answers the game only while the signature matches (hash_equals),
 * the time has not run out, the game is still there (not removed) and the
 * user who asked may still manage it - a role that lost the tick, or a
 * licence switched off, ends the Preview at once.
 */
class GamePreviewToken
{
    public const MINUTES = 10;

    public static function make(Game $game, User $user, ?int $expires = null): string
    {
        $expires ??= now()->addMinutes(self::MINUTES)->getTimestamp();
        $payload = $game->id.'.'.$user->id.'.'.$expires;

        return self::encode($payload).'.'.self::encode(self::sign($payload));
    }

    public static function resolve(string $token): ?Game
    {
        if (strlen($token) > 300 || substr_count($token, '.') !== 1) {
            return null;
        }

        [$head, $mac] = explode('.', $token, 2);
        $payload = self::decode($head);
        $given = self::decode($mac);

        if ($payload === null || $given === null || ! hash_equals(self::sign($payload), $given)) {
            return null;
        }

        if (preg_match('/^(\d{1,10})\.(\d{1,10})\.(\d{1,12})$/', $payload, $m) !== 1) {
            return null;
        }

        [, $gameId, $userId, $expires] = $m;

        if ((int) $expires < now()->getTimestamp()) {
            return null;
        }

        $game = Game::query()->find((int) $gameId);
        $user = User::query()->find((int) $userId);

        // The same check as every website page (EnsureLoginAllowed): a login
        // blocked, or kept to the phone app, since the token was made gets nothing.
        if ($game === null || ! $user instanceof User || ! $user->canUseWeb() || ! app(GamesScope::class)->canManageGame($user, $game)) {
            return null;
        }

        return $game;
    }

    private static function sign(string $payload): string
    {
        return hash_hmac('sha256', 'game-preview|'.$payload, self::key(), true);
    }

    private static function key(): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return $decoded === false ? $key : $decoded;
        }

        return $key;
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return null;
        }

        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}
