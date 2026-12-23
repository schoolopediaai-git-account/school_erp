<?php

namespace App\Http\Resources;

use App\Models\ChildLeaveRequest;
use App\Services\ChildLeaveService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One leave note for a child, as the parent's and the teacher's apps show it.
 *
 * `attachment`, `decided_by`, `decided_at` and `decision_note` are null rather
 * than absent. `attachment.url` is a short-lived signed address (thirty
 * minutes) the phone opens in its browser.
 *
 * `can_cancel` / `can_decide` are the server's answer (ChildLeaveService),
 * so a client never works out for itself who may do what.
 *
 * @mixin ChildLeaveRequest
 */
class ChildLeaveResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $service = app(ChildLeaveService::class);
        $user = $request->user();

        return [
            'id' => $this->id,
            'student' => [
                'id' => (int) $this->student_id,
                'name' => $this->student?->fullName(),
                'admission_no' => $this->student?->admission_no,
                // The RTE badge beside the name - ticked RTE, or RTE as the fee concession (Student::isRte).
                'is_rte' => (bool) $this->student?->isRte(),
            ],
            'class' => [
                'id' => (int) $this->school_class_id,
                'code' => $this->schoolClass?->code,
                'name' => $this->schoolClass?->name,
            ],
            'section' => $this->section_id ? [
                'id' => (int) $this->section_id,
                'name' => $this->section?->name,
            ] : null,
            'class_label' => $this->classLabel(),
            'from_date' => $this->from_date->toDateString(),
            'to_date' => $this->to_date->toDateString(),
            'days' => (int) $this->days,
            'reason' => $this->reason,
            'attachment' => $this->hasAttachment() ? [
                'name' => $this->attachment_name,
                'mime' => $this->attachment_mime,
                'bytes' => (int) $this->attachment_bytes,
                'label' => $this->attachmentLabel(),
                'url' => $service->attachmentUrl($this->resource),
            ] : null,
            'status' => $this->status,
            'status_label' => ChildLeaveRequest::statusLabel($this->status),
            'asked_by' => $this->askedBy?->name,
            'asked_at' => $this->created_at?->toIso8601String(),
            'decided_by' => $this->status === ChildLeaveRequest::CANCELLED ? null : $this->decidedBy?->name,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decision_note' => $this->decision_note,
            'can_cancel' => $service->mayCancel($user, $this->resource),
            'can_decide' => $this->isPending() && $service->mayDecide($user, $this->resource),
        ];
    }
}
