<?php

namespace App\Services\Chatbot\Saved;

use App\Models\ChatbotQueryPhrasing;
use App\Models\ChatbotSavedQuery;

/**
 * A saved query a question matched (SavedQueries::match), or one picked by
 * its key: the slots are this question's own, so it runs for what was asked
 * now, under the asker's own scope.
 */
final class SavedMatch
{
    /**
     * @param  array<string, int|string|null>  $slots  as QueryRunner::run takes them
     */
    public function __construct(
        public ChatbotSavedQuery $query,
        public ?ChatbotQueryPhrasing $phrasing,
        public array $slots,
        public float $score,
        public string $language,
    ) {}
}
