<?php

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountReportExport;
use App\Services\Accounts\DayBookService;
use App\Support\Content\Words;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Day Book → Excel or Print (owner, 2026-12-06). The screen links here with
 * its own filters; the file carries every voucher they leave, not only the
 * page on screen. Drawn through AccountReportExport, so it looks like every
 * other account report. Guarded by can:accounts.view on the route, as the
 * Day Book itself.
 */
class DayBookExportController extends Controller
{
    #[Words]
    private const STATUS_LABELS = [
        Voucher::POSTED => 'Posted',
        Voucher::PENDING => 'Waiting for approval',
        Voucher::REJECTED => 'Rejected',
        Voucher::CANCELLED => 'Cancelled',
    ];

    public function __invoke(Request $request, string $format, DayBookService $book, AccountReportExport $export): Response
    {
        abort_unless(in_array($format, ['xlsx', 'pdf'], true), 404);

        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'type' => ['nullable', Rule::in(Voucher::TYPES)],
            'ledger' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(array_keys(self::STATUS_LABELS))],
            'by' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $vouchers = $book->vouchers($data)
            ->with(['lines' => fn ($q) => $q->orderBy('id'), 'lines.ledger:id,name'])
            ->get();

        $rows = [];
        $posted = '0';
        foreach ($vouchers as $voucher) {
            $particulars = $voucher->lines->map(fn ($line) => $line->ledger?->name)->filter()->unique()->implode(', ');

            $rows[] = [
                'kind' => 'row',
                'cells' => [
                    $voucher->voucher_date->format('d/m/Y'),
                    $voucher->number.($voucher->reversal_of_id ? ' ('.__('Reversal').')' : ''),
                    Voucher::label($voucher->type),
                    $particulars !== '' ? $particulars : null,
                    $voucher->narration,
                    (string) $voucher->total_amount,
                    __(self::STATUS_LABELS[$voucher->status] ?? (string) $voucher->status),
                    $voucher->creator?->name,
                ],
                'ledger_id' => null,
                'status' => $voucher->status,
                'depth' => 0,
            ];

            // The same figure as the screen's "Posted": posted vouchers, not reversals.
            if ($voucher->status === Voucher::POSTED && $voucher->reversal_of_id === null) {
                $posted = bcadd($posted, (string) $voucher->total_amount, 2);
            }
        }

        $rows[] = [
            'kind' => 'total',
            'cells' => [__('Total posted'), null, null, null, null, $posted, null, null],
            'ledger_id' => null,
            'status' => null,
            'depth' => 0,
        ];

        $col = fn (string $label, bool $money = false) => ['label' => $label, 'align' => $money ? 'right' : 'left', 'money' => $money];

        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        $term = trim((string) ($data['search'] ?? ''));

        $table = [
            'title' => __('Day Book').($term !== '' ? ' — '.__('Filtered: ":term"', ['term' => $term]) : ''),
            'period' => $from->format('d/m/Y').' – '.$to->format('d/m/Y'),
            'columns' => [
                $col(__('Date')), $col(__('Vch No.')), $col(__('Vch Type')), $col(__('Particulars')),
                $col(__('Narration')), $col(__('Amount'), true), $col(__('Status')), $col(__('Entered by')),
            ],
            'rows' => $rows,
            'summary' => [],
        ];

        $name = 'day-book-'.$data['from'].'-to-'.$data['to'];

        // Whose books (multi-company plan §5.2), as the other account reports.
        if ($format === 'xlsx' && AccountCompany::query()->active()->count() > 1) {
            $table['title'] = app(AccountsContext::class)->company()->name.' — '.$table['title'];
        }

        return $format === 'xlsx'
            ? $export->excel('daybook', $table, $name.'.xlsx', __('Day Book'))
            : $export->pdf('daybook', $table, app(SchoolContext::class)->school(), $name.'.pdf', true);
    }
}
