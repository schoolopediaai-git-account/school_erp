<?php

namespace App\Livewire\Admissions;

use App\Models\AcademicSession;
use App\Services\EnquiryService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\ParentScope;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The enquiry report (front-desk-module.md §4.7, M23-27): for each place
 * families heard of the school, how many enquired, registered and joined,
 * and why families said no - so the school knows where its advertising
 * money works. Thin (ADR-002): the figures are EnquiryService::report(), the
 * same filters the Enquiries list uses, so a number here is the list's count.
 */
class EnquiryReport extends Component
{
    #[Url]
    public ?int $session = null;

    #[Url]
    public ?int $class = null;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        abort_if(app(ParentScope::class)->isParent(auth()->user()), 403);
        abort_unless(Gate::allows('admissions.enquiries.reports'), 403);

        // The report starts on the session picked in the top bar; "All
        // sessions" stays a deliberate pick.
        $this->session ??= app(SchoolContext::class)->sessionId();
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'from', 'to']);
        $this->session = app(SchoolContext::class)->sessionId();
    }

    public function hasFilters(): bool
    {
        return $this->session !== app(SchoolContext::class)->sessionId() || $this->class !== null || $this->from !== '' || $this->to !== '';
    }

    /** @return array<string, mixed> */
    private function filters(): array
    {
        return ['session' => $this->session, 'class' => $this->class, 'from' => $this->from, 'to' => $this->to];
    }

    /** The report as an Excel workbook: one sheet by source, one by reason. */
    public function export(EnquiryService $enquiries): BinaryFileResponse
    {
        abort_unless(Gate::allows('admissions.enquiries.reports'), 403);

        $report = $enquiries->report($this->filters());
        $percent = fn (int $part, int $whole) => EnquiryService::percent($part, $whole) === null ? '' : EnquiryService::percent($part, $whole).'%';

        $sources = array_map(fn (array $row) => [
            $row['label'], $row['enquiries'], $row['registered'], $percent($row['registered'], $row['enquiries']),
            $row['admitted'], $percent($row['admitted'], $row['enquiries']), $row['rejected'],
        ], $report['sources']);

        $t = $report['totals'];
        $sources[] = [__('Total'), $t['enquiries'], $t['registered'], $percent($t['registered'], $t['enquiries']), $t['admitted'], $percent($t['admitted'], $t['enquiries']), $t['rejected']];

        $file = tempnam(sys_get_temp_dir(), 'enq').'.xlsx';

        Sheet::writeBook($file, [
            [
                'name' => __('By source'),
                'headings' => [__('Heard of us from'), __('Enquiries'), __('Registered'), __('Registered %'), __('Admitted'), __('Admitted %'), __('Not joining')],
                'rows' => $sources,
                'widths' => [1 => 28],
            ],
            [
                'name' => __('Why not joining'),
                'headings' => [__('Reason'), __('Families')],
                'rows' => array_map(fn (array $r) => [$r['label'], $r['count']], $report['reasons']),
                'widths' => [1 => 32],
            ],
        ], letterhead: true);

        return response()->download($file, 'enquiry-report-'.now()->format('Y-m-d').'.xlsx', ['Content-Type' => Sheet::MIME])->deleteFileAfterSend();
    }

    #[Layout('components.layouts.app')]
    public function render(EnquiryService $enquiries)
    {
        return view('livewire.admissions.enquiry-report', [
            'report' => $enquiries->report($this->filters()),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sessions' => AcademicSession::query()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            'guide' => [
                [
                    'target' => '[data-guide="report-filters"]',
                    'title' => __('Choose what to count'),
                    'body' => __('It starts on the session picked at the top. Pick a class or dates, or All sessions to count every enquiry.'),
                ],
                [
                    'target' => '[data-guide="by-source"]',
                    'title' => __('Where families come from'),
                    'body' => __('Each line is one place families heard of the school: how many asked, how many filled the form, how many joined.'),
                ],
                [
                    'target' => '[data-guide="by-reason"]',
                    'title' => __('Why families said no'),
                    'body' => __('How many families did not join, for each reason. Use it to see what to fix.'),
                ],
                [
                    'target' => '[data-guide="export"]',
                    'title' => __('Download in Excel'),
                    'body' => __('Download Excel saves both tables as a file you can print or send.'),
                ],
            ],
        ])->title(__('Enquiry report'));
    }
}
