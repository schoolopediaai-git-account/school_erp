<?php

namespace App\Http\Resources;

use App\Models\Enrollment;
use App\Models\Student;
use App\Support\Privacy\Mask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A student, domain-shaped: what a student *is*, not what one screen needed
 * (PROJECT_PLAN.md 7.4). The same body serves a list row, a record page and a
 * parent app, so no endpoint has to invent its own.
 *
 * **Aadhaar is masked and nothing here is a payroll or bank figure.** The
 * quick-view panel on the screens obeys the same rule through the same helper
 * (Support\Privacy\Mask, DPDP 8.9); an API that quietly returned the full
 * number would have made that rule decorative.
 *
 * @mixin Student
 */
class StudentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $enrolment = $this->whenLoaded('currentEnrollment', fn () => $this->currentEnrollment);

        return [
            'id' => $this->id,
            'admission_no' => $this->admission_no,
            'name' => [
                'first' => $this->first_name,
                'middle' => $this->middle_name,
                'last' => $this->last_name,
                'full' => $this->fullName(),
            ],
            'dob' => $this->dob?->toDateString(),
            // HasLookups hands back the code, never the id (ADR-017).
            'gender' => $this->gender,
            'blood_group' => $this->blood_group,
            'category' => $this->category_code,
            // The board this student studies under, one the school offers.
            'board' => $this->board_code,
            // The school's own value, and the built-in one it behaves like.
            'status' => $this->status,
            'status_code' => $this->status_code,
            'admission' => [
                'date' => $this->admission_date?->toDateString(),
                'type' => $this->admission_type,
                'type_code' => $this->admission_type_code,
            ],
            'enrolment' => $enrolment instanceof Enrollment ? [
                'class' => $enrolment->schoolClass?->code,
                'class_name' => $enrolment->schoolClass?->name,
                'section' => $enrolment->section?->name,
                'roll_no' => $enrolment->roll_no,
                'status' => $enrolment->status,
            ] : null,
            'emergency' => [
                'name' => $this->emergency_name,
                'mobile' => $this->emergency_mobile,
                'relationship' => $this->emergency_relationship,
            ],
            // Last four digits only, as UIDAI's own masked Aadhaar shows.
            'aadhaar_masked' => Mask::aadhaar($this->aadhaar),
            'flags' => [
                'rte' => (bool) $this->is_rte,
                'cwsn' => (bool) $this->is_cwsn,
                'needs_transport' => (bool) $this->needs_transport,
            ],
            // The Parent ID brothers and sisters share (SPH-PAR-00001).
            'parent_id' => $this->whenLoaded('family', fn () => $this->family?->code),
            // Brothers and sisters on the register - on the single record only.
            'siblings' => $this->whenLoaded('familyMembers', fn () => $this->siblings()->map(fn ($sibling) => [
                'id' => $sibling->id,
                'admission_no' => $sibling->admission_no,
                'name' => $sibling->fullName(),
                'class' => $sibling->currentEnrollment?->schoolClass?->code,
                'section' => $sibling->currentEnrollment?->section?->name,
            ])->all()),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
