<?php

namespace App\Services\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentContent;
use App\Models\SmartClass\Topic;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Links a flip book's contents lines to the E-library's chapters and topics
 * (docs/design/elibrary-flipbook-plan.md 5.3, 14.2), so the app can offer
 * "Open in book · page 18" on a chapter or topic.
 *
 *  - suggest(): for lines with no link yet. A level-1 line is matched to a
 *    chapter by its number ("Chapter 3", "Ch. 3", "3.", "3 ") and by its
 *    name; a level-2 line to a topic of its level-1 line's chapter the same
 *    way (a topic's number is read from the front of its name, "1.1 ...").
 *      number and name   -> linked, checked (✅)
 *      name only         -> linked, needs a look (⚠️)
 *      number only       -> linked, needs a look (⚠️)
 *      nothing           -> not linked, needs a look
 *    When the subject has no chapters at all, there is nothing to link to:
 *    every line is checked.
 *  - A book on a chapter (or a topic of it) links only inside that chapter.
 *  - makeChapters(): a book on the subject itself, on a subject with no
 *    chapters yet - level-1 lines become chapters, level-2 lines their
 *    topics (through ElibraryManager, so the same checks and order), all
 *    linked and checked.
 *
 * Names are compared lower-case, with punctuation and extra spaces dropped.
 */
class ElibraryBookLinks
{
    public function __construct(private readonly ElibraryManager $manager) {}

    public function suggest(Document $book): void
    {
        $lines = $this->lines($book);

        if ($lines->isEmpty()) {
            return;
        }

        $chapters = Chapter::query()
            ->where('subject_id', $book->subject_id)
            ->when($book->chapter_id !== null, fn ($q) => $q->whereKey($book->chapter_id))
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        $subjectHasChapters = $book->chapter_id !== null
            || Chapter::query()->where('subject_id', $book->subject_id)->exists();

        DB::connection('smartclass')->transaction(function () use ($lines, $chapters, $subjectHasChapters) {
            if (! $subjectHasChapters) {
                foreach ($lines as $line) {
                    if (! $line->is_checked) {
                        $line->forceFill(['is_checked' => true])->save();
                    }
                }

                return;
            }

            /** @var array<int, Collection<int, Topic>> $topicsOf */
            $topicsOf = [];
            $current = null;

            foreach ($lines as $line) {
                if ($line->level === DocumentContent::CHAPTER) {
                    if ($line->chapter_id === null) {
                        [$match, $sure] = $this->match($line->title, $chapters, fn (Chapter $c) => [$c->number, $c->name]);

                        if ($match !== null) {
                            $line->forceFill(['chapter_id' => $match->id, 'topic_id' => null, 'is_checked' => $sure])->save();
                        }
                    }

                    $current = $line->chapter_id;

                    continue;
                }

                // A part: a topic of the chapter its level-1 line links to.
                if ($line->chapter_id !== null || $current === null) {
                    continue;
                }

                $topicsOf[$current] ??= Topic::query()->where('chapter_id', $current)->orderBy('sort_order')->orderBy('id')->get();
                [$match, $sure] = $this->match($line->title, $topicsOf[$current], function (Topic $t) {
                    [$number, $name] = self::splitTitle($t->name);

                    return [$number, $name];
                });

                if ($match !== null) {
                    $line->forceFill(['chapter_id' => $match->chapter_id, 'topic_id' => $match->id, 'is_checked' => $sure])->save();
                }
            }
        });
    }

    /** Whether Make chapters from contents is offered: a book on the subject itself, the subject with no chapters. */
    public function canMakeChapters(Document $book): bool
    {
        return $book->isBook()
            && $book->chapter_id === null
            && $book->topic_id === null
            && ! Chapter::query()->where('subject_id', $book->subject_id)->exists();
    }

    /** Level-1 lines -> chapters, level-2 lines -> their topics; all linked and checked. Returns the chapters made. */
    public function makeChapters(User $by, Document $book): int
    {
        $this->manager->assertManagesDocument($by, $book);

        if (! $this->canMakeChapters($book)) {
            throw DomainRefusal::forField('contents', $book->chapter_id !== null
                ? __('This flip book sits on a chapter. Chapters can be made from contents only for a flip book on the book itself.')
                : __('This book already has chapters. Link the contents lines to them instead.'));
        }

        $lines = $this->lines($book);

        if ($lines->where('level', DocumentContent::CHAPTER)->isEmpty()) {
            throw DomainRefusal::forField('contents', __('The contents have no chapter lines (level 1) to make chapters from.'));
        }

        return DB::connection('smartclass')->transaction(function () use ($by, $book, $lines) {
            $made = 0;
            $chapter = null;

            foreach ($lines as $line) {
                if ($line->level === DocumentContent::CHAPTER) {
                    [$number, $name] = self::splitTitle($line->title);

                    $chapter = $this->manager->saveChapter($by, $book->subject_id, [
                        'number' => $number,
                        'name' => $name !== '' ? $name : $line->title,
                    ]);
                    $made++;

                    $line->forceFill(['chapter_id' => $chapter->id, 'topic_id' => null, 'is_checked' => true])->save();

                    continue;
                }

                if ($chapter === null) {
                    // A part before any chapter line: nothing to put it under.
                    continue;
                }

                $topic = $this->manager->saveTopic($by, $chapter, ['name' => $line->title]);
                $line->forceFill(['chapter_id' => $chapter->id, 'topic_id' => $topic->id, 'is_checked' => true])->save();
            }

            return $made;
        });
    }

    /**
     * "Chapter 3 — Fractions" -> ["3", "Fractions"]; "1.1 Place value" ->
     * ["1.1", "Place value"]; "Preface" -> [null, "Preface"].
     *
     * @return array{0: ?string, 1: string}
     */
    public static function splitTitle(string $title): array
    {
        $title = trim($title);
        $separators = '[\s.:,\-–—)]';

        if (preg_match('/^(?:chapter|chap\.?|ch\.?|lesson|unit)\s*(\d+(?:\.\d+)*)\.?(?:'.$separators.'+(.*))?$/iu', $title, $m)) {
            return [$m[1], trim($m[2] ?? '')];
        }

        if (preg_match('/^(\d+(?:\.\d+)*)\.?'.$separators.'+(.*)$/u', $title, $m)) {
            return [$m[1], trim($m[2])];
        }

        return [null, $title];
    }

    /** "03" and "3." are both "3"; "1.01" is "1.1". Null when there is no number. */
    public static function normaliseNumber(?string $number): ?string
    {
        if ($number === null) {
            return null;
        }

        [$found] = self::splitTitle(trim($number).' x');

        if ($found === null && preg_match('/^\d+(?:\.\d+)*$/', trim($number, " .\t"))) {
            $found = trim($number, " .\t");
        }

        if ($found === null) {
            return null;
        }

        return implode('.', array_map(fn (string $part) => (string) (int) $part, explode('.', $found)));
    }

    /** Lower-case, letters and digits only, single spaces. */
    public static function normaliseName(string $name): string
    {
        $name = mb_strtolower($name);
        $name = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);

        return trim($name);
    }

    /**
     * The best row for a title: number and name (sure), else name, else
     * number (not sure). [null, false] when none.
     *
     * @template TRow of Chapter|Topic
     *
     * @param  Collection<int, TRow>  $rows
     * @param  callable(TRow): array{0: ?string, 1: string}  $parts  a row's number and name
     * @return array{0: ?TRow, 1: bool}
     */
    private function match(string $title, Collection $rows, callable $parts): array
    {
        [$number, $name] = self::splitTitle($title);
        $number = self::normaliseNumber($number);
        $name = self::normaliseName($name);

        $byNumber = null;
        $byName = null;

        foreach ($rows as $row) {
            [$rowNumber, $rowName] = $parts($row);
            $sameNumber = $number !== null && self::normaliseNumber($rowNumber) === $number;
            $sameName = $name !== '' && self::normaliseName($rowName) === $name;

            if ($sameNumber && $sameName) {
                return [$row, true];
            }

            if ($sameName && $byName === null) {
                $byName = $row;
            }

            if ($sameNumber && $byNumber === null) {
                $byNumber = $row;
            }
        }

        return [$byName ?? $byNumber, false];
    }

    /** @return Collection<int, DocumentContent> */
    private function lines(Document $book): Collection
    {
        return DocumentContent::query()->where('document_id', $book->id)->orderBy('sort_order')->orderBy('id')->get();
    }
}
