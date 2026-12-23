<?php

namespace App\Notifications;

use App\Models\FeeReliefRequest;
use App\Services\FeeReliefApprovalService;
use Illuminate\Notifications\Notification;

/**
 * Back to whoever asked, only them: the principal approved or refused their
 * waive off or concession (FeeReliefApprovalService).
 */
class FeeReliefDecided extends Notification
{
    public function __construct(private readonly FeeReliefRequest $request) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $approved = $this->request->status === FeeReliefRequest::APPROVED;
        $student = $this->request->student;
        $what = app(FeeReliefApprovalService::class)->what($this->request);

        return [
            'kind' => 'fees.relief.decided',
            'icon' => 'fees',
            'accent' => $approved ? 'success' : 'error',
            'title' => $approved
                ? __('Approved: :what for :student', ['what' => $what, 'student' => $student?->fullName() ?? __('a student')])
                : __('Refused: :what for :student', ['what' => $what, 'student' => $student?->fullName() ?? __('a student')]),
            'body' => $approved
                ? __('Approved by :by. Collect the payment now.', ['by' => $this->request->decider?->name ?? __('the principal')])
                : __('Refused by :by — :note', ['by' => $this->request->decider?->name ?? __('the principal'), 'note' => (string) $this->request->decision_note]),
            'url' => route('fees.relief-requests', [], false),
            'fee_relief_request_id' => $this->request->id,
        ];
    }
}
