<?php

namespace App\Notifications;

use App\Models\FeeReliefRequest;
use App\Services\FeeReliefApprovalService;
use App\Support\Fees\Money;
use Illuminate\Notifications\Notification;

/**
 * To super admin and whoever holds fees.relief.approve (the principal by
 * default, the director): a waive off or concession above the counter limit
 * is waiting for them (FeeReliefApprovalService::approvers).
 */
class FeeReliefRequested extends Notification
{
    public function __construct(private readonly FeeReliefRequest $request) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $student = $this->request->student;

        return [
            'kind' => 'fees.relief.requested',
            'icon' => 'fees',
            'accent' => 'amber',
            'title' => __(':amount off waiting for your approval', ['amount' => Money::rupees($this->request->total())]),
            'body' => __(':student (:no) · :what · asked by :by', [
                'student' => $student?->fullName() ?? __('A student'),
                'no' => $student?->admission_no ?? '-',
                'what' => app(FeeReliefApprovalService::class)->what($this->request),
                'by' => $this->request->requester?->name ?? __('Somebody'),
            ]),
            'url' => route('fees.relief-requests', ['status' => FeeReliefRequest::PENDING], false),
            'fee_relief_request_id' => $this->request->id,
        ];
    }
}
