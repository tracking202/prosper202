<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\RotatorsController;
use Api\V3\Support\RemoteApiClient;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncEngine;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Rotator\CriterionMatcher;
use Prosper202\Rotator\VisitorFacts;
use Random\Randomizer;
use Tests\Support\Property;
use Tests\Support\RotatorControllerRemoteApiClient;

/**
 * A sync of a redirector is finished when it has run once: the target then
 * sends every visitor where the source does, the plan of the pair is empty,
 * and a second run writes nothing (documentation/invariants/rotator.md,
 * ROTATOR-13, ROTATOR-14 and ROTATOR-18).
 *
 * The plan compared the rules sorted by name, so two redirectors whose
 * rules differ only in the order they are tried read as identical and the
 * sync left the target's order alone. It compared a criterion's value as
 * typed, so a source row stored before the writers normalized values
 * (`all`, `US`, `Mobile`) read as changed after every sync: the target
 * stores `ALL`, `United States(US)`, `mobile`. And a destination stored
 * with no weight, which takes no share of a split, was sent with the
 * API's default of 100 and took most of it on the target.
 *
 * Source and target are two accounts on one scratch database, served by the
 * real RotatorsController; only the HTTP exchange is replaced. Skips unless
 * a scratch database is configured (P202_TEST_DB_*).
 *
 * @group integration
 */
final class SyncConvergesIntegrationTest extends TestCase
{
    private const SOURCE = 5541;
    private const TARGET = 5542;

    private static ?\mysqli $db = null;

    private string $stateDir = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) '
                . '{ return $sql === null ? null : $dbOrSql->query($sql); }');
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
        foreach ([self::SOURCE, self::TARGET] as $u) {
            self::$db->query('DELETE rr FROM 202_rotator_rules_redirects rr'
                . ' JOIN 202_rotator_rules r ON r.id = rr.rule_id'
                . " JOIN 202_rotators ro ON ro.id = r.rotator_id WHERE ro.user_id = $u");
            self::$db->query('DELETE c FROM 202_rotator_rules_criteria c'
                . " JOIN 202_rotators ro ON ro.id = c.rotator_id WHERE ro.user_id = $u");
            self::$db->query('DELETE r FROM 202_rotator_rules r'
                . " JOIN 202_rotators ro ON ro.id = r.rotator_id WHERE ro.user_id = $u");
            self::$db->query("DELETE FROM 202_rotators WHERE user_id = $u");
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::cleanUp();
        $this->stateDir = sys_get_temp_dir() . '/p202-sync-converges-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->stateDir !== '' && is_dir($this->stateDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->stateDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->stateDir);
        }
    }

    /** A redirector of $user's with no rules, and the public id a sync matches it by. */
    private static function rotator(int $user, int $publicId): int
    {
        $made = (new RotatorsController(self::$db, $user))
            ->create(['name' => 'synced', 'default_url' => 'https://default.example/']);
        $id = (int) $made['data']['id'];
        self::assertTrue(self::$db->query("UPDATE 202_rotators SET public_id = $publicId WHERE id = $id"));

        return $id;
    }

    /**
     * Rules written as rows, as any version of the writers may have left
     * them: values as typed, a status of NULL.
     *
     * @param list<array{name: string, status: ?int, criteria: list<array{string, string, string}>, redirects: list<array{string, ?string, string}>}> $rules
     */
    private static function storeRules(int $rotator, array $rules): void
    {
        foreach ($rules as $at => $rule) {
            $stmt = self::$db->prepare('INSERT INTO 202_rotator_rules (rotator_id, rule_name, splittest, status, position)'
                . ' VALUES (?, ?, 0, ?, ?)');
            $position = $at + 1;
            $stmt->bind_param('isii', $rotator, $rule['name'], $rule['status'], $position);
            self::assertTrue($stmt->execute());
            $ruleId = (int) $stmt->insert_id;
            $stmt->close();
            foreach ($rule['criteria'] as [$type, $statement, $value]) {
                $stmt = self::$db->prepare('INSERT INTO 202_rotator_rules_criteria (rotator_id, rule_id, type, statement, value)'
                    . ' VALUES (?, ?, ?, ?, ?)');
                $stmt->bind_param('iisss', $rotator, $ruleId, $type, $statement, $value);
                self::assertTrue($stmt->execute());
                $stmt->close();
            }
            foreach ($rule['redirects'] as [$url, $weight, $name]) {
                $stmt = self::$db->prepare('INSERT INTO 202_rotator_rules_redirects (rule_id, redirect_url, weight, name)'
                    . ' VALUES (?, ?, ?, ?)');
                $stmt->bind_param('isss', $ruleId, $url, $weight, $name);
                self::assertTrue($stmt->execute());
                $stmt->close();
            }
        }
    }

    /**
     * What the redirects do with a redirector's rules, in the order they
     * try them: whether each is active, its criteria as the target's writer
     * stores them, and its destinations with their weights.
     *
     * @return list<array<string, mixed>>
     */
    private static function routing(int $user, int $rotator): array
    {
        $out = [];
        foreach ((new RotatorsController(self::$db, $user))->listRules($rotator)['data'] as $rule) {
            // What the redirects do with each visitor of a panel, not how the value is spelled.
            $criteria = array_map(
                static fn (array $c): string => $c['type'] . ' ' . $c['statement'] . ' ' . implode('', array_map(
                    static fn (VisitorFacts $v): string => CriterionMatcher::criterion((string) $c['type'], (string) $c['statement'], (string) $c['value'], $v) ? '1' : '0',
                    self::panel()
                )),
                $rule['criteria']
            );
            $redirects = array_map(
                // The share of a split the redirects give it (getSplitTestValue()): none without a weight above 0.
                static fn (array $r): string => $r['redirect_url'] . ' '
                    . (is_numeric($r['weight']) && (int) $r['weight'] > 0 ? (int) $r['weight'] : 0) . ' ' . $r['name'],
                $rule['redirects']
            );
            sort($criteria);
            sort($redirects);
            $out[] = [
                'rule_name' => $rule['rule_name'],
                'active' => (string) $rule['status'] === '1',
                // A rule stored with no criterion is every visitor, as country is ALL is.
                'criteria' => $criteria === [] ? ['country is ' . str_repeat('1', count(self::panel()))] : $criteria,
                'redirects' => $redirects,
            ];
        }

        return $out;
    }

    /** @return list<VisitorFacts> visitors that between them tell the values these tests store apart */
    private static function panel(): array
    {
        $never = static fn (): ?bool => null;
        $out = [];
        foreach ([['United States', 'US'], ['Germany', 'DE'], ['United Kingdom', 'GB'], ['Spain', 'ES'], ['', '']] as [$country, $code]) {
            foreach ([['mobile', '203.0.113.5', 'a'], ['Desktop', '2001:db8::77', 'B'], ['tablet', '2001:db8::1', 'b']] as [$device, $ip, $c1]) {
                $out[] = new VisitorFacts($ip, ['country' => $country, 'country_code' => $code], null, 'Android', $device, 'Chrome', ['c1' => $c1], '', null, $never, $never);
            }
        }

        return $out;
    }

    private function engine(): SyncEngine
    {
        $source = new RotatorControllerRemoteApiClient(self::$db, self::SOURCE);
        $target = new RotatorControllerRemoteApiClient(self::$db, self::TARGET);

        return new class (new ServerStateStore($this->stateDir), $source, $target) extends SyncEngine {
            public function __construct(
                ServerStateStore $store,
                private readonly RemoteApiClient $sourceClient,
                private readonly RemoteApiClient $targetClient
            ) {
                parent::__construct($store);
            }

            protected function buildClients(array $sourceProfile, array $targetProfile): array
            {
                return [$this->sourceClient, $this->targetClient];
            }
        };
    }

    /** @return array<string, mixed> the redirectors' counts of a forced sync */
    private function sync(): array
    {
        $profile = ['url' => 'http://unused.example', 'api_key' => 'key'];

        return $this->engine()->execute($profile, $profile, 'rotators', ['force_update' => true])['results']['rotators'];
    }

    /** @return array<string, mixed> the redirectors' part of the pair's plan */
    private function plan(): array
    {
        $profile = ['url' => 'http://unused.example', 'api_key' => 'key'];

        return $this->engine()->buildPlan($profile, $profile, 'rotators')['data']['rotators'];
    }

    /** One sync, then: the same routing, an empty plan, and a second sync that writes nothing. */
    private function assertOneSyncFinishes(int $source, int $target): void
    {
        $first = $this->sync();
        self::assertSame(0, $first['failed'], json_encode($first) ?: '');
        self::assertSame(self::routing(self::SOURCE, $source), self::routing(self::TARGET, $target));

        $plan = $this->plan();
        self::assertSame(
            [0, 0, 0],
            [$plan['only_in_source_count'], $plan['only_in_target_count'], $plan['changed_count']],
            json_encode($plan['changed']) ?: ''
        );

        $before = self::$db->query('SELECT id, rotator_id, rule_name, status, position FROM 202_rotator_rules'
            . " WHERE rotator_id = $target ORDER BY id")->fetch_all(MYSQLI_ASSOC);
        $second = $this->sync();
        self::assertSame([0, 0, 0], [$second['failed'], $second['created'], $second['updated']], json_encode($second) ?: '');
        self::assertSame($before, self::$db->query('SELECT id, rotator_id, rule_name, status, position'
            . " FROM 202_rotator_rules WHERE rotator_id = $target ORDER BY id")->fetch_all(MYSQLI_ASSOC));
    }

    public function testRulesTriedInAnotherOrderAreADifferenceTheSyncRemoves(): void
    {
        $rules = [
            ['name' => 'germany', 'status' => 1, 'criteria' => [['country', 'is', 'Germany(DE)']],
                'redirects' => [['https://de.example/', '100', '']]],
            ['name' => 'everyone', 'status' => 1, 'criteria' => [['country', 'is', 'ALL']],
                'redirects' => [['https://all.example/', '100', '']]],
        ];
        $source = self::rotator(self::SOURCE, 7400001);
        self::storeRules($source, $rules);
        $target = self::rotator(self::TARGET, 7400001);
        // On the target "everyone" is tried first, so no visitor reaches "germany".
        self::storeRules($target, array_reverse($rules));

        self::assertSame(1, $this->plan()['changed_count'], 'the plan read two orders as one rule set');
        $this->assertOneSyncFinishes($source, $target);
    }

    public function testValuesStoredBeforeTheWritersNormalizedThemSyncOnce(): void
    {
        $source = self::rotator(self::SOURCE, 7400002);
        self::storeRules($source, [
            ['name' => 'codes', 'status' => 1,
                'criteria' => [['country', 'is', 'us, DE'], ['device', 'is_not', 'Mobile , Tablet']],
                'redirects' => [['https://a.example/', '60', 'a'], ['https://b.example/', '40', 'b'], ['https://off.example/', null, 'off']]],
            ['name' => 'address', 'status' => 1, 'criteria' => [['ip', 'is', '2001:DB8::77, 203.0.113.5']],
                'redirects' => [['https://c.example/', '100', '']]],
            ['name' => 'legacy', 'status' => null, 'criteria' => [],
                'redirects' => [['https://d.example/', '100', '']]],
            ['name' => 'rest', 'status' => 1, 'criteria' => [['country', 'is', 'all']],
                'redirects' => [['https://e.example/', '100', '']]],
        ]);
        $target = self::rotator(self::TARGET, 7400002);

        $this->assertOneSyncFinishes($source, $target);
    }

    /**
     * ROTATOR-09: a country the redirects match to nobody that the target's
     * writer would name ("Germany" as Germany(DE), "uk" as United
     * Kingdom(GB)) reaches the target in a form it keeps and that matches
     * nobody there too, and the plan finds nothing more to do. Before, the
     * target took every German and British visitor the source sends on.
     */
    public function testACountryTheRedirectsMatchToNobodyIsSyncedAsNobody(): void
    {
        $source = self::rotator(self::SOURCE, 7400003);
        self::storeRules($source, [
            ['name' => 'named', 'status' => 1, 'criteria' => [['country', 'is', 'Germany']],
                'redirects' => [['https://de.example/', '100', '']]],
            ['name' => 'listed', 'status' => 1, 'criteria' => [['country', 'is_not', 'uk, Spain(ES), USA']],
                'redirects' => [['https://not.example/', '100', '']]],
            ['name' => 'kept', 'status' => 1, 'criteria' => [['country', 'is', 'Narnia, Germany?']],
                'redirects' => [['https://n.example/', '100', '']]],
        ]);
        $target = self::rotator(self::TARGET, 7400003);

        $this->assertOneSyncFinishes($source, $target);

        $stored = array_map(
            static fn (array $rule): string => $rule['criteria'][0]['value'],
            (new RotatorsController(self::$db, self::TARGET))->listRules($target)['data']
        );
        self::assertSame(['Germany?', 'uk(UK),Spain(ES),USA?', 'Narnia,Germany?'], $stored);
        $german = self::panel()[3];
        self::assertSame('DE', $german->geo['country_code']);
        self::assertFalse(CriterionMatcher::criterion('country', 'is', 'Germany?', $german), 'the target sends no German visitor through "named"');
    }

    public function testAnyTwoRuleSetsAreOneAfterASync(): void
    {
        $values = [
            'country' => ['ALL', 'all', 'US', 'Germany(DE)', 'us,ca', 'France(FR), Spain(ES)', 'Germany', 'uk, DE', 'Narnia'],
            'device' => ['mobile', 'Mobile', 'bot,tablet'],
            'c1' => ['a', 'B', 'a,b'],
            'ip' => ['203.0.113.5', '2001:DB8::1'],
        ];
        $rule = static function (Randomizer $r) use ($values): array {
            $criteria = [];
            for ($n = $r->getInt(0, 2), $i = 0; $i < $n; $i++) {
                $type = array_keys($values)[$r->getInt(0, count($values) - 1)];
                $criteria[] = [$type, $r->getInt(0, 3) === 0 ? 'is_not' : 'is', $values[$type][$r->getInt(0, count($values[$type]) - 1)]];
            }
            $redirects = [];
            for ($n = $r->getInt(1, 3), $i = 0; $i < $n; $i++) {
                $redirects[] = ['https://d' . $r->getInt(1, 3) . '.example/', $r->getInt(0, 5) === 0 ? null : $r->getInt(1, 3) . '0', ['', 'x'][$r->getInt(0, 1)]];
            }

            // The target refuses a split with no weight anywhere, as it does when asked for one directly.
            $redirects[0][1] ??= '10';

            return ['name' => ['a', 'b', 'c'][$r->getInt(0, 2)], 'status' => [1, 1, 0, null][$r->getInt(0, 3)],
                'criteria' => $criteria, 'redirects' => $redirects];
        };
        $set = static function (Randomizer $r) use ($rule): array {
            $rules = [];
            for ($n = $r->getInt(1, 4), $i = 0; $i < $n; $i++) {
                $rules[] = $rule($r);
            }

            return $rules;
        };
        $publicId = 7410000;

        Property::forAll(
            'after one forced sync the target routes as the source, the plan is empty and a second sync writes nothing',
            static fn (Randomizer $r): array => [$set($r), $r->getInt(0, 3) === 0 ? [] : $set($r)],
            function (array $pair) use (&$publicId): void {
                self::cleanUp();
                $publicId++;
                $source = self::rotator(self::SOURCE, $publicId);
                self::storeRules($source, $pair[0]);
                $target = self::rotator(self::TARGET, $publicId);
                self::storeRules($target, $pair[1]);
                $this->assertOneSyncFinishes($source, $target);
            },
            40
        );
    }
}
