<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use App\Support\Files\Attachment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One application for leave, and what became of it. Approved requests are
 * what a balance counts and what the staff register reads.
 */
class LeaveRequest extends Model
{
    use BelongsToSchool, BelongsToSession;

    public const PENDING = 'PENDING';

    public const APPROVED = 'APPROVED';

    public const REJECTED = 'REJECTED';

    public const CANCELLED = 'CANCELLED';

    /** First or second half of a single day. */
    public const HALVES = ['FIRST', 'SECOND'];

    /**
     * A photo or a PDF with the application - a doctor's note. Each kind has
     * its own limit (Attachment::storeWithTypeLimits: a photo 2 MB, a PDF 3 MB).
     */
    public const ATTACHMENT_MIMES = Attachment::PHOTOS_AND_PDF;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
            'days' => 'decimal:1',
            'attachment_bytes' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function hasAttachment(): bool
    {
        return $this->attachment_path !== null;
    }

    /** "PDF · 240 KB", or null with no file. */
    public function attachmentLabel(): ?string
    {
        return $this->hasAttachment()
            ? Attachment::label($this->attachment_mime, $this->attachment_name, (int) $this->attachment_bytes)
            : null;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::PENDING);
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', self::APPROVED);
    }

    /** Covers a date, whatever else is true of it. */
    public function scopeCovering(Builder $query, string $date): Builder
    {
        return $query->whereDate('from_date', '<=', $date)->whereDate('to_date', '>=', $date);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::PENDING => __('Waiting'),
            self::APPROVED => __('Approved'),
            self::REJECTED => __('Refused'),
            default => __('Cancelled'),
        };
    }

    /** "12/09/2026" or "12/09 – 15/09/2026", with the half day said. */
    public function dateLabel(): string
    {
        if ($this->from_date->isSameDay($this->to_date)) {
            return $this->from_date->format('d/m/Y').($this->half_day
                ? ' · '.($this->half_day === 'FIRST' ? __('first half') : __('second half'))
                : '');
        }

        return $this->from_date->format('d/m').' – '.$this->to_date->format('d/m/Y');
    }
}
