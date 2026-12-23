<?php

namespace App\Http\Requests\Api;

use App\Models\Device;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The body of POST /devices: this phone's Firebase Cloud Messaging token,
 * which platform it is, and the app's version.
 */
class RegisterDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // FCM tokens are ASCII; the column is ascii_bin.
            'token' => ['required', 'string', 'max:512', 'regex:/^[\x21-\x7E]+$/'],
            'platform' => ['required', 'string', Rule::in(Device::PLATFORMS)],
            'app_version' => ['nullable', 'string', 'max:32'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'token.required' => __('Send the phone’s notification token.'),
            'token.regex' => __('That is not a notification token.'),
            'platform.in' => __('The platform must be android or ios.'),
        ];
    }
}
