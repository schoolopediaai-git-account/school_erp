<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One character certificate (M14-04). Written only through
 * CharacterCertificateService.
 *
 * Issued in one step. The number, the student, the images and the letterhead
 * never change. The wording, the conduct and the dates may be changed through
 * CharacterCertificateService::edit() only, which keeps the number (owner,
 * 2026-12-12); anything else refuses. It is never deleted.
 *
 * Not session-scoped: the register runs across the years, and last year's
 * certificate must still be found and reprinted this year.
 */
class CharacterCertificate extends Model
{
    use BelongsToSchool;

    public const ISSUED = 'ISSUED';

    public const CANCELLED = 'CANCELLED';

    public const STATUSES = [self::ISSUED, self::CANCELLED];

    /** What an issued certificate may still change: being cancelled, and being printed. */
    private const MUTABLE_AFTER_ISSUE = [
        'status', 'cancelled_at', 'cancelled_by', 'cancel_reason',
        'reprint_count', 'first_printed_at', 'last_printed_at', 'updated_at',
    ];

    /** What an edit (CharacterCertificateService::edit) may change as well. */
    private const EDITABLE = [
        'conduct_id', 'remarks', 'body', 'leaving_date', 'issue_date', 'data', 'edited_at', 'edited_by',
    ];

    /** Set only while edit() saves, so nothing else can change the wording. */
    private static bool $editing = false;

    protected $guarded = [];

    /**
     * Run a change to the wording, conduct or dates - the service's edit()
     * and nothing else.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public static function whileEditing(callable $change): mixed
    {
        self::$editing = true;

        try {
            return $change();
        } finally {
            self::$editing = false;
        }
    }

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'images' => 'array',
            'letterhead' => 'array',
            'leaving_date' => 'date',
            'issue_date' => 'date',
            'issued_at' => 'datetime',
            'edited_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'first_printed_at' => 'datetime',
            'last_printed_at' => 'datetime',
            'reprint_count' => 'integer',
            'serial' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (CharacterCertificate $certificate) {
            $allowed = self::$editing ? [...self::MUTABLE_AFTER_ISSUE, ...self::EDITABLE] : self::MUTABLE_AFTER_ISSUE;
            $changed = array_diff(array_keys($certificate->getDirty()), $allowed);

            if ($changed !== []) {
                throw new LogicException('An issued character certificate cannot change ('.implode(', ', $changed).'). Use Edit on the certificate.');
            }

            if (self::$editing && $certificate->getOriginal('status') === self::CANCELLED) {
                throw new LogicException('A cancelled character certificate is not changed.');
            }

            if ($certificate->getOriginal('status') === self::CANCELLED && $certificate->isDirty('status')) {
                throw new LogicException('A cancelled character certificate stays cancelled.');
            }
        });

        static::deleting(function () {
            throw new LogicException('A character certificate is never removed; it is cancelled, and keeps its number.');
        });
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        // A removed student's certificate is still theirs, and still printable.
        return $this->belongsTo(Student::class)->withTrashed();
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class)->withTrashed();
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class)->withTrashed();
    }

    /** @return BelongsTo<AcademicSession, $this> */
    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    /** @return BelongsTo<User, $this> */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** @return BelongsTo<User, $this> */
    public function editedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isIssued(): bool
    {
        return $this->status === self::ISSUED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [
            self::ISSUED => __('Issued'),
            self::CANCELLED => __('Cancelled'),
        ];
    }

    public function statusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? $this->status;
    }

    /** What the activity log calls it. */
    public function activityLabel(): string
    {
        return trim('Character certificate '.$this->number.' · '.($this->student?->activityLabel() ?? ''));
    }

    /** The certificate that stands - the one a student may have in a session. */
    public function scopeLive(Builder $query): void
    {
        $query->where('status', self::ISSUED);
    }
}
