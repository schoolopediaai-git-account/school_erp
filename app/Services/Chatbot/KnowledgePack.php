<?php

namespace App\Services\Chatbot;

use App\Models\KbQuestion;
use App\Models\KbSynonym;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A school's learning as a file another school can import: the approved
 * question shapes with their answer keys, and the learned synonyms. Each
 * school is its own install of the same code, so what an AI taught one
 * school (paid for once) can be reused everywhere.
 *
 * The pack holds no personal data: no school name, no user ids, no typed
 * question text - only shapes, which already have names as {student} and
 * long numbers as {number}. A shape learned from people's votes before
 * AI learning existed may still hold a typed name, so every shape is run past
 * this school's names again on export (PeopleNames).
 *
 * Import is idempotent: an entry already present is skipped, so importing
 * the same pack twice adds nothing the second time. An entry for an answer
 * this install does not have (a help doc it lacks) is skipped too, and a
 * pairing this school rejected stays rejected.
 */
final class KnowledgePack
{
    public const FORMAT = 'school-erp-chatbot-pack';

    public const VERSION = 1;

    public function __construct(
        private readonly TrainingService $training,
        private readonly Normalizer $normalizer,
        private readonly SchoolContext $context,
    ) {}

    /**
     * @return array{format: string, version: int, exported_at: string, app_version: ?string, questions: list<array{shape: string, answer_key: string, language: string, source: string}>, synonyms: list<array{word: string, canonical: string, source: string}>}
     */
    public function export(): array
    {
        $names = app(PeopleNames::class);
        $questions = [];

        foreach (KbQuestion::query()->where('status', KbQuestion::APPROVED)->orderBy('normalized')->orderBy('answer_key')->get() as $row) {
            $shape = $this->scrub((string) $row->normalized, $names);

            if ($shape === '') {
                continue;
            }

            $questions[$shape."\0".$row->answer_key] = [
                'shape' => $shape,
                'answer_key' => (string) $row->answer_key,
                'language' => Phrases::ENGLISH,
                'source' => (string) ($row->getAttribute('source') ?? KbQuestion::SOURCE_PEOPLE),
            ];
        }

        $synonyms = [];

        foreach (KbSynonym::query()->orderBy('word')->get() as $row) {
            $word = (string) $row->word;

            if ($names->isName($word)) {
                continue;
            }

            $synonyms[] = [
                'word' => $word,
                'canonical' => (string) $row->canonical,
                'source' => (string) ($row->getAttribute('source') ?? KbQuestion::SOURCE_PEOPLE),
            ];
        }

        $version = config('app.version');

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => now()->toIso8601String(),
            'app_version' => is_scalar($version) && (string) $version !== '' ? (string) $version : null,
            'questions' => array_values($questions),
            'synonyms' => $synonyms,
        ];
    }

    /**
     * $onProgress($done, $total, $phase) as it goes, for a progress bar:
     * phase "questions" (questions looked at) then "synonyms" (words looked
     * at). Null does nothing.
     *
     * @param  array<mixed>  $pack
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{added: int, updated: int, skipped: int, synonyms: int}
     *
     * @throws InvalidArgumentException when the file is not a pack this install reads
     */
    public function import(array $pack, User $by, ?callable $onProgress = null): array
    {
        if (($pack['format'] ?? null) !== self::FORMAT) {
            throw new InvalidArgumentException('This file is not a chatbot knowledge pack.');
        }

        if (! is_int($pack['version'] ?? null) || $pack['version'] < 1 || $pack['version'] > self::VERSION) {
            throw new InvalidArgumentException('This knowledge pack was made by a newer version of the software. Update this install first.');
        }

        if (! is_array($pack['questions'] ?? []) || ! is_array($pack['synonyms'] ?? [])) {
            throw new InvalidArgumentException('This knowledge pack is damaged.');
        }

        $known = array_fill_keys(array_column($this->training->answerKeys(), 'key'), true);
        $result = ['added' => 0, 'updated' => 0, 'skipped' => 0, 'synonyms' => 0];

        DB::transaction(function () use ($pack, $by, $known, $onProgress, &$result) {
            $questions = array_values((array) ($pack['questions'] ?? []));
            $total = count($questions);

            if ($onProgress !== null) {
                $onProgress(0, $total, 'questions');
            }

            foreach ($questions as $index => $entry) {
                $result[$this->importQuestion($entry, $known, $by)]++;

                if ($onProgress !== null) {
                    $onProgress($index + 1, $total, 'questions');
                }
            }

            $synonyms = array_values((array) ($pack['synonyms'] ?? []));
            $total = count($synonyms);

            if ($onProgress !== null) {
                $onProgress(0, $total, 'synonyms');
            }

            foreach ($synonyms as $index => $entry) {
                $result['synonyms'] += $this->importSynonym($entry, $by) ? 1 : 0;

                if ($onProgress !== null) {
                    $onProgress($index + 1, $total, 'synonyms');
                }
            }
        });

        if ($result['synonyms'] > 0) {
            $this->normalizer->forget();
        }

        return $result;
    }

    /**
     * @param  array<string, true>  $known
     * @return 'added'|'updated'|'skipped'
     */
    private function importQuestion(mixed $entry, array $known, User $by): string
    {
        if (! is_array($entry) || ! is_string($entry['shape'] ?? null) || ! is_string($entry['answer_key'] ?? null)) {
            return 'skipped';
        }

        $shape = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($entry['shape'])));
        $key = $entry['answer_key'];
        // English only (owner, 2026-10-22): an older pack's 'hg' or 'hi' rows
        // come in as English.
        $language = Phrases::ENGLISH;

        if ($shape === '' || mb_strlen($shape) > 400 || ! isset($known[$key])) {
            return 'skipped';
        }

        $row = KbQuestion::query()->where('normalized', $shape)->where('answer_key', $key)->first();

        if ($row !== null) {
            if ($row->status !== KbQuestion::PENDING) {
                return 'skipped'; // approved already, or rejected here - this school's call
            }

            $row->forceFill(['status' => KbQuestion::APPROVED, 'decided_by' => $by->id])->save();

            return 'updated';
        }

        try {
            KbQuestion::create([
                'school_id' => $this->context->schoolId(),
                'answer_key' => $key,
                'text' => $shape,
                'normalized' => $shape,
                'language' => $language,
                'status' => KbQuestion::APPROVED,
                'confirm_count' => 0,
                'confirmed_by' => [],
                'source' => KbQuestion::SOURCE_PACK,
                'created_by' => $by->id,
                'decided_by' => $by->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            return 'skipped';
        }

        return 'added';
    }

    private function importSynonym(mixed $entry, User $by): bool
    {
        if (! is_array($entry) || ! is_string($entry['word'] ?? null) || ! is_string($entry['canonical'] ?? null)) {
            return false;
        }

        $word = mb_strtolower(trim($entry['word']));
        $canonical = mb_strtolower(trim($entry['canonical']));

        if (! preg_match('/^\p{L}{2,60}$/u', $word) || $word === $canonical
            || $this->normalizer->isKnownWord($word)
            || ! $this->normalizer->isCanonical($canonical)
            || KbSynonym::query()->where('word', $word)->exists()) {
            return false;
        }

        KbSynonym::create([
            'school_id' => $this->context->schoolId(),
            'word' => $word,
            'canonical' => $canonical,
            'source' => KbQuestion::SOURCE_PACK,
            'created_by' => $by->id,
        ]);

        return true;
    }

    /** A shape with this school's names as {student} and long numbers as {number}. */
    private function scrub(string $shape, PeopleNames $names): string
    {
        $out = [];

        foreach (explode(' ', $shape) as $piece) {
            $piece = match (true) {
                $piece === '' => '',
                (bool) preg_match('/^\d{6,}$/', $piece) => '{number}',
                // A word the vocabulary knows ("father", "class") is never a name here.
                ! str_starts_with($piece, '{') && ctype_alpha($piece) && ! $this->normalizer->isKnownWord($piece) && $names->isName($piece) => '{student}',
                default => $piece,
            };

            if ($piece !== '' && end($out) !== $piece) {
                $out[] = $piece;
            }
        }

        return implode(' ', $out);
    }
}
