<?php

namespace App\Http\Requests\Api;

use App\Support\Access\TeachingScope;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A follow up written from the app's Assigned screen
 * (POST /assigned/enquiries/{id}/follow-ups). Only the shape is checked
 * here: the rules of a follow up (note needed, date not in the future,
 * reject reason, the note an OTHER reason needs) live in
 * EnquiryService::followUp, the same as the Enquiries page.
 */
class AssignedFollowUpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ! app(TeachingScope::class)->isParent($this->user());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'followed_on' => ['nullable', 'string', 'max:20'],
            'mode_code' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string'],
            'status' => ['nullable', 'string', 'max:20'],
            'next_follow_up_on' => ['nullable', 'string', 'max:20'],
            'reject_reason_code' => ['nullable', 'string', 'max:40'],
            'reject_note' => ['nullable', 'string'],
        ];
    }

    /** @return array<string, mixed> the fields EnquiryService::followUp reads */
    public function followUp(): array
    {
        return $this->only(['followed_on', 'mode_code', 'note', 'status', 'next_follow_up_on', 'reject_reason_code', 'reject_note']);
    }
}
