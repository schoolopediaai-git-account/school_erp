<?php

namespace App\Services\SmartClass;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The folder tree of Manage E-library (docs/design/smart-class-elibrary-plan.md
 * 3.3; E15.1): one tab's classes, subjects, chapters and topics, with how many
 * PDFs are under each, in a few grouped queries - never one per row.
 *
 *  - Class subjects: Classes -> Subjects -> Chapters -> Topics.
 *  - General subjects: Subjects -> Chapters -> Topics.
 *
 * Switched-off rows are in it (a manager sees and switches them back on); a
 * removed (soft-deleted) row is not. Without the content tick ($withContent
 * false) the tree stops at the subjects.
 *
 * Read only. The page draws it; the changes are SmartClassSubjects' and
 * ElibraryManager's.
 */
class ElibraryTree
{
    /**
     * How many PDFs are under each subject, chapter and topic - every PDF
     * below it, switched off or not.
     *
     * @return array{subject: array<int, int>, chapter: array<int, int>, topic: array<int, int>}
     */
    public function pdfCounts(): array
    {
        $count = fn (string $column): array => Document::query()
            ->whereNotNull($column)
            ->selectRaw($column.' as owner_id, count(*) as n')
            ->groupBy($column)
            ->pluck('n', 'owner_id')
            ->map(fn ($n) => (int) $n)
            ->all();

        return [
            'subject' => $count('subject_id'),
            'chapter' => $count('chapter_id'),
            'topic' => $count('topic_id'),
        ];
    }

    /**
     * The tree of one tab, top level first, each level in its own order.
     *
     * A node: k (unique key: c5, s12, h40, t77), type (class, subject,
     * chapter, topic), id, name, pdfs (all PDFs under it), on (shown to
     * readers), kids (child nodes), inside (how many folders are directly
     * in it - counted even where kids is not loaded, so "is it empty?" is
     * always known). A subject also has loaded (its chapters are in kids)
     * and its model in `subject`, for the page to draw its icon.
     *
     * Chapters and topics are loaded only for the subjects in $branches
     * (null: every subject), so a big E-library is not read - or sent to the
     * browser - all at once. Without the content tick ($withContent false) no
     * subject has its chapters loaded.
     *
     * @param  array{subject: array<int, int>, chapter: array<int, int>, topic: array<int, int>}|null  $counts
     * @param  list<int>|null  $branches
     * @return list<array<string, mixed>>
     */
    public function build(bool $general, bool $withContent, ?array $counts = null, ?array $branches = null): array
    {
        $counts ??= $this->pdfCounts();

        /** @var Collection<int, Subject> $subjects */
        $subjects = Subject::query()
            ->when($general, fn (Builder $q) => $q->general(), fn (Builder $q) => $q->classSubjects())
            ->ordered()
            ->get();

        $loadFor = ! $withContent ? [] : ($branches === null
            ? $subjects->modelKeys()
            : array_values(array_intersect($subjects->modelKeys(), $branches)));

        // How many chapters each subject has: one grouped count, loaded or not.
        $chapterCounts = $subjects->isEmpty() ? [] : Chapter::query()
            ->whereIn('subject_id', $subjects->modelKeys())
            ->selectRaw('subject_id, count(*) as n')
            ->groupBy('subject_id')
            ->pluck('n', 'subject_id')
            ->map(fn ($n) => (int) $n)
            ->all();

        /** @var Collection<int, Collection<int, Chapter>> $chaptersBySubject */
        $chaptersBySubject = collect();
        /** @var Collection<int, Collection<int, Topic>> $topicsByChapter */
        $topicsByChapter = collect();

        if ($loadFor !== []) {
            $chapters = Chapter::query()->whereIn('subject_id', $loadFor)->ordered()->get();
            $chaptersBySubject = $chapters->groupBy('subject_id');

            if ($chapters->isNotEmpty()) {
                $topicsByChapter = Topic::query()->whereIn('chapter_id', $chapters->modelKeys())->ordered()->get()->groupBy('chapter_id');
            }
        }

        $topicNode = fn (Topic $t): array => [
            'k' => 't'.$t->id, 'type' => 'topic', 'id' => $t->id, 'name' => $t->name,
            'pdfs' => $counts['topic'][$t->id] ?? 0, 'on' => $t->is_active, 'kids' => [], 'inside' => 0,
        ];

        $chapterNode = function (Chapter $c) use ($counts, $topicsByChapter, $topicNode): array {
            $kids = array_values(($topicsByChapter->get($c->id) ?? collect())->map($topicNode)->all());

            return [
                'k' => 'h'.$c->id, 'type' => 'chapter', 'id' => $c->id, 'name' => $c->label(),
                'pdfs' => $counts['chapter'][$c->id] ?? 0, 'on' => $c->is_active,
                'kids' => $kids, 'inside' => count($kids),
            ];
        };

        $subjectNode = function (Subject $s) use ($counts, $chaptersBySubject, $chapterNode, $chapterCounts, $loadFor): array {
            $loaded = in_array($s->id, $loadFor, true);

            return [
                'k' => 's'.$s->id, 'type' => 'subject', 'id' => $s->id, 'name' => $s->name,
                'pdfs' => $counts['subject'][$s->id] ?? 0, 'on' => $s->is_active, 'subject' => $s,
                'kids' => $loaded ? array_values(($chaptersBySubject->get($s->id) ?? collect())->map($chapterNode)->all()) : [],
                'inside' => $chapterCounts[$s->id] ?? 0,
                'loaded' => $loaded,
            ];
        };

        if ($general) {
            return array_values($subjects->map($subjectNode)->all());
        }

        $subjectsByClass = $subjects->groupBy('sc_class_id');

        return array_values(ElibraryClass::query()->ordered()->get()->map(function (ElibraryClass $class) use ($subjectsByClass, $subjectNode) {
            $kids = array_values(($subjectsByClass->get($class->id) ?? collect())->map($subjectNode)->all());

            return [
                'k' => 'c'.$class->id, 'type' => 'class', 'id' => $class->id, 'name' => $class->name,
                'pdfs' => array_sum(array_column($kids, 'pdfs')), 'on' => $class->is_active,
                'kids' => $kids, 'inside' => count($kids),
            ];
        })->all());
    }

    /**
     * The subjects of one tab with a chapter or topic whose name has these
     * words - for the tree's search, so their chapters can be loaded.
     *
     * @return list<int>
     */
    public function subjectsMatching(bool $general, string $words, int $limit = 20): array
    {
        $words = trim($words);

        if (mb_strlen($words) < 2) {
            return [];
        }

        $like = '%'.addcslashes($words, '%_\\').'%';
        $tab = fn (Builder $q) => $q->whereIn('subject_id', Subject::query()
            ->when($general, fn (Builder $s) => $s->general(), fn (Builder $s) => $s->classSubjects())
            ->select('id'));

        $byChapter = Chapter::query()->tap($tab)->where('name', 'like', $like)->limit($limit)->pluck('subject_id');
        $byTopic = Chapter::query()->tap($tab)
            ->whereIn('id', Topic::query()->where('name', 'like', $like)->select('chapter_id'))
            ->limit($limit)
            ->pluck('subject_id');

        return array_values(array_slice(array_unique(array_map('intval', $byChapter->merge($byTopic)->all())), 0, $limit));
    }
}
