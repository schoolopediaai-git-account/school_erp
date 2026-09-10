<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Classes, sections, academic sessions and the school profile.
 *
 * The rules that live here are the ones a screen must not be trusted with:
 * what may be deleted, and that exactly one session is the school default.
 */
class AcademicStructureService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly UploadHandler $uploads,
    ) {}

    // ---------------------------------------------------------------- classes

    /** @param array<string, mixed> $data */
    public function saveClass(array $data, ?SchoolClass $class = null): SchoolClass
    {
        return DB::transaction(function () use ($data, $class) {
            $attributes = [
                'code' => $data['code'],
                'name' => $data['name'],
                'sequence' => (int) ($data['sequence'] ?? 0),
                'stream_code' => $data['stream_code'] ?? null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ];

            if ($class) {
                $class->update($attributes);

                return $class;
            }

            return SchoolClass::create($attributes);
        });
    }

    /**
     * A class with enrolments is never deleted. Those enrolments are what last
     * year's marksheet resolves against, and a dangling one is a report that
     * silently loses students.
     */
    public function deleteClass(SchoolClass $class): void
    {
        if ($class->enrollments()->exists()) {
            throw new RuntimeException(
                'This class has students enrolled against it. Mark it inactive instead - deleting it would break their records.'
            );
        }

        DB::transaction(function () use ($class) {
            $class->sections()->detach();
            $class->delete();
        });
    }

    // --------------------------------------------------------------- sections

    /** @param array<string, mixed> $data */
    public function saveSection(array $data, ?Section $section = null): Section
    {
        $attributes = [
            'name' => $data['name'],
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        if ($section) {
            $section->update($attributes);

            return $section;
        }

        return Section::create($attributes);
    }

    public function deleteSection(Section $section): void
    {
        if ($section->enrollments()->exists()) {
            throw new RuntimeException(
                'This section has students in it. Mark it inactive instead.'
            );
        }

        DB::transaction(function () use ($section) {
            $section->schoolClasses()->detach();
            $section->delete();
        });
    }

    // ------------------------------------------------- class-section assignment

    public function assignSection(SchoolClass $class, Section $section, ?int $capacity = null): void
    {
        $class->sections()->syncWithoutDetaching([
            $section->id => [
                'school_id' => $class->school_id,
                'capacity' => $capacity,
                'is_active' => true,
            ],
        ]);
    }

    public function detachSection(SchoolClass $class, Section $section): void
    {
        $inUse = $class->enrollments()->where('section_id', $section->id)->exists();

        if ($inUse) {
            throw new RuntimeException(
                'Students are enrolled in this class and section. Move them first, or leave the assignment in place.'
            );
        }

        $class->sections()->detach($section->id);
    }

    public function setSectionCapacity(SchoolClass $class, Section $section, ?int $capacity): void
    {
        $class->sections()->updateExistingPivot($section->id, ['capacity' => $capacity]);
    }

    // --------------------------------------------------------------- sessions

    /** @param array<string, mixed> $data */
    /**
     * Save a subject and its default marks scheme.
     *
     * A component the subject does not have is zeroed rather than left as it
     * was: switching a subject from BOTH to THEORY has to actually remove the
     * practical marks, or a marksheet keeps printing a paper nobody sat.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveSubject(array $data, ?Subject $subject = null): Subject
    {
        return DB::transaction(function () use ($data, $subject) {
            $attributes = [
                'code' => strtoupper(trim($data['code'])),
                'name' => trim($data['name']),
                'short_name' => trim((string) ($data['short_name'] ?? '')) ?: null,
                'type' => $data['type'] ?? 'THEORY',
                'category' => $data['category'] ?? 'SCHOLASTIC',
                'is_elective' => (bool) ($data['is_elective'] ?? false),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ];

            foreach (Subject::COMPONENTS as $component) {
                $applies = match ($component) {
                    'theory' => in_array($attributes['type'], ['THEORY', 'BOTH'], true),
                    'practical' => in_array($attributes['type'], ['PRACTICAL', 'BOTH'], true),
                    default => true,
                };

                // Co-scholastic subjects are graded, not marked at all.
                $applies = $applies && $attributes['category'] === 'SCHOLASTIC';

                $attributes["{$component}_max"] = $applies ? (int) ($data["{$component}_max"] ?? 0) : 0;
                $attributes["{$component}_pass"] = $applies ? (int) ($data["{$component}_pass"] ?? 0) : 0;
            }

            if ($subject) {
                $subject->update($attributes);

                return $subject->fresh();
            }

            return Subject::create($attributes + [
                'sort_order' => (Subject::max('sort_order') ?? 0) + 10,
            ]);
        });
    }

    public function deleteSubject(Subject $subject): void
    {
        $classes = $subject->schoolClasses()->count();

        if ($classes > 0) {
            // Removing it would take the subject off those classes without
            // anybody deciding to, and a marksheet would silently lose a column.
            throw new RuntimeException(trans_choice(
                '{1}:name runs in 1 class. Take it off that class first.|[2,*]:name runs in :count classes. Take it off those classes first.',
                $classes,
                ['name' => $subject->name, 'count' => $classes],
            ));
        }

        DB::transaction(fn () => $subject->delete());
    }

    /** Put a subject on a class, or take it off. */
    public function assignSubject(SchoolClass $class, Subject $subject): void
    {
        DB::transaction(function () use ($class, $subject) {
            $class->subjects()->syncWithoutDetaching([
                $subject->id => ['school_id' => $class->school_id, 'is_active' => true],
            ]);
        });
    }

    public function detachSubject(SchoolClass $class, Subject $subject): void
    {
        DB::transaction(fn () => $class->subjects()->detach($subject->id));
    }

    /**
     * Override the marks scheme for one class, or clear the override.
     *
     * An empty box means "use the subject's number" rather than zero - a school
     * that overrides only the theory paper should not have to retype the rest.
     *
     * @param  array<string, mixed>  $scheme
     */
    public function setClassSubjectScheme(SchoolClass $class, Subject $subject, array $scheme): void
    {
        $values = [];

        foreach (Subject::COMPONENTS as $component) {
            foreach (['max', 'pass'] as $part) {
                $key = "{$component}_{$part}";
                $given = $scheme[$key] ?? null;
                $values[$key] = ($given === null || $given === '') ? null : (int) $given;
            }
        }

        DB::transaction(fn () => $class->subjects()->updateExistingPivot($subject->id, $values));
    }

    public function saveSession(array $data, ?AcademicSession $session = null): AcademicSession
    {
        return DB::transaction(function () use ($data, $session) {
            $attributes = [
                'name' => $data['name'],
                'code' => $data['code'] ?? null,
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
                'note' => $data['note'] ?? null,
                'is_locked' => (bool) ($data['is_locked'] ?? false),
            ];

            $session = $session
                ? tap($session)->update($attributes)
                : AcademicSession::create($attributes);

            if (! empty($data['is_current'])) {
                $this->makeDefault($session);
            }

            return $session->refresh();
        });
    }

    /**
     * Exactly one session is the school default. Users who have not chosen
     * their own follow it; users who have are untouched.
     */
    public function makeDefault(AcademicSession $session): void
    {
        DB::transaction(function () use ($session) {
            AcademicSession::query()
                ->where('school_id', $session->school_id)
                ->whereKeyNot($session->id)
                ->update(['is_current' => false]);

            $session->forceFill(['is_current' => true])->save();
        });

        $this->context->forget();
    }

    public function deleteSession(AcademicSession $session): void
    {
        if ($session->is_current) {
            throw new RuntimeException(
                'This is the school default session. Make another session the default first.'
            );
        }

        if ($session->enrollments()->exists()) {
            throw new RuntimeException(
                'This session has enrolments in it, and they are what last year\'s reports resolve against. Lock it instead of deleting it.'
            );
        }

        $session->delete();
    }

    // ----------------------------------------------------------------- school

    /** @param array<string, mixed> $data */
    public function saveSchool(School $school, array $data, ?UploadedFile $logo = null): School
    {
        return DB::transaction(function () use ($school, $data, $logo) {
            $school->update([
                'name' => $data['name'],
                'code' => $data['code'] ?? null,
                'board_code' => $data['board_code'],
                'affiliation_no' => $data['affiliation_no'] ?? null,
                'udise_code' => $data['udise_code'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'principal_name' => $data['principal_name'] ?? null,
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'district' => $data['district'] ?? null,
                'state' => $data['state'] ?? null,
                'pin' => $data['pin'] ?? null,
                'established_year' => $data['established_year'] ?? null,
            ]);

            if ($logo) {
                $this->replaceLogo($school, $logo);
            }

            $this->context->forget();

            return $school->refresh();
        });
    }

    public function replaceLogo(School $school, UploadedFile $logo): void
    {
        $previous = $school->logo_path;
        $previousDisk = $school->logo_disk;

        // Same handler as every other upload: WebP, at least 25% smaller,
        // private disk, byte-sniffed.
        $stored = $this->uploads->store($logo, 'school/logo');

        $school->forceFill(['logo_disk' => $stored->disk, 'logo_path' => $stored->path])->save();

        if ($previous) {
            $this->uploads->delete($previous, $previousDisk);
        }
    }

    public function removeLogo(School $school): void
    {
        if (! $school->logo_path) {
            return;
        }

        $this->uploads->delete($school->logo_path, $school->logo_disk);

        $school->forceFill(['logo_disk' => null, 'logo_path' => null])->save();
    }
}
