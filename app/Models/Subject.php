<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A subject, and the marks scheme that decides whether a child passes it.
 *
 * The scheme lives here as the school's default and may be overridden per class
 * on the assignment, because CBSE marks Class X English at 80 + 20 internal and
 * Class VI English out of 100 - one number cannot be both.
 */
class Subject extends Model
{
    use BelongsToSchool, HasFactory, SoftDeletes;

    protected $guarded = [];

    /** A subject is examined as theory, as practical, or as both. */
    public const TYPES = ['THEORY', 'PRACTICAL', 'BOTH'];

    /** Scholastic subjects carry marks; co-scholastic ones carry a grade. */
    public const CATEGORIES = ['SCHOLASTIC', 'CO_SCHOLASTIC'];

    /** The three components a mark can be made of. */
    public const COMPONENTS = ['theory', 'practical', 'internal'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_elective' => 'boolean'];
    }

    /** @return BelongsToMany<SchoolClass, $this> */
    public function schoolClasses(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'class_subject')
            ->withPivot(array_merge(
                ['id', 'is_active'],
                collect(self::COMPONENTS)->flatMap(fn ($c) => ["{$c}_max", "{$c}_pass"])->all(),
            ))
            ->withTimestamps();
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function hasTheory(): bool
    {
        return in_array($this->type, ['THEORY', 'BOTH'], true);
    }

    public function hasPractical(): bool
    {
        return in_array($this->type, ['PRACTICAL', 'BOTH'], true);
    }

    public function isGraded(): bool
    {
        return $this->category === 'CO_SCHOLASTIC';
    }

    /**
     * The scheme in force somewhere: the override where the class-subject row
     * has one, this subject's own numbers everywhere else.
     *
     * Takes whatever is carrying the pivot - the subject as loaded from a
     * class, or the class as loaded from a subject - because both sides of the
     * relation ask this question.
     *
     * @return array<string, int>
     */
    public function schemeFor(?object $withPivot = null): array
    {
        $pivot = $withPivot?->pivot;
        $scheme = [];

        foreach (self::COMPONENTS as $component) {
            foreach (['max', 'pass'] as $part) {
                $key = "{$component}_{$part}";
                $scheme[$key] = $pivot?->{$key} ?? (int) $this->{$key};
            }
        }

        return $scheme;
    }

    /** @param array<string, int>|null $scheme */
    public function totalMax(?array $scheme = null): int
    {
        $scheme ??= $this->schemeFor();

        return (int) collect(self::COMPONENTS)->sum(fn ($c) => $scheme["{$c}_max"] ?? 0);
    }

    /** @param array<string, int>|null $scheme */
    public function totalPass(?array $scheme = null): int
    {
        $scheme ??= $this->schemeFor();

        return (int) collect(self::COMPONENTS)->sum(fn ($c) => $scheme["{$c}_pass"] ?? 0);
    }

    /** What a school actually reads: "80 + 20 · pass 33". */
    public function marksSummary(?array $scheme = null): string
    {
        $scheme ??= $this->schemeFor();

        if ($this->isGraded()) {
            return __('Graded, not marked');
        }

        $parts = collect(self::COMPONENTS)
            ->filter(fn ($c) => ($scheme["{$c}_max"] ?? 0) > 0)
            ->map(fn ($c) => $scheme["{$c}_max"])
            ->all();

        if ($parts === []) {
            return __('No marks set');
        }

        return implode(' + ', $parts).' · '.__('pass :n', ['n' => $this->totalPass($scheme)]);
    }

    /** Pass mark as a percentage of the total, which is how a board states it. */
    public function passPercent(?array $scheme = null): int
    {
        $scheme ??= $this->schemeFor();
        $total = $this->totalMax($scheme);

        return $total > 0 ? (int) round($this->totalPass($scheme) / $total * 100) : 0;
    }

    public function label(): string
    {
        return $this->short_name ?: $this->name;
    }
}
