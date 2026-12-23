<?php

namespace App\Models\SmartClass;

use Database\Factories\SmartClass\GamePlayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One finished play of a game by a student, for the Game report
 * (docs/design/smart-class-games-plan.md 7 Q6, 8.1, 9.1). Written only by
 * Services\SmartClass\GamePlays. student_id is the main database's
 * students.id, user_id the login that played (a parent as the child).
 *
 * @property int $id
 * @property int $game_id
 * @property int $student_id
 * @property int $user_id
 * @property ?string $score decimal(8,2) as a string
 * @property ?string $max_score decimal(8,2) as a string
 * @property ?int $stars 0 to 5
 * @property ?Carbon $started_at
 * @property Carbon $finished_at
 * @property ?Carbon $created_at
 * @property-read ?Game $game
 */
class GamePlay extends Model
{
    /** @use HasFactory<GamePlayFactory> */
    use HasFactory;

    /** The most stars a play can have. */
    public const MAX_STARS = 5;

    public const UPDATED_AT = null;

    protected $connection = 'smartclass';

    protected $table = 'sc_game_plays';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'game_id' => 'integer',
            'student_id' => 'integer',
            'user_id' => 'integer',
            'score' => 'decimal:2',
            'max_score' => 'decimal:2',
            'stars' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * The game - a removed one too, so the report can say "(removed)".
     *
     * @return BelongsTo<Game, $this>
     */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class)->withTrashed();
    }
}
