<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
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
    use BelongsToSchool, HasFactory, HasLookups;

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
}
