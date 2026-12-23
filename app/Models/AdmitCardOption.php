<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * Admit card choices for the whole school (one row a school): whether the
 * admission no. is printed, and the principal's signature PNG (a path on the
 * private disk). Written only through AdmitCardService.
 *
 * @property bool $show_admission_no
 * @property ?string $principal_signature
 * @property bool $sign_student
 * @property bool $sign_class_teacher
 * @property bool $sign_accounts
 */
class AdmitCardOption extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'show_admission_no' => 'boolean',
            'sign_student' => 'boolean',
            'sign_class_teacher' => 'boolean',
            'sign_accounts' => 'boolean',
        ];
    }
}
