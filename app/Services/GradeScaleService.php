<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\GradeBand;
use App\Models\GradeScale;
use App\Models\GradeScaleVersion;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Support\Context\SchoolContext;
use App\Support\Exams\GradeScaleTemplates;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Grade scales (M11-05): the one writer of scales, their dated versions,
 * bands and uses, and the one place that says which scale and version grade
 * a subject in an exam.
 *
 * The rules that live here and nowhere else:
 *
 *   - **a band's shape.** A marks scale runs from 0: every band has a lowest
 *     percentage, no two the same, one of them 0. A direct scale has none.
 *     Grades are unique in a version;
 *   - **versions.** The version in force on an exam's first day grades it.
 *     A version is locked once a grade is given on it; a change after that is
 *     a new version from a date, so an old marksheet never changes (ADR-011);
 *   - **which scale.** The school says where each scale applies - a report
 *     card part, a class, both, or everywhere. The most particular match
 *     wins; a subject shown as a grade from marks needs a marks scale.
 *
 * No board is named here. Templates are data (GradeScaleTemplates).
 */
class GradeScaleService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $catalogue,
    ) {}

    /** @return Collection<int, GradeScale> with their versions, bands and uses */
    public function scales(): Collection
    {
        return GradeScale::query()
            ->with(['versions.bands', 'uses.schoolClass', 'uses.part'])
            ->ordered()
            ->get();
    }

    /**
     * Start a scale from a template: its grades. How they are given follows
     * the bands (saveBands). A template's `part` / `classes` only feed the old
     * matching, for a subject with no scale of its own.
     */
    public function createFromTemplate(string $key, ?int $userId = null): GradeScale
    {
        $template = GradeScaleTemplates::find($key)
            ?? throw DomainRefusal::forField('template', __('Pick a scale to start from.'));

        return DB::transaction(function () use ($template, $key, $userId) {
            $scale = $this->create($template['name'], GradeScale::BOTH, $key);
            $version = $scale->versions()->first();

            $this->saveBands($version, array_map(fn (array $band) => [
                'grade' => $band['grade'],
                'min' => $band['min'] ?? null,
                'point' => $band['point'] ?? null,
                'remark' => $band['remark'] ?? null,
                'fail' => $band['fail'] ?? false,
            ], $template['bands']), null, $userId);

            $part = ($template['part'] ?? null) ? $this->catalogue->find('subject_kind', $template['part']) : null;
            $classes = ($template['classes'] ?? [])
                ? SchoolClass::query()->whereIn('code', $template['classes'])->pluck('id')->all()
                : [];

            $this->setUses($scale, $part ? [$part] : [], $classes);

            return $scale->fresh(['versions.bands', 'uses']);
        });
    }

    /** A new, empty scale - bands are added before it is used. */
    public function create(string $name, string $kind = GradeScale::BOTH, ?string $pattern = null): GradeScale
    {
        $name = trim($name);

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Give the scale a name, like “A – E”.'));
        }

        $this->assertKind($kind);

        if (GradeScale::query()->where('name', $name)->exists()) {
            throw DomainRefusal::forField('name', __('There is already a scale called :name.', ['name' => $name]));
        }

        return DB::transaction(function () use ($name, $kind, $pattern) {
            $scale = GradeScale::create([
                'name' => $name,
                'kind' => $kind,
                'pattern' => $pattern,
                'sort_order' => (GradeScale::max('sort_order') ?? 0) + 10,
            ]);

            // The first version covers this whole session.
            $scale->versions()->create([
                'effective_from' => $this->context->session()?->starts_on?->toDateString() ?? now()->toDateString(),
            ]);

            return $scale;
        });
    }

    /**
     * How its grades are given. Any change is allowed: a version already
     * graded on keeps its grades, and a version made after the change
     * follows the new kind (a scale that now turns marks into grades needs
     * the percentages on its next saved or new version).
     */
    public function setKind(GradeScale $scale, string $kind): GradeScale
    {
        $this->assertKind($kind);
        $scale->update(['kind' => $kind]);

        return $scale;
    }

    private function assertKind(string $kind): void
    {
        if (! in_array($kind, GradeScale::KINDS, true)) {
            throw DomainRefusal::forField('kind', __('Choose how the grades are given: from marks, directly, or either.'));
        }
    }

    public function rename(GradeScale $scale, string $name, bool $active = true): GradeScale
    {
        $name = trim($name);

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Give the scale a name, like “A – E”.'));
        }

        if (GradeScale::query()->where('name', $name)->whereKeyNot($scale->id)->exists()) {
            throw DomainRefusal::forField('name', __('There is already a scale called :name.', ['name' => $name]));
        }

        $scale->update(['name' => $name, 'is_active' => $active]);

        return $scale;
    }

    /**
     * Replace a version's bands. Refused once anybody has been graded on it.
     *
     * @param  list<array{grade?: mixed, min?: mixed, point?: mixed, remark?: mixed, fail?: mixed}>  $rows
     */
    public function saveBands(GradeScaleVersion $version, array $rows, ?string $reference = null, ?int $userId = null, bool $draft = false): GradeScaleVersion
    {
        if ($version->isLocked()) {
            throw DomainRefusal::forField('bands', __('Grades have been given on this version, so it cannot change. Start a new version from a date instead.'));
        }

        $bands = $this->cleanBands($version->scale, $rows, $draft);

        return DB::transaction(function () use ($version, $bands, $reference, $userId) {
            // How its grades are given follows the bands: with percentages,
            // marks turn into them and they may be picked; without, picked only.
            $version->scale->update(['kind' => $bands[0]['min_percent'] !== null ? GradeScale::BOTH : GradeScale::DIRECT]);
            $version->bands()->delete();

            foreach ($bands as $order => $band) {
                $version->bands()->create($band + ['sort_order' => ($order + 1) * 10]);
            }

            $version->update([
                'reference' => $reference !== null ? (trim($reference) ?: null) : $version->reference,
                'created_by' => $version->created_by ?? $userId,
            ]);

            return $version->fresh('bands');
        });
    }

    /**
     * Add one grade to a version, or change the one at `$index` (in the
     * version's order, highest first) - the Grades page's form, one grade at a
     * time as on the old ERP. The whole list is checked as saveBands does,
     * except that while it is being built it may have one grade, and a list
     * with percentages may not reach 0 % yet (isComplete() says so).
     *
     * @param  array{grade?: mixed, min?: mixed, point?: mixed, remark?: mixed, fail?: mixed}  $row
     */
    public function saveGrade(GradeScaleVersion $version, ?int $index, array $row, ?int $userId = null): GradeScaleVersion
    {
        if (trim((string) ($row['grade'] ?? '')) === '') {
            throw DomainRefusal::forField('grade', __('Type the grade, like A1.'));
        }

        $rows = $this->rowsOf($version);

        if ($index !== null && ! array_key_exists($index, $rows)) {
            throw DomainRefusal::forField('grade', __('That grade is no longer on the list. Open it again.'));
        }

        $rows[$index ?? count($rows)] = $row;

        return $this->saveBands($version, array_values($rows), null, $userId, true);
    }

    /** Take the grade at `$index` off a version. */
    public function removeGrade(GradeScaleVersion $version, int $index, ?int $userId = null): GradeScaleVersion
    {
        $rows = $this->rowsOf($version);

        if (! array_key_exists($index, $rows)) {
            throw new DomainRefusal(__('That grade is no longer on the list.'));
        }

        unset($rows[$index]);

        if ($rows === []) {
            if ($version->isLocked()) {
                throw new DomainRefusal(__('Grades have been given on this version, so it cannot change. Start a new version from a date instead.'));
            }

            $version->bands()->delete();

            return $version->fresh('bands');
        }

        return $this->saveBands($version, array_values($rows), null, $userId, true);
    }

    /** A new list with its first grade, or nothing when the grade is refused. */
    public function startScale(string $name, array $row, ?int $userId = null): GradeScale
    {
        return DB::transaction(function () use ($name, $row, $userId) {
            $scale = $this->create($name);
            $this->saveGrade($scale->versions()->firstOrFail(), null, $row, $userId);

            return $scale->fresh(['versions.bands']);
        });
    }

    /**
     * Whether a version grades every mark: it has grades, and with
     * percentages its lowest grade starts at 0.
     */
    public function isComplete(GradeScaleVersion $version): bool
    {
        $bands = $version->relationLoaded('bands') ? $version->bands : $version->bands()->get();

        if ($bands->isEmpty()) {
            return false;
        }

        return $bands->first()->min_percent === null
            || $bands->contains(fn (GradeBand $band) => (float) $band->min_percent === 0.0);
    }

    /**
     * A version's bands as form rows, highest first.
     *
     * @return list<array{grade: string, min: ?string, point: ?string, remark: ?string, fail: bool}>
     */
    private function rowsOf(GradeScaleVersion $version): array
    {
        return $version->bands()->get()->map(fn (GradeBand $band) => [
            'grade' => $band->grade,
            'min' => $band->min_percent === null ? null : (string) $band->min_percent,
            'point' => $band->grade_point === null ? null : (string) $band->grade_point,
            'remark' => $band->remark,
            'fail' => (bool) $band->is_fail,
        ])->values()->all();
    }

    /**
     * A new version from a date, starting as a copy of the one in force then.
     * How a locked scale changes.
     */
    public function newVersion(GradeScale $scale, string $effectiveFrom, ?string $reference = null, ?int $userId = null): GradeScaleVersion
    {
        try {
            $from = Carbon::parse($effectiveFrom)->startOfDay();
        } catch (\Throwable) {
            throw DomainRefusal::forField('effective_from', __('Give the day the new version starts.'));
        }

        if ($scale->versions()->whereDate('effective_from', $from->toDateString())->exists()) {
            throw DomainRefusal::forField('effective_from', __('A version already starts on :date.', ['date' => $from->format('d/m/Y')]));
        }

        $copyFrom = $scale->versionOn($from) ?? $scale->versions()->get()->last();

        // A date on which a locked version has already graded an exam would
        // take those grades away from the version they were given on.
        $graded = Exam::query()
            ->whereDate('starts_on', '>=', $from->toDateString())
            ->whereIn('id', DB::table('exam_grades')
                ->whereIn('grade_band_id', GradeBand::query()->where('grade_scale_version_id', $copyFrom?->id)->select('id'))
                ->select('exam_id'))
            ->exists();

        if ($graded) {
            throw DomainRefusal::forField('effective_from', __('Exams from that day have already been graded on the current version. Start the new version after them.'));
        }

        return DB::transaction(function () use ($scale, $from, $reference, $userId, $copyFrom) {
            $version = $scale->versions()->create([
                'effective_from' => $from->toDateString(),
                'reference' => trim((string) $reference) ?: null,
                'created_by' => $userId,
            ]);

            foreach ($copyFrom?->bands ?? [] as $band) {
                $version->bands()->create($band->only(['grade', 'min_percent', 'grade_point', 'remark', 'is_fail', 'sort_order']));
            }

            return $version->fresh('bands');
        });
    }

    public function deleteVersion(GradeScaleVersion $version): void
    {
        if ($version->isLocked()) {
            throw new DomainRefusal(__('Grades have been given on this version, so it stays.'));
        }

        if ($version->scale->versions()->count() < 2) {
            throw new DomainRefusal(__('A scale needs at least one version. Delete the scale instead.'));
        }

        $version->delete();
    }

    /**
     * Where the scale applies: every part with every class. Neither is
     * "everywhere a more particular scale does not".
     *
     * @param  list<int|string>  $partIds  subject_kind lookup ids - a kind is a report card part
     * @param  list<int|string>  $classIds
     */
    public function setUses(GradeScale $scale, array $partIds, array $classIds): void
    {
        $parts = collect($partIds)->map(fn ($id) => (int) $id)->filter()
            ->intersect($this->catalogue->idsOf('subject_kind'))->values();
        $classes = SchoolClass::query()->whereKey(collect($classIds)->map(fn ($id) => (int) $id)->filter()->all())->pluck('id');

        DB::transaction(function () use ($scale, $parts, $classes) {
            $scale->uses()->delete();

            foreach ($parts->isEmpty() ? [null] : $parts as $part) {
                foreach ($classes->isEmpty() ? [null] : $classes as $class) {
                    $scale->uses()->create(['report_card_part_id' => $part, 'school_class_id' => $class]);
                }
            }
        });
    }

    public function delete(GradeScale $scale): void
    {
        if ($scale->versions()->whereNotNull('locked_at')->exists()) {
            throw new DomainRefusal(__('Grades have been given on :name, so it stays. Switch it off instead.', ['name' => $scale->name]));
        }

        if ($scale->for_total) {
            throw new DomainRefusal(__(':name grades the total. Use another scale for the total first.', ['name' => $scale->name]));
        }

        $used = $this->subjectsUsing($scale)->count();

        if ($used > 0) {
            throw new DomainRefusal(trans_choice('{1}1 subject uses :name. Give it another scale on Settings → Subjects first.|[2,*]:count subjects use :name. Give them another scale on Settings → Subjects first.', $used, ['count' => $used, 'name' => $scale->name]));
        }

        $scale->delete();
    }

    /**
     * The one scale that grades a total or percentage: a Number subject's
     * grade (without a scale of its own with percentages), an exam's total,
     * the overall result. It needs the percentages.
     */
    public function setForTotal(GradeScale $scale): GradeScale
    {
        $current = $scale->currentVersion();

        if (! $scale->convertsMarks() || ! $current || ! $this->isComplete($current)) {
            throw DomainRefusal::forField('for_total', __('A total is graded on percentages: every grade of :name needs the % it starts from, and the lowest must start at 0.', ['name' => $scale->name]));
        }

        DB::transaction(function () use ($scale) {
            GradeScale::query()->whereKeyNot($scale->id)->where('for_total', true)->update(['for_total' => false]);
            $scale->update(['for_total' => true]);
        });

        return $scale->fresh();
    }

    /** The subject's own scale, or none (Settings -> Subjects). */
    public function setSubjectScale(Subject $subject, ?int $scaleId): Subject
    {
        if ($scaleId !== null && ! GradeScale::query()->whereKey($scaleId)->exists()) {
            throw DomainRefusal::forField('grade_scale_id', __('Pick a grade scale from the list.'));
        }

        $subject->update(['grade_scale_id' => $scaleId]);

        return $subject->fresh();
    }

    /** @return Collection<int, Subject> the subjects graded on it, by name */
    public function subjectsUsing(GradeScale $scale): Collection
    {
        return Subject::query()->where('grade_scale_id', $scale->id)->orderBy('name')->get();
    }

    /** @return array<int, int> scale id => how many subjects are graded on it */
    public function subjectCounts(): array
    {
        return Subject::query()
            ->whereNotNull('grade_scale_id')
            ->get(['id', 'grade_scale_id'])
            ->countBy('grade_scale_id')
            ->mapWithKeys(fn (int $count, int|string $id) => [(int) $id => $count])
            ->all();
    }

    /** The active scale used for the total, or null. */
    public function totalScale(): ?GradeScale
    {
        return $this->activeScales()->first(fn (GradeScale $scale) => $scale->for_total && $scale->convertsMarks());
    }

    /**
     * The version that grades a total or percentage of a class in an exam:
     * the total scale, else (none set) the old matching for a subject added
     * to the total.
     */
    public function totalVersionFor(?Subject $counted, SchoolClass|int $class, Exam $exam): ?GradeScaleVersion
    {
        $on = $exam->starts_on ?? now();

        return $this->totalScale()?->versionOn($on)
            ?? ($counted ? $this->legacyScaleFor($counted, $class, true)?->versionOn($on) : null);
    }

    // ============================================================= reading

    /**
     * The scale that grades a subject: its own (Settings -> Subjects). When
     * marks are to be read as a grade (`$marks`, or a subject shown as a
     * grade from marks) the scale needs percentages: a Number subject then
     * falls back to the total scale. A subject with no scale of its own
     * keeps the old part + class matching (simple-grades-plan.md §2).
     */
    public function scaleFor(Subject $subject, SchoolClass|int $class, ?bool $marks = null): ?GradeScale
    {
        $needsMarks = $marks ?? $subject->convertsToGrade();
        $own = $subject->grade_scale_id
            ? $this->activeScales()->first(fn (GradeScale $scale) => $scale->id === (int) $subject->grade_scale_id)
            : null;

        if ($own && (! $needsMarks || $own->convertsMarks())) {
            return $own;
        }

        $number = ! $subject->isGraded() && ! $subject->marksOrGrade();

        if ($needsMarks && $number && ($total = $this->totalScale())) {
            return $total;
        }

        return $own || $subject->grade_scale_id ? null : $this->legacyScaleFor($subject, $class, $marks);
    }

    /**
     * The old matching: the most particular active scale whose uses (report
     * card part, class) match. Only for a subject with no scale of its own.
     */
    private function legacyScaleFor(Subject $subject, SchoolClass|int $class, ?bool $marks = null): ?GradeScale
    {
        $classId = $class instanceof SchoolClass ? $class->id : $class;
        $partId = $this->catalogue->find('subject_kind', $subject->category);
        $needsMarks = $marks ?? $subject->convertsToGrade();

        $best = null;
        $bestScore = -1;

        foreach ($this->activeScales() as $scale) {
            if ($needsMarks && ! $scale->convertsMarks()) {
                continue;
            }

            foreach ($scale->uses as $use) {
                if (($use->report_card_part_id && $use->report_card_part_id !== $partId)
                    || ($use->school_class_id && $use->school_class_id !== $classId)) {
                    continue;
                }

                // Part and class beat class alone, which beats part alone;
                // a scale whose grades are picked wins a tie for a subject
                // graded directly.
                $score = ($use->school_class_id ? 4 : 0) + ($use->report_card_part_id ? 2 : 0)
                    + (! $needsMarks && ! $scale->convertsMarks() ? 1 : 0);

                if ($score > $bestScore) {
                    [$best, $bestScore] = [$scale, $score];
                }
            }
        }

        return $best;
    }

    /** The version of a subject's scale that grades an exam, or null. */
    public function versionFor(Subject $subject, SchoolClass|int $class, Exam $exam, ?bool $marks = null): ?GradeScaleVersion
    {
        return $this->scaleFor($subject, $class, $marks)?->versionOn($exam->starts_on ?? now());
    }

    /**
     * The version a subject's marks are read as a grade on. A marks-or-grade
     * subject reads its marks on the scale its grades are picked from, and
     * only when that scale says where each grade starts - else its marks
     * stay marks (owner, 2026-12-05, as the old ERP: 31/50 is an A).
     */
    public function marksVersionFor(Subject $subject, SchoolClass|int $class, Exam $exam): ?GradeScaleVersion
    {
        if (! $subject->marksOrGrade()) {
            return $this->versionFor($subject, $class, $exam, true);
        }

        $version = $this->versionFor($subject, $class, $exam, false);

        return $version?->convertsMarks() ? $version : null;
    }

    /** A version somebody has been graded on is never edited again. */
    public function lock(GradeScaleVersion $version): void
    {
        if (! $version->isLocked()) {
            $version->update(['locked_at' => now()]);
        }
    }

    /** @return Collection<int, GradeScale> */
    private function activeScales(): Collection
    {
        return GradeScale::query()
            ->where('is_active', true)
            ->with(['uses', 'versions.bands'])
            ->ordered()
            ->get()
            ->filter(fn (GradeScale $scale) => $scale->versions->contains(fn ($v) => $v->bands->isNotEmpty()));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{grade: string, min_percent: ?float, grade_point: ?float, remark: ?string, is_fail: bool}>
     */
    private function cleanBands(GradeScale $scale, array $rows, bool $draft = false): array
    {
        $bands = [];
        $seen = [];
        // Every grade with the percentage it starts from, or none of them.
        $marks = collect($rows)->contains(fn ($row) => trim((string) ($row['min'] ?? '')) !== '');

        foreach (array_values($rows) as $i => $row) {
            $grade = trim((string) ($row['grade'] ?? ''));
            $min = trim((string) ($row['min'] ?? ''));
            $point = trim((string) ($row['point'] ?? ''));
            $remark = trim((string) ($row['remark'] ?? ''));

            // A row left wholly empty is a row nobody meant.
            if ($grade === '' && $min === '' && $point === '' && $remark === '') {
                continue;
            }

            if ($grade === '' || mb_strlen($grade) > 10) {
                throw DomainRefusal::forField("bands.{$i}.grade", __('Every band needs a grade of up to 10 characters, like A1.'));
            }

            if (isset($seen[mb_strtoupper($grade)])) {
                throw DomainRefusal::forField("bands.{$i}.grade", __('Grade :grade is on the scale twice.', ['grade' => $grade]));
            }
            $seen[mb_strtoupper($grade)] = true;

            if ($marks && ($min === '' || ! is_numeric($min) || (float) $min < 0 || (float) $min > 100)) {
                throw DomainRefusal::forField("bands.{$i}.min", __(':grade needs the percentage it starts from, 0 to 100 - or leave every percentage empty.', ['grade' => $grade]));
            }

            if ($point !== '' && (! is_numeric($point) || (float) $point < 0 || (float) $point > 99)) {
                throw DomainRefusal::forField("bands.{$i}.point", __('A grade point is a number like 10 or 9.5.'));
            }

            $bands[] = [
                'grade' => $grade,
                'min_percent' => $marks ? round((float) $min, 2) : null,
                'grade_point' => $point === '' ? null : round((float) $point, 2),
                'remark' => mb_substr($remark, 0, 80) ?: null,
                'is_fail' => filter_var($row['fail'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        if (count($bands) < ($draft ? 1 : 2)) {
            throw DomainRefusal::forField('bands', __('A scale needs at least two grades.'));
        }

        if ($marks) {
            $mins = array_column($bands, 'min_percent');

            if (count(array_unique(array_map('strval', $mins))) !== count($mins)) {
                throw DomainRefusal::forField('bands', __('Two grades start at the same percentage.'));
            }

            if (! $draft && ! in_array(0.0, $mins, true)) {
                throw DomainRefusal::forField('bands', __('The lowest grade has to start at 0%, or some marks would have no grade.'));
            }

            usort($bands, fn (array $a, array $b) => $b['min_percent'] <=> $a['min_percent']);
        }

        return $bands;
    }
}
