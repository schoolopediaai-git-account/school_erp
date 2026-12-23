<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\GradeScale;
use App\Models\GradeScaleVersion;
use App\Services\GradeScaleService;
use App\Support\Exams\GradeScaleTemplates;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Exams → Grade scales (M11-05, simple-grades-plan.md), laid out as the old
 * ERP's "Marks Grade" page (owner, 2026-12-05): a form on the left adds or
 * changes one grade, the lists of grades are tables on the right.
 *
 * A scale is a named list of grades ("A – C", "A1 – E"). Each grade may say
 * the % it starts from: a % on every grade turns marks into its grades, none
 * means they are only picked. A subject picks its scale on Settings →
 * Subjects; one scale is "used for the total". A version somebody has been
 * graded on is read-only; a change after that is a new version from a date.
 *
 * Thin by ADR-002: every rule is GradeScaleService's.
 */
class GradeScales extends Component
{
    use InteractsWithToasts;

    /** The form's value for "start a new list". */
    public const NEW_LIST = 'new';

    /**
     * The grade form: which list, a name when it is a new one, and the grade.
     *
     * @var array{scale: string, name: string, grade: string, min: string, point: string, remark: string, fail: bool}
     */
    public array $gradeForm = ['scale' => '', 'name' => '', 'grade' => '', 'min' => '', 'point' => '', 'remark' => '', 'fail' => false];

    /** The grade being changed: its version and place in it (highest first). */
    public ?int $editVersion = null;

    public ?int $editIndex = null;

    /** @var array<int|string, int> scale id => the version shown for it */
    public array $versionOf = [];

    /** The list whose settings drawer is open, in the URL so a link reopens it. */
    #[Url(as: 'scale')]
    public ?int $scaleId = null;

    /** @var array{name: string, active: bool} */
    public array $scaleForm = ['name' => '', 'active' => true];

    public string $newVersionFrom = '';

    public string $newVersionReference = '';

    /** The "Start from a list" drawer. */
    public bool $showTemplates = false;

    public string $template = '';

    public ?int $confirmingDelete = null;

    /** The version waiting on "Remove this version?". */
    public ?int $confirmingVersion = null;

    /** The scale waiting on "Use it for the total?". */
    public ?int $confirmingTotal = null;

    /** The grade waiting on "Remove this grade?": its version and place. */
    public ?int $removingVersion = null;

    public ?int $removingIndex = null;

    public function mount(GradeScaleService $scales): void
    {
        $this->resetGradeForm($scales->scales()->first()?->id);

        if ($this->scaleId) {
            $this->settings($this->scaleId);
        }
    }

    // ================================================================ grades

    /** Empty the form for the next grade, keeping the list chosen. */
    public function resetGradeForm(int|string|null $scale = null): void
    {
        $this->gradeForm = [
            'scale' => $scale === null || $scale === '' ? self::NEW_LIST : (string) $scale,
            'name' => '',
            'grade' => '', 'min' => '', 'point' => '', 'remark' => '', 'fail' => false,
        ];
        $this->editVersion = null;
        $this->editIndex = null;
        $this->resetErrorBag();
    }

    public function cancelGrade(): void
    {
        $this->resetGradeForm($this->gradeForm['scale'] === self::NEW_LIST ? null : $this->gradeForm['scale']);
    }

    /** Open one grade of the version shown for its list in the form. */
    public function editGrade(int $versionId, int $index): void
    {
        $version = GradeScaleVersion::with('bands')->find($versionId);
        $band = $version?->bands->values()->get($index);

        if (! $version || ! $band) {
            return;
        }

        $this->gradeForm = [
            'scale' => (string) $version->grade_scale_id,
            'name' => '',
            'grade' => $band->grade,
            'min' => self::number($band->min_percent),
            'point' => self::number($band->grade_point),
            'remark' => (string) $band->remark,
            'fail' => $band->is_fail,
        ];
        $this->editVersion = $version->id;
        $this->editIndex = $index;
        $this->resetErrorBag();
    }

    /** Save the form: one grade added to, or changed in, the list's shown version. */
    public function saveGrade(GradeScaleService $scales): void
    {
        if ($this->denies($this->editIndex !== null ? 'exams.grades:edit' : 'exams.grades:add')) {
            return;
        }

        $row = array_intersect_key($this->gradeForm, array_flip(['grade', 'min', 'point', 'remark', 'fail']));

        if ($this->gradeForm['scale'] === self::NEW_LIST) {
            $scale = $this->attempt(fn () => $scales->startScale($this->gradeForm['name'], $row, auth()->id()));

            if ($scale) {
                $this->toast(__('“:name” added with grade :grade. Add the next grade.', ['name' => $scale->name, 'grade' => trim($row['grade'])]));
                $this->resetGradeForm($scale->id);
            }

            return;
        }

        $version = $this->editIndex !== null
            ? GradeScaleVersion::query()->where('grade_scale_id', (int) $this->gradeForm['scale'])->find($this->editVersion)
            : $this->shownVersion((int) $this->gradeForm['scale']);

        if (! $version) {
            $this->addError('gradeForm.scale', __('Pick the list the grade belongs to.'));

            return;
        }

        if ($this->attempt(fn () => $scales->saveGrade($version, $this->editIndex, $row, auth()->id()))) {
            $this->toast($this->editIndex !== null
                ? __('Grade :grade saved.', ['grade' => trim($row['grade'])])
                : __('Grade :grade added. Add the next one.', ['grade' => trim($row['grade'])]));
            $this->resetGradeForm($version->grade_scale_id);
        }
    }

    public function confirmRemoveGrade(int $versionId, int $index): void
    {
        $this->removingVersion = $versionId;
        $this->removingIndex = $index;
    }

    public function cancelRemoveGrade(): void
    {
        $this->removingVersion = null;
        $this->removingIndex = null;
    }

    /** The yes to "Remove grade …?". */
    #[Can('exams.grades:delete')]
    public function removeGrade(GradeScaleService $scales): void
    {
        $version = $this->removingVersion ? GradeScaleVersion::find($this->removingVersion) : null;
        $index = $this->removingIndex;
        $this->cancelRemoveGrade();

        if ($version && $index !== null && $this->attempt(fn () => $scales->removeGrade($version, $index, auth()->id()))) {
            if ($this->editVersion === $version->id) {
                $this->resetGradeForm($version->grade_scale_id);
            }

            $this->toast(__('Grade removed.'));
        }
    }

    public function pickVersion(int $scaleId, int $versionId): void
    {
        $this->versionOf[$scaleId] = $versionId;

        if ($this->editIndex !== null && (int) $this->gradeForm['scale'] === $scaleId) {
            $this->resetGradeForm($scaleId);
        }
    }

    // ================================================================= lists

    /** Open a list's settings: its name, in use, versions, delete. */
    public function settings(int $id): void
    {
        $scale = GradeScale::find($id);

        if (! $scale) {
            $this->closeSettings();

            return;
        }

        $this->scaleId = $scale->id;
        $this->scaleForm = ['name' => $scale->name, 'active' => $scale->is_active];
        $this->newVersionFrom = '';
        $this->newVersionReference = '';
        $this->resetErrorBag();
    }

    public function closeSettings(): void
    {
        $this->scaleId = null;
        $this->confirmingVersion = null;
        $this->resetErrorBag();
    }

    #[Can('exams.grades:edit')]
    public function saveScale(GradeScaleService $scales): void
    {
        $scale = $this->scaleId ? GradeScale::find($this->scaleId) : null;

        if ($scale && $this->attempt(fn () => $scales->rename($scale, $this->scaleForm['name'], (bool) $this->scaleForm['active']), 'scaleForm.')) {
            $this->toast(__(':name saved.', ['name' => $scale->fresh()?->name]));
        }
    }

    #[Can('exams.grades:add')]
    public function newVersion(GradeScaleService $scales): void
    {
        $scale = $this->scaleId ? GradeScale::find($this->scaleId) : null;

        if (! $scale) {
            return;
        }

        $version = $this->attempt(fn () => $scales->newVersion($scale, $this->newVersionFrom, $this->newVersionReference, auth()->id()), 'newVersion.');

        if ($version) {
            $this->versionOf[$scale->id] = $version->id;
            $this->newVersionFrom = '';
            $this->newVersionReference = '';
            $this->toast(__('New version from :date. Change its grades with the Add grade form.', ['date' => $version->effective_from->format('d/m/Y')]));
        }
    }

    /** The yes to "Remove this version?". */
    #[Can('exams.grades:delete')]
    public function deleteVersion(GradeScaleService $scales): void
    {
        $version = $this->confirmingVersion ? GradeScaleVersion::find($this->confirmingVersion) : null;
        $this->confirmingVersion = null;

        if ($version && $this->attempt(fn () => tap(true, fn () => $scales->deleteVersion($version)))) {
            unset($this->versionOf[$version->grade_scale_id]);
            $this->toast(__('Version removed.'));
        }
    }

    /** The yes to "Use it for the total?". */
    #[Can('exams.grades:edit')]
    public function useForTotal(GradeScaleService $scales): void
    {
        $scale = $this->confirmingTotal ? GradeScale::find($this->confirmingTotal) : null;
        $this->confirmingTotal = null;

        if ($scale && $this->attempt(fn () => $scales->setForTotal($scale))) {
            $this->toast(__(':name now grades the total and percentage.', ['name' => $scale->name]));
        }
    }

    #[Can('exams.grades:delete')]
    public function delete(GradeScaleService $scales): void
    {
        $scale = GradeScale::find($this->confirmingDelete);
        $this->confirmingDelete = null;

        if ($scale && $this->attempt(fn () => tap(true, fn () => $scales->delete($scale)))) {
            if ($this->scaleId === $scale->id) {
                $this->closeSettings();
            }

            if ($this->gradeForm['scale'] === (string) $scale->id) {
                $this->resetGradeForm($scales->scales()->first()?->id);
            }

            $this->toast(__(':name removed.', ['name' => $scale->name]));
        }
    }

    // ============================================================= templates

    public function openTemplates(): void
    {
        $this->showTemplates = true;
        $this->template = (string) array_key_first(GradeScaleTemplates::all());
        $this->resetErrorBag();
    }

    public function closeTemplates(): void
    {
        $this->showTemplates = false;
        $this->resetErrorBag();
    }

    #[Can('exams.grades:add')]
    public function createFromTemplate(GradeScaleService $scales): void
    {
        $scale = $this->attempt(fn () => $scales->createFromTemplate($this->template, auth()->id()), 'template.');

        if ($scale) {
            $this->showTemplates = false;
            $this->resetGradeForm($scale->id);
            $this->toast(__(':name added. Check every grade, and change any with Edit.', ['name' => $scale->name]));
        }
    }

    // ================================================================ helpers

    /**
     * Run a service call; a refusal about one box lands on that box, anything
     * else is a toast. Null when refused.
     */
    private function attempt(callable $call, string $prefix = ''): mixed
    {
        $this->resetErrorBag();

        try {
            return $call();
        } catch (DomainRefusal $e) {
            $field = $this->fieldFor($e->field, $prefix);

            if ($field) {
                $this->addError($field, $e->getMessage());
            } else {
                $this->toastError($e->getMessage());
            }

            return null;
        }
    }

    /** The box a refusal belongs on: a band's on the grade form, else the prefixed one. */
    private function fieldFor(?string $field, string $prefix): ?string
    {
        return match (true) {
            $field === null, $field === 'for_total' => null,
            $field === 'template', $prefix === 'template.' => 'template',
            $field === 'bands' => 'gradeForm',
            str_starts_with($field, 'bands.') => 'gradeForm.'.match (true) {
                str_ends_with($field, '.min') => 'min',
                str_ends_with($field, '.point') => 'point',
                default => 'grade',
            },
            $prefix === '' && in_array($field, ['grade', 'min', 'point', 'name'], true) => 'gradeForm.'.$field,
            default => $prefix.$field,
        };
    }

    /** The version a list shows: the one picked, else the one in force today. */
    private function shownVersion(int $scaleId, ?GradeScale $scale = null): ?GradeScaleVersion
    {
        $scale ??= GradeScale::with('versions.bands')->find($scaleId);
        $picked = $this->versionOf[$scaleId] ?? null;

        return ($picked ? $scale?->versions->firstWhere('id', $picked) : null) ?? $scale?->currentVersion();
    }

    private static function number(mixed $value): string
    {
        return $value === null ? '' : rtrim(rtrim((string) $value, '0'), '.');
    }

    /**
     * "62 – 100", "32 – below 62": where each grade of a version runs, by its
     * place (highest first). Empty strings for a list without percentages.
     *
     * @return list<string>
     */
    private function rangesOf(GradeScaleVersion $version): array
    {
        $bands = $version->bands->values();

        return $bands->map(fn ($band, int $i) => $band->min_percent === null ? '' : ($i === 0
            ? __(':from – 100', ['from' => self::number($band->min_percent)])
            : __(':from – below :next', ['from' => self::number($band->min_percent), 'next' => self::number($bands[$i - 1]->min_percent)])
        ))->all();
    }

    /** "Percent to" for the form: below the next higher grade of the list, or 100. */
    private function formTo(?GradeScaleVersion $version): string
    {
        $min = trim($this->gradeForm['min']);

        if ($min === '' || ! is_numeric($min)) {
            return '';
        }

        $higher = ($version?->bands ?? collect())
            ->reject(fn ($band, int $i) => $this->editIndex !== null && $version?->id === $this->editVersion && $i === $this->editIndex)
            ->pluck('min_percent')
            ->filter(fn ($m) => $m !== null && (float) $m > (float) $min)
            ->min();

        return $higher === null ? '100' : __('below :next', ['next' => self::number($higher)]);
    }

    #[Layout('components.layouts.app')]
    public function render(GradeScaleService $scales)
    {
        /** @var Collection<int, GradeScale> $all */
        $all = $scales->scales();
        $shown = $all->mapWithKeys(fn (GradeScale $scale) => [$scale->id => $this->shownVersion($scale->id, $scale)]);
        $formScale = $this->gradeForm['scale'] === self::NEW_LIST ? null : $all->firstWhere('id', (int) $this->gradeForm['scale']);
        $formVersion = $formScale ? ($this->editIndex !== null ? $formScale->versions->firstWhere('id', $this->editVersion) : $shown->get($formScale->id)) : null;
        $settingsScale = $this->scaleId ? $all->firstWhere('id', $this->scaleId) : null;

        return view('livewire.exams.grade-scales', [
            'scales' => $all,
            'shown' => $shown,
            'ranges' => $shown->map(fn (?GradeScaleVersion $v) => $v ? $this->rangesOf($v) : []),
            'complete' => $shown->map(fn (?GradeScaleVersion $v) => $v !== null && $scales->isComplete($v)),
            'scaleOptions' => $all->mapWithKeys(fn (GradeScale $s) => [(string) $s->id => $s->name])->put(self::NEW_LIST, __('New list…'))->all(),
            'formVersion' => $formVersion,
            'formTo' => $this->formTo($formVersion),
            'templates' => GradeScaleTemplates::all(),
            'subjectCounts' => $scales->subjectCounts(),
            'settingsScale' => $settingsScale,
            'settingsSubjects' => $settingsScale ? $scales->subjectsUsing($settingsScale) : collect(),
            'total' => $all->firstWhere('for_total', true),
            'confirming' => $this->confirmingDelete ? $all->firstWhere('id', $this->confirmingDelete) : null,
            'confirmingTotalScale' => $this->confirmingTotal ? $all->firstWhere('id', $this->confirmingTotal) : null,
            'confirmingVersionRow' => $this->confirmingVersion ? GradeScaleVersion::find($this->confirmingVersion) : null,
            'removingBand' => $this->removingVersion && $this->removingIndex !== null
                ? GradeScaleVersion::with('bands')->find($this->removingVersion)?->bands->values()->get($this->removingIndex)
                : null,
        ])->title(__('Grade scales'));
    }
}
