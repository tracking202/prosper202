<?php

declare(strict_types=1);

namespace Tests\Apps;

use Api\V3\Apps\AppIdentity;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Tables\AppTables;
use Tests\Support\Property;

/**
 * An app is one row: what AppIdentity reads as two apps the UNIQUE key keeps
 * as two rows, and what the key folds into one row AppIdentity reads as one
 * app or refuses (documentation/invariants/schema.md, SCHEMA-15).
 *
 * The server compares `platform` without case and every string without its
 * trailing spaces, also under utf8mb4_bin (PAD SPACE), so the key alone is
 * coarser than PHP's `===`. The SKAN timeline decodes by App Store id on the
 * strength of "one live registration per app" (SkanEncodingTimeline), and
 * AppRegistry::byIdentity() reads a single row.
 *
 * Skips unless P202_TEST_DB_HOST (and friends) name a scratch database; it
 * rebuilds 202_app_registrations there.
 *
 * @group integration
 */
final class AppKeyComparesAsItsValidatorIntegrationTest extends TestCase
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
        // The pages' mode: a value the column cannot hold is cut, not refused.
        if ($db->query("SET SESSION sql_mode=''") !== true
            || $db->query('DROP TABLE IF EXISTS `202_app_registrations`') !== true
            || $db->query(AppTables::appRegistrations()->createStatement) !== true) {
            self::fail('could not build 202_app_registrations: ' . $db->error);
        }
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No scratch database configured (P202_TEST_DB_HOST).');
        }
    }

    /** Whether the table keeps both spellings as two rows. */
    private static function twoRows(string $platformA, string $keyA, string $platformB, string $keyB): bool
    {
        $db = self::$db;
        self::assertNotNull($db);
        self::assertTrue($db->query('DELETE FROM `202_app_registrations`'));
        $inserted = [];
        foreach ([[1, $platformA, $keyA], [2, $platformB, $keyB]] as [$user, $platform, $key]) {
            $ok = $db->query(sprintf(
                "INSERT INTO `202_app_registrations` (user_id, platform, app_key, app_name, app_token, created_at, updated_at) VALUES (%d, '%s', '%s', 'x', '%s', 1, 1)",
                $user,
                $db->real_escape_string($platform),
                $db->real_escape_string($key),
                bin2hex(random_bytes(32))
            ));
            if ($ok !== true) {
                self::assertSame(1062, $db->errno, $db->error);
            }
            $inserted[] = $ok === true;
        }
        self::assertTrue($inserted[0]);

        return $inserted[1];
    }

    /** The key AppIdentity stores for a spelling, or null when it refuses it. */
    private static function stored(string $platform, string $key): ?string
    {
        try {
            $identity = AppIdentity::fromKey($platform, $key);
        } catch (\Api\V3\Exception\ValidationException) {
            return null;
        }

        return $identity->platform . "\0" . $identity->appKey;
    }

    public function testTheKeyAndTheValidatorAgreeOnWhatIsOneApp(): void
    {
        $spellings = [];
        foreach (['android', 'ANDROID', 'android ', 'ios', 'Ios'] as $platform) {
            foreach (['com.example.app', 'com.Example.app', 'COM.EXAMPLE.APP', 'com.example.app ', ' com.example.app', "com.example.app\t",
                'com.example.app.', 'com.example.ápp', 'com.example.app2', '990077001', '990077001 ', '0990077001', '990077001.0',
                '９９００７７００１', str_repeat('a', 250) . '.bbbb', str_repeat('a', 250) . '.bbbbb', str_repeat('a', 250) . '.bbbbc'] as $key) {
                $spellings[] = [$platform, $key];
            }
        }
        $pairs = (static function () use ($spellings): \Generator {
            foreach ($spellings as $a) {
                if (self::stored(...$a) === null) {
                    continue; // nothing writes a spelling the validator refuses
                }
                foreach ($spellings as $b) {
                    yield [$a, $b];
                }
            }
        })();
        $folded = 0;
        $checked = Property::exhaust(
            'with a stored and b any spelling: the table takes both exactly when they are not one string to it, '
                . 'and whenever it takes one, b is refused by AppIdentity or stored as that same row',
            $pairs,
            static function (array $pair) use (&$folded): void {
                [$a, $b] = $pair;
                $storedA = self::stored(...$a);
                $storedB = self::stored(...$b);
                [$platformA, $keyA] = explode("\0", (string) $storedA);
                if ($storedB !== null) {
                    // What both writers would store: two apps to PHP are two rows, one app is one row.
                    [$platformB, $keyB] = explode("\0", $storedB);
                    self::assertSame($storedA !== $storedB, self::twoRows($platformA, $keyA, $platformB, $keyB));

                    return;
                }
                // A spelling PHP refuses: were it written raw, the table may fold it into a's row. That is the gap the validator closes.
                $folded += (int) !self::twoRows($platformA, $keyA, $b[0], $b[1]);
            }
        );
        self::assertGreaterThan(400, $checked);
        self::assertGreaterThan(0, $folded, 'the table does fold spellings the validator refuses (case in platform, trailing spaces, width)');
    }
}
