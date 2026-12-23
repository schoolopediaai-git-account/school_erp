<?php

namespace App\Services\Chatbot\Query;

/** What SqlChecker said about one query (chatbot-rag-contract.md, Checker). */
final class CheckResult
{
    /**
     * @param  list<string>  $datasets  ds_ names used
     * @param  list<string>  $params  named params in order of first appearance, e.g. ['class_id', 'date']
     */
    public function __construct(
        public bool $ok,
        /** Short English reason, safe to show Claude ("column s.aadhaar is not in ds_students"). */
        public ?string $reason = null,
        public array $datasets = [],
        public array $params = [],
        /** The checked SQL with LIMIT ensured (≤ 500). */
        public string $sql = '',
        /** sha1 of the normalised SQL (spaces, case of keywords, alias names) - for dedupe. */
        public string $hash = '',
        /** The row limit the SQL ends with - QueryRunner reads "truncated" from it. */
        public int $limit = SqlChecker::MAX_ROWS,
    ) {}

    public static function refused(string $reason): self
    {
        return new self(false, $reason);
    }
}
