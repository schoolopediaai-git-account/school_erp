<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A result the school makes - "Term 1", "Annual" - from weighted exams, for
 * some classes, under its own rules. Written only through ResultService.
 */
class ResultSetup extends Model
{
    use BelongsToSchool, BelongsToSession, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'generated_at' => 'datetime',
            'published_at' => 'datetime',
            'compartment_limit' => 'integer',
            'min_attendance' => 'integer',
        ];
    }

    /** The design its report cards print in; none is the school's default. */
    /** @return BelongsTo<ReportCardTemplate, $this> */
    public function reportCardTemplate(): BelongsTo
    {
        return $this->belongsTo(ReportCardTemplate::class);
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** @return BelongsToMany<SchoolClass, $this> */
    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'result_setup_classes')->withTimestamps();
    }

    /** @return HasMany<ResultSetupExam, $this> */
    public function exams(): HasMany
    {
        return $this->hasMany(ResultSetupExam::class);
    }

    /** @return HasMany<Result, $this> */
    public function results(): HasMany
    {
        return $this->hasMany(Result::class);
    }

    /** @return BelongsTo<User, $this> */
    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    /** @return BelongsTo<User, $this> */
    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    public function isGenerated(): bool
    {
        return $this->generated_at !== null;
    }

    /** The heading of its report card. */
    public function title(): string
    {
        return $this->report_title ?: $this->name;
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
