<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\RotatorsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Rotator\IpRange;

/**
 * Values a stored rule holds that the redirects do not read as they look,
 * answered by the API with the value the operator probably meant, while the
 * rule keeps routing as it does (CLAUDE.md #27: nothing moves visitors
 * unasked). ROTATOR-09: a country typed without its code ("Germany", "uk")
 * matches nobody. ROTATOR-11: an IP range with a wildcard before its end
 * (203.0.*.5) is read as a span; a new one is refused, a held one kept.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*).
 *
 * @group integration
 */
final class RotatorCriterionFlagsIntegrationTest extends TestCase
{
    private const USER = 5571;

    private static ?\mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    private static function cleanUp(): void
    {
        $u = self::USER;
        self::$db->query("DELETE rr FROM 202_rotator_rules_redirects rr JOIN 202_rotator_rules r ON r.id = rr.rule_id JOIN 202_rotators ro ON ro.id = r.rotator_id WHERE ro.user_id = $u");
        self::$db->query("DELETE c FROM 202_rotator_rules_criteria c JOIN 202_rotators ro ON ro.id = c.rotator_id WHERE ro.user_id = $u");
        self::$db->query("DELETE r FROM 202_rotator_rules r JOIN 202_rotators ro ON ro.id = r.rotator_id WHERE ro.user_id = $u");
        self::$db->query("DELETE FROM 202_rotators WHERE user_id = $u");
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
    }

    private static function rotators(): RotatorsController
    {
        return new RotatorsController(self::$db, self::USER);
    }

    /** A redirector with one rule whose one criterion is stored as given, as a writer before 1.9.79 left it. */
    private static function storedRule(string $type, string $value): int
    {
        $rotator = (int) self::rotators()->create(['name' => 'flags', 'default_url' => 'https://d.example/'])['data']['id'];
        foreach ([
            "INSERT INTO 202_rotator_rules SET rotator_id = $rotator, rule_name = 'old', splittest = 0, status = 1, position = 1",
            "INSERT INTO 202_rotator_rules_redirects SET rule_id = LAST_INSERT_ID(), redirect_url = 'https://old.example/', weight = '100', name = ''",
        ] as $sql) {
            self::assertTrue(self::$db->query($sql), (string) self::$db->error);
        }
        $rule = (int) self::$db->query("SELECT id FROM 202_rotator_rules WHERE rotator_id = $rotator")->fetch_row()[0];
        $stmt = self::$db->prepare("INSERT INTO 202_rotator_rules_criteria (rotator_id, rule_id, type, statement, value) VALUES (?, ?, ?, 'is', ?)");
        $stmt->bind_param('iiss', $rotator, $rule, $type, $value);
        self::assertTrue($stmt->execute(), (string) $stmt->error);

        return $rotator;
    }

    /** @return list<array{field: string, message: string}> */
    private static function warnings(array $answer): array
    {
        return $answer['meta']['warnings'] ?? [];
    }

    public function testAStoredCountryTheRedirectsMatchToNobodyIsAnsweredWithWhatItMeant(): void
    {
        $rotator = self::storedRule('country', 'Germany, uk');

        foreach (['GET /rotators/{id}' => self::rotators()->read($rotator), 'GET /rotators/{id}/rules' => self::rotators()->listRules($rotator)] as $route => $answer) {
            $said = self::warnings($answer);
            self::assertCount(1, $said, $route);
            self::assertSame('rules.0.criteria.0', $said[0]['field'], $route);
            self::assertStringContainsString('"Germany" probably meant Germany(DE); "uk" probably meant United Kingdom(GB)', $said[0]['message'], $route);
        }
        self::assertSame('Germany, uk', self::$db->query("SELECT value FROM 202_rotator_rules_criteria WHERE rotator_id = $rotator")->fetch_row()[0], 'the row is left as it was');
    }

    public function testANewWildcardBeforeTheEndIsRefusedWithTheBlockItProbablyMeant(): void
    {
        $rotator = (int) self::rotators()->create(['name' => 'flags', 'default_url' => 'https://d.example/'])['data']['id'];
        $set = ['rules' => [['rule_name' => 'block', 'criteria' => [['type' => 'iprange', 'statement' => 'is', 'value' => '198.51.100.*, 203.0.*.5']],
            'redirects' => [['redirect_url' => 'https://b.example/']]]]];

        try {
            self::rotators()->setRules($rotator, $set, false, static function (): void {
            });
            self::fail('A wildcard before the end was stored');
        } catch (ValidationException $e) {
            self::assertSame(
                ['rules.0.criteria.0.value' => '"203.0.*.5" has a wildcard before its last part, and the redirects read it as the span 203.0.0.5-203.0.255.5,'
                    . ' which holds addresses that do not fit it. A wildcard stands only at the end (203.0.113.*); you probably meant 203.0.0.0/16.'],
                $e->getFieldErrors()
            );
        }
        self::assertSame([], self::rotators()->listRules($rotator)['data'], 'nothing written');

        $set['rules'][0]['criteria'][0]['value'] = '198.51.100.*, 203.0.0.0/16';
        self::rotators()->setRules($rotator, $set, false, static function (): void {
        });
        self::assertSame('198.51.100.*,203.0.0.0/16', self::rotators()->listRules($rotator)['data'][0]['criteria'][0]['value']);
    }

    public function testAStoredWildcardBeforeTheEndKeepsItsMatchingIsFlaggedAndASentBackBodyIsTaken(): void
    {
        $rotator = self::storedRule('iprange', '203.0.*.5');
        self::assertTrue(IpRange::contains('203.0.*.5', '203.0.1.200'), 'the span it has always been read as');

        $answer = self::rotators()->read($rotator);
        $said = self::warnings($answer);
        self::assertCount(1, $said);
        self::assertStringContainsString('you probably meant 203.0.0.0/16', $said[0]['message']);

        // The GET body sent back, renamed: the held criterion is taken as it is.
        $rules = $answer['data']['rules'];
        $rules[0]['rule_name'] = 'renamed';
        $written = self::rotators()->setRules($rotator, ['rules' => $rules], false, static function (): void {
        });
        self::assertSame('203.0.*.5', $written['data']['rules'][0]['criteria'][0]['value']);
        self::assertSame((int) $rules[0]['criteria'][0]['id'], (int) $written['data']['rules'][0]['criteria'][0]['id']);
        self::assertStringContainsString('you probably meant 203.0.0.0/16', self::warnings($written)[0]['message']);

        // Sent as a new criterion, or changed, it is refused.
        unset($rules[0]['criteria'][0]['id']);
        $this->expectException(ValidationException::class);
        self::rotators()->setRules($rotator, ['rules' => $rules], false, static function (): void {
        });
    }
}
