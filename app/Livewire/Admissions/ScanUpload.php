<?php

namespace App\Livewire\Admissions;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Livewire\Concerns\ShowsScanReading;
use App\Models\AdmissionApplication;
use App\Services\ScanExtractionService;
use App\Support\Access\ParentScope;
use App\Support\Context\SchoolContext;
use App\Support\Queue\WebQueueRunner;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Scan paper forms (admissions.scan): upload one filled-in paper form - a PDF
 * or its page photos - and it becomes an application for staff to check.
 * The reading is queued; this page lists the latest scans and how each is
 * doing, with "Try again" on one that failed.
 *
 * Saving shows real steps on the busy cover (ReportsProgress): checking the
 * files, saving the pages one by one, and - when the AI reader is set up -
 * starting to read (on a sync queue the read itself runs in that step).
 */
class ScanUpload extends Component
{
    use InteractsWithToasts, ReportsProgress, ShowsScanReading, WithFileUploads;

    /** @var array<int, mixed> */
    public array $scans = [];

    public function mount(): void
    {
        abort_if(app(ParentScope::class)->isParent(auth()->user()), 403);
    }

    #[Can('admissions.scan:add')]
    public function storeScan(ScanExtractionService $service): void
    {
        $this->validate([
            'scans' => ['required', 'array', 'min:1', 'max:'.config('admissions.scan_max_files')],
            'scans.*' => ['file', 'max:'.config('admissions.scan_max_kb'), 'mimes:pdf,jpg,jpeg,png,webp'],
        ], [
            'scans.required' => __('Choose the scanned pages to upload.'),
            'scans.max' => __('Upload at most :max files for one form.', ['max' => config('admissions.scan_max_files')]),
            'scans.*.max' => __('A scan can be at most 10 MB a file.'),
            'scans.*.mimes' => __('Upload the scan as a PDF or as images.'),
        ]);

        $configured = $service->isConfigured();
        $this->progressSteps(array_values(array_filter([
            ['label' => __('Checking the files'), 'unit' => __('files'), 'weight' => 1],
            ['label' => __('Saving the pages'), 'unit' => __('pages'), 'weight' => 4],
            $configured ? ['label' => __('Starting to read the form'), 'weight' => 2] : null,
        ])));

        try {
            $application = $service->createFromScan(
                array_values($this->scans),
                auth()->id(),
                $this->progressReporter(['check' => 1, 'save' => 2, 'read' => 3]),
            );
        } catch (DomainRefusal $refusal) {
            $this->addError('scans', $refusal->getMessage());

            return;
        }

        $this->progressDone();
        $this->scans = [];

        $this->toast($service->isConfigured()
            ? __('Application :no made from the scan. The AI is reading it.', ['no' => $application->application_no])
            : __('Application :no made from the scan. Type it in from the pages.', ['no' => $application->application_no]));
    }

    #[Can('admissions.scan:add')]
    public function retry(int $id, ScanExtractionService $service): void
    {
        try {
            $service->retry(AdmissionApplication::query()->findOrFail($id));
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    public function removeScan(int $index): void
    {
        unset($this->scans[$index]);
        $this->scans = array_values($this->scans);
    }

    /** While anything is being read: move the queue along. */
    public function tick(WebQueueRunner $runner): void
    {
        $runner->drain(8);
    }

    /**
     * The "Show me how" walk-through, in the order a first-time clerk works.
     * The page list and its Remove show only once files are chosen; until
     * then x-guide skips those two balloons.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="scan-pick"]',
                'title' => __('Choose the pages'),
                'body' => __('Press Choose files. Pick one PDF of the whole form, or a photo of each page.'),
            ],
            [
                'target' => '[data-guide="scan-pages"]',
                'title' => __('Check the order'),
                'body' => __('The pages show here in order, first page on top. If the order is wrong, choose the files again in the right order.'),
            ],
            [
                'target' => '[data-guide="scan-remove"]',
                'title' => __('Take out a wrong page'),
                'body' => __('Press Remove next to a page you picked by mistake.'),
            ],
            [
                'target' => '[data-guide="scan-upload"]',
                'title' => __('Upload the form'),
                'body' => __('Press this button. The form becomes an application for someone to check.'),
            ],
            [
                'target' => '[data-guide="scan-recent"]',
                'title' => __('See how it went'),
                'body' => __('Your scan shows here. Open it to check the answers. If it failed, press Try again.'),
            ],
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(ScanExtractionService $service)
    {
        $recent = AdmissionApplication::query()
            ->where('source', AdmissionApplication::OFFLINE)
            // Only the session picked in the top bar (owner, 2026-12-06).
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->with('schoolClass')
            ->latest('id')
            ->limit(15)
            ->get();

        return view('livewire.admissions.scan-upload', [
            'configured' => $service->isConfigured(),
            'recent' => $recent,
            'guide' => $this->guideSteps(),
            'reading' => $recent->contains(fn ($a) => in_array($a->scan_status, [AdmissionApplication::SCAN_QUEUED, AdmissionApplication::SCAN_READING], true)),
            // The busy cover while the AI reads a form on the queue.
            'background' => $this->scanReadingProgress($recent),
        ])->title(__('Scan paper forms'));
    }
}
