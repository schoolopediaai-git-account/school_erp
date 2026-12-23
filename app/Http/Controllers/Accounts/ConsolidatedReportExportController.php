<?php

namespace App\Http\Controllers\Accounts;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Services\Accounts\AccountReportExport;
use App\Services\Accounts\ConsolidatedReportService;
use App\Support\Context\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Consolidated reports → Excel or PDF (M10-101). The screen links here with
 * the report, the dates and the ticked companies; the file is drawn from the
 * same ConsolidatedReportService::table() the screen shows. Guarded by
 * can:accounts.reports on the route; the service refuses a company the user
 * may not open.
 */
class ConsolidatedReportExportController extends Controller
{
    public function __invoke(Request $request, string $format, ConsolidatedReportService $service, AccountReportExport $export): Response
    {
        abort_unless($request->user()?->can('accounts.report.consolidated'), 403);
        abort_unless(in_array($format, ['xlsx', 'pdf'], true), 404);

        $data = $request->validate([
            'report' => ['required', Rule::in(array_keys(ConsolidatedReportService::REPORTS))],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'companies' => ['required', 'array', 'min:1', 'max:'.ConsolidatedReportService::MAX_COMPANIES],
            'companies.*' => ['integer'],
            'detailed' => ['nullable', 'boolean'],
        ]);

        try {
            $figures = $service->report($data['report'], array_values(array_map('intval', $data['companies'])), $data['from'], $data['to'], $request->user());
        } catch (DomainRefusal $e) {
            throw ValidationException::withMessages([$e->field ?? 'companies' => $e->getMessage()]);
        }

        $table = $service->table($figures);
        if (! (bool) ($data['detailed'] ?? false)) {
            $table = AccountReportExport::folded($table);
        }

        $name = 'consolidated-'.Str::slug(str_replace('&', 'and', ConsolidatedReportService::REPORTS[$data['report']]))
            .(in_array($data['report'], ConsolidatedReportService::AS_OF, true) ? '-as-of-'.$data['to'] : '-'.$data['from'].'-to-'.$data['to']);

        return $format === 'xlsx'
            ? $export->excel($data['report'], $table, $name.'.xlsx')
            : $export->pdf($data['report'], $table, app(SchoolContext::class)->school(), $name.'.pdf', count($table['columns']) > 4);
    }
}
