<?php

namespace App\Http\Resources;

use App\Models\LeaveType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LeaveType */
class LeaveTypeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            // Null is the answer, not zero: no yearly limit at all.
            'days_per_year' => $this->isUnlimited() ? null : (float) $this->days_per_year,
            'is_paid' => (bool) $this->is_paid,
            'half_day_allowed' => (bool) $this->half_day_allowed,
            'carries_forward' => (bool) $this->carries_forward,
            'document_after_days' => $this->document_after_days,
            'note' => $this->note,
            'is_active' => (bool) $this->is_active,
        ];
    }
}
