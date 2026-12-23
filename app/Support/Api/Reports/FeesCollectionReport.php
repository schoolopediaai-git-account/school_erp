<?php

namespace App\Support\Api\Reports;

use App\Services\FeeCollectionReportService;
use App\Support\Context\SessionDay;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\Request;

/**
 * Fee collection (date-wise): Reports -> Fee collection on the web
 * (Livewire\Reports\FeeCollectionReport), every figure FeeCollectionReportService's.
 * The receipts over the dates and, beside them, the relief given (never
 * counted as money collected). Cancelled receipts are left out, as the page opens.
 */
final class FeesCollectionReport extends ReportBuilder
{
    public function key(): string
    {
        return 'fees-collection';
    }

    public function title(): string
    {
        return __('Fee collection (date-wise)');
    }

    public function group(): string
    {
        return __('Fees');
    }

    public function build(Request $request): array
    {
        $service = app(FeeCollectionReportService::class);

        // Today (the session's last day for an old session), as the page opens.
        $from = $this->date($request, 'from') ?? SessionDay::date();
        $to = $this->date($request, 'to') ?? SessionDay::date();
        [$from, $to] = $from <= $to ? [$from, $to] : [$to, $from];

        [$class, $section, $classFilters] = $this->classAndSection($request);
        $modes = app(LookupCatalogue::class)->options('payment_mode');
        $mode = $this->choice($request, 'mode', $modes);
        $shows = array_map(fn (string $label) => __($label), FeeCollectionReportService::SHOWS);
        $show = (string) $this->choice($request, 'show', $shows, FeeCollectionReportService::SHOW_BOTH);
        [$company, $companyFilter] = $this->company($request);
        [$student, $studentFilter] = $this->studentFilter($request);

        // The card picked above the list (the web's pickCard): checked as the
        // page checks it, and a By class line goes once a class is chosen,
        // as the page drops it on a class change.
        $asked = $request->query('card');
        $card = FeeCollectionReportService::validCard(is_string($asked) ? $asked : '', $show);
        if ($class !== null && str_starts_with($card, 'class:')) {
            $card = '';
        }

        $filters = [
            'from' => $from,
            'to' => $to,
            'class_id' => $class,
            'section_id' => $section,
            'mode_code' => $mode,
            'include_cancelled' => false,
            'show' => $show,
            'search' => '',
            'company_id' => $company,
            'student_id' => $student?->id,
            'card' => $card !== '' ? $card : null,
        ];

        $lines = $service->lines($filters)->paginate(self::PER_PAGE, ['*'], 'page', $this->page($request));
        $rows = $service->linesFor($lines->getCollection(), $filters);
        $rte = $this->rte(array_column($rows, 'student_id'));

        $summary = $service->summary($filters);
        $relief = $show !== FeeCollectionReportService::SHOW_RECEIPTS ? $service->reliefSummary($filters) : null;
        [$stats, $cards] = $this->cards($summary, $relief, $show, $card, $class);

        $listTotals = $service->listTotals($filters);

        // A picked line nobody paid by any more still names itself.
        if ($card !== '' && ! isset($cards[$card])) {
            $cards[$card] = $service->cardLabel($card);
        }

        // Where the drill-down stands, after the dates: "... · Asha Das · Mode: Cash".
        $where = array_filter([
            $student?->fullName(),
            $card !== '' ? $cards[$card] : null,
        ]);

        // Relief under the list: the kinds the picked card leaves on it, as
        // the web page's footer (none for a receipts card).
        $reliefTotal = null;
        if ($relief !== null && $listTotals['kinds'] !== []) {
            $reliefTotal = 0.0;
            foreach ($listTotals['kinds'] as $kind) {
                $reliefTotal += (float) ($relief[$kind] ?? 0);
            }
        }

        return $this->respond(
            implode(' · ', [$this->range($from, $to), ...$where]),
            [
                $this->filter('from', __('From'), 'date', $from, true),
                $this->filter('to', __('To'), 'date', $to, true),
                ...$classFilters,
                $this->filter('mode', __('Mode'), 'select', $mode, false, $modes),
                $this->filter('show', __('Show'), 'select', $show, true, $shows),
                $this->filter('card', __('Show only'), 'select', $card, false, $cards),
                ...$studentFilter,
                ...$companyFilter,
            ],
            $stats,
            [
                $this->column('student', __('Student'), 'text', true),
                $this->column('receipt_no', __('Receipt no.')),
                $this->column('date', __('Date'), 'date'),
                $this->column('class', __('Class')),
                $this->column('type', __('Type')),
                $this->column('mode', __('Mode')),
                $this->column('collected', __('Collected'), 'money'),
                $this->column('relief', __('Relief'), 'money'),
            ],
            array_map(fn (array $row) => [
                'student' => $this->student($row['student'], $rte[$row['student_id']] ?? false),
                'receipt_no' => $row['receipt_no'] !== '' ? $row['receipt_no'] : null,
                'date' => $row['date']->toDateString(),
                'class' => $row['class'],
                'type' => __($row['type_label']),
                'mode' => $row['mode'] !== '' ? $row['mode'] : null,
                // A receipt has no relief and a relief line no money in: null, not 0.
                'collected' => $row['total'] !== null ? $this->money($row['total']) : null,
                'relief' => $row['relief_amount'] !== null ? $this->money($row['relief_amount']) : null,
            ] + ($student === null ? [
                // A line opens that student's own collection over the same
                // dates, whatever card is picked; with a student chosen this
                // is the last level.
                'drill' => $this->drill($row['student'], ['student_id' => $row['student_id'], 'card' => null]),
            ] : []), $rows),
            [
                'collected' => $listTotals['receipts'] ? $this->money($listTotals['total']) : null,
                'relief' => $reliefTotal !== null ? $this->money($reliefTotal) : null,
            ],
            __('No receipts in these dates.'),
            $this->meta($lines->currentPage(), $lines->lastPage(), $lines->total()),
        );
    }

    /**
     * The cards above the list, as the web page draws them (Collected, Fees,
     * Late fee, Advance held; the relief row; By mode and By class), and the
     * labels of the cards that may be picked. A card that narrows the list
     * drills to it (`card`); the one picked now does not drill again.
     *
     * @param  array<string, mixed>  $summary  FeeCollectionReportService::summary()
     * @param  array<string, mixed>|null  $relief  FeeCollectionReportService::reliefSummary(), null when only receipts are shown
     * @return array{0: list<array<string, mixed>>, 1: array<string, string>}
     */
    private function cards(array $summary, ?array $relief, string $show, string $picked, ?int $class): array
    {
        $stats = [];
        $labels = [];

        $card = function (string $key, string $label, float|int $value, string $kind = 'money') use (&$stats, &$labels, $show, $picked) {
            $pickable = FeeCollectionReportService::validCard($key, $show) !== '';
            if ($pickable) {
                $labels[$key] = $label;
            }
            $stats[] = $this->stat($label, $value, $kind, $pickable && $key !== $picked ? $this->drill($label, ['card' => $key]) : null);
        };

        $card('collected', __('Collected'), $this->money($summary['total']));
        $stats[] = $this->stat(__('Receipts'), $summary['receipts'], 'number');
        $card('fees', __('Fees'), $this->money($summary['fees']));
        $card('fine', __('Late fee'), $this->money($summary['fine']));
        $card('advance', __('Advance held'), $this->money($summary['advance']));

        if ($relief !== null) {
            $card('concessions', __('Concessions'), $this->money($relief['concessions']));
            $card('waive_off', __('Waive off'), $this->money($relief['waive_off']));
            $card('relief', __('Total relief'), $this->money($relief['total']));
            if ($show === FeeCollectionReportService::SHOW_BOTH) {
                $card('settled', __('Fees settled'), $this->money($summary['total'] + $relief['total']));
            }
        }

        // By mode and By class: receipts only, By class across the whole school.
        if ($summary['receipts'] > 0 && $show !== FeeCollectionReportService::SHOW_RELIEF) {
            foreach ($summary['by_mode'] as $line) {
                $card('mode:'.$line['id'], __('Mode: :name', ['name' => $line['mode']]), $this->money($line['total']));
            }

            if ($class === null) {
                foreach ($summary['by_class'] as $line) {
                    $card('class:'.$line['id'], __('Class: :name', ['name' => $line['class']]), $this->money($line['total']));
                }
            }
        }

        return [$stats, $labels];
    }
}
