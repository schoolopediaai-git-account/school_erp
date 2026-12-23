<?php

namespace App\Livewire\Accounts\Concerns;

use App\Services\Accounts\VendorService;

/**
 * One short line under each figure tile of an Accounts report (owner,
 * 2026-12-13): what the figure counts, in a Tally accountant's words.
 *
 * The report services build the tiles and name them; the note is looked up
 * by that same label here, so the services (shared with the print and Excel
 * views) stay untouched. A label with no note shows none.
 */
trait ExplainsReportTiles
{
    public function tileNote(string $label): ?string
    {
        return $this->tileNotes()[$label] ?? null;
    }

    /** @return array<string, string> tile label => note */
    private function tileNotes(): array
    {
        $notes = [
            __('Opening') => __('Balance brought forward at the start of these dates.'),
            __('Debit (in)') => __('Total Dr posted in these dates.'),
            __('Credit (out)') => __('Total Cr posted in these dates.'),
            __('Debit') => __('Total Dr posted in these dates.'),
            __('Credit') => __('Total Cr posted in these dates.'),
            __('Closing') => __('Balance at the end of these dates.'),
            __('Opening cash + bank') => __('Cash-in-Hand and Bank balance at the start.'),
            __('Closing cash + bank') => __('Cash-in-Hand and Bank balance at the end.'),
            __('Receipts') => __('Money received into cash and bank in these dates.'),
            __('Payments') => __('Money paid out of cash and bank in these dates.'),
            __('Inflow') => __('Money that came into cash and bank.'),
            __('Outflow') => __('Money that went out of cash and bank.'),
            __('Check') => __('Whether the figures of this report agree.'),
            __('Income') => __('Income ledgers for these dates.'),
            __('Expenditure') => __('Expense ledgers for these dates.'),
            __('Total expenditure') => __('All expense ledgers for these dates.'),
            __('Largest category') => __('The expense group with the biggest share.'),
            __('Surplus / deficit') => __('Income less expenditure for these dates.'),
            __('Surplus') => __('Income more than expenditure for these dates.'),
            __('Deficit') => __('Expenditure more than income for these dates.'),
            __('Gross surplus') => __('Direct income less direct expenditure.'),
            __('Gross deficit') => __('Direct expenditure more than direct income.'),
            __('Liabilities and funds') => __('Liabilities, capital and funds on the closing date.'),
            __('Assets') => __('Assets on the closing date.'),
            __('Surplus / deficit to date') => __('Income & Expenditure A/c balance till the closing date.'),
            __('Debit total') => __('Sum of every Dr balance.'),
            __('Credit total') => __('Sum of every Cr balance.'),
            __('Net for the period') => __('How much this balance moved across these dates.'),
            __('Closing balance') => __('Balance on the last date shown.'),
            __('Shown as') => __('Which side is shown as a plus figure.'),
            __('Total payable') => __('Pending vendor bills less advances, on this date.'),
            __('Total receivable') => __('Pending amounts due to us less advances, on this date.'),
            __('Over 90 days') => __('Pending on bills older than 90 days.'),
            __('Advances and on account') => __('Advances and on-account amounts not set against a bill.'),
            __('Sources of funds') => __('Where the money came from in these dates.'),
            __('Application of funds') => __('Where the money was used in these dates.'),
            __('Salary to fee income') => __('Salary expense as a share of fee income.'),
            __('Current ratio') => __('Current assets divided by current liabilities.'),
            __('Months of expenses in cash and bank') => __('How many months of expenses cash and bank can pay.'),
            __('Surplus to income') => __('Surplus as a share of total income.'),
            __('Companies') => __('Companies added together in this report.'),
        ];

        // The ageing buckets: "0-30 days", "31-60 days", "61-90 days".
        foreach (array_keys(VendorService::BUCKETS) as $bucket) {
            if ($bucket !== '90+') {
                $notes[__(':range days', ['range' => $bucket])] = __('Pending on bills this many days old.');
            }
        }

        return $notes;
    }
}
