<?php

namespace App\Services\Chatbot;

use App\Models\User;
use App\Services\Chatbot\Data\DataTopics;

/**
 * The data questions the bot can answer, with who may ask each.
 *
 * Plan §7 names `attendance.view` for the attendance intents; no such ability
 * exists in this application (marking is `attendance.mark`, reading the
 * reports is `reports.attendance.students`), so either one lets a person ask
 * - each is a way of seeing a section's attendance on screen today.
 *
 * Every other module's questions (fees, exams, library...) are the topics in
 * Data/Topics, read through DataTopics; this class answers for both.
 */
final class IntentCatalogue
{
    private const INTENTS = [
        'absentees_today' => [
            'en' => 'Who is absent today?',
            'abilities' => ['attendance.mark', 'reports.attendance.students'],
            'examples' => ['who is absent today', 'aaj kaun absent hai', 'absent list today'],
        ],
        'section_attendance' => [
            'en' => 'Today’s attendance of a section',
            'abilities' => ['attendance.mark', 'reports.attendance.students'],
            'examples' => ['today attendance of section', 'aaj ki attendance class', 'section attendance today'],
        ],
        'student_attendance' => [
            'en' => 'A student’s attendance this month',
            'abilities' => ['attendance.mark', 'reports.attendance.students'],
            'examples' => ['student attendance this month', 'bachche ki hajiri mahine'],
        ],
        'student_count' => [
            'en' => 'How many students are there?',
            'abilities' => ['students.view'],
            'examples' => ['how many students', 'kitne bachche hain', 'student count strength'],
        ],
        'student_info' => [
            'en' => 'A student’s roll number, parents or contact',
            'abilities' => ['students.view'],
            'examples' => ['student roll number father name', 'student details admission number'],
        ],
        'open_report' => [
            'en' => 'Open the student attendance report',
            'abilities' => ['reports.attendance.students'],
            'examples' => ['attendance report month', 'below 75 list attendance', 'hajiri report'],
        ],
    ];

    public function __construct(
        private readonly Access $access,
        private readonly DataTopics $data,
    ) {}

    /** @return list<string> */
    public function keys(): array
    {
        return [...array_map(fn (string $k) => 'intent:'.$k, array_keys(self::INTENTS)), ...$this->data->keys()];
    }

    public function exists(string $key): bool
    {
        return isset(self::INTENTS[$this->name($key)]) || $this->data->exists($this->name($key));
    }

    /** Whether this is one of the built-in intents above, not a data topic's question. */
    public function isBuiltIn(string $key): bool
    {
        return isset(self::INTENTS[$this->name($key)]);
    }

    public function label(string $key): string
    {
        $intent = self::INTENTS[$this->name($key)] ?? null;

        if ($intent !== null) {
            return $intent['en'];
        }

        // A parent's question, answered by ParentIntents and labelled there.
        $catalogue = ParentIntents::catalogue();
        $parent = $catalogue['intent:'.$this->name($key)] ?? $catalogue[$this->name($key)] ?? null;

        if ($parent !== null) {
            return $parent['en'];
        }

        return $this->data->label($this->name($key)) ?? $key;
    }

    /**
     * A built-in intent is staff's; a data topic's question carries its own
     * audience, so a parent may reach the parent ones.
     */
    public function allows(User $user, string $key, bool $isParent = false): bool
    {
        $intent = self::INTENTS[$this->name($key)] ?? null;

        if ($intent === null) {
            return $this->data->allows($user, $isParent, $this->name($key));
        }

        return ! $isParent && $this->access->allowsAny($user, $intent['abilities']);
    }

    /** @return list<string> */
    public function examples(string $key): array
    {
        return self::INTENTS[$this->name($key)]['examples'] ?? $this->data->examples($this->name($key));
    }

    /** "intent:student_attendance?student=4" -> "student_attendance" */
    public function name(string $key): string
    {
        $key = explode('?', $key, 2)[0];

        return str_starts_with($key, 'intent:') ? substr($key, 7) : $key;
    }
}
