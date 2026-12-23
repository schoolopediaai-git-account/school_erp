<?php

namespace App\Services\SmartClass;

use App\Models\Enrollment;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\GamePlay;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports -> Game report (docs/design/smart-class-games-plan.md 7 Q6, 8,
 * 9.4): the students of one class (and section) on this session's roll, and
 * how each played the games - plays, best and last score, best stars, last
 * played - with "Not played" for a student with none. One student's full
 * history, newest first, for the drawer. A removed game keeps its plays and
 * is named "<title> (removed)".
 *
 * Two databases: the students are read from the main one, then their plays
 * from the Smart class one by student_id IN (...) - never a join across the
 * two. A teacher sees only the class-sections they teach (TeachingScope;
 * every other staff role sees every class).
 *
 * The screen and the Excel file both read here, so they never disagree.
 */
class GameReport
{
    /** Shown in IST on screen and in the file. */
    public const TIME_FORMAT = 'd M Y h:i A';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly TeachingScope $teaching,
    ) {}

    /**
     * Every game for the Game filter, removed ones too, by title -
     * id => "Title" or "Title (removed)".
     *
     * @return array<int, string>
     */
    public function gameOptions(): array
    {
        return Game::withTrashed()
            ->orderBy('title')
            ->orderBy('id')
            ->get(['id', 'title', 'deleted_at'])
            ->mapWithKeys(fn (Game $game) => [$game->id => self::gameName($game)])
            ->all();
    }

    /** "Fractions quiz", or "Fractions quiz (removed)" for a removed game. */
    public static function gameName(?Game $game): string
    {
        if ($game === null) {
            return __('(removed)');
        }

        return $game->trashed() ? $game->title.' '.__('(removed)') : $game->title;
    }

    /** The first day the report looks at by default: the start of this session, else the 1st of this month. */
    public function defaultFrom(): string
    {
        return $this->context->session()?->starts_on?->toDateString() ?? now()->startOfMonth()->toDateString();
    }

    /**
     * The class (and section) on this session's roll, in roll order - no roll
     * number last - then by first name. A teacher only gets the sections
     * they teach.
     *
     * @return Collection<int, Enrollment>
     */
    public function students(User $for, int $classId, ?int $sectionId): Collection
    {
        return Enrollment::query()
            ->tap(fn ($q) => $this->teaching->onEnrollments($q, $for))
            ->with(['student', 'section'])
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $classId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->where('status', 'ACTIVE')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [
                $e->roll_no === null || $e->roll_no === '' ? 1 : 0,
                (int) $e->roll_no,
                (string) $e->student?->first_name,
            ])
            ->values();
    }

    /**
     * One line a student: plays, best score, last score, best stars, last
     * played. A student with no plays in the range has plays 0 ("Not played").
     *
     * "Best" is the play with the highest share of its max (8/10 beats
     * 15/20); a play with a score and no max is only compared by score with
     * others like it, after every play that has a max.
     *
     * @param  Collection<int, Enrollment>  $students
     * @param  array{game_id?: ?int, from?: ?string, to?: ?string}  $filters
     * @return array<int, array{plays: int, best: ?string, last: ?string, stars: ?int, last_played: ?Carbon}> by student id
     */
    public function stats(Collection $students, array $filters): array
    {
        $ids = $students->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $stats = [];

        foreach ($ids as $id) {
            $stats[$id] = ['plays' => 0, 'best' => null, 'last' => null, 'stars' => null, 'last_played' => null];
        }

        if ($ids === []) {
            return $stats;
        }

        $plays = $this->plays($filters)
            ->whereIn('student_id', $ids)
            ->orderBy('finished_at')
            ->orderBy('id')
            ->get(['id', 'student_id', 'score', 'max_score', 'stars', 'finished_at']);

        foreach ($plays->groupBy('student_id') as $studentId => $own) {
            /** @var Collection<int, GamePlay> $own */
            $last = $own->last();
            $best = $own->filter(fn (GamePlay $p) => $p->score !== null)
                ->sortByDesc(fn (GamePlay $p) => self::rank($p))
                ->first();

            $stats[(int) $studentId] = [
                'plays' => $own->count(),
                'best' => $best ? self::score($best) : null,
                'last' => $last ? self::score($last) : null,
                'stars' => $own->max('stars') === null ? null : (int) $own->max('stars'),
                'last_played' => $last?->finished_at,
            ];
        }

        return $stats;
    }

    /**
     * Every play of one student, newest first, with its game (removed ones
     * too). The whole history - not narrowed by the report's filters.
     *
     * @return Collection<int, GamePlay>
     */
    public function history(int $studentId): Collection
    {
        return GamePlay::query()
            ->with('game')
            ->where('student_id', $studentId)
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->get();
    }

    /** Whether a student is one this person may open in the report (their class and section on this session's roll). */
    public function allowsStudent(User $for, int $classId, ?int $sectionId, int $studentId): bool
    {
        return $this->students($for, $classId, $sectionId)->contains(fn (Enrollment $e) => (int) $e->student_id === $studentId);
    }

    /** "8/10", "7.5/10", "8" (no max) - or null without a score. */
    public static function score(GamePlay $play): ?string
    {
        if ($play->score === null) {
            return null;
        }

        $score = self::trim((string) $play->score);

        return $play->max_score === null ? $score : $score.'/'.self::trim((string) $play->max_score);
    }

    /** IST, "20 Nov 2026 10:05 AM". */
    public static function when(?Carbon $at): string
    {
        return $at === null ? '' : $at->copy()->timezone((string) config('app.timezone'))->format(self::TIME_FORMAT);
    }

    /**
     * The workbook: one line a student, then every play of those students in
     * the range.
     *
     * @param  Collection<int, Enrollment>  $students
     * @param  array{game_id?: ?int, from?: ?string, to?: ?string}  $filters
     */
    public function download(Collection $students, array $filters, string $fileName): StreamedResponse
    {
        return response()->streamDownload(
            fn () => $this->writeWorkbook('php://output', $students, $filters),
            $fileName,
            ['Content-Type' => Sheet::MIME],
        );
    }

    /**
     * @param  Collection<int, Enrollment>  $students
     * @param  array{game_id?: ?int, from?: ?string, to?: ?string}  $filters
     */
    public function writeWorkbook(string $target, Collection $students, array $filters): void
    {
        $stats = $this->stats($students, $filters);

        $rows = $students->map(function (Enrollment $e) use ($stats) {
            $s = $stats[(int) $e->student_id] ?? ['plays' => 0, 'best' => null, 'last' => null, 'stars' => null, 'last_played' => null];
            $played = $s['plays'] > 0;

            return [
                $e->roll_no,
                $e->student?->admission_no,
                $e->student?->fullName(),
                $e->section?->name,
                $s['plays'],
                $played ? ($s['best'] ?? __('No score from this game')) : __('Not played'),
                $played ? ($s['last'] ?? __('No score from this game')) : __('Not played'),
                $s['stars'],
                $played ? self::when($s['last_played']) : '',
            ];
        })->all();

        $names = $students->mapWithKeys(fn (Enrollment $e) => [(int) $e->student_id => [$e->roll_no, $e->student?->fullName()]]);
        $ids = $names->keys()->all();

        $every = $ids === [] ? collect() : $this->plays($filters)
            ->with('game')
            ->whereIn('student_id', $ids)
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->get();

        $playRows = $every->map(fn (GamePlay $p) => [
            self::when($p->finished_at),
            $names[$p->student_id][0] ?? null,
            $names[$p->student_id][1] ?? null,
            self::gameName($p->game),
            self::score($p) ?? __('No score from this game'),
            $p->stars,
        ])->all();

        // Names and titles are typed by people (a game title from claude.ai):
        // never let one start a formula in Excel.
        $rows = array_map(self::plainRow(...), $rows);
        $playRows = array_map(self::plainRow(...), $playRows);

        Sheet::writeBook($target, [
            ['name' => __('Students'), 'headings' => [
                __('Roll no'), __('Adm. no'), __('Student'), __('Section'), __('Plays'), __('Best score'),
                __('Last score'), __('Best stars'), __('Last played'),
            ], 'rows' => $rows, 'widths' => [3 => 28, 9 => 22]],
            ['name' => __('Every play'), 'headings' => [
                __('Played on'), __('Roll no'), __('Student'), __('Game'), __('Score'), __('Stars'),
            ], 'rows' => $playRows, 'widths' => [1 => 22, 3 => 28, 4 => 32]],
        ], letterhead: true);
    }

    /**
     * Plays in the range (IST days, both ends included), of one game or all.
     *
     * @param  array{game_id?: ?int, from?: ?string, to?: ?string}  $filters
     * @return Builder<GamePlay>
     */
    private function plays(array $filters): Builder
    {
        return GamePlay::query()
            ->when($filters['game_id'] ?? null, fn ($q, $id) => $q->where('game_id', (int) $id))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('finished_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('finished_at', '<=', Carbon::parse($to)->endOfDay()));
    }

    /** @return array{0: int, 1: float} plays with a max first, then by share or by score */
    private static function rank(GamePlay $play): array
    {
        $score = (float) $play->score;
        $max = $play->max_score === null ? null : (float) $play->max_score;

        return $max !== null && $max > 0 ? [1, $score / $max] : [0, $score];
    }

    /** "8.00" -> "8", "7.50" -> "7.5". */
    /**
     * A text cell that starts with = + - @, a tab or a line break would be
     * read as a formula by Excel (formula injection): it is written with an
     * apostrophe in front, as plain text. Numbers and empty cells stay.
     *
     * @param  list<mixed>  $row
     * @return list<mixed>
     */
    public static function plainRow(array $row): array
    {
        return array_map(
            fn ($value) => is_string($value) && preg_match('/^[=+\-@	
]/', $value) === 1 ? "'".$value : $value,
            $row,
        );
    }

    private static function trim(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}
