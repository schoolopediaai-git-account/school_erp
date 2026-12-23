<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Support\Files\Attachment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A parent's leave note for one of their children, and what the class
 * teacher decided. Written only through ChildLeaveService. An approved note
 * is what the student register reads to put the child on leave.
 */
class ChildLeaveRequest extends Model
{
    use BelongsToSchool, BelongsToSession;

    public const PENDING = 'PENDING';

    public const APPROVED = 'APPROVED';

    public const REJECTED = 'REJECTED';

    public const CANCELLED = 'CANCELLED';

    /** In the order the screen's tabs show them. */
    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED, self::CANCELLED];

    /** A photo of a doctor's note, or a PDF. */
    public const ATTACHMENT_MIMES = Attachment::PHOTOS_AND_PDF;

    /**
     * The largest file of any kind - a PDF's limit. The real check is per
     * kind (Attachment::storeWithTypeLimits: a photo 2 MB, a PDF 3 MB); this
     * one number is kept for app builds that read `max_attachment_kb`.
     */
    public const MAX_ATTACHMENT_KB = Attachment::PDF_MAX_KB;

    /** The longest note a parent can send in one go, in calendar days. */
    public const MAX_SPAN_DAYS = 31;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
            'days' => 'integer',
            'attachment_bytes' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** @return BelongsTo<User, $this> */
    public function askedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /**
     * @param  Builder<ChildLeaveRequest>  $query
     * @return Builder<ChildLeaveRequest>
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', self::APPROVED);
    }

    /**
     * Covers a date, whatever else is true of it.
     *
     * @param  Builder<ChildLeaveRequest>  $query
     * @return Builder<ChildLeaveRequest>
     */
    public function scopeCovering(Builder $query, string $date): Builder
    {
        return $query->whereDate('from_date', '<=', $date)->whereDate('to_date', '>=', $date);
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::PENDING => __('Waiting'),
            self::APPROVED => __('Approved'),
            self::REJECTED => __('Not approved'),
            default => __('Taken back'),
        };
    }

    /** "12/09/2026" or "12/09 – 15/09/2026". */
    public function dateLabel(): string
    {
        if ($this->from_date->isSameDay($this->to_date)) {
            return $this->from_date->format('d/m/Y');
        }

        return $this->from_date->format('d/m').' – '.$this->to_date->format('d/m/Y');
    }

    /** "VI / A", or "VI" for a class that is not split - as Enrollment says it. */
    public function classLabel(): string
    {
        $class = $this->schoolClass?->code;

        if (! $class) {
            return '—';
        }

        $section = $this->section?->name;

        return $section ? "{$class} / {$section}" : $class;
    }

    public function hasAttachment(): bool
    {
        return $this->attachment_path !== null;
    }

    public function attachmentLabel(): ?string
    {
        if (! $this->hasAttachment()) {
            return null;
        }

        return Attachment::label($this->attachment_mime, $this->attachment_name, (int) $this->attachment_bytes);
    }
}
