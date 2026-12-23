<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use Database\Factories\Payroll\SalaryTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A ready-made salary shape - "TGT Teacher", "Peon" (payroll design §4.3).
 *
 * Only a default: what is paid is each staff member's own effective-dated
 * structure. Changing a template writes new structure versions from a chosen
 * date (SalarySetupService), so a template needs no versions of its own.
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property bool $is_active
 * @property int $sort_order
 */
class SalaryTemplate extends Model
{
    /** @use HasFactory<SalaryTemplateFactory> */
    use BelongsToSchool, HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @return HasMany<SalaryTemplateLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SalaryTemplateLine::class, 'template_id');
    }

    /** @return HasMany<StaffSalaryStructure, $this> */
    public function structures(): HasMany
    {
        return $this->hasMany(StaffSalaryStructure::class, 'template_id');
    }
}
