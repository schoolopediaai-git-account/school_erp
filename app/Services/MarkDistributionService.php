<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamSubject;
use App\Models\SchoolClass;
use App\Support\Exams\MarkPatterns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Marks distribution (M11-02): what each class's result in an exam is made
 * of - "Periodic test 10 + Notebook 5 + Subject enrichment 5 + Term exam 80".
 *
 * The one writer of `exam_components`, and of the per-subject numbers that
 * hang off them when a part goes. The rules that live here:
 *
 *   - **a distribution is parts that add up.** Each named once, each out of a
 *     whole number, together at most 999; at most one written paper, because
 *     that is the paper the date sheet dates;
 *   - **a part brought in from other exams names them**, and every class it is
 *     set for sits every one of them - a Class VI result cannot average a test
 *     Class VI never sat;
 *   - **a date sheet that is out is not re-weighted** - back to draft first;
 *   - **changing a class's parts keeps its subjects' own numbers** wherever the
 *     part survives: matched by id for the class being changed, by title for
 *     classes it is copied to.
 *
 * Patterns are only a way to fill the form (MarkPatterns). What is saved is
 * what the school saved; nothing reads the board's name.
 */
class MarkDistributionService
{
    /** @return Collection<int, ExamComponent> one class's parts, in result order */
    public function components(Exam $exam, SchoolClass|int $class): Collection
    {
        return ExamComponent::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class instanceof SchoolClass ? $class->id : $class)
            ->ordered()
            ->get();
    }

    /** @return Collection<int, Collection<int, ExamComponent>> keyed by class id */
    public function forExam(Exam $exam): Collection
    {
        return ExamComponent::query()->where('exam_id', $exam->id)->ordered()->get()->groupBy('school_class_id');
    }

    /**
     * Set every ticked class's distribution to these parts.
     *
     * @param  list<int|string>  $classIds
     * @param  array<int, array<string, mixed>>  $rows  title, source, marks, from, best_of, id
     * @return int how many classes were set
     */
    public function save(Exam $exam, array $classIds, array $rows, ?string $pattern = null): int
    {
        $this->assertDraft($exam);

        $classes = $exam->classes()
            ->whereIn('school_classes.id', array_map('intval', $classIds))
            ->ordered()
            ->get();

        if ($classes->isEmpty()) {
            throw DomainRefusal::forField('classes', __('Tick the classes this distribution is for.'));
        }

        $parts = $this->validParts($exam, $classes, $rows);
        $pattern = MarkPatterns::find($pattern) ? $pattern : null;

        DB::transaction(function () use ($exam, $classes, $parts, $pattern) {
            foreach ($classes as $class) {
                $existing = $this->components($exam, $class);
                $kept = [];

                foreach ($parts as $i => $part) {
                    $match = ($part['id'] ? $existing->firstWhere('id', $part['id']) : null)
                        ?? $existing->first(fn (ExamComponent $c) => mb_strtolower($c->title) === mb_strtolower($part['title']));

                    if ($match && in_array($match->id, $kept, true)) {
                        $match = null;
                    }

                    $attributes = [
                        'sequence' => $i + 1,
                        'title' => $part['title'],
                        'source' => $part['source'],
                        'marks' => $part['marks'],
                        'carried_from' => $part['carried_from'],
                        'best_of' => $part['best_of'],
                        'pattern' => $pattern,
                    ];

                    if ($match) {
                        $match->update($attributes);
                        $kept[] = $match->id;
                    } else {
                        $kept[] = ExamComponent::create($attributes + [
                            'exam_id' => $exam->id,
                            'school_class_id' => $class->id,
                        ])->id;
                    }
                }

                $gone = $existing->pluck('id')->diff($kept)->values()->all();

                if ($gone !== []) {
                    ExamComponent::query()->whereKey($gone)->delete();
                    $this->forgetOwnMarks($exam, $class, $gone);
                }
            }
        });

        return $classes->count();
    }

    /** Take a class's distribution away, and its subjects' own numbers with it. */
    public function clear(Exam $exam, SchoolClass $class): void
    {
        $this->assertDraft($exam);

        DB::transaction(function () use ($exam, $class) {
            $ids = $this->components($exam, $class)->pluck('id')->all();
            ExamComponent::query()->whereKey($ids)->delete();
            $this->forgetOwnMarks($exam, $class, $ids);
        });
    }

    /**
     * Give other classes the same distribution as this one. Their subjects keep
     * their own numbers for any part with the same name.
     *
     * @param  list<int|string>  $classIds
     * @return int how many classes were set
     */
    public function copyTo(Exam $exam, SchoolClass $from, array $classIds): int
    {
        $parts = $this->components($exam, $from);

        if ($parts->isEmpty()) {
            throw new DomainRefusal(__(':class has no marks distribution to copy yet.', ['class' => $from->name]));
        }

        $ids = array_values(array_diff(array_map('intval', $classIds), [$from->id]));

        if ($ids === []) {
            throw DomainRefusal::forField('classes', __('Tick the classes to copy to.'));
        }

        $rows = $parts->map(fn (ExamComponent $part) => [
            'title' => $part->title,
            'source' => $part->source,
            'marks' => (string) $part->marks,
            'from' => $part->carried_from ?? [],
            'best_of' => $part->best_of ? (string) $part->best_of : '',
        ])->all();

        return $this->save($exam, $ids, $rows, $parts->first()->pattern);
    }

    /**
     * A pattern's parts as form rows, with the exams a "from other exams" part
     * would come from already ticked: earlier exams of the pattern's kind, in
     * the same term, that every one of these classes sits.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return list<array<string, mixed>>
     */
    public function patternRows(Exam $exam, string $key, Collection $classes): array
    {
        $pattern = MarkPatterns::find($key) ?? throw new DomainRefusal(__('Choose a pattern to start from.'));

        return collect($pattern['components'])->map(function (array $part) use ($exam, $classes) {
            $from = [];
            $bestOf = '';

            if ($part['source'] === ExamComponent::CARRIED) {
                $from = $this->earlierExams($exam, $part['from_kind'] ?? null, $classes)->map(fn ($id) => (string) $id)->all();
                $bestOf = isset($part['best_of']) && $part['best_of'] < count($from) ? (string) $part['best_of'] : '';
            }

            return [
                'id' => null,
                'title' => __($part['title']),
                'source' => $part['source'],
                'marks' => (string) $part['marks'],
                'from' => $from,
                'best_of' => $bestOf,
            ];
        })->all();
    }

    /**
     * For each class that sits the exam: its parts, what they total, and how
     * many of its subjects have numbers of their own.
     *
     * @return Collection<int, array{class: SchoolClass, parts: Collection<int, ExamComponent>, total: int, own: int}>
     */
    public function overview(Exam $exam): Collection
    {
        $all = $this->forExam($exam);

        $own = ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->whereNotNull('marks')
            ->get(['school_class_id', 'marks'])
            ->filter(fn (ExamSubject $paper) => $paper->hasOwnMarks())
            ->countBy(fn (ExamSubject $paper) => $paper->school_class_id);

        return $exam->classes()->ordered()->get()->map(function (SchoolClass $class) use ($all, $own) {
            $parts = $all->get($class->id, collect());

            return [
                'class' => $class,
                'parts' => $parts,
                'total' => (int) $parts->sum('marks'),
                'own' => (int) $own->get($class->id, 0),
            ];
        });
    }

    // ============================================================== guards

    private function assertDraft(Exam $exam): void
    {
        if ($exam->isPublished()) {
            throw new DomainRefusal(__('The date sheet for :exam is out. Take it back to draft on Exams to change how it is marked.', ['exam' => $exam->name]));
        }
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array{id: ?int, title: string, source: string, marks: int, carried_from: ?list<int>, best_of: ?int}>
     */
    private function validParts(Exam $exam, Collection $classes, array $rows): array
    {
        // A row left completely empty is not a part - it is a row nobody used.
        $rows = array_filter($rows, fn ($row) => trim((string) ($row['title'] ?? '')) !== '' || trim((string) ($row['marks'] ?? '')) !== '');

        if ($rows === []) {
            throw DomainRefusal::forField('rows', __('Add at least one part — a written paper out of 100, say.'));
        }

        if (count($rows) > 12) {
            throw DomainRefusal::forField('rows', __('A result has at most 12 parts.'));
        }

        $others = Exam::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->whereKeyNot($exam->id)
            ->with('classes')
            ->get()
            ->keyBy('id');

        $seen = [];
        $written = 0;
        $total = 0;
        $parts = [];

        foreach ($rows as $i => $row) {
            $title = trim((string) ($row['title'] ?? ''));

            if ($title === '') {
                throw DomainRefusal::forField("rows.{$i}.title", __('Part :n needs a name — Periodic test, Notebook.', ['n' => $i + 1]));
            }

            if (mb_strlen($title) > 60) {
                throw DomainRefusal::forField("rows.{$i}.title", __('Keep a part’s name under 60 letters.'));
            }

            if (isset($seen[mb_strtolower($title)])) {
                throw DomainRefusal::forField("rows.{$i}.title", __(':title is in the list twice.', ['title' => $title]));
            }

            $seen[mb_strtolower($title)] = true;

            $source = in_array($row['source'] ?? null, ExamComponent::SOURCES, true) ? $row['source'] : ExamComponent::WRITTEN;
            $marks = trim((string) ($row['marks'] ?? ''));

            if (! ctype_digit($marks) || (int) $marks < 1 || (int) $marks > 999) {
                throw DomainRefusal::forField("rows.{$i}.marks", __(':title needs its marks — a whole number from 1 to 999.', ['title' => $title]));
            }

            if ($source === ExamComponent::WRITTEN && ++$written > 1) {
                throw DomainRefusal::forField("rows.{$i}.source", __('Only one part can be the exam paper — it is the one the date sheet dates. Make :title a practical or class work.', ['title' => $title]));
            }

            $from = null;
            $bestOf = null;

            if ($source === ExamComponent::CARRIED) {
                $picked = collect($row['from'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $others->has($id))->unique()->values();

                if ($picked->isEmpty()) {
                    throw DomainRefusal::forField("rows.{$i}.from", __(':title comes from other exams — tick which ones.', ['title' => $title]));
                }

                foreach ($classes as $class) {
                    foreach ($picked as $id) {
                        if (! $others[$id]->classes->contains('id', $class->id)) {
                            throw DomainRefusal::forField("rows.{$i}.from", __(':class does not sit :exam, so :title cannot come from it.', [
                                'class' => $class->name, 'exam' => $others[$id]->name, 'title' => $title,
                            ]));
                        }
                    }
                }

                $best = trim((string) ($row['best_of'] ?? ''));

                if ($best !== '') {
                    if (! ctype_digit($best) || (int) $best < 1 || (int) $best > $picked->count()) {
                        throw DomainRefusal::forField("rows.{$i}.best_of", trans_choice(
                            '{1}Best of can only be 1 — one exam is ticked.|[2,*]Best of is a number from 1 to :count — the exams ticked.',
                            $picked->count(),
                            ['count' => $picked->count()],
                        ));
                    }

                    // The best 3 of 3 is all of them.
                    $bestOf = (int) $best === $picked->count() ? null : (int) $best;
                }

                $from = $picked->all();
            }

            $total += (int) $marks;

            $parts[] = [
                'id' => ((int) ($row['id'] ?? 0)) ?: null,
                'title' => $title,
                'source' => $source,
                'marks' => (int) $marks,
                'carried_from' => $from,
                'best_of' => $bestOf,
            ];
        }

        if ($total > 999) {
            throw DomainRefusal::forField('rows', __('The parts add up to :total — a result is out of at most 999.', ['total' => $total]));
        }

        return $parts;
    }

    /**
     * Earlier exams of a kind in this exam's term that all these classes sit -
     * null for any kind.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return Collection<int, int>
     */
    public function earlierExams(Exam $exam, ?string $kind, Collection $classes): Collection
    {
        return Exam::query()
            ->where('academic_session_id', $exam->academic_session_id)
            ->whereKeyNot($exam->id)
            ->when($kind, fn ($q) => $q->where('kind', $kind))
            ->whereDate('starts_on', '<=', $exam->starts_on->toDateString())
            ->when($exam->term_id, fn ($q) => $q->where(fn ($w) => $w->whereNull('term_id')->orWhere('term_id', $exam->term_id)))
            ->with('classes')
            ->ordered()
            ->get()
            ->filter(fn (Exam $other) => $classes->every(fn (SchoolClass $class) => $other->classes->contains('id', $class->id)))
            ->pluck('id')
            ->values();
    }

    /** @param  list<int>  $componentIds */
    private function forgetOwnMarks(Exam $exam, SchoolClass $class, array $componentIds): void
    {
        ExamSubject::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->whereNotNull('marks')
            ->get()
            ->each(function (ExamSubject $paper) use ($componentIds) {
                $own = collect($paper->marks)->except($componentIds)->all();
                $paper->update(['marks' => $own ?: null]);
            });
    }
}
