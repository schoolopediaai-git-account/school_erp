<?php

namespace App\Services\Chatbot\Data;

use App\Models\Student;
use App\Models\User;
use App\Services\Chatbot\Access;
use App\Services\Chatbot\Conversation;
use App\Services\Chatbot\Phrases;
use App\Services\Chatbot\StudentFinder;
use App\Support\Access\ParentScope;
use App\Support\Chatbot\ChatReply;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

/**
 * One module's data questions - fees, exams, library... - for the chatbot.
 *
 * A topic lives in Data/Topics/ and is found there by DataTopics, so adding
 * one touches no other file. Each question it declares is answered by the
 * rule engine (its `words`) and offered to the AI as a tool (its
 * `description` and `properties`), and both call answer() as the asking
 * person: a topic reads data only through that person's scope -
 * TeachingScope for staff, ParentScope for a parent, StaffSelfScope for
 * "my" questions - and never writes anything.
 *
 * questions() returns, per question name (unique across all topics, snake
 * case, prefixed by the module: "fee_dues_student"):
 *
 *   label        the question as a person would ask it, shown in "Did you mean"
 *   audience     'staff', 'parent' or 'all'
 *   abilities    any one of these lets a person ask (Abilities::allows); [] = anyone with the chatbot
 *   words        list of word groups: the rule engine picks this question when
 *                the question holds at least one word of EVERY group (canonical
 *                words, or the typed words / phrases); more groups = more specific
 *   examples     English ways of asking, for search, suggestions and AI training
 *   description  what the AI tool does, one or two sentences
 *   properties   JSON-schema properties of the tool input; the shared ones are
 *                class_id, section_id, date, month, name, child_name, student_id
 *                (see DataTopics::PROPERTIES), anything else is the topic's own
 *   required     tool input that must be given (optional)
 */
abstract class Topic
{
    /** @return array<string, array<string, mixed>> */
    abstract public function questions(): array;

    /** Answer one of this topic's questions - already checked against `abilities` and `audience`. */
    abstract public function answer(Ask $ask): ChatReply;

    // ------------------------------------------------------------ replies

    /** @param  list<array{label: string, url: string}|null>  $links */
    protected function answered(Ask $ask, string $text, array $links = []): ChatReply
    {
        return new ChatReply(ChatReply::ANSWERED, Phrases::ENGLISH, $text, links: array_values(array_filter($links)), matchedKey: $ask->key());
    }

    /** @param  list<array{key: string, label: string}>  $suggestions */
    protected function clarify(Ask $ask, string $text, array $suggestions = []): ChatReply
    {
        return new ChatReply(ChatReply::CLARIFY, Phrases::ENGLISH, $text, suggestions: $suggestions, matchedKey: $ask->key());
    }

    protected function denied(Ask $ask, ?string $text = null): ChatReply
    {
        return new ChatReply(ChatReply::DENIED, Phrases::ENGLISH, $text ?? Phrases::get('denied'), matchedKey: $ask->key());
    }

    /**
     * A button to a screen - null when the person may not open it or the
     * route does not exist, so a reply never offers a page the role lacks.
     *
     * @param  array<string, mixed>  $params
     * @return array{label: string, url: string}|null
     */
    protected function link(User $user, string $label, string $route, array $params = [], ?string $ability = null): ?array
    {
        if (! Route::has($route) || ($ability !== null && ! app(Access::class)->allows($user, $ability))) {
            return null;
        }

        return ['label' => $label, 'url' => route($route, $params)];
    }

    /** "Rahul, Bela and 3 more" - lists are cut at chatbot.max_names. */
    protected function names(iterable $names): string
    {
        $names = array_values(array_map('strval', is_array($names) ? $names : iterator_to_array($names, false)));
        $max = (int) config('chatbot.max_names', 30);

        if (count($names) > $max) {
            return implode(', ', array_slice($names, 0, $max)).' and '.(count($names) - $max).' more';
        }

        return implode(', ', $names);
    }

    // ------------------------------------------------------------ people

    /**
     * The one student a staff question names, inside the person's classes:
     * by `student_id` / a picked `student`, else by name. Two or more
     * matches: a "Which one?" reply whose choices carry ?student=<id> plus
     * $keep (other input to carry over, e.g. ['exam_id' => 3]). None: a
     * reply saying so.
     *
     * @param  array<string, scalar>  $keep
     */
    protected function student(Ask $ask, array $keep = []): Student|ChatReply
    {
        $finder = app(StudentFinder::class);
        $id = $ask->int('student_id') ?? $ask->int('student') ?? $ask->slots->studentId;

        if ($id !== null) {
            $student = $finder->allowed($ask->user, $id);

            return $student !== null ? $this->noted($student) : $this->denied($ask);
        }

        // An admission number names the student exactly ("fees due of 889909").
        $numbers = $ask->string('admission_no') !== null ? [mb_strtolower($ask->string('admission_no'))] : $ask->slots->numbers;
        $numbered = $finder->byNumber($ask->user, $numbers);

        if ($numbered->count() === 1) {
            return $this->noted($numbered->first());
        }

        $words = $ask->nameWords();

        if ($words === []) {
            return $this->clarify($ask, Phrases::get('which_student_none'));
        }

        $found = $finder->find($ask->user, $words, $ask->classId(), $ask->sectionId());
        /** @var Collection<int, Student> $students */
        $students = $found['students'];

        if ($students->isEmpty()) {
            return $this->clarify($ask, Phrases::get('student_not_found', Phrases::ENGLISH, ['name' => implode(' ', $words)]));
        }

        if ($students->count() > 1) {
            return $this->clarify(
                $ask,
                Phrases::get('which_student', Phrases::ENGLISH, ['name' => implode(' ', $found['matched'])]),
                $students->take(8)->map(fn (Student $s) => [
                    'key' => $ask->key().'?'.http_build_query(['student' => $s->id] + $keep),
                    'label' => $finder->label($s),
                ])->values()->all(),
            );
        }

        return $this->noted($students->first());
    }

    /** The student this reply is about, so "and his attendance?" means them. */
    private function noted(Student $student): Student
    {
        app(Conversation::class)->noteStudent($student->id);

        return $student;
    }

    /**
     * A parent's own children - one when the question names one of them,
     * else all. Read through ParentScope only, so no other family's child
     * can ever come back.
     *
     * @return Collection<int, Student>
     */
    protected function children(Ask $ask): Collection
    {
        $children = app(ParentScope::class)->onStudents(Student::query(), $ask->user)
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->orderBy('first_name')
            ->get();

        $id = $ask->int('student_id') ?? $ask->int('student') ?? $ask->slots->studentId;

        if ($id !== null) {
            $one = $children->where('id', $id)->values();

            return $one->isNotEmpty() ? $one : $children;
        }

        $words = array_map(fn (string $w) => mb_strtolower($w), $ask->nameWords());
        $named = $children->filter(fn (Student $s) => in_array(mb_strtolower((string) $s->first_name), $words, true))->values();
        $chosen = $named->isNotEmpty() ? $named : $children;

        if ($chosen->count() === 1) {
            $this->noted($chosen->first());
        }

        return $chosen;
    }
}
