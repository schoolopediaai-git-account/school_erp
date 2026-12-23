<?php

namespace App\Services\Chatbot\Saved;

use App\Services\Chatbot\QuestionShape;
use App\Services\Chatbot\Slots;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;

/**
 * A question or a phrasing reduced to the form saved queries are matched in
 * (docs/design/chatbot-rag-plan.md §6, §7.2): canonical words in order, the
 * slots as placeholders - "who was absent in 6 A yesterday" and "{class}
 * {section} mein {date} kaun absent tha" both read with {class} {section}
 * {date} where the class and the day were.
 *
 * One reading for both sides, through QuestionShape (Normalizer +
 * SlotParser): a Devanagari question is turned into Roman words first, so the
 * Hindi, Hinglish and English forms land on the same vocabulary. A phrasing's
 * placeholders are kept through the Normalizer as sentinel tokens
 * (slot0class) - Latin letters with a digit, which no step changes.
 *
 * The day is always {date}, whether typed as "today", "kal" or 12/09: the
 * value comes from the question, so a saved query run tomorrow reads
 * tomorrow.
 */
#[Scoped]
final class Pattern
{
    /** Placeholders a phrasing may carry, each with the QueryParams slot it fills. */
    public const PLACEHOLDERS = [
        '{class}' => 'class_id',
        '{section}' => 'section_id',
        '{date}' => 'date',
        '{month}' => 'month',
        '{from}' => 'from',
        '{to}' => 'to',
        '{gender}' => 'gender',
        '{number}' => 'number',
    ];

    /** Which slot each named SQL param needs (:today is always set by QueryParams). */
    public const PARAM_SLOTS = [
        'class_id' => 'class_id',
        'section_id' => 'section_id',
        'date' => 'date',
        'from' => 'from',
        'to' => 'to',
        'month_start' => 'month',
        'month_end' => 'month',
        'gender' => 'gender',
        'number' => 'number',
        'today' => null,
    ];

    private const SENTINEL = 'slot0';

    public function __construct(private readonly QuestionShape $shape) {}

    /**
     * A real question: its pattern, its slots for QueryRunner, and the words
     * that may be a student's name.
     *
     * @return array{pattern: string, slots: array<string, int|string|null>, placeholders: list<string>, nameWords: list<string>, parsed: Slots}
     */
    public function question(string $text): array
    {
        [$tokens, $slots, $used] = $this->shape->read(mb_substr($text, 0, 400));
        $pieces = [];
        $number = null;

        foreach ($tokens as $i => $t) {
            $add = [];

            if (preg_match('/^'.self::SENTINEL.'([a-z]+)$/', $t['raw'], $m) === 1) {
                $add[] = '{'.$m[1].'}';
            } elseif (isset($used[$i])) {
                $add = match ($used[$i]) {
                    '{class}' => $slots->section !== null && preg_match('/^\d{1,2}[a-z]$/', $t['raw']) === 1 ? ['{class}', '{section}'] : ['{class}'],
                    '{section}' => ['{section}'],
                    'today', 'yesterday', '{date}' => ['{date}'],
                    '{month}' => ['{month}'],
                    '{n}' => ['{number}'],
                    '{gender}' => ['{gender}'],
                    default => [],
                };
            } elseif ($t['word'] === null) {
                continue;
            } elseif (preg_match('/^\d{1,3}$/', $t['raw']) === 1) {
                // A plain figure nothing else took: "above 80", "more than 5 days".
                $add[] = '{number}';
                $number ??= (int) $t['raw'];
            } else {
                $add[] = (string) $t['word'];
            }

            foreach ($add as $piece) {
                if ($piece !== '' && end($pieces) !== $piece) {
                    $pieces[] = $piece;
                }
            }
        }

        // "kaksha {class}" in a phrasing is "{class}" in a question: SlotParser
        // drops the word "class" in front of a class it read, so a word
        // "class" or "section" beside its own placeholder goes here too.
        $pieces = array_values(array_filter($pieces, fn (string $p, int $i) => ! (
            ($p === 'class' && in_array('{class}', [$pieces[$i - 1] ?? null, $pieces[$i + 1] ?? null], true))
            || ($p === 'section' && in_array('{section}', [$pieces[$i - 1] ?? null, $pieces[$i + 1] ?? null], true))
        ), ARRAY_FILTER_USE_BOTH));

        $pattern = mb_substr(implode(' ', $pieces), 0, 400);

        return [
            'pattern' => $pattern,
            'slots' => $this->slots($slots, $number),
            'placeholders' => $this->placeholders($pattern),
            'nameWords' => $slots->nameWords,
            'parsed' => $slots,
        ];
    }

    /**
     * A question as typed with its slot values as placeholders, for people
     * to read on Bot training: "girls kitni hain?" → "{gender} kitni hain".
     * Words in another script show in the Roman form they are read in.
     */
    public function shown(string $text): string
    {
        [$tokens, $slots, $used] = $this->shape->read(mb_substr($text, 0, 400));
        $pieces = [];

        foreach ($tokens as $i => $t) {
            $piece = match ($used[$i] ?? null) {
                null => $t['raw'],
                '{class}' => $slots->section !== null && preg_match('/^\d{1,2}[a-z]$/', $t['raw']) === 1 ? '{class} {section}' : '{class}',
                '{section}' => '{section}',
                'today', 'yesterday', '{date}' => '{date}',
                '{month}' => '{month}',
                '{n}' => '{number}',
                '{gender}' => '{gender}',
                default => '',
            };

            if ($piece !== '' && end($pieces) !== $piece) {
                $pieces[] = $piece;
            }
        }

        return mb_substr(implode(' ', $pieces), 0, 400);
    }

    /**
     * A phrasing with placeholders ("{class} {section} {date} absent list"),
     * normalized the way a question is.
     *
     * @return array{normalized: string, placeholders: list<string>}
     */
    public function phrasing(string $text): array
    {
        $guarded = (string) preg_replace_callback(
            '/\{([a-z_]+)\}/u',
            fn (array $m) => isset(self::PLACEHOLDERS['{'.$m[1].'}']) || $m[1] === 'count' ? ' '.self::SENTINEL.$m[1].' ' : ' ',
            mb_substr($text, 0, 400),
        );

        $read = $this->question($guarded);

        return ['normalized' => $read['pattern'], 'placeholders' => $read['placeholders']];
    }

    /**
     * The placeholders in a normalized form, sorted - two forms that need
     * the same slots have the same list.
     *
     * @return list<string>
     */
    public function placeholders(string $normalized): array
    {
        preg_match_all('/\{([a-z]+)\}/', $normalized, $m);
        $found = array_values(array_unique(array_filter($m[0], fn (string $p) => isset(self::PLACEHOLDERS[$p]))));
        sort($found);

        return $found;
    }

    /**
     * The slots a saved query's SQL needs, from its named params, sorted.
     *
     * @return array<string, ?string> param => slot
     */
    public function params(string $sql): array
    {
        preg_match_all('/(?<![:\w]):([a-z_]+)\b/', $sql, $m);
        $out = [];

        foreach ($m[1] as $param) {
            if (array_key_exists($param, self::PARAM_SLOTS)) {
                $out[$param] = self::PARAM_SLOTS[$param];
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * The placeholders a query's params need, sorted, as placeholders() reads them.
     *
     * @param  array<string, ?string>  $params
     * @return list<string>
     */
    public function placeholdersFor(array $params): array
    {
        $bySlot = array_flip(self::PLACEHOLDERS);
        $out = [];

        foreach ($params as $slot) {
            if ($slot !== null && isset($bySlot[$slot])) {
                $out[] = $bySlot[$slot];
            }
        }

        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /**
     * Slots as QueryRunner takes them: ids, 'today' / 'yesterday' or a date,
     * 'this_month' / 'last_month' or YYYY-MM, M / F, a number.
     *
     * @return array<string, int|string|null>
     */
    private function slots(Slots $slots, ?int $number): array
    {
        $today = CarbonImmutable::today();
        $date = null;

        if ($slots->date !== null) {
            $date = match (true) {
                $slots->date->isSameDay($today) => 'today',
                $slots->date->isSameDay($today->subDay()) => 'yesterday',
                default => $slots->date->toDateString(),
            };
        }

        $month = null;

        if ($slots->month !== null) {
            $last = $today->startOfMonth()->subMonth();
            $month = match (true) {
                $slots->month === [$today->year, $today->month] => 'this_month',
                $slots->month === [$last->year, $last->month] => 'last_month',
                default => sprintf('%04d-%02d', $slots->month[0], $slots->month[1]),
            };
        }

        return array_filter([
            'class_id' => $slots->class?->id,
            'section_id' => $slots->section?->id,
            'date' => $date,
            'month' => $month,
            'gender' => $slots->gender,
            'number' => $slots->below ?? $number,
        ], fn ($v) => $v !== null);
    }
}
