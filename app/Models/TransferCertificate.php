<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One transfer certificate (M14-02). Written only through
 * TransferCertificateService.
 *
 * A DRAFT is the office's working copy: every item can change. Once ISSUED it
 * is a legal document and **the model refuses to change what was printed** -
 * the number, the snapshot, the letterhead, the PDF. A mistake on an issued
 * TC is corrected by cancelling it (it keeps its number) and issuing a new
 * one, never by editing. The same goes for deleting: only a draft can go.
 *
 * Not session-scoped: the TC register runs across the years, and last year's
 * certificate must still be found and reprinted this year.
 */
class TransferCertificate extends Model
{
    use BelongsToSchool;

    public const DRAFT = 'DRAFT';

    public const ISSUED = 'ISSUED';

    public const CANCELLED = 'CANCELLED';

    public const STATUSES = [self::DRAFT, self::ISSUED, self::CANCELLED];

    /** What an issued TC may still change: being cancelled, and being printed. */
    private const MUTABLE_AFTER_ISSUE = [
        'status', 'cancelled_at', 'cancelled_by', 'cancel_reason',
        'reprint_count', 'first_printed_at', 'last_printed_at', 'updated_at',
        // The PDF is written once, right after the number is given, in the
        // same transaction; a lost file may be written again from the snapshot.
        'pdf_path', 'pdf_sha256',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'letterhead' => 'array',
            'application_date' => 'date',
            'issue_date' => 'date',
            'dues_at_issue' => 'decimal:2',
            'issued_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'first_printed_at' => 'datetime',
            'last_printed_at' => 'datetime',
            'reprint_count' => 'integer',
            'serial' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (TransferCertificate $tc) {
            if ($tc->getOriginal('status') === self::DRAFT) {
                return;
            }

            $changed = array_diff(array_keys($tc->getDirty()), self::MUTABLE_AFTER_ISSUE);

            if ($changed !== []) {
                throw new LogicException('An issued transfer certificate cannot change ('.implode(', ', $changed).'). Cancel it and issue another.');
            }

            // Cancelled is the end: it is never issued again.
            if ($tc->getOriginal('status') === self::CANCELLED && $tc->isDirty('status')) {
                throw new LogicException('A cancelled transfer certificate stays cancelled.');
            }
        });

        static::deleting(function (TransferCertificate $tc) {
            if ($tc->getOriginal('status') !== self::DRAFT) {
                throw new LogicException('Only a draft transfer certificate can be removed; an issued one is cancelled.');
            }
        });
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        // A removed student's TC is still theirs, and still printable.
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
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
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
            self::DRAFT => __('Draft'),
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
        $who = $this->student?->activityLabel() ?? '';

        return trim(($this->number ? 'TC '.$this->number.' · ' : 'Draft TC · ').$who);
    }

    /** A draft or an issued TC - the one a student may have at a time. */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn('status', [self::DRAFT, self::ISSUED]);
    }
}
