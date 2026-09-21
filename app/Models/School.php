<?php

namespace App\Models;

use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            // Theme & fonts for anyone without their own; AppearanceService only.
            'default_appearance' => 'array',
        ];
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
