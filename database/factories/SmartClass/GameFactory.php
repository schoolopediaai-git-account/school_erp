<?php

namespace Database\Factories\SmartClass;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A Smart class game row - the zip itself is not written. Straight on a
 * general book by default; onTopic() / wholeChapter() put it under the
 * topic's or chapter's book.
 *
 *     Game::factory()->create();                         // on a general book
 *     Game::factory()->onTopic($topic)->create();        // on a topic
 *     Game::factory()->wholeChapter($chapter)->create(); // on a chapter, no topic
 *
 * @extends Factory<Game>
 */
class GameFactory extends Factory
{
    protected $model = Game::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $hash = hash('sha256', $this->faker->unique()->uuid());

        return [
            'subject_id' => Subject::factory()->general(),
            'chapter_id' => null,
            'topic_id' => null,
            'title' => 'Game '.$this->faker->unique()->numberBetween(1, 999999),
            'file_path' => 'smartclass/games/pending/'.substr($hash, 0, 20).'/game.zip',
            'file_size' => 2048,
            'sha256' => $hash,
            'original_name' => 'game.zip',
            'entry_path' => 'index.html',
            'file_count' => 1,
            'for_staff' => true,
            'for_parents' => true,
            'for_students' => true,
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    /** On a topic, under its chapter and book. */
    public function onTopic(Topic $topic): static
    {
        $chapter = $topic->chapter()->firstOrFail();

        return $this->state([
            'subject_id' => $chapter->subject_id,
            'chapter_id' => $chapter->id,
            'topic_id' => $topic->id,
        ]);
    }

    /** On a chapter with no topic (the whole chapter). */
    public function wholeChapter(Chapter $chapter): static
    {
        return $this->state([
            'subject_id' => $chapter->subject_id,
            'chapter_id' => $chapter->id,
            'topic_id' => null,
        ]);
    }

    /** Who may play it - the three ticks. */
    public function readers(bool $staff = true, bool $parents = true, bool $students = true): static
    {
        return $this->state(['for_staff' => $staff, 'for_parents' => $parents, 'for_students' => $students]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
