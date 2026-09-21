<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\GradeScale;
use App\Models\GradeScaleVersion;
use App\Models\SchoolClass;
use App\Services\GradeScaleService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\GradeScaleTemplates;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Examination → Grade scales (M11-05).
 *
 * The school's scales, each with its dated versions and where it applies.
 * Start one from a template or from nothing, set its bands, and say which
 * subject kinds (report card parts) and classes it grades. A version somebody has been graded
 * on is read-only; changing it is a new version from a date.
 *
 * Thin by ADR-002: every rule is GradeScaleService's.
 */
class GradeScales extends Component
{
    use InteractsWithToasts;

    /** The scale open for editing, in the URL so a link reopens it. */
    #[Url(as: 'scale')]
    public ?int $scaleId = null;

    public ?int $versionId = null;

    /** @var list<array{grade: string, min: string, point: string, remark: string, fail: bool}> */
    public array $bands = [];

    public string $reference = '';

    /** @var array{name: string, active: bool, parts: list<string>, classes: list<string>} */
    public array $scaleForm = ['name' => '', 'active' => true, 'parts' => [], 'classes' => []];

    public bool $adding = false;

    public string $template = '';

    /** @var array{name: string, kind: string} */
    public array $blank = ['name' => '', 'kind' => GradeScale::MARKS];

    public string $newVersionFrom = '';

    public string $newVersionReference = '';

    public ?int $confirmingDelete = null;

    public function mount(): void
    {
        if ($this->scaleId) {
            $this->open($this->scaleId);
        }
    }

    public function startAdding(): void
    {
        $this->close();
        $this->adding = true;
        $this->template = (string) array_key_first(GradeScaleTemplates::ordered($this->board()));
        $this->blank = ['name' => '', 'kind' => GradeScale::MARKS];
        $this->resetErrorBag();
    }

    public function cancelAdding(): void
    {
        $this->adding = false;
        $this->resetErrorBag();
    }

    public function createFromTemplate(GradeScaleService $scales): void
    {
        $scale = $this->attempt(fn () => $scales->createFromTemplate($this->template, auth()->id()));

        if ($scale) {
            $this->adding = false;
            $this->open($scale->id);
            $this->toast(__(':name added. Check the bands against your board’s current circular, then save.', ['name' => $scale->name]));
        }
    }

    public function createBlank(GradeScaleService $scales): void
    {
        $scale = $this->attempt(fn () => $scales->create($this->blank['name'], $this->blank['kind']), 'blank.');

        if ($scale) {
            $this->adding = false;
            $this->open($scale->id);
            $this->toast(__(':name added. Put its grades in below.', ['name' => $scale->name]));
        }
    }

    public function open(int $id, ?int $versionId = null): void
    {
        $scale = GradeScale::with(['versions.bands', 'uses'])->find($id);

        if (! $scale) {
            $this->close();

            return;
        }

        $this->adding = false;
        $this->scaleId = $scale->id;
        $this->scaleForm = [
            'name' => $scale->name,
            'active' => $scale->is_active,
            'parts' => $scale->uses->pluck('report_card_part_id')->filter()->unique()->map(fn ($v) => (string) $v)->values()->all(),
            'classes' => $scale->uses->pluck('school_class_id')->filter()->unique()->map(fn ($v) => (string) $v)->values()->all(),
        ];

        $version = $versionId ? $scale->versions->firstWhere('id', $versionId) : $scale->currentVersion();
        $this->loadVersion($version);
        $this->newVersionFrom = '';
        $this->newVersionReference = '';
        $this->resetErrorBag();
    }

    public function pickVersion(int $versionId): void
    {
        if ($this->scaleId) {
            $this->open($this->scaleId, $versionId);
        }
    }

    public function close(): void
    {
        $this->scaleId = null;
        $this->versionId = null;
        $this->bands = [];
        $this->reference = '';
        $this->resetErrorBag();
    }

    public function addBand(): void
    {
        $this->bands[] = ['grade' => '', 'min' => '', 'point' => '', 'remark' => '', 'fail' => false];
    }

    public function removeBand(int $index): void
    {
        unset($this->bands[$index]);
        $this->bands = array_values($this->bands);
    }

    public function saveBands(GradeScaleService $scales): void
    {
        $version = $this->version();

        if ($version && $this->attempt(fn () => $scales->saveBands($version, $this->bands, $this->reference, auth()->id()))) {
            $this->loadVersion($version->fresh('bands'));
            $this->toast(__('Grades saved.'));
        }
    }

    public function saveScale(GradeScaleService $scales): void
    {
        $scale = $this->scale();

        if (! $scale) {
            return;
        }

        $done = $this->attempt(function () use ($scales, $scale) {
            $scales->rename($scale, $this->scaleForm['name'], (bool) $this->scaleForm['active']);
            $scales->setUses($scale, $this->scaleForm['parts'], $this->scaleForm['classes']);

            return true;
        }, 'scaleForm.');

        if ($done) {
            $this->toast(__(':name saved.', ['name' => $scale->fresh()->name]));
        }
    }

    public function newVersion(GradeScaleService $scales): void
    {
        $scale = $this->scale();

        if (! $scale) {
            return;
        }

        $version = $this->attempt(fn () => $scales->newVersion($scale, $this->newVersionFrom, $this->newVersionReference, auth()->id()), 'newVersion.');

        if ($version) {
            $this->open($scale->id, $version->id);
            $this->toast(__('New version from :date. Change its grades and save.', ['date' => $version->effective_from->format('d/m/Y')]));
        }
    }

    public function deleteVersion(int $id, GradeScaleService $scales): void
    {
        $version = GradeScaleVersion::find($id);

        if ($version && $this->attempt(fn () => tap(true, fn () => $scales->deleteVersion($version)))) {
            $this->open($version->grade_scale_id);
            $this->toast(__('Version removed.'));
        }
    }

    public function delete(GradeScaleService $scales): void
    {
        $scale = GradeScale::find($this->confirmingDelete);
        $this->confirmingDelete = null;

        if ($scale && $this->attempt(fn () => tap(true, fn () => $scales->delete($scale)))) {
            if ($this->scaleId === $scale->id) {
                $this->close();
            }

            $this->toast(__(':name removed.', ['name' => $scale->name]));
        }
    }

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
            if ($e->field) {
                $this->addError(str_starts_with($e->field, 'bands') ? $e->field : $prefix.$e->field, $e->getMessage());
            } else {
                $this->toastError($e->getMessage());
            }

            return null;
        }
    }

    private function loadVersion(?GradeScaleVersion $version): void
    {
        $this->versionId = $version?->id;
        $this->reference = (string) ($version?->reference ?? '');
        $this->bands = ($version?->bands ?? collect())->map(fn ($band) => [
            'grade' => $band->grade,
            'min' => $band->min_percent === null ? '' : rtrim(rtrim((string) $band->min_percent, '0'), '.'),
            'point' => $band->grade_point === null ? '' : rtrim(rtrim((string) $band->grade_point, '0'), '.'),
            'remark' => (string) $band->remark,
            'fail' => $band->is_fail,
        ])->values()->all();

        if ($this->bands === []) {
            $this->addBand();
            $this->addBand();
        }
    }

    private function scale(): ?GradeScale
    {
        return $this->scaleId ? GradeScale::with('versions')->find($this->scaleId) : null;
    }

    private function version(): ?GradeScaleVersion
    {
        return $this->versionId ? GradeScaleVersion::with('scale')->where('grade_scale_id', $this->scaleId)->find($this->versionId) : null;
    }

    private function board(): ?string
    {
        return app(SchoolContext::class)->school()?->board_code;
    }

    #[Layout('components.layouts.app')]
    public function render(GradeScaleService $scales)
    {
        $all = $scales->scales();
        $selected = $this->scaleId ? $all->firstWhere('id', $this->scaleId) : null;

        return view('livewire.exams.grade-scales', [
            'scales' => $all,
            'selected' => $selected,
            'version' => $selected?->versions->firstWhere('id', $this->versionId),
            'templates' => GradeScaleTemplates::ordered($this->board()),
            'partIds' => collect(app(LookupCatalogue::class)->options('subject_kind'))
                ->mapWithKeys(fn ($label, $code) => [app(LookupCatalogue::class)->find('subject_kind', $code) => $label])->all(),
            'classes' => SchoolClass::query()->ordered()->get(),
            'kinds' => [GradeScale::MARKS => __('Marks are turned into a grade'), GradeScale::DIRECT => __('The grade is given directly')],
            'confirming' => $this->confirmingDelete ? $all->firstWhere('id', $this->confirmingDelete) : null,
        ])->title(__('Grade scales'));
    }
}
