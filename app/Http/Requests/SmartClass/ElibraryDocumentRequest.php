<?php

namespace App\Http\Requests\SmartClass;

use App\Services\SmartClass\ElibraryFiles;
use App\Services\SmartClass\ElibraryManager;
use Illuminate\Foundation\Http\FormRequest;

/**
 * An E-library PDF's details, on upload and on Edit (Manage E-library): the
 * title(s), who can read it, and for a general subject the author and
 * language; the files themselves on upload, a cover photo either way.
 *
 * The Manage page uses the same rules through uploadRules() / editRules().
 * What the bytes really are (a PDF, a photo), the size from E-library
 * settings and where the PDF may go are ElibraryFiles' and ElibraryManager's
 * checks, the same for every surface.
 */
class ElibraryDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->can('elibrary.manage') || $user->can('elibrary.general'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->isMethod('post') ? self::uploadRules() : self::editRules();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributesFor();
    }

    /** @return array<string, mixed> */
    public static function uploadRules(string $prefix = ''): array
    {
        $maxKb = (int) ceil(app(ElibraryFiles::class)->maxBytes() / 1024);

        return [
            'files' => ['required', 'array', 'min:1', 'max:'.ElibraryManager::MAX_PER_UPLOAD],
            'files.*' => ['file', 'max:'.$maxKb],
            'titles' => ['required', 'array'],
            'titles.*' => ['required', 'string', 'max:200'],
            ...self::detailRules($prefix),
        ];
    }

    /** @return array<string, mixed> */
    public static function editRules(string $prefix = ''): array
    {
        return [
            "{$prefix}title" => ['required', 'string', 'max:200'],
            ...self::detailRules($prefix),
        ];
    }

    /** @return array<string, mixed> */
    public static function detailRules(string $prefix = ''): array
    {
        return [
            "{$prefix}author" => ['nullable', 'string', 'max:150'],
            "{$prefix}language" => ['nullable', 'string', 'max:50'],
            "{$prefix}for_staff" => ['boolean'],
            "{$prefix}for_parents" => ['boolean'],
            "{$prefix}for_students" => ['boolean'],
            'cover' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.intdiv(ElibraryFiles::COVER_MAX_BYTES, 1024)],
        ];
    }

    /** @return array<string, string> */
    public static function attributesFor(string $prefix = ''): array
    {
        return [
            'files' => __('PDF files'),
            'files.*' => __('PDF file'),
            'titles.*' => __('title'),
            "{$prefix}title" => __('title'),
            "{$prefix}author" => __('author'),
            "{$prefix}language" => __('language'),
            'cover' => __('cover photo'),
        ];
    }
}
