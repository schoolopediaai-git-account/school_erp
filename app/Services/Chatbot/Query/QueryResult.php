<?php

namespace App\Services\Chatbot\Query;

/** What one run of a chatbot query gave (chatbot-rag-contract.md, Runner). */
final class QueryResult
{
    /**
     * @param  list<string>  $columns
     * @param  list<list<string|int|float|null>>  $rows  at most SqlChecker::MAX_ROWS
     * @param  list<string>  $datasets
     */
    public function __construct(
        public bool $ok,
        /** Short English reason (checker refusal, missing param, timeout). */
        public ?string $error = null,
        public array $columns = [],
        public array $rows = [],
        /** Rows returned. */
        public int $count = 0,
        /** Hit the LIMIT: there may be more rows than shown. */
        public bool $truncated = false,
        public array $datasets = [],
        public string $hash = '',
    ) {}

    /** @param  list<string>  $datasets */
    public static function failed(string $error, array $datasets = [], string $hash = ''): self
    {
        return new self(false, $error, datasets: $datasets, hash: $hash);
    }
}
