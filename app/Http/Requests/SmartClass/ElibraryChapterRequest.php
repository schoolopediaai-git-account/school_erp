<?php

namespace App\Http\Requests\SmartClass;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A chapter (number, name) or a topic (name) of a subject - class or
 * general - on Manage E-library. The page uses the same rules through chapterRules() and
 * topicRules(); who may, and the plan 6.2 checks, are ElibraryManager's.
 */
class ElibraryChapterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->can('elibrary.manage') || $user->can('elibrary.general'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->has('number') ? self::chapterRules() : self::topicRules();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributesFor();
    }

    /** @return array<string, mixed> */
    public static function chapterRules(string $prefix = ''): array
    {
        return [
            "{$prefix}number" => ['nullable', 'string', 'max:20'],
            "{$prefix}name" => ['required', 'string', 'max:150'],
            "{$prefix}is_active" => ['boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public static function topicRules(string $prefix = ''): array
    {
        return [
            "{$prefix}name" => ['required', 'string', 'max:150'],
            "{$prefix}is_active" => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public static function attributesFor(string $prefix = ''): array
    {
        return [
            "{$prefix}number" => __('number'),
            "{$prefix}name" => __('name'),
        ];
    }
}
