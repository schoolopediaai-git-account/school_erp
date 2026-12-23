<?php

namespace App\Http\Resources\Library;

use App\Models\Library\LibraryIssue;
use App\Services\Library\LibraryOverdueService;
use App\Services\Library\LibraryReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A book out with a borrower (L-18). Dates are Y-m-d; issued_on is the IST
 * day it went out. days_late is 0 until the due date has passed.
 *
 * due_in_days counts down to the due date (0 = due today) and is null once
 * the book is late; due_soon is within LibraryOverdueService::DUE_SOON_DAYS.
 * due_label words whichever applies - "3 days late", "Due tomorrow" - and is
 * null for a book with time to spare, so the app writes none of it.
 *
 * @mixin LibraryIssue
 */
class LibraryLoanResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $daysLate = $this->daysLate();
        $today = today()->startOfDay();
        $dueIn = $daysLate > 0 || $this->due_on->lt($today) ? null : (int) $today->diffInDays($this->due_on);
        $dueSoon = $dueIn !== null && $dueIn <= LibraryOverdueService::DUE_SOON_DAYS;

        return [
            'id' => $this->id,
            'title' => (string) $this->copy?->book?->title,
            'author' => $this->copy?->book?->author,
            'book_no' => (string) $this->copy?->accession_no,
            'library' => ['id' => $this->library_id, 'name' => (string) $this->library?->name],
            'issued_on' => $this->issued_at->copy()->timezone(LibraryReportService::TZ)->toDateString(),
            'due_on' => $this->due_on->toDateString(),
            'days_late' => $daysLate,
            'is_late' => $daysLate > 0,
            'due_in_days' => $dueIn,
            'due_soon' => $dueSoon,
            'due_label' => match (true) {
                $daysLate === 1 => __('1 day late'),
                $daysLate > 1 => __(':n days late', ['n' => $daysLate]),
                ! $dueSoon => null,
                $dueIn === 0 => __('Due today'),
                $dueIn === 1 => __('Due tomorrow'),
                default => __('Due in :n days', ['n' => $dueIn]),
            },
            'renew_count' => $this->renew_count,
        ];
    }
}
