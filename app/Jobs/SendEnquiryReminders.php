<?php

namespace App\Jobs;

use App\Services\EnquiryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * The morning follow up reminder (M23-26), on the default queue. Safe to run
 * again: EnquiryService::remindAssigned() sends each person one a day.
 */
class SendEnquiryReminders implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function handle(EnquiryService $enquiries): void
    {
        $sent = $enquiries->remindAssigned();

        Log::info('Enquiry follow up reminders sent', ['sent' => $sent]);
    }
}
