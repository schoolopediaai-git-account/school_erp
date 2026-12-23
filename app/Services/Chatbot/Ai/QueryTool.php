<?php

namespace App\Services\Chatbot\Ai;

use App\Models\ChatbotSetting;
use App\Models\User;
use App\Services\Chatbot\Phrases;
use App\Services\Chatbot\Query\DatasetCatalogue;
use App\Services\Chatbot\Query\QueryRunner;
use App\Support\Chatbot\ChatReply;

/**
 * The `query_data` tool (chatbot-rag-plan.md §5, §7.1, §8.3): Claude writes
 * one SELECT over the datasets this person may use, our code checks it,
 * scopes it and runs it read-only (Query\QueryRunner), and the rows go to
 * the person's screen - never back to Claude. Claude reads only
 * "OK: 12 rows, columns: ..." or the checker's reason, so it can fix the
 * query once.
 *
 * Offered only when the school switched it on (chatbot_settings.
 * answers_with_queries), to staff (parents come later, owner 2026-11-28),
 * and when the person's menu holds at least one dataset.
 */
final class QueryTool
{
    public const NAME = 'query_data';

    /** Slots Claude may fill; also the placeholders a summary or phrasing may hold. */
    public const SLOTS = ['class_id', 'section_id', 'date', 'month', 'from', 'to', 'gender', 'number'];

    /** Default when the setting is missing (P3's column): English, Hinglish, Hindi. */
    private const LANGUAGES = ['en', 'hi-Latn', 'hi'];

    private const MAX_PHRASINGS = 80;

    /** @var array<string, array<string, mixed>> menu per person, for one request */
    private array $menus = [];

    public function __construct(private readonly QueryReply $replies) {}

    /** Whether this person is offered query_data at all. */
    public function offered(User $user, bool $isParent): bool
    {
        if ($isParent || ! (bool) (ChatbotSetting::current()->answers_with_queries ?? false)) {
            return false;
        }

        return $this->menu($user, $isParent) !== [];
    }

    /**
     * The datasets this person may use.
     *
     * @return array<string, mixed>
     */
    public function menu(User $user, bool $isParent): array
    {
        if ($isParent) {
            return [];
        }

        return $this->menus[$user->id.':'.(int) $user->role_id] ??= app(DatasetCatalogue::class)->menu($user, false);
    }

    /** The menu text for the system prompt - '' when the tool is not offered. */
    public function menuText(User $user, bool $isParent): string
    {
        return $this->offered($user, $isParent) ? app(DatasetCatalogue::class)->describe($this->menu($user, $isParent)) : '';
    }

    /**
     * The phrasing languages of this school, English always first.
     *
     * @return list<string>
     */
    public function languages(): array
    {
        $value = ChatbotSetting::current()->phrasing_languages ?? null;

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $codes = is_array($value) ? array_values(array_filter($value, fn ($c) => is_string($c) && preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,8})?$/', $c) === 1)) : self::LANGUAGES;

        return array_values(array_unique([Phrases::ENGLISH, ...$codes]));
    }

    /** @return array<string, mixed> the tool definition, its text the same for every question of a school */
    public function definition(): array
    {
        $languages = $this->languages();
        $others = array_values(array_diff($languages, [Phrases::ENGLISH]));
        $otherLine = $others === []
            ? ''
            : ' and about 10 in each of '.implode(', ', array_map(fn (string $c) => '"'.$c.'"', $others)).' ("hi-Latn" is Hindi written in Roman letters, "hi" is Hindi in Devanagari)';

        $placeholders = '{class} {section} {date} {month} {from} {to} {gender} {number}';

        return [
            'name' => self::NAME,
            'description' => implode("\n", [
                'Answer a question about the school\'s data with one SELECT over the datasets listed under "Datasets you may query". Use it only when no other tool fits. Never for a question that names one student - use find_student and the student tools for that.',
                'The rows go straight to the person as a table; you only get back how many rows came and the column names. Do not repeat or guess the data in your reply.',
                'How to write the SQL:',
                '- One SELECT (a WITH of your own is not allowed). Only the ds_ dataset names and only their listed columns. Give every dataset an alias and prefix every column with it.',
                '- Functions: COUNT, SUM, AVG, MIN, MAX, ROUND, DATE, MONTH, YEAR, CONCAT, COALESCE, IF, CASE. No CURDATE(), NOW() or other clock: dates come only as named parameters.',
                '- Only these named parameters: :class_id :section_id :date :from :to :month_start :month_end :today :gender :number. Their values come from "slots" (:month_start / :month_end from the month slot, :today is always set). Never write a value that belongs in a parameter into the SQL.',
                '- When the question names a day ("today", "yesterday", a date), use :date with slots.date set to that word or date - never :today for it. Use :today only for "as of now" checks the question does not tie to a day, such as overdue fees. Use every slot you fill as a parameter, and fill a slot for every parameter you use.',
                '- End with LIMIT (500 at most). Pick only the columns the person needs, name columns in plain English with AS (student, class, section, roll_no...). When the rows are students, select their is_rte column too, if the dataset has one.',
                '- If the answer says REFUSED, fix the SQL once with the reason given.',
                'slots: class_id and section_id from the class list; date "today", "yesterday" or YYYY-MM-DD; month "this_month", "last_month" or YYYY-MM; from / to as YYYY-MM-DD; gender "M" or "F"; number a number. Relative words when the person said them. null for what the question does not say.',
                'language: the code of the question\'s language ("en", "hi-Latn", "hi", or another code). english: the question in plain English, with the same class, section, date and other values - for a follow-up ("girls?", "and class 5?") the whole question on its own ("how many girls are there in class 5"), never only the follow-up words.',
                'summary: a one-line answer template per language - "en" always, plus the question\'s language - using {count} and the placeholders '.$placeholders.'. Our code fills them, so never write a number or name of your own in it.',
                'phrasings: other ways a school user would ask the same thing, 15 to 25 in "en"'.$otherLine.'. Same meaning only (never present for absent, paid for due, count for list), the same placeholders as the slots you used, short, no names of people.',
            ]),
            'inputSchema' => [
                'type' => 'object',
                'properties' => (object) [
                    'sql' => ['type' => 'string', 'description' => 'one SELECT over the ds_ datasets, with named parameters and LIMIT'],
                    'slots' => [
                        'type' => 'object',
                        'description' => 'the values the named parameters need; null for those the question does not give',
                        'properties' => (object) [
                            'class_id' => ['type' => ['integer', 'null']],
                            'section_id' => ['type' => ['integer', 'null']],
                            'date' => ['type' => ['string', 'null']],
                            'month' => ['type' => ['string', 'null']],
                            'from' => ['type' => ['string', 'null']],
                            'to' => ['type' => ['string', 'null']],
                            'gender' => ['type' => ['string', 'null'], 'description' => 'M or F'],
                            'number' => ['type' => ['number', 'null']],
                        ],
                        'additionalProperties' => false,
                    ],
                    'language' => ['type' => 'string', 'description' => 'the question\'s language code'],
                    'english' => ['type' => 'string', 'description' => 'the whole question in plain English, standing on its own (a follow-up written out in full)'],
                    'summary' => [
                        'type' => 'object',
                        'description' => 'language code => one-line template with {count} and placeholders',
                        'additionalProperties' => ['type' => 'string'],
                    ],
                    'phrasings' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => (object) ['language' => ['type' => 'string'], 'text' => ['type' => 'string']],
                            'required' => ['language', 'text'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'required' => ['sql', 'slots', 'language', 'english', 'summary', 'phrasings'],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * Run Claude's query for this person. `claude` is all Claude reads back;
     * `reply` (the summary and table) is what the person sees; `query` is
     * what a saved query keeps.
     *
     * @param  array<string, mixed>  $input
     * @return array{reply: ?ChatReply, text: string, claude: string, ok: bool, refused: bool, query: ?array<string, mixed>}
     */
    public function run(User $user, bool $isParent, array $input): array
    {
        if (! $this->offered($user, $isParent)) {
            $text = 'NOT ALLOWED: query_data is not available for this person.';

            return ['reply' => null, 'text' => $text, 'claude' => $text, 'ok' => false, 'refused' => false, 'query' => null];
        }

        $sql = trim((string) ($input['sql'] ?? ''));
        $slots = $this->slots($input['slots'] ?? []);
        $language = $this->language($input['language'] ?? null);

        $result = app(QueryRunner::class)->run($user, false, $sql, $slots);

        if (! $result->ok) {
            $text = 'REFUSED: '.mb_substr((string) ($result->error ?? 'the query could not run'), 0, 300).'. Fix the SQL once.';

            return ['reply' => null, 'text' => $text, 'claude' => $text, 'ok' => false, 'refused' => true, 'query' => null];
        }

        $summary = $this->summary($input['summary'] ?? []);
        $reply = $this->replies->build($result, $summary, $language, $slots);
        $columns = array_values(array_diff(array_map('strval', $result->columns), ['is_rte']));
        $claude = 'OK: '.$result->count.' '.($result->count === 1 ? 'row' : 'rows').($result->truncated ? ' (cut at the LIMIT)' : '')
            .', columns: '.($columns === [] ? '(none)' : implode(', ', $columns)).'. The table is shown to the person.';

        return [
            'reply' => $reply,
            'text' => $reply->text,
            'claude' => $claude,
            'ok' => true,
            'refused' => false,
            'query' => [
                'sql' => $sql,
                'hash' => $result->hash,
                'datasets' => array_values(array_map('strval', $result->datasets)),
                'slots' => $slots,
                'language' => $language,
                'english' => mb_substr(trim((string) ($input['english'] ?? '')), 0, 400),
                'summary' => $summary,
                'phrasings' => $this->phrasings($input['phrasings'] ?? []),
            ],
        ];
    }

    /**
     * Claude's slots, only the known keys, each of its expected type.
     *
     * @return array{class_id?: ?int, section_id?: ?int, date?: ?string, month?: ?string, from?: ?string, to?: ?string, gender?: ?string, number?: int|float|null}
     */
    private function slots(mixed $slots): array
    {
        $slots = is_array($slots) ? $slots : (is_object($slots) ? (array) $slots : []);
        $out = [];

        foreach (self::SLOTS as $key) {
            $value = $slots[$key] ?? null;

            $out[$key] = match ($key) {
                'class_id', 'section_id' => is_numeric($value) ? (int) $value : null,
                'number' => is_numeric($value) ? 0 + $value : null,
                'gender' => is_string($value) && in_array(strtoupper($value), ['M', 'F'], true) ? strtoupper($value) : null,
                default => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 20) : null,
            };
        }

        return $out;
    }

    private function language(mixed $code): string
    {
        return is_string($code) && preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,8})?$/', trim($code)) === 1 ? trim($code) : Phrases::ENGLISH;
    }

    /** @return array<string, string> */
    private function summary(mixed $summary): array
    {
        $summary = is_array($summary) ? $summary : (is_object($summary) ? (array) $summary : []);
        $out = [];

        foreach ($summary as $code => $text) {
            if (is_string($code) && is_string($text) && trim($text) !== '' && $this->language($code) === $code) {
                $out[$code] = mb_substr(trim($text), 0, 400);
            }
        }

        return $out;
    }

    /** @return list<array{language: string, text: string}> */
    private function phrasings(mixed $phrasings): array
    {
        $out = [];

        foreach (is_array($phrasings) ? $phrasings : [] as $p) {
            $p = is_object($p) ? (array) $p : $p;

            if (! is_array($p) || ! is_string($p['text'] ?? null) || trim($p['text']) === '') {
                continue;
            }

            $out[] = ['language' => $this->language($p['language'] ?? null), 'text' => mb_substr(trim($p['text']), 0, 400)];

            if (count($out) === self::MAX_PHRASINGS) {
                break;
            }
        }

        return $out;
    }
}
