<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * One report's print settings for the school, saved from its print view
 * (PrintSettingController): paper, orientation, margin, lines and look -
 * each section's text size change (pt) and bold. Read by
 * PrintablePdf::printView() as the report's starting choices.
 *
 * @property string $report_key
 * @property array{paper?: string, orientation?: string, margin?: string, lines?: string, look?: array<string, array{size: float, bold: bool}>} $settings
 */
class PrintSetting extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
