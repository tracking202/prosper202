<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use Api\V3\Controllers\AdministrationController;
use PHPUnit\Framework\TestCase;
use Prosper202\Rotator\RuleSplitSchema;

/**
 * 1.9.82 keeps when a redirector rule's split was set, and indexes a rule's
 * criteria and destinations by the rule. A stored rule has no such time to give: it stays
 * NULL, "not known".
 *
 * @group integration
 */
final class RuleSplitTimeUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const RULE = 990742;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::$db->close();
            self::$db = null;
        }
    }

    /** @return array<string, array{string, list<string>}> */
    public static function stamps(): array
    {
        $column = 'ALTER TABLE 202_rotator_rules DROP COLUMN split_set_at';
        $index = 'ALTER TABLE 202_rotator_rules_redirects DROP INDEX rule_id';
        $criteria = 'ALTER TABLE 202_rotator_rules_criteria DROP INDEX rule_id';

        $rotators = 'ALTER TABLE 202_rotators DROP INDEX user_id';
        $rules = 'ALTER TABLE 202_rotator_rules DROP INDEX rotator_id';
        $none = [$column, $index, $criteria, $rotators, $rules];

        return [
            '1.9.81, with none' => ['1.9.81', $none],
            '1.9.82, with none' => ['1.9.82', $none],
            '1.9.82, without the redirectors\' index' => ['1.9.82', [$rotators]],
            '1.9.82, without the rules\' index' => ['1.9.82', [$rules]],
            '1.9.82, without the column' => ['1.9.82', [$column]],
            '1.9.82, without the destinations\' index' => ['1.9.82', [$index]],
            '1.9.82, without the criteria\'s index' => ['1.9.82', [$criteria]],
        ];
    }

    /**
     * @dataProvider stamps
     * @param list<string> $damage
     */
    public function testTheUpgradeAddsTheColumnAndTheIndexesAndKeepsTheRules(string $stamp, array $damage): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $fresh = self::shape();
        try {
            array_walk($damage, static fn (string $sql) => self::q($sql));
            self::row('202_rotator_rules', ['id' => self::RULE, 'rotator_id' => self::RULE, 'rule_name' => 'from before', 'splittest' => 1, 'status' => 1, 'position' => 1]);
            foreach (['70', '30'] as $weight) {
                self::row('202_rotator_rules_redirects', ['rule_id' => self::RULE, 'redirect_url' => "https://w$weight.example/", 'weight' => $weight, 'name' => '']);
            }
            self::row('202_rotator_rules_criteria', ['rotator_id' => self::RULE, 'rule_id' => self::RULE, 'type' => 'country', 'statement' => 'is', 'value' => 'ALL']);
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => $stamp]);
            self::assertTrue(RuleSplitSchema::needsRepair($db));
            $info = new AdministrationController($db, 1);
            self::assertTrue($info->info()['data']['database_upgrade_needed']);
            self::assertStringContainsString('RETURNED true', self::runLadder('--needed'));

            self::assertStringContainsString('RETURNED true', self::runLadder());

            self::assertSame('1.9.82', $db->query('SELECT version FROM 202_version')->fetch_row()[0]);
            self::assertFalse(RuleSplitSchema::needsRepair($db));
            self::assertFalse($info->info()['data']['database_upgrade_needed']);
            self::assertStringContainsString('RETURNED false', self::runLadder('--needed'));
            self::assertSame($fresh, self::shape());
            self::assertSame(['from before', '1', null], $db->query('SELECT rule_name, status, split_set_at FROM 202_rotator_rules WHERE id = ' . self::RULE)->fetch_row());
            self::assertSame([['70'], ['30']], $db->query('SELECT weight FROM 202_rotator_rules_redirects WHERE rule_id = ' . self::RULE . ' ORDER BY id')->fetch_all());
            self::assertSame([['country', 'is', 'ALL']], $db->query('SELECT type, statement, value FROM 202_rotator_rules_criteria WHERE rule_id = ' . self::RULE)->fetch_all());
        } finally {
            RuleSplitSchema::needsRepair($db) && self::runLadder();
            self::q('DELETE FROM 202_rotator_rules_redirects WHERE rule_id = ' . self::RULE);
            self::q('DELETE FROM 202_rotator_rules_criteria WHERE rule_id = ' . self::RULE);
            self::q('DELETE FROM 202_rotator_rules WHERE id = ' . self::RULE);
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    private static function shape(): string
    {
        $out = '';
        foreach (['202_rotators', '202_rotator_rules', '202_rotator_rules_criteria', '202_rotator_rules_redirects'] as $table) {
            $out .= preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) self::requireScratch()->query("SHOW CREATE TABLE $table")->fetch_row()[1]) . "\n";
        }

        return $out;
    }

    private static function runLadder(string ...$args): string
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), "$stdout $stderr");

        return $stdout;
    }
}
