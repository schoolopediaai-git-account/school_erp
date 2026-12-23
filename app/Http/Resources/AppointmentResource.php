<?php

namespace App\Http\Resources;

use App\Models\Appointment;
use App\Models\AppointmentUpdate;
use App\Models\Lookup;
use App\Services\AppointmentService;
use App\Support\Access\Abilities;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One parent appointment, as the parent's app and the staff app show it.
 *
 * Lists (meet_with, slot, decline_reason) come as {id, code, name}. Dates are
 * Y-m-d, times "HH:MM" (24 hours); `time_label` and `status_label` are the
 * server's words. `day` is the day it is for: the confirmed day once there is
 * one, else the day asked.
 *
 * `can_cancel` (the parent), `can_act` (the desk: confirm, move, decline,
 * mark done) and `can_remove` (the desk's Remove, its own tick) are the server's answer, so a client never works out for itself
 * who may do what. `history` is sent to the desk only.
 *
 * @mixin Appointment
 */
class AppointmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $service = app(AppointmentService::class);
        $user = $request->user();
        $desk = $service->isDesk($user);
        $enrollment = $this->student?->currentEnrollment;

        return [
            'id' => (int) $this->id,
            'student' => [
                'id' => (int) $this->student_id,
                'name' => $this->student?->fullName(),
                'first_name' => $this->student?->first_name,
                'admission_no' => $this->student?->admission_no,
            ],
            'class_label' => $enrollment?->classLabel(),
            'parent' => $this->guardian ? [
                'id' => (int) $this->guardian->id,
                'name' => $this->guardian->name,
                'mobile' => $this->guardian->mobile,
            ] : null,
            'asked_by' => $this->requester?->name,
            'meet_with' => self::lookup($this->meetWith),
            'slot' => self::lookup($this->slot),
            'asked_on' => $this->asked_on->toDateString(),
            'reason' => $this->reason,
            'status' => $this->status,
            'status_label' => Appointment::statusLabel($this->status),
            'day' => $this->day()->toDateString(),
            'confirmed_on' => $this->confirmed_on?->toDateString(),
            'confirmed_time' => $this->confirmedHm(),
            'time_label' => $this->timeLabel(),
            'meet_staff' => $this->meetStaff ? [
                'id' => (int) $this->meetStaff->id,
                'name' => $this->meetStaff->fullName(),
                'photo_url' => StaffPhotoUrl::for($this->meetStaff, $request->user()),
            ] : null,
            'note_to_parent' => $this->note_to_parent,
            'decline_reason' => self::lookup($this->declineReason),
            'decline_note' => $this->decline_note,
            'source' => $this->source,
            'in_visitor_book' => $this->visitor_id !== null,
            'decided_by' => $this->decider?->name,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'can_cancel' => $service->mayCancel($user, $this->resource),
            'can_act' => $desk && $this->isOpen() && Abilities::allows($user, AppointmentService::EDIT),
            'can_remove' => $service->mayRemove($user),
            'history' => $this->when($desk, fn () => $this->updates->map(fn (AppointmentUpdate $u) => [
                'status_from' => $u->status_from,
                'status_to' => $u->status_to,
                'status_label' => Appointment::statusLabel($u->status_to),
                'note' => $u->note,
                'by' => $u->user_name,
                'at' => $u->created_at?->toIso8601String(),
            ])->values()->all()),
        ];
    }

    /** @return array{id: int, code: string, name: string}|null */
    private static function lookup(?Lookup $lookup): ?array
    {
        return $lookup ? ['id' => (int) $lookup->id, 'code' => (string) $lookup->code, 'name' => (string) $lookup->name] : null;
    }
}
