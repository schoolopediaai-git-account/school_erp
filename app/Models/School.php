<?php

namespace App\Models;

use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class School extends Model
{
    use HasFactory, HasLookups, RecordsActivity;

    protected $guarded = [];

    /**
     * `board` is the school's value from the board list ("IB" for a school
     * that adds it); `board_code` is the built-in board it behaves like -
     * what mark patterns and board-only list rows are keyed on.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookupAttributes(): array
    {
        return [
            'board' => ['board', 'board_id'],
            'state_code' => ['state', 'state_id'],
        ];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourColumns(): array
    {
        return ['board' => 'board_code'];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourDefaults(): array
    {
        return ['board' => 'CBSE'];
    }

    /** The board as the school names it. */
    public function boardLabel(): string
    {
        return $this->lookupLabel('board') ?? (string) $this->board_code;
    }

    /**
     * Affiliation and town - what tells a parent this is their school
     * and not another with the same name. Only what is filled in. The sign-in
     * screen shows these under the name, on the web and in the app alike.
     *
     * @return list<string>
     */
    public function identityFacts(): array
    {
        // No board here (owner, 2026-11-10): entered, never shown.
        return array_values(array_filter([
            $this->affiliation_no ? __('Affiliation No. :no', ['no' => $this->affiliation_no]) : null,
            collect([$this->city, $this->state])->filter()->join(', ') ?: null,
        ]));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            // Theme & fonts for anyone without their own; AppearanceService only.
            'default_appearance' => 'array',
            // The school point for staff attendance by location.
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
        ];
    }

    /**
     * The boards this school teaches, from the 'board' list (School details).
     * The main board (board_id) is one of them; it alone decides report
     * cards, TCs and the board rules - these only say which board a student
     * may be on.
     *
     * @return BelongsToMany<Lookup, $this>
     */
    public function boards(): BelongsToMany
    {
        return $this->belongsToMany(Lookup::class, 'school_boards', 'school_id', 'lookup_id')->withTimestamps();
    }

    /**
     * Ids of the boards on offer: the ticked ones and always the main board,
     * so a school saved before the list existed still offers its own.
     *
     * @return list<int>
     */
    public function offeredBoardIds(): array
    {
        $ids = $this->boards->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($this->board_id) {
            $ids[] = (int) $this->board_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * The boards on offer, code => label, active only and in the list's own
     * order - what a student's Board choice shows.
     *
     * @return array<string, string>
     */
    public function offeredBoards(): array
    {
        $catalogue = app(LookupCatalogue::class);
        $ids = $this->offeredBoardIds();

        return array_filter(
            $catalogue->options('board'),
            fn (string $label, string $code) => in_array($catalogue->find('board', $code), $ids, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Codes of the boards on offer, retired list values included - what
     * validation accepts, so a student already on a board the list has since
     * switched off can still be saved.
     *
     * @return list<string>
     */
    public function offeredBoardCodes(): array
    {
        $catalogue = app(LookupCatalogue::class);
        $ids = $this->offeredBoardIds();

        return array_values(array_filter(
            $catalogue->codes('board'),
            fn (string $code) => in_array($catalogue->find('board', $code), $ids, true),
        ));
    }

    /** @return HasMany<AcademicSession, $this> */
    public function academicSessions(): HasMany
    {
        return $this->hasMany(AcademicSession::class);
    }

    public function hasLogo(): bool
    {
        return $this->logo_path !== null;
    }

    /** The school has uploaded its own print header (letterhead image). */
    public function hasPrintHeader(): bool
    {
        return $this->print_header_path !== null;
    }

    /** Single line for a letterhead: city, state, PIN. */
    public function locality(): string
    {
        return collect([$this->city, $this->lookupLabel('state_code'), $this->pin])->filter()->implode(', ');
    }

    /** The RTE quota under the Act, where the state sets nothing else. */
    public const DEFAULT_RTE_QUOTA = 25;

    /**
     * How many sections one teacher may be class teacher of in a session,
     * the school's to set (Academics -> Class teachers -> Settings). 1 is
     * the old rule; MAX keeps a typo of 100 from meaning "anybody, anywhere".
     */
    public const DEFAULT_CLASS_TEACHER_LIMIT = 1;

    public const MAX_CLASS_TEACHER_LIMIT = 20;

    public function classTeacherLimit(): int
    {
        return max(1, (int) ($this->class_teacher_limit ?? self::DEFAULT_CLASS_TEACHER_LIMIT));
    }

    /**
     * A teacher's limits for the timetable when they have none of their own,
     * the school's to set on School details. A school saved before the
     * columns existed reads the numbers the module shipped with.
     *
     * @return array{max_per_day: int, max_per_week: int, max_in_a_row: int}
     */
    public function teacherLimitDefaults(): array
    {
        return [
            'max_per_day' => (int) ($this->teacher_max_per_day ?? TeacherLimit::DEFAULTS['max_per_day']),
            'max_per_week' => (int) ($this->teacher_max_per_week ?? TeacherLimit::DEFAULTS['max_per_week']),
            'max_in_a_row' => (int) ($this->teacher_max_in_a_row ?? TeacherLimit::DEFAULTS['max_in_a_row']),
        ];
    }

    /**
     * The school's RTE quota as a person reads it: "25", "12.5" - no
     * trailing ".0". Labels say "RTE :percent% quota" with it.
     */
    public function rteQuotaText(): string
    {
        return self::formatPercent($this->rte_quota_percent ?? self::DEFAULT_RTE_QUOTA);
    }

    /** "25.0" -> "25", "12.5" -> "12.5". */
    public static function formatPercent(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.');
    }

    /** The current school's RTE quota text, or the Act's 25 when there is no school yet. */
    public static function currentRteQuotaText(): string
    {
        return app(SchoolContext::class)->school()?->rteQuotaText()
            ?? self::formatPercent(self::DEFAULT_RTE_QUOTA);
    }

    /** Digits in the running part of an admission number: SPH-00001. */
    public const ADMISSION_DIGITS = 5;

    /** "sph " and "SPH" are the same prefix; an empty one is none at all. */
    public static function normaliseAdmissionPrefix(mixed $prefix): ?string
    {
        $prefix = strtoupper(trim((string) $prefix));

        return $prefix === '' ? null : $prefix;
    }

    /** What an admission number looks like here, for showing on a form. */
    public function admissionNumberSample(int $sequence = 1): string
    {
        $number = str_pad((string) $sequence, self::ADMISSION_DIGITS, '0', STR_PAD_LEFT);

        return $this->admission_prefix ? "{$this->admission_prefix}-{$number}" : $number;
    }

    /** What marks a staff code apart from an admission number: SPH-MEM-00001. */
    public const STAFF_CODE_MARK = 'MEM';

    /** What marks a Parent ID - a family: SPH-PAR-00001. */
    public const PARENT_CODE_MARK = 'PAR';

    /** A staff code under this prefix: SPH-MEM-00001, or MEM-00001 with none. */
    public static function staffCodeFor(?string $prefix, int $sequence): string
    {
        return self::codeFor(self::STAFF_CODE_MARK, $prefix, $sequence);
    }

    /** A Parent ID under this prefix: SPH-PAR-00001, or PAR-00001 with none. */
    public static function parentCodeFor(?string $prefix, int $sequence): string
    {
        return self::codeFor(self::PARENT_CODE_MARK, $prefix, $sequence);
    }

    private static function codeFor(string $mark, ?string $prefix, int $sequence): string
    {
        $code = $mark.'-'.str_pad((string) $sequence, self::ADMISSION_DIGITS, '0', STR_PAD_LEFT);

        return $prefix ? "{$prefix}-{$code}" : $code;
    }
}
