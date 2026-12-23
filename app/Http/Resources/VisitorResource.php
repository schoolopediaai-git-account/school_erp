<?php

namespace App\Http\Resources;

use App\Models\Lookup;
use App\Models\Visitor;
use App\Services\VisitorService;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One visit, as the gate app shows it (docs/api.md, Visitor book).
 *
 * Lists come as {id, code, label}; `visitor_type.is_parent` is the server's
 * answer to "does this type bring a child". Times are ISO-8601 on the
 * school's clock (+05:30). `minutes_inside` counts to now while the visitor
 * is still inside. `photo_url` is the bearer-authenticated photo endpoint.
 *
 * The child is in the class and section of the current session.
 *
 * @mixin Visitor
 */
class VisitorResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $service = app(VisitorService::class);
        $student = $this->student;
        $enrollment = $student?->currentEnrollment;

        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'mobile' => $this->mobile,
            'people_count' => (int) $this->people_count,
            'visitor_type' => $this->visitorType ? [
                ...self::lookup($this->visitorType),
                'is_parent' => $service->isParentType($this->visitorType->code),
            ] : null,
            'purpose' => $this->purpose ? self::lookup($this->purpose) : null,
            'meet_staff' => $this->meetStaff ? [
                'id' => (int) $this->meetStaff->id,
                'name' => $this->meetStaff->fullName(),
                'photo_url' => StaffPhotoUrl::for($this->meetStaff, $request->user()),
            ] : null,
            'student' => $student ? [
                'id' => (int) $student->id,
                'name' => $student->fullName(),
                'roll_no' => $enrollment?->roll_no !== null && $enrollment->roll_no !== '' ? (string) $enrollment->roll_no : null,
                'class' => $enrollment?->schoolClass?->name,
                'section' => $enrollment?->section?->name,
                'is_rte' => $student->isRte(),
            ] : null,
            'note' => $this->note,
            'academic_session' => $this->academicSession ? ['id' => (int) $this->academicSession->id, 'name' => $this->academicSession->name] : null,
            'visited_on' => $this->visited_on->toDateString(),
            'in_at' => $this->in_at->copy()->timezone(VisitorService::TZ)->toIso8601String(),
            'out_at' => $this->out_at?->copy()->timezone(VisitorService::TZ)->toIso8601String(),
            'inside' => $this->isInside(),
            'minutes_inside' => $this->minutesInside(),
            'photo_url' => $this->hasPhoto()
                ? route('api.frontdesk.visitors.photo', ['visitor' => $this->id, 'v' => $this->updated_at?->timestamp])
                : null,
            'created_by' => $this->createdBy ? ['id' => (int) $this->createdBy->id, 'name' => $this->createdBy->name] : null,
        ];
    }

    /** @return array{id: int, code: string, label: string} */
    private static function lookup(Lookup $row): array
    {
        return ['id' => (int) $row->id, 'code' => (string) $row->code, 'label' => (string) $row->name];
    }
}
