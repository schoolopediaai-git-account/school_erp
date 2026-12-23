<?php

namespace App\Services\SmartClass;

use App\Models\SmartClass\Game;
use App\Models\SmartClass\GamePlay;
use App\Models\User;
use App\Support\Access\GamesScope;
use App\Support\Access\ParentScope;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Saving a finished play for the Game report
 * (docs/design/smart-class-games-plan.md 7 Q6, 8.1, 9.2). The app sends
 * what the game gave SchoolGame.finish({score, max, stars}).
 *
 *  - A play is saved for a student only: a parent playing as the chosen
 *    child (student_id must be one of their children - another child is
 *    403). Staff plays are never saved, and a student login is not linked to
 *    a student row, so its plays are not saved either: both answer null.
 *  - The game must be one the person may play (404 otherwise).
 *  - Numbers are cleaned, never refused: below 0 is 0, above what the
 *    column holds is the most it holds, a score above the max is the max,
 *    stars are 0 to 5, and what is not a number is "no score". started_at in
 *    the future or not a date is dropped.
 *  - Every play is its own row (owner, 8.1). finished_at is now (IST).
 *  - At most MAX_PER_DAY plays of one game are kept for one student in one
 *    day; more answer null (not saved), so a game calling finish() in a
 *    loop cannot flood the report.
 */
class GamePlays
{
    /** The most a decimal(8,2) column holds. */
    public const MAX_NUMBER = 999999.99;

    /** The most plays kept for one student on one game in one day (security review, 2026-11-20). */
    public const MAX_PER_DAY = 100;

    public function __construct(
        private readonly GamesScope $scope,
        private readonly ParentScope $parents,
    ) {}

    /**
     * @param  array{score?: mixed, max?: mixed, stars?: mixed, started_at?: mixed}  $result
     */
    public function record(User $by, Game $game, ?int $studentId, array $result): ?GamePlay
    {
        abort_unless($this->scope->canRead($by, $game), 404);

        if ($this->scope->audience($by) !== GamesScope::PARENT || $studentId === null) {
            return null;
        }

        abort_unless(in_array($studentId, $this->parents->childIds($by) ?? [], true), 403, __('This child is not yours.'));

        $today = GamePlay::query()
            ->where('game_id', $game->id)
            ->where('student_id', $studentId)
            ->whereBetween('finished_at', [now()->startOfDay(), now()->endOfDay()])
            ->count();

        if ($today >= self::MAX_PER_DAY) {
            return null;
        }

        $max = self::number($result['max'] ?? null);
        $score = self::number($result['score'] ?? null);

        if ($score !== null && $max !== null && $score > $max) {
            $score = $max;
        }

        return GamePlay::query()->create([
            'game_id' => $game->id,
            'student_id' => $studentId,
            'user_id' => $by->id,
            'score' => $score,
            'max_score' => $max,
            'stars' => self::stars($result['stars'] ?? null),
            'started_at' => self::startedAt($result['started_at'] ?? null),
            'finished_at' => now(),
        ]);
    }

    /** A number between 0 and MAX_NUMBER, two places - or null when it is not a number. */
    public static function number(mixed $value): ?float
    {
        if (is_bool($value) || ! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        if (is_nan($number) || is_infinite($number)) {
            return null;
        }

        return round(min(max($number, 0.0), self::MAX_NUMBER), 2);
    }

    /** Stars as a whole number 0 to 5 - or null when not a number. */
    public static function stars(mixed $value): ?int
    {
        $number = self::number($value);

        return $number === null ? null : (int) min(GamePlay::MAX_STARS, (int) round($number));
    }

    /** When play began, read in IST; null when missing, not a date, or in the future. */
    public static function startedAt(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $at = Carbon::parse($value)->setTimezone((string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }

        return $at->isAfter(now()) ? null : $at;
    }
}
