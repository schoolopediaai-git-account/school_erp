<?php

namespace App\Services\Accounts;

use App\Models\Accounts\AccountGroup;
use Illuminate\Support\Facades\DB;

/**
 * Which group a new ledger probably belongs in, from the words of its name
 * (docs/design/accounts-tally-plan.md §3.1 use 4, M10-61): "Office rent"
 * → Running expenses, under Indirect Expenses.
 *
 * The phrases are rows of `ledger_group_hints`, never a list in code. Each
 * names its group by system_key, which is how this finds the school's group
 * whatever the school renamed it to. Whole words only ("fee" is not in
 * "coffee"); the phrase with the most words wins, so "rent received" beats
 * "rent", then the longer phrase.
 */
class LedgerGroupHintService
{
    /** @var list<array{words: string, count: int, key: string}>|null */
    private ?array $hints = null;

    /** The school's group the name points at, or null when no phrase matches. */
    public function suggest(string $name): ?AccountGroup
    {
        $key = $this->groupKeyFor($name);

        return $key === null ? null : AccountGroup::query()->where('system_key', $key)->first();
    }

    /** The system_key of the group the name points at. */
    public function groupKeyFor(string $name): ?string
    {
        $text = ' '.self::normalise($name).' ';
        if (trim($text) === '') {
            return null;
        }

        foreach ($this->hints() as $hint) {
            if (str_contains($text, ' '.$hint['words'].' ')) {
                return $hint['key'];
            }
        }

        return null;
    }

    /** Lower case, letters and digits only, single spaces: "Office Rent (Main)" → "office rent main". */
    public static function normalise(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text)));
    }

    /** @return list<array{words: string, count: int, key: string}> best first */
    private function hints(): array
    {
        if ($this->hints !== null) {
            return $this->hints;
        }

        $hints = [];
        foreach (DB::table('ledger_group_hints')->get(['phrase', 'group_key']) as $row) {
            $words = self::normalise((string) $row->phrase);
            if ($words !== '') {
                $hints[] = ['words' => $words, 'count' => substr_count($words, ' ') + 1, 'key' => (string) $row->group_key];
            }
        }

        usort($hints, fn (array $a, array $b) => [$b['count'], strlen($b['words']), $a['words']] <=> [$a['count'], strlen($a['words']), $b['words']]);

        return $this->hints = $hints;
    }
}
