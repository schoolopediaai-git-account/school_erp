<?php

namespace App\Services\Chatbot;

use App\Models\SchoolClass;
use App\Models\Section;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;

/**
 * Reads the slots out of a normalized question: "6 A", "class VII section B",
 * "6a", "aaj", "kal", "12/09", "12 august", "August", "is mahine",
 * "below 80", "girls"/"ladkiyan", and whatever is left that may be a name.
 *
 * Class and section are separate slots (a class without a section is a
 * whole class), matched against the school's own classes - "6" is Class VI
 * only because the school has a class coded VI. A bare "i", "v" or "x" is
 * read as a class only right after "class", since "i" is mostly "I".
 */
#[Scoped]
final class SlotParser
{
    private const ROMAN = [
        'i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4, 'v' => 5, 'vi' => 6, 'vii' => 7, 'viii' => 8,
        'ix' => 9, 'x' => 10, 'xi' => 11, 'xii' => 12,
    ];

    /** Canonical words that are record fields (student_info). */
    public const FIELDS = [
        'rollno', 'admissionno', 'father', 'mother', 'guardian', 'phone', 'address', 'aadhaar',
        'admissiondate', 'dob', 'gender', 'bloodgroup', 'category', 'religion', 'house',
    ];

    /**
     * Words that ask for girls or boys only, as typed (the synonym map turns
     * ladka/ladki into "student", so the raw word is read). The gender codes
     * are the student record's own.
     */
    private const GENDERS = [
        'female' => 'F', 'females' => 'F', 'girl' => 'F', 'girls' => 'F', 'ladki' => 'F', 'ladkiyan' => 'F',
        'ladkiya' => 'F', 'ladkiyon' => 'F', 'beti' => 'F', 'betiyan' => 'F', 'chhatrayen' => 'F', 'chhatraen' => 'F',
        'male' => 'M', 'males' => 'M', 'boy' => 'M', 'boys' => 'M', 'ladka' => 'M', 'ladke' => 'M', 'ladkon' => 'M',
        // Devanagari as the Transliterator spells it: लड़कियाँ -> ladakiyan, लड़के -> ladake.
        'ladaki' => 'F', 'ladakiyan' => 'F', 'ladakiya' => 'F', 'ladakiyon' => 'F',
        'ladaka' => 'M', 'ladake' => 'M', 'ladakon' => 'M',
    ];

    /** Ways of typing "the day before yesterday" (परसों) the synonym map does not join. */
    private const PARSO = ['parso', 'parson', 'parsoon', 'parsun', 'parason', 'parasom'];

    /** @var Collection<int, SchoolClass>|null */
    private ?Collection $classes = null;

    /** @var Collection<int, Section>|null */
    private ?Collection $sections = null;

    public function forget(): void
    {
        $this->classes = null;
        $this->sections = null;
    }

    /**
     * Admission-number shaped words as typed - "TS/2026/0004" whole, which
     * the word splitter cuts at the slashes - for Slots::$numbers.
     *
     * @return list<string>
     */
    public static function numbersIn(string $text): array
    {
        preg_match_all('/[A-Za-z0-9]+(?:[\/-][A-Za-z0-9]+)+/', $text, $m);

        return array_values(array_filter($m[0], fn (string $w) => preg_match('/\d/', $w) === 1 && mb_strlen($w) <= 30));
    }

    /**
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>  $tokens
     * @return array{0: Slots, 1: array<int, string>} the slots, and a placeholder for each token they used
     */
    public function parse(array $tokens): array
    {
        $slots = new Slots;
        $used = [];
        $today = CarbonImmutable::today();
        $months = (array) config('chatbot.months', []);
        $words = array_column($tokens, 'word');
        $count = count($tokens);

        // Class and section.
        for ($i = 0; $i < $count && $slots->class === null; $i++) {
            $raw = $tokens[$i]['raw'];
            $afterClassWord = $i > 0 && ($tokens[$i - 1]['word'] ?? null) === 'class';
            $section = null;

            if (preg_match('/^(\d{1,2})([a-z])$/', $raw, $m)) {
                $class = $this->classFor($m[1], true);
                $section = $class ? $this->sectionFor($class, $m[2]) : null;

                if ($class && $section) {
                    $slots->class = $class;
                    $slots->section = $section;
                    $used[$i] = '{class}';
                }

                continue;
            }

            $nextIsMonth = isset($tokens[$i + 1]) && isset($months[$tokens[$i + 1]['raw']]);
            $afterBelow = $i > 0 && in_array($tokens[$i - 1]['word'] ?? null, ['below', 'percent'], true);

            if ($nextIsMonth || $afterBelow) {
                continue;
            }

            $class = $this->classFor($raw, $afterClassWord);

            if ($class === null && $afterClassWord) {
                $n = config('chatbot.number_words.'.$raw);
                $class = is_int($n) ? $this->classFor((string) $n, true) : null;

                if ($class === null && ! ctype_digit($raw) && ! isset(self::ROMAN[$raw]) && ($tokens[$i]['word'] ?? null) !== null && ! $tokens[$i]['known']) {
                    $slots->unknownClass = true;
                }
            }

            if ($class === null) {
                continue;
            }

            $slots->class = $class;
            $used[$i] = '{class}';

            if ($afterClassWord) {
                $used[$i - 1] = '';
            }

            // The section: the next word, or the one after "section".
            $j = $i + 1;

            if (($tokens[$j]['word'] ?? null) === 'section') {
                $used[$j] = '';
                $j++;
            }

            if (isset($tokens[$j]) && ($found = $this->sectionFor($class, $tokens[$j]['raw']))) {
                $slots->section = $found;
                $used[$j] = '{section}';
            }
        }

        // The day, or the month.
        foreach ($tokens as $i => $t) {
            if (isset($used[$i])) {
                continue;
            }

            $word = $t['word'];
            $raw = $t['raw'];

            if ($word === 'today') {
                $slots->date = $today;
                $used[$i] = 'today';
            } elseif ($word === 'yesterday') {
                $slots->date = $today->subDay();
                $used[$i] = 'yesterday';
            } elseif ($word === 'parso' || in_array($raw, self::PARSO, true)) {
                $slots->date = $today->subDays(2);
                $used[$i] = 'yesterday';
            } elseif (preg_match('/^dt(\d{4})(\d{2})(\d{2})$/', $raw, $m)) {
                $slots->date = CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3]);
                $used[$i] = '{date}';
            } elseif ($raw === 'thismonth') {
                $slots->month = [$today->year, $today->month];
                $used[$i] = '{month}';
            } elseif ($raw === 'lastmonth') {
                $last = $today->startOfMonth()->subMonth();
                $slots->month = [$last->year, $last->month];
                $used[$i] = '{month}';
            } elseif (isset($months[$raw]) && ! ($raw === 'may' && $i === 0)) {
                $month = (int) $months[$raw];
                $year = $month <= $today->month ? $today->year : $today->year - 1;
                $previous = $tokens[$i - 1]['raw'] ?? '';

                if (ctype_digit($previous) && (int) $previous >= 1 && (int) $previous <= 31 && ! isset($used[$i - 1])
                    && checkdate($month, (int) $previous, $year)) {
                    $slots->date = CarbonImmutable::create($year, $month, (int) $previous);
                    $used[$i - 1] = '{date}';
                    $used[$i] = '';
                } else {
                    $slots->month = [$year, $month];
                    $used[$i] = '{month}';
                }
            } elseif (ctype_digit($raw) && in_array('below', $words, true) && (int) $raw >= 30 && (int) $raw <= 100) {
                $slots->below = (int) $raw;
                $used[$i] = '{n}';
            }
        }

        // Girls or boys - never a name ("female" is not a student called Female).
        foreach ($tokens as $i => $t) {
            if (! isset($used[$i]) && isset(self::GENDERS[$t['raw']])) {
                $slots->gender ??= self::GENDERS[$t['raw']];
                $used[$i] = '{gender}';
            }
        }

        // What is left and nobody has heard of may be a name.
        foreach ($tokens as $i => $t) {
            if (! isset($used[$i]) && ctype_alpha($t['raw']) && mb_strlen($t['raw']) >= 2) {
                if (! $t['known']) {
                    $slots->nameWords[] = $t['raw'];
                } elseif ($t['vocab'] ?? false) {
                    $slots->maybeNameWords[] = $t['raw'];
                }
            }

            if (! isset($used[$i]) && mb_strlen($t['raw']) >= 3 && preg_match('/^[a-z0-9\/-]*\d[a-z0-9\/-]*$/', $t['raw']) === 1) {
                $slots->numbers[] = $t['raw'];
            }

            if (! isset($used[$i]) && in_array($t['word'], self::FIELDS, true)) {
                $slots->fields[] = (string) $t['word'];
            }
        }

        $slots->fields = array_values(array_unique($slots->fields));

        return [$slots, $used];
    }

    private function classFor(string $raw, bool $afterClassWord): ?SchoolClass
    {
        $number = null;

        if (ctype_digit($raw)) {
            $number = (int) $raw;
        } elseif (isset(self::ROMAN[$raw]) && ($afterClassWord || strlen($raw) >= 2)) {
            $number = self::ROMAN[$raw];
        } elseif (preg_match('/^(\d{1,2})(st|nd|rd|th)$/', $raw, $m)) {
            $number = (int) $m[1];
        }

        foreach ($this->classes() as $class) {
            $code = mb_strtolower((string) $class->code);
            $name = trim((string) preg_replace('/^class\s+/i', '', mb_strtolower((string) $class->name)));

            if ($number !== null && (self::ROMAN[$code] ?? (ctype_digit($code) ? (int) $code : null)) === $number) {
                return $class;
            }

            if ($number === null && mb_strlen($raw) >= 3 && ($code === $raw || $name === $raw)) {
                return $class;
            }
        }

        return null;
    }

    private function sectionFor(SchoolClass $class, string $raw): ?Section
    {
        $candidates = $this->sections()->filter(fn (Section $s) => mb_strtolower((string) $s->name) === $raw);

        if ($candidates->isEmpty()) {
            return null;
        }

        $attached = $class->sections->pluck('id')->all();

        return $candidates->first(fn (Section $s) => in_array($s->id, $attached, true)) ?? $candidates->first();
    }

    /** @return Collection<int, SchoolClass> */
    private function classes(): Collection
    {
        return $this->classes ??= SchoolClass::query()->with('sections')->get();
    }

    /** @return Collection<int, Section> */
    private function sections(): Collection
    {
        return $this->sections ??= Section::query()->get();
    }
}
