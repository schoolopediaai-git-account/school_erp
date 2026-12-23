<?php

namespace App\Models\Library;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Models\SchoolClass;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A school library and its lending rules (LIBRARY_PLAN.md §2).
 *
 * Its classes and librarians are pivots (library_classes, library_staff);
 * both are written only through LibrarySetupService, which holds the rule
 * that a class belongs to one library only.
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property string $code
 * @property int $loan_days
 * @property int $max_books_student
 * @property int $max_books_staff
 * @property int $due_alert_days
 * @property bool $auto_membership
 * @property bool $staff_allowed
 * @property bool $block_when_overdue
 * @property int $max_renewals
 * @property bool $fine_enabled
 * @property string $fine_per_day
 * @property string|null $fine_max
 * @property bool $is_active
 * @property int $sort_order
 */
class Library extends Model
{
    use BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique code and name carry `alive`, so a removed library frees them. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    /**
     * What a new library starts with - the decided defaults of
     * LIBRARY_TASKS.md, and the setup form's blank state.
     *
     * @var array<string, int|bool|string|null>
     */
    public const RULE_DEFAULTS = [
        'loan_days' => 15,
        'max_books_student' => 2,
        'max_books_staff' => 5,
        'due_alert_days' => 30,
        'auto_membership' => true,
        'staff_allowed' => true,
        'block_when_overdue' => false,
        'max_renewals' => 2,
        'fine_enabled' => false,
        'fine_per_day' => '0.00',
        'fine_max' => null,
    ];

    protected function casts(): array
    {
        return [
            'loan_days' => 'integer',
            'max_books_student' => 'integer',
            'max_books_staff' => 'integer',
            'due_alert_days' => 'integer',
            'auto_membership' => 'boolean',
            'staff_allowed' => 'boolean',
            'block_when_overdue' => 'boolean',
            'max_renewals' => 'integer',
            'fine_enabled' => 'boolean',
            'fine_per_day' => 'decimal:2',
            'fine_max' => 'decimal:2',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @param  Builder<Library>  $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('name');
    }

    /** @return BelongsToMany<SchoolClass, $this> */
    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'library_classes')
            ->withPivot('school_id')
            ->withTimestamps();
    }

    /** @return BelongsToMany<Staff, $this> the librarians */
    public function librarians(): BelongsToMany
    {
        return $this->belongsToMany(Staff::class, 'library_staff')
            ->withPivot('school_id')
            ->withTimestamps();
    }

    /** @return HasMany<LibraryBook, $this> */
    public function books(): HasMany
    {
        return $this->hasMany(LibraryBook::class);
    }

    /** @return HasMany<LibraryCopy, $this> */
    public function copies(): HasMany
    {
        return $this->hasMany(LibraryCopy::class);
    }

    /** @return HasMany<LibraryMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(LibraryMember::class);
    }

    /** @return HasMany<LibraryIssue, $this> */
    public function issues(): HasMany
    {
        return $this->hasMany(LibraryIssue::class);
    }

    public function activityLabel(): string
    {
        return $this->name;
    }
}
