<?php

namespace App\Notifications;

use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;

/**
 * New PDFs in the E-library at one place - a class subject's topic or
 * chapter, or a general subject's shelf (docs/design/smart-class-elibrary-
 * plan.md 3.3, 10A, 10B).
 *
 * One notification per place per upload: one PDF names it ("Mathematics ·
 * Class V · Ch 3 Fractions: Adding fractions (PDF)"), several count them ("5
 * new PDFs in ..."). Built by ElibraryNotifier, which has already decided who
 * may open them; this only words it.
 *
 * Data (bell and the app's notifications list): kind `elibrary.added`, shelf
 * `class` / `general`, subject_id, class_id (the E-library class - sc_classes
 * - or null for a general subject), chapter_id, topic_id, count, url. The
 * same ids go in the push's extra. format is `pdf` or `book` (a flip book
 * made from a book zip, elibrary-flipbook-plan.md 9: "New book in ..."). Since plan 3.3 there is no child_id:
 * every reader picks any E-library class.
 */
class ElibraryPdfAdded extends Notification
{
    use PushesToPhones;

    public const KIND = 'elibrary.added';

    public const ROUTE = '/smart-class/elibrary';

    /**
     * @param  array{subject_id: int, class_id: ?int, chapter_id: ?int, topic_id: ?int}  $ids
     * @param  string  $place  "Mathematics · Class V · Ch 3 Fractions · Adding fractions"
     * @param  ?string  $title  the PDF's title when there is only one
     * @param  bool  $book  flip books made from a book zip, not PDFs ("New book in ...")
     */
    public function __construct(
        private readonly array $ids,
        private readonly string $place,
        private readonly int $count,
        private readonly ?string $title = null,
        private readonly bool $book = false,
    ) {}

    public function title(): string
    {
        return __('New in E-library');
    }

    public function body(): string
    {
        if ($this->book) {
            if ($this->count === 1 && $this->title !== null) {
                return __('New flip book in :place: :title', ['place' => $this->place, 'title' => $this->title]);
            }

            return __(':count new flip books in :place', ['count' => $this->count, 'place' => $this->place]);
        }

        if ($this->count === 1 && $this->title !== null) {
            return __(':place: :title (PDF)', ['place' => $this->place, 'title' => $this->title]);
        }

        return __(':count new PDFs in :place', ['count' => $this->count, 'place' => $this->place]);
    }

    public function shelf(): string
    {
        return $this->ids['class_id'] === null ? 'general' : 'class';
    }

    public function count(): int
    {
        return $this->count;
    }

    /** @return array{subject_id: int, class_id: ?int, chapter_id: ?int, topic_id: ?int} */
    public function ids(): array
    {
        return $this->ids;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'icon' => 'library',
            'accent' => 'amber',
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => $this->url(),
            'shelf' => $this->shelf(),
            ...$this->ids,
            'count' => $this->count,
            'format' => $this->book ? 'book' : 'pdf',
        ];
    }

    /**
     * The phone push (FcmChannel): the same words; the ids go as data so the
     * app opens that topic, chapter or general subject.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string, extra: array<string, int|string>}
     */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => mb_strimwidth($this->body(), 0, 140, '…'),
            'route' => self::ROUTE,
            'type' => self::KIND,
            'id' => (string) $this->ids['subject_id'],
            'extra' => array_filter([
                'kind' => $this->shelf(),
                ...$this->ids,
                'count' => $this->count,
            ], fn ($value) => $value !== null),
        ];
    }

    /**
     * The read screen opened at this E-library class, subject, chapter and
     * topic (class = sc_classes id; none for a general subject). The read
     * screen's route may not be there yet; then its address is written out.
     */
    private function url(): string
    {
        $query = array_filter([
            'tab' => $this->shelf(),
            'subject' => $this->ids['subject_id'],
            'class' => $this->ids['class_id'],
            'chapter' => $this->ids['chapter_id'],
            'topic' => $this->ids['topic_id'],
        ], fn ($value) => $value !== null);

        return Route::has('smartclass.elibrary')
            ? route('smartclass.elibrary', $query, false)
            : self::ROUTE.'?'.http_build_query($query);
    }
}
