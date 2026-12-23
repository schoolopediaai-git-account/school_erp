<?php

namespace App\Livewire\Payroll;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Payroll\PayrollRun;
use App\Services\Payroll\PayrollRunService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Payroll -> Salary sheets (M16-04, docs/design/payroll-module.md §3, §16.3).
 *
 * Every month's sheet, newest first, with its status and totals; and the
 * month to prepare next - what stands in its way (days awaiting the
 * principal, staff with no salary structure) and the button that builds it.
 * The work is PayrollRunService's; this holds the chosen month and renders.
 */
class PayrollRuns extends Component
{
    use InteractsWithToasts, WithPagination;

    /** The month to prepare, "2026-10". */
    #[Url(as: 'month')]
    public string $month = '';

    public function mount(): void
    {
        $this->authorize('payroll.view');

        if (! array_key_exists($this->month, $this->months())) {
            $this->month = now()->format('Y-m');
        }
    }

    public function generate(PayrollRunService $runs): void
    {
        $this->authorize('payroll.prepare');

        [$year, $month] = $this->chosen();

        try {
            $run = $runs->generate($year, $month);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->redirectRoute('payroll.run', $run, navigate: true);
    }

    /** @return array{0: int, 1: int} */
    private function chosen(): array
    {
        $month = array_key_exists($this->month, $this->months()) ? $this->month : now()->format('Y-m');
        [$y, $m] = array_map('intval', explode('-', $month));

        return [$y, $m];
    }

    /**
     * The months that can be prepared: the next one, this one and the
     * eleven before it - "2026-10" => "October 2026".
     *
     * @return array<string, string>
     */
    private function months(): array
    {
        $out = [];
        $at = now()->startOfMonth()->addMonth();

        for ($i = 0; $i < 13; $i++) {
            $out[$at->format('Y-m')] = $at->translatedFormat('F Y');
            $at = $at->subMonth();
        }

        return $out;
    }

    #[Layout('components.layouts.app')]
    public function render(): View
    {
        $runs = app(PayrollRunService::class);
        [$year, $month] = $this->chosen();
        $live = $runs->liveRun($year, $month);

        return view('livewire.payroll.payroll-runs', [
            'runs' => PayrollRun::query()->orderByDesc('year')->orderByDesc('month')->orderByDesc('id')->paginate(12),
            'months' => $this->months(),
            'monthLabel' => Carbon::create($year, $month, 1)->translatedFormat('F Y'),
            'live' => $live,
            'warnings' => $runs->warnings($year, $month, $live),
            'canPrepare' => Gate::allows('payroll.prepare'),
            'canDecide' => Gate::allows('payroll.approve_deductions'),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The page's "Show me how" walk-through. A step whose thing is not on
     * screen - the warnings when nothing stands in the way, "Open the sheet"
     * before the month is built - is skipped by x-guide; a step about a
     * button the role does not have is left out here.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $canDecide = Gate::allows('payroll.approve_deductions');

        return [
            ['target' => '[data-guide="prepare"]', 'title' => __('Prepare a month'), 'body' => __('This box makes one month’s salary sheet. Every month you start here.')],
            ['target' => '[data-guide="month"]', 'title' => __('Pick the month'), 'body' => __('Choose the Month whose salary you want to make.')],
            ['target' => '[data-guide="before-build"]', 'title' => __('Before you build'), 'body' => $canDecide
                ? __('Days waiting for your decision are not cut from salary. Press Decide them to decide them first. Staff with no salary set are left off the sheet.')
                : __('Days waiting for the principal’s decision are not cut from salary. Ask the principal to decide them first. Staff with no salary set are left off the sheet.')],
            ...(Gate::allows('payroll.prepare') ? [
                ['target' => '[data-guide="generate"]', 'title' => __('Make the sheet'), 'body' => __('Press Generate to make the sheet. Everybody with a salary set gets a line. If the sheet is still a draft, press Build again to work it out afresh; amounts typed on it are kept.')],
            ] : []),
            ['target' => '[data-guide="open-sheet"]', 'title' => __('Open the sheet'), 'body' => __('Once the month is made, press this button to open its sheet and check it.')],
            ['target' => '[data-guide="months"]', 'title' => __('All months'), 'body' => __('Every month’s sheet, newest first, with its status: Draft, Approved, Paid or Reversed. Press Open to see one.')],
        ];
    }
}
