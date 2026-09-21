<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A member of staff: teaching or not, with or without a login.
 *
 * The shape follows what a CBSE or CISCE inspection asks to see in a personal
 * file - qualification and its proof, TET where the post needs it, police
 * verification, medical fitness, the UDISE+ teacher code - so the answer to
 * "show us the file" is this record and its documents, not a folder.
 */
class Staff extends Model
{
    use BelongsToSchool, HasFactory, HasLookups, RecordsActivity, SoftDeletes;

    protected $table = 'staff';

    protected $guarded = [];

    /**
     * Vocabularies live in `lookups`; the columns hold ids and everything
     * outside this class speaks codes (ADR-017).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookupAttributes(): array
    {
        return [
            'designation_code' => ['designation', 'designation_id'],
            'department_code' => ['department', 'department_id'],
            'employment_type_code' => ['employment_type', 'employment_type_id'],
            'gender' => ['gender', 'gender_id'],
            'blood_group' => ['blood_group', 'blood_group_id'],
            'category_code' => ['category', 'category_id'],
            'religion_code' => ['religion', 'religion_id'],
            'nationality' => ['nationality', 'nationality_id'],
            'marital_status_code' => ['marital_status', 'marital_status_id'],
            'emergency_relationship' => ['relationship', 'emergency_relationship_id'],
            'highest_qualification_code' => ['qualification', 'highest_qualification_id'],
            'current_state_code' => ['state', 'current_state_id'],
            'permanent_state_code' => ['state', 'permanent_state_id'],
            // `status` beside it keeps the built-in behaviour the rest of the
            // app filters on - ACTIVE is on the roll.
            'status_code' => ['staff_status', 'status_id'],
        ];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourColumns(): array
    {
        return ['status_code' => 'status'];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourDefaults(): array
    {
        return ['status_code' => 'ACTIVE'];
    }

    /** The status as the school names it. */
    public function statusLabel(): string
    {
        return $this->lookupLabel('status_code') ?? __(str((string) $this->status)->replace('_', ' ')->title()->toString());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'joined_on' => 'date',
            'left_on' => 'date',
            'dob' => 'date',
            'is_teaching' => 'boolean',
            'is_tet_qualified' => 'boolean',
            'is_cwsn' => 'boolean',
            'experience_years' => 'decimal:1',
            'gross_salary' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function reportsTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reports_to_id');
    }

    /** @return HasMany<StaffDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(StaffDocument::class);
    }

    /**
     * Their photograph: the most recent one uploaded (standing rule 6).
     *
     * The constraint goes inside ofMany's closure - a where() chained ahead of
     * latestOfMany is dropped, which would mean "the latest document of any
     * type" and put a police verification on the directory.
     *
     * @return HasOne<StaffDocument, $this>
     */
    public function photo(): HasOne
    {
        return $this->hasOne(StaffDocument::class)->ofMany(
            ['id' => 'max'],
            // Whichever document types the school says are the photograph.
            fn ($query) => $query->whereIn('type_id', app(LookupCatalogue::class)->idsMappedTo('staff_document_type', 'PHOTO')),
        );
    }

    /**
     * How much they can take in a timetable. Null until someone sets it; the
     * defaults are TeacherLimit::DEFAULTS.
     *
     * @return HasOne<TeacherLimit, $this>
     */
    public function limit(): HasOne
    {
        return $this->hasOne(TeacherLimit::class);
    }

    /**
     * Subjects they can teach - what the subject-teacher picker offers first.
     *
     * @return BelongsToMany<Subject, $this>
     */
    public function canTeach(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class, 'staff_subject')->withTimestamps();
    }

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name])));
    }

    /** What the activity log calls this member of staff. */
    public function activityLabel(): string
    {
        return $this->fullName();
    }

    /** What the directory shows under the name: post, then department. */
    public function postLabel(): string
    {
        return collect([
            $this->lookupLabel('designation_code'),
            $this->lookupLabel('department_code'),
        ])->filter()->implode(' · ') ?: __('No designation');
    }

    /** Whole years, the way an experience certificate counts them. */
    public function serviceYears(): float
    {
        $end = $this->left_on ?? now();

        return $this->joined_on ? round($this->joined_on->floatDiffInYears($end), 1) : 0.0;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'ACTIVE');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($term) {
            $inner->where('first_name', 'like', "%{$term}%")
                ->orWhere('middle_name', 'like', "%{$term}%")
                ->orWhere('last_name', 'like', "%{$term}%")
                ->orWhere('employee_code', 'like', "%{$term}%")
                ->orWhere('mobile', 'like', "%{$term}%");
        });
    }
}
