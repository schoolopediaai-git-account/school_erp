<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A student's parents, as the school knows them: one Parent ID
 * (SPH-PAR-00001) shared by brothers and sisters. The parents' own details
 * stay on each child's guardian rows (StudentService::linkSiblings copies
 * them across when a child joins); the family is what ties the children
 * together.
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

    /**
     * The child whose record speaks for the parents: the one admitted most
     * recently, whose details were typed or checked last.
     */
    public function latestChild(): ?Student
    {
        return $this->students->sortByDesc('id')->first();
    }
}
