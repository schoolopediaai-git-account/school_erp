<?php

namespace App\Http\Requests\SmartClass;

use App\Services\SmartClass\GameFiles;
use App\Services\SmartClass\GameManager;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A game's details on Manage Games (docs/design/smart-class-games-plan.md
 * 9.3): on upload the zip files (up to 10) with a name each, and on Edit the
 * name; either way who can play it and an optional cover picture. A
 * replaced file is one zip.
 *
 * The Manage page uses the same rules through uploadRules() / editRules() /
 * replaceRules(). What is inside a zip, where a game may go and who may
 * change it are GameZip's, GameFiles' and GameManager's checks, the same for
 * every surface.
 */
class GameRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->can('games.manage') || $user->can('games.general'));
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

    /** The biggest zip, in KB, for Laravel's max: rule. */
    public static function maxKb(): int
    {
        return (int) ceil(app(GameFiles::class)->maxBytes() / 1024);
    }

    /** @return array<string, mixed> */
    public static function uploadRules(string $prefix = ''): array
    {
        return [
            'files' => ['required', 'array', 'min:1', 'max:'.GameManager::MAX_PER_UPLOAD],
            'files.*' => ['file', 'max:'.self::maxKb()],
            'titles' => ['array'],
            'titles.*' => ['nullable', 'string', 'max:200'],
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
    public static function replaceRules(): array
    {
        return [
            'replacement' => ['required', 'file', 'max:'.self::maxKb()],
        ];
    }

    /** @return array<string, mixed> */
    public static function detailRules(string $prefix = ''): array
    {
        return [
            "{$prefix}for_staff" => ['boolean'],
            "{$prefix}for_parents" => ['boolean'],
            "{$prefix}for_students" => ['boolean'],
            'cover' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.intdiv(GameFiles::COVER_MAX_BYTES, 1024)],
        ];
    }

    /** @return array<string, string> */
    public static function attributesFor(string $prefix = ''): array
    {
        return [
            'files' => __('game zips'),
            'files.*' => __('game zip'),
            'titles.*' => __('name'),
            "{$prefix}title" => __('name'),
            'cover' => __('cover picture'),
            'replacement' => __('game zip'),
        ];
    }
}
