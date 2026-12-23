<?php

namespace App\Services\Chatbot;

use App\Models\ChatLog;
use App\Models\KbQuestion;
use App\Models\KbSynonym;
use App\Models\User;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Settings -> Bot training: what the bot could not answer, the paraphrases
 * waiting for approval, and the school's own synonyms (plan §5). There is no
 * "teach" any more (owner, 2026-10-05): what the rules cannot answer, Claude
 * classifies (AiTrainer).
 *
 * Learning keeps only the shape of a question (its normalized words) and the
 * key of an answer - never a value from an answer. A "did you mean" choice is
 * one vote; it takes votes from config('chatbot.auto_approve_users')
 * DIFFERENT people to approve a paraphrase, so one person picking the wrong
 * answer three times cannot teach the bot anything.
 */
class TrainingService
{
    public function __construct(
        private readonly Normalizer $normalizer,
        private readonly HelpLibrary $library,
        private readonly HelpAnswers $help,
        private readonly IntentCatalogue $intents,
        private readonly SchoolContext $context,
    ) {}

    /**
     * Questions the bot did not answer, or answered and got a thumbs-down,
     * grouped by their normalized form, most asked first. Those already
     * taught (an approved paraphrase) drop out.
     *
     * @return Collection<int, object{normalized: string, sample: string, count: int, last_asked_at: string}>
     */
    public function unanswered(int $limit = 50): Collection
    {
        $taught = KbQuestion::query()->where('status', KbQuestion::APPROVED)->pluck('normalized')->all();

        return ChatLog::query()
            ->where(fn ($q) => $q->where('outcome', ChatReply::UNANSWERED)->orWhere('helpful', false))
            ->where('normalized', '!=', '')
            ->when($taught !== [], fn ($q) => $q->whereNotIn('normalized', $taught))
            ->selectRaw('normalized, MIN(text) as sample, COUNT(*) as count, MAX(created_at) as last_asked_at')
            ->groupBy('normalized')
            ->orderByDesc('count')
            ->orderByDesc('last_asked_at')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(fn ($row) => (object) [
                'normalized' => (string) $row->normalized,
                'sample' => (string) $row->sample,
                'count' => (int) $row->count,
                'last_asked_at' => (string) $row->last_asked_at,
            ]);
    }

    /**
     * Paraphrases waiting for approval, with the answer's name for the screen
     * (`answer_label`) and where each came from (`source`: people, claude,
     * pack - in practice only people's votes wait; Claude's and a pack's
     * rows are approved when they arrive).
     *
     * @return Collection<int, KbQuestion>
     */
    public function pendingQuestions(): Collection
    {
        return KbQuestion::query()
            ->where('status', KbQuestion::PENDING)
            ->orderByDesc('confirm_count')
            ->orderByDesc('updated_at')
            ->get()
            ->each(function (KbQuestion $q) {
                $q->setAttribute('answer_label', $this->labelFor((string) $q->answer_key));
                $q->setAttribute('source', (string) ($q->getAttribute('source') ?? KbQuestion::SOURCE_PEOPLE));
            });
    }

    public function approveQuestion(int $id, User $by): void
    {
        KbQuestion::query()->findOrFail($id)->forceFill(['status' => KbQuestion::APPROVED, 'decided_by' => $by->id])->save();
    }

    public function rejectQuestion(int $id, User $by): void
    {
        KbQuestion::query()->findOrFail($id)->forceFill(['status' => KbQuestion::REJECTED, 'decided_by' => $by->id])->save();
    }

    /**
     * Every answer a question can be linked to, for the training screen's
     * dropdown: help articles, "where is" entries and data questions.
     *
     * @return list<array{key: string, label: string}>
     */
    public function answerKeys(): array
    {
        $keys = [];

        foreach ($this->library->articles() as $article) {
            $keys[] = ['key' => $article['key'], 'label' => $article['title']];
        }

        foreach ($this->help->menuEntries() as $entry) {
            $keys[] = ['key' => $entry['key'], 'label' => 'Where is: '.$entry['path']];
        }

        foreach ($this->intents->keys() as $key) {
            $keys[] = ['key' => $key, 'label' => 'Data: '.$this->intents->label($key)];
        }

        return $keys;
    }

    /** @return Collection<int, KbSynonym> */
    public function synonyms(): Collection
    {
        return KbSynonym::query()->orderBy('canonical')->orderBy('word')->get();
    }

    public function addSynonym(string $word, string $canonical, User $by): void
    {
        $word = mb_strtolower(trim($word));
        $canonical = mb_strtolower(trim($canonical));

        if ($word === '' || $canonical === '' || $word === $canonical || preg_match('/\s/u', $word)) {
            throw new InvalidArgumentException('A synonym is one word that means a different word.');
        }

        $row = KbSynonym::query()->firstOrNew(['word' => mb_substr($word, 0, 60)]);
        $row->forceFill([
            'school_id' => $row->school_id ?? $this->context->schoolId(),
            'canonical' => mb_substr($canonical, 0, 60),
            'created_by' => $row->created_by ?? $by->id,
        ])->save();

        $this->normalizer->forget();
    }

    public function removeSynonym(int $id): void
    {
        KbSynonym::query()->whereKey($id)->delete();
        $this->normalizer->forget();
    }

    /**
     * One "did you mean" vote: this question means this answer. Approved once
     * enough different people agree; a rejected pair stays rejected.
     */
    public function confirm(ChatLog $log, string $answerKey, User $by): void
    {
        $normalized = (string) $log->normalized;

        if ($normalized === '' || ! $this->isKnownKey($answerKey)) {
            return;
        }

        $needed = max(1, (int) config('chatbot.auto_approve_users', 3));

        $vote = function () use ($log, $normalized, $answerKey, $by, $needed) {
            DB::transaction(function () use ($log, $normalized, $answerKey, $by, $needed) {
                $row = KbQuestion::query()
                    ->where('normalized', $normalized)
                    ->where('answer_key', $answerKey)
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    KbQuestion::create([
                        'school_id' => $this->context->schoolId(),
                        'answer_key' => $answerKey,
                        'text' => (string) $log->text,
                        'normalized' => $normalized,
                        'language' => Phrases::ENGLISH,
                        'status' => $needed <= 1 ? KbQuestion::APPROVED : KbQuestion::PENDING,
                        'confirm_count' => 1,
                        'confirmed_by' => [$by->id],
                        'created_by' => $by->id,
                    ]);

                    return;
                }

                $voters = array_map('intval', (array) $row->confirmed_by);

                if ($row->status !== KbQuestion::PENDING || in_array($by->id, $voters, true)) {
                    return;
                }

                $voters[] = $by->id;

                $row->forceFill([
                    'confirmed_by' => $voters,
                    'confirm_count' => count($voters),
                    'status' => count($voters) >= $needed ? KbQuestion::APPROVED : KbQuestion::PENDING,
                ])->save();
            });
        };

        try {
            $vote();
        } catch (QueryException $e) {
            // Two people creating the same pair at once: the second insert
            // hits the unique key - count its vote on the row that won.
            if (! str_contains($e->getMessage(), 'uq_kb_questions_pair') && (int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }

            $vote();
        }
    }

    /**
     * A question the bot answered for sure (or one a person marked 👍) goes
     * into the knowledge base as a known pairing - question shape -> answer -
     * so the knowledge pack carries it to other schools, answered there
     * without an AI call (owner, 2026-10-05). Only the shape is kept: names
     * are {student}, classes and dates placeholders. Each person counts once;
     * a pairing someone rejected stays rejected.
     */
    public function rememberAnswered(ChatLog $log, User $by): void
    {
        ['shape' => $shape, 'text' => $text] = $this->knowledge($log);
        $key = (string) $log->matched_key;

        if ($log->outcome !== ChatReply::ANSWERED || $key === '' || ! $this->worthKeeping($shape) || ! $this->isKnownKey($key)) {
            return;
        }

        $save = function () use ($shape, $text, $key, $by) {
            DB::transaction(function () use ($shape, $text, $key, $by) {
                $row = KbQuestion::query()->where('normalized', $shape)->where('answer_key', $key)->lockForUpdate()->first();

                if ($row === null) {
                    KbQuestion::create([
                        'school_id' => $this->context->schoolId(),
                        'answer_key' => $key,
                        // Names hidden, as in an AI-learned row: never the question as typed.
                        'text' => $text,
                        'normalized' => $shape,
                        'language' => Phrases::ENGLISH,
                        'status' => KbQuestion::APPROVED,
                        'confirm_count' => 1,
                        'confirmed_by' => [$by->id],
                        'source' => KbQuestion::SOURCE_ANSWERED,
                        'created_by' => $by->id,
                    ]);

                    return;
                }

                $voters = array_map('intval', (array) $row->confirmed_by);

                if ($row->status === KbQuestion::REJECTED || in_array($by->id, $voters, true)) {
                    return;
                }

                $voters[] = $by->id;
                $row->forceFill(['confirmed_by' => $voters, 'confirm_count' => count($voters), 'status' => KbQuestion::APPROVED])->save();
            });
        };

        try {
            $save();
        } catch (QueryException $e) {
            if (! str_contains($e->getMessage(), 'uq_kb_questions_pair') && (int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }

            $save(); // the same pairing saved by another request a moment ago
        }
    }

    /**
     * 👎 on an answer: this person no longer vouches for the pairing. When
     * nobody else does either, it is rejected - kept out of the answers and
     * out of the knowledge pack, so a wrong match does not travel.
     */
    public function forgetAnswered(ChatLog $log, User $by): void
    {
        $key = (string) $log->matched_key;
        $shape = $this->knowledge($log)['shape'];

        if ($shape === '' || $key === '') {
            return;
        }

        DB::transaction(function () use ($shape, $key, $by) {
            $row = KbQuestion::query()->where('normalized', $shape)->where('answer_key', $key)->lockForUpdate()->first();

            if ($row === null || $row->status === KbQuestion::REJECTED) {
                return;
            }

            $others = array_values(array_filter(array_map('intval', (array) $row->confirmed_by), fn (int $id) => $id !== $by->id));

            $row->forceFill([
                'confirmed_by' => $others,
                'confirm_count' => count($others),
                'status' => $others === [] ? KbQuestion::REJECTED : $row->status,
            ])->save();
        });
    }

    /**
     * The knowledge-base shape and text of a logged question (AiTrainer:
     * only real names hidden). Resolved here, not injected: AiTrainer depends on this.
     *
     * @return array{shape: string, text: string}
     */
    private function knowledge(ChatLog $log): array
    {
        $known = app(AiTrainer::class)->knowledgeFor((string) $log->text);

        return ['shape' => trim($known['shape']), 'text' => $known['text']];
    }

    /** Worth keeping: real words beyond the placeholders, and not a ramble. */
    private function worthKeeping(string $shape): bool
    {
        $words = array_values(array_filter(explode(' ', (string) preg_replace('/\{[a-z]+\}/', '', $shape))));

        return count($words) >= 1 && count($words) <= (int) config('chatbot.remember_max_words', 12)
            && preg_match('/\p{L}{2,}/u', implode(' ', $words)) === 1;
    }

    private function isKnownKey(string $key): bool
    {
        return $this->intents->exists($key)
            || $this->library->find($key) !== null
            || $this->help->menuEntry($key) !== null;
    }

    private function labelFor(string $key): string
    {
        foreach ($this->answerKeys() as $row) {
            if ($row['key'] === $key) {
                return $row['label'];
            }
        }

        return $key;
    }
}
