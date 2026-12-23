<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Services\StudentService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A parent or guardian - kept once per family (the Parent ID), and read by
 * every child in it. `student_id` is only the child they were first recorded
 * through.
 */
class Guardian extends Model
{
    use BelongsToSchool, HasFactory, HasLookups, RecordsActivity;

    protected $guarded = [];

    /**
     * FATHER and MOTHER are built-in codes the student record relies on
     * (Student::father()); a school's own relationships sit beside them.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookupAttributes(): array
    {
        return [
            'relationship' => ['relationship', 'relationship_id'],
            'qualification_code' => ['qualification', 'qualification_id'],
        ];
    }

    /**
     * A guardian recorded the old way - against a child, with no family - is
     * put in that child's family, making one if the child has none yet
     * (seeders and imports that write guardians directly).
     */
    protected static function booted(): void
    {
        static::saving(function (Guardian $guardian) {
            if ($guardian->family_id || ! $guardian->student_id) {
                return;
            }

            $student = Student::query()->find($guardian->student_id);

            if ($student && ! $student->family_id) {
                $student->forceFill(['family_id' => app(StudentService::class)->newFamily($student->school_id)->id])->saveQuietly();
            }

            $guardian->family_id = $student?->family_id;
        });
    }

    protected function casts(): array
    {
        return [
            'annual_income' => 'decimal:2',
            'is_primary_contact' => 'boolean',
        ];
    }

    public function hasPhoto(): bool
    {
        return $this->photo_path !== null;
    }

    /** The photograph, through the route that checks who is asking; cache-busted on change. */
    public function photoUrl(): ?string
    {
        return $this->hasPhoto()
            ? route('files.guardian', ['guardian' => $this, 'v' => $this->updated_at?->timestamp])
            : null;
    }

    /** @return BelongsTo<Family, $this> */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    /** @return BelongsTo<Student, $this> the child they were first recorded through */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * How this parent signs in, if they do (Parents -> Login access).
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The guardian's row in the Relationship list, through the
     * relationship_id foreign key.
     *
     * @return BelongsTo<Lookup, $this>
     */
    public function relationshipLookup(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'relationship_id');
    }

    /**
     * "Father", "Mother" - as the school names the relationship, read through
     * relationship_id: the joined row when loaded, else the same id in the
     * request's cached list (a list of a hundred guardians, one query).
     */
    public function relationshipLabel(): string
    {
        $name = $this->relationLoaded('relationshipLookup')
            ? $this->relationshipLookup?->name
            : $this->lookupLabel('relationship');

        return $name ?? __('Parent');
    }

    /**
     * What the activity log calls this parent: "Father: Ram Kumar". Every
     * change to a parent is logged (owner, 2026-12-08) and shown on Students
     * -> Student change log against each child of the family.
     */
    public function activityLabel(): string
    {
        return trim($this->relationshipLabel().': '.$this->name);
    }

    /**
     * What a removed parent was, written on the "removed" log row. The row
     * is gone from guardians afterwards, so family_id here is the only way
     * the Student change log can still name the children it belonged to.
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function activityDeletedFields(): array
    {
        $fields = [];

        foreach (['family_id', 'name', 'mobile', 'email', 'occupation'] as $field) {
            if ($this->getAttribute($field) !== null && $this->getAttribute($field) !== '') {
                $fields[$field] = ['from' => $this->getAttribute($field), 'to' => null];
            }
        }

        return $fields;
    }
}
