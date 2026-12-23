<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A family asking about admission (front-desk-module.md §4). Written only by
 * EnquiryService; the status rules live there.
 *
 * Status is a workflow, not a school list (the code branches on it) - see
 * the migration 2026_10_11_210000 for what each one means. Source, reference
 * and reject reason are school lists (lookups), read and written as codes.
 *
 * @property int $id
 * @property string $status
 * @property string $child_name
 * @property string $guardian_name
 * @property string $mobile
 * @property Carbon|null $enquired_on
 * @property Carbon|null $next_follow_up_on
 */
class AdmissionEnquiry extends Model
{
    use BelongsToSchool, BelongsToSession, HasLookups, RecordsActivity, SoftDeletes;

    public const NEW = 'NEW';

    public const FOLLOW_UP = 'FOLLOW_UP';

    public const REGISTRATION = 'REGISTRATION';

    public const ADMISSION = 'ADMISSION';

    public const REJECTED = 'REJECTED';

    public const STATUSES = [self::NEW, self::FOLLOW_UP, self::REGISTRATION, self::ADMISSION, self::REJECTED];

    /** Still being worked on: these are the ones with follow ups to make. */
    public const OPEN = [self::NEW, self::FOLLOW_UP, self::REGISTRATION];

    /** What staff may move an enquiry to by hand. ADMISSION comes only from an approved application. */
    public const CHOOSABLE = [self::FOLLOW_UP, self::REGISTRATION, self::REJECTED];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enquired_on' => 'date',
            'next_follow_up_on' => 'date',
            'children_count' => 'integer',
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return [
            'source_code' => ['enquiry_source', 'source_id'],
            'reference_code' => ['enquiry_reference', 'reference_id'],
            'reject_reason_code' => ['enquiry_reject_reason', 'reject_reason_id'],
        ];
    }

    /** What the status is called on screen - plain words. */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::NEW => __('New'),
            self::FOLLOW_UP => __('Follow up'),
            self::REGISTRATION => __('Registered'),
            self::ADMISSION => __('Admitted'),
            self::REJECTED => __('Not joining'),
            default => $status,
        };
    }

    /** @return array<string, string> code => label, in workflow order */
    public static function statusOptions(): array
    {
        return collect(self::STATUSES)->mapWithKeys(fn (string $s) => [$s => self::statusLabel($s)])->all();
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** @return BelongsTo<Staff, $this> who follows it up */
    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'assigned_staff_id');
    }

    /** @return BelongsTo<AdmissionApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(AdmissionApplication::class, 'admission_application_id');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<AdmissionEnquiryFollowUp, $this> newest first */
    public function followUps(): HasMany
    {
        return $this->hasMany(AdmissionEnquiryFollowUp::class)->orderByDesc('followed_on')->orderByDesc('id');
    }

    /** @return HasMany<AdmissionEnquiryFollowUp, $this> unordered - for counts and the latest date on a list */
    public function followUpRows(): HasMany
    {
        return $this->hasMany(AdmissionEnquiryFollowUp::class);
    }

    /**
     * Name or mobile. A run of 4 or more digits searches the mobile.
     *
     * @param  Builder<AdmissionEnquiry>  $query
     * @return Builder<AdmissionEnquiry>
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        $digits = (string) preg_replace('/\D/', '', $term);

        return $query->where(function (Builder $q) use ($term, $digits) {
            $q->where('child_name', 'like', "%{$term}%")
                ->orWhere('guardian_name', 'like', "%{$term}%");

            if (strlen($digits) >= 4) {
                $q->orWhere('mobile', 'like', "%{$digits}%");
            }
        });
    }

    /**
     * Open enquiries with a follow up due on or before a day.
     *
     * @param  Builder<AdmissionEnquiry>  $query
     * @return Builder<AdmissionEnquiry>
     */
    public function scopeDueBy(Builder $query, string $day): Builder
    {
        return $query->whereIn('status', self::OPEN)->whereNotNull('next_follow_up_on')->whereDate('next_follow_up_on', '<=', $day);
    }

    public function activityLabel(): string
    {
        return __('Enquiry for :child', ['child' => $this->child_name]);
    }
}
