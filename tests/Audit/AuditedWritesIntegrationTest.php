<?php

declare(strict_types=1);

namespace Tests\Audit;

use PHPUnit\Framework\TestCase;
use Prosper202\Audit\AuditedMysqli;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * A write and its line in the audit log are committed together or not at all.
 *
 * @group integration
 */
final class AuditedWritesIntegrationTest extends TestCase
{
    use AuditScratch;

    private const ADD = "INSERT INTO 202_aff_networks SET user_id = 7001, aff_network_name = 'Topsecret', aff_network_time = 5, dni_network_id = 0";

    public function testAWriteOfOneStatementIsLoggedByNameAndKeepsItsInsertId(): void
    {
        $db = self::open();
        self::assertTrue($db->query(self::ADD));
        $id = AuditedMysqli::insertIdOf($db);
        self::assertSame(1, AuditedMysqli::affectedRowsOf($db));
        self::assertSame(1, self::tally('202_aff_networks', "aff_network_id = $id"));
        self::assertSame([['aff-networks', (string) $id, 'create', 7001, ['aff_network_name', 'aff_network_time', 'dni_network_id', 'user_id']]], self::lines());
        $raw = json_encode(self::$db->query('SELECT entity, entity_id, fields, details, operation, actor_ref FROM 202_audit_log')->fetch_all());
        self::assertStringNotContainsString('Topsecret', (string) $raw);
        self::assertStringNotContainsString('s7001', (string) $raw);
    }

    public function testAPreparedWriteIsReadWhenItRuns(): void
    {
        $db = self::open();
        $db->query(self::ADD);
        $id = AuditedMysqli::insertIdOf($db);
        $stmt = $db->prepare('UPDATE 202_aff_networks SET aff_network_name = ? WHERE aff_network_id = ? AND user_id = ?');
        $name = 'a';
        $row = 0;
        $user = 7001;
        $stmt->bind_param('sii', $name, $row, $user);
        $row = $id;
        self::assertTrue($stmt->execute());
        self::assertSame(1, $stmt->affected_rows);
        self::assertTrue($stmt->execute(), 'a write that changes nothing');
        $stmt->close();
        self::assertSame([['aff-networks', (string) $id, 'update', 7001, ['aff_network_name']]], array_slice(self::lines(), 1));
    }

    public function testATransactionsLinesComeAndGoWithIt(): void
    {
        $db = self::open();
        $conn = new Connection($db);
        try {
            $conn->transaction(function () use ($db): void {
                $db->query(self::ADD);
                throw new \DomainException('no');
            });
        } catch (\DomainException) {
        }
        self::assertSame([], self::lines());
        self::assertSame(0, self::tally('202_aff_networks'));

        $conn->transaction(function () use ($db, $conn): void {
            $db->query(self::ADD);
            try {
                $conn->withSavepoint(function () use ($db): void {
                    $db->query("UPDATE 202_users SET user_email = 'x@example.com' WHERE user_id = 7001");
                    throw new \DomainException('no');
                });
            } catch (\DomainException) {
            }
            self::assertSame([], self::lines(), 'nothing is stored before the commit');
        });
        self::assertSame(['aff-networks'], array_column(self::lines(), 0));
        self::assertSame('rp7001@example.com', self::$db->query('SELECT user_email FROM 202_users WHERE user_id = 7001')->fetch_row()[0]);
    }

    public function testAWriteWhoseLineCannotBeStoredIsNotMade(): void
    {
        self::q('ALTER TABLE 202_audit_log RENAME TO 202_audit_log_away');
        try {
            $db = self::open();
            foreach (
                [
                static fn () => $db->query(self::ADD),
                static fn () => (new Connection($db))->transaction(static fn () => $db->query(self::ADD)),
                ] as $write
            ) {
                try {
                    $write();
                    self::fail('the write was made');
                } catch (QueryException $e) {
                    self::assertStringContainsString('was not saved, because its line in the audit log could not be stored', $e->getMessage());
                }
                self::assertSame(0, self::tally('202_aff_networks'));
            }
            // Until the upgrade has made the tables, writes go on.
            self::q('DELETE FROM 202_version');
            self::q("INSERT INTO 202_version SET version = '1.9.82'");
            $log = ini_set('error_log', $file = (string) tempnam(sys_get_temp_dir(), 'audit'));
            try {
                self::assertTrue($db->query(self::ADD));
            } finally {
                ini_set('error_log', (string) $log);
                self::q('DELETE FROM 202_version');
            }
            self::assertSame(1, self::tally('202_aff_networks'));
            self::assertStringContainsString('1 change(s) were made without a line', (string) file_get_contents($file));
        } finally {
            self::q('ALTER TABLE 202_audit_log_away RENAME TO 202_audit_log');
        }
    }

    public function testAFailedWriteKeepsItsErrorAndHoldsNoTransaction(): void
    {
        $db = self::open();
        self::assertFalse($db->query('INSERT INTO 202_aff_networks SET no_such_column = 1'));
        self::assertSame(1054, $db->errno);
        self::assertStringContainsString('no_such_column', $db->error);
        self::assertFalse($db->prepare('INSERT INTO 202_aff_networks SET no_such_column = ?'));
        self::assertSame(1054, $db->errno);
        // A savepoint outlives its statement only inside a transaction (MySQL has no @@in_transaction).
        self::assertTrue($db->query('SAVEPOINT held'));
        self::assertFalse($db->query('ROLLBACK TO SAVEPOINT held'));
        self::assertSame(1305, $db->errno);
        self::assertTrue($db->query(self::ADD));
        self::assertCount(1, self::lines());
    }

    public function testAKeyThatIsAWordInAQuotedValueIsNotRead(): void
    {
        $db = self::open();
        $db->query("INSERT INTO 202_aff_networks (user_id, aff_network_name, aff_network_time, dni_network_id) VALUES (7001, 'a\\'), (user_pass, secret', 5, 0)");
        self::assertSame(['aff_network_name', 'aff_network_time', 'dni_network_id', 'user_id'], self::lines()[0][4]);
    }
}
