<?php

namespace App\Http\Resources\Accounts;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One account report in AccountReportService::table()'s shape - the shape the
 * screen, the Excel sheet and the PDF are all drawn from (M10-08): title,
 * period, summary tiles, columns and rows. Money cells are two-decimal
 * strings; a row naming a ledger carries `ledger_id` for a drill-down.
 */
class AccountReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $r */
        $r = $this->resource;

        return [
            'report' => $r['report'],
            'from' => $r['from'],
            'to' => $r['to'],
            'ledger_id' => $r['ledger_id'],
            'group_id' => $r['group_id'] ?? null,
            'title' => $r['table']['title'],
            'period' => $r['table']['period'],
            'summary' => $r['table']['summary'],
            'columns' => $r['table']['columns'],
            'rows' => $r['table']['rows'],
            // A two-sided Tally report (Balance Sheet, Income & Expenditure,
            // Funds Flow): the same rows as left and right sides.
            'sides' => $r['table']['tform'] ?? null,
        ];
    }
}
