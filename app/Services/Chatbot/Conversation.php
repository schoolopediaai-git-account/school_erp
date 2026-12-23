<?php

namespace App\Services\Chatbot;

use App\Models\SchoolClass;
use App\Models\Section;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;

/**
 * What this chat has been about so far, so the next question can lean on it
 * the way a person talks: "Fees due of Rahul Sharma?" then "And his
 * attendance?" (the same student) or "What about last month?" (the same
 * question, another month).
 *
 * Kept in the person's own login session - nobody else's chat can reach it -
 * for THIRTY minutes after the last question, and cleared with the chat
 * window's Clear. It holds ids and the last few questions and answers, never
 * more than the chat window itself already shows. Every follow-up is still
 * answered from scratch under the person's permissions: a remembered student
 * is re-checked against their scope like a typed one.
 *
 * After an answer from a data query (docs/design/chatbot-rag-plan.md §9) it
 * also keeps that query - its saved id, or for one never saved its checked
 * SQL - with the slots, the English question, the row count and the ids of
 * the students in a small table, never the rows - so "girls kitni hain?"
 * or "section B?" can follow it, and "his attendance?" mean its student.
 */
final class Conversation
{
    private const SESSION = 'chatbot.conversation';

    private const MINUTES = 30;

    /** How many earlier questions and answers the AI is shown. */
    private const TURNS = 3;

    /** Words that point back at the last student ("his fees", "her father"). */
    private const POINTERS = ['he', 'she', 'him', 'his', 'her', 'hers', 'same', 'this', 'that', 'they', 'them', 'their'];

    /** Words that only join a follow-up to the last question ("and for 6 B?"). */
    private const JOINERS = ['and', 'what', 'about', 'how', 'then', 'for', 'of', 'in', 'on', 'also', 'too', 'only', 'same', 'now', 'ok', 'okay', 'please', 'show', 'tell', 'me', 'is', 'the', 'a', 'an', 'it', 'student', 'child'];

    /**
     * Words that join a follow-up to the last data query when the question
     * starts with them ("aur class 5 mein?", "और कक्षा 5 में?"), per language
     * (docs/design/chatbot-rag-plan.md §9.2). A phrase of two words is two
     * words here. Devanagari ones are matched in the question as typed and
     * in the Roman form QuestionShape reads them in.
     */
    public const QUERY_JOINERS = [
        'en' => ['and', 'what about', 'how about', 'only', 'of them', 'also', 'then', 'now', 'just'],
        'hi-Latn' => ['aur', 'or', 'sirf', 'bas', 'ab', 'inmein', 'unmein', 'inme', 'unme', 'inmen', 'unmen', 'kitne', 'kitni', 'kitna'],
        'hi' => ['और', 'सिर्फ', 'सिर्फ़', 'केवल', 'अब', 'उनमें', 'इनमें', 'कितने', 'कितनी', 'कितना', 'unamen', 'inamen', 'kevala', 'sirpha'],
    ];

    /** Joiners that are only question words: a follow-up only when the question has no subject of its own. */
    private const WEAK_JOINERS = ['kitne', 'kitni', 'kitna', 'कितने', 'कितनी', 'कितना'];

    /** Words that point at a student in the last table ("his attendance?", "uski fees?", "उसकी हाजिरी?"), per language (§9.5). */
    public const QUERY_POINTERS = [
        'en' => ['he', 'she', 'him', 'his', 'her', 'hers', 'this student', 'that student'],
        'hi-Latn' => ['uski', 'uska', 'uske', 'usko', 'iski', 'iska', 'iske', 'isko', 'unki', 'unka', 'unke'],
        'hi' => ['उसकी', 'उसका', 'उसके', 'उसको', 'इसकी', 'इसका', 'इसके', 'उनकी', 'उनका', 'उनके', 'usaki', 'usaka', 'usake', 'isaki', 'isaka', 'isake', 'unaki', 'unaka', 'unake'],
    ];

    /**
     * Canonical words (as the Normalizer reads them) that name what a
     * question is about - a question with one of them is a new question,
     * not a follow-up (§9.2).
     */
    private const SUBJECTS = [
        'student', 'attendance', 'absent', 'present', 'late', 'leave', 'holiday', 'fee', 'due', 'paid', 'collection', 'receipt',
        'staff', 'teacher', 'exam', 'mark', 'result', 'timetable', 'homework', 'library', 'book', 'admission', 'transport',
        'salary', 'payroll', 'class', 'subject', 'parent', 'father', 'mother', 'phone', 'address', 'birthday', 'notice', 'visitor',
    ];

    /** How many students of a table are remembered at most (ids only), for "his attendance?". */
    private const TABLE_STUDENTS = 8;

    /** The student the reply being built is about, set while answering. */
    private ?int $student = null;

    /**
     * The data query the reply being built came from, set while answering
     * (§9.1) - never its rows.
     *
     * @var array<string, mixed>|null
     */
    private ?array $query = null;

    /** @return array<string, mixed> */
    public function current(): array
    {
        $kept = (array) session(self::SESSION, []);

        if (($kept['at'] ?? 0) < now()->subMinutes(self::MINUTES)->getTimestamp()) {
            return [];
        }

        return $kept;
    }

    public function clear(): void
    {
        session()->forget(self::SESSION);
        $this->student = null;
        $this->query = null;
    }

    // ------------------------------------------------------------ the last data query (plan §9)

    /**
     * Called by whatever answered from a data query, so the next question
     * can follow it: the saved query id (or, with none, its checked SQL,
     * datasets, params and summary), the slots it ran with, its English
     * question, its language, the row count and the ids of the students in
     * it (at most TABLE_STUDENTS) - never the rows.
     *
     * @param  array{id?: ?int, sql?: ?string, datasets?: list<string>, params?: array<string, ?string>, summary?: array<string, string>, slots: array<string, mixed>, english: string, language: string, count: int, students?: list<int>}  $query
     */
    public function noteQuery(array $query): void
    {
        $query['slots'] = array_filter((array) ($query['slots'] ?? []), fn ($v) => $v !== null && $v !== '');
        $query['students'] = array_slice(array_values(array_map('intval', (array) ($query['students'] ?? []))), 0, self::TABLE_STUDENTS);

        if (($query['id'] ?? null) !== null) {
            unset($query['sql'], $query['datasets'], $query['params'], $query['summary']);
        }

        $this->query = array_filter($query, fn ($v) => $v !== null);
    }

    /**
     * The last answer's data query, within the thirty minutes.
     *
     * @return array<string, mixed>|null
     */
    public function lastQuery(): ?array
    {
        $query = $this->current()['query'] ?? null;

        return is_array($query) && isset($query['english']) ? $query : null;
    }

    /**
     * Whether this question follows the last data query (§9.2): the last
     * answer came from a query, and the question either starts with a
     * joiner ("aur", "and", "और") or has no subject of its own and says
     * something to change ("girls kitni hain?", "section B?"). A question
     * that names its own subject - "who were absent yesterday?" - is new;
     * so is anything unclear.
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     * @param  array<int, string>  $used
     */
    public function isQueryFollowUp(string $text, array $tokens, array $used, Slots $slots): bool
    {
        if ($this->lastQuery() === null) {
            return false;
        }

        $first = $this->startsWith($text, $tokens, self::QUERY_JOINERS);

        if ($first !== null && ! in_array($first, self::WEAK_JOINERS, true)) {
            return true;
        }

        if ($this->hasSubject($tokens, $used)) {
            return false;
        }

        // No subject: a follow-up only when it says what changes - a slot,
        // a section letter, a count word, a pointer or a question word.
        return $used !== [] || $slots->gender !== null || $slots->class !== null || $slots->date !== null || $slots->month !== null
            || $this->sectionLetter($tokens, $slots) !== null || $first !== null || $this->pointsAtStudent($text, $tokens)
            || in_array('count', array_column($tokens, 'word'), true);
    }

    /**
     * Whether the question is nothing but new slot values and joining words
     * ("aur class 5 mein?", "section B?", "and yesterday?") - so the last
     * query can run again with them, without Claude (§9.3 step 1).
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     * @param  array<int, string>  $used
     */
    public function onlySlots(array $tokens, array $used, Slots $slots): bool
    {
        $joining = $this->joinerWords();
        $said = false;
        $afterSection = false;

        foreach ($tokens as $i => $t) {
            $raw = $t['raw'];
            $section = $afterSection;
            $afterSection = false;

            if (isset($used[$i])) {
                $said = $said || $used[$i] !== '';

                continue;
            }

            if ($t['word'] === 'section' || $raw === 'section') {
                $afterSection = true;

                continue;
            }

            if ($section && preg_match('/^[a-z]$/', $raw) === 1) {
                $said = true;

                continue;
            }

            if ($t['word'] === null || in_array($raw, $joining, true) || (in_array($raw, self::JOINERS, true) && ! in_array($t['word'], self::SUBJECTS, true))) {
                continue;
            }

            return false;
        }

        return $said || $this->sectionLetter($tokens, $slots) !== null;
    }

    /**
     * "section B" said without a class the parser could put it in: the
     * letter, for the last query's class. Null when there is none or the
     * parser already read the section.
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     */
    public function sectionLetter(array $tokens, Slots $slots): ?string
    {
        if ($slots->section !== null) {
            return null;
        }

        foreach ($tokens as $i => $t) {
            $next = $tokens[$i + 1]['raw'] ?? '';

            if (($t['word'] === 'section' || $t['raw'] === 'section') && preg_match('/^[a-z]$/', $next) === 1) {
                return strtoupper($next);
            }
        }

        return null;
    }

    /**
     * Whether the question points at a student of the last table: "his",
     * "uski", "उसकी" (§9.5).
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     */
    public function pointsAtStudent(string $text, array $tokens): bool
    {
        $words = [...$this->wordsOf($text), ...array_column($tokens, 'raw')];

        foreach (self::QUERY_POINTERS as $pointers) {
            foreach ($pointers as $pointer) {
                if (! str_contains($pointer, ' ') && in_array($pointer, $words, true)) {
                    return true;
                }

                if (str_contains($pointer, ' ') && str_contains(' '.implode(' ', $words).' ', ' '.$pointer.' ')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The name words a question has once pointer and joiner words are taken
     * out - "uski" or "inmein" is never a student's name.
     *
     * @param  list<string>  $nameWords
     * @return list<string>
     */
    public function realNameWords(array $nameWords): array
    {
        $not = [...$this->joinerWords(), ...array_merge(...array_values(self::QUERY_POINTERS)), ...self::POINTERS];

        return array_values(array_filter($nameWords, fn (string $w) => ! in_array($w, $not, true)));
    }

    /**
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     * @param  array<int, string>  $used
     */
    private function hasSubject(array $tokens, array $used): bool
    {
        foreach ($tokens as $i => $t) {
            if (! isset($used[$i]) && $t['word'] !== null && in_array($t['word'], self::SUBJECTS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The joiner the question starts with (one or two words), else null.
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     * @param  array<string, list<string>>  $lists
     */
    private function startsWith(string $text, array $tokens, array $lists): ?string
    {
        $typed = $this->wordsOf($text);
        $read = array_column($tokens, 'raw');

        foreach ([$typed, $read] as $words) {
            $one = $words[0] ?? '';
            $two = $one.' '.($words[1] ?? '');

            foreach ($lists as $joiners) {
                foreach ($joiners as $joiner) {
                    if ($joiner === $one || $joiner === $two) {
                        return $joiner;
                    }
                }
            }
        }

        return null;
    }

    /** @return list<string> every single joining word of every language */
    private function joinerWords(): array
    {
        $out = [];

        foreach (self::QUERY_JOINERS as $joiners) {
            foreach ($joiners as $joiner) {
                array_push($out, ...explode(' ', $joiner));
            }
        }

        return array_values(array_unique([...$out, 'se', 'mein', 'me', 'men', 'main', 'में', 'से', 'ka', 'ki', 'ke', 'का', 'की', 'के', 'hain', 'hai', 'है', 'हैं', 'about', 'what', 'how']));
    }

    /**
     * The question's words as typed, lower case, any script.
     *
     * @return list<string>
     */
    private function wordsOf(string $text): array
    {
        return array_values(array_filter(preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($text)) ?: [], fn (string $w) => $w !== ''));
    }

    /** Called by whatever answers about one student, so a follow-up can mean them. */
    public function noteStudent(int $studentId): void
    {
        $this->student = $studentId;
    }

    /**
     * Whether this question points back at the chat so far - a pronoun for
     * the last student, or only follow-on words ("and last month?"). Such a
     * question is not one to keep or replay an AI answer for: it means
     * something different in another chat.
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     */
    public function isFollowUp(array $tokens, array $used, Slots $slots): bool
    {
        $context = $this->current();

        return $context !== [] && ($this->pointsBack($tokens, $slots) || $this->isElliptic($tokens, $used, $slots));
    }

    /**
     * "His attendance": no student named, a pointer word, and the last
     * answer was about one student - that student, re-checked later.
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     */
    public function applyPointer(array $tokens, Slots $slots): bool
    {
        $student = $this->current()['student'] ?? null;

        if ($student === null || ! $this->pointsBack($tokens, $slots)) {
            return false;
        }

        $slots->studentId = (int) $student;
        $slots->nameWords = [];
        $slots->maybeNameWords = [];

        return true;
    }

    /**
     * The last question's key with this one's slots on top - when this
     * question says nothing but a class, a day, a month, a name or a number
     * ("And 6 B?", "What about yesterday?", "And Rohan?"). Null when it says
     * more than that, or there is nothing to follow.
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     * @param  array<int, string>  $used
     * @return array{key: string, params: array<string, string>}|null
     */
    public function ellipsis(array $tokens, array $used, Slots $slots): ?array
    {
        $context = $this->current();
        $key = $context['key'] ?? null;

        if (! is_string($key) || ! $this->isElliptic($tokens, $used, $slots)) {
            return null;
        }

        $named = $slots->nameWords !== [] || $slots->numbers !== [] || $slots->studentId !== null;

        // The rest of the last question carries over unless this one replaced it.
        if ($slots->class === null && isset($context['class'])) {
            $slots->class = SchoolClass::query()->with('sections')->find($context['class']);
            $slots->section = isset($context['section']) && $slots->class ? $slots->class->sections->firstWhere('id', $context['section']) : null;
        }

        if ($slots->date === null && $slots->month === null) {
            $slots->date = isset($context['date']) ? CarbonImmutable::parse($context['date']) : null;
            $slots->month = isset($context['month']) ? array_map('intval', explode('-', $context['month'])) : null;
        }

        if ($slots->fields === []) {
            $slots->fields = (array) ($context['fields'] ?? []);
        }

        if (! $named && isset($context['student'])) {
            $slots->studentId = (int) $context['student'];
        }

        return ['key' => $key, 'params' => array_map('strval', (array) ($context['params'] ?? []))];
    }

    /**
     * After a reply: what it was about, for the next question. A reply that
     * asks back ("Which Rahul?", "Whose details?") keeps the question it asks
     * about, so the answer to it ("Rahul Sharma") is read as that question.
     */
    public function remember(string $question, ChatReply $reply, Slots $slots, array $params = []): void
    {
        $context = $this->current();
        $key = $reply->matchedKey;
        $isData = is_string($key) && str_starts_with($key, 'intent:');

        if ($this->query !== null) {
            // An answer from a data query: what the next question follows.
            // One student in its table is "his" / "uski" next (§9.5).
            $students = (array) ($this->query['students'] ?? []);
            $context = [
                'query' => $this->query,
                'student' => count($students) === 1 ? (int) $students[0] : null,
                'turns' => $context['turns'] ?? [],
            ];
        } elseif ($isData && in_array($reply->outcome, [ChatReply::ANSWERED, ChatReply::CLARIFY], true)) {
            $context = [
                'key' => explode('?', $key, 2)[0],
                'params' => $params,
                'student' => $this->student ?? ($slots->studentId ?? null),
                'class' => $slots->class?->id,
                'section' => $slots->section?->id,
                'date' => $slots->date?->toDateString(),
                'month' => $slots->month ? sprintf('%04d-%02d', $slots->month[0], $slots->month[1]) : null,
                'fields' => $slots->fields,
                'turns' => $context['turns'] ?? [],
            ];
        } elseif ($reply->outcome === ChatReply::ANSWERED) {
            // Another kind of answer came in between: the last one is no
            // longer a query to follow. A question back ("Which one?") keeps it.
            unset($context['query']);
        }

        $turns = (array) ($context['turns'] ?? []);
        // Never the reply's text: it may hold names and figures read from the
        // school's data, and the transcript goes to Claude (owner, 2026-11-28:
        // rows never go to Claude). Only what kind of answer it was.
        $turns[] = ['q' => mb_substr($question, 0, 300), 'a' => $this->kindOf($reply)];
        $context['turns'] = array_slice($turns, -self::TURNS);
        $context['at'] = now()->getTimestamp();

        session([self::SESSION => array_filter($context, fn ($v) => $v !== null)]);
        $this->student = null;
        $this->query = null;
    }

    /**
     * The last few questions and answers, as the AI reads them before the
     * new question - so it can tell what "his" or "and last month" means.
     */
    public function transcript(): string
    {
        $lines = [];

        foreach ((array) ($this->current()['turns'] ?? []) as $turn) {
            $lines[] = 'Person: '.$turn['q'];
            $lines[] = 'Assistant: '.$turn['a'];
        }

        return implode("\n", $lines);
    }

    /** What a reply was, without any of its data: "(answered: intent:absentees_today, shown as a table)". */
    private function kindOf(ChatReply $reply): string
    {
        $parts = [$reply->outcome];

        if ($reply->matchedKey !== null && $reply->matchedKey !== '') {
            $parts[] = mb_substr((string) strtok($reply->matchedKey, '?'), 0, 80);
        }

        if ($reply->table !== null) {
            $parts[] = 'shown as a table';
        }

        return '('.implode(', ', $parts).'; the data was shown to the person, not to you)';
    }

    /** @param  list<array{raw: string, word: ?string, known: bool}>  $tokens */
    private function pointsBack(array $tokens, Slots $slots): bool
    {
        if ($slots->nameWords !== [] || $slots->numbers !== [] || $slots->studentId !== null) {
            return false;
        }

        foreach ($tokens as $t) {
            if (in_array($t['raw'], self::POINTERS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Only slots, names and joining words - nothing that is a question of
     * its own.
     *
     * @param  list<array{raw: string, word: ?string, known: bool}>  $tokens
     * @param  array<int, string>  $used
     */
    private function isElliptic(array $tokens, array $used, Slots $slots): bool
    {
        $said = false;

        foreach ($tokens as $i => $t) {
            $raw = $t['raw'];

            if (isset($used[$i]) || in_array($raw, $slots->nameWords, true) || in_array($raw, $slots->numbers, true)) {
                $said = true;

                continue;
            }

            if (! in_array($raw, self::JOINERS, true) && ! in_array($raw, self::POINTERS, true)) {
                return false;
            }
        }

        return $said || $this->pointsBack($tokens, $slots);
    }
}
