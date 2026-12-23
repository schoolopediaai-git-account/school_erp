<?php

namespace App\Support\Api\Reports;

use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\DayBookService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Accounts dashboard: Accounts -> Dashboard on the web (Livewire\Accounts\Dashboard),
 * from the same DayBookService::summary() on the same day - today, or the
 * last day of an older session picked in the session switch.
 *
 * Summary: each Cash-in-Hand and Bank ledger's closing balance (Dr/Cr in the
 * label, as Tally writes it), the month's income and expenses, and how many
 * vouchers wait for approval. Rows: the latest vouchers, as on the page.
 */
final class AccountsDashboardReport extends ReportBuilder
{
    public function key(): string
    {
        return 'accounts-dashboard';
    }

    public function title(): string
    {
        return __('Accounts dashboard');
    }

    public function group(): string
    {
        return __('Accounts');
    }

    public function build(Request $request): array
    {
        $day = CarbonImmutable::parse(app(AccountsSessionWindow::class)->defaultDate());
        $summary = app(DayBookService::class)->summary($day);

        $stats = [];
        foreach ($summary['money'] as $row) {
            /** @var Ledger $ledger */
            $ledger = $row['ledger'];
            $balance = (string) $row['balance'];
            $side = bccomp($balance, '0', 2) < 0 ? __('Cr') : __('Dr');
            $stats[] = $this->stat($ledger->name.' ('.$side.')', $this->money(ltrim($balance, '-')));
        }

        $stats[] = $this->stat(__('Income this month'), $this->money($summary['income']));
        $stats[] = $this->stat(__('Expenses this month'), $this->money($summary['expense']));
        $stats[] = $this->stat(__('Pending approval'), (int) $summary['pending'], 'number');

        $rows = collect($summary['recent'])->map(fn (Voucher $voucher) => [
            'number' => (string) $voucher->number,
            'date' => $voucher->voucher_date->toDateString(),
            'type' => Voucher::label((string) $voucher->type),
            'narration' => $voucher->narration !== null && $voucher->narration !== '' ? Str::limit((string) $voucher->narration, 120) : null,
            'amount' => $this->money($voucher->total_amount),
            'status' => match ($voucher->status) {
                Voucher::POSTED => $this->status(__('Posted'), 'good'),
                Voucher::PENDING => $this->status(__('Waiting for approval'), 'warn'),
                Voucher::REJECTED => $this->status(__('Rejected'), 'bad'),
                Voucher::CANCELLED => $this->status(__('Cancelled'), 'bad'),
                default => $this->status((string) $voucher->status, 'neutral'),
            },
        ])->values()->all();

        return $this->respond(
            __('Closing balance on :date', ['date' => $this->day($day->toDateString())]).' · '.$summary['month'],
            [],
            $stats,
            [
                $this->column('number', __('Vch No.'), 'text', true),
                $this->column('date', __('Date'), 'date'),
                $this->column('type', __('Vch Type')),
                $this->column('narration', __('Narration')),
                $this->column('amount', __('Amount'), 'money'),
                $this->column('status', __('Status'), 'status'),
            ],
            $rows,
            null,
            __('No vouchers yet.'),
            $this->onePage(count($rows)),
        );
    }
}
