<?php

namespace App\Http\Resources;

use App\Models\LeaveRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One application for leave, with what became of it.
 *
 * `days` is the working days it actually costs, worked out by LeaveService -
 * never the span between the dates, because a Sunday inside a leave is not
 * leave. The client shows what the service decided; it does not count days.
 *
 * @mixin LeaveRequest
 */
class LeaveRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'staff' => [
                'id' => $this->staff_id,
                'name' => $this->staff?->fullName(),
                'employee_code' => $this->staff?->employee_code,
            ],
            'type' => [
                'id' => $this->leave_type_id,
                'code' => $this->leaveType?->code,
                'name' => $this->leaveType?->name,
            ],
            'from_date' => $this->from_date?->toDateString(),
            'to_date' => $this->to_date?->toDateString(),
            'half_day' => $this->half_day,
            'days' => (float) $this->days,
            'reason' => $this->reason,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'dates_label' => $this->dateLabel(),
            'decision' => $this->decided_at ? [
                'by' => $this->decidedBy?->name,
                'at' => $this->decided_at->toIso8601String(),
                'note' => $this->decision_note,
            ] : null,
        ];
    }
}
