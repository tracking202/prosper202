<?php

declare(strict_types=1);

namespace Tests\Apps;

use Api\V3\Apps\AppRegistry;
use Api\V3\Apps\AppToken;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Tables\AppTables;

/**
 * An app token names its registration in one spelling, lower case, as
 * AppToken::mint() writes it; a token presented in any letter case is
 * canonicalised by AppToken::canonical() before the lookup, so a build that
 * upper-cased it keeps working, and the match never rests on the column's
 * case folding (documentation/invariants/schema.md, SCHEMA-15).
 *
 * The lookup is run against a real server with app_token compared exactly
 * (utf8mb4_bin, set here on a scratch table): a case twin then finds the
 * registration only because PHP lower-cased it.
 *
 * @group integration
 */
final class AppTokenHasOneSpellingIntegrationTest extends TestCase
{
    private static ?\mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = @mysqli_connect(
            $host,
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        if (!$db instanceof \mysqli) {
            return;
        }
        if ($db->query('DROP TABLE IF EXISTS `202_app_registrations`') !== true
            || $db->query(AppTables::appRegistrations()->createStatement) !== true
            || $db->query('ALTER TABLE `202_app_registrations` MODIFY `app_token` varchar(64) COLLATE utf8mb4_bin NOT NULL') !== true) {
            self::fail('could not build 202_app_registrations: ' . $db->error);
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::$db->query('DROP TABLE IF EXISTS `202_app_registrations`');
            self::$db->query(AppTables::appRegistrations()->createStatement);
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No scratch database configured (P202_TEST_DB_HOST).');
        }
    }

    public function testATokenInAnyLetterCaseNamesItsRegistration(): void
    {
        $db = self::$db;
        self::assertNotNull($db);
        $token = AppToken::mint();
        $this->assertSame(strtolower($token), $token, 'mint() writes lower case');
        $db->query("INSERT INTO `202_app_registrations` (user_id, platform, app_key, app_name, app_token, created_at, updated_at)
            VALUES (7, 'android', 'com.example.one', 'x', '$token', 1, 1)");
        $id = $db->insert_id;

        $mixed = '';
        foreach (str_split($token) as $i => $c) {
            $mixed .= $i % 2 === 0 ? strtoupper($c) : $c;
        }
        $registry = new AppRegistry($db);
        foreach ([$token, strtoupper($token), $mixed] as $spelling) {
            $this->assertSame($id, $registry->byToken($spelling)?->registrationId, $spelling);
        }
        $this->assertNull($registry->byToken(substr($token, 1)), 'a malformed token names nothing');
        $this->assertNull($registry->byToken(str_repeat('0', 64)), 'a token nobody holds names nothing');
    }

    public function testCanonicalIsLowerCaseForEveryWellFormedTokenAndNullOtherwise(): void
    {
        foreach (str_split('0123456789abcdefABCDEF') as $c) {
            $token = str_repeat($c, 64);
            $this->assertSame(strtolower($token), AppToken::canonical($token));
        }
        foreach (['', str_repeat('a', 63), str_repeat('a', 65), str_repeat('g', 64), ' ' . str_repeat('a', 63)] as $bad) {
            $this->assertNull(AppToken::canonical($bad), var_export($bad, true));
        }
    }

    /** The only SQL that reads a registration by its token is byToken()'s. */
    public function testEveryTokenLookupGoesThroughTheRegistry(): void
    {
        $root = dirname(__DIR__, 2);
        $readers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr((string) $file, strlen($root) + 1);
            if (!str_ends_with($path, '.php') || preg_match('#^(vendor|tests|node_modules|go-cli|\.git)/#', $path) === 1) {
                continue;
            }
            if (preg_match('/WHERE[^;]*?\bapp_token\b/is', (string) file_get_contents((string) $file)) === 1) {
                $readers[] = $path;
            }
        }
        $this->assertSame(['api/v3/Apps/AppRegistry.php'], $readers);
    }
}
