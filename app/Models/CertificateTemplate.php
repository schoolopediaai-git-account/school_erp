<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * The school's own wording for a certificate it writes itself, one per kind
 * (M14-04). Written only through CharacterCertificateService, and always read
 * through CharacterCertificateLayout::normalise.
 */
class CertificateTemplate extends Model
{
    use BelongsToSchool;

    public const CHARACTER = 'CHARACTER';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['design' => 'array'];
    }
}
