<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\ClassTeacher;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Services\AcademicStructureService;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\Chatbot\ParentIntents;
use App\Services\Chatbot\Phrases;
use App\Services\StudentSubjectService;
use App\Services\TeacherAssignmentService;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Collection;

/**
 * Who teaches what, asked in the chat: a section's class teacher, who
 * teaches a subject to a section, a class's subjects, a teacher's own
 * classes - and for a parent, their child's teachers and subjects.
 *
 * Read from TeacherAssignmentService, the rows Academics -> Class teachers
 * sets and the timetable, marks entry and TeachingScope all read. This
 * session's only. Teachers' names only - their phone numbers are the staff
 * questions', not these.
 */
final class Academics extends Topic
{
    private const CLASS_TEACHER = ['class teacher', 'class teachers', 'classteacher', 'class incharge', 'class in charge'];

    private const TEACH = ['teach', 'teache', 'teaches', 'teaching', 'taught'];

    private const CHILD = ['my', 'student', 'son', 'daughter', 'child', 'children', 'kid', 'ward'];

    private const CLASS_WORDS = [
        'class', 'section', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12',
        'ii', 'iii', 'iv', 'v', 'vi', 'vii', 'viii', 'ix', 'x', 'xi', 'xii', 'nursery', 'lkg', 'ukg', 'kg', 'prep',
    ];

    /** Who may read a section's teachers: the Class teachers page, timetable setup, or the routine (it names every period's teacher). */
    private const READS_TEACHERS = ['academics.teachers', 'timetable.setup', 'timetable.view'];

    public function __construct(
        private readonly TeacherAssignmentService $assignments,
        private readonly SchoolContext $context,
    ) {}

    public function questions(): array
    {
        $section = ['class_id' => DataTopics::PROPERTIES['class_id'], 'section_id' => DataTopics::PROPERTIES['section_id']];

        return [
            'academics_class_teacher' => [
                'label' => 'Who is the class teacher of a section',
                'audience' => 'staff',
                'abilities' => self::READS_TEACHERS,
                'words' => [self::CLASS_TEACHER, ['who', 'whom', 'whose', 'which', 'name', 'of', 'for', 'is']],
                'examples' => ['Who is the class teacher of VI A', 'Class teacher of 7 B', 'Which class am I class teacher of'],
                'description' => 'The class teacher of a class-section this session (every section when only the class is given), or the sections the asking teacher is class teacher of.',
                'properties' => $section,
            ],
            // Before academics_subject_teacher and academics_class_subjects:
            // "which subjects do I teach" holds their words as well.
            'academics_my_classes' => [
                'label' => 'My classes and subjects',
                'audience' => 'staff',
                'abilities' => [],
                // "I" / "me" or "my subjects" - never "my" alone: "my class
                // students" and "my son's subject" are other questions.
                'words' => [
                    ['i', 'me', 'my subject', 'my subjects', 'my classes', 'my sections'],
                    [...self::TEACH, 'subject', 'subjects', 'class', 'classes', 'section', 'sections'],
                ],
                'examples' => ['Which classes do I teach', 'My subjects', 'What subjects do I teach this session'],
                'description' => 'The sections the asking teacher is class teacher of, and the subjects they teach in which sections, this session.',
                'properties' => [],
            ],
            'academics_subject_teacher' => [
                'label' => 'Who teaches a subject in a class',
                'audience' => 'staff',
                'abilities' => self::READS_TEACHERS,
                'words' => [self::TEACH, ['who', 'whom', 'which', 'whose']],
                'examples' => ['Who teaches maths in VI A', 'Who teaches English to class 7 B', 'Who teaches which subject in 6 A'],
                'description' => 'Who teaches a subject to a class-section this session; every subject\'s teacher when no subject is named.',
                'properties' => $section + ['subject' => ['type' => 'string', 'description' => 'the subject\'s name as typed, e.g. "maths"; leave out for every subject']],
                'required' => ['class_id'],
            ],
            'academics_class_subjects' => [
                'label' => 'Subjects of a class',
                'audience' => 'staff',
                'abilities' => ['subjects.manage', 'classes.manage', 'academics.teachers', 'academics.optionals', 'timetable.view', 'timetable.setup'],
                // Phrases, not "subject" alone: "subject wise marks of class 6"
                // is a marks question.
                'words' => [
                    ['subjects of', 'subjects in', 'subjects for', 'subject list', 'list of subjects', 'which subjects', 'what subjects', 'all subjects', 'subjects does', 'subjects do', 'subjects are', 'subjects taught'],
                    self::CLASS_WORDS,
                ],
                'examples' => ['Subjects of class VI', 'Which subjects does class 7 study', 'List of subjects in class 10'],
                'description' => 'The subjects a class runs this session, with the optional ones marked and the periods a week.',
                'properties' => ['class_id' => DataTopics::PROPERTIES['class_id']],
                'required' => ['class_id'],
            ],
            'academics_child_teachers' => [
                'label' => 'My child\'s class teacher and teachers',
                'audience' => 'parent',
                'abilities' => [],
                'words' => [['teacher', 'teachers', ...self::TEACH, ...self::CLASS_TEACHER], ['who', 'whom', 'whose', ...self::CHILD]],
                'examples' => ['Who is my child\'s class teacher', 'Who teaches my son', 'Name of my daughter\'s teachers'],
                'description' => 'The class teacher of the parent\'s own child, and who teaches each of the child\'s subjects, this session.',
                'properties' => ['child_name' => DataTopics::PROPERTIES['child_name']],
            ],
            'academics_child_subjects' => [
                'label' => 'My child\'s subjects',
                'audience' => 'parent',
                'abilities' => [],
                // "subjects", not "subject": "homework of my son in maths subject" is homework.
                'words' => [['subjects', 'subject list', 'which subject', 'what subject'], [...self::CHILD, 'which', 'what', 'study', 'studies', 'learn']],
                'examples' => ['My child\'s subjects', 'Which subjects does my son study', 'What subjects does my daughter have'],
                'description' => 'The subjects the parent\'s own child studies this session: the class\'s own and the optional ones chosen.',
                'properties' => ['child_name' => DataTopics::PROPERTIES['child_name']],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'academics_class_teacher' => $this->classTeacher($ask),
            'academics_my_classes' => $this->myClasses($ask),
            'academics_subject_teacher' => $this->subjectTeacher($ask),
            'academics_class_subjects' => $this->classSubjects($ask),
            'academics_child_teachers' => $this->childTeachers($ask),
            default => $this->childSubjects($ask),
        };
    }

    // ------------------------------------------------------------ staff

    private function classTeacher(Ask $ask): ChatReply
    {
        $link = $this->link($ask->user, 'Open class teachers', 'academics.teachers', [], 'academics.teachers');
        $class = $this->schoolClass($ask);

        if ($class === null) {
            if ($this->saysMine($ask)) {
                return $this->myClasses($ask);
            }

            return $this->clarify($ask, 'Which class and section? For example: "class teacher of VI A".');
        }

        $rows = $this->assignments->overview()->filter(fn (array $row) => $row['class']->id === $class->id);
        $sectionId = $ask->sectionId();

        if ($sectionId !== null) {
            $rows = $rows->filter(fn (array $row) => $row['section']?->id === $sectionId);
        }

        if ($rows->isEmpty()) {
            return $this->clarify($ask, 'Class '.$class->code.' has no such section.');
        }

        $lines = $rows->map(fn (array $row) => $this->label($class, $row['section']).': '.($row['class_teacher']?->fullName() ?? 'no class teacher yet'));

        if ($lines->count() === 1) {
            $row = $rows->first();

            return $this->answered($ask, $row['class_teacher']
                ? 'The class teacher of '.$this->label($class, $row['section']).' is '.$row['class_teacher']->fullName().'.'
                : $this->label($class, $row['section']).' has no class teacher yet.', [$link]);
        }

        return $this->answered($ask, 'Class teachers of '.$class->code.':'."\n".$lines->implode("\n"), [$link]);
    }

    private function myClasses(Ask $ask): ChatReply
    {
        $staff = $ask->user->staff;

        if (! $staff instanceof Staff) {
            return $this->answered($ask, 'Your login is not linked to a staff record, so no classes are given to you.');
        }

        $sessionId = $this->context->sessionId();
        $own = ClassTeacher::query()->where('academic_session_id', $sessionId)->where('staff_id', $staff->id)
            ->with(['schoolClass', 'section'])->get()
            ->sortBy(fn (ClassTeacher $r) => [(int) $r->schoolClass?->sequence, (string) $r->section?->name])
            ->map(fn (ClassTeacher $r) => $this->label($r->schoolClass, $r->section))
            ->values();
        $subjects = SubjectTeacher::query()->where('academic_session_id', $sessionId)->where('staff_id', $staff->id)
            ->with(['schoolClass', 'section', 'subject'])->get()
            ->filter(fn (SubjectTeacher $r) => $r->subject !== null && $r->schoolClass !== null)
            // A subject kept for a section that is no longer taught it is not theirs to teach there.
            ->filter(fn (SubjectTeacher $r) => $this->structure()->teaches((int) $r->school_class_id, $r->section_id !== null ? (int) $r->section_id : null, (int) $r->subject_id))
            ->sortBy(fn (SubjectTeacher $r) => [(int) $r->schoolClass?->sequence, (string) $r->section?->name])
            ->groupBy(fn (SubjectTeacher $r) => (string) $r->subject->name)
            ->sortKeys()
            ->map(fn (Collection $rows, string $name) => $name.': '.$rows->map(fn (SubjectTeacher $r) => $this->label($r->schoolClass, $r->section))->unique()->implode(', '));

        $link = $this->link($ask->user, 'Open my week', 'timetable.routine', ['show' => 'teacher', 'for' => $staff->id], 'timetable.view');

        if ($own->isEmpty() && $subjects->isEmpty()) {
            return $this->answered($ask, 'No class or subject is given to you this session. The office sets them on Academics → Class teachers.');
        }

        $lines = [$own->isEmpty() ? 'You are not class teacher of any section.' : 'You are class teacher of '.$own->implode(', ').'.'];

        if ($subjects->isNotEmpty()) {
            $lines[] = 'You teach:';
            array_push($lines, ...$subjects->values()->all());
        }

        return $this->answered($ask, implode("\n", $lines), [$link]);
    }

    private function subjectTeacher(Ask $ask): ChatReply
    {
        $class = $this->schoolClass($ask);

        if ($class === null) {
            return $this->clarify($ask, 'Which class and section? For example: "who teaches maths in VI A".');
        }

        $sections = $class->sections()->wherePivot('is_active', true)->get();
        $sectionId = $ask->sectionId();

        if ($sectionId !== null && ! $sections->contains('id', $sectionId)) {
            return $this->clarify($ask, 'Class '.$class->code.' has no such section.');
        }

        $targets = $sectionId !== null
            ? $sections->where('id', $sectionId)->values()
            : ($sections->isEmpty() ? collect([null]) : $sections);
        $subject = $this->subjectIn($ask, $class);
        $link = $this->link($ask->user, 'Open class teachers', 'academics.teachers', [], 'academics.teachers');

        if ($subject === null && $ask->string('subject') !== null) {
            return $this->answered($ask, 'Class '.$class->code.' has no subject by that name. Ask "subjects of class '.$class->code.'" to see its list.');
        }

        // Every subject of one section: its sheet. Every subject of many
        // sections would be a page, not a chat line - ask which section.
        if ($subject === null && $targets->count() > 1) {
            return $this->clarify($ask, 'Which section of '.$class->code.'?', $targets->map(fn (Section $s) => [
                'key' => $ask->key().'?'.http_build_query(['class_id' => $class->id, 'section_id' => $s->id]),
                'label' => $class->code.' / '.$s->name,
            ])->values()->all());
        }

        if ($subject === null) {
            $section = $targets->first();
            $sheet = $this->assignments->sheet($class, $section)['subjects'];

            if ($sheet->isEmpty()) {
                return $this->answered($ask, $this->label($class, $section).' has no subjects yet.', [$link]);
            }

            return $this->answered($ask, 'Subject teachers of '.$this->label($class, $section).':'."\n"
                .$sheet->map(fn (array $row) => $row['subject']->name.': '.($row['teacher']?->fullName() ?? 'nobody yet'))->implode("\n"), [$link]);
        }

        // Only the sections taught the subject: Biology in XI Science, not XI Arts.
        $taught = $targets->filter(fn (?Section $section) => $section === null || $this->structure()->teaches($class->id, $section->id, $subject->id))->values();

        if ($taught->isEmpty()) {
            return $this->answered($ask, $subject->name.' is not taught in '.($targets->count() === 1 ? $this->label($class, $targets->first()) : $class->code).'.', [$link]);
        }

        $targets = $taught;
        $lines = $targets->map(function (?Section $section) use ($class, $subject) {
            $row = $this->assignments->sheet($class, $section)['subjects']->first(fn (array $r) => $r['subject']->id === $subject->id);

            return [$this->label($class, $section), $row['teacher'] ?? null];
        });

        if ($lines->count() === 1) {
            [$label, $teacher] = $lines->first();

            return $this->answered($ask, $teacher
                ? $teacher->fullName().' teaches '.$subject->name.' in '.$label.'.'
                : 'Nobody is given '.$subject->name.' in '.$label.' yet.', [$link]);
        }

        return $this->answered($ask, $subject->name.' in '.$class->code.':'."\n"
            .$lines->map(fn (array $l) => $l[0].': '.($l[1]?->fullName() ?? 'nobody yet'))->implode("\n"), [$link]);
    }

    private function classSubjects(Ask $ask): ChatReply
    {
        $class = $this->schoolClass($ask);

        if ($class === null) {
            return $this->clarify($ask, 'Which class? For example: "subjects of class VI".');
        }

        $sections = $class->sections()->wherePivot('is_active', true)->get();
        $sectionId = $ask->sectionId();
        $section = $sectionId !== null ? $sections->firstWhere('id', $sectionId) : null;

        if ($sectionId !== null && $section === null) {
            return $this->clarify($ask, 'Class '.$class->code.' has no such section.');
        }

        // One section asked: only what it is taught. The class as a whole:
        // every subject, a section-only one marked with its sections.
        $subjects = $this->subjectsOf($class)
            ->filter(fn (Subject $s) => $section === null || $this->structure()->teaches($class->id, $section->id, $s->id))
            ->values();
        $title = $section ? $this->label($class, $section) : 'Class '.$class->code;
        $link = $this->link($ask->user, 'Open subjects', 'settings.subjects', [], 'subjects.manage');

        if ($subjects->isEmpty()) {
            return $this->answered($ask, $title.' has no subjects yet.', [$link]);
        }

        $lines = $subjects->map(function (Subject $s) use ($class, $section, $sections) {
            $periods = (int) $s->pivot->periods_per_week;
            $only = $section === null ? $this->structure()->sectionIdsFor($class->id, $s->id) : null;
            $notes = array_filter([
                $s->pivot->is_optional ? 'optional'.($s->pivot->option_group ? ' – '.$s->pivot->option_group : '') : null,
                $periods > 0 ? $periods.' period'.($periods === 1 ? '' : 's').' a week' : null,
                $only !== null ? 'only in '.$sections->whereIn('id', $only)->pluck('name')->implode(', ') : null,
            ]);

            return $s->name.($notes !== [] ? ' ('.implode(', ', $notes).')' : '');
        });

        return $this->answered($ask, $title.' has '.$subjects->count().' subject'.($subjects->count() === 1 ? '' : 's').':'."\n".$lines->implode("\n"), [$link]);
    }

    // ------------------------------------------------------------ parents

    private function childTeachers(Ask $ask): ChatReply
    {
        return $this->forChildren($ask, function (Student $child, SchoolClass $class, ?Section $section) {
            $sheet = $this->assignments->sheet($class, $section);
            $studies = app(StudentSubjectService::class)->subjectsFor($child)->pluck('id')->all();
            $lines = [$this->childLabel($child, $class, $section).': class teacher '.($sheet['class_teacher']?->fullName() ?? 'not given yet').'.'];

            foreach ($sheet['subjects'] as $row) {
                if (in_array($row['subject']->id, $studies, true) && $row['teacher'] !== null) {
                    $lines[] = $row['subject']->name.': '.$row['teacher']->fullName();
                }
            }

            return implode("\n", $lines);
        });
    }

    private function childSubjects(Ask $ask): ChatReply
    {
        return $this->forChildren($ask, function (Student $child, SchoolClass $class, ?Section $section) {
            $subjects = app(StudentSubjectService::class)->subjectsFor($child);

            return $subjects->isEmpty()
                ? $this->childLabel($child, $class, $section).' has no subjects set yet.'
                : $this->childLabel($child, $class, $section).' studies '.$subjects->count().' subject'.($subjects->count() === 1 ? '' : 's').': '.$subjects->pluck('name')->implode(', ').'.';
        });
    }

    /**
     * One block per child asked about - only the parent's own (Topic::children,
     * ParentScope) - each in the section the child sits in this session.
     *
     * @param  callable(Student, SchoolClass, ?Section): string  $block
     */
    private function forChildren(Ask $ask, callable $block): ChatReply
    {
        $children = $this->children($ask);

        if ($children->isEmpty()) {
            return $this->answered($ask, ParentIntents::say('no_children', Phrases::ENGLISH));
        }

        return $this->answered($ask, $children->map(function (Student $child) use ($block) {
            $enrollment = $child->currentEnrollment;

            return $enrollment?->schoolClass === null
                ? $child->first_name.' has no class this session.'
                : $block($child, $enrollment->schoolClass, $enrollment->section);
        })->implode("\n\n"));
    }

    // ------------------------------------------------------------ helpers

    private function schoolClass(Ask $ask): ?SchoolClass
    {
        $id = $ask->classId();

        return $id !== null ? SchoolClass::query()->find($id) : null;
    }

    private function structure(): AcademicStructureService
    {
        return app(AcademicStructureService::class);
    }

    /** @return Collection<int, Subject> the class's live subjects, with the pivot - as TeacherAssignmentService lists them */
    private function subjectsOf(SchoolClass $class): Collection
    {
        return $class->subjects()
            ->wherePivot('is_active', true)
            ->where('subjects.is_active', true)
            ->get();
    }

    /** The subject named in the question, among the class's own: by code, or a word of its name. */
    private function subjectIn(Ask $ask, SchoolClass $class): ?Subject
    {
        $typed = $this->subjectWords($ask);

        if ($typed === []) {
            return null;
        }

        $best = null;
        $bestScore = 0;

        foreach ($this->subjectsOf($class) as $subject) {
            $score = 0;
            $code = mb_strtolower((string) $subject->code);
            $words = array_filter(preg_split('/[^a-z0-9]+/u', mb_strtolower((string) $subject->name)) ?: [], fn (string $w) => mb_strlen($w) >= 3);

            foreach ($typed as $t) {
                if ($t === $code) {
                    $score += 3;
                }

                foreach ($words as $w) {
                    if ($t === $w) {
                        $score += 2;
                    } elseif (mb_strlen($t) >= 3 && $this->sharedStart($t, $w) >= min(4, mb_strlen($t))) {
                        $score += 1;
                    }
                }
            }

            if ($score > $bestScore) {
                $best = $subject;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** How many letters two words start with alike: "maths" and "mathematics" share 4. */
    private function sharedStart(string $a, string $b): int
    {
        $n = 0;
        $max = min(mb_strlen($a), mb_strlen($b));

        while ($n < $max && mb_substr($a, $n, 1) === mb_substr($b, $n, 1)) {
            $n++;
        }

        return $n;
    }

    /** @return list<string> the typed words that may be a subject's name */
    private function subjectWords(Ask $ask): array
    {
        $given = $ask->string('subject');
        // A learned way of asking carries no text, only its canonical words.
        $text = mb_strtolower($given ?? (trim($ask->text) !== '' ? $ask->text : implode(' ', $ask->words)));
        $skip = ['who', 'whom', 'which', 'whose', 'teach', 'teaches', 'teaching', 'taught', 'teacher', 'teachers', 'the', 'class', 'section',
            'in', 'to', 'for', 'of', 'is', 'are', 'does', 'do', 'subject', 'subjects', 'each', 'every', 'all', 'what', 'and', 'this', 'session'];
        $sectionNames = Section::query()->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $classWords = SchoolClass::query()->get(['code', 'name'])
            ->flatMap(fn (SchoolClass $c) => preg_split('/[^a-z0-9]+/u', mb_strtolower($c->code.' '.$c->name)) ?: [])->all();

        return array_values(array_filter(
            preg_split('/[^a-z0-9]+/u', $text) ?: [],
            fn (string $w) => $w !== '' && ($given !== null || (mb_strlen($w) >= 2 && ! ctype_digit($w)
                && ! in_array($w, $skip, true) && ! in_array($w, $sectionNames, true) && ! in_array($w, $classWords, true))),
        ));
    }

    private function saysMine(Ask $ask): bool
    {
        $tokens = preg_split('/[^a-z]+/u', mb_strtolower($ask->text.' '.implode(' ', $ask->words))) ?: [];

        return array_intersect(['my', 'i', 'me', 'mine'], $tokens) !== [];
    }

    private function label(?SchoolClass $class, ?Section $section): string
    {
        return (string) $class?->code.($section ? ' / '.$section->name : '');
    }

    private function childLabel(Student $child, SchoolClass $class, ?Section $section): string
    {
        return $child->first_name.' ('.$this->label($class, $section).')';
    }
}
