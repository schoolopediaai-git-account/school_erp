<?php

namespace App\Livewire\Reports;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Services\FeeDuesNoticeService;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports -> Fee defaulters report (owner, 2026-12-03): Fee dues report over
 * the instalments past their due date only, with its own permission. Fees
 * still to come are never here. Ticked dues can be sent to the parents as a
 * notice (FeeDuesNoticeService), with a permission of its own.
 */
class FeeDefaultersReport extends FeeDuesReport
{
    public const NOTIFY = 'fees.defaulters.notify';

    public bool $noticeOpen = false;

    public string $noticeTitle = '';

    public string $noticeMessage = '';

    public string $noticeUntil = '';

    protected function pageAbility(): string
    {
        return 'reports.fees.defaulters';
    }

    protected function lateOnly(): bool
    {
        return true;
    }

    protected function routeName(): string
    {
        return 'reports.fees.defaulters';
    }

    #[Can('reports.fees.defaulters')]
    public function export(): StreamedResponse
    {
        return parent::export();
    }

    public function updated(string $property): void
    {
        // Writing the notice changes nothing on the list; the base keeps the ticks.
        if (str_starts_with($property, 'notice')) {
            return;
        }

        parent::updated($property);
    }

    #[Can(self::NOTIFY)]
    public function openNotice(): void
    {
        $students = app(FeeDuesNoticeService::class)->drafts($this->pickedIds())->count();

        if ($students === 0) {
            $this->toastError(__('Select at least one due first.'));

            return;
        }

        if ($students > FeeDuesNoticeService::MAX_STUDENTS) {
            $this->toastError(__('You selected :count students. Send to at most :max at a time.', ['count' => $students, 'max' => FeeDuesNoticeService::MAX_STUDENTS]));

            return;
        }

        $this->noticeTitle = $this->noticeTitle ?: __('Fee reminder');
        $this->noticeMessage = $this->noticeMessage ?: __('Dear Parent, the fees below are past their due date. Please pay them soon. If you have already paid, please ignore this notice.');
        $this->noticeUntil = $this->noticeUntil ?: today()->addDays(15)->toDateString();
        $this->resetErrorBag();
        $this->noticeOpen = true;
    }

    /** Closed without sending: the ticks stay. */
    public function closeNotice(): void
    {
        $this->noticeOpen = false;
    }

    #[Can(self::NOTIFY)]
    public function sendNotice(FeeDuesNoticeService $service): void
    {
        // A second press finds it already sent.
        if (! $this->noticeOpen) {
            return;
        }

        $this->validate([
            'noticeTitle' => ['required', 'string', 'max:160'],
            'noticeMessage' => ['nullable', 'string', 'max:2000'],
            'noticeUntil' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ], [
            'noticeTitle.required' => __('Write a title.'),
            'noticeUntil.after_or_equal' => __('Choose today or a later date.'),
        ]);

        try {
            $sent = $service->send($this->pickedIds(), $this->noticeTitle, $this->noticeMessage, $this->noticeUntil ?: null, auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->reset(['picked', 'noticeOpen', 'noticeTitle', 'noticeMessage', 'noticeUntil']);
        $this->toast(trans_choice('{1}Notice sent for 1 student.|[2,*]Notice sent for :count students.', $sent, ['count' => $sent]));
    }

    protected function extra(): array
    {
        $can = Gate::allows(self::NOTIFY);

        return [
            'canNotify' => $can,
            'drafts' => $can && $this->noticeOpen ? app(FeeDuesNoticeService::class)->drafts($this->pickedIds()) : null,
        ];
    }
}
