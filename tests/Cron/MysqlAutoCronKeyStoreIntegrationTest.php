<?php

declare(strict_types=1);

namespace Tests\Cron;

use PHPUnit\Framework\TestCase;
use Prosper202\Cron\MysqlAutoCronKeyStore;
use Prosper202\Database\Tables\SecretTables;
use Prosper202\Security\MalformedSecretKey;

/**
 * The AutoCron deregister token and proof nonce in 202_deployment_secrets,
 * against a real server: the token is replaced by each one stored and read
 * back as stored; a stored value that is not 64 lower-case hex is refused,
 * not read as none (CLAUDE.md #11); a missing table is a failed read, not
 * none; the nonce is live for a minute and spent only when it is still the
 * stored one.
 *
 * @group integration
 */
final class MysqlAutoCronKeyStoreIntegrationTest extends TestCase
{
    private static bool $available = false;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        try {
            self::connect()->close();
            self::$available = true;
        } catch (\Throwable) {
            self::$available = false;
        }
    }

    private static function connect(): \mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $db->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'");

        return $db;
    }

    protected function setUp(): void
    {
        if (!self::$available) {
            self::markTestSkipped('Set P202_TEST_DB_HOST (and friends) to a scratch database');
        }
        $db = self::connect();
        $db->query('DROP TABLE IF EXISTS `202_deployment_secrets`');
        $db->query(SecretTables::deploymentSecrets()->createStatement);
        $db->close();
    }

    public function testTheTokenIsStoredReplacedAndReadBack(): void
    {
        $db = self::connect();
        $store = new MysqlAutoCronKeyStore($db);
        self::assertNull($store->token());
        $first = bin2hex(random_bytes(32));
        $store->storeToken($first);
        self::assertSame($first, $store->token());
        $second = bin2hex(random_bytes(32));
        $store->storeToken($second);
        self::assertSame($second, (new MysqlAutoCronKeyStore(self::connect()))->token());
        $rows = $db->query("SELECT COUNT(*) FROM 202_deployment_secrets WHERE secret_name = 'autocron_deregister'")->fetch_row();
        self::assertSame('1', (string) $rows[0]);
    }

    public function testATokenThatIsNotOneIsNotStored(): void
    {
        $store = new MysqlAutoCronKeyStore(self::connect());
        foreach (['', 'abc', strtoupper(bin2hex(random_bytes(32))), bin2hex(random_bytes(32)) . 'a'] as $bad) {
            $refused = false;
            try {
                $store->storeToken($bad);
            } catch (\RuntimeException) {
                $refused = true;
            }
            self::assertTrue($refused, 'stored: ' . $bad);
        }
        self::assertNull($store->token());
    }

    public function testADamagedStoredTokenIsRefusedNotReadAsNone(): void
    {
        $db = self::connect();
        foreach ([str_repeat('Z', 64), strtoupper(bin2hex(random_bytes(32))), 'short'] as $bad) {
            $db->query("REPLACE INTO 202_deployment_secrets (secret_name, secret_value, created_at) VALUES ('autocron_deregister', '"
                . $bad . "', 1)");
            try {
                (new MysqlAutoCronKeyStore($db))->token();
                self::fail('a damaged token was read: ' . $bad);
            } catch (MalformedSecretKey $e) {
                self::assertStringNotContainsString($bad, $e->getMessage(), 'the value is not repeated');
            }
        }
    }

    public function testAMissingTableIsAFailedReadNotNone(): void
    {
        $db = self::connect();
        $db->query('DROP TABLE `202_deployment_secrets`');
        $store = new MysqlAutoCronKeyStore($db);
        $this->expectException(\RuntimeException::class);
        try {
            $store->token();
        } catch (MalformedSecretKey $e) {
            self::fail('a missing table is not a damaged token');
        }
    }

    public function testTheNonceIsLiveForAMinuteAndSpentOnlyWhileItIsTheStoredOne(): void
    {
        $db = self::connect();
        $store = new MysqlAutoCronKeyStore($db);
        self::assertNull($store->liveNonce(1_000_000));
        $nonce = $store->mintNonce(1_000_000);
        self::assertSame(1, preg_match('/\A[0-9a-f]{64}\z/', $nonce));
        self::assertSame($nonce, $store->liveNonce(1_000_000));
        self::assertSame($nonce, $store->liveNonce(1_000_060));
        self::assertNull($store->liveNonce(1_000_061), 'a minute old: expired');
        self::assertNull($store->liveNonce(999_000), 'minted in the future past the window: refused');

        $newer = $store->mintNonce(1_000_010);
        self::assertNotSame($nonce, $newer);
        $store->spendNonce($nonce);
        self::assertSame($newer, $store->liveNonce(1_000_020), 'spending an older nonce leaves the newer one live');
        $store->spendNonce($newer);
        self::assertNull($store->liveNonce(1_000_020));
        self::assertNull($store->token(), 'the nonce row is not the token');
    }

    public function testADamagedNonceIsRefused(): void
    {
        $db = self::connect();
        $db->query("INSERT INTO 202_deployment_secrets (secret_name, secret_value, created_at) VALUES ('autocron_proof', '"
            . str_repeat('Q', 64) . "', " . time() . ')');
        $this->expectException(MalformedSecretKey::class);
        (new MysqlAutoCronKeyStore($db))->liveNonce(time());
    }
}
