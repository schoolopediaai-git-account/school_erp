<?php

namespace App\Http\Resources;

use App\Models\Staff;
use App\Support\Privacy\Mask;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A staff member as the rest of the school knows them.
 *
 * **No payroll here, ever** - not gross salary, not the bank account, not the
 * PF or ESI number. The record drawer on the screens leaves them out for the
 * same reason (a shared office monitor), and an endpoint that returned them
 * would hand every teacher's salary to anybody who could read the staff list.
 * Payroll gets its own module, its own ability and its own endpoints (M16).
 *
 * @mixin Staff
 */
class StaffResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_code' => $this->employee_code,
            'name' => [
                'first' => $this->first_name,
                'middle' => $this->middle_name,
                'last' => $this->last_name,
                'full' => $this->fullName(),
            ],
            // GET /staff/{id}/photo, or null without a photograph (StaffPhotoUrl).
            'photo_url' => StaffPhotoUrl::for($this->resource, $request->user()),
            'post' => $this->postLabel(),
            'is_teaching' => (bool) $this->is_teaching,
            'status' => $this->status,
            'joined_on' => $this->joined_on?->toDateString(),
            'left_on' => $this->left_on?->toDateString(),
            'contact' => [
                'mobile' => $this->mobile,
                'email' => $this->email,
            ],
            'teaching' => [
                'subjects' => $this->subjects_taught,
                'classes' => $this->classes_taught,
            ],
            'aadhaar_masked' => Mask::aadhaar($this->aadhaar),
            'pan_masked' => Mask::pan($this->pan),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
