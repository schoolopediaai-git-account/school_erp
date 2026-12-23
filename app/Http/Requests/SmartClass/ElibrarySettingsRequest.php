<?php

namespace App\Http\Requests\SmartClass;

use App\Support\SmartClass\ElibrarySettings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * E-library settings (Settings -> E-library settings). The biggest PDF can
 * never be set above what this server takes. The screen uses the same rules
 * through rulesFor(), so both surfaces refuse the same input.
 */
class ElibrarySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('elibrary.settings') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::messagesFor();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributesFor();
    }

    /** @return array<string, mixed> */
    public static function rulesFor(): array
    {
        $max = app(ElibrarySettings::class)->highestAllowedMb();

        return [
            'max_upload_mb' => ['required', 'integer', 'min:1', 'max:'.$max],
            'allow_download' => ['required', 'boolean'],
            'max_book_page_kb' => ['required', 'integer', 'min:'.ElibrarySettings::MIN_BOOK_PAGE_KB, 'max:'.ElibrarySettings::MAX_BOOK_PAGE_KB],
            'max_book_pages' => ['required', 'integer', 'min:1', 'max:'.ElibrarySettings::MAX_BOOK_PAGES],
        ];
    }

    /** @return array<string, string> */
    public static function messagesFor(): array
    {
        $settings = app(ElibrarySettings::class);
        $max = $settings->highestAllowedMb();

        return [
            'max_upload_mb.max' => $settings->serverUploadLimitBytes() !== null && $max < ElibrarySettings::MAX_UPLOAD_MB
                ? __('This website takes files up to :max MB, so the biggest PDF can be at most :max MB.', ['max' => $max])
                : __('The biggest PDF can be at most :max MB.', ['max' => $max]),
            'max_book_page_kb.min' => __('The biggest flip book page must be :min KB or more.', ['min' => ElibrarySettings::MIN_BOOK_PAGE_KB]),
            'max_book_page_kb.max' => __('The biggest flip book page can be at most :max KB (5 MB).', ['max' => ElibrarySettings::MAX_BOOK_PAGE_KB]),
            'max_book_pages.min' => __('A flip book must be allowed at least 1 page.'),
            'max_book_pages.max' => __('A flip book can have at most :max pages.', ['max' => ElibrarySettings::MAX_BOOK_PAGES]),
        ];
    }

    /** @return array<string, string> */
    public static function attributesFor(): array
    {
        return [
            'max_upload_mb' => __('biggest PDF'),
            'allow_download' => __('allow download'),
            'max_book_page_kb' => __('biggest flip book page'),
            'max_book_pages' => __('most pages in a flip book'),
        ];
    }
}
