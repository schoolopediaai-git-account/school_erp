<?php

namespace Insidedigit\ErpLicence\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The licence administrator's sign-in on /licence: the Access ID and Access
 * code the License Admin issued. Only their presence and size are checked
 * here; whether they are genuine is License::acceptsAccess()'s to say.
 */
class AccessSignInRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'access_id' => ['required', 'string', 'max:64'],
            // A code is 120 characters; room for pasted spaces and line breaks.
            'access_code' => ['required', 'string', 'max:400'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'access_id.required' => __('Enter the Access ID you received from Schoolopedia.'),
            'access_code.required' => __('Enter the Access code you received from Schoolopedia.'),
            'access_id.max' => __('Those details are not right. Check the Access ID and code you received from Schoolopedia.'),
            'access_code.max' => __('Those details are not right. Check the Access ID and code you received from Schoolopedia.'),
        ];
    }
}
