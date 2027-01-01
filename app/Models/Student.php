<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SyncsDistrictNames;
use App\Services\LwtcService;
use App\Services\TransferCertificateService;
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
    use BelongsToSchool, HasFactory, HasLookups, RecordsActivity, SoftDeletes, SyncsDistrictNames;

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
            'current_state_code' => ['state', 'current_state_id'],
            'prev_board_code' => ['board', 'prev_board_id'],
            // The board they study under here: one the school offers.
            'board_code' => ['board', 'board_id'],
            'concession_type_code' => ['concession_type', 'concession_type_id'],
            // The code branches on these two; the columns beside them keep the
            // built-in behaviour (lookupBehaviourColumns).
            'admission_type_code' => ['admission_type', 'admission_type_id'],
            'status_code' => ['student_status', 'status_id'],
        ];
    }

    /**
     * District ids and the text copied beside them (SyncsDistrictNames).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function districtColumns(): array
    {
        return [
            'permanent_district_id' => ['permanent_district', 'permanent_state_id'],
            'current_district_id' => ['current_district', 'current_state_id'],
        ];
    }

    /**
     * The permanent address's columns, by the current address column each one
     * is copied into while current_same_as_permanent is ticked.
     */
    public const CURRENT_FROM_PERMANENT = [
        'current_address' => 'permanent_address',
        'current_city' => 'permanent_city',
        'current_district' => 'permanent_district',
        'current_district_id' => 'permanent_district_id',
        'current_state_id' => 'permanent_state_id',
        'current_pin' => 'permanent_pin',
    ];

    /**
     * "Same as permanent address" ticked: the current address is a copy of the
     * permanent one, written on every save - so every reader (reports, ID
     * cards, the API) can read current_* alone, and a permanent address
     * changed anywhere (the form, the Parents page, an import) carries the
     * current one with it. Registered after SyncsDistrictNames (booted runs
     * after the traits boot), so the district text it copies is already the
     * list's spelling.
     */
    protected static function booted(): void
    {
        static::saving(function (Student $student) {
            // A new row with no value takes the column's default: ticked.
            if (! $student->exists && $student->getAttribute('current_same_as_permanent') === null) {
                $student->setAttribute('current_same_as_permanent', true);
            }

            if (! $student->getAttribute('current_same_as_permanent')) {
                return;
            }

            foreach (self::CURRENT_FROM_PERMANENT as $current => $permanent) {
                $student->setAttribute($current, $student->getAttribute($permanent));
            }
        });

        // Status became LWTC, or stopped being it, by any road (an import,
        // Edit student, a script): Fees -> LWTC students follows (owner
        // 2026-11-12). Mark as LWTC and Make active again do it themselves.
        static::created(function (Student $student) {
            if ($student->status === LwtcService::STATUS) {
                app(LwtcService::class)->follow($student);
            }
        });

        static::updated(function (Student $student) {
            if ($student->wasChanged('status')) {
                // TRANSFERRED takes the child off the roll the same way
                // (owner, 2026-11-24); issue/cancel TC do it themselves.
                app(TransferCertificateService::class)->followStatus($student, $student->getOriginal('status'));

                $before = $student->getOriginal('status_id');
                app(LwtcService::class)->follow($student, $before !== null ? (int) $before : null);
            }
        });
    }

    /** @return BelongsTo<District, $this> the district the child lives in now, from the district list */
    public function currentDistrict(): BelongsTo
    {
        return $this->belongsTo(District::class, 'current_district_id');
    }

    /** Whether the child lives somewhere other than the permanent address. */
    public function livesElsewhere(): bool
    {
        if ($this->current_same_as_permanent ?? true) {
            return false;
        }

        foreach (self::CURRENT_FROM_PERMANENT as $current => $permanent) {
            if ((string) $this->getAttribute($current) !== (string) $this->getAttribute($permanent)) {
                return true;
            }
        }

        return false;
    }

    /** @return BelongsTo<District, $this> the home (permanent address) district, from the district list */
    public function permanentDistrict(): BelongsTo
    {
        return $this->belongsTo(District::class, 'permanent_district_id');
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
            'current_same_as_permanent' => 'boolean',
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

    /**
     * The parent a print names under the student (fee receipt, instalment
     * statement): the father, else the mother (owner, 2026-11-21). The label
     * is the guardian's own relationship, joined through its foreign key
     * (guardians.relationship_id -> lookups) - never a word typed in a page.
     * Nobody on record: the Relationship list's father row, by its id, and a dash.
     *
     * @return array{label: string, name: string}
     */
    public function printedParent(): array
    {
        $guardian = $this->namedParent();

        if ($guardian !== null) {
            return ['label' => $guardian->relationshipLabel(), 'name' => (string) $guardian->name];
        }

        $fatherRow = Lookup::query()->find(app(LookupCatalogue::class)->id('relationship', 'FATHER'));

        return ['label' => $fatherRow?->name ?? __('Parent'), 'name' => '—'];
    }

    /**
     * The parent to name for this child: the father when his name is on
     * record, else the mother when hers is, else nobody. Lists that call it
     * for many students eager-load father.relationshipLookup and
     * mother.relationshipLookup first.
     */
    public function namedParent(): ?Guardian
    {
        $this->loadMissing(['father.relationshipLookup', 'mother.relationshipLookup']);

        return collect([$this->father, $this->mother])->first(fn (?Guardian $g) => filled($g?->name));
    }

    /** namedParent() as one line - "Father: Jai Singh · 9785101424" - or null when nobody is named. */
    public function namedParentLine(): ?string
    {
        $parent = $this->namedParent();

        if ($parent === null) {
            return null;
        }

        return $parent->relationshipLabel().': '.$parent->name.(filled($parent->mobile) ? ' · '.$parent->mobile : '');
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
     * Whether the RTE badge belongs beside this student's name.
     *
     * The same rule as <x-rte-badge> and the Students page's "RTE students"
     * list: ticked as RTE, or given RTE as the fee concession. For lists
     * whose rows are plain arrays, which pass `rte` to the badge.
     */
    public function isRte(): bool
    {
        if ((bool) $this->is_rte) {
            return true;
        }

        $rteConcession = app(LookupCatalogue::class)->find('concession_type', 'RTE');

        return $rteConcession !== null && (int) $this->concession_type_id === $rteConcession;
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
                ->orWhere('admission_no', 'like', "%{$term}%")
                // The whole name typed out, with or without the middle name.
                ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", ["%{$term}%"])
                ->orWhereRaw("CONCAT_WS(' ', first_name, NULLIF(middle_name, ''), last_name) LIKE ?", ["%{$term}%"]);
        });
    }
}
