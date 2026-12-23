<?php

namespace App\Http\Controllers\Accounts;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Livewire\Accounts\Reports;
use App\Models\Accounts\AccountCompany;
use App\Services\Accounts\AccountReportExport;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\VoucherLineSearch;
use App\Support\Access\AccountsAbilities;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Account reports → Excel or PDF (M10-07). The screen links here with the
 * report, the range and the ledger it is showing; the file carries every line,
 * not only the page on screen. Guarded by can:accounts.reports on the route.
 */
class AccountReportExportController extends Controller
{
    public function __invoke(Request $request, string $format, AccountReportService $reports, AccountReportExport $export, VoucherLineSearch $lineSearch): Response
    {
        abort_unless($request->user()?->can('accounts.reports'), 403);
        abort_unless(in_array($format, ['xlsx', 'pdf'], true), 404);

        $data = $request->validate([
            'report' => ['required', Rule::in(array_keys(AccountReportService::REPORTS))],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'ledger' => ['nullable', 'integer'],
            'group' => ['nullable', 'integer'],
            // Alt+F1 on the screen: every group open. Without it a folding
            // report (Balance Sheet, Trial Balance...) prints its top groups.
            'detailed' => ['nullable', 'boolean'],
            // The line reports' search box: the file carries the same lines.
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        // The report's own tick; a ledger's or a group's figures are reached
        // by drilling from any report, so any report will do for those.
        abort_unless(Reports::mayOpen($data['report']) || in_array($data['report'], AccountsAbilities::DRILL_REPORTS, true), 403);

        try {
            $figures = $reports->report($data['report'], $data['from'], $data['to'], isset($data['ledger']) ? (int) $data['ledger'] : null, isset($data['group']) ? (int) $data['group'] : null);
        } catch (DomainRefusal $e) {
            throw ValidationException::withMessages([$e->field ?? 'report' => $e->getMessage()]);
        }

        $table = $reports->table($figures);
        $term = trim((string) ($data['search'] ?? ''));
        if ($term !== '' && in_array($data['report'], AccountReportService::LINE_REPORTS, true)) {
            $table = $lineSearch->tableRows($table, $term);
            // A narrowed book printed must say so: its opening and closing
            // are for every entry, its lines are not.
            $table['title'] .= ' — '.__('Filtered: ":term"', ['term' => $term]);
        }
        if (! (bool) ($data['detailed'] ?? false)) {
            $table = AccountReportExport::folded($table);
        }
        $name = AccountReportExport::baseName($data['report'], $data['from'], $data['to']);

        // Whose books (multi-company plan §5.2): the sheet names the open
        // company; the PDF prints its letterhead (pdf.accounts.report).
        if ($format === 'xlsx' && AccountCompany::query()->active()->count() > 1) {
            $table['title'] = app(AccountsContext::class)->company()->name.' — '.$table['title'];
        }

        return $format === 'xlsx'
            ? $export->excel($data['report'], $table, $name.'.xlsx')
            : $export->pdf($data['report'], $table, app(SchoolContext::class)->school(), $name.'.pdf');
    }
}
