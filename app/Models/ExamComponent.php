<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part of a class's result in an exam - "Periodic test, 10", "Term exam,
 * 80". Written only through MarkDistributionService.
 */
class ExamComponent extends Model
{
    use BelongsToSchool;

    /** The paper sat in this exam - the one on the date sheet. */
    public const WRITTEN = 'WRITTEN';

    /** Sat as a practical. */
    public const PRACTICAL = 'PRACTICAL';

    /** Assessed in class through the term: notebook, enrichment, project. */
    public const INTERNAL = 'INTERNAL';

    /** Brought in from other exams, averaged and scaled. */
    public const CARRIED = 'CARRIED';

    public const SOURCES = [self::WRITTEN, self::PRACTICAL, self::INTERNAL, self::CARRIED];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'part_id' => 'integer',
            'marks' => 'integer',
            'carried_from' => 'array',
            'best_of' => 'integer',
            'typed_in_part' => 'boolean',
        ];
    }

    /**
     * Brought in from earlier tests whose marks are typed here: those tests
     * are not listed on their own for this class (tests-typed-in-part-plan.md).
     */
    public function typesTestsHere(): bool
    {
        return $this->source === self::CARRIED && $this->typed_in_part && ! empty($this->carried_from);
    }

    /** @return BelongsTo<Exam, $this> */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /**
     * Its marks distribution type (Settings -> Lists -> Marks distribution
     * types). The title is that type's name as it was when saved.
     *
     * @return BelongsTo<Lookup, $this>
     */
    public function part(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'part_id');
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sequence')->orderBy('id');
    }

    /** @return array<string, string> */
    public static function sourceLabels(): array
    {
        return [
            self::WRITTEN => __('Exam paper'),
            self::PRACTICAL => __('Practical'),
            self::INTERNAL => __('Class work'),
            self::CARRIED => __('From earlier tests'),
        ];
    }

    /** One line each, for the people choosing. @return array<string, string> */
    public static function sourceHints(): array
    {
        return [
            self::WRITTEN => __('written in this exam, on the date sheet'),
            self::PRACTICAL => __('a practical or lab exam'),
            self::INTERNAL => __('notebook, project, subject enrichment — given by the teacher'),
            self::CARRIED => __('periodic or unit tests already held, averaged into this part'),
        ];
    }

    public function sourceLabel(): string
    {
        return self::sourceLabels()[$this->source] ?? $this->source;
    }

    /** Sat on a day, so a paper with this part needs a date. */
    public function isSat(): bool
    {
        return in_array($this->source, [self::WRITTEN, self::PRACTICAL], true);
    }
}
