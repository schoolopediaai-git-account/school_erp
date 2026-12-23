<?php

namespace App\Http\Requests\SmartClass;

use App\Services\Chat\ChatFiles;
use App\Services\SmartClass\SubjectIcons;
use Illuminate\Foundation\Http\FormRequest;

/**
 * An E-library class (name, shown to readers) or a Smart class subject
 * (name, short name, colour, shown to readers) on Manage E-library
 * (docs/design/smart-class-elibrary-plan.md 3.3). The page uses the same
 * rules through classRules() and subjectRules(); the name being free in its
 * list, and who may, are SmartClassSubjects' checks.
 */
class ElibraryClassRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('smartclass.subjects') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->has('short_name') || $this->has('colour') ? self::subjectRules() : self::classRules();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributesFor();
    }

    /** @return array<string, mixed> */
    public static function classRules(string $prefix = ''): array
    {
        return [
            "{$prefix}name" => ['required', 'string', 'max:100'],
            "{$prefix}is_active" => ['boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public static function subjectRules(string $prefix = ''): array
    {
        return [
            "{$prefix}name" => ['required', 'string', 'max:100'],
            "{$prefix}short_name" => ['nullable', 'string', 'max:30'],
            "{$prefix}colour" => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            "{$prefix}is_active" => ['boolean'],
        ];
    }

    /**
     * A subject logo (E14.1): JPG, PNG or WebP, at most 1 MB. SVG is never
     * taken (it can carry script). SubjectIcons checks the bytes again.
     *
     * @return array<string, mixed>
     */
    public static function logoRules(string $field = 'logo'): array
    {
        return [
            $field => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.intdiv(SubjectIcons::MAX_BYTES, 1024)],
        ];
    }

    /** @return array<string, string> */
    public static function logoMessages(string $field = 'logo'): array
    {
        return [
            "{$field}.mimes" => __('The book logo must be a JPG, PNG or WebP picture.'),
            "{$field}.max" => __('The book logo can be at most :max.', ['max' => ChatFiles::sizeLabel(SubjectIcons::MAX_BYTES)]),
            "{$field}.file" => __('The book logo did not upload. Try again.'),
            "{$field}.uploaded" => __('The book logo did not upload. Try again.'),
        ];
    }

    /** @return array<string, string> */
    public static function attributesFor(string $prefix = ''): array
    {
        return [
            "{$prefix}name" => __('name'),
            "{$prefix}short_name" => __('short name'),
            "{$prefix}colour" => __('colour'),
        ];
    }

    /** @return array<string, string> */
    public static function messagesFor(string $prefix = ''): array
    {
        return [
            "{$prefix}colour.regex" => __('Pick a colour, or leave it empty.'),
        ];
    }
}
