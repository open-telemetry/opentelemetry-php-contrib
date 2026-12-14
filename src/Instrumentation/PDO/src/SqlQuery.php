<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Instrumentation\PDO;

use function count;
use function implode;
use function in_array;
use function mb_convert_encoding;
use function mb_strcut;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\DbIncubatingAttributes;
use function preg_match_all;
use function preg_replace;
use function strlen;
use function strtolower;
use function strtoupper;
use function substr;

/**
 * What a span reports about a SQL query: `db.query.text` and `db.query.summary`.
 *
 * The conventions ask that the text of a query is only collected when its literals are replaced,
 * unless the query is parameterized, and that the summary lists the query's operations and their
 * targets in the order they appear, as in `INSERT shipping_details SELECT orders`.
 *
 * The query is not parsed in full. It is split into tokens, which is enough to find every literal,
 * and the summary is read off the keywords that introduce an operation or a table. A query this
 * does not understand gets a shorter summary, never a wrong literal in its text.
 *
 * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/database-spans.md#sanitization-of-dbquerytext
 * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.45.0/docs/db/database-spans.md#generating-a-summary-of-the-query
 *
 * @internal
 */
final class SqlQuery
{
    /**
     * The conventions ask for a limit on the size of the text. A longer query is cut to this many
     * bytes before it is read, so that the cost of reading it is bounded too.
     */
    public const MAX_TEXT_LENGTH = 8192;

    /** The conventions' limit for a summary that is made by reading the query. */
    public const MAX_SUMMARY_LENGTH = 255;

    private const WHITESPACE = 'w';
    private const COMMENT = 'c';
    private const STRING = 's';
    private const NUMBER = 'n';
    private const QUOTED_IDENTIFIER = 'q';
    private const WORD = 'i';
    private const OTHER = 'o';

    /** Operations that are recognised wherever they start a statement or a subquery. */
    private const NESTED_OPERATIONS = ['INSERT' => true, 'UPDATE' => true, 'DELETE' => true, 'MERGE' => true];

    /** Operations that are followed by what they act on. */
    private const OPERATIONS_WITH_TARGET = ['UPDATE' => true, 'CALL' => true, 'EXEC' => true, 'EXECUTE' => true];

    private const DEFINITION_OPERATIONS = ['CREATE' => true, 'ALTER' => true, 'DROP' => true, 'TRUNCATE' => true];

    /** The kinds of object a definition names, which are kept as part of the operation: `CREATE TABLE`. */
    private const DEFINITION_OBJECTS = [
        'TABLE' => true, 'VIEW' => true, 'INDEX' => true, 'DATABASE' => true, 'SCHEMA' => true, 'PROCEDURE' => true,
        'FUNCTION' => true, 'SEQUENCE' => true, 'TRIGGER' => true, 'TYPE' => true, 'EXTENSION' => true,
    ];

    /** Words between a definition and the name of what it defines, which are left out. */
    private const DEFINITION_MODIFIERS = [
        'TEMPORARY' => true, 'TEMP' => true, 'UNIQUE' => true, 'OR' => true, 'REPLACE' => true, 'MATERIALIZED' => true,
        'GLOBAL' => true, 'LOCAL' => true, 'UNLOGGED' => true, 'IF' => true, 'NOT' => true, 'EXISTS' => true,
        'CONCURRENTLY' => true, 'FULLTEXT' => true, 'SPATIAL' => true, 'CLUSTERED' => true, 'NONCLUSTERED' => true,
        'VIRTUAL' => true,
    ];

    /** Words that start what stands in the place of a table, and so are not the name of one. */
    private const NOT_TARGETS = ['SELECT' => true, 'VALUES' => true, 'WITH' => true];

    /** Words that can stand between `FROM` and the name of a table. */
    private const TARGET_MODIFIERS = ['ONLY' => true, 'LATERAL' => true, 'TABLE' => true];

    /** @var array<string, non-empty-string> */
    private static array $patterns = [];

    /**
     * @param string $text `db.query.text`
     * @param string|null $summary `db.query.summary`, or null for a query with no operation to name
     */
    private function __construct(
        public readonly string $text,
        public readonly ?string $summary,
    ) {
    }

    /**
     * A query that takes its values as parameters, as a prepared statement does. Its text is kept as
     * it is: the conventions take the use of parameters as the sign that the values are not in it.
     *
     * @param string|null $system `db.system.name`, which decides how the query is read
     */
    public static function parameterized(string $sql, ?string $system): self
    {
        $sql = self::limit($sql);

        return new self(self::utf8($sql), self::summarize(self::tokens($sql, $system)));
    }

    /**
     * A query that is sent as it is, and can have values in it. Every literal in its text is
     * replaced by `?`.
     *
     * @param string|null $system `db.system.name`, which decides how the query is read
     */
    public static function literal(string $sql, ?string $system): self
    {
        $tokens = self::tokens(self::limit($sql), $system);

        return new self(self::utf8(self::sanitize($tokens)), self::summarize($tokens));
    }

    private static function limit(string $sql): string
    {
        return strlen($sql) > self::MAX_TEXT_LENGTH ? substr($sql, 0, self::MAX_TEXT_LENGTH) : $sql;
    }

    /**
     * A query is a string of bytes, and an attribute has to be UTF-8 to be exported.
     */
    private static function utf8(string $text): string
    {
        $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');

        // Converting can make the text longer, and can leave half a character where it was cut.
        return strlen($text) > self::MAX_TEXT_LENGTH ? mb_strcut($text, 0, self::MAX_TEXT_LENGTH, 'UTF-8') : $text;
    }

    /**
     * @return list<array{string, string}> the kind of each token and its text, which together are the whole query
     */
    private static function tokens(string $sql, ?string $system): array
    {
        if (preg_match_all(self::pattern($system), $sql, $matches, PREG_SET_ORDER) === false) {
            // Not read, so nothing in it is known to be safe to report.
            return [[self::STRING, $sql]];
        }

        $tokens = [];
        /** @var array{0: string, MARK: string} $match */
        foreach ($matches as $match) {
            $tokens[] = [$match['MARK'], $match[0]];
        }

        return $tokens;
    }

    /**
     * The expression that splits a query into tokens. Each alternative ends in a mark that names the
     * kind of token it matched. A string that is not closed runs to the end of the query, so that
     * what is in it is never taken for anything else.
     *
     * @return non-empty-string
     */
    private static function pattern(?string $system): string
    {
        $mysql = in_array($system, [DbAttributes::DB_SYSTEM_NAME_VALUE_MYSQL, DbAttributes::DB_SYSTEM_NAME_VALUE_MARIADB], true);
        $postgresql = $system === DbAttributes::DB_SYSTEM_NAME_VALUE_POSTGRESQL;
        $brackets = in_array($system, [DbAttributes::DB_SYSTEM_NAME_VALUE_MICROSOFT_SQL_SERVER, DbIncubatingAttributes::DB_SYSTEM_NAME_VALUE_SQLITE], true);

        $key = ($mysql ? 'm' : '') . ($postgresql ? 'p' : '') . ($brackets ? 'b' : '');
        if (isset(self::$patterns[$key])) {
            return self::$patterns[$key];
        }

        $quoted = static fn (string $quote): string => $quote . '[^' . $quote . ']*+(?:' . $quote . $quote . '[^' . $quote . ']*+)*+(?:' . $quote . '|\z)';
        $escaped = static fn (string $quote): string => $quote . '[^' . $quote . '\\\\]*+(?:(?:' . $quote . $quote . '|\\\\(?:.|\z))[^' . $quote . '\\\\]*+)*+(?:' . $quote . '|\z)';

        $alternatives = [
            '\s++(*:' . self::WHITESPACE . ')',
            '--[^\r\n]*+(*:' . self::COMMENT . ')',
            '/\*.*?(?:\*/|\z)(*:' . self::COMMENT . ')',
        ];
        if ($mysql) {
            $alternatives[] = '\#[^\r\n]*+(*:' . self::COMMENT . ')';
        }
        if ($postgresql) {
            // A string between dollar signs, as in $$text$$ or $tag$text$tag$.
            $alternatives[] = '\$(?<tag>(?:[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+)?)\$.*?(?:\$\k<tag>\$|\z)(*:' . self::STRING . ')';
        }
        // A string that takes backslash escapes whatever the database: E'text'.
        $alternatives[] = '[Ee]' . $escaped("'") . '(*:' . self::STRING . ')';
        // A string, with the letter that makes it a national, binary, hexadecimal or Unicode one.
        $alternatives[] = '(?:[NnBbXx]|[Uu]&)?+' . ($mysql ? $escaped("'") : $quoted("'")) . '(*:' . self::STRING . ')';
        // MySQL reads text between double quotes as a string, and the others as a name.
        $alternatives[] = $mysql
            ? $escaped('"') . '(*:' . self::STRING . ')'
            : $quoted('"') . '(*:' . self::QUOTED_IDENTIFIER . ')';
        $alternatives[] = $quoted('`') . '(*:' . self::QUOTED_IDENTIFIER . ')';
        if ($brackets) {
            $alternatives[] = '\[[^\]]*+(?:\]|\z)(*:' . self::QUOTED_IDENTIFIER . ')';
        }
        $alternatives[] = '(?:0[xX][0-9A-Fa-f]++|(?:\d++(?:\.\d*+)?+|\.\d++)(?:[eE][+-]?+\d++)?+)(*:' . self::NUMBER . ')';
        // Parameters and variables: $1, :name, @name. A cast, as in ::text, is kept whole with them.
        $alternatives[] = '(?:\$\d++|[:@]{1,2}[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*+)(*:' . self::OTHER . ')';
        $alternatives[] = '[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*+(*:' . self::WORD . ')';
        $alternatives[] = '.(*:' . self::OTHER . ')';

        return self::$patterns[$key] = '~(?:' . implode('|', $alternatives) . ')~s';
    }

    /**
     * @param list<array{string, string}> $tokens
     */
    private static function sanitize(array $tokens): string
    {
        $text = '';
        $last = count($tokens) - 1;
        foreach ($tokens as $i => [$kind, $token]) {
            if ($kind === self::STRING || $kind === self::NUMBER) {
                $text .= '?';

                continue;
            }
            if ($kind === self::WORD && ($token[0] === 't' || $token[0] === 'T' || $token[0] === 'f' || $token[0] === 'F')) {
                $upper = strtoupper($token);
                // A boolean, unless it is part of a name such as `settings.true`.
                if (($upper === 'TRUE' || $upper === 'FALSE')
                    && ($i === 0 || $tokens[$i - 1][1] !== '.')
                    && ($i === $last || $tokens[$i + 1][1] !== '.')) {
                    $text .= '?';

                    continue;
                }
            }
            $text .= $token;
        }

        // The conventions allow a list of values to be reported as one, which keeps a long list short.
        return preg_replace('~\b(IN\s*+\(\s*+\?)(?:\s*+,\s*+\?)++(\s*+\))~i', '$1$2', $text) ?? $text;
    }

    /**
     * @param list<array{string, string}> $all
     */
    private static function summarize(array $all): ?string
    {
        /** @var list<array{string, string}> $tokens */
        $tokens = [];
        foreach ($all as $token) {
            if ($token[0] !== self::WHITESPACE && $token[0] !== self::COMMENT) {
                $tokens[] = $token;
            }
        }
        $count = count($tokens);

        /** @var list<string> $parts the operations and targets, in the order they appear */
        $parts = [];
        $length = 0;
        // One entry for each open parenthesis: whether FROM, JOIN and INTO in it name a table, and
        // whether what it closes stood where a table does, so that an alias or a comma can follow.
        /** @var list<array{bool, bool}> $stack */
        $stack = [];
        /** @var array<string, true> $expressions the names of common table expressions, which are not tables */
        $expressions = [];
        $start = true;              // at the start of a statement
        $expect = false;            // the next name is a target
        $after = 0;                 // 1 after a target, 2 after its alias
        $definition = false;        // between CREATE, ALTER, DROP or TRUNCATE and the name of what it defines
        $merge = false;             // in a MERGE, where USING names a table
        $with = false;              // in the list of common table expressions of a WITH
        $named = false;             // the next name is that of a common table expression
        $previous = '';
        $beforePrevious = '';

        for ($i = 0; $i < $count; $i++) {
            [$kind, $token] = $tokens[$i];
            $word = $kind === self::WORD ? strtoupper($token) : null;
            $isName = $kind === self::WORD || $kind === self::QUOTED_IDENTIFIER || $kind === self::STRING;
            $part = null;

            if ($expect && $token === '(') {
                // A subquery or a group of joins, where a table would be.
                $stack[] = [true, true];
            } elseif ($expect && $definition && $word !== null && isset(self::DEFINITION_OBJECTS[$word]) && $parts !== []) {
                $part = [$token, true];
            } elseif ($expect && $word !== null && (isset(self::TARGET_MODIFIERS[$word]) || ($definition && isset(self::DEFINITION_MODIFIERS[$word])))) {
                // Not the name yet.
            } elseif ($expect && $isName && ($word === null || !isset(self::NOT_TARGETS[$word]))) {
                // The name, with what qualifies it: schema.table.
                $name = $token;
                while ($i + 2 < $count && $tokens[$i + 1][1] === '.' && in_array($tokens[$i + 2][0], [self::WORD, self::QUOTED_IDENTIFIER], true)) {
                    $name .= '.' . $tokens[$i + 2][1];
                    $i += 2;
                }
                if (!isset($expressions[strtolower($name)])) {
                    $part = [$name, false];
                }
                $expect = false;
                $definition = false;
                $after = 1;
            } elseif ($after === 1 && $word === 'AS') {
                // The alias follows.
            } elseif ($after !== 0 && $token === ',') {
                $expect = true;
                $after = 0;
            } elseif ($after === 1 && $token === '(') {
                // The columns of the table, or the arguments of a function that stands for one.
                $stack[] = [false, true];
                $after = 0;
            } elseif ($after === 1 && $isName && !self::introducesTarget($word, $merge) && $word !== 'SELECT') {
                $after = 2;
            } else {
                $expect = false;
                $after = 0;

                if ($token === '(') {
                    $stack[] = [false, false];
                } elseif ($token === ')') {
                    $closed = array_pop($stack);
                    if ($closed !== null && $closed[1]) {
                        $after = 1;
                    }
                } elseif ($token === ';') {
                    $start = true;
                    $stack = [];
                    $definition = $merge = $with = $named = false;
                } elseif ($token === ',' && $with && $stack === []) {
                    $named = true;
                } elseif ($word !== null && $start) {
                    $start = false;
                    if ($word === 'WITH') {
                        $with = $named = true;
                    } else {
                        $part = [$token, false];
                        $expect = isset(self::OPERATIONS_WITH_TARGET[$word]) || isset(self::DEFINITION_OPERATIONS[$word]);
                        $definition = isset(self::DEFINITION_OPERATIONS[$word]);
                        $merge = $word === 'MERGE';
                    }
                } elseif ($word !== null && $named && $stack === []) {
                    if ($word !== 'RECURSIVE') {
                        $expressions[strtolower($token)] = true;
                        $named = false;
                    }
                } elseif ($word === 'SELECT'
                    || ($word !== null && isset(self::NESTED_OPERATIONS[$word])
                        && ($previous === '(' || $previous === ')')
                        && ($tokens[$i + 1][1] ?? '') !== '(')) {
                    // A query in parentheses, after a WITH, or after the INSERT it provides the rows of.
                    $part = [$token, false];
                    if ($stack !== []) {
                        $stack[count($stack) - 1][0] = true;
                    }
                    if ($stack === []) {
                        $with = $named = false;
                    }
                    $expect = $word === 'UPDATE';
                    $merge = $merge || $word === 'MERGE';
                } elseif (self::introducesTarget($word, $merge)
                    && ($stack === [] || $stack[count($stack) - 1][0])
                    && !($word === 'FROM' && $previous === 'DISTINCT' && ($beforePrevious === 'IS' || $beforePrevious === 'NOT'))) {
                    // Not the FROM of EXTRACT(YEAR FROM created), which is in parentheses that hold no query.
                    $expect = true;
                }
            }
            $start = $start && $token === ';';

            if ($part !== null) {
                [$text, $joinsOperation] = $part;
                $length += strlen($text) + ($parts === [] ? 0 : 1);
                if ($length > self::MAX_SUMMARY_LENGTH) {
                    // A summary is cut between its parts, and never within one.
                    break;
                }
                if ($joinsOperation) {
                    $parts[count($parts) - 1] .= ' ' . $text;
                } else {
                    $parts[] = $text;
                }
            }

            $beforePrevious = $previous;
            $previous = $word ?? ($kind === self::OTHER ? $token : '');
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    private static function introducesTarget(?string $word, bool $merge): bool
    {
        return $word === 'FROM' || $word === 'JOIN' || $word === 'INTO' || ($merge && $word === 'USING');
    }
}
