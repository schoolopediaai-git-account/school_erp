<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Section extends Model
{
    use BelongsToSchool, HasFactory, RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * The classes running this section in the session picked in the top bar
     * (or the one given).
     *
     * @return BelongsToMany<SchoolClass, $this>
     */
    public function schoolClasses(?int $sessionId = null): BelongsToMany
    {
        return SchoolClass::inSession(
            $this->belongsToMany(SchoolClass::class, 'school_class_section')
                ->withPivot(['id', 'capacity', 'room_id', 'is_active', 'academic_session_id'])
                ->withTimestamps(),
            $sessionId,
        );
    }

    /** @return HasMany<Enrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }
}
