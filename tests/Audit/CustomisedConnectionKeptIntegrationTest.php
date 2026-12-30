<?php

declare(strict_types=1);

namespace Tests\Audit;

use PHPUnit\Framework\TestCase;
use Prosper202\Audit\AuditTrail;

/**
 * A config that sets its connection up itself keeps that connection: opening
 * another for the audit log would lose what it set.
 *
 * @group integration
 */
final class CustomisedConnectionKeptIntegrationTest extends TestCase
{
    use AuditScratch;

    public function testTheSessionSettingsOfACustomisedConfigSurvive(): void
    {
        $held = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $held->query("SET SESSION time_zone = '+03:00'");
        $config = new class ($held) {
            public function __construct(private \mysqli $_connection)
            {
            }

            public function getConnection(): \mysqli
            {
                return $this->_connection;
            }
        };
        $log = ini_set('error_log', '/dev/null');
        try {
            $answered = AuditTrail::watchPage($config, 'tracking202/setup/test.php');
        } finally {
            ini_set('error_log', (string) $log);
        }

        self::assertSame($held, $answered);
        self::assertSame($held, $config->getConnection());
        self::assertSame('+03:00', $answered->query('SELECT @@SESSION.time_zone AS z')->fetch_assoc()['z']);
    }
}
