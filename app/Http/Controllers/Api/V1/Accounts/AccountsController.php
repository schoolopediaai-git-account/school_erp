<?php

namespace App\Http\Controllers\Api\V1\Accounts;

use App\Http\Controllers\Controller;
use App\Http\Resources\Accounts\AccountReportResource;
use App\Http\Resources\Accounts\AccountSummaryResource;
use App\Http\Resources\Accounts\VendorResource;
use App\Http\Resources\Accounts\VoucherResource;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\VendorProfile;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\AccountSummaryService;
use App\Services\Accounts\DayBookService;
use App\Services\Accounts\VendorService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/**
 * Accounts, read only, for the principal's and the accountant's app (M10-08).
 * Writing a voucher is a desk job on the screens.
 *
 * Every figure is the service's the screens use: the dashboard's
 * (DayBookService through AccountSummaryService), the day book's, the account
 * reports' (AccountReportService::table()) and the vendors list's
 * (VendorService). This class only reads the query and hands it over.
 */
class AccountsController extends Controller
{
    /** The address of each report => AccountReportService's key. */
    public const REPORTS = [
        'cash-book' => 'cash',
        'bank-book' => 'bank',
        'ledger-statement' => 'ledger',
        'income-expenditure' => 'income',
        'receipts-payments' => 'receipts',
        'trial-balance' => 'trial',
        'balance-sheet' => 'balance',
        'month-wise' => 'monthly',
        'expense-by-category' => 'expense',
        'group-summary' => 'group',
        'group-vouchers' => 'group-vouchers',
        'columnar' => 'columnar',
        'outstanding-payables' => 'payables',
        'outstanding-receivables' => 'receivables',
        'cash-flow' => 'cashflow',
        'funds-flow' => 'fundsflow',
        'ratio-analysis' => 'ratios',
    ];

    public function summary(AccountSummaryService $summary, AccountsSessionWindow $window): JsonResource
    {
        // As of today, or the last day of an old session picked in the app.
        return new AccountSummaryResource($summary->summary(CarbonImmutable::parse($window->defaultDate())));
    }

    public function vouchers(Request $request, DayBookService $dayBook): AnonymousResourceCollection
    {
        /** @var array{from?: ?string, to?: ?string, type?: ?string, ledger?: ?int, status?: ?string} $filters */
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', Rule::in(Voucher::TYPES)],
            'status' => ['nullable', Rule::in([Voucher::POSTED, Voucher::PENDING, Voucher::REJECTED, Voucher::CANCELLED])],
            'ledger' => ['nullable', 'integer'],
        ]);

        // No dates sent: the day the Day Book opens on in the user's session.
        $filters['from'] ??= app(AccountsSessionWindow::class)->defaultDate();
        $filters['to'] ??= $filters['from'];

        $vouchers = $dayBook->vouchers($filters)
            ->with('party:id,name')
            ->paginate(min((int) $request->query('per_page', 50), 100))
            ->withQueryString();

        return VoucherResource::collection($vouchers);
    }

    public function voucher(Voucher $voucher): JsonResource
    {
        return new VoucherResource($voucher->load([
            'lines.ledger:id,name', 'party:id,name', 'creator:id,name', 'approver:id,name', 'reversal:id,number,reversal_of_id',
        ]));
    }

    public function report(Request $request, string $report, AccountReportService $reports): JsonResponse
    {
        abort_unless(isset(self::REPORTS[$report]), 404);
        $key = self::REPORTS[$report];

        $request->validate([
            'from' => ['nullable', 'string', 'max:10'],
            'to' => ['nullable', 'string', 'max:10'],
            'ledger' => ['nullable', 'integer'],
            'group' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        // The range the report screen opens with: the user's academic session
        // so far (all of it for an old session). Any dates may still be sent.
        [$defaultFrom, $defaultTo] = app(AccountsSessionWindow::class)->defaultRange();
        $from = (string) $request->query('from', $defaultFrom);
        $to = (string) $request->query('to', $defaultTo);
        $ledger = $request->filled('ledger') ? (int) $request->query('ledger') : null;
        $group = $request->filled('group') ? (int) $request->query('group') : null;

        $table = $reports->table($reports->report($key, $from, $to, $ledger, $group));
        $meta = [];

        // A book runs to thousands of lines: page the lines between the
        // opening balance and the totals, as the screen does.
        if (in_array($key, AccountReportService::LINE_REPORTS, true)) {
            $page = max(1, (int) $request->query('page', 1));
            $perPage = min((int) $request->query('per_page', 100), 100);
            $body = array_slice($table['rows'], 1, -2);
            $lines = new LengthAwarePaginator(array_slice($body, ($page - 1) * $perPage, $perPage), count($body), $perPage, $page);
            $table['rows'] = array_merge([$table['rows'][0]], $lines->items(), array_slice($table['rows'], -2));
            $meta = ['meta' => ['current_page' => $page, 'last_page' => $lines->lastPage(), 'per_page' => $perPage, 'total' => $lines->total()]];
        }

        return (new AccountReportResource([
            'report' => $report, 'from' => $from, 'to' => $to, 'ledger_id' => $ledger, 'group_id' => $group, 'table' => $table,
        ]))->additional($meta)->response();
    }

    public function vendors(Request $request, VendorService $service): AnonymousResourceCollection
    {
        $search = trim((string) $request->query('q', ''));

        $vendors = $service->vendors()
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')
            ->paginate(min((int) $request->query('per_page', 50), 100))
            ->withQueryString();

        $ids = array_map('intval', $vendors->getCollection()->modelKeys());
        $summaries = $service->summaries($ids);
        $profiles = VendorProfile::query()->whereIn('ledger_id', $ids)->get()->keyBy('ledger_id');

        $vendors->setCollection($vendors->getCollection()->map(fn (Ledger $vendor) => [
            'vendor' => $vendor, 'summary' => $summaries[$vendor->id], 'profile' => $profiles->get($vendor->id),
        ]));

        return VendorResource::collection($vendors);
    }
}
