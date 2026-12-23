<?php

namespace App\Services\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\User;
use App\Support\Access\ElibraryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * E-library classes and Smart class subjects
 * (docs/design/smart-class-elibrary-plan.md 3.3, 6.1; E13.4-E13.6): the one
 * list E-library, Games and Quiz hang on, typed by hand on Manage E-library.
 *
 * Every change is here, so the screen and any later API say the same thing:
 *
 *  - An E-library class has a name, unique among the classes not removed.
 *  - A class subject belongs to one E-library class (sc_class_id); a general
 *    subject has none. The class is chosen when the subject is made, inside
 *    that class, and does not change after.
 *  - A subject's name is unique within its class, and once among the general
 *    subjects (the database's key says the same).
 *  - Remove is a soft delete, refused while anything is under it: a class
 *    with subjects, a subject with chapters or PDFs. The message says how many.
 *
 * Who may: `smartclass.subjects` (staff), checked here as well as on the page.
 * Writes go to the smart class database in its own transaction. Set
 * sc_class_id, never is_class_subject (a generated column).
 */
class SmartClassSubjects
{
    public function __construct(private readonly SubjectIcons $icons) {}

    // ------------------------------------------------------------- classes

    /**
     * Add an E-library class, or change one ($class given).
     *
     * @param  array{name: string, is_active?: bool}  $data
     */
    public function saveClass(User $by, array $data, ?ElibraryClass $class = null): ElibraryClass
    {
        $this->assertMay($by);

        $name = self::clean($data['name']);

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Type the class name.'));
        }

        $taken = ElibraryClass::query()
            ->where('name', $name)
            ->when($class !== null, fn (Builder $q) => $q->whereKeyNot($class->id))
            ->exists();

        if ($taken) {
            throw DomainRefusal::forField('name', __('A class called :name is already in the list.', ['name' => $name]));
        }

        return $this->write(function () use ($by, $data, $class, $name) {
            $row = $class ?? new ElibraryClass([
                'sort_order' => (int) ElibraryClass::query()->max('sort_order') + 1,
                'created_by' => $by->id,
            ]);

            $row->fill([
                'name' => $name,
                'is_active' => (bool) ($data['is_active'] ?? $row->is_active ?? true),
                'updated_by' => $by->id,
            ])->save();

            return $row;
        });
    }

    /** How many subjects (not removed) are under a class. */
    public function classUsage(ElibraryClass $class): int
    {
        return Subject::query()->forClass($class->id)->count();
    }

    /** Remove a class (soft delete), refused while subjects are under it. */
    public function removeClass(User $by, ElibraryClass $class): void
    {
        $this->assertMay($by);

        $subjects = $this->classUsage($class);

        if ($subjects > 0) {
            throw DomainRefusal::forField('class', trans_choice(
                '{1}:name cannot be removed: it has 1 book. Remove the book first.|[2,*]:name cannot be removed: it has :count books. Remove the books first.',
                $subjects,
                ['name' => $class->name, 'count' => $subjects],
            ));
        }

        $this->write(function () use ($by, $class) {
            $class->forceFill(['updated_by' => $by->id])->save();
            $class->delete();
        });
    }

    public function setClassActive(User $by, ElibraryClass $class, bool $on): void
    {
        $this->assertMay($by);

        $this->write(fn () => $class->forceFill(['is_active' => $on, 'updated_by' => $by->id])->save());
    }

    /** Move a class one place up (-1) or down (+1). */
    public function moveClass(User $by, ElibraryClass $class, int $step): void
    {
        $this->assertMay($by);

        $this->move($class, ElibraryClass::query(), $step);
    }

    // ------------------------------------------------------------ subjects

    /**
     * Add a subject - to an E-library class ($classId), or a general subject
     * ($classId null) - or change one ($subject given; its class stays).
     *
     * A logo (E14.1) is optional: $logo puts a new one (SubjectIcons
     * checks and redraws it), $removeLogo takes the one there off. The old
     * file leaves the disk once no subject points at it.
     *
     * @param  array{name: string, short_name?: ?string, colour?: ?string, is_active?: bool}  $data
     */
    public function saveSubject(User $by, ?int $classId, array $data, ?Subject $subject = null, ?UploadedFile $logo = null, bool $removeLogo = false): Subject
    {
        $this->assertMay($by);

        $classId = $subject !== null ? $subject->sc_class_id : $classId;

        if ($subject === null && $classId !== null && ! ElibraryClass::query()->whereKey($classId)->exists()) {
            throw DomainRefusal::forField('class', __('This class is not there any more. Reload the page.'));
        }

        $name = self::clean($data['name']);

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Type the book name.'));
        }

        $taken = Subject::query()
            ->where('name', $name)
            ->when($classId === null, fn (Builder $q) => $q->general(), fn (Builder $q) => $q->forClass($classId))
            ->when($subject !== null, fn (Builder $q) => $q->whereKeyNot($subject->id))
            ->exists();

        if ($taken) {
            throw DomainRefusal::forField('name', $classId === null
                ? __('A general book called :name is already in the list.', ['name' => $name])
                : __('This class already has a book called :name.', ['name' => $name]));
        }

        $colour = self::clean((string) ($data['colour'] ?? ''));

        if ($colour !== '' && preg_match('/^#[0-9a-fA-F]{6}$/', $colour) !== 1) {
            throw DomainRefusal::forField('colour', __('Pick a colour, or leave it empty.'));
        }

        $oldLogo = $subject?->icon_path;
        $newLogo = $logo !== null ? $this->icons->store($logo) : null;

        try {
            $saved = $this->write(fn () => $this->writeSubject($by, $classId, $data, $subject, $name, $colour, $newLogo, $removeLogo));
        } catch (Throwable $e) {
            // The row did not change: the logo just kept is nobody's.
            $this->icons->forgetIfUnused($newLogo);

            throw $e;
        }

        if ($oldLogo !== null && $oldLogo !== $saved->icon_path) {
            $this->icons->forgetIfUnused($oldLogo);
        }

        return $saved;
    }

    /** @param  array{name: string, short_name?: ?string, colour?: ?string, is_active?: bool}  $data */
    private function writeSubject(User $by, ?int $classId, array $data, ?Subject $subject, string $name, string $colour, ?string $newLogo, bool $removeLogo): Subject
    {
        $row = $subject ?? new Subject([
            'sc_class_id' => $classId,
            // A new subject goes to the end of its class (or of the general subjects).
            'sort_order' => (int) $this->subjectSiblings($classId)->max('sort_order') + 1,
            'created_by' => $by->id,
        ]);

        $short = self::clean((string) ($data['short_name'] ?? ''));

        $row->fill([
            'name' => $name,
            'short_name' => $short === '' ? null : mb_substr($short, 0, 30),
            'colour' => $colour === '' ? null : $colour,
            'is_active' => (bool) ($data['is_active'] ?? $row->is_active ?? true),
            'updated_by' => $by->id,
        ]);

        if ($newLogo !== null) {
            $row->icon_path = $newLogo;
        } elseif ($removeLogo) {
            $row->icon_path = null;
        }

        $row->save();

        return $row;
    }

    /**
     * What is under a subject: chapters and PDFs not removed.
     *
     * @return array{chapters: int, documents: int}
     */
    public function usage(Subject $subject): array
    {
        return [
            'chapters' => Chapter::query()->where('subject_id', $subject->id)->count(),
            'documents' => Document::query()->where('subject_id', $subject->id)->count(),
        ];
    }

    /** Remove a subject (soft delete), refused while anything is under it. */
    public function removeSubject(User $by, Subject $subject): void
    {
        $this->assertMay($by);

        $usage = $this->usage($subject);

        if ($usage['chapters'] > 0 || $usage['documents'] > 0) {
            throw DomainRefusal::forField('subject', __(':name cannot be removed. Under it: :usage. Remove them first.', [
                'name' => $subject->name,
                'usage' => $this->usageWords($usage),
            ]));
        }

        $this->write(function () use ($by, $subject) {
            $subject->forceFill(['updated_by' => $by->id])->save();
            $subject->delete();
        });
    }

    public function setSubjectActive(User $by, Subject $subject, bool $on): void
    {
        $this->assertMay($by);

        $this->write(fn () => $subject->forceFill(['is_active' => $on, 'updated_by' => $by->id])->save());
    }

    /** Move a subject one place up (-1) or down (+1) within its class (or the general subjects). */
    public function moveSubject(User $by, Subject $subject, int $step): void
    {
        $this->assertMay($by);

        $this->move($subject, $this->subjectSiblings($subject->sc_class_id), $step);
    }

    /**
     * "2 chapters and 5 PDFs" - what is under a subject, in words.
     *
     * @param  array{chapters: int, documents: int}  $usage
     */
    public function usageWords(array $usage): string
    {
        $parts = [];

        if ($usage['chapters'] > 0) {
            $parts[] = trans_choice('{1}1 chapter|[2,*]:count chapters', $usage['chapters'], ['count' => $usage['chapters']]);
        }

        if ($usage['documents'] > 0) {
            $parts[] = trans_choice('{1}1 PDF|[2,*]:count PDFs', $usage['documents'], ['count' => $usage['documents']]);
        }

        return implode(' '.__('and').' ', $parts);
    }

    // ------------------------------------------------------------- helpers

    /** Adding and changing classes and subjects is `smartclass.subjects`, staff only. */
    private function assertMay(User $by): void
    {
        abort_unless(
            app(ElibraryScope::class)->audience($by) === ElibraryScope::STAFF && Gate::forUser($by)->allows('smartclass.subjects'),
            403,
            __('You are not allowed to change E-library classes and books.'),
        );
    }

    /** @return Builder<Subject> */
    private function subjectSiblings(?int $classId): Builder
    {
        return $classId === null ? Subject::query()->general() : Subject::query()->forClass($classId);
    }

    /**
     * Move a row one place among its siblings: they are numbered 1, 2, 3 ...
     * in their order now, then it swaps with its neighbour.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $siblings
     */
    private function move(Model $row, Builder $siblings, int $step): void
    {
        $step = $step < 0 ? -1 : 1;
        $table = $row->getTable();

        $this->write(function () use ($row, $siblings, $step, $table) {
            $rows = $siblings->orderBy($table.'.sort_order')->orderBy($table.'.name')->orderBy($table.'.id')
                ->lockForUpdate()->get()->values();
            $at = $rows->search(fn (Model $r) => $r->getKey() === $row->getKey());

            if ($at === false || ! isset($rows[$at + $step])) {
                return;
            }

            $list = $rows->all();
            [$list[$at], $list[$at + $step]] = [$list[$at + $step], $list[$at]];

            foreach (array_values($list) as $i => $model) {
                if ((int) $model->getAttribute('sort_order') !== $i + 1) {
                    $model->forceFill(['sort_order' => $i + 1])->save();
                }
            }
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function write(callable $work): mixed
    {
        return DB::connection('smartclass')->transaction($work);
    }

    /** Trimmed, with runs of spaces made one. */
    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
