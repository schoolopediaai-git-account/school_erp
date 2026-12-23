<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An admission application: typed online by a parent (ONLINE) or read from a
 * scanned paper form (OFFLINE). Its answers are in `data`, under the student
 * form's own keys; approving it makes the student through StudentService.
 *
 * Status is a workflow, not a school list (it is what the code branches on):
 *
 *   DRAFT         online, being filled in; the applicant can still change it
 *   SUBMITTED     online, sent; locked for the applicant, waiting for staff
 *   NEEDS_REVIEW  offline, read from a scan; staff check it against the paper
 *   APPROVED      a student was made from it (student_id)
 *   REJECTED      turned down, with a reason
 */
class AdmissionApplication extends Model
{
    use BelongsToSchool, SoftDeletes;

    public const DRAFT = 'DRAFT';

    public const SUBMITTED = 'SUBMITTED';

    public const NEEDS_REVIEW = 'NEEDS_REVIEW';

    public const APPROVED = 'APPROVED';

    public const REJECTED = 'REJECTED';

    public const STATUSES = [self::DRAFT, self::SUBMITTED, self::NEEDS_REVIEW, self::APPROVED, self::REJECTED];

    public const ONLINE = 'ONLINE';

    public const OFFLINE = 'OFFLINE';

    /** Made by staff from an admission enquiry (EnquiryService::makeApplication). */
    public const ENQUIRY = 'ENQUIRY';

    /** Reading a scan: waiting, being read, read, failed, or no reader set up. */
    public const SCAN_QUEUED = 'QUEUED';

    public const SCAN_READING = 'READING';

    public const SCAN_DONE = 'DONE';

    public const SCAN_FAILED = 'FAILED';

    public const SCAN_NOT_CONFIGURED = 'NOT_CONFIGURED';

    protected $guarded = [];

    /** The raw model output is large and only the review screen's detail reads it. */
    protected $hidden = ['ai_raw', 'resume_token_hash'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'document_rules' => 'array',
            'extraction' => 'array',
            'flags' => 'array',
            'confirmed' => 'array',
            'dob' => 'date',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** @return BelongsTo<SchoolClass, $this> the class applied for */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<Section, $this> the section staff chose */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** @return BelongsTo<Student, $this> the student made from it */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * The document requirements it was sent under (code => requirement), or
     * null while a draft - AdmissionDocumentRules holds it to these, so a
     * document the school makes required later never blocks it.
     *
     * @return array<string, string>|null
     */
    public function documentRulesAsSent(): ?array
    {
        $rules = $this->document_rules;

        return is_array($rules) ? $rules : null;
    }

    /** @return HasMany<AdmissionDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(AdmissionDocument::class);
    }

    /** @return HasMany<AdmissionScanPage, $this> */
    public function scanPages(): HasMany
    {
        return $this->hasMany(AdmissionScanPage::class)->orderBy('position');
    }

    /** @param Builder<AdmissionApplication> $query */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        $digits = (string) preg_replace('/\D/', '', $term);

        return $query->where(function (Builder $q) use ($term, $digits) {
            $q->where('application_no', 'like', "%{$term}%")
                ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", ["%{$term}%"]);

            if (strlen($digits) >= 4) {
                $q->orWhere('contact_mobile', 'like', "%{$digits}%");
            }
        });
    }

    public function fullName(): string
    {
        $data = $this->data ?? [];

        $name = trim(implode(' ', array_filter([
            $data['first_name'] ?? $this->first_name,
            $data['middle_name'] ?? null,
            $data['last_name'] ?? $this->last_name,
        ])));

        return $name !== '' ? $name : __('(no name yet)');
    }

    public function isOnline(): bool
    {
        return $this->source === self::ONLINE;
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    /** Waiting on staff: sent online, or read from a scan. */
    public function isAwaitingReview(): bool
    {
        return in_array($this->status, [self::SUBMITTED, self::NEEDS_REVIEW], true);
    }

    public function isDecided(): bool
    {
        return in_array($this->status, [self::APPROVED, self::REJECTED], true);
    }

    /** What the status is called on screen and on the acknowledgement. */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::DRAFT => __('Draft'),
            self::SUBMITTED => __('Submitted'),
            self::NEEDS_REVIEW => __('Needs review'),
            self::APPROVED => __('Approved'),
            self::REJECTED => __('Rejected'),
            default => $status,
        };
    }

    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            self::OFFLINE => __('Offline scan'),
            self::ENQUIRY => __('From an enquiry'),
            default => __('Online'),
        };
    }

    /**
     * The flagged fields staff have not yet confirmed or changed.
     *
     * @return array<string, string> field => why it was flagged
     */
    public function openFlags(): array
    {
        $confirmed = $this->confirmed ?? [];

        return array_filter(
            $this->flags ?? [],
            fn ($reason, $field) => ! in_array($field, $confirmed, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
