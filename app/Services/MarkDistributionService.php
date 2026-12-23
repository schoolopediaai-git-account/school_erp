<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ExamSubject;
use App\Models\SchoolClass;
use App\Support\Exams\MarkPatterns;
use App\Support\Lookups\LookupBackfill;
use App\Support\Lookups\LookupCatalogue;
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
 *   - **a class whose marks are being entered is not re-weighted** - its
 *     marks would be left on parts that no longer exist;
 *   - **a part is a type from the school's list** (Settings -> Lists -> Marks
 *     distribution types, `part_id`): its name is the part's title, and the
 *     type says whether it is the exam paper, a practical or class work;
 *   - **changing a class's parts keeps its subjects' own numbers** wherever the
 *     part survives: matched by id for the class being changed, by type for
 *     classes it is saved or copied to.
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

    /**
     * Which exams take a part's marks from other exams (All's PT from PT-1,
     * PT-2, PT-3): exam id => its parts brought in, each with the exams it
     * takes from. A part is one across the exam's classes - the same type
     * (part_id), or the same name - and takes from every exam any of its
     * classes takes from.
     *
     * @param  Collection<int, Exam>  $exams
     * @return array<int, list<array{key: string, title: string, marks: int, best_of: ?int, typed_in_part: bool, classes: list<int>, from: list<int>}>>
     */
    public function takenFrom(Collection $exams): array
    {
        $out = [];

        $parts = ExamComponent::query()
            ->whereIn('exam_id', $exams->pluck('id'))
            ->where('source', ExamComponent::CARRIED)
            ->ordered()
            ->get();

        foreach ($parts->groupBy('exam_id') as $examId => $own) {
            foreach ($own->groupBy(fn (ExamComponent $part) => self::partKey($part)) as $key => $same) {
                $first = $same->first();

                $out[(int) $examId][] = [
                    'key' => (string) $key,
                    'title' => (string) $first->title,
                    'marks' => (int) $first->marks,
                    'best_of' => $first->best_of,
                    'typed_in_part' => $same->contains(fn (ExamComponent $part) => $part->typesTestsHere()),
                    'classes' => $same->pluck('school_class_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
                    'from' => $same->flatMap(fn (ExamComponent $part) => array_map('intval', $part->carried_from ?? []))->unique()->values()->all(),
                ];
            }
        }

        return $out;
    }

    /**
     * Tick one more exam into a part brought in from other exams, in every
     * class of the part that also sits it - "Add a test" under PT on Exams.
     *
     * @return int how many classes take from it now
     */
    public function addSource(Exam $exam, string $key, Exam $source): int
    {
        $parts = ExamComponent::query()
            ->where('exam_id', $exam->id)
            ->where('source', ExamComponent::CARRIED)
            ->get()
            ->filter(fn (ExamComponent $part) => self::partKey($part) === $key);

        if ($parts->isEmpty()) {
            throw new DomainRefusal(__('That part of :exam no longer takes marks from other exams.', ['exam' => $exam->name]));
        }

        $sits = $source->classes()->pluck('school_classes.id')->map(fn ($id) => (int) $id)->all();
        $added = 0;

        DB::transaction(function () use ($parts, $sits, $source, &$added) {
            foreach ($parts as $part) {
                $from = array_map('intval', $part->carried_from ?? []);

                if (! in_array((int) $part->school_class_id, $sits, true) || in_array($source->id, $from, true)) {
                    continue;
                }

                $part->update(['carried_from' => [...$from, $source->id]]);
                $added++;
            }
        });

        return $added;
    }

    /**
     * A part only some subjects of a class have (IT's Theory and Practical):
     * the class's part of that type, or a new one worth 0 at the end of the
     * class's split - 0, so every other subject is marked as before. Each
     * subject that has it says its own marks (ExamService::saveSubjectSplit).
     * Nothing already in the split changes, so it is safe with marks entered.
     */
    public function subjectPart(Exam $exam, SchoolClass $class, string $code): ExamComponent
    {
        $partId = $this->catalogue()->find('mark_part', $code)
            ?? throw DomainRefusal::forField('code', __('Pick a part from the list of marks distribution types.'));

        $parts = $this->components($exam, $class);

        if ($own = $parts->firstWhere('part_id', $partId)) {
            return $own;
        }

        $typed = $this->catalogue()->mapsTo('mark_part', $code);
        $first = $parts->first();

        return ExamComponent::create([
            'exam_id' => $exam->id,
            'school_class_id' => $class->id,
            'sequence' => (int) $parts->max('sequence') + 1,
            'part_id' => $partId,
            'title' => (string) $this->catalogue()->label($partId),
            'source' => in_array($typed, [ExamComponent::WRITTEN, ExamComponent::PRACTICAL], true) ? $typed : ExamComponent::INTERNAL,
            'marks' => 0,
            'pattern' => $first?->pattern,
        ]);
    }

    /**
     * Take away a class's parts worth 0 that no subject has any more and
     * nobody has marks in - left behind when a subject goes back to the
     * class's split.
     */
    public function dropUnusedSubjectParts(Exam $exam, SchoolClass $class): void
    {
        $parts = $this->components($exam, $class)->where('marks', 0)->where('source', '!=', ExamComponent::CARRIED);

        if ($parts->isEmpty()) {
            return;
        }

        $papers = ExamSubject::query()->where('exam_id', $exam->id)->where('school_class_id', $class->id)->get();

        foreach ($parts as $part) {
            $used = $papers->contains(fn (ExamSubject $paper) => (int) (($paper->marks ?? [])[$part->id] ?? 0) > 0)
                || DB::table('exam_marks')->where('exam_component_id', $part->id)->exists();

            if (! $used) {
                $part->delete();
            }
        }
    }

    /** One part across an exam's classes: its type, or its name. */
    private static function partKey(ExamComponent $part): string
    {
        return $part->part_id ? 'p'.$part->part_id : 't'.mb_strtolower($part->title);
    }

    /** @return Collection<int, Collection<int, ExamComponent>> keyed by class id */
    public function forExam(Exam $exam): Collection
    {
        return ExamComponent::query()->where('exam_id', $exam->id)->ordered()->get()->groupBy('school_class_id');
    }

    /** Passed as $passMarks: leave each class's pass marks as they are. */
    public const KEEP_PASS = '__keep__';

    /**
     * Set every ticked class's distribution to these parts - and its pass
     * marks, a whole number of the total ("33" of 100), or blank for none.
     *
     * @param  list<int|string>  $classIds
     * @param  array<int, array<string, mixed>>  $rows  part, title, source, marks, from, best_of, typed_in_part, id
     * @return int how many classes were set
     */
    public function save(Exam $exam, array $classIds, array $rows, ?string $pattern = null, mixed $passMarks = self::KEEP_PASS): int
    {
        $classes = $exam->classes()
            ->whereIn('school_classes.id', array_map('intval', $classIds))
            ->ordered()
            ->get();

        if ($classes->isEmpty()) {
            throw DomainRefusal::forField('classes', __('Tick the classes this distribution is for.'));
        }

        $this->assertNoMarks($exam, $classes);

        $parts = $this->validParts($exam, $classes, $rows);
        $pattern = MarkPatterns::find($pattern) ? $pattern : null;
        $pass = $passMarks === self::KEEP_PASS
            ? self::KEEP_PASS
            : $this->validPass($passMarks, (int) array_sum(array_column($parts, 'marks')));

        DB::transaction(function () use ($exam, $classes, $parts, $pattern, $pass) {
            // A part named but not picked from the list is linked to the
            // type of that name - made the school's own if there is none.
            foreach ($parts as $i => $part) {
                $parts[$i]['part_id'] ??= $this->partFor($exam, $part['title'], $part['source']);
            }

            foreach ($classes as $class) {
                $existing = $this->components($exam, $class);
                $kept = [];

                foreach ($parts as $i => $part) {
                    // The same part in each class is the same type - by id,
                    // never by how its name happens to be spelt.
                    $match = ($part['id'] ? $existing->firstWhere('id', $part['id']) : null)
                        ?? $existing->first(fn (ExamComponent $c) => $c->part_id !== null && $c->part_id === $part['part_id'])
                        ?? $existing->first(fn (ExamComponent $c) => $c->part_id === null && mb_strtolower($c->title) === mb_strtolower($part['title']));

                    if ($match && in_array($match->id, $kept, true)) {
                        $match = null;
                    }

                    $attributes = [
                        'sequence' => $i + 1,
                        'part_id' => $part['part_id'],
                        'title' => $part['title'],
                        'source' => $part['source'],
                        'marks' => $part['marks'],
                        'carried_from' => $part['carried_from'],
                        'best_of' => $part['best_of'],
                        'typed_in_part' => $part['typed_in_part'],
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

                if ($pass !== self::KEEP_PASS) {
                    $this->setPass($exam, $class, $pass);
                }
            }
        });

        return $classes->count();
    }

    /**
     * The marks it takes to pass this exam in this class - a whole number of
     * its marks distribution's total - or null for none.
     */
    public function passMarks(Exam|int $exam, SchoolClass|int $class): ?int
    {
        $pass = DB::table('exam_classes')
            ->where('exam_id', $exam instanceof Exam ? $exam->id : $exam)
            ->where('school_class_id', $class instanceof SchoolClass ? $class->id : $class)
            ->value('pass_marks');

        return $pass === null ? null : (int) $pass;
    }

    /** Blank is none; otherwise a whole number from 1 to the total. */
    private function validPass(mixed $value, int $total): ?int
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (! ctype_digit($value) || (int) $value < 1) {
            throw DomainRefusal::forField('passMarks', __('Pass marks are a whole number, like 33 — or blank for no pass mark.'));
        }

        if ((int) $value > $total) {
            throw DomainRefusal::forField('passMarks', __('Pass marks cannot be more than the total, :total.', ['total' => $total]));
        }

        return (int) $value;
    }

    private function setPass(Exam $exam, SchoolClass $class, ?int $pass): void
    {
        DB::table('exam_classes')
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->update(['pass_marks' => $pass]);
    }

    /**
     * The marks distribution type of this name, for a part that came without
     * one: a built-in or the school's own value of that name, else a new
     * value of the school's own, counted the way the part is.
     */
    private function partFor(Exam $exam, string $title, string $source): int
    {
        $id = LookupBackfill::idFor('mark_part', $title, (int) $exam->school_id);

        DB::table('lookups')->where('id', $id)->whereNull('maps_to')->update([
            'maps_to' => in_array($source, [ExamComponent::WRITTEN, ExamComponent::PRACTICAL], true) ? $source : ExamComponent::INTERNAL,
        ]);

        $this->catalogue()->forget();

        return $id;
    }

    private function catalogue(): LookupCatalogue
    {
        return app(LookupCatalogue::class);
    }

    /** Take a class's distribution away, and its subjects' own numbers with it. */
    public function clear(Exam $exam, SchoolClass $class): void
    {
        $this->assertNoMarks($exam, $class);

        DB::transaction(function () use ($exam, $class) {
            $ids = $this->components($exam, $class)->pluck('id')->all();
            ExamComponent::query()->whereKey($ids)->delete();
            $this->forgetOwnMarks($exam, $class, $ids);
            $this->setPass($exam, $class, null);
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
            'part' => $this->catalogue()->code($part->part_id),
            'title' => $part->title,
            'source' => $part->source,
            'marks' => (string) $part->marks,
            'from' => $part->carried_from ?? [],
            'best_of' => $part->best_of ? (string) $part->best_of : '',
            'typed_in_part' => $part->typesTestsHere(),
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
                // Exams set before kinds stopped being asked still have one;
                // an exam added since has none to match, so every earlier
                // exam is offered and the ones that do not belong unticked.
                $earlier = $this->earlierExams($exam, $part['from_kind'] ?? null, $classes);
                $earlier = $earlier->isEmpty() ? $this->earlierExams($exam, null, $classes) : $earlier;
                $from = $earlier->map(fn ($id) => (string) $id)->all();
                $bestOf = isset($part['best_of']) && $part['best_of'] < count($from) ? (string) $part['best_of'] : '';
            }

            return [
                'id' => null,
                'title' => __($part['title']),
                'source' => $part['source'],
                'marks' => (string) $part['marks'],
                'from' => $from,
                'best_of' => $bestOf,
                'typed_in_part' => false,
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

        return $exam->classes()->withPivot('pass_marks')->ordered()->get()->map(function (SchoolClass $class) use ($all, $own) {
            $parts = $all->get($class->id, collect());

            return [
                'class' => $class,
                'parts' => $parts,
                'total' => (int) $parts->sum('marks'),
                'pass' => $class->pivot?->pass_marks !== null ? (int) $class->pivot->pass_marks : null,
                'own' => (int) $own->get($class->id, 0),
            ];
        });
    }

    // ============================================================== guards

    /**
     * A class whose marks are already being entered keeps its parts: changing
     * them would leave those marks on parts that no longer exist. This took
     * the place of "the date sheet is out" when publishing went (owner,
     * 2026-09-23).
     *
     * @param  Collection<int, SchoolClass>|SchoolClass  $classes
     */
    private function assertNoMarks(Exam $exam, Collection|SchoolClass $classes): void
    {
        $classes = $classes instanceof SchoolClass ? collect([$classes]) : $classes;
        $marked = $this->markedClassIds($exam);

        $hit = $classes->first(fn (SchoolClass $class) => in_array($class->id, $marked, true));

        if ($hit) {
            throw DomainRefusal::forField('classes', __('Marks are already entered for :class in :exam, so its marks distribution stays as it is.', ['class' => $hit->name, 'exam' => $exam->name]));
        }
    }

    /** @return list<int> the classes of an exam that have marks entered */
    public function markedClassIds(Exam $exam): array
    {
        return array_values(array_unique(array_merge(
            DB::table('exam_marks')->where('exam_id', $exam->id)->distinct()->pluck('school_class_id')->map(fn ($id) => (int) $id)->all(),
            DB::table('exam_grades')->where('exam_id', $exam->id)->distinct()->pluck('school_class_id')->map(fn ($id) => (int) $id)->all(),
        )));
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array{id: ?int, title: string, source: string, marks: int, carried_from: ?list<int>, best_of: ?int, typed_in_part: bool}>
     */
    private function validParts(Exam $exam, Collection $classes, array $rows): array
    {
        // A row left completely empty is not a part - it is a row nobody used.
        $rows = array_filter($rows, fn ($row) => trim((string) ($row['part'] ?? '')) !== ''
            || trim((string) ($row['title'] ?? '')) !== ''
            || trim((string) ($row['marks'] ?? '')) !== '');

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
            // The part's type, from Settings -> Lists -> Marks distribution
            // types: its name is the part's title and it says how the part
            // is counted. A caller that sends only a name (a pattern, a copy
            // of an older split) is linked to the type of that name.
            $code = trim((string) ($row['part'] ?? ''));
            $partId = null;

            if ($code !== '') {
                $partId = $this->catalogue()->find('mark_part', $code);

                if ($partId === null) {
                    throw DomainRefusal::forField("rows.{$i}.part", __('Pick part :n from the list of marks distribution types.', ['n' => $i + 1]));
                }

                $title = (string) $this->catalogue()->label($partId);
            } else {
                $title = trim((string) ($row['title'] ?? ''));
            }

            if ($title === '') {
                throw DomainRefusal::forField("rows.{$i}.part", __('Pick a type for part :n — Periodic test, Notebook.', ['n' => $i + 1]));
            }

            if (mb_strlen($title) > 60) {
                throw DomainRefusal::forField("rows.{$i}.title", __('Keep a part’s name under 60 letters.'));
            }

            if (isset($seen[mb_strtolower($title)])) {
                throw DomainRefusal::forField($code !== '' ? "rows.{$i}.part" : "rows.{$i}.title", __(':title is in the list twice.', ['title' => $title]));
            }

            $seen[mb_strtolower($title)] = true;

            // A part brought in from other exams stays that; otherwise a
            // typed part is counted the way its type says.
            $given = in_array($row['source'] ?? null, ExamComponent::SOURCES, true) ? $row['source'] : null;
            $typed = $code !== '' ? $this->catalogue()->mapsTo('mark_part', $code) : null;

            $source = match (true) {
                $given === ExamComponent::CARRIED, $typed === ExamComponent::CARRIED => ExamComponent::CARRIED,
                in_array($typed, [ExamComponent::WRITTEN, ExamComponent::PRACTICAL, ExamComponent::INTERNAL], true) => $typed,
                $code !== '' => ExamComponent::INTERNAL,
                default => $given ?? ExamComponent::WRITTEN,
            };
            $marks = trim((string) ($row['marks'] ?? ''));

            // 0: a part only the subjects that set their own marks have (IT's
            // Theory and Practical beside the class's Annual exam) - set on
            // Exam subjects. A part from other exams is always worth something.
            if (! ctype_digit($marks) || (int) $marks > 999 || ((int) $marks === 0 && $source === ExamComponent::CARRIED)) {
                throw DomainRefusal::forField("rows.{$i}.marks", __(':title needs its marks — a whole number from 1 to 999, or 0 for a part only some subjects have.', ['title' => $title]));
            }

            if ($source === ExamComponent::WRITTEN && (int) $marks > 0 && ++$written > 1) {
                throw DomainRefusal::forField($code !== '' ? "rows.{$i}.part" : "rows.{$i}.source", $code !== ''
                    ? __('Only one part can be the exam paper — it is the one the date sheet dates. :title is counted as the exam paper too; change it to class work under Settings → Lists → Marks distribution types, or pick another.', ['title' => $title])
                    : __('Only one part can be the exam paper — it is the one the date sheet dates. Make :title a practical or class work.', ['title' => $title]));
            }

            $from = null;
            $bestOf = null;
            // "Tests' marks are typed in this part": only a part brought in
            // from tests can say so (ExamService::typedElsewhere).
            $typedInPart = false;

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
                $typedInPart = filter_var($row['typed_in_part'] ?? false, FILTER_VALIDATE_BOOLEAN);
            }

            $total += (int) $marks;

            $parts[] = [
                'id' => ((int) ($row['id'] ?? 0)) ?: null,
                'part_id' => $partId,
                'title' => $title,
                'source' => $source,
                'marks' => (int) $marks,
                'carried_from' => $from,
                'best_of' => $bestOf,
                'typed_in_part' => $typedInPart,
            ];
        }

        if ($total > 999) {
            throw DomainRefusal::forField('rows', __('The parts add up to :total — a result is out of at most 999.', ['total' => $total]));
        }

        if ($total === 0) {
            throw DomainRefusal::forField('rows', __('At least one part needs marks — 0 is only for a part some subjects have.'));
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
            // Earlier by its date sheet; without one yet, earlier by being
            // added first.
            ->when(
                $exam->starts_on,
                fn ($q) => $q->whereDate('starts_on', '<=', $exam->starts_on->toDateString()),
                fn ($q) => $q->where('id', '<', $exam->id),
            )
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
