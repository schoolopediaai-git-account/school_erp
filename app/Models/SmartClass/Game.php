<?php

namespace App\Models\SmartClass;

use App\Models\Concerns\SoftDeletesKeepingKeys;
use Database\Factories\SmartClass\GameFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One Smart class game - a zip made from a claude.ai game
 * (docs/design/smart-class-games-plan.md 7, 9.1).
 *
 * It sits in the E-library tree, by the same rules as an E-library PDF:
 *  - Class book: chapter_id is filled; topic_id is the topic, or NULL for the
 *    whole chapter. Its class is its book's E-library class.
 *  - General book: no class. The game sits on the book, a chapter or a topic.
 *
 * file_path is the zip as uploaded (what the app downloads), entry_path the
 * one HTML file inside it. for_staff / for_parents / for_students say who may
 * play it; who actually may is Support\Access\GamesScope. notified_at is set
 * once the "new game" notification has gone. Removed is a soft delete: the
 * files stay, so the Game report still names the game.
 *
 * @property int $id
 * @property int $subject_id
 * @property ?int $chapter_id
 * @property ?int $topic_id
 * @property string $title
 * @property ?string $cover_path
 * @property string $file_path
 * @property int $file_size
 * @property string $sha256
 * @property string $original_name
 * @property string $entry_path
 * @property int $file_count
 * @property bool $for_staff
 * @property bool $for_parents
 * @property bool $for_students
 * @property int $sort_order
 * @property bool $is_active
 * @property ?Carbon $notified_at
 * @property ?int $uploaded_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property ?Carbon $deleted_at
 * @property-read Subject $subject
 * @property-read ?Chapter $chapter
 * @property-read ?Topic $topic
 * @property-read Collection<int, GamePlay> $plays
 */
class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory, SoftDeletesKeepingKeys;

    protected $connection = 'smartclass';

    protected $table = 'sc_games';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'chapter_id' => 'integer',
            'topic_id' => 'integer',
            'file_size' => 'integer',
            'file_count' => 'integer',
            'for_staff' => 'boolean',
            'for_parents' => 'boolean',
            'for_students' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'notified_at' => 'datetime',
            'uploaded_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return BelongsTo<Chapter, $this> */
    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    /** @return BelongsTo<Topic, $this> */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }

    /** @return HasMany<GamePlay, $this> */
    public function plays(): HasMany
    {
        return $this->hasMany(GamePlay::class);
    }

    /** A general book's game: its book has no class. A removed book still answers. */
    public function isGeneral(): bool
    {
        return $this->subjectRow()?->sc_class_id === null;
    }

    /** On a chapter but not on one of its topics (the whole chapter). */
    public function isWholeChapter(): bool
    {
        return $this->chapter_id !== null && $this->topic_id === null;
    }

    /** The E-library class (sc_classes.id) of its book, or null for a general book. */
    public function classId(): ?int
    {
        return $this->subjectRow()?->sc_class_id;
    }

    /**
     * Shown to players: the game and everything above it switched on - its
     * book, the book's E-library class, and its chapter and topic.
     *
     * @param  Builder<Game>  $query
     * @return Builder<Game>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('sc_games.is_active', true)
            ->whereHas('subject', fn (Builder $q) => $q->where('is_active', true)
                ->where(fn (Builder $c) => $c->whereNull('sc_class_id')
                    ->orWhereHas('elibraryClass', fn (Builder $k) => $k->where('is_active', true))))
            ->where(fn (Builder $q) => $q->whereNull('sc_games.chapter_id')
                ->orWhereHas('chapter', fn (Builder $c) => $c->where('is_active', true)))
            ->where(fn (Builder $q) => $q->whereNull('sc_games.topic_id')
                ->orWhereHas('topic', fn (Builder $t) => $t->where('is_active', true)));
    }

    /**
     * @param  Builder<Game>  $query
     * @return Builder<Game>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sc_games.sort_order')->orderBy('sc_games.id');
    }

    /** The book, removed or not - loaded once if the relation is not. */
    private function subjectRow(): ?Subject
    {
        if ($this->relationLoaded('subject') && $this->subject !== null) {
            return $this->subject;
        }

        return Subject::withTrashed()->find($this->subject_id);
    }
}
