<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Brothers and sisters in the same school. Only the link: each child keeps
 * their own guardian rows (StudentService::linkSiblings).
 */
class Family extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    /** @return HasMany<Student, $this> */
    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }
}
