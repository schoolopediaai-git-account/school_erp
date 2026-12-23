<?php

namespace App\Services\Chatbot;

use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;

/**
 * Which words of a question are people's names, so they can be replaced
 * before anything leaves the server (AiTrainer) or goes into a knowledge
 * pack (KnowledgePack).
 *
 * The slot parser's name candidates are "words nobody has heard of" - that
 * is also every new word the bot should learn ("calendar", "rokad"). Hiding
 * them all would leave the AI nothing to classify and nothing to learn a
 * synonym from, so a candidate is hidden when it is - or is one or two
 * typing slips from - a name of a student, a parent or a staff member of
 * this school, removed records included. Every school is its own install, so
 * the list is this school's people only.
 *
 * Not a singleton on purpose: it is built only just before a call or an
 * export, and fresh each time, so a child admitted a minute ago is covered.
 */
final class PeopleNames
{
    /** @var array<int, array<string, true>>|null names by length */
    private ?array $names = null;

    public function __construct(private readonly SchoolContext $context) {}

    /**
     * The candidates that are names.
     *
     * @param  list<string>  $candidates  raw, lowercased words
     * @return list<string>
     */
    public function among(array $candidates): array
    {
        return array_values(array_unique(array_filter($candidates, fn (string $w) => $this->isName($w))));
    }

    public function isName(string $word): bool
    {
        $word = mb_strtolower($word);
        $length = mb_strlen($word);

        if ($length < 2) {
            return false;
        }

        $names = $this->names();

        if (isset($names[$length][$word])) {
            return true;
        }

        // A misspelt name is still a name: one slip from 4 letters, two from 6 ("rahool").
        $max = $length >= 6 ? 2 : ($length >= 4 ? 1 : 0);

        for ($l = $length - $max; $max > 0 && $l <= $length + $max; $l++) {
            foreach ($names[$l] ?? [] as $name => $true) {
                $name = (string) $name;
                $distance = levenshtein($word, $name);

                if ($distance > $max) {
                    continue;
                }

                // Same first letter: the slips above. Any first letter: at
                // least everything StudentFinder would resolve to a child
                // (one slip when both are 4+ letters, two when both are 6+),
                // so a word the bot answered as a name is always hidden.
                $shorter = min($length, mb_strlen($name));

                if ($name[0] === $word[0] || $distance <= ($shorter >= 6 ? 2 : ($shorter >= 4 ? 1 : 0))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<int, array<string, true>> */
    private function names(): array
    {
        if ($this->names !== null) {
            return $this->names;
        }

        $schoolId = $this->context->schoolId();
        $parts = [];

        // Query builder, not the models: removed (soft-deleted) people's
        // names are still names. Filtered by school_id by hand for the same
        // reason - this is the school scope, written out.
        foreach (['students', 'staff'] as $table) {
            DB::table($table)->where('school_id', $schoolId)
                ->select(['id', 'first_name', 'middle_name', 'last_name'])
                ->orderBy('id')
                ->chunk(2000, function ($rows) use (&$parts) {
                    foreach ($rows as $row) {
                        $parts[] = $row->first_name.' '.$row->middle_name.' '.$row->last_name;
                    }
                });
        }

        DB::table('guardians')->where('school_id', $schoolId)->select(['id', 'name'])->orderBy('id')
            ->chunk(2000, function ($rows) use (&$parts) {
                foreach ($rows as $row) {
                    $parts[] = (string) $row->name;
                }
            });

        $names = [];

        foreach ($parts as $part) {
            foreach (preg_split('/[^\p{L}]+/u', mb_strtolower($part)) ?: [] as $word) {
                if (mb_strlen($word) >= 2) {
                    $names[mb_strlen($word)][$word] = true;
                }
            }
        }

        return $this->names = $names;
    }
}
