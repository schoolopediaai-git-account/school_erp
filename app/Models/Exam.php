<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One exam in a session - Half Yearly, Periodic Test 1 - with the classes that
 * sit it and its papers. Written only through ExamService.
 */
class Exam extends Model
{
    use BelongsToSchool, BelongsToSession, HasLookups, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    public const DRAFT = 'DRAFT';

    public const PUBLISHED = 'PUBLISHED';

    /**
     * What sort of sitting it is, as behaviour. The school's own kinds are a
     * list (Settings -> Lists -> Exam kinds); each behaves like one of these,
     * which `kind` keeps. Tests are what marks are carried from. No weightage
     * hangs off it - that is the board profile's (ADR-019).
     */
    public const KINDS = ['UNIT_TEST', 'PERIODIC_TEST', 'TERM', 'PRE_BOARD', 'PRACTICAL', 'OTHER'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            // The days Exam attendance counts (blank: the session's start / today).
            'attendance_from' => 'date',
            'attendance_to' => 'date',
            'published_at' => 'datetime',
            'marks_closed_at' => 'datetime',
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return [
            'kind_code' => ['exam_kind', 'kind_id'],
            'term_code' => ['exam_term', 'term_id'],
        ];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourColumns(): array
    {
        return ['kind_code' => 'kind'];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourDefaults(): array
    {
        return ['kind_code' => 'TERM'];
    }

    /** @return BelongsToMany<SchoolClass, $this> */
    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'exam_classes')
            ->withPivot(['school_id'])
            ->withTimestamps();
    }

    /** @return HasMany<ExamSubject, $this> */
    public function papers(): HasMany
    {
        return $this->hasMany(ExamSubject::class);
    }

    /** @return HasMany<ExamComponent, $this> the marks distribution of every class */
    public function components(): HasMany
    {
        return $this->hasMany(ExamComponent::class);
    }

    /** @return BelongsTo<User, $this> */
    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /** Marks entry for the whole exam is closed: nothing in it changes. */
    public function marksClosed(): bool
    {
        return $this->marks_closed_at !== null;
    }

    /** @return BelongsTo<User, $this> */
    public function marksClosedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marks_closed_by');
    }

    public function isPublished(): bool
    {
        return $this->status === self::PUBLISHED;
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::PUBLISHED);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        // An exam with nothing dated yet has no days: after the dated ones,
        // in the order they were added.
        return $query->orderByRaw('starts_on is null')->orderBy('starts_on')->orderBy('id');
    }

    /**
     * The built-in behaviours, as a person reads them - what a school's own
     * exam kind is asked to behave like.
     *
     * @return array<string, string>
     */
    public static function kindLabels(): array
    {
        return [
            'UNIT_TEST' => __('Unit test'),
            'PERIODIC_TEST' => __('Periodic test'),
            'TERM' => __('Term exam'),
            'PRE_BOARD' => __('Pre-board'),
            'PRACTICAL' => __('Practical exam'),
            'OTHER' => __('Other'),
        ];
    }

    /** The kind as the school names it. */
    public function kindLabel(): string
    {
        return $this->lookupLabel('kind_code') ?? self::kindLabels()[$this->kind] ?? (string) $this->kind;
    }

    public function termLabel(): ?string
    {
        return $this->lookupLabel('term_code');
    }

    /**
     * "16 Sep – 28 Sep 2026", or one day - its date sheet's first and last
     * days (ExamService::syncDates), or a word while nothing is dated.
     */
    public function dateLabel(): string
    {
        if ($this->starts_on === null || $this->ends_on === null) {
            return __('Dates not set yet');
        }

        if ($this->starts_on->isSameDay($this->ends_on)) {
            return $this->starts_on->translatedFormat('j M Y');
        }

        return $this->starts_on->translatedFormat('j M').' – '.$this->ends_on->translatedFormat('j M Y');
    }

    public function statusLabel(): string
    {
        return $this->isPublished() ? __('Date sheet out') : __('Draft');
    }
}
