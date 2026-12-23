<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A subject: what the school teaches, how it is examined, the percentage it
 * takes to pass, and where it shows.
 *
 * What each paper is marked out of is not the subject's. It is set per exam in
 * exam setup (M11-02), because a unit test and the annual exam mark the same
 * subject differently. The pass mark stays here as a percentage, which holds
 * whatever the exam is out of. The old marks columns on `subjects` and
 * `class_subject` are kept, unread, for exam setup to import.
 */
class Subject extends Model
{
    use BelongsToSchool, HasFactory, HasLookups, RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    /*
     * The choices on the subject form are lists the school manages (Settings ->
     * Lists -> Subjects): whose subject, examined as, kind (its report card part),
     * result type. A school renames them and adds its own; every value says
     * which of the behaviours below it has (lookups.maps_to), and the subject
     * keeps that behaviour in the column the code branches on - `source`,
     * `type`, `result_as` - beside the id of the school's value.
     */

    /** How a subject is examined: theory, practical, or both. */
    /**
     * A subject code: letters, digits, _ . and - only, up to 12 - like ENG,
     * SOC_SCI, W.E. or IT-TH (owner 2026-11-12: dot and hyphen allowed, no
     * other symbol). The form, the import and the board rules read this.
     */
    public const CODE_PATTERN = '/^[A-Za-z0-9_.\-]{1,12}$/';

    public const TYPES = ['THEORY', 'PRACTICAL', 'BOTH'];

    /**
     * How a subject's result is recorded and shown, decided by the admin or
     * principal: marks entered and reported; a grade given directly, no marks;
     * or marks entered and shown as a grade on the report card. The scale that
     * turns marks into a grade is exam setup's (M11-05).
     */
    public const RESULTS = ['MARKS', 'GRADE', 'MARKS_TO_GRADE'];

    /**
     * The three parts a paper can be made of. Nothing on the subject reads it
     * now; it stays because a migration names the old marks columns from it,
     * and exam setup will use the same three.
     */
    public const COMPONENTS = ['theory', 'practical', 'internal'];

    /**
     * Whose subject it is, as behaviour: the board's, or the school's own.
     * Private schools routinely teach subjects no board prescribes - Moral
     * Science, GK, Abacus - and those stay off the transfer certificate.
     */
    public const SOURCES = ['BOARD', 'SCHOOL'];

    /**
     * What a subject kind says about a new subject of that kind: marked or
     * graded. The kinds themselves are the school's (subject_kind), and each
     * one is its own part of the report card.
     */
    public const PART_RESULTS = ['MARKS', 'GRADE'];

    /**
     * Every part of the app a subject can appear in. Codes, because modules
     * branch on them (ADR-017); the labels live in modules().
     */
    public const MODULES = [
        'timetable', 'attendance', 'homework', 'lesson_plan', 'study_material',
        'exams', 'report_card', 'tc',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_elective' => 'boolean',
            'modules' => 'array',
            'pass_percent' => 'integer',
            'decides_pass' => 'boolean',
            'theory_pass_marks' => 'integer',
            'practical_pass_marks' => 'integer',
            'practical_pass_percent' => 'integer',
        ];
    }

    /**
     * The school's value for each choice. `kind_code` is its kind - Scholastic,
     * Language, Life skills - and a kind is its own part of the report card;
     * `category` carries the same code, for everything that groups by part
     * (see booted()).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookupAttributes(): array
    {
        return [
            'kind_code' => ['subject_kind', 'kind_id'],
            'source_code' => ['subject_source', 'source_id'],
            'exam_type_code' => ['subject_exam_type', 'exam_type_id'],
            'result_code' => ['subject_result', 'result_id'],
        ];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourColumns(): array
    {
        return [
            'source_code' => 'source',
            'exam_type_code' => 'type',
            'result_code' => 'result_as',
        ];
    }

    /**
     * Kind and part are one: `category` is always the kind's code. A caller
     * that names only the part (`category` => 'CO_SCHOLASTIC', as seeders and
     * older code do) gets the kind of that code; one that names neither gets
     * the first marked kind.
     */
    protected static function booted(): void
    {
        static::saving(function (Subject $subject) {
            $catalogue = app(LookupCatalogue::class);
            $kind = $subject->kind_code;

            if ($kind === null || ($subject->isDirty('category') && ! $subject->isDirty('kind_id'))) {
                $kind = $subject->getAttributes()['category'] ?? null;
                $kind = $kind && $catalogue->find('subject_kind', $kind) ? $kind : null;
                $kind ??= $subject->kind_code ?? $catalogue->firstMappedTo('subject_kind', 'MARKS');

                if ($kind !== null) {
                    $subject->kind_code = $kind;
                }
            }

            if ($kind !== null) {
                $subject->setAttribute('category', $kind);
            }
        });
    }

    /** The part of the report card it prints in: its kind, as the school names it. */
    public function partLabel(): ?string
    {
        return app(LookupCatalogue::class)->labelFor('subject_kind', $this->category);
    }

    /**
     * What each module code means to a school, grouped the way the form shows
     * them.
     *
     * @return array<string, array<string, array{label: string, helper: string}>>
     */
    public static function modules(): array
    {
        return [
            __('Teaching') => [
                'timetable' => ['label' => __('Timetable'), 'helper' => __('Gets periods in the weekly timetable')],
                'attendance' => ['label' => __('Subject-wise attendance'), 'helper' => __('Attendance taken period by period')],
                'homework' => ['label' => __('Homework and assignments'), 'helper' => __('Teachers can set work under it')],
                'lesson_plan' => ['label' => __('Syllabus and lesson plans'), 'helper' => __('Chapters, topics and progress')],
                'study_material' => ['label' => __('Study material and library'), 'helper' => __('Notes and books are filed under it')],
            ],
            __('Assessment and records') => [
                'exams' => ['label' => __('Exams and marks entry'), 'helper' => __('On the exam schedule and marks register')],
                'report_card' => ['label' => __('Report card'), 'helper' => __('Printed on the report card and marksheet')],
                'tc' => ['label' => __('Transfer certificate'), 'helper' => __('Listed under "subjects studied"')],
            ],
        ];
    }

    /** Module code => label, flattened. */
    public static function moduleLabels(): array
    {
        return collect(self::modules())->flatMap(fn (array $group) => collect($group)->map(fn ($m) => $m['label']))->all();
    }

    /**
     * Where a new subject shows up unless someone unticks it: everywhere. A
     * school's own subject stays off the transfer certificate, whose "subjects
     * studied" line is the board's curriculum.
     *
     * @return list<string>
     */
    public static function defaultModules(string $source = 'BOARD'): array
    {
        return $source === 'SCHOOL'
            ? array_values(array_diff(self::MODULES, ['tc']))
            : self::MODULES;
    }

    public function isSchoolOwn(): bool
    {
        return $this->source === 'SCHOOL';
    }

    public function isShownIn(string $module): bool
    {
        return in_array($module, $this->modules ?? [], true);
    }

    /** Subjects that appear in one module - what the timetable or library asks for. */
    public function scopeShownIn(Builder $query, string $module): Builder
    {
        return $query->whereJsonContains('modules', $module);
    }

    /**
     * One line for the list: "Everywhere", "Not in Attendance, TC", or "Only
     * in Timetable" - whichever is shorter to read.
     */
    public function modulesSummary(): string
    {
        $labels = self::moduleLabels();
        $on = array_values(array_intersect(self::MODULES, $this->modules ?? []));
        $off = array_values(array_diff(self::MODULES, $on));

        if ($off === []) {
            return __('Everywhere');
        }

        if ($on === []) {
            return __('Nowhere yet');
        }

        return count($off) <= count($on)
            ? __('Not in :list', ['list' => collect($off)->map(fn ($c) => $labels[$c])->implode(', ')])
            : __('Only in :list', ['list' => collect($on)->map(fn ($c) => $labels[$c])->implode(', ')]);
    }

    /** @return BelongsToMany<SchoolClass, $this> */
    public function schoolClasses(): BelongsToMany
    {
        return $this->belongsToMany(SchoolClass::class, 'class_subject')
            ->withPivot(['id', 'is_active'])
            ->withTimestamps();
    }

    /**
     * The teachers ticked to enter its marks; none = all of its teachers and
     * the class teachers (MarkEntryService::teaching).
     *
     * @return BelongsToMany<Staff, $this>
     */
    public function markStaff(): BelongsToMany
    {
        return $this->belongsToMany(Staff::class, 'subject_mark_staff')->withTimestamps();
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function hasTheory(): bool
    {
        return in_array($this->type, ['THEORY', 'BOTH'], true);
    }

    public function hasPractical(): bool
    {
        return in_array($this->type, ['PRACTICAL', 'BOTH'], true);
    }

    /** A grade is given directly - no marks are ever entered for it. */
    public function isGraded(): bool
    {
        return $this->result_as === 'GRADE';
    }

    /** Marks are entered for it, whatever the report card then shows. */
    public function entersMarks(): bool
    {
        return ! $this->isGraded();
    }

    /**
     * The grade scale it is graded on (simple-grades-plan.md); none: the
     * school's total scale for a Number subject's grade.
     *
     * @return BelongsTo<GradeScale, $this>
     */
    public function gradeScale(): BelongsTo
    {
        return $this->belongsTo(GradeScale::class);
    }

    /** The report card shows a grade, given directly or worked out from marks. */
    public function showsGrade(): bool
    {
        return in_array($this->result_as, ['GRADE', 'MARKS_TO_GRADE'], true);
    }

    /** Marks entered for it are turned into a grade on the report card. */
    public function convertsToGrade(): bool
    {
        return $this->result_as === 'MARKS_TO_GRADE';
    }

    /**
     * Each student gets either marks or a grade picked directly, and the
     * report card shows what was entered (marks-or-grade-plan.md 2b).
     */
    public function marksOrGrade(): bool
    {
        return $this->result_as === 'MARKS_OR_GRADE';
    }

    /**
     * Marks are entered for it, and a teacher may instead pick a grade for a
     * student: marks or grade, and marks shown as a grade (owner, 2026-12-05).
     */
    public function takesEitherMarksOrGrade(): bool
    {
        return $this->marksOrGrade() || $this->convertsToGrade();
    }

    /**
     * Its marks count in the total, percentage and rank. A graded subject has
     * none; a marks-or-grade one counts in no total, so every student's total
     * is made of the same subjects (owner, 2026-12-05).
     */
    public function countsInTotal(): bool
    {
        return ! $this->isGraded() && ! $this->marksOrGrade();
    }

    /** The school's name for the result type, else the built-in one. */
    public function resultLabel(): string
    {
        if ($label = $this->lookupLabel('result_code')) {
            return $label;
        }

        return match ($this->result_as) {
            'GRADE' => __('Grade'),
            'MARKS_TO_GRADE' => __('Marks → grade'),
            'MARKS_OR_GRADE' => __('Marks or grade'),
            default => __('Marks'),
        };
    }

    /**
     * The pass mark in force: the stored percentage, or none for a graded
     * subject. The number is kept while a subject is graded, so switching it
     * back to marks does not lose it - it is just not read.
     */
    public function passMark(): ?int
    {
        return $this->isGraded() ? null : $this->pass_percent;
    }

    /**
     * The practical pass mark, when the practical is passed on its own: a
     * subject examined in practical, with the number set. Otherwise null, and
     * the pass mark applies to the whole total as it always did.
     */
    public function practicalPassMark(): ?int
    {
        return $this->decidesPass() && $this->hasPractical() ? $this->practical_pass_marks : null;
    }

    /**
     * The marks it takes to pass the theory - the paper and class work - as
     * a number (owner, 2026-09-23). Null for a subject not examined in
     * theory, one that decides no pass, or with none set.
     */
    public function theoryPassMarks(): ?int
    {
        return $this->decidesPass() && $this->hasTheory() ? $this->theory_pass_marks : null;
    }

    /**
     * Theory and practical are passed separately, not on the total: a
     * subject examined in both, with a pass mark set for either part.
     */
    public function passesPartsSeparately(): bool
    {
        return $this->type === 'BOTH' && ($this->theoryPassMarks() !== null || $this->practicalPassMark() !== null);
    }

    /**
     * The subject's own pass marks for a whole paper, as a number: the
     * theory's, the practical's, or both added up. The only pass marks there
     * are (ExamSubject::passMarksFor, owner 2026-09-30).
     */
    public function subjectPassMarks(): ?int
    {
        $theory = $this->theoryPassMarks();
        $practical = $this->practicalPassMark();

        return ($theory === null && $practical === null) ? null : (int) $theory + (int) $practical;
    }

    /**
     * Whether the exam's pass marks apply to it - a marked subject whose tick
     * is on. Graded subjects and a school's own "never fails anybody"
     * subjects do not decide a pass.
     */
    public function decidesPass(): bool
    {
        return ! $this->isGraded() && ! $this->marksOrGrade() && (bool) ($this->decides_pass ?? true);
    }

    /** What the list shows: "Pass 33", "Theory 26 · Practical 10", "No pass mark", or "Graded". */
    public function passLabel(): string
    {
        $theory = $this->theoryPassMarks();
        $practical = $this->practicalPassMark();

        return match (true) {
            $this->isGraded() => __('Graded'),
            ! $this->decidesPass() => __('No pass mark'),
            $theory !== null && $practical !== null => __('Theory :t · Practical :p to pass', ['t' => $theory, 'p' => $practical]),
            $theory !== null => __(':n to pass', ['n' => $theory]),
            $practical !== null => __(':n to pass', ['n' => $practical]),
            default => __('Pass marks set with each exam'),
        };
    }

    public function label(): string
    {
        return $this->short_name ?: $this->name;
    }

    /** What it is examined as, in a word or two. */
    public function typeLabel(): string
    {
        return match ($this->type) {
            'PRACTICAL' => __('Practical'),
            'BOTH' => __('Theory + Practical'),
            default => __('Theory'),
        };
    }

    /** "ENG · Theory" - shown with the name on screens (x-subject-tag). */
    public function tag(): string
    {
        return collect([$this->code, $this->typeLabel()])->filter()->implode(' · ');
    }

    /** "English (ENG · Theory)" - for a dropdown or a line of plain text. */
    public function fullLabel(): string
    {
        return $this->name.' ('.$this->tag().')';
    }
}
