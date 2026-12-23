<?php

namespace App\Services\Chatbot\Data;

use App\Models\User;
use App\Services\Chatbot\Access;
use App\Services\Chatbot\Normalizer;
use App\Services\Chatbot\Phrases;
use App\Support\Chatbot\ChatReply;

/**
 * Every module's data questions (Data/Topics/*.php), for the rule engine,
 * the AI tools and the Bot training screen alike.
 *
 * Topics are found by their file, so a new module's questions need no
 * change here. A question is only ever answered after allows(): its
 * audience (a parent never reaches a staff question, nor staff a parent's)
 * and any one of its abilities, the same Abilities::allows every screen
 * asks.
 */
final class DataTopics
{
    /** The tool input properties every topic shares, so the AI fills them one way. */
    public const PROPERTIES = [
        'class_id' => ['type' => 'integer', 'description' => 'class_id from the class list'],
        'section_id' => ['type' => 'integer', 'description' => 'section_id from the class list; leave out for the whole class'],
        'date' => ['type' => 'string', 'description' => '"today", "yesterday" or a date as YYYY-MM-DD. Use the words when the person says today or yesterday.'],
        'month' => ['type' => 'string', 'description' => '"this_month", "last_month" or YYYY-MM. Use the words when the person says this month or last month.'],
        'name' => ['type' => 'string', 'description' => 'the name the person typed (a student, staff member, book or item)'],
        'child_name' => ['type' => 'string', 'description' => 'the child\'s first name, when the person has more than one child and names one'],
        'student_id' => ['type' => 'integer', 'description' => 'from find_student'],
    ];

    /** @var array<string, array<string, mixed>>|null name => definition + 'topic' */
    private ?array $questions = null;

    /** @var array<class-string<Topic>, Topic> */
    private array $topics = [];

    public function __construct(private readonly Access $access) {}

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        if ($this->questions !== null) {
            return $this->questions;
        }

        $this->questions = [];

        foreach (glob(__DIR__.'/Topics/*.php') ?: [] as $file) {
            $class = __NAMESPACE__.'\\Topics\\'.basename($file, '.php');

            if (! is_subclass_of($class, Topic::class)) {
                continue;
            }

            foreach ($this->topic($class)->questions() as $name => $question) {
                $this->questions[$name] = $question + ['topic' => $class, 'audience' => 'staff', 'abilities' => [], 'words' => [], 'examples' => [], 'properties' => []];
            }
        }

        return $this->questions;
    }

    public function exists(string $name): bool
    {
        return isset($this->all()[$name]);
    }

    /** @return list<string> "intent:<name>" for every question */
    public function keys(): array
    {
        return array_map(fn (string $name) => 'intent:'.$name, array_keys($this->all()));
    }

    public function label(string $name): ?string
    {
        return $this->all()[$name]['label'] ?? null;
    }

    /**
     * The ways of asking, for search and training - without the names in
     * them ("Fees due of Rahul Sharma"): examples feed the vocabulary, and a
     * name that became a known word would no longer be read as a name.
     *
     * @return list<string>
     */
    public function examples(string $name): array
    {
        return array_map(function (string $example) {
            $words = preg_split('/\s+/u', trim($example)) ?: [];

            $capital = fn (?string $w) => $w !== null && preg_match('/^\p{Lu}\p{Ll}+\W*$/u', $w) === 1;

            // A capital word mid-sentence is a name; so is a first word
            // followed by one ("Rahul Sharma marks...").
            return implode(' ', array_filter($words, fn (string $w, int $i) => ! $capital($w) || ($i === 0 && ! $capital($words[1] ?? null)), ARRAY_FILTER_USE_BOTH));
        }, $this->all()[$name]['examples'] ?? []);
    }

    /** Whether this person may ask this question at all. */
    public function allows(User $user, bool $isParent, string $name): bool
    {
        $question = $this->all()[$name] ?? null;

        if ($question === null || ! $this->audienceFits($question, $isParent)) {
            return false;
        }

        return $question['abilities'] === [] || $this->access->allowsAny($user, $question['abilities']);
    }

    /**
     * Which question this is, from its words - the one with the most word
     * groups all present, so a specific question beats a general one.
     * Ability is not checked here: a question understood but outside the
     * role is answered "not part of your role".
     *
     * @param  list<string>  $words  canonical words
     * @return array{name: string, groups: int}|null
     */
    public function detect(bool $isParent, array $words, string $text): ?array
    {
        $plain = fn (string $t) => trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower($t))));
        $typed = ' '.$plain(app(Normalizer::class)->roman($text)).' ';
        $present = fn (string $w) => ($w = $plain($w)) !== '' && (in_array($w, $words, true) || str_contains($typed, ' '.$w.' '));
        $best = null;

        foreach ($this->all() as $name => $question) {
            if (! $this->audienceFits($question, $isParent) || $question['words'] === []) {
                continue;
            }

            foreach ($question['words'] as $group) {
                if (array_filter((array) $group, $present) === []) {
                    continue 2;
                }
            }

            $groups = count($question['words']);

            if ($best === null || $groups > $best['groups']) {
                $best = ['name' => $name, 'groups' => $groups];
            }
        }

        return $best;
    }

    /** @param  bool  $isParent  whether the person may only ask parent questions */
    public function audienceFits(array $question, bool $isParent): bool
    {
        return match ($question['audience']) {
            'all' => true,
            'parent' => $isParent,
            default => ! $isParent,
        };
    }

    /** Answer as the asking person; refused when they may not ask it. */
    public function answer(Ask $ask): ?ChatReply
    {
        $question = $this->all()[$ask->question] ?? null;

        if ($question === null) {
            return null;
        }

        if (! $this->allows($ask->user, $ask->isParent, $ask->question)) {
            return new ChatReply(ChatReply::DENIED, Phrases::ENGLISH, Phrases::get('denied'), matchedKey: $ask->key());
        }

        return $this->topic($question['topic'])->answer($ask);
    }

    /**
     * The AI tool definitions for this person's questions.
     *
     * @return list<array<string, mixed>>
     */
    public function tools(User $user, bool $isParent): array
    {
        $out = [];

        foreach ($this->all() as $name => $question) {
            if (! $this->allows($user, $isParent, $name)) {
                continue;
            }

            $out[] = [
                'name' => $name,
                'description' => (string) ($question['description'] ?? $question['label']),
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => (object) $question['properties'],
                    'required' => $question['required'] ?? [],
                    'additionalProperties' => false,
                ],
            ];
        }

        return $out;
    }

    /** Between tests. */
    public function forget(): void
    {
        $this->questions = null;
        $this->topics = [];
    }

    /** @param  class-string<Topic>  $class */
    private function topic(string $class): Topic
    {
        return $this->topics[$class] ??= app($class);
    }
}
