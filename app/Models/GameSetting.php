<?php

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Model;

/**
 * The Games settings, one row in the main database
 * (docs/design/smart-class-games-plan.md 7a): the biggest game zip that may
 * be uploaded. Read with current(), which makes the row with the defaults if
 * it is missing. Read and saved through App\Support\SmartClass\GameSettings.
 *
 * @property int $id
 * @property int $max_game_mb the biggest game zip, in MB
 * @property int|null $updated_by
 */
class GameSetting extends Model
{
    use RecordsActivity;

    public const DEFAULT_MAX_GAME_MB = 2;

    protected $guarded = ['id'];

    protected $attributes = [
        'max_game_mb' => self::DEFAULT_MAX_GAME_MB,
    ];

    protected function casts(): array
    {
        return [
            'max_game_mb' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    /** The one row, made with the defaults if it is missing. */
    public static function current(): self
    {
        $existing = static::query()->orderBy('id')->first();

        if ($existing !== null) {
            return $existing;
        }

        $row = new self;
        $row->save();

        return $row->refresh();
    }

    public function activityLabel(): string
    {
        return __('Games settings');
    }
}
