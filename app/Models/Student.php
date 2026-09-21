<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Student extends Model
{
    use BelongsToSchool, HasFactory, HasLookups, RecordsActivity, SoftDeletes;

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
            'permanent_state_code' => ['state', 'permanent_state_id'],
            'prev_board_code' => ['board', 'prev_board_id'],
            'concession_type_code' => ['concession_type', 'concession_type_id'],
            // The code branches on these two; the columns beside them keep the
            // built-in behaviour (lookupBehaviourColumns).
            'admission_type_code' => ['admission_type', 'admission_type_id'],
            'status_code' => ['student_status', 'status_id'],
        ];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourColumns(): array
    {
        return [
            'admission_type_code' => 'admission_type',
            'status_code' => 'status',
        ];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourDefaults(): array
    {
        return ['admission_type_code' => 'NEW', 'status_code' => 'ACTIVE'];
    }

    /** @return BelongsTo<SchoolClass, $this> the class they last attended elsewhere */
    public function prevClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'prev_class_id');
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

    /**
     * The parents and guardians - the family's, shared with every brother and
     * sister, so a change made on one child's record is on all of them.
     *
     * @return HasMany<Guardian, $this>
     */
    public function guardians(): HasMany
    {
        return $this->hasMany(Guardian::class, 'family_id', 'family_id');
    }

    /** @return BelongsTo<Family, $this> */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    /**
     * Everyone in this child's family, this child included - a relation, so a
     * list can eager-load it. `siblings()` is the same without them.
     *
     * @return HasMany<Student, $this>
     */
    public function familyMembers(): HasMany
    {
        return $this->hasMany(Student::class, 'family_id', 'family_id');
    }

    /** @return Collection<int, Student> brothers and sisters in this school */
    public function siblings(): Collection
    {
        if (! $this->family_id) {
            return collect();
        }

        return $this->familyMembers->reject(fn (Student $member) => $member->is($this))->values();
    }

    /** @return HasMany<FeeConcessionGrant, $this> what the fee module has given them */
    public function feeConcessionGrants(): HasMany
    {
        return $this->hasMany(FeeConcessionGrant::class);
    }

    /** @return HasOne<Guardian, $this> the family's father */
    public function father(): HasOne
    {
        return $this->hasOne(Guardian::class, 'family_id', 'family_id')->where('relationship_id', app(LookupCatalogue::class)->id('relationship', 'FATHER'));
    }

    /** @return HasOne<Guardian, $this> the family's mother */
    public function mother(): HasOne
    {
        return $this->hasOne(Guardian::class, 'family_id', 'family_id')->where('relationship_id', app(LookupCatalogue::class)->id('relationship', 'MOTHER'));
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
            // Whichever document types the school says are the student's photo.
            fn ($query) => $query->whereIn('type_id', app(LookupCatalogue::class)->idsMappedTo('student_document_type', 'PHOTO')),
        );
    }

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name])));
    }

    /**
     * What the activity log calls this student.
     *
     * Their name, with the admission number after it - the log is read by
     * somebody looking for a person, not for a row id, and two children in a
     * school of four hundred share a name often enough to matter.
     */
    public function activityLabel(): string
    {
        return trim($this->fullName().' ('.$this->admission_no.')');
    }

    /** Age on 31 March of the current session - the age every board asks for. */
    public function ageOnCutoff(?int $year = null): ?int
    {
        if (! $this->dob) {
            return null;
        }

        $year ??= (int) now()->format('n') >= 4 ? (int) now()->format('Y') + 1 : (int) now()->format('Y');

        // Whole years: Carbon 3 returns a fraction (12.8), and a board's age
        // question is answered in completed years.
        return (int) floor($this->dob->diffInYears(now()->setDate($year, 3, 31)));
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
