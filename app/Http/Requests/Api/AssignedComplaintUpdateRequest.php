<?php

namespace App\Http\Requests\Api;

use App\Models\FrontDesk\Complaint;
use App\Support\Access\TeachingScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A note or a status change on a complaint, from the app's Assigned screen
 * (POST /assigned/complaints/{id}/updates). `seen_status` is the status the
 * screen showed: ComplaintService::update refuses the save when somebody
 * moved the complaint meanwhile. The other rules (resolution for Solved, a
 * note for Closed, who may solve) live there too.
 */
class AssignedComplaintUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ! app(TeachingScope::class)->isParent($this->user());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'note' => ['nullable', 'string'],
            'status' => ['nullable', 'string', Rule::in(Complaint::STATUSES)],
            'resolution' => ['nullable', 'string'],
            'seen_status' => ['required', 'string', Rule::in(Complaint::STATUSES)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'status.in' => __('Choose a status from the list.'),
            'seen_status.required' => __('Send the status the screen showed.'),
            'seen_status.in' => __('Send the status the screen showed.'),
        ];
    }

    /** @return array<string, mixed> the fields ComplaintService::update reads */
    public function changes(): array
    {
        return $this->only(['note', 'status', 'resolution', 'seen_status']);
    }
}
