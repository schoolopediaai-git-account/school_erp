<?php

namespace App\Livewire\Concerns;

use App\Models\AdmissionApplication;
use App\Support\Progress\BackgroundProgress;

/**
 * The busy cover while the AI reads a scanned paper form on the queue
 * (Admissions -> Scan paper forms, and the application being reviewed):
 * the pages kept (done in the request), waiting for the reader (QUEUED),
 * the reader at work (READING). Reading has no count, so the bar moves
 * without a number. A retry message ("trying again…") shows as the note.
 *
 * Shared by ScanUpload and ApplicationReview (owner, 2026-11-13).
 */
trait ShowsScanReading
{
    /**
     * @param  iterable<AdmissionApplication>  $applications
     * @return array{steps: list<string>, step: int, count: ?string, note: ?string, percent: ?int, finished: bool}|null
     */
    protected function scanReadingProgress(iterable $applications): ?array
    {
        $reading = [];

        foreach ($applications as $application) {
            if (in_array($application->scan_status, [AdmissionApplication::SCAN_QUEUED, AdmissionApplication::SCAN_READING], true)
                && ! BackgroundProgress::isStale($application)) {
                $reading[] = $application;
            }
        }

        if ($reading === []) {
            return null;
        }

        $now = null;
        foreach ($reading as $application) {
            if ($application->scan_status === AdmissionApplication::SCAN_READING) {
                $now = $application;
                break;
            }
        }
        $now ??= $reading[0];

        $error = trim((string) $now->scan_error);

        return BackgroundProgress::at(
            [__('Saving the pages'), __('Starting to read the form'), __('Reading the form')],
            $now->scan_status === AdmissionApplication::SCAN_READING ? 3 : 2,
            note: $error !== '' ? $error : (string) $now->application_no,
            count: count($reading) > 1
                ? trans_choice('{1}1 form is being read|[2,*]:count forms are being read', count($reading), ['count' => count($reading)])
                : null,
            counted: false,
        );
    }
}
