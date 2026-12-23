<?php

namespace App\Http\Requests\SmartClass;

use App\Support\SmartClass\GameSettings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Games settings (Settings -> Games settings, smart-class-games-plan.md 7a):
 * the biggest game file, at least 1 MB and never above what this server
 * takes. The screen uses the same rules through rulesFor(), so both surfaces
 * refuse the same input.
 */
class GameSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('games.settings') ?? false;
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
        $max = app(GameSettings::class)->highestAllowedMb();

        return [
            'max_game_mb' => ['required', 'integer', 'min:'.GameSettings::MIN_GAME_MB, 'max:'.$max],
        ];
    }

    /** @return array<string, string> */
    public static function messagesFor(): array
    {
        $settings = app(GameSettings::class);
        $max = $settings->highestAllowedMb();

        return [
            'max_game_mb.min' => __('The biggest game file must be :min MB or more.', ['min' => GameSettings::MIN_GAME_MB]),
            'max_game_mb.max' => $settings->serverUploadLimitBytes() !== null && $max < GameSettings::MAX_GAME_MB
                ? __('This website takes files up to :max MB, so the biggest game file can be at most :max MB.', ['max' => $max])
                : __('The biggest game file can be at most :max MB.', ['max' => $max]),
        ];
    }

    /** @return array<string, string> */
    public static function attributesFor(): array
    {
        return [
            'max_game_mb' => __('biggest game file'),
        ];
    }
}
