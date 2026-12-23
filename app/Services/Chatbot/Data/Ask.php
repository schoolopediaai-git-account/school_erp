<?php

namespace App\Services\Chatbot\Data;

use App\Models\User;
use App\Services\Chatbot\Slots;
use Carbon\CarbonImmutable;

/**
 * One data question being answered: who asks, which question it is, and
 * what it named.
 *
 * The rule engine fills `slots` from the typed question and `input` from a
 * picked choice's key ("intent:fee_dues_student?student=4"); the AI fills
 * `input` from its tool call and `slots` from the same input. A topic reads
 * both through the helpers below, so it answers the same either way.
 */
final class Ask
{
    /**
     * @param  array<string, mixed>  $input  tool input or picked-choice params
     * @param  list<string>  $words  the question's canonical words (empty for an AI call)
     */
    public function __construct(
        public readonly User $user,
        public readonly bool $isParent,
        public readonly string $question,
        public readonly Slots $slots,
        public readonly array $input = [],
        public readonly array $words = [],
        public readonly string $text = '',
    ) {}

    /** "intent:fee_dues_student" - the key a reply is matched and logged under. */
    public function key(): string
    {
        return 'intent:'.$this->question;
    }

    /** Whether the question holds this canonical word. */
    public function has(string $word): bool
    {
        return in_array($word, $this->words, true);
    }

    public function int(string $key): ?int
    {
        return isset($this->input[$key]) && is_numeric($this->input[$key]) ? (int) $this->input[$key] : null;
    }

    public function string(string $key): ?string
    {
        $value = $this->input[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function classId(): ?int
    {
        return $this->int('class_id') ?? $this->slots->class?->id;
    }

    public function sectionId(): ?int
    {
        return $this->int('section_id') ?? $this->slots->section?->id;
    }

    /** The day asked about, or null when none was named. */
    public function date(): ?CarbonImmutable
    {
        $value = $this->input['date'] ?? null;
        $today = CarbonImmutable::today();

        return match (true) {
            $value === 'today' => $today,
            $value === 'yesterday' => $today->subDay(),
            is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 => CarbonImmutable::parse($value),
            default => $this->slots->date,
        };
    }

    /** @return array{0: int, 1: int}|null [year, month] */
    public function month(): ?array
    {
        $value = $this->input['month'] ?? null;
        $today = CarbonImmutable::today();

        return match (true) {
            $value === 'this_month' => [$today->year, $today->month],
            $value === 'last_month' => [$today->subMonthNoOverflow()->year, $today->subMonthNoOverflow()->month],
            is_string($value) && preg_match('/^(\d{4})-(\d{2})$/', $value, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12 => [(int) $m[1], (int) $m[2]],
            default => $this->slots->month,
        };
    }

    /**
     * The words that may be a name - a student's, a staff member's, a
     * book's: `name` / `child_name` from the AI, else what the parser could
     * not read as anything else.
     *
     * @return list<string>
     */
    public function nameWords(): array
    {
        $typed = $this->string('name') ?? $this->string('child_name');

        if ($typed !== null) {
            return array_values(array_filter(preg_split('/\s+/u', $typed) ?: []));
        }

        return [...$this->slots->nameWords, ...$this->slots->maybeNameWords];
    }
}
