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

    /** Start a scale from a template: its bands, and where it is usually used. */
    public function createFromTemplate(string $key, ?int $userId = null): GradeScale
    {
        $template = GradeScaleTemplates::find($key)
            ?? throw DomainRefusal::forField('template', __('Pick a scale to start from.'));

        return DB::transaction(function () use ($template, $key, $userId) {
            $scale = $this->create($template['name'], $template['kind'], $key);
            $version = $scale->versions()->first();

            $this->saveBands($version, array_map(fn (array $band) => [
                'grade' => $band['grade'],
                'min' => $band['min'] ?? null,
                'point' => $band['point'] ?? null,
                'remark' => $band['remark'] ?? null,
                'fail' => $band['fail'] ?? false,
            ], $template['bands']), null, $userId);

            $part = $template['part'] ? $this->catalogue->find('subject_kind', $template['part']) : null;
            $classes = $template['classes']
                ? SchoolClass::query()->whereIn('code', $template['classes'])->pluck('id')->all()
                : [];

            $this->setUses($scale, $part ? [$part] : [], $classes);

            return $scale->fresh(['versions.bands', 'uses']);
        });
    }

    /** A new, empty scale - bands are added before it is used. */
    public function create(string $name, string $kind, ?string $pattern = null): GradeScale
    {
        $name = trim($name);

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Give the scale a name, like “Scholastic”.'));
        }

        if (! in_array($kind, [GradeScale::MARKS, GradeScale::DIRECT], true)) {
            throw DomainRefusal::forField('kind', __('Choose whether marks are turned into a grade or the grade is given directly.'));
        }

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

    public function rename(GradeScale $scale, string $name, bool $active = true): GradeScale
    {
        $name = trim($name);

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Give the scale a name, like “Scholastic”.'));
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
    public function saveBands(GradeScaleVersion $version, array $rows, ?string $reference = null, ?int $userId = null): GradeScaleVersion
    {
        if ($version->isLocked()) {
            throw DomainRefusal::forField('bands', __('Grades have been given on this version, so it cannot change. Start a new version from a date instead.'));
        }

        $bands = $this->cleanBands($version->scale, $rows);

        return DB::transaction(function () use ($version, $bands, $reference, $userId) {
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

        $scale->delete();
    }

    // ============================================================= reading

    /**
     * The scale that grades a subject in a class: the most particular active
     * scale whose uses match, a marks scale for a subject shown as a grade
     * from marks - or whenever `$marks` asks for one (the result engine
     * grading a percentage). Null when the school has set none up.
     */
    public function scaleFor(Subject $subject, SchoolClass|int $class, ?bool $marks = null): ?GradeScale
    {
        $classId = $class instanceof SchoolClass ? $class->id : $class;
        $partId = $this->catalogue->find('subject_kind', $subject->category);
        $needsMarks = $marks ?? $subject->result_as === 'MARKS_TO_GRADE';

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
                // a direct scale wins a tie for a subject graded directly.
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
        return $this->scaleFor($subject, $class, $marks)?->versionOn($exam->starts_on);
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
    private function cleanBands(GradeScale $scale, array $rows): array
    {
        $bands = [];
        $seen = [];
        $marks = $scale->convertsMarks();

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
                throw DomainRefusal::forField("bands.{$i}.min", __(':grade needs the percentage it starts from, 0 to 100.', ['grade' => $grade]));
            }

            if (! $marks && $min !== '') {
                throw DomainRefusal::forField("bands.{$i}.min", __('A scale graded directly has no percentages.'));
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

        if (count($bands) < 2) {
            throw DomainRefusal::forField('bands', __('A scale needs at least two grades.'));
        }

        if ($marks) {
            $mins = array_column($bands, 'min_percent');

            if (count(array_unique(array_map('strval', $mins))) !== count($mins)) {
                throw DomainRefusal::forField('bands', __('Two grades start at the same percentage.'));
            }

            if (! in_array(0.0, $mins, true)) {
                throw DomainRefusal::forField('bands', __('The lowest grade has to start at 0%, or some marks would have no grade.'));
            }

            usort($bands, fn (array $a, array $b) => $b['min_percent'] <=> $a['min_percent']);
        }

        return $bands;
    }
}
