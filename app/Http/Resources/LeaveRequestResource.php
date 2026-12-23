<?php

namespace App\Http\Resources;

use App\Models\LeaveRequest;
use App\Services\LeaveService;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One application for leave, with what became of it.
 *
 * `days` is the working days it actually costs, worked out by LeaveService -
 * never the span between the dates, because a Sunday inside a leave is not
 * leave. The client shows what the service decided; it does not count days.
 *
 * `can_cancel` is LeaveService's answer for the person asking (their own, or
 * anybody's with `leave.manage`, while not refused or taken back), so a
 * client never works it out from `status`.
 *
 * `can_decide` is LeaveService::mayDecide(): still waiting, and the person
 * asking holds `leave.approve` - whether to show Approve / Refuse.
 *
 * `attachment` is null without a file, and has the same shape as a child's
 * leave note's (ChildLeaveResource). `url` is a thirty-minute signed address,
 * given only to the applicant and to those who manage or approve leave;
 * anybody else gets the file's name and size with `url: null`.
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
                'photo_url' => StaffPhotoUrl::for($this->staff, $request->user()),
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
            'attachment' => $this->hasAttachment() ? [
                'name' => $this->attachment_name,
                'mime' => $this->attachment_mime,
                'bytes' => (int) $this->attachment_bytes,
                'label' => $this->attachmentLabel(),
                'url' => app(LeaveService::class)->attachmentUrl($this->resource, $request->user()),
            ] : null,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'dates_label' => $this->dateLabel(),
            'can_cancel' => app(LeaveService::class)->mayCancel($request->user(), $this->resource),
            'can_decide' => app(LeaveService::class)->mayDecide($request->user(), $this->resource),
            'decision' => $this->decided_at ? [
                'by' => $this->decidedBy?->name,
                'at' => $this->decided_at->toIso8601String(),
                'note' => $this->decision_note,
            ] : null,
        ];
    }
}
