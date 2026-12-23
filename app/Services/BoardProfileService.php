<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\BoardProfileVersion;
use App\Models\Exam;
use App\Models\ReportCardTemplate;
use App\Models\Result;
use App\Models\ResultSetupExam;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Context\SessionDates;
use App\Support\Exams\BoardRules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Board profiles (M01-05, ADR-019): the one writer of board_profile_versions
 * and of a class's board, and the resolver the result engine asks.
 *
 * A class follows its own board if it has one, else the school's (School
 * details). What that board means for a result is the version in effect on
 * the result's date - the last day of its last exam - so a circular that
 * changes the scheme from 1 April changes results made after it, and none
 * made before. A version a result was made on is locked; a change is a new
 * version from a day.
 */
class BoardProfileService
{
    public const MANAGE = 'settings.board';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $catalogue,
    ) {}

    /** The board a class follows: its own, else the school's. */
    public function boardFor(SchoolClass $class): ?int
    {
        return $class->board_id ?: $this->context->school()?->board_id;
    }

    /** The rules a class's result is made on, on a day - null when the board has none yet. */
    public function versionFor(SchoolClass $class, Carbon $on): ?BoardProfileVersion
    {
        $board = $this->boardFor($class);

        if (! $board) {
            return null;
        }

        return BoardProfileVersion::query()
            ->where('board_id', $board)
            ->whereDate('effective_from', '<=', $on->toDateString())
            ->latestFirst()
            ->first();
    }

    /**
     * The boards this school's classes follow - the school's first - each
     * with its versions, newest first.
     *
     * @return Collection<int, array{id: int, name: string, school: bool, classes: Collection<int, SchoolClass>, versions: Collection<int, BoardProfileVersion>}>
     */
    public function boards(): Collection
    {
        $school = $this->context->school()?->board_id;
        $classes = SchoolClass::query()->ordered()->get();
        $versions = BoardProfileVersion::query()->withCount('results')->latestFirst()->get()->groupBy('board_id');

        $ids = collect([$school])
            ->merge($classes->pluck('board_id'))
            ->merge($versions->keys())
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        return $ids->map(fn (int $id) => [
            'id' => $id,
            'name' => $this->catalogue->label($id) ?? __('Board'),
            'school' => $id === (int) $school,
            'classes' => $classes->filter(fn ($c) => (int) ($c->board_id ?: $school) === $id)->values(),
            'versions' => $versions->get($id, collect())->values(),
        ]);
    }

    /** Start a board's rules from one of the shipped starting points. */
    public function createFromTemplate(string $key, int $boardId, string $from, ?User $user = null): BoardProfileVersion
    {
        $template = BoardRules::templates()[$key] ?? throw DomainRefusal::forField('template', __('Pick a starting point.'));

        return $this->save([
            'board' => $boardId,
            'effective_from' => $from,
            'reference' => $template['reference'],
            'rules' => $template['rules'],
        ], null, $user);
    }

    /**
     * Start a version, or change one nobody's result has used yet.
     *
     * @param  array{board?: mixed, effective_from?: mixed, reference?: mixed, rules?: mixed}  $data
     */
    public function save(array $data, ?BoardProfileVersion $version = null, ?User $user = null): BoardProfileVersion
    {
        if ($version?->isLocked()) {
            throw new DomainRefusal(__('Results have been made on this version, so it cannot change. Start a new version from the day the change applies.'));
        }

        $board = (int) ($version?->board_id ?? $data['board'] ?? 0);

        if (! in_array($board, $this->catalogue->idsOf('board'), true)) {
            throw DomainRefusal::forField('board', __('Choose the board.'));
        }

        // An empty day would parse as today; ask for one instead.
        $from = trim((string) ($data['effective_from'] ?? '')) === ''
            ? null
            : rescue(fn () => Carbon::parse((string) $data['effective_from'])->startOfDay(), null, false);

        if (! $from) {
            throw DomainRefusal::forField('effective_from', __('Give the day these rules start from.'));
        }

        $taken = BoardProfileVersion::query()
            ->where('board_id', $board)
            ->whereDate('effective_from', $from->toDateString())
            ->when($version, fn ($q) => $q->whereKeyNot($version->id))
            ->exists();

        if ($taken) {
            throw DomainRefusal::forField('effective_from', __('This board already has rules from :date.', ['date' => $from->format('d/m/Y')]));
        }

        // Results already made on this board were decided by the rules of
        // their day; a version reaching back over them would re-decide them.
        $decided = $this->decidedUntil($board);

        if ($decided && $from->lte($decided) && (! $version || ! $from->equalTo($version->effective_from))) {
            throw DomainRefusal::forField('effective_from', __('Results up to :date were made on the earlier rules. New rules start after that day.', ['date' => $decided->format('d/m/Y')]));
        }

        $rules = BoardRules::normalise(is_array($data['rules'] ?? null) ? $data['rules'] : ($version?->rules ?? []));

        if ($rules['report_card_design'] && ! ReportCardTemplate::query()->whereKey($rules['report_card_design'])->exists()) {
            $rules['report_card_design'] = null;
        }

        $values = [
            'board_id' => $board,
            'effective_from' => $from->toDateString(),
            'reference' => mb_substr(trim((string) ($data['reference'] ?? $version?->reference ?? '')), 0, 200) ?: null,
            'rules' => $rules,
        ];

        if ($version) {
            $version->update($values);

            return $version->fresh();
        }

        return BoardProfileVersion::create($values + ['created_by' => $user?->id]);
    }

    /** The same rules again, from a later day - to change what a locked version said. */
    public function newVersionFrom(BoardProfileVersion $version, string $from, ?User $user = null): BoardProfileVersion
    {
        $day = rescue(fn () => Carbon::parse($from), null, false);

        if (! $day || $day->lte($version->effective_from)) {
            throw DomainRefusal::forField('new_from', __('A new version starts after :date.', ['date' => $version->effective_from->format('d/m/Y')]));
        }

        return $this->save([
            'board' => $version->board_id,
            'effective_from' => $day->toDateString(),
            'reference' => null,
            'rules' => $version->rules,
        ], null, $user);
    }

    public function delete(BoardProfileVersion $version): void
    {
        if ($version->isLocked() || $version->results()->exists()) {
            throw new DomainRefusal(__('Results have been made on this version, so it stays.'));
        }

        $version->delete();
    }

    /** A result has been made on it: from now on it reads as it is. */
    public function lock(BoardProfileVersion $version): void
    {
        if (! $version->isLocked()) {
            $version->update(['locked_at' => now()]);
        }
    }

    /** A class that follows another board than the school - or the school's again (null). */
    public function setClassBoard(SchoolClass $class, ?int $boardId): void
    {
        if ($boardId !== null && ! in_array($boardId, $this->catalogue->idsOf('board'), true)) {
            throw DomainRefusal::forField('board', __('Choose a board from the list.'));
        }

        $school = $this->context->school()?->board_id;
        $class->update(['board_id' => $boardId === (int) $school ? null : $boardId]);
    }

    /**
     * The last day a made result on this board was decided on - the last day
     * of the last exam in any result made on its rules. Null: none yet.
     */
    public function decidedUntil(int $boardId): ?Carbon
    {
        $setups = Result::query()
            ->whereIn('board_profile_version_id', BoardProfileVersion::query()->where('board_id', $boardId)->select('id'))
            ->distinct()
            ->pluck('result_setup_id');

        if ($setups->isEmpty()) {
            return null;
        }

        $last = Exam::query()
            ->whereIn('id', ResultSetupExam::query()->whereIn('result_setup_id', $setups)->select('exam_id'))
            ->max('ends_on');

        return $last ? Carbon::parse($last)->startOfDay() : null;
    }

    /**
     * What a new result starts with, from the rules in force today for the
     * school's board: the compartment limit and the attendance needed.
     *
     * @return array{compartment_limit: ?int, min_attendance: ?int}
     */
    public function resultDefaults(): array
    {
        $board = $this->context->school()?->board_id;
        // In force on today, or on the last day of the session picked in the
        // top bar once that session is over.
        $day = SessionDates::defaultDay($this->context->session());

        $version = $board
            ? BoardProfileVersion::query()->where('board_id', $board)->whereDate('effective_from', '<=', $day->toDateString())->latestFirst()->first()
            : null;

        $rules = BoardRules::normalise($version?->rules);

        return ['compartment_limit' => $rules['compartment_limit'], 'min_attendance' => $rules['min_attendance']];
    }
}
