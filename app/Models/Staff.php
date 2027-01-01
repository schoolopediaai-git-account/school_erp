<?php

namespace App\Models;

use App\Models\Accounts\AccountCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SyncsDistrictNames;
use App\Models\Payroll\StaffCompanyShare;
use App\Models\Payroll\StaffSalaryStructure;
use App\Services\StaffFace\FaceDeskService;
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
    use BelongsToSchool, HasFactory, HasLookups, RecordsActivity, SoftDeletes, SyncsDistrictNames;

    protected $table = 'staff';

    protected $guarded = [];

    /**
     * Tasks are given to the staff record; the list they sit on is the
     * login's. When a login is linked, changed or unlinked, the tasks follow,
     * and the login carries the staff record's role.
     */
    protected static function booted(): void
    {
        static::saved(function (Staff $staff) {
            if ($staff->wasChanged('user_id') || ($staff->wasRecentlyCreated && $staff->user_id)) {
                Todo::withTrashed()->where('staff_id', $staff->id)->update(['user_id' => $staff->user_id]);
            }

            // One person, one role: a post changed on the staff form is the
            // login's role too, or the sidebar would still be the old post's.
            if ($staff->wasChanged('role_id') && $staff->user_id && $staff->role_id) {
                User::query()->whereKey($staff->user_id)->update(['role_id' => $staff->role_id]);
            }

            // Off the roll (resigned, retired, terminated ...): the Face ID is
            // retired and the face prints deleted at once (staff-face-desk-contract.md 5).
            if ($staff->wasChanged('status')) {
                app(FaceDeskService::class)->statusChanged($staff);
            }
        });
    }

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
            // The bank salary is paid into. The id is stored; the name is
            // always read from the list, so a rename shows everywhere.
            'bank_code' => ['bank', 'bank_id'],
            // `status` beside it keeps the built-in behaviour the rest of the
            // app filters on - ACTIVE is on the roll.
            'status_code' => ['staff_status', 'status_id'],
        ];
    }

    /**
     * District ids and the text copied beside them (SyncsDistrictNames).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function districtColumns(): array
    {
        return [
            'current_district_id' => ['current_district', 'current_state_id'],
            'permanent_district_id' => ['permanent_district', 'permanent_state_id'],
        ];
    }

    /** @return BelongsTo<District, $this> the current address district, from the district list */
    public function currentDistrict(): BelongsTo
    {
        return $this->belongsTo(District::class, 'current_district_id');
    }

    /** @return BelongsTo<District, $this> the permanent address district, from the district list */
    public function permanentDistrict(): BelongsTo
    {
        return $this->belongsTo(District::class, 'permanent_district_id');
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
     * Their salary versions, oldest first (payroll design §4.4, ADR-011). The
     * one in force on a day is the latest on or before it -
     * SalarySetupService::structureOn().
     *
     * @return HasMany<StaffSalaryStructure, $this>
     */
    public function salaryStructures(): HasMany
    {
        return $this->hasMany(StaffSalaryStructure::class)->orderBy('effective_from');
    }

    /**
     * The accounts company the salary is booked in (multi-company plan
     * §5.5); null is the default company. With a split, the primary one.
     *
     * @return BelongsTo<AccountCompany, $this>
     */
    public function accountCompany(): BelongsTo
    {
        return $this->belongsTo(AccountCompany::class, 'account_company_id');
    }

    /**
     * The salary split between companies by percent, if any
     * (StaffCompanyService).
     *
     * @return HasMany<StaffCompanyShare, $this>
     */
    public function companyShares(): HasMany
    {
        return $this->hasMany(StaffCompanyShare::class);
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
        // Trimmed first: an imported middle name of " " left a double space.
        return implode(' ', array_filter(array_map(
            fn (?string $part) => trim((string) $part),
            [$this->first_name, $this->middle_name, $this->last_name],
        ), fn (string $part) => $part !== ''));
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
                ->orWhere('mobile', 'like', "%{$term}%")
                // The whole name typed out, with or without the middle name.
                ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", ["%{$term}%"])
                ->orWhereRaw("CONCAT_WS(' ', first_name, NULLIF(middle_name, ''), last_name) LIKE ?", ["%{$term}%"]);
        });
    }
}
