<?php

namespace App\Support\Api\Reports;

/**
 * Fee defaulter report: Reports -> Fee defaulters on the web
 * (Livewire\Reports\FeeDefaultersReport) - the Fee dues lines past the
 * school's defaulter rule only. Sending a notice stays on the web.
 */
final class FeesDefaultersReport extends FeesDuesReport
{
    public function key(): string
    {
        return 'fees-defaulters';
    }

    public function title(): string
    {
        return __('Fee defaulter report');
    }

    protected function lateOnly(): bool
    {
        return true;
    }
}
