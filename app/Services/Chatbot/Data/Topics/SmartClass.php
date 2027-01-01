<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\User;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\SmartClass\ElibraryCatalogue;
use App\Services\SmartClass\ElibraryReport;
use App\Support\Access\ElibraryScope;
use App\Support\Chatbot\ChatReply;
use App\Support\License\LicenseModules;
use App\Support\SmartClass\SmartClassModules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Smart class for the chatbot (docs/design/smart-class-elibrary-plan.md;
 * tasks E12.3, E13.12): what is on the E-library shelf for an E-library
 * class; which PDFs were opened most in a month; and whether Games and Quiz
 * are open yet.
 *
 * E-library classes are the E-library's own list, typed by hand - not the
 * ERP's classes - and everybody who reads sees every one of them (plan 3.3):
 * no "own classes" for a teacher, no "my child's class" for a parent. A
 * class is named by its E-library name ("class 6" finds "Class VI").
 *
 * Read only, and only through what the E-library pages read: the shelf
 * through ElibraryCatalogue (ElibraryScope inside it - the licence, the
 * ability and the "who can read it" ticks), the report through
 * ElibraryReport, Games and Quiz through SmartClassModules.
 *
 * The "how do I" side - adding subjects, chapters, topics, uploading PDFs,
 * the ticks, settings - is docs/help/smart-class.md (and
 * smart-class-parents.md), which the help engine answers. None of the word
 * groups below holds "what", "how", "subject" or "add", so "what is a
 * general subject?" or "how do I upload a chapter PDF?" stays a help
 * question.
 */
final class SmartClass extends Topic
{
    /** Words that say the question is about the E-library. */
    private const ELIBRARY = ['elibrary', 'e library', 'e-library', 'ebook', 'ebooks', 'e book', 'e books', 'smart class', 'smartclass'];

    /** How many classes a "whole shelf" answer lists before asking for one. */
    private const MAX_CLASSES = 3;

    /** Words that say the next word is a class. */
    private const CLASS_WORDS = ['class', 'classes', 'std', 'standard', 'grade', 'kaksha'];

    private const ROMAN = [
        'i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4, 'v' => 5, 'vi' => 6, 'vii' => 7, 'viii' => 8,
        'ix' => 9, 'x' => 10, 'xi' => 11, 'xii' => 12,
    ];

    public function __construct(
        private readonly ElibraryCatalogue $catalogue,
        private readonly ElibraryScope $scope,
        private readonly ElibraryReport $report,
        private readonly SmartClassModules $modules,
    ) {}

    public function questions(): array
    {
        $questions = [
            // Before elibrary_shelf: "which e-library PDFs were opened most" fits both.
            'elibrary_opened' => [
                'label' => 'Which E-library PDFs were opened most this month?',
                'audience' => 'staff',
                'abilities' => ['elibrary.reports'],
                'words' => [
                    [...self::ELIBRARY, 'pdf', 'pdfs'],
                    ['opened', 'most read', 'popular', 'views', 'viewed', 'usage', 'report'],
                    ['most', 'times', 'count', 'month', 'week', 'today', 'which', 'who', 'readers', 'last', 'this'],
                ],
                'examples' => ['Which E-library PDFs were opened most this month?', 'Most opened E-library PDFs last month', 'How many times were PDFs opened?'],
                'description' => 'E-library use in a month (default this month): how many PDFs were opened, how many times, by how many people, and the five most opened PDFs.',
                'properties' => ['month' => DataTopics::PROPERTIES['month']],
            ],
            'elibrary_shelf' => [
                'label' => 'How many PDFs are in the E-library for a class?',
                'audience' => 'all',
                'abilities' => ['elibrary.view', 'elibrary.child'],
                'words' => [
                    self::ELIBRARY,
                    ['pdf', 'pdfs', 'book', 'books', 'notes', 'chapter', 'chapters', 'worksheet', 'worksheets', 'novel', 'novels'],
                    ['count', 'list', 'show', 'available', 'new', 'latest', 'which', 'there', 'have', 'has', 'got', 'uploaded'],
                ],
                'examples' => ['How many PDFs are in the E-library for class 6?', 'Which books are there in the E-library?', 'E-library PDFs available for class 5'],
                'description' => 'The E-library PDFs the asking person may open, the count per book: for one E-library class (the E-library\'s own class list - everybody may ask about any class), and the general books (novels, story books).',
                'properties' => ['class_name' => ['type' => 'string', 'description' => 'the E-library class the person names, as typed (e.g. "Class VI", "Nursery"); leave out for every class']],
            ],
            'smartclass_coming_soon' => [
                'label' => 'When will Games and Quiz open in Smart class?',
                'audience' => 'all',
                'abilities' => ['games.view', 'games.child', 'quiz.view', 'quiz.child'],
                'words' => [
                    ['game', 'games', 'quiz', 'quizzes', 'quizes'],
                    ['when', 'available', 'coming', 'ready', 'soon', 'start', 'launch', 'play', 'open', 'there'],
                ],
                'examples' => ['When will Games open?', 'Is the Quiz available?', 'Are there games in Smart class?'],
                'description' => 'Whether the Smart class Games and Quiz can be opened yet, or are still coming soon.',
                'properties' => [],
            ],
        ];

        // What is taken out of the ERP (LicenseModules::withdrawn) is not a question any more.
        return array_filter($questions, fn (array $question) => array_filter(
            $question['abilities'],
            fn (string $ability) => ! LicenseModules::isOff($ability, []),
        ) !== []);
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'elibrary_opened' => $this->opened($ask),
            'smartclass_coming_soon' => $this->comingSoon($ask),
            default => $this->shelf($ask),
        };
    }

    // ------------------------------------------------------------ the shelf

    private function shelf(Ask $ask): ChatReply
    {
        $user = $ask->user;

        if (! $this->scope->canReadAny($user)) {
            return $this->denied($ask);
        }

        $classes = $this->catalogue->classes();
        [$asked, $class] = $this->namedClass($ask, $classes);
        $lines = [];

        if ($class !== null) {
            $lines[] = $this->classLine($user, $class);
        } elseif ($asked !== null) {
            $lines[] = $classes->isEmpty()
                ? 'The E-library has no classes yet.'
                : 'The E-library has no class called "'.$asked.'". Its classes: '.$this->names($classes->pluck('name')).'.';
        } elseif ($classes->isNotEmpty() && $classes->count() <= self::MAX_CLASSES) {
            foreach ($classes as $each) {
                $lines[] = $this->classLine($user, $each);
            }
        } elseif ($classes->isNotEmpty()) {
            $lines[] = 'Name a class to see its books, like "E-library PDFs of '.$classes->first()?->name.'". '
                .'The E-library classes: '.$this->names($classes->pluck('name')).'.';
        }

        $lines[] = $this->generalLine($user);

        $link = $this->link($user, 'Open the E-library', 'smartclass.elibrary', array_filter(['class' => $class?->id]), 'elibrary.view');

        return $this->answered($ask, implode("\n", $lines), [$link]);
    }

    /**
     * The E-library class the question names - the E-library's own list,
     * not the ERP's classes (plan 3.3): the AI's class_name, else the class
     * the question typed ("class 6" finds "Class VI"), else an E-library
     * class name found in the question ("Nursery", "Junior readers").
     *
     * @param  Collection<int, ElibraryClass>  $classes
     * @return array{0: ?string, 1: ?ElibraryClass} [what was asked for, the class found]
     */
    private function namedClass(Ask $ask, Collection $classes): array
    {
        $byKey = $classes->keyBy(fn (ElibraryClass $class) => $this->classKey((string) $class->name));
        $typed = $ask->string('class_name');

        if ($typed !== null) {
            return [$typed, $byKey->get($this->classKey($typed))];
        }

        $erp = $ask->slots->class;

        if ($erp !== null) {
            $found = $byKey->get($this->classKey((string) $erp->name)) ?? $byKey->get($this->classKey((string) $erp->code));

            return ['Class '.$erp->name, $found];
        }

        // Longest name first, so "Class XI" is not read as "Class X".
        $text = ' '.implode(' ', $this->classWords($ask->text)).' ';
        $keys = $byKey->keys()->filter(fn ($key) => $key !== '')->sortByDesc(fn ($key) => mb_strlen((string) $key));

        foreach ($keys as $key) {
            $key = (string) $key;
            // A bare number is a class only after a class word: "class 5", not "5 new PDFs".
            $needle = ctype_digit(str_replace(' ', '', $key)) ? ' class '.$key.' ' : ' '.$key.' ';

            if (str_contains($text, $needle)) {
                return [null, $byKey->get($key)];
            }
        }

        return [null, null];
    }

    /** "Class VI", "class 6", "Std six" -> "6"; "Junior Readers" -> "junior readers". */
    private function classKey(string $name): string
    {
        return implode(' ', array_values(array_filter(
            $this->classWords($name),
            fn (string $word) => $word !== 'class',
        )));
    }

    /**
     * The words of a text, lower case, with class words made "class" and
     * class numbers made digits (roman numerals and number words).
     *
     * @return list<string>
     */
    private function classWords(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $numbers = (array) config('chatbot.number_words', []);
        $out = [];

        foreach ($words as $i => $word) {
            $afterClass = $i > 0 && in_array($words[$i - 1], self::CLASS_WORDS, true);

            $out[] = match (true) {
                in_array($word, self::CLASS_WORDS, true) => 'class',
                // "i" and "v" are words too; read them as numbers only after a class word.
                isset(self::ROMAN[$word]) && ($afterClass || count($words) === 1 || mb_strlen($word) > 1) => (string) self::ROMAN[$word],
                $afterClass && is_int($numbers[$word] ?? null) => (string) $numbers[$word],
                default => $word,
            };
        }

        return $out;
    }

    /** "Class VI: 4 PDFs - Mathematics 3, Science 1." */
    private function classLine(User $user, ElibraryClass $class): string
    {
        return $class->name.': '.$this->counted($this->catalogue->classSubjects($user, (int) $class->id), 'No book has a PDF yet.');
    }

    private function generalLine(User $user): string
    {
        return 'General books (for everybody): '.$this->counted($this->catalogue->generalSubjects($user), 'none has a PDF yet.');
    }

    /** @param  Collection<int, Subject>  $subjects  each with documents_count */
    private function counted(Collection $subjects, string $none): string
    {
        $with = $subjects->filter(fn ($s) => (int) $s->getAttribute('documents_count') > 0);
        $total = (int) $with->sum(fn ($s) => (int) $s->getAttribute('documents_count'));

        if ($total === 0) {
            return $none;
        }

        return $total.' '.($total === 1 ? 'PDF' : 'PDFs').' - '
            .$this->names($with->map(fn ($s) => $s->name.' '.(int) $s->getAttribute('documents_count'))).'.';
    }

    // ------------------------------------------------------------ the report

    private function opened(Ask $ask): ChatReply
    {
        [$year, $month] = $ask->month() ?? [CarbonImmutable::today()->year, CarbonImmutable::today()->month];
        $start = CarbonImmutable::create($year, $month, 1);
        $end = $start->endOfMonth();
        $filters = ['from' => $start->toDateString(), 'to' => $end->toDateString()];
        $period = $start->format('F Y');

        $totals = $this->report->totals($filters);
        $link = $this->link($ask->user, 'Open the E-library report', 'reports.elibrary', $filters, 'elibrary.reports');

        if ($totals['opens'] === 0) {
            return $this->answered($ask, 'No E-library PDF was opened in '.$period.'.', [$link]);
        }

        $top = collect($this->report->rows($filters, 5)->items());
        $about = $this->report->describe($top->pluck('document_id'));

        $text = 'In '.$period.': '.$totals['documents'].' '.($totals['documents'] === 1 ? 'PDF was' : 'PDFs were').' opened '
            .$totals['opens'].' '.($totals['opens'] === 1 ? 'time' : 'times').' by '
            .$totals['readers'].' '.($totals['readers'] === 1 ? 'person' : 'people').'.'."\n".'Most opened:';

        foreach ($top as $row) {
            $doc = $about[(int) $row->getAttribute('document_id')] ?? null;
            $where = $doc === null ? '' : trim(implode(', ', array_filter([$doc['class'], $doc['subject']])));
            $opens = (int) $row->getAttribute('opens');

            $text .= "\n".'- '.($doc['title'] ?? 'A removed PDF').($where !== '' ? ' ('.$where.')' : '')
                .($doc['removed'] ?? false ? ' [removed]' : '')
                .': '.$opens.' '.($opens === 1 ? 'time' : 'times');
        }

        return $this->answered($ask, $text, [$link]);
    }

    // ------------------------------------------------------------ games and quiz

    private function comingSoon(Ask $ask): ChatReply
    {
        $lines = [];

        foreach ($this->modules->forUser($ask->user) as $module) {
            // English whatever the app's language: the chatbot answers in English only.
            $name = match ($module['code']) {
                'games' => 'Games',
                'quiz' => 'Quiz',
                default => null,
            };

            if ($name === null) {
                continue;
            }

            $lines[] = match (true) {
                $module['status'] === SmartClassModules::COMING_SOON => $name.': coming soon. Nothing can be opened yet - the school will be told when the first one is added.',
                // Games are played only in the phone app (smart-class-games-plan.md 7 Q1).
                $module['code'] === 'games' => 'Games: open now - games are played in the school mobile app (Smart class → Games). The website only lists them.',
                default => $name.': open now - see Smart class → '.$name.'.',
            };
        }

        if ($lines === []) {
            return $this->denied($ask);
        }

        return $this->answered($ask, implode("\n", $lines));
    }
}
