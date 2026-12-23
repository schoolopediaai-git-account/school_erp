<?php

namespace App\Services\Chatbot;

use Illuminate\Container\Attributes\Scoped;

/**
 * A question reduced to its shape: canonical words, slots as placeholders
 * ({class}, {section}, {month}, {date}), a name as {student}. "6 A ki aaj ki
 * hajiri" and "7 B ki aaj ki attendance" have one shape, so the training
 * queue groups them and a learned paraphrase never depends on a child's
 * name, a class or a date.
 *
 * One definition, read by the chatbot when it logs and looks up a question
 * and by Bot training when an admin teaches one - two copies would drift
 * and a taught question would never match again.
 */
#[Scoped]
final class QuestionShape
{
    private bool $vocabularyLoaded = false;

    public function __construct(
        private readonly Normalizer $normalizer,
        private readonly SlotParser $slots,
        private readonly KnowledgeIndex $index,
    ) {}

    /**
     * The question's tokens, its slots, and which tokens the slots used -
     * with the fuzzy step's vocabulary loaded first.
     *
     * @return array{0: list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>, 1: Slots, 2: array<int, string>}
     */
    public function read(string $text): array
    {
        if (! $this->vocabularyLoaded) {
            $this->normalizer->useVocabulary($this->index->vocabulary());
            $this->vocabularyLoaded = true;
        }

        $tokens = $this->normalizer->tokens($text);
        [$slots, $used] = $this->slots->parse($tokens);
        $slots->numbers = array_values(array_unique([...SlotParser::numbersIn($text), ...$slots->numbers]));

        return [$tokens, $slots, $used];
    }

    /** The shape of a typed question, every possible name as {student}. */
    public function of(string $text): string
    {
        [$tokens, $slots, $used] = $this->read($text);

        return $this->fromTokens($tokens, $used, $slots->nameWords);
    }

    /**
     * @param  list<array{raw: string, word: ?string, known: bool, fuzzy: bool}>  $tokens
     * @param  array<int, string>  $used
     * @param  list<string>  $nameWords
     */
    public function fromTokens(array $tokens, array $used, array $nameWords): string
    {
        $out = [];

        foreach ($tokens as $i => $t) {
            $piece = match (true) {
                isset($used[$i]) => $used[$i],
                in_array($t['raw'], $nameWords, true) => '{student}',
                default => (string) $t['word'],
            };

            if ($piece !== '' && end($out) !== $piece) {
                $out[] = $piece;
            }
        }

        return mb_substr(implode(' ', $out), 0, 400);
    }
}
