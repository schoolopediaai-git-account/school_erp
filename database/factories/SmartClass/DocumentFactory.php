<?php

namespace Database\Factories\SmartClass;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentPage;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An E-library PDF row - the file itself is not written. Straight on a
 * general subject by default; onTopic() / wholeChapter() put it under the
 * topic's or chapter's subject, class subject or general.
 *
 *     Document::factory()->create();                        // on a general subject
 *     Document::factory()->onTopic($topic)->create();       // on a topic
 *     Document::factory()->wholeChapter($chapter)->create(); // on a chapter, no topic ("Whole chapter", Q11)
 *     Document::factory()->book()->withPages(3)->create();   // a ready flip book with 3 received pages
 *     Document::factory()->book()->wholeBook($subject)->create(); // a book on the subject itself
 *
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    protected $model = Document::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $hash = hash('sha256', $this->faker->unique()->uuid());

        return [
            'subject_id' => Subject::factory()->general(),
            'chapter_id' => null,
            'topic_id' => null,
            'title' => 'Book '.$this->faker->unique()->numberBetween(1, 999999),
            'file_path' => 'smartclass/elibrary/2026/11/'.substr($hash, 0, 40).'.pdf',
            'file_size' => 1024,
            'page_count' => 4,
            'sha256' => $hash,
            'original_name' => 'book.pdf',
            'for_staff' => true,
            'for_parents' => true,
            'for_students' => true,
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    /** On a topic, under its chapter and subject. */
    public function onTopic(Topic $topic): static
    {
        $chapter = $topic->chapter()->firstOrFail();

        return $this->state([
            'subject_id' => $chapter->subject_id,
            'chapter_id' => $chapter->id,
            'topic_id' => $topic->id,
        ]);
    }

    /** On a chapter with no topic - a class subject's "Whole chapter" PDF (Q11). */
    public function wholeChapter(Chapter $chapter): static
    {
        return $this->state([
            'subject_id' => $chapter->subject_id,
            'chapter_id' => $chapter->id,
            'topic_id' => null,
        ]);
    }

    /** Who may read it - the three ticks. */
    public function readers(bool $staff = true, bool $parents = true, bool $students = true): static
    {
        return $this->state(['for_staff' => $staff, 'for_parents' => $parents, 'for_students' => $students]);
    }

    /**
     * A flip book made from a book zip (elibrary-flipbook-plan.md 3.1): no PDF
     * columns, ready by default. withPages() adds its page rows.
     */
    public function book(string $status = Document::BOOK_READY): static
    {
        return $this->state([
            'format' => Document::FORMAT_BOOK,
            'book_status' => $status,
            'file_path' => null,
            'file_size' => null,
            'sha256' => null,
            'original_name' => null,
        ]);
    }

    /** A book on the subject itself - no chapter, no topic ("Whole book"). */
    public function wholeBook(Subject $subject): static
    {
        return $this->state(['subject_id' => $subject->id, 'chapter_id' => null, 'topic_id' => null]);
    }

    /**
     * $count page rows, received ($received) at smartclass/elibrary/books/<id>/
     * 0001.webp (the file itself is not written) or still empty.
     */
    public function withPages(int $count, bool $received = true): static
    {
        return $this->state(['page_count' => $count])->afterCreating(function (Document $document) use ($count, $received) {
            for ($n = 1; $n <= $count; $n++) {
                DocumentPage::query()->create([
                    'document_id' => $document->id,
                    'page_no' => $n,
                    'path' => $received ? 'smartclass/elibrary/books/'.$document->id.'/'.sprintf('%04d', $n).'.webp' : null,
                    'width' => $received ? 800 : null,
                    'height' => $received ? 1100 : null,
                    'bytes' => $received ? 2048 : null,
                    'is_contents_page' => false,
                ]);
            }
        });
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
