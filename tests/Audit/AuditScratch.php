<?php

declare(strict_types=1);

namespace Tests\Audit;

use Prosper202\Audit\AuditContext;
use Prosper202\Audit\AuditedMysqli;

/** The scratch database, with connections that keep the audit log and ones that do not. */
trait AuditScratch
{
    use \Tests\Report\ScratchReportDatabase;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    protected function setUp(): void
    {
        self::requireScratch();
        foreach (['202_audit_log', '202_audit_chain', '202_audit_state', '202_aff_networks', '202_api_keys'] as $table) {
            self::q("DELETE FROM $table");
        }
        self::q('DELETE FROM 202_users WHERE user_id BETWEEN 7001 AND 7009');
        self::user(7001);
        self::user(7002);
    }

    private static function open(?AuditContext $who = null): AuditedMysqli
    {
        $db = new AuditedMysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $db->query(self::$strict);
        $who ??= self::person(7001);
        $db->watch(static fn (): AuditContext => $who);

        return $db;
    }

    private static function person(int $user): AuditContext
    {
        return new AuditContext(AuditContext::USER, $user, $user, AuditContext::sessionRef('s' . $user), 'ui', '/tracking202/setup/test.php');
    }

    /** @return list<array<string, mixed>> */
    private static function lines(): array
    {
        $rows = self::$db->query('SELECT * FROM 202_audit_log ORDER BY audit_id')->fetch_all(MYSQLI_ASSOC);

        return array_map(static fn (array $r): array => [
            $r['entity'], $r['entity_id'], $r['action'], (int) $r['user_id'], json_decode((string) $r['fields'], true),
        ], $rows);
    }

    private static function tally(string $table, string $where = '1'): int
    {
        return (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE $where")->fetch_row()[0];
    }
}
