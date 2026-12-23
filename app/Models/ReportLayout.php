<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A report card as the school prints it: its uploaded pages and where each
 * value sits on them, for a range of classes. Written only through
 * ReportLayoutService; the keys of `fields` are App\Support\Exams\LayoutFields'.
 */
class ReportLayout extends Model
{
    use BelongsToSchool;

    public const PAPERS = ['A4', 'A3', 'LETTER'];

    public const ORIENTATIONS = ['portrait', 'landscape'];

    /** Private: a report card is the school's, not a public file. */
    public const DISK = 'local';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'pages' => 'array',
            'fields' => 'array',
            'print_background' => 'boolean',
            'print_letterhead' => 'boolean',
            'letterhead_mm' => 'float',
        ];
    }

    /** @return BelongsToMany<SchoolClass, $this> */
    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'report_layout_classes')
            ->withPivot(['school_id'])
            ->withTimestamps();
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** The room kept blank at the top of the first page for the letterhead, in mm (0: none). */
    public function letterheadRoomMm(): float
    {
        return max(0.0, (float) $this->letterhead_mm);
    }

    /** Paper size in mm, [width, height], turned for the orientation. */
    public function paperMm(): array
    {
        [$w, $h] = match ($this->paper) {
            'A3' => [297, 420],
            'LETTER' => [215.9, 279.4],
            default => [210, 297],
        };

        return $this->orientation === 'landscape' ? [$h, $w] : [$w, $h];
    }
}
