<?php

declare(strict_types=1);

namespace OpenTelemetry\Tests\Instrumentation\PDO\Unit;

use OpenTelemetry\Contrib\Instrumentation\PDO\SqlQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlQueryTest extends TestCase
{
    #[DataProvider('literals')]
    public function test_literals_are_replaced(?string $system, string $sql, string $text): void
    {
        $this->assertSame($text, SqlQuery::literal($sql, $system)->text);
    }

    public static function literals(): iterable
    {
        yield 'string' => [null, "SELECT * FROM users WHERE name = 'alice'", 'SELECT * FROM users WHERE name = ?'];
        yield 'string with a doubled quote' => [null, "SELECT 'it''s', 1", 'SELECT ?, ?'];
        yield 'string that is not closed' => [null, "SELECT * FROM t WHERE a = 'secret", 'SELECT * FROM t WHERE a = ?'];
        yield 'integer' => [null, 'SELECT * FROM t LIMIT 10 OFFSET 20', 'SELECT * FROM t LIMIT ? OFFSET ?'];
        yield 'decimal and exponent' => [null, 'SELECT 1.5, .5, 2e10, 1.5E-3', 'SELECT ?, ?, ?, ?'];
        yield 'negative number' => [null, 'SELECT -5', 'SELECT -?'];
        yield 'hexadecimal number' => [null, 'SELECT 0x1F', 'SELECT ?'];
        yield 'hexadecimal string' => [null, "SELECT X'1F', x'ab'", 'SELECT ?, ?'];
        yield 'binary string' => [null, "SELECT B'0101'", 'SELECT ?'];
        yield 'national string' => ['microsoft.sql_server', "SELECT N'text'", 'SELECT ?'];
        yield 'date and time' => [null, "SELECT DATE '2024-01-31', TIMESTAMP '2024-01-31 10:00:00'", 'SELECT DATE ?, TIMESTAMP ?'];
        yield 'interval' => ['mysql', 'SELECT NOW() - INTERVAL 1 DAY', 'SELECT NOW() - INTERVAL ? DAY'];
        yield 'boolean' => [null, 'SELECT * FROM t WHERE a = TRUE AND b = false', 'SELECT * FROM t WHERE a = ? AND b = ?'];
        yield 'a column named like a boolean' => [null, 'SELECT t.true FROM t', 'SELECT t.true FROM t'];
        yield 'null is not a value' => [null, 'SELECT * FROM t WHERE a IS NULL', 'SELECT * FROM t WHERE a IS NULL'];
        yield 'a name with a digit in it' => [null, 'SELECT col1 FROM t2 WHERE a1 = 3', 'SELECT col1 FROM t2 WHERE a1 = ?'];
        yield 'list of values' => [null, "SELECT * FROM t WHERE a IN (1, 2,3) AND b in ('x','y')", 'SELECT * FROM t WHERE a IN (?) AND b in (?)'];
        yield 'list of one value' => [null, 'SELECT * FROM t WHERE a IN (1)', 'SELECT * FROM t WHERE a IN (?)'];
        yield 'placeholders are kept' => ['postgresql', 'SELECT * FROM t WHERE a = ? AND b = :name AND c = $1', 'SELECT * FROM t WHERE a = ? AND b = :name AND c = $1'];
        yield 'quoted names are kept' => ['postgresql', 'SELECT "first name", `c` FROM "my table"', 'SELECT "first name", `c` FROM "my table"'];
        yield 'mysql string in double quotes' => ['mysql', 'SELECT * FROM t WHERE a = "secret"', 'SELECT * FROM t WHERE a = ?'];
        yield 'mariadb string in double quotes' => ['mariadb', 'SELECT * FROM t WHERE a = "secret"', 'SELECT * FROM t WHERE a = ?'];
        yield 'mysql escaped quote' => ['mysql', "SELECT 'a\\'b', 2", 'SELECT ?, ?'];
        yield 'mysql string that ends in a backslash' => ['mysql', "SELECT 'secret\\", 'SELECT ?'];
        yield 'a backslash is not an escape elsewhere' => ['postgresql', "SELECT 'a\\', 2", 'SELECT ?, ?'];
        yield 'postgresql escape string' => ['postgresql', "SELECT E'a\\'b', 2", 'SELECT ?, ?'];
        yield 'postgresql dollar string' => ['postgresql', "SELECT \$\$it's\$\$, \$tag\$ a \$\$ b \$tag\$, 2", 'SELECT ?, ?, ?'];
        yield 'postgresql cast' => ['postgresql', "SELECT '1'::int, a::text", 'SELECT ?::int, a::text'];
        yield 'sql server name in brackets' => ['microsoft.sql_server', 'SELECT [col 1] FROM [my table 2] WHERE a = 1', 'SELECT [col 1] FROM [my table 2] WHERE a = ?'];
        yield 'postgresql array' => ['postgresql', 'SELECT ARRAY[1, 2]', 'SELECT ARRAY[?, ?]'];
        yield 'quote in a line comment' => [null, "SELECT 1 -- it's\nFROM t WHERE a = 'x'", "SELECT ? -- it's\nFROM t WHERE a = ?"];
        yield 'quote in a block comment' => [null, "SELECT /* it's */ 'x'", "SELECT /* it's */ ?"];
        yield 'mysql hash comment' => ['mysql', "SELECT 1 # it's\n, 'x'", "SELECT ? # it's\n, ?"];
        yield 'variables are kept' => ['mysql', 'SELECT @rank := @rank + 1, @@version', 'SELECT @rank := @rank + ?, @@version'];
        yield 'several statements' => [null, "INSERT INTO t VALUES (1, 'a'); INSERT INTO t VALUES (2, 'b')", 'INSERT INTO t VALUES (?, ?); INSERT INTO t VALUES (?, ?)'];
        yield 'empty' => [null, '', ''];
    }

    public function test_parameterized_text_is_kept(): void
    {
        $query = SqlQuery::parameterized("SELECT * FROM users WHERE type = 'admin' AND id = ?", 'mysql');

        $this->assertSame("SELECT * FROM users WHERE type = 'admin' AND id = ?", $query->text);
        $this->assertSame('SELECT users', $query->summary);
    }

    #[DataProvider('summaries')]
    public function test_summary(?string $system, string $sql, ?string $summary): void
    {
        $this->assertSame($summary, SqlQuery::literal($sql, $system)->summary);
        $this->assertSame($summary, SqlQuery::parameterized($sql, $system)->summary);
    }

    public static function summaries(): iterable
    {
        // The examples of the conventions.
        yield 'one operation' => [null, 'SELECT * FROM wuser_table WHERE username = ?', 'SELECT wuser_table'];
        yield 'several operations' => [null, 'INSERT INTO shipping_details (order_id, address) SELECT order_id, address FROM orders WHERE order_id = ?', 'INSERT shipping_details SELECT orders'];
        yield 'several tables' => [null, 'SELECT * FROM songs, artists WHERE songs.artist_id == artists.id', 'SELECT songs artists'];
        yield 'subquery in place of a table' => [null, 'SELECT order_date FROM (SELECT * FROM orders o JOIN customers c ON o.customer_id = c.customer_id)', 'SELECT SELECT orders customers'];
        yield 'quoted names' => ['postgresql', "SELECT * FROM \"song list\", 'artists'", "SELECT \"song list\" 'artists'"];

        yield 'case is kept' => [null, 'select * from Users', 'select Users'];
        yield 'no table' => [null, 'SELECT 1', 'SELECT'];
        yield 'qualified name' => [null, 'SELECT * FROM public.users u', 'SELECT public.users'];
        yield 'quoted qualified name' => ['mysql', 'SELECT * FROM `db`.`users`', 'SELECT `db`.`users`'];
        yield 'aliases' => [null, 'SELECT * FROM a AS x, b y JOIN c z ON 1 = 1', 'SELECT a b c'];
        yield 'joins' => [null, 'SELECT * FROM a LEFT OUTER JOIN b ON a.id = b.id INNER JOIN c USING (id)', 'SELECT a b c'];
        yield 'subquery in a condition' => [null, 'SELECT * FROM a WHERE id IN (SELECT a_id FROM b)', 'SELECT a SELECT b'];
        yield 'union' => [null, 'SELECT * FROM a UNION ALL SELECT * FROM b', 'SELECT a SELECT b'];
        yield 'update' => [null, 'UPDATE users SET name = ? WHERE id = ?', 'UPDATE users'];
        yield 'update with a subquery' => [null, 'UPDATE t SET v = (SELECT max(z) FROM w)', 'UPDATE t SELECT w'];
        yield 'delete' => [null, 'DELETE FROM users WHERE id = ?', 'DELETE users'];
        yield 'insert' => [null, 'INSERT INTO users (id, name) VALUES (?, ?)', 'INSERT users'];
        yield 'upsert' => ['mysql', 'INSERT INTO t (a) VALUES (1) ON DUPLICATE KEY UPDATE a = 2', 'INSERT t'];
        yield 'locking read' => [null, 'SELECT * FROM t FOR UPDATE', 'SELECT t'];
        yield 'merge' => [null, 'MERGE INTO tgt USING src ON tgt.id = src.id WHEN MATCHED THEN UPDATE SET a = 1', 'MERGE tgt src'];
        yield 'common table expressions' => [null, 'WITH a AS (SELECT * FROM x), b AS (SELECT * FROM y) SELECT * FROM a JOIN b ON 1 = 1 JOIN z ON 1 = 1', 'SELECT x SELECT y SELECT z'];
        yield 'common table expression before an update' => [null, 'WITH a AS (SELECT 1 FROM x) UPDATE t SET v = 1', 'SELECT x UPDATE t'];
        yield 'from in a function' => [null, 'SELECT EXTRACT(YEAR FROM created) FROM t', 'SELECT t'];
        yield 'is distinct from' => [null, 'SELECT * FROM t WHERE a IS DISTINCT FROM b AND c IS NOT DISTINCT FROM d', 'SELECT t'];
        yield 'function named like an operation' => ['mysql', "SELECT INSERT('abc', 1, 1, 'x'), replace(a, 'b', 'c') FROM t", 'SELECT t'];
        yield 'values in place of a table' => ['postgresql', 'SELECT * FROM (VALUES (1), (2)) AS v, t', 'SELECT t'];
        yield 'function in place of a table' => ['postgresql', 'SELECT * FROM generate_series(1, 3) g, t', 'SELECT generate_series t'];
        yield 'create table' => [null, 'CREATE TABLE IF NOT EXISTS users (id INT PRIMARY KEY)', 'CREATE TABLE users'];
        yield 'create table from a query' => [null, 'CREATE TEMPORARY TABLE t AS SELECT * FROM u', 'CREATE TABLE t SELECT u'];
        yield 'create view' => [null, 'CREATE OR REPLACE VIEW v AS SELECT * FROM t', 'CREATE VIEW v SELECT t'];
        yield 'alter table' => [null, 'ALTER TABLE users ADD COLUMN age INT', 'ALTER TABLE users'];
        yield 'drop tables' => [null, 'DROP TABLE IF EXISTS a, b', 'DROP TABLE a b'];
        yield 'truncate' => [null, 'TRUNCATE users', 'TRUNCATE users'];
        yield 'truncate table' => [null, 'TRUNCATE TABLE users', 'TRUNCATE TABLE users'];
        yield 'foreign key actions are not operations' => [null, 'CREATE TABLE a (b INT REFERENCES c (id) ON DELETE CASCADE ON UPDATE CASCADE)', 'CREATE TABLE a'];
        yield 'call' => ['mysql', 'CALL get_customer(?)', 'CALL get_customer'];
        yield 'execute' => ['microsoft.sql_server', 'EXEC [dbo].[GetCustomer] @id = 5', 'EXEC [dbo].[GetCustomer]'];
        yield 'another command' => ['mysql', "SET NAMES 'utf8mb4'", 'SET'];
        yield 'several statements' => [null, 'DELETE FROM a; INSERT INTO b VALUES (1)', 'DELETE a INSERT b'];
        yield 'comments are skipped' => [null, "/* from x */ SELECT * -- from y\nFROM t", 'SELECT t'];
        yield 'a variable is not a table' => ['mysql', 'SELECT a INTO @v FROM t', 'SELECT t'];
        yield 'empty' => [null, '', null];
        yield 'only a comment' => [null, '-- nothing', null];
    }

    public function test_summary_is_cut_between_names(): void
    {
        $tables = array_map(static fn (int $i): string => 'table_number_' . $i, range(1, 60));
        $summary = SqlQuery::literal('SELECT * FROM ' . implode(', ', $tables), null)->summary;

        $this->assertNotNull($summary);
        $this->assertLessThanOrEqual(SqlQuery::MAX_SUMMARY_LENGTH, strlen($summary));
        $this->assertSame('SELECT ' . implode(' ', array_slice($tables, 0, 16)), $summary);
    }

    public function test_text_is_limited_in_size(): void
    {
        $query = SqlQuery::literal('SELECT * FROM t WHERE a IN (' . str_repeat('?, ', 5000) . "'secret')", null);
        $this->assertLessThanOrEqual(SqlQuery::MAX_TEXT_LENGTH, strlen($query->text));
        $this->assertStringStartsWith('SELECT * FROM t WHERE a IN (?, ?', $query->text);

        $query = SqlQuery::parameterized('SELECT * FROM t WHERE a = ? -- ' . str_repeat('é', 5000), null);
        $this->assertLessThanOrEqual(SqlQuery::MAX_TEXT_LENGTH, strlen($query->text));
        $this->assertTrue(mb_check_encoding($query->text, 'UTF-8'));
    }

    public function test_text_is_utf8(): void
    {
        $latin1 = mb_convert_encoding('rückwärts', 'ISO-8859-1', 'UTF-8');

        $this->assertTrue(mb_check_encoding(SqlQuery::literal("SELECT {$latin1} FROM t", null)->text, 'UTF-8'));
        $this->assertTrue(mb_check_encoding(SqlQuery::parameterized("SELECT '{$latin1}' FROM t", null)->text, 'UTF-8'));
    }

    /**
     * The limits of PCRE can stop a query from being read. Nothing in it is then known to be safe.
     */
    public function test_query_that_cannot_be_read_is_not_reported(): void
    {
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_set('pcre.backtrack_limit', '1');

        try {
            $literal = SqlQuery::literal("SELECT 'secret' FROM t", null);
            $parameterized = SqlQuery::parameterized('SELECT * FROM t WHERE a = ?', null);
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        $this->assertSame('?', $literal->text);
        $this->assertNull($literal->summary);
        $this->assertNull($parameterized->summary);
        $this->assertSame('SELECT ?', SqlQuery::literal("SELECT 'secret'", null)->text);
    }
}
