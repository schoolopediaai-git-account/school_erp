<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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

    /** @return HasMany<Guardian, $this> the parents and guardians, kept once here */
    public function guardians(): HasMany
    {
        return $this->hasMany(Guardian::class);
    }

    /** @return HasOne<Guardian, $this> */
    public function father(): HasOne
    {
        return $this->hasOne(Guardian::class)->where('relationship_id', app(LookupCatalogue::class)->id('relationship', 'FATHER'));
    }

    /** @return HasOne<Guardian, $this> */
    public function mother(): HasOne
    {
        return $this->hasOne(Guardian::class)->where('relationship_id', app(LookupCatalogue::class)->id('relationship', 'MOTHER'));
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
