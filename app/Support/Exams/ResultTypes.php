<?php

namespace App\Support\Exams;

use App\Support\Lookups\LookupCatalogue;

/**
 * The two result types a subject is given on screen (simple-grades-plan.md
 * §1 rule 4): **Number** (behaves as MARKS) and **Grade** (behaves as
 * MARKS_OR_GRADE). Labels come from the school's `subject_result` list,
 * never from here.
 *
 * The old GRADE and MARKS_TO_GRADE values stay in the list for subjects that
 * still hold them, but are not offered: such a subject reads as Grade.
 */
final class ResultTypes
{
    public const NUMBER = 'MARKS';

    public const GRADE = 'MARKS_OR_GRADE';

    /** @var list<string> the behaviours offered */
    public const OFFERED = [self::NUMBER, self::GRADE];

    public function __construct(private readonly LookupCatalogue $catalogue) {}

    /**
     * code => label of every active list value that behaves like Number or
     * Grade, in list order.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        return array_filter(
            $this->catalogue->options('subject_result'),
            fn (string $code) => in_array($this->catalogue->mapsTo('subject_result', $code), self::OFFERED, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return list<string> the codes offered */
    public function codes(): array
    {
        return array_keys($this->options());
    }

    /**
     * The offered code a subject's result reads as: its own when offered,
     * else Number for marks and Grade for anything graded.
     */
    public function codeFor(?string $code, ?string $behaviour = null): string
    {
        if ($code !== null && in_array($code, $this->codes(), true)) {
            return $code;
        }

        $behaviour = $this->catalogue->mapsTo('subject_result', $code) ?? $behaviour ?? self::NUMBER;

        return (string) $this->catalogue->firstMappedTo('subject_result', $behaviour === self::NUMBER ? self::NUMBER : self::GRADE);
    }

    /** What a new subject of this category starts as: Grade for a graded category, else Number. */
    public function defaultFor(?string $kindCode): string
    {
        return $this->codeFor(null, $this->catalogue->mapsTo('subject_kind', $kindCode) === 'GRADE' ? self::GRADE : self::NUMBER);
    }

    /** Whether the code is a Grade one (prints a grade, decides no pass). */
    public function isGrade(?string $code): bool
    {
        return $code !== null && $code !== '' && $this->catalogue->mapsTo('subject_result', $code) !== self::NUMBER;
    }
}
