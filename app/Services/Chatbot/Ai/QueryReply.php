<?php

namespace App\Services\Chatbot\Ai;

use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\Chatbot\Phrases;
use App\Services\Chatbot\Query\QueryResult;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;

/**
 * The reply a safe query's rows make (chatbot-rag-plan.md §5 wall 5, §8.6):
 * a one-line summary in the language asked, then the table.
 *
 * The summary is Claude's template ("{count} students were absent in {class}
 * {section} on {date}.") filled here by our code, so the numbers and names in
 * it come from the database and the slots, never from Claude. Used for a
 * fresh Claude answer (AiAnswerer) and for a saved query run again
 * (Saved\SavedQueries::replay) alike.
 *
 * Table headers stay English in every language (owner, 2026-11-28). Values
 * are strings; a date column reads dd/mm/yyyy as on every screen. A column
 * named `is_rte` is kept: the chat window does not show it, it puts the RTE
 * badge beside that row's name.
 */
final class QueryReply
{
    /** Shown when Claude gave no template for the language nor for English. */
    private const FALLBACK = '{count} rows.';

    /** The words {gender} becomes, per language; English for any other. */
    private const GENDER = [
        'en' => ['M' => 'boys', 'F' => 'girls'],
        'hi-Latn' => ['M' => 'ladke', 'F' => 'ladkiyan'],
        'hi' => ['M' => 'लड़के', 'F' => 'लड़कियाँ'],
    ];

    /**
     * @param  array<string, string>  $summaries  language => template
     * @param  array<string, mixed>  $slots  as given to QueryRunner::run (class_id, section_id, date, month, from, to, gender, number)
     */
    public function build(QueryResult $result, array $summaries, string $language, array $slots): ChatReply
    {
        [$template, $used] = $this->template($summaries, $language);

        return new ChatReply(
            ChatReply::ANSWERED,
            $used,
            $this->fill($template, $result->count, $slots, $used),
            table: [
                'columns' => array_values(array_map('strval', $result->columns)),
                'rows' => array_map(fn (array $row) => array_values(array_map(fn ($v) => $this->cell($v), $row)), array_values($result->rows)),
                'total' => $result->count,
                'truncated' => $result->truncated,
            ],
        );
    }

    /**
     * The template for the asked language, else English, else a plain count.
     *
     * @param  array<string, string>  $summaries
     * @return array{0: string, 1: string} template, its language
     */
    private function template(array $summaries, string $language): array
    {
        foreach ([$language, Phrases::ENGLISH] as $code) {
            $text = $summaries[$code] ?? null;

            if (is_string($text) && trim($text) !== '') {
                return [trim(mb_substr($text, 0, 400)), $code];
            }
        }

        return [self::FALLBACK, Phrases::ENGLISH];
    }

    /** @param  array<string, mixed>  $slots */
    private function fill(string $template, int $count, array $slots, string $language): string
    {
        $classId = is_numeric($slots['class_id'] ?? null) ? (int) $slots['class_id'] : null;
        $sectionId = is_numeric($slots['section_id'] ?? null) ? (int) $slots['section_id'] : null;
        $gender = is_string($slots['gender'] ?? null) ? strtoupper($slots['gender']) : null;

        $values = [
            '{count}' => (string) $count,
            '{class}' => $classId !== null ? (string) SchoolClass::query()->whereKey($classId)->value('name') : '',
            '{section}' => $sectionId !== null ? (string) Section::query()->whereKey($sectionId)->value('name') : '',
            '{date}' => $this->day($slots['date'] ?? null),
            '{from}' => $this->day($slots['from'] ?? null),
            '{to}' => $this->day($slots['to'] ?? null),
            '{month}' => $this->month($slots['month'] ?? null),
            '{gender}' => $gender !== null ? (self::GENDER[$language] ?? self::GENDER['en'])[$gender] ?? '' : '',
            '{number}' => is_numeric($slots['number'] ?? null) ? (string) (0 + $slots['number']) : '',
        ];

        $text = strtr($template, $values);

        // A placeholder with nothing behind it goes, with its extra space.
        $text = (string) preg_replace('/\{[a-z_]+\}/u', '', $text);
        $text = (string) preg_replace('/[ \t]{2,}/u', ' ', $text);
        $text = (string) preg_replace('/\s+([.,!?।])/u', '$1', $text);

        return trim($text);
    }

    private function day(mixed $value): string
    {
        $today = CarbonImmutable::today();

        $date = match (true) {
            $value === 'today' => $today,
            $value === 'yesterday' => $today->subDay(),
            is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 => CarbonImmutable::parse($value),
            default => null,
        };

        return $date?->format('j M Y') ?? '';
    }

    private function month(mixed $value): string
    {
        $today = CarbonImmutable::today()->startOfMonth();

        $month = match (true) {
            $value === 'this_month' => $today,
            $value === 'last_month' => $today->subMonthNoOverflow(),
            is_string($value) && preg_match('/^(\d{4})-(\d{2})$/', $value, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12 => CarbonImmutable::create((int) $m[1], (int) $m[2], 1),
            default => null,
        };

        return $month?->format('F Y') ?? '';
    }

    private function cell(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 => $m[3].'/'.$m[2].'/'.$m[1],
            default => (string) $value,
        };
    }
}
