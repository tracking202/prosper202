<?php

declare(strict_types=1);

namespace Tests\Audit;

use PHPUnit\Framework\TestCase;
use Prosper202\Audit\WriteStatement;
use Tests\Support\AssembledStrings;
use Tests\Support\SourceScan;

final class WriteStatementTest extends TestCase
{
    /** @return iterable<string, array{string, string, array<string, list<string>>, array<string, mixed>, bool}> */
    public static function statements(): iterable
    {
        yield 'insert, columns and values' => ['INSERT INTO `202_a` (`x`, y) VALUES (?, 5)', 'create', ['202_a' => ['x', 'y']], ['x' => 0, 'y' => '5'], true];
        yield 'insert, two rows' => ['INSERT INTO 202_a (x) VALUES (?), (?)', 'create', ['202_a' => ['x']], ['x' => 0], false];
        yield 'insert set' => ["INSERT IGNORE INTO 202_a SET x = 'a, y = 1', z = NOW()", 'create', ['202_a' => ['x', 'z']], ['x' => 'a, y = 1'], true];
        yield 'insert select' => ['INSERT INTO 202_a (x) SELECT y FROM 202_b WHERE z = 1', 'create', ['202_a' => ['x']], [], false];
        yield 'upsert' => ['INSERT INTO 202_a (x, y) VALUES (?, ?) ON DUPLICATE KEY UPDATE y = VALUES(y)', 'create', ['202_a' => ['x', 'y']], ['x' => 0, 'y' => 1], true];
        yield 'update' => ['UPDATE 202_a SET x = ?, y = y + 1 WHERE id = ? AND user_id = 3 LIMIT 1', 'update', ['202_a' => ['x', 'y']], ['id' => 1, 'user_id' => '3'], false];
        yield 'update, or names no one row' => ['UPDATE 202_a SET x = 1 WHERE id = 2 OR id = 3', 'update', ['202_a' => ['x']], [], false];
        yield 'update, joined' => ['UPDATE 202_a AS a INNER JOIN 202_b b ON b.id = a.id SET a.x = 1, b.y = 2 WHERE a.id = 7', 'update', ['202_a' => ['x'], '202_b' => ['y']], ['id' => '7'], false];
        yield 'update, a list' => ['UPDATE 202_a SET x = 1 WHERE id IN (1, 2)', 'update', ['202_a' => ['x']], [], false];
        yield 'update, a value from a subquery' => ['UPDATE 202_a SET x = (SELECT y FROM 202_b WHERE id = 4) WHERE id = 5', 'update', ['202_a' => ['x']], ['id' => '5'], false];
        yield 'delete' => ['DELETE FROM 202_a WHERE id = ?', 'delete', ['202_a' => []], ['id' => 0], false];
        yield 'delete, joined' => ['DELETE a FROM 202_a a LEFT JOIN 202_b b ON b.id = a.id WHERE b.id IS NULL', 'delete', ['202_a' => []], [], false];
        yield 'delete using' => ['DELETE FROM a USING 202_a a JOIN 202_b b ON a.id = b.id', 'delete', ['202_a' => []], [], false];
        yield 'replace' => ['REPLACE INTO 202_a (x) VALUES (1)', 'create', ['202_a' => ['x']], ['x' => '1'], true];
        yield 'truncate' => ['TRUNCATE TABLE 202_a', 'delete', ['202_a' => []], [], false];
        yield 'a comment first' => ["/* INSERT INTO 202_b */ -- x\n UPDATE db.202_a SET x = 1", 'update', ['202_a' => ['x']], [], false];
    }

    /**
     * @dataProvider statements
     * @param array<string, list<string>> $targets
     * @param array<string, mixed> $placed
     */
    public function testAWriteIsRead(string $sql, string $action, array $targets, array $placed, bool $oneRow): void
    {
        $read = WriteStatement::read($sql);
        self::assertNotNull($read);
        self::assertSame([$action, $targets, $oneRow], [$read->action, $read->targets, $read->oneRow]);
        self::assertSame($placed, array_intersect_key($read->placed, $placed));
        self::assertSame([], array_diff_key(array_filter($read->placed, static fn (mixed $v): bool => $v !== null), $placed));
    }

    public function testAReadIsNoWrite(): void
    {
        foreach (["SELECT 'UPDATE 202_a SET x = 1'", 'SHOW TABLES', 'SET @x = 1', 'CREATE TABLE 202_a (x INT)', 'WITH t AS (SELECT 1) SELECT * FROM t', 'ROLLBACK TO SAVEPOINT p'] as $sql) {
            self::assertNull(WriteStatement::read($sql), $sql);
        }
    }

    /** Every write in the tree whose table is in its text: the reader names that table, and every column it is given is a name. */
    public function testEveryWriteInTheTreeIsRead(): void
    {
        $read = 0;
        $wrong = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            foreach (AssembledStrings::of($source) as $string) {
                $sql = str_replace(AssembledStrings::UNREAD, 'unread', $string['text']);
                if (preg_match('/\A\s*(?:INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|UPDATE(?:\s+IGNORE)?|DELETE\s+FROM)\s+`?(202_\w+)`?\s+(?!TO\b)\S/i', $sql, $m) !== 1) {
                    continue;
                }
                if (
                    preg_match('/\A\s*(?:UPDATE|INSERT)\b.*?(?:202_\w+`?\s+\(?(?:SET\s*)?(?:unread|\z)|202_\w*unread|\AUPDATE 202_\w+ \()/is', $sql) === 1
                    || preg_match('/\A\s*UPDATE\s+202_\w+\s+\(/i', $sql) === 1
                ) {
                    continue; // its columns are put in at runtime, or it is a label
                }
                $read++;
                $found = WriteStatement::read($sql);
                $columns = $found === null ? [] : array_merge(...array_values($found->targets));
                if (
                    $found === null || !isset($found->targets[strtolower($m[1])]) || preg_grep('/\A[a-z]\w*\z/', $columns, PREG_GREP_INVERT) !== []
                    || (stripos(ltrim($sql), 'DELETE') !== 0 && $columns === [])
                ) {
                    $wrong[] = $path . ':' . $string['line'] . ' ' . substr((string) preg_replace('/\s+/', ' ', $sql), 0, 160);
                }
            }
        }
        self::assertGreaterThan(500, $read);
        self::assertSame([], $wrong);
    }
}
