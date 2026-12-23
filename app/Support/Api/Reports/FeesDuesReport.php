<?php

namespace App\Support\Api\Reports;

use App\Models\Student;
use App\Services\FeeDuesReportService;
use App\Support\Context\SchoolContext;
use Illuminate\Http\Request;

/**
 * Fee due report: Reports -> Fee dues on the web (Livewire\Reports\FeeDuesReport),
 * one line per unpaid instalment, every figure FeeDuesReportService's for the
 * token's session. FeesDefaultersReport is the same report, late lines only,
 * as the web's Fee defaulters page extends Fee dues.
 */
class FeesDuesReport extends ReportBuilder
{
    public function key(): string
    {
        return 'fees-dues';
    }

    public function title(): string
    {
        return __('Fee due report');
    }

    public function group(): string
    {
        return __('Fees');
    }

    /** Only lines past the school's defaulter rule (FeeDefaulterRuleService). */
    protected function lateOnly(): bool
    {
        return false;
    }

    public function build(Request $request): array
    {
        $service = app(FeeDuesReportService::class);

        // No dates is every due date, as the page opens.
        $from = $this->date($request, 'from');
        $to = $this->date($request, 'to');
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        [$class, $section, $classFilters] = $this->classAndSection($request);
        [$company, $companyFilter] = $this->company($request);

        $lines = $service->lines([
            'from' => $from,
            'to' => $to,
            'search' => '',
            'class_id' => $class,
            'section_id' => $section,
            'company_id' => $company,
        ], $this->lateOnly());
        $defaulters = $service->defaulters($lines);
        $summary = $service->summary($lines, $defaulters);

        // The card picked above the list (the web's pickCard): it narrows the
        // list and its totals, never the cards. A By class line goes once a
        // class is chosen, as the page drops it on a class change.
        $asked = $request->query('card');
        $card = $service->validCard(is_string($asked) ? $asked : '', $this->lateOnly());
        if ($class !== null && str_starts_with($card, 'class:')) {
            $card = '';
        }
        $listed = $service->listed($lines, $defaulters, $card);
        $totals = $service->totals($listed);

        [$rows, $meta] = $this->slice($listed->all(), $this->page($request));
        [$stats, $cards] = $this->cards($summary, $card, $class);

        if ($card !== '' && ! isset($cards[$card])) {
            $cards[$card] = (string) $service->cardLabel($card, $listed);
        }

        // A student's line opens their own collection over the session so far.
        [$sessionFrom, $sessionTo] = $this->sessionRange();

        return $this->respond(
            implode(' · ', array_filter([$this->subtitle($from, $to), $card !== '' ? $cards[$card] : null])),
            [
                $this->filter('from', __('Due from'), 'date', $from),
                $this->filter('to', __('Due to'), 'date', $to),
                ...$classFilters,
                $this->filter('card', __('Show only'), 'select', $card, false, $cards),
                ...$companyFilter,
            ],
            $stats,
            [
                $this->column('student', __('Student'), 'text', true),
                $this->column('admission_no', __('Admission no.')),
                $this->column('class', __('Class')),
                $this->column('head', __('Fee')),
                $this->column('instalment', __('Instalment')),
                $this->column('due_date', __('Due date'), 'date'),
                $this->column('days', __('Days past due'), 'number'),
                $this->column('fees', __('Fee due'), 'money'),
                $this->column('fine', __('Late fee'), 'money'),
                $this->column('balance', __('Total due'), 'money'),
            ],
            array_map(function (array $line) use ($sessionFrom, $sessionTo) {
                /** @var Student $student */
                $student = $line['student'];

                return [
                    'student' => $this->student($line['name'], $student->isRte()),
                    'admission_no' => $line['admission_no'],
                    'class' => trim($line['class'].' '.$line['section']),
                    'head' => $line['head'],
                    'instalment' => $line['instalment'] !== '' ? $line['instalment'] : null,
                    'due_date' => $line['due_date']->toDateString(),
                    'days' => $line['days'],
                    'fees' => $this->money($line['fees']),
                    'fine' => $this->money($line['fine']),
                    'balance' => $this->money($line['balance']),
                    'drill' => $this->collectionDrill((int) $line['student_id'], $line['name'], $sessionFrom, $sessionTo),
                ];
            }, $rows),
            [
                'fees' => $this->money($totals['fees']),
                'fine' => $this->money($totals['fine']),
                'balance' => $this->money($totals['balance']),
            ],
            $this->lateOnly() ? __('No defaulters. Nobody is late with a fee.') : __('No fees due.'),
            $meta,
        );
    }

    /**
     * The cards above the list, as the web page draws them: the total (which
     * shows everything again), Fees, Late fee, Not due yet - on Defaulters
     * the bands of how late instead - then By fee head and By class. A card
     * that narrows the list drills to it (`card`); the one picked does not.
     *
     * @param  array<string, mixed>  $summary  FeeDuesReportService::summary()
     * @return array{0: list<array<string, mixed>>, 1: array<string, string>}
     */
    private function cards(array $summary, string $picked, ?int $class): array
    {
        $stats = [];
        $labels = [];

        $card = function (string $key, string $label, float|int $value) use (&$stats, &$labels, $picked) {
            $labels[$key] = $label;
            $stats[] = $this->stat($label, $value, 'money', $key !== $picked ? $this->drill($label, ['card' => $key]) : null);
        };

        // The total's card shows the whole list again.
        $total = $this->lateOnly() ? __('Late amount') : __('Total due');
        $stats[] = $this->stat($total, $this->money($summary['balance']), 'money', $picked !== '' ? $this->drill($total, ['card' => null]) : null);
        $card('fees', __('Fee due'), $this->money($summary['fees']));
        $card('fine', __('Late fee'), $this->money($summary['fine']));
        $stats[] = $this->stat(__('Students'), $summary['students'], 'number');
        $stats[] = $this->stat(__('Defaulters'), $summary['defaulters'], 'number');

        if ($this->lateOnly()) {
            foreach ($summary['aging'] as $band => $of) {
                $card((string) $band, __('Late :band days', ['band' => $band]), $this->money($of['total']));
            }
        } else {
            $card('upcoming', __('Not due yet'), $this->money($summary['upcoming']));
        }

        if ($summary['students'] > 0) {
            foreach ($summary['by_head'] as $line) {
                $card('head:'.$line['id'], __('Fee: :name', ['name' => $line['name']]), $this->money($line['total']));
            }

            if ($class === null) {
                foreach ($summary['by_class'] as $line) {
                    $card('class:'.$line['id'], __('Class: :name', ['name' => $line['name']]), $this->money($line['total']));
                }
            }
        }

        return [$stats, $labels];
    }

    private function subtitle(?string $from, ?string $to): string
    {
        $session = (string) (app(SchoolContext::class)->session()?->name ?? '');

        return match (true) {
            $from !== null && $to !== null => $session.' · '.__('Due').' '.$this->range($from, $to),
            $from !== null => $session.' · '.__('Due from :date', ['date' => $this->day($from)]),
            $to !== null => $session.' · '.__('Due up to :date', ['date' => $this->day($to)]),
            default => $session,
        };
    }
}
