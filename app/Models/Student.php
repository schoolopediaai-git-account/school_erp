<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use BelongsToSchool, HasFactory, HasLookups, SoftDeletes;

    /**
     * Vocabularies live in `lookups` and the columns hold ids, but everything
     * outside this class - form, seeder, factory, API - keeps speaking codes
     * (ADR-017).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookupAttributes(): array
    {
        return [
            'gender' => ['gender', 'gender_id'],
            'category_code' => ['category', 'category_id'],
            'religion_code' => ['religion', 'religion_id'],
            'mother_tongue_code' => ['mother_tongue', 'mother_tongue_id'],
            'blood_group' => ['blood_group', 'blood_group_id'],
            'nationality' => ['nationality', 'nationality_id'],
            'emergency_relationship' => ['relationship', 'emergency_relationship_id'],
        ];
    }

    /**
     * The board is the school's, not the student's (ADR-019). It is read here
     * so that call sites do not each reach for the school themselves.
     */
    public function boardCode(): ?string
    {
        return $this->school?->board_code ?? app(SchoolContext::class)->school()?->board_code;
    }

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'admission_date' => 'date',
            'dob' => 'date',
            'tc_date' => 'date',
            'is_rte' => 'boolean',
            'is_single_girl_child' => 'boolean',
            'is_single_parent' => 'boolean',
            'is_cwsn' => 'boolean',
            'needs_transport' => 'boolean',
        ];
    }

    /** @return HasMany<Enrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    /**
     * The enrolment for the current session. A student has one per session, so
     * "their class" is only ever a question with a session attached (6.2).
     *
     * @return HasOne<Enrollment, $this>
     */
    public function currentEnrollment(): HasOne
    {
        $sessionId = app(SchoolContext::class)->sessionId();

        // The constraint goes inside ofMany's closure, not before it:
        // latestOfMany builds its own aggregate subquery and a where() chained
        // ahead of it is dropped, so the student silently shows last year's
        // class. Caught by a test that switched sessions and got the wrong one.
        return $this->hasOne(Enrollment::class)->ofMany(
            ['academic_session_id' => 'max'],
            fn ($query) => $sessionId ? $query->where('academic_session_id', $sessionId) : $query,
        );
    }

    /** @return HasMany<Guardian, $this> */
    public function guardians(): HasMany
    {
        return $this->hasMany(Guardian::class);
    }

    /** @return HasOne<Guardian, $this> */
    public function father(): HasOne
    {
        return $this->hasOne(Guardian::class)->where('relationship', 'FATHER');
    }

    /** @return HasOne<Guardian, $this> */
    public function mother(): HasOne
    {
        return $this->hasOne(Guardian::class)->where('relationship', 'MOTHER');
    }

    /** @return HasMany<StudentDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(StudentDocument::class);
    }

    /**
     * The student's photograph: the most recent one uploaded, replacing rather
     * than removing the older ones, so the file history stays intact.
     *
     * The constraint goes inside ofMany's closure, not chained ahead of it -
     * latestOfMany builds its own aggregate subquery and drops a where() that
     * came before it, which here meant "the latest document of any type" and
     * would have put a caste certificate on the register. Same trap as
     * currentEnrollment.
     *
     * @return HasOne<StudentDocument, $this>
     */
    public function photo(): HasOne
    {
        return $this->hasOne(StudentDocument::class)->ofMany(
            ['id' => 'max'],
            fn ($query) => $query->where('type', 'student_photo'),
        );
    }

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name])));
    }

    /** Age on 31 March of the current session - the age every board asks for. */
    public function ageOnCutoff(?int $year = null): ?int
    {
        if (! $this->dob) {
            return null;
        }

        $year ??= (int) now()->format('n') >= 4 ? (int) now()->format('Y') + 1 : (int) now()->format('Y');

        return $this->dob->diffInYears(now()->setDate($year, 3, 31));
    }

    /**
     * @param  Builder<Student>  $query
     * @return Builder<Student>
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term) {
            $q->where('first_name', 'like', "%{$term}%")
                ->orWhere('last_name', 'like', "%{$term}%")
                ->orWhere('admission_no', 'like', "%{$term}%");
        });
    }
}
