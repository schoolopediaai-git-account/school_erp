<?php

namespace App\Services\Chatbot\Query;

use PhpMyAdmin\SqlParser\Lexer;
use PhpMyAdmin\SqlParser\Parser;
use PhpMyAdmin\SqlParser\Statements\SelectStatement;
use PhpMyAdmin\SqlParser\Token;
use PhpMyAdmin\SqlParser\TokenType;
use Throwable;

/**
 * Wall 2 of chatbot-rag-plan.md §5: whether a query Claude wrote may run.
 *
 * **A whitelist, not a blacklist.** The SQL is read with phpmyadmin/
 * sql-parser and every token must be something this class understands and
 * allows; anything else refuses the whole query. So a keyword nobody thought
 * of (INTO OUTFILE, FOR UPDATE, LOCK IN SHARE MODE, UNION, WITH, a hint) is
 * refused for not being on the list, not for being on a list of bad ones.
 *
 *   - exactly one statement, a SELECT;
 *   - every table a ds_ dataset in this person's menu (no schema prefix);
 *   - every column one of those datasets' columns (or an alias the query
 *     made itself);
 *   - only the functions in FUNCTIONS (no SLEEP, BENCHMARK, LOAD_FILE, NOW,
 *     CURDATE...): dates come as :today, :date, :from... from the IST clock;
 *   - no comments, no @variables, no `?`, no double-quoted strings, no hex
 *     or bit literals; only the named parameters in PARAMS;
 *   - a LIMIT of at most MAX_ROWS, added when missing, lowered when higher.
 *
 * The sql-parser lexer reads ":from" right after "BETWEEN" or a dotted name
 * as a label, so each :param is swapped for a plain marker word before
 * lexing and swapped back after.
 */
final class SqlChecker
{
    public const MAX_ROWS = 500;

    public const MAX_LENGTH = 4000;

    /** The named parameters a query may use (contract); QueryParams fills them. */
    public const PARAMS = ['class_id', 'section_id', 'date', 'from', 'to', 'month_start', 'month_end', 'today', 'gender', 'number'];

    /** Functions a query may call. */
    public const FUNCTIONS = [
        'count', 'sum', 'avg', 'min', 'max', 'round', 'floor', 'ceil', 'ceiling', 'abs',
        'date', 'day', 'month', 'year', 'monthname', 'dayname', 'datediff', 'date_format', 'last_day',
        'concat', 'concat_ws', 'lower', 'upper', 'trim',
        'coalesce', 'ifnull', 'nullif', 'if', 'greatest', 'least',
    ];

    /** Keywords a query may use - lower case, composed ones as the lexer joins them. */
    private const KEYWORDS = [
        'select', 'distinct', 'from', 'where', 'and', 'or', 'not', 'xor',
        'in', 'not in', 'is', 'is not', 'null', 'not null', 'like', 'not like', 'between', 'not between',
        'exists', 'not exists', 'as', 'on', 'group by', 'order by', 'having', 'asc', 'desc', 'limit', 'offset',
        'case', 'when', 'then', 'else', 'end', 'div', 'mod', 'true', 'false',
        'join', 'inner join', 'left join', 'left outer join', 'right join', 'right outer join', 'cross join',
    ];

    private const JOINS = ['join', 'inner join', 'left join', 'left outer join', 'right join', 'right outer join', 'cross join'];

    private const OPERATORS = ['(', ')', ',', '.', '=', '<>', '!=', '<', '>', '<=', '>=', '+', '-', '*', '/', '%'];

    /** What a :param becomes while the SQL is lexed. */
    private const MARK = 'zzchatbotparam_';

    /** @param  array<string, Dataset>  $menu  DatasetCatalogue::menu() */
    public function check(string $sql, array $menu): CheckResult
    {
        try {
            return $this->read($sql, $menu);
        } catch (Throwable) {
            return CheckResult::refused('the SQL could not be read.');
        }
    }

    /**
     * The SQL with each :param turned into `?`, and the param names in the
     * order of the `?`s - for running it. Quoted text is left alone.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function positional(string $sql): array
    {
        $names = [];
        $out = self::swapParams($sql, function (string $name) use (&$names) {
            $names[] = $name;

            return '?';
        });

        return [$out, $names];
    }

    /** @param  array<string, Dataset>  $menu */
    private function read(string $sql, array $menu): CheckResult
    {
        $sql = trim($sql);
        $sql = rtrim(preg_replace('/;\s*$/', '', $sql) ?? $sql);

        if ($sql === '') {
            return CheckResult::refused('the SQL is empty.');
        }

        if (mb_strlen($sql) > self::MAX_LENGTH) {
            return CheckResult::refused('the SQL is too long (at most '.self::MAX_LENGTH.' characters).');
        }

        $marked = self::swapParams($sql, fn (string $name) => self::MARK.$name);

        $lexer = new Lexer($marked);

        if ($lexer->errors !== []) {
            return CheckResult::refused('the SQL could not be read: '.$lexer->errors[0]->getMessage());
        }

        $parser = new Parser($lexer->list);

        if ($parser->errors !== []) {
            return CheckResult::refused('the SQL could not be read: '.$parser->errors[0]->getMessage());
        }

        if (count($parser->statements) !== 1 || ! $parser->statements[0] instanceof SelectStatement) {
            return CheckResult::refused('only one SELECT statement is allowed.');
        }

        /** @var list<Token> $all every token, whitespace included, for writing the SQL back */
        $all = array_values($lexer->list->tokens);
        /** @var list<int> $sig indexes into $all of the tokens that mean something */
        $sig = [];

        foreach ($all as $i => $token) {
            if ($token->type === TokenType::Whitespace || ($token->type === TokenType::Delimiter && $token->token === '')) {
                continue;
            }

            if ($token->type === TokenType::Comment) {
                return CheckResult::refused('comments are not allowed.');
            }

            if ($token->type === TokenType::Delimiter) {
                return CheckResult::refused('only one statement is allowed.');
            }

            $sig[] = $i;
        }

        $tokens = array_map(fn (int $i) => $all[$i], $sig);
        $n = count($tokens);

        // ---- pass 1: tables, their aliases, column aliases -----------------
        /** @var array<int, string> $role position => table|talias|calias */
        $role = [];
        /** @var array<string, ?string> $aliases alias or dataset name => dataset name (null: a derived table) */
        $aliases = [];
        /** @var list<string> $datasets */
        $datasets = [];
        $columnAliases = [];

        $readAlias = function (int $j) use ($tokens, $n, &$role): ?int {
            if ($j < $n && $this->word($tokens[$j]) === 'as') {
                $j++;

                if ($j < $n && $this->isIdentifier($tokens[$j])) {
                    $role[$j] = 'talias';

                    return $j;
                }

                return null;
            }

            if ($j < $n && $this->isIdentifier($tokens[$j]) && ! in_array($this->word($tokens[$j]), self::KEYWORDS, true)) {
                $role[$j] = 'talias';

                return $j;
            }

            return null;
        };

        for ($i = 0; $i < $n; $i++) {
            $word = $this->word($tokens[$i]);

            if ($word !== 'from' && ! in_array($word, self::JOINS, true)) {
                continue;
            }

            $j = $i + 1;

            while (true) {
                if ($j >= $n) {
                    return CheckResult::refused('a table name is missing after '.strtoupper($word).'.');
                }

                if ($this->op($tokens[$j]) === '(') {
                    $close = $this->closing($tokens, $j);

                    if ($close === null) {
                        return CheckResult::refused('a bracket is not closed.');
                    }

                    $alias = $readAlias($close + 1);

                    if ($alias !== null) {
                        $aliases[$this->name($tokens[$alias])] = null;
                    }

                    $after = ($alias ?? $close) + 1;
                } else {
                    if (! $this->isIdentifier($tokens[$j])) {
                        return CheckResult::refused('a table name is missing after '.strtoupper($word).'.');
                    }

                    $table = $this->name($tokens[$j]);

                    if ($j + 1 < $n && $this->op($tokens[$j + 1]) === '.') {
                        return CheckResult::refused('database or schema names are not allowed ('.$table.'.'.$this->name($tokens[$j + 2] ?? $tokens[$j]).'); use only the datasets.');
                    }

                    if ($table === 'information_schema' || $table === 'mysql' || $table === 'performance_schema' || $table === 'sys') {
                        return CheckResult::refused($table.' is not allowed; use only the datasets.');
                    }

                    if (! isset($menu[$table])) {
                        return CheckResult::refused(str_starts_with($table, 'ds_')
                            ? 'dataset '.$table.' is not available to this person.'
                            : 'table '.$table.' is not allowed; use only the datasets ('.implode(', ', array_keys($menu)).').');
                    }

                    $role[$j] = 'table';
                    $aliases[$table] = $table;

                    if (! in_array($table, $datasets, true)) {
                        $datasets[] = $table;
                    }

                    $alias = $readAlias($j + 1);

                    if ($alias !== null) {
                        $aliases[$this->name($tokens[$alias])] = $table;
                    }

                    $after = ($alias ?? $j) + 1;
                }

                // FROM a, b - a comma straight after a table means another one.
                if ($word === 'from' && $after < $n && $this->op($tokens[$after]) === ',') {
                    $j = $after + 1;

                    continue;
                }

                break;
            }
        }

        if ($datasets === []) {
            return CheckResult::refused('the query must read at least one dataset ('.implode(', ', array_keys($menu)).').');
        }

        for ($i = 0; $i < $n; $i++) {
            if (isset($role[$i]) || ! $this->isIdentifier($tokens[$i])) {
                continue;
            }

            $prev = $i > 0 ? $tokens[$i - 1] : null;
            $next = $i + 1 < $n ? $tokens[$i + 1] : null;

            // SELECT x AS name - and the implicit form: SELECT COUNT(*) n, s.name n2.
            $explicit = $prev !== null && $this->word($prev) === 'as';
            $implicit = $prev !== null && ($this->op($prev) === ')' || $this->word($prev) === 'end' || $prev->type === TokenType::String || $prev->type === TokenType::Number
                    || ($this->isIdentifier($prev) && ! in_array($this->word($prev), self::KEYWORDS, true) && ! ($next !== null && $this->op($next) === '.')))
                && ($next === null || $this->op($next) === ',' || $this->op($next) === ')' || $this->word($next) === 'from')
                && ! str_starts_with($this->name($tokens[$i]), self::MARK);

            if ($explicit || $implicit) {
                $role[$i] = 'calias';
                $columnAliases[] = $this->name($tokens[$i]);
            }
        }

        // ---- pass 2: every token must be one this class allows -------------
        $columnsOf = fn (string $dataset) => $menu[$dataset]->columnNames();
        $allColumns = array_values(array_unique(array_merge(...array_map($columnsOf, $datasets))));
        $params = [];
        $depth = 0;
        $limitAt = null;

        for ($i = 0; $i < $n; $i++) {
            $token = $tokens[$i];
            $prev = $i > 0 ? $tokens[$i - 1] : null;
            $next = $i + 1 < $n ? $tokens[$i + 1] : null;

            switch ($token->type) {
                case TokenType::Operator:
                    $op = $this->op($token);

                    if (! in_array($op, self::OPERATORS, true)) {
                        return CheckResult::refused('the operator '.$token->token.' is not allowed.');
                    }

                    if ($op === '(') {
                        $depth++;
                    } elseif ($op === ')') {
                        $depth--;
                    }

                    continue 2;

                case TokenType::String:
                    if (($token->flags & Token::FLAG_STRING_SINGLE_QUOTES) === 0) {
                        return CheckResult::refused('use single quotes for text (\'like this\').');
                    }

                    continue 2;

                case TokenType::Number:
                    if (($token->flags & (Token::FLAG_NUMBER_HEX | Token::FLAG_NUMBER_BINARY)) !== 0) {
                        return CheckResult::refused('hex and bit numbers are not allowed.');
                    }

                    continue 2;

                case TokenType::Bool:
                    continue 2;

                case TokenType::Symbol:
                    if (($token->flags & Token::FLAG_SYMBOL_VARIABLE) !== 0 || ($token->flags & Token::FLAG_SYMBOL_SYSTEM) !== 0) {
                        return CheckResult::refused('variables (@x) are not allowed.');
                    }

                    if (($token->flags & Token::FLAG_SYMBOL_PARAMETER) !== 0) {
                        return CheckResult::refused('use the named parameters ('.$this->paramList().'), not ?.');
                    }

                    if (($token->flags & Token::FLAG_SYMBOL_BACKTICK) === 0) {
                        return CheckResult::refused('the symbol '.$token->token.' is not allowed.');
                    }

                    break;

                case TokenType::Keyword:
                case TokenType::None:
                    break;

                default:
                    return CheckResult::refused('the SQL could not be read near "'.$token->token.'".');
            }

            if (isset($role[$i])) {
                continue;
            }

            $name = $this->name($token);
            $quoted = $token->type === TokenType::Symbol;
            $word = $quoted ? null : $this->word($token);

            // A named parameter.
            if (! $quoted && str_starts_with($name, self::MARK)) {
                $param = substr($name, strlen(self::MARK));

                if (! in_array($param, self::PARAMS, true)) {
                    return CheckResult::refused('the parameter :'.$param.' is not allowed; use only '.$this->paramList().'.');
                }

                if (! in_array($param, $params, true)) {
                    $params[] = $param;
                }

                continue;
            }

            // A structural keyword - even before a bracket (IN (, EXISTS (, AND ().
            if ($word !== null && in_array($word, self::KEYWORDS, true)) {
                if ($word === 'limit' && $depth === 0) {
                    $limitAt = $i;
                }

                continue;
            }

            // A function call.
            if ($next !== null && $this->op($next) === '(') {
                if ($quoted || ! in_array($word, self::FUNCTIONS, true)) {
                    return CheckResult::refused('the function '.strtoupper($name).'() is not allowed.');
                }

                continue;
            }

            // A keyword of SQL this class does not allow: INTO, FOR UPDATE, UNION...
            if (! $quoted && $token->type === TokenType::Keyword && ($token->flags & (Token::FLAG_KEYWORD_RESERVED | Token::FLAG_KEYWORD_COMPOSED)) !== 0
                && ! ($prev !== null && $this->op($prev) === '.')) {
                return CheckResult::refused(strtoupper($word).' is not allowed.');
            }

            // alias.column
            if ($prev !== null && $this->op($prev) === '.') {
                $qualifier = $i >= 2 ? $this->name($tokens[$i - 2]) : '';
                $dataset = $aliases[$qualifier] ?? null;
                $allowed = $dataset === null ? array_merge($allColumns, $columnAliases) : $columnsOf($dataset);

                if (! in_array($name, $allowed, true)) {
                    return CheckResult::refused('column '.$qualifier.'.'.$name.' is not in '.($dataset ?? 'that table').'.');
                }

                continue;
            }

            // The alias before a dot.
            if ($next !== null && $this->op($next) === '.') {
                if (! array_key_exists($name, $aliases)) {
                    return CheckResult::refused($name.' is not a dataset or alias of this query.');
                }

                continue;
            }

            if (in_array($name, $allColumns, true) || in_array($name, $columnAliases, true)) {
                continue;
            }

            return CheckResult::refused(in_array($word, ['now', 'curdate', 'current_date', 'current_timestamp', 'current_time', 'sysdate', 'localtime', 'localtimestamp', 'utc_date', 'utc_timestamp'], true)
                ? strtoupper($name).' is not allowed; use :today, :date, :from or :to.'
                : 'column '.$name.' is not in '.implode(', ', $datasets).'.');
        }

        // ---- LIMIT ----------------------------------------------------------
        $limit = self::MAX_ROWS;
        $replace = [];
        $append = '';

        if ($limitAt === null) {
            $append = ' LIMIT '.self::MAX_ROWS;
        } else {
            $first = $tokens[$limitAt + 1] ?? null;
            $countAt = $limitAt + 1;

            if ($first !== null && isset($tokens[$limitAt + 2]) && $this->op($tokens[$limitAt + 2]) === ',') {
                $countAt = $limitAt + 3;
            }

            $count = $tokens[$countAt] ?? null;

            foreach ([$first, $count] as $number) {
                if ($number === null || $number->type !== TokenType::Number || ($number->flags & (Token::FLAG_NUMBER_FLOAT | Token::FLAG_NUMBER_NEGATIVE | Token::FLAG_NUMBER_APPROXIMATE)) !== 0) {
                    return CheckResult::refused('LIMIT must be a plain whole number.');
                }
            }

            $limit = (int) $count->value;

            if ($limit > self::MAX_ROWS || $limit < 1) {
                $limit = self::MAX_ROWS;
                $replace[$sig[$countAt]] = (string) self::MAX_ROWS;
            }
        }

        // ---- the SQL written back, and its normalised hash -------------------
        $out = '';
        $tableAt = [];

        foreach ($role as $at => $what) {
            if ($what === 'table') {
                $tableAt[$sig[$at]] = true;
            }
        }

        foreach ($all as $i => $token) {
            if ($token->type === TokenType::Delimiter && $token->token === '') {
                continue;
            }

            $text = $replace[$i] ?? $token->token;

            // Dataset names as the CTEs are named: lower case.
            if (($tableAt[$i] ?? false) === true) {
                $text = $this->name($token);
            }

            if (($token->type === TokenType::None || $token->type === TokenType::Keyword) && str_starts_with(strtolower($text), self::MARK)) {
                $text = ':'.substr(strtolower($text), strlen(self::MARK));
            }

            $out .= $text;
        }

        $out = rtrim($out).$append;

        return new CheckResult(
            ok: true,
            reason: null,
            datasets: $datasets,
            params: $params,
            sql: $out,
            hash: sha1($this->normalise($tokens, $role, $replace, $sig, $append)),
            limit: $limit,
        );
    }

    /**
     * The query as one canonical line: keywords and functions upper case,
     * names lower case, table aliases t1, t2... and column aliases c1, c2...
     * in order of first use, one space between tokens.
     *
     * @param  list<Token>  $tokens
     * @param  array<int, string>  $role
     * @param  array<int, string>  $replace
     * @param  list<int>  $sig
     */
    private function normalise(array $tokens, array $role, array $replace, array $sig, string $append): string
    {
        $tableAliases = [];
        $columnAliases = [];

        foreach ($tokens as $i => $token) {
            if (($role[$i] ?? null) === 'talias') {
                $tableAliases[$this->name($token)] ??= 't'.(count($tableAliases) + 1);
            } elseif (($role[$i] ?? null) === 'calias') {
                $columnAliases[$this->name($token)] ??= 'c'.(count($columnAliases) + 1);
            }
        }

        $parts = [];

        foreach ($tokens as $i => $token) {
            $raw = $replace[$sig[$i]] ?? $token->token;

            // "ds_students AS s" and "ds_students s" are the same query.
            if ($this->word($token) === 'as' && in_array($role[$i + 1] ?? null, ['talias', 'calias'], true)) {
                continue;
            }

            if ($token->type === TokenType::None || $token->type === TokenType::Keyword || ($token->type === TokenType::Symbol && ($token->flags & Token::FLAG_SYMBOL_BACKTICK) !== 0)) {
                $name = $this->name($token);

                if (str_starts_with($name, self::MARK)) {
                    $parts[] = ':'.substr($name, strlen(self::MARK));
                } elseif (isset($tableAliases[$name]) && ($role[$i] ?? null) !== 'table') {
                    $parts[] = $tableAliases[$name];
                } elseif (isset($columnAliases[$name])) {
                    $parts[] = $columnAliases[$name];
                } elseif (in_array($name, self::KEYWORDS, true) || in_array($name, self::FUNCTIONS, true)) {
                    $parts[] = strtoupper($name);
                } else {
                    $parts[] = $name;
                }

                continue;
            }

            $parts[] = $token->type === TokenType::Bool ? strtoupper($raw) : $raw;
        }

        return implode(' ', $parts).($append !== '' ? ' '.trim($append) : '');
    }

    /** Swap each :name outside quotes for $to(name). */
    private static function swapParams(string $sql, callable $to): string
    {
        $out = '';
        $length = strlen($sql);
        $quote = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($quote !== null) {
                $out .= $char;

                if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
                    $out .= $sql[++$i];
                } elseif ($char === $quote) {
                    // A doubled quote is a quote inside the text.
                    if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                        $out .= $sql[++$i];
                    } else {
                        $quote = null;
                    }
                }

                continue;
            }

            if ($char === '\'' || $char === '"' || $char === '`') {
                $quote = $char;
                $out .= $char;

                continue;
            }

            if ($char === ':' && preg_match('/\G:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $m, 0, $i) === 1
                && ($i === 0 || ! preg_match('/[A-Za-z0-9_:]/', $sql[$i - 1]))) {
                $out .= $to(strtolower($m[1]));
                $i += strlen($m[0]) - 1;

                continue;
            }

            $out .= $char;
        }

        return $out;
    }

    /** The lower-case word a keyword or plain name stands for ('left join'); '' for anything else. */
    private function word(Token $token): string
    {
        if ($token->type !== TokenType::Keyword && $token->type !== TokenType::None) {
            return '';
        }

        return strtolower((string) preg_replace('/\s+/', ' ', trim($token->token)));
    }

    /** A name as written, lower case (`backticks` taken off). */
    private function name(Token $token): string
    {
        if ($token->type === TokenType::Symbol && ($token->flags & Token::FLAG_SYMBOL_BACKTICK) !== 0) {
            return strtolower((string) $token->value);
        }

        return strtolower(trim($token->token));
    }

    /** A plain or `quoted` name - not a composed keyword (LEFT JOIN), not an operator. */
    private function isIdentifier(Token $token): bool
    {
        if ($token->type === TokenType::Symbol) {
            return ($token->flags & Token::FLAG_SYMBOL_BACKTICK) !== 0;
        }

        return ($token->type === TokenType::None || $token->type === TokenType::Keyword)
            && ($token->flags & Token::FLAG_KEYWORD_COMPOSED) === 0
            && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $token->token) === 1;
    }

    private function op(Token $token): ?string
    {
        return $token->type === TokenType::Operator ? $token->token : null;
    }

    /** @param  list<Token>  $tokens */
    private function closing(array $tokens, int $open): ?int
    {
        $depth = 0;

        for ($i = $open, $n = count($tokens); $i < $n; $i++) {
            $op = $this->op($tokens[$i]);

            if ($op === '(') {
                $depth++;
            } elseif ($op === ')' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }

    private function paramList(): string
    {
        return implode(' ', array_map(fn (string $p) => ':'.$p, self::PARAMS));
    }
}
