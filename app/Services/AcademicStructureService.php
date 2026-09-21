<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Lookups\LookupChoice;
use App\Support\Printing\Letterhead;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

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
                'stream_code' => ($data['stream_code'] ?? null) ?: null,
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
            throw new DomainRefusal(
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
            throw new DomainRefusal(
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
            throw new DomainRefusal(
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

    /**
     * One of the subject's list choices: the school's value, and the built-in
     * behaviour it has.
     *
     * A caller that names the school's value (the Subjects screen) gets that
     * value's behaviour. A caller that names only a behaviour (the seeders, the
     * API, older code - `'type' => 'BOTH'`) gets the value of that code, or the
     * first one that behaves like it - unless the subject already holds a value
     * that behaves that way, which it keeps. A caller that names neither keeps
     * what the subject has, and a new subject gets the default.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string}|null [value code, behaviour]
     */
    private function listChoice(string $type, array $data, string $codeKey, string $behaviourKey, ?Subject $subject, ?string $default): ?array
    {
        return LookupChoice::resolve(
            $type,
            isset($data[$codeKey]) ? (string) $data[$codeKey] : null,
            isset($data[$behaviourKey]) ? (string) $data[$behaviourKey] : null,
            $subject?->{$codeKey},
            $subject?->{$behaviourKey},
            $default,
            $codeKey,
        );
    }

    /**
     * The subject's kind: the one asked for, else the kind named like the
     * part asked for (`category`), else what it has, else the first kind a
     * new subject is marked in.
     *
     * @param  array<string, mixed>  $data
     */
    private function subjectKind(array $data, ?Subject $subject): string
    {
        $catalogue = app(LookupCatalogue::class);
        $asked = trim((string) ($data['kind_code'] ?? '')) ?: trim((string) ($data['category'] ?? ''));

        if ($asked !== '') {
            if ($catalogue->find('subject_kind', $asked) === null) {
                throw DomainRefusal::forField('kind_code', __('That choice is not on the list. Pick another, or add it under Settings → Lists.'));
            }

            return $asked;
        }

        return $subject?->kind_code
            ?? $catalogue->firstMappedTo('subject_kind', 'MARKS')
            ?? 'SCHOLASTIC';
    }

    /**
     * Save a subject: what it is, how it is examined, where it shows, and the
     * percentage it takes to pass.
     *
     * No marks distribution is written here. What theory, practical and
     * internal are each out of is set per exam in exam setup (M11-02); the old
     * marks columns keep their numbers for that to import, and nothing here
     * touches them.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveSubject(array $data, ?Subject $subject = null): Subject
    {
        return DB::transaction(function () use ($data, $subject) {
            $catalogue = app(LookupCatalogue::class);

            [$sourceCode, $source] = $this->listChoice('subject_source', $data, 'source_code', 'source', $subject, 'BOARD');
            [$typeCode, $type] = $this->listChoice('subject_exam_type', $data, 'exam_type_code', 'type', $subject, 'THEORY');
            // A kind is its own part of the report card, so its code is also
            // the part (`category`). Older callers name only the part.
            $kind = $this->subjectKind($data, $subject);
            $category = $kind;

            $attributes = [
                'code' => strtoupper(trim($data['code'])),
                'source' => $source,
                'source_code' => $sourceCode,
                'name' => trim($data['name']),
                'short_name' => trim((string) ($data['short_name'] ?? '')) ?: null,
                'type' => $type,
                'exam_type_code' => $typeCode,
                'category' => $category,
                'kind_code' => $kind,
                'is_elective' => (bool) ($data['is_elective'] ?? false),
                'is_active' => (bool) ($data['is_active'] ?? true),
                // Kept in catalogue order, and only codes the app knows: a
                // module code nobody reads is a checkbox that does nothing.
                'modules' => array_values(array_intersect(
                    Subject::MODULES,
                    $data['modules'] ?? Subject::defaultModules($source),
                )),
            ];

            // How its result is recorded. A caller that does not say leaves an
            // existing subject's alone; a new one starts the way its report
            // card part says - graded in a co-scholastic part, marked otherwise.
            $result = $this->listChoice('subject_result', $data, 'result_code', 'result_as', $subject,
                $catalogue->mapsTo('subject_kind', $kind) ?? 'MARKS');

            if ($result) {
                [$attributes['result_code'], $attributes['result_as']] = $result;
            }

            // One pass mark for the subject, as a percentage of whatever an
            // exam is marked out of. Kept while the subject is graded, so
            // switching it back to marks does not lose the number - a graded
            // subject simply does not read it (Subject::passMark()). A caller
            // that does not mention it leaves an existing subject's alone.
            if (array_key_exists('pass_percent', $data)) {
                $pass = $data['pass_percent'];
                // Blank is "no pass mark", never 0.
                $attributes['pass_percent'] = ($pass === null || $pass === '') ? null : max(1, min(100, (int) $pass));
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

    /**
     * The subject's result type, from the school's list (a built-in code such
     * as GRADE works too) - decided by the admin or the principal. Whoever
     * calls this has been checked for `subjects.result`.
     */
    public function setResultAs(Subject $subject, string $result): Subject
    {
        [$code, $behaviour] = $this->listChoice('subject_result', ['result_code' => $result], 'result_code', 'result_as', $subject, null);

        $subject->update(['result_code' => $code, 'result_as' => $behaviour]);

        return $subject->fresh();
    }

    public function deleteSubject(Subject $subject): void
    {
        $classes = $subject->schoolClasses()->count();

        if ($classes > 0) {
            // Removing it would take the subject off those classes without
            // anybody deciding to, and a marksheet would silently lose a column.
            throw new DomainRefusal(trans_choice(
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
            throw new DomainRefusal(
                'This is the school default session. Make another session the default first.'
            );
        }

        if ($session->enrollments()->exists()) {
            throw new DomainRefusal(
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
            // The school's board from its list, or - from older callers - just
            // the built-in board, which the model maps to a value (HasLookups).
            $board = ($data['board'] ?? null)
                ? ['board' => $data['board']]
                : ['board_code' => $data['board_code']];

            $school->update($board + [
                'name' => $data['name'],
                'code' => $data['code'] ?? null,
                'affiliation_no' => $data['affiliation_no'] ?? null,
                'udise_code' => $data['udise_code'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'website' => $data['website'] ?? null,
                'principal_name' => $data['principal_name'] ?? null,
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'district' => $data['district'] ?? null,
                'state_code' => ($data['state_code'] ?? null) ?: null,
                'pin' => $data['pin'] ?? null,
                'established_year' => $data['established_year'] ?? null,
            ]);

            // Only when the caller sends it: an older caller that does not know
            // the field must not wipe the school's numbering.
            if (array_key_exists('admission_prefix', $data)) {
                $school->update(['admission_prefix' => School::normaliseAdmissionPrefix($data['admission_prefix'])]);
            }

            if ($logo) {
                $this->replaceLogo($school, $logo);
            }

            $this->context->forget();
            // Board-only list values (ICSE's groups) follow the board.
            app(LookupCatalogue::class)->forget();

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

    /**
     * The print header - a letterhead image the school lays out itself. Same
     * upload handler as everything else.
     */
    public function replacePrintHeader(School $school, UploadedFile $header): void
    {
        $previous = $school->print_header_path;
        $previousDisk = $school->print_header_disk;

        $stored = $this->uploads->store($header, 'school/print-header');

        $school->forceFill(['print_header_disk' => $stored->disk, 'print_header_path' => $stored->path])->save();

        if ($previous) {
            $this->uploads->delete($previous, $previousDisk);
        }

        $this->context->forget();
        Letterhead::forget();
    }

    public function removePrintHeader(School $school): void
    {
        if (! $school->print_header_path) {
            return;
        }

        $this->uploads->delete($school->print_header_path, $school->print_header_disk);

        $school->forceFill(['print_header_disk' => null, 'print_header_path' => null])->save();

        $this->context->forget();
        Letterhead::forget();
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
