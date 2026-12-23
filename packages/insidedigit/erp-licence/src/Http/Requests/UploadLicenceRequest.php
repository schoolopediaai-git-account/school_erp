<?php

namespace Insidedigit\ErpLicence\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Insidedigit\ErpLicence\License;

/**
 * The licence file upload: /licence (the licence administrator) and
 * Settings -> Licence (which reuses fileRules()). Only the envelope of the
 * upload is checked here; whether the file is a licence for this
 * installation is License::inspect()'s to say.
 */
class UploadLicenceRequest extends FormRequest
{
    /**
     * The licence administrator session is checked by the controller, which
     * can send an expired one back to sign in rather than to a 403 page.
     */
    public function authorize(): bool
    {
        return true;
    }

    /** @return list<string> */
    public static function fileRules(): array
    {
        return ['required', 'file', 'max:'.intdiv(License::MAX_FILE_BYTES, 1024), 'extensions:lic'];
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['licence_file' => self::fileRules()];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::fileMessages('licence_file');
    }

    /** @return array<string, string> */
    public static function fileMessages(string $field): array
    {
        return [
            $field.'.required' => __('Choose the licence file (.lic) to upload.'),
            $field.'.file' => __('The licence file could not be uploaded. Try again.'),
            $field.'.max' => __('This file is too large to be a licence file. Upload the .lic file you received from Schoolopedia.'),
            $field.'.extensions' => __('Choose the licence file: its name ends in .lic.'),
        ];
    }
}
