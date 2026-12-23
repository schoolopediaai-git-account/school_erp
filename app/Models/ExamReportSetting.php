<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * The rules the exam reports work by - one row per school. Read and written
 * only through ExamSheetService (settings(), saveSettings()); its defaults are
 * the old ERP's (docs/reference/sophia-exam-reports.md §8).
 */
class ExamReportSetting extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['rules' => 'array'];
    }
}
