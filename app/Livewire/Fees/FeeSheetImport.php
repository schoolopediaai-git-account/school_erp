<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\ImportsASheet;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Models\AcademicSession;
use App\Models\FeeChart;
use App\Services\FeeChartService;
use App\Services\FeeSheetService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\NotImported;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Class-wise fees from Excel (M08-49): download the sheet, fill it in,
 * upload it, then either the list of what to fix or a preview to save.
 *
 * Thin (ADR-002): reading, checking and saving are FeeSheetService's. The
 * sheet is small - a row per class - so it is checked and saved on the spot,
 * not on the queue. The preview is locked: what Save sends back is what the
 * server worked out, and the service works it out again before writing.
 *
 * Check and Save show their steps on the busy cover as they go
 * (ReportsProgress), with the rows and changes counted.
 *
 * With several fee charts (owner, 2026-10-31) the sheet is one chart's -
 * picked on the page, `?chart=` from Fee setup. Picking another chart throws
 * a checked sheet away, so Save always writes the chart it was checked for.
 */
class FeeSheetImport extends Component
{
    use ImportsASheet, InteractsWithToasts, ReportsProgress, WithFileUploads;

    /** @var list<array{row: ?int, column: ?string, message: string, fix: string, class_id: ?int, head_id: ?int, key: ?string}> */
    #[Locked]
    public array $problems = [];

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $preview = null;

    /** The uploaded file's name, shown over the result. */
    #[Locked]
    public string $fileName = '';

    /** @var array{created: int, updated: int, changed: int}|null */
    #[Locked]
    public ?array $saved = null;

    public bool $confirmingSave = false;

    /**
     * The checked sheet with its mistakes as the "not imported" workbook
     * (NotImported's id and its rows), or null.
     *
     * @var array{id: string, rows: int}|null
     */
    #[Locked]
    public ?array $notImported = null;

    /** The fee chart the sheet is for; null is the first (or the only) one. */
    #[Url]
    public ?int $chart = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $this->chart = $this->feeChart()?->id;
    }

    /** Another chart: a sheet checked for the old one is not saved into this one. */
    public function updatedChart(): void
    {
        $this->chart = $this->feeChart()?->id;
        $this->startOver();
    }

    /** Upload and check. Nothing is saved. */
    public function check(FeeSheetService $sheets): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $session = $this->session();

        if ($session === null || $session->isClosed()) {
            $this->toastError(__('This session is closed, so its fees cannot change.'));

            return;
        }

        $this->validateFile();

        $this->progressSteps([
            ['label' => __('Reading the file'), 'unit' => __('rows read')],
            ['label' => __('Checking each class'), 'unit' => __('rows'), 'weight' => 2],
            ['label' => __('Working out the fee groups'), 'weight' => 2],
        ]);
        $result = $sheets->check($this->file, $session, $this->feeChart(), $this->progressReporter(['read' => 1, 'classes' => 2, 'plan' => 3]));
        $this->progressDone();

        $this->fileName = (string) $this->file->getClientOriginalName();
        $this->problems = $result['errors'];
        $this->preview = $result['preview'];
        $this->saved = null;
        $this->notImported = $result['errors'] === [] ? null : $sheets->notImported($this->file, $result['errors']);
        $this->reset('file');
    }

    #[Can('fees.setup:edit')]
    public function save(FeeSheetService $sheets): void
    {
        $this->confirmingSave = false;
        $session = $this->session();

        if ($this->preview === null || $session === null) {
            return;
        }

        $this->progressSteps([['label' => __('Saving the fees'), 'unit' => __('changes')]]);

        try {
            $this->saved = $sheets->apply($this->preview, $session, $this->feeChart(), $this->progressReporter(1));
            $this->progressDone();
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->preview = null;
        $this->problems = [];
        $this->toast(__('Class-wise fees saved.'));
    }

    /** The checked sheet with "Why not imported" on each row, to fix and upload again. */
    public function downloadNotImported(): ?BinaryFileResponse
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $download = NotImported::download($this->notImported['id'] ?? null, 'class-fees');

        if ($download === null) {
            $this->toastError(__('The list is no longer there. Upload the sheet again.'));
        }

        return $download;
    }

    /** Back to the upload, the result thrown away. */
    public function startOver(): void
    {
        $this->reset(['problems', 'preview', 'fileName', 'saved', 'confirmingSave', 'notImported', 'file']);
        $this->resetErrorBag();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $session = $this->session();
        $closed = $session === null || $session->isClosed();
        $canSave = Gate::allows('fees.setup:edit');
        $state = match (true) {
            $closed, $this->saved !== null => null,
            $this->problems !== [] => 'problems',
            $this->preview !== null => 'preview',
            default => 'upload',
        };

        $feeChart = $this->feeChart();

        return view('livewire.fees.fee-sheet-import', [
            'feeChart' => $feeChart,
            'chartQuery' => $feeChart === null ? [] : ['chart' => $feeChart->id],
            'chartOptions' => $feeChart === null ? [] : app(FeeChartService::class)->charts()
                ->mapWithKeys(fn (FeeChart $c) => [(string) $c->id => (string) $c->name])
                ->all(),
            'session' => $session,
            'closed' => $closed,
            'canSave' => $canSave,
            'guideId' => $state === 'upload' || $state === null ? 'fee-sheet-import' : 'fee-sheet-import-'.$state,
            'guide' => $this->guideSteps($state, $canSave),
        ]);
    }

    /**
     * The walk-through for the state on screen: the upload, the list of
     * things to fix, or the preview. A closed session and a saved sheet have
     * nothing to walk through. Save is a step only for whoever can press it.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(?string $state, bool $canSave): array
    {
        if ($state === 'problems') {
            return [
                [
                    'target' => '[data-guide="import-problems"]',
                    'title' => __('Nothing was saved'),
                    'body' => __('The sheet has mistakes, so nothing was imported. Each line shows the row and the column in the sheet.'),
                ],
                [
                    'target' => '[data-guide="import-fix"]',
                    'title' => __('What to do'),
                    'body' => __('Each mistake says how to fix it. Fix them all in the Excel file and save it.'),
                ],
                [
                    'target' => '[data-guide="import-again"]',
                    'title' => __('Upload it again'),
                    'body' => __('Press this and upload the corrected sheet. It is checked again before anything is saved.'),
                ],
            ];
        }

        if ($state === 'preview') {
            $steps = [
                [
                    'target' => '[data-guide="import-counts"]',
                    'title' => __('What will change'),
                    'body' => __('How many classes are in the sheet, how many fee groups are new or changed, and how many students already have a bill.'),
                ],
                [
                    'target' => '[data-guide="import-preview"]',
                    'title' => __('Check each class'),
                    'body' => __('Each row is a class with its fees and the total for a year. New means a new fee group is made; Changes means an old one gets the new amounts.'),
                ],
            ];

            if ($canSave) {
                $steps[] = [
                    'target' => '[data-guide="import-save"]',
                    'title' => __('Save the fees'),
                    'body' => __('Press Save fees and say yes. Students already billed keep their bill; the new amounts are for fees given from now on.'),
                ];
            }

            $steps[] = [
                'target' => '[data-guide="import-start-over"]',
                'title' => __('A different sheet'),
                'body' => __('Something looks wrong? Fix the sheet and upload it again. Nothing is saved until you press Save fees.'),
            ];

            return $steps;
        }

        if ($state === 'upload') {
            return [
                [
                    'target' => '[data-guide="import-how"]',
                    'title' => __('How it works'),
                    'body' => __('Download the sheet, type the fees, and upload it here. You see every class\'s fee before anything is saved.'),
                ],
                ...($this->feeChart() !== null ? [[
                    'target' => '[data-guide="import-chart"]',
                    'title' => __('Pick the fee chart'),
                    'body' => __('Your school has more than one fee chart. The template and the check are for the chart picked here, its classes and its fees only.'),
                ]] : []),
                [
                    'target' => '[data-guide="import-template"]',
                    'title' => __('Download the template'),
                    'body' => __('It has a row for each class and a column for each fee and instalment. Type 0 where a class does not pay a fee. Do not change the names.'),
                ],
                [
                    'target' => '[data-guide="import-file"]',
                    'title' => __('Pick the filled sheet'),
                    'body' => __('Choose the Excel file you filled in, .xlsx or .csv.'),
                ],
                [
                    'target' => '[data-guide="import-check"]',
                    'title' => __('Check the sheet'),
                    'body' => __('Press Check the sheet. You get a list of mistakes to fix, or a preview of every class\'s fee to save.'),
                ],
            ];
        }

        return [];
    }

    /**
     * The chart the sheet is for - null with a single chart, so the sheet is
     * the whole school's as it always was.
     */
    private function feeChart(): ?FeeChart
    {
        $charts = app(FeeChartService::class);

        return $charts->charts()->count() > 1 ? $charts->find($this->chart) : null;
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }
}
