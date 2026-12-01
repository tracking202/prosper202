<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\RotatorsController;
use Api\V3\Support\RemoteApiClient;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncEngine;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Rotator\RuleOrder;
use Tests\Support\RotatorControllerRemoteApiClient;

/**
 * A sync writes a redirector's rules on the target whole or not at all.
 *
 * It removed every rule of the target's redirector and then posted the
 * source's one at a time, so a rule the target refused stopped it with the
 * target holding only the rules before that one: on a re-sync, the
 * target's own rules were gone. Since 1.9.79 the target refuses a rule
 * with no criterion, which rules stored before then can be, so a sync that
 * had worked stripped the target's redirector. It writes the rules as one
 * set now (PUT /rotators/{id}/rules), which the target takes whole or
 * refuses with nothing written, and only an install without that route is
 * written to the old way.
 *
 * Source and target are two accounts on one scratch database, each served
 * by the real RotatorsController (RotatorControllerRemoteApiClient); only
 * the HTTP exchange is replaced. Skips unless a scratch database is
 * configured (P202_TEST_DB_HOST, P202_TEST_DB_PORT, P202_TEST_DB_USER,
 * P202_TEST_DB_PASS, P202_TEST_DB_NAME); the schema is installed into it.
 *
 * @group integration
 */
final class SyncRotatorRulesIntegrationTest extends TestCase
{
    private const SOURCE = 5531;
    private const TARGET = 5532;


    private static ?\mysqli $db = null;

    private static ?\mysqli $other = null;

    private static string $otherName = '';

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
            if (self::$other !== null) {
                self::$other->close();
                self::$db->query('DROP DATABASE IF EXISTS `' . self::$otherName . '`');
                self::$other = null;
            }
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
        $this->stateDir = sys_get_temp_dir() . '/p202-sync-rules-test-' . bin2hex(random_bytes(4));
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

    private static function rotators(int $user, ?\mysqli $db = null): RotatorsController
    {
        return new RotatorsController($db ?? self::$db, $user);
    }

    /**
     * A second install's database, beside the scratch one: a public id is
     * one install's, so a redirector the target lacks can be created there
     * with the source's (ROTATOR-22 refuses one another redirector holds).
     */
    private static function otherInstall(): \mysqli
    {
        if (self::$other === null) {
            $name = (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202') . '_other_install';
            self::assertTrue(self::$db->query('DROP DATABASE IF EXISTS `' . $name . '`'), (string) self::$db->error);
            self::assertTrue(self::$db->query('CREATE DATABASE `' . $name . '`'), (string) self::$db->error);
            $other = mysqli_connect(
                (string) getenv('P202_TEST_DB_HOST'),
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                $name,
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
            $other->query("SET SESSION sql_mode=''");
            (new SchemaInstaller($other))->install();
            $other->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
            self::$other = $other;
            self::$otherName = $name;
        }

        return self::$other;
    }

    /** A redirector of $user's, with the public id a sync matches it by. */
    private static function rotator(int $user, int $publicId): int
    {
        $made = self::rotators($user)->create(['name' => 'synced', 'default_url' => 'https://default.example/']);
        $id = (int) $made['data']['id'];
        $sql = "UPDATE 202_rotators SET public_id = $publicId WHERE id = $id";
        self::assertTrue(self::$db->query($sql), (string) self::$db->error);

        return $id;
    }

    /**
     * A rule of a set: its name, one criterion ("type value") and one URL.
     *
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private static function rule(string $name, string $criterion, string $url, array $more = []): array
    {
        [$type, $value] = explode(' ', $criterion, 2);

        return ['rule_name' => $name, 'criteria' => [['type' => $type, 'statement' => 'is', 'value' => $value]],
            'redirects' => [['redirect_url' => $url]]] + $more;
    }

    /** @param list<array<string, mixed>> $rules */
    private static function setRules(int $user, int $rotator, array $rules): void
    {
        self::rotators($user)->setRules($rotator, ['rules' => $rules], false, static function (): void {
        });
    }

    /** A rule as POST stored one before 1.9.79: no criterion, so every visitor. */
    private static function ruleWithNoCriterion(int $rotator, string $name, string $url): void
    {
        $sql = [
            "INSERT INTO 202_rotator_rules SET rotator_id = $rotator, rule_name = '$name',"
                . ' splittest = 0, status = 1, position = 99',
            'INSERT INTO 202_rotator_rules_redirects SET rule_id = LAST_INSERT_ID(),'
                . " redirect_url = '$url', weight = '100', name = ''",
        ];
        foreach ($sql as $statement) {
            self::assertTrue(self::$db->query($statement), (string) self::$db->error);
        }
    }

    /**
     * The redirector's rules as the redirects try them: name, status,
     * criteria and destinations, without the ids a write assigns.
     *
     * @return list<array<string, mixed>>
     */
    private static function rules(int $user, int $rotator, ?\mysqli $db = null): array
    {
        $out = [];
        foreach (self::rotators($user, $db)->listRules($rotator)['data'] as $rule) {
            $out[] = [
                'rule_name' => $rule['rule_name'],
                'status' => (int) $rule['status'],
                'criteria' => array_map(
                    static fn (array $c): string => "{$c['type']} {$c['statement']} {$c['value']}",
                    $rule['criteria']
                ),
                'redirects' => array_map(
                    static fn (array $r): string => (string) $r['redirect_url'],
                    $rule['redirects']
                ),
            ];
        }

        return $out;
    }

    /**
     * A sync of the redirectors, with force_update and skip_errors; $withRules false is a target before 1.9.81.
     *
     * @return array{0: array<string, mixed>, 1: RotatorControllerRemoteApiClient} the result, the target
     */
    private function sync(bool $ruleSetRoute = true, bool $withRules = true, ?\mysqli $targetDb = null): array
    {
        $source = new RotatorControllerRemoteApiClient(self::$db, self::SOURCE);
        $target = new RotatorControllerRemoteApiClient($targetDb ?? self::$db, self::TARGET, $ruleSetRoute, $withRules);
        $engine = new class (new ServerStateStore($this->stateDir), $source, $target) extends SyncEngine {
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
        $profile = ['url' => 'http://unused.example', 'api_key' => 'key'];
        $out = $engine->execute($profile, $profile, 'rotators', ['force_update' => true, 'skip_errors' => true]);

        return [$out['results']['rotators'], $target];
    }

    /**
     * A source rule stored before 1.9.79 with no criterion, which the
     * redirects read as every visitor, reaches the target as country is ALL,
     * which they read the same way, and a second sync finds nothing to change.
     *
     * @dataProvider routes
     */
    public function testARuleWithNoCriterionSyncsAsEveryVisitor(bool $ruleSetRoute): void
    {
        $source = self::rotator(self::SOURCE, 7300001);
        self::setRules(self::SOURCE, $source, [self::rule('france', 'country France(FR)', 'https://fr.example/')]);
        self::ruleWithNoCriterion($source, 'everyone', 'https://everyone.example/');
        $target = self::rotator(self::TARGET, 7300001);
        self::setRules(self::TARGET, $target, [self::rule('replaced', 'device bot', 'https://bot.example/')]);

        [$result] = $this->sync($ruleSetRoute);

        self::assertSame(0, $result['failed'], json_encode($result) ?: '');
        $everyone = ['rule_name' => 'everyone', 'status' => 1, 'criteria' => ['country is ALL'],
            'redirects' => ['https://everyone.example/']];
        self::assertSame($everyone, self::rules(self::TARGET, $target)[1]);

        [$again] = $this->sync($ruleSetRoute);
        self::assertSame([0, 0], [$again['failed'], $again['updated']], json_encode($again) ?: '');
    }

    /**
     * A source redirector with more rules than the target takes in one set
     * (200) is refused whole, naming how many it has: the target keeps the
     * rules it had rather than a first part of the source's.
     */
    public function testASourceWithTooManyRulesLeavesTheTargetsRulesAsTheyWere(): void
    {
        $source = self::rotator(self::SOURCE, 7300002);
        for ($i = 0; $i < 201; $i++) {
            self::ruleWithNoCriterion($source, "r$i", "https://r$i.example/");
        }
        $target = self::rotator(self::TARGET, 7300002);
        self::setRules(self::TARGET, $target, [self::rule('kept', 'country ALL', 'https://kept.example/')]);
        $before = self::rules(self::TARGET, $target);

        [$result] = $this->sync();

        self::assertSame($before, self::rules(self::TARGET, $target), "the target's rules as they were");
        self::assertSame(1, $result['failed'], json_encode($result) ?: '');
        self::assertStringContainsString('At most 200 rules; the source redirector has 201, and none was written',
            $result['errors'][0]);
    }

    /** The target's redirector takes the source's rules in place of its own, in the source's order. */
    public function testTheTargetTakesTheSourcesRulesInTheirOrder(): void
    {
        $source = self::rotator(self::SOURCE, 7300003);
        self::setRules(self::SOURCE, $source, [
            self::rule('bots', 'device bot', 'https://bot.example/'),
            self::rule('paused', 'country ALL', 'https://paused.example/', ['status' => 0]),
            self::rule('everyone', 'country ALL', 'https://everyone.example/'),
        ]);
        $target = self::rotator(self::TARGET, 7300003);
        self::setRules(self::TARGET, $target, [self::rule('replaced', 'country ALL', 'https://old.example/')]);

        [$result, $client] = $this->sync();

        self::assertSame([0, 1], [$result['failed'], $result['updated']], json_encode($result) ?: '');
        self::assertSame(self::rules(self::SOURCE, $source), self::rules(self::TARGET, $target));
        self::assertContains("PUT rotators/$target/rules", $client->requests);
    }

    /**
     * A rule stored with a NULL status, which the redirects read as inactive,
     * stays inactive on the target: the redirects there don't try it.
     *
     * @dataProvider routes
     */
    public function testARuleWithANullStatusSyncsInactive(bool $ruleSetRoute): void
    {
        $source = self::rotator(self::SOURCE, 7300009);
        self::setRules(self::SOURCE, $source, [
            self::rule('legacy', 'country ALL', 'https://legacy.example/'),
            self::rule('live', 'country ALL', 'https://live.example/'),
        ]);
        self::assertTrue(self::$db->query(
            "UPDATE 202_rotator_rules SET status = NULL WHERE rotator_id = $source AND rule_name = 'legacy'"
        ), (string) self::$db->error);
        $target = self::rotator(self::TARGET, 7300009);

        [$result] = $this->sync($ruleSetRoute);

        self::assertSame(0, $result['failed'], json_encode($result) ?: '');
        $active = RuleOrder::activeRules(self::$db, $target, static fn (string $sql): array
            => self::$db->query($sql)->fetch_all(MYSQLI_ASSOC));
        $names = [];
        foreach (self::rotators(self::TARGET)->listRules($target)['data'] as $rule) {
            $names[(int) $rule['id']] = $rule['rule_name'];
        }
        self::assertSame(['live'], array_map(static fn (array $row): string => $names[(int) $row['rule_id']], $active));
    }

    /** @return array<string, array{bool}> */
    public static function routes(): array
    {
        return ['as a set' => [true], 'one rule at a time' => [false]];
    }

    /**
     * A source rule with two destinations and splittest 0, which the API
     * stores and the redirects split by weight, reaches the target with its
     * weights. The rule check refused it as sending every visitor to one
     * destination, so the sync of its redirector failed.
     *
     * @dataProvider routes
     */
    public function testARuleSplitWithTheSwitchOffSyncsWithItsWeights(bool $ruleSetRoute): void
    {
        $source = self::rotator(self::SOURCE, 7300010);
        self::setRules(self::SOURCE, $source, [[
            'rule_name' => 'even', 'splittest' => 1,
            'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => 'ALL']],
            'redirects' => [['redirect_url' => 'https://a.example/', 'weight' => 60], ['redirect_url' => 'https://b.example/', 'weight' => 40]],
        ]]);
        // As the API stores a rule sent with no splittest.
        self::assertTrue(self::$db->query("UPDATE 202_rotator_rules SET splittest = 0 WHERE rotator_id = $source"), (string) self::$db->error);
        $target = self::rotator(self::TARGET, 7300010);

        [$result] = $this->sync($ruleSetRoute);

        self::assertSame(0, $result['failed'], json_encode($result) ?: '');
        self::assertSame(self::rules(self::SOURCE, $source), self::rules(self::TARGET, $target));
        $synced = self::rotators(self::TARGET)->listRules($target)['data'][0];
        self::assertSame(0, (int) $synced['splittest']);
        self::assertSame(['60', '40'], array_map('strval', array_column($synced['redirects'], 'weight')));
    }

    /**
     * An install from before 1.9.79 has no PUT /rotators/{id}/rules: its
     * rules are written one at a time, as before, and it stores them.
     */
    public function testAnInstallWithoutTheRuleSetRouteIsWrittenOneRuleAtATime(): void
    {
        $source = self::rotator(self::SOURCE, 7300004);
        self::setRules(self::SOURCE, $source, [
            self::rule('bots', 'device bot', 'https://bot.example/'),
            self::rule('everyone', 'country ALL', 'https://everyone.example/'),
        ]);
        $target = self::rotator(self::TARGET, 7300004);
        self::setRules(self::TARGET, $target, [self::rule('replaced', 'country ALL', 'https://old.example/')]);

        [$result, $client] = $this->sync(false);

        self::assertSame([0, 1], [$result['failed'], $result['updated']], json_encode($result) ?: '');
        self::assertSame(self::rules(self::SOURCE, $source), self::rules(self::TARGET, $target));
        self::assertContains("POST rotators/$target/rules", $client->requests);
    }

    /**
     * The redirector's rules with their ids: rule name => [rule id,
     * [destination URL => destination id], [criterion => criterion id]].
     *
     * @return array<string, array{0: int, 1: array<string, int>, 2: array<string, int>}>
     */
    private static function ids(int $user, int $rotator): array
    {
        $out = [];
        foreach (self::rotators($user)->listRules($rotator)['data'] as $rule) {
            $redirects = [];
            foreach ($rule['redirects'] as $r) {
                $redirects[(string) $r['redirect_url']] = (int) $r['id'];
            }
            $criteria = [];
            foreach ($rule['criteria'] as $c) {
                $criteria["{$c['type']} {$c['statement']} {$c['value']}"] = (int) $c['id'];
            }
            $out[(string) $rule['rule_name']] = [(int) $rule['id'], $redirects, $criteria];
        }

        return $out;
    }

    /**
     * A source rule the target refuses in the middle of the set (a criterion
     * of a type the redirects do not read, stored on the source directly)
     * refuses the set: the target keeps its rules, their ids, criteria and
     * destinations as they were, and the error names the source rule. The
     * rules were removed and posted one at a time, so the target was left
     * with only the first.
     */
    public function testARuleRefusedMidSetLeavesTheTargetAsItWas(): void
    {
        $source = self::rotator(self::SOURCE, 7300011);
        self::setRules(self::SOURCE, $source, [
            self::rule('first', 'country ALL', 'https://first.example/'),
            self::rule('refused', 'device bot', 'https://refused.example/'),
            self::rule('third', 'country ALL', 'https://third.example/'),
        ]);
        $sql = 'UPDATE 202_rotator_rules_criteria c JOIN 202_rotator_rules r ON r.id = c.rule_id'
            . " SET c.type = 'nonsense' WHERE r.rotator_id = $source AND r.rule_name = 'refused'";
        self::assertTrue(self::$db->query($sql), (string) self::$db->error);
        self::assertSame(1, self::$db->affected_rows, 'the refused criterion planted');
        $target = self::rotator(self::TARGET, 7300011);
        self::setRules(self::TARGET, $target, [
            self::rule('first', 'country ALL', 'https://old-first.example/'),
            self::rule('kept', 'device bot', 'https://kept.example/'),
        ]);
        $before = self::rotators(self::TARGET)->listRules($target)['data'];

        [$result, $client] = $this->sync();

        self::assertSame($before, self::rotators(self::TARGET)->listRules($target)['data'], "the target's rules as they were");
        self::assertSame(1, $result['failed'], json_encode($result) ?: '');
        self::assertStringContainsString('the source rule "refused": ', $result['errors'][0]);
        self::assertContains("PUT rotators/$target/rules", $client->requests);
        self::assertNotContains("POST rotators/$target/rules", $client->requests);
        foreach ($client->requests as $request) {
            self::assertStringStartsNotWith('DELETE', $request);
        }
    }

    /**
     * A resync keeps the ids of the target's rules, destinations and
     * criteria it keeps, which the target's clicks name: a rule by its name,
     * a destination by its URL, a criterion by its type and statement. A
     * rule inserted ahead of the others on the source does not move their
     * ids onto it. Every rule and destination took a new id on each resync,
     * so the target's clicks lost their rule and destination in reports.
     */
    public function testAResyncKeepsTheTargetsIdsForWhatItKeeps(): void
    {
        $source = self::rotator(self::SOURCE, 7300012);
        $target = self::rotator(self::TARGET, 7300012);
        self::setRules(self::SOURCE, $source, [
            self::rule('us', 'country US', 'https://us.example/'),
            self::rule('bots', 'device bot', 'https://bot.example/'),
        ]);

        [$first] = $this->sync();
        self::assertSame(0, $first['failed'], json_encode($first) ?: '');
        $synced = self::ids(self::TARGET, $target);

        self::setRules(self::SOURCE, $source, [
            self::rule('new', 'country ALL', 'https://new.example/'),
            [
                'rule_name' => 'us', 'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => 'CA']],
                // A kept destination is read back ahead of a new one (inStoredOrder()).
                'redirects' => [
                    ['redirect_url' => 'https://us.example/', 'weight' => 50],
                    ['redirect_url' => 'https://added.example/', 'weight' => 50],
                ],
            ],
            self::rule('bots', 'device bot', 'https://bot.example/'),
        ]);
        self::assertTrue(self::$db->query("UPDATE 202_rotators SET name = 'renamed' WHERE id = $source"), (string) self::$db->error);

        [$second] = $this->sync();

        self::assertSame([0, 1], [$second['failed'], $second['updated']], json_encode($second) ?: '');
        self::assertSame(self::rules(self::SOURCE, $source), self::rules(self::TARGET, $target));
        $resynced = self::ids(self::TARGET, $target);
        self::assertSame(['new', 'us', 'bots'], array_keys($resynced));
        self::assertSame($synced['bots'], $resynced['bots'], 'an unchanged rule keeps its ids');
        self::assertSame($synced['us'][0], $resynced['us'][0], 'a changed rule keeps its id');
        self::assertSame($synced['us'][1]['https://us.example/'], $resynced['us'][1]['https://us.example/'], 'a kept destination keeps its id');
        self::assertGreaterThan($synced['us'][1]['https://us.example/'], $resynced['us'][1]['https://added.example/']);
        self::assertSame(array_values($synced['us'][2]), array_values($resynced['us'][2]), 'a criterion of the same type keeps its id');
        self::assertNotContains($resynced['new'][0], [$synced['us'][0], $synced['bots'][0]], 'a new rule takes a new id');
    }

    /**
     * A rule renamed on the source keeps its id on the target: no target
     * rule has its new name, so it pairs with the one that has its criteria
     * and destinations. A rule paired neither way is new.
     */
    public function testARenamedRuleKeepsItsId(): void
    {
        $source = self::rotator(self::SOURCE, 7300013);
        $target = self::rotator(self::TARGET, 7300013);
        self::setRules(self::SOURCE, $source, [
            self::rule('us', 'country US', 'https://us.example/'),
            self::rule('bots', 'device bot', 'https://bot.example/'),
        ]);
        [$first] = $this->sync();
        self::assertSame(0, $first['failed'], json_encode($first) ?: '');
        $synced = self::ids(self::TARGET, $target);

        self::setRules(self::SOURCE, $source, [
            self::rule('United States', 'country US', 'https://us.example/'),
            self::rule('crawlers', 'device bot', 'https://crawler.example/'),
        ]);

        [$second] = $this->sync();

        self::assertSame([0, 1], [$second['failed'], $second['updated']], json_encode($second) ?: '');
        self::assertSame(self::rules(self::SOURCE, $source), self::rules(self::TARGET, $target));
        $resynced = self::ids(self::TARGET, $target);
        self::assertSame($synced['us'], $resynced['United States'], 'a renamed rule keeps its ids');
        self::assertNotSame($synced['bots'][0], $resynced['crawlers'][0], 'a rule renamed and changed is new');
    }

    /**
     * A source redirector with no rules clears the target's in one write
     * (an empty set), not by removing them one at a time.
     */
    public function testASourceWithNoRulesClearsTheTargetInOneWrite(): void
    {
        self::rotator(self::SOURCE, 7300014);
        $target = self::rotator(self::TARGET, 7300014);
        self::setRules(self::TARGET, $target, [
            self::rule('a', 'country ALL', 'https://a.example/'),
            self::rule('b', 'country ALL', 'https://b.example/'),
        ]);

        [$result, $client] = $this->sync();

        self::assertSame([0, 1], [$result['failed'], $result['updated']], json_encode($result) ?: '');
        self::assertSame([], self::rules(self::TARGET, $target));
        self::assertContains("PUT rotators/$target/rules", $client->requests);
        foreach ($client->requests as $request) {
            self::assertStringStartsNotWith('DELETE', $request);
        }
    }

    /**
     * The redirector's own fields and its rules land together: a source rule
     * the target refuses leaves the target's name as well as its rules, in
     * one request. A target that does not advertise
     * features.rotator_with_rules is written in two steps, as before, and
     * the error says the redirector's update landed.
     */
    public function testTheRedirectorAndItsRulesLandTogether(): void
    {
        $source = self::rotator(self::SOURCE, 7300015);
        self::setRules(self::SOURCE, $source, [self::rule('refused', 'device bot', 'https://refused.example/')]);
        $sql = 'UPDATE 202_rotator_rules_criteria c JOIN 202_rotator_rules r ON r.id = c.rule_id'
            . " SET c.type = 'nonsense' WHERE r.rotator_id = $source";
        self::assertTrue(self::$db->query($sql), (string) self::$db->error);
        self::assertSame(1, self::$db->affected_rows, 'the refused criterion planted');
        self::assertTrue(self::$db->query("UPDATE 202_rotators SET name = 'renamed' WHERE id = $source"), (string) self::$db->error);
        $target = self::rotator(self::TARGET, 7300015);
        self::setRules(self::TARGET, $target, [self::rule('kept', 'country ALL', 'https://kept.example/')]);
        $before = self::rotators(self::TARGET)->get($target)['data'];

        [$result, $client] = $this->sync();

        self::assertSame($before, self::rotators(self::TARGET)->get($target)['data'], 'the target as it was, name and rules');
        self::assertSame(1, $result['failed'], json_encode($result) ?: '');
        self::assertStringContainsString('update: 422 from PUT rotators/' . $target . '/rules', $result['errors'][0]);
        self::assertStringContainsString('the source rule "refused": ', $result['errors'][0]);
        self::assertNotContains("PUT rotators/$target", $client->requests);

        [$old, $oldClient] = $this->sync(true, false);

        self::assertSame('renamed', self::rotators(self::TARGET)->get($target)['data']['name'], 'the two-step write lands its first step');
        self::assertSame($before['rules'], self::rotators(self::TARGET)->get($target)['data']['rules']);
        self::assertStringContainsString('update (applied; its rules then failed)', $old['errors'][0]);
        self::assertContains("PUT rotators/$target", $oldClient->requests);
    }

    /**
     * A redirector the target lacks is created with its rules in one
     * request: a source rule the target refuses creates no redirector. A
     * target before 1.9.81 creates it and then refuses its rules.
     */
    public function testARedirectorIsCreatedWithItsRulesOrNotAtAll(): void
    {
        $source = self::rotator(self::SOURCE, 7300016);
        self::setRules(self::SOURCE, $source, [
            self::rule('good', 'country ALL', 'https://good.example/'),
            self::rule('refused', 'device bot', 'https://refused.example/'),
        ]);
        $sql = 'UPDATE 202_rotator_rules_criteria c JOIN 202_rotator_rules r ON r.id = c.rule_id'
            . " SET c.type = 'nonsense' WHERE r.rotator_id = $source AND r.rule_name = 'refused'";
        self::assertTrue(self::$db->query($sql), (string) self::$db->error);
        self::assertSame(1, self::$db->affected_rows, 'the refused criterion planted');
        $other = self::otherInstall();
        $other->query('DELETE FROM 202_rotators WHERE user_id = ' . self::TARGET);
        $targets = static fn (): int => (int) $other->query('SELECT COUNT(*) FROM 202_rotators WHERE user_id = ' . self::TARGET)->fetch_row()[0];

        [$result] = $this->sync(true, true, $other);

        self::assertSame(0, $targets(), 'no redirector created');
        self::assertSame([1, 0], [$result['failed'], $result['created']], json_encode($result) ?: '');
        self::assertStringContainsString('create: 422 from POST rotators', $result['errors'][0]);
        self::assertStringContainsString('the source rule "refused": ', $result['errors'][0]);

        self::assertTrue(self::$db->query("UPDATE 202_rotator_rules_criteria SET type = 'device' WHERE rotator_id = $source AND type = 'nonsense'"), (string) self::$db->error);

        [$made, $client] = $this->sync(true, true, $other);

        self::assertSame([0, 1], [$made['failed'], $made['created']], json_encode($made) ?: '');
        $created = (int) $other->query('SELECT id, public_id FROM 202_rotators WHERE user_id = ' . self::TARGET)->fetch_row()[0];
        self::assertSame(self::rules(self::SOURCE, $source), self::rules(self::TARGET, $created, $other));
        self::assertSame('7300016', (string) $other->query("SELECT public_id FROM 202_rotators WHERE id = $created")->fetch_row()[0], 'the source\'s public id');
        self::assertNotContains("PUT rotators/$created/rules", $client->requests, 'one request, the create');
    }

    /**
     * ROTATOR-22: a redirector whose public id another redirector holds on
     * the target (here another account of one install) is refused by name,
     * every run, and never created under another id: that copy matched no
     * later sync, so each one created another.
     */
    public function testARedirectorWhosePublicIdIsTakenOnTheTargetIsRefusedNotCopied(): void
    {
        self::rotator(self::SOURCE, 7300022);
        $targets = static fn (): int => (int) self::$db->query('SELECT COUNT(*) FROM 202_rotators WHERE user_id = ' . self::TARGET)->fetch_row()[0];

        for ($run = 1; $run <= 3; $run++) {
            [$result] = $this->sync();

            self::assertSame([1, 0], [$result['failed'], $result['created']], "run $run: " . (json_encode($result) ?: ''));
            self::assertStringContainsString("create: 422 from POST rotators: Validation failed (public_id: 7300022 is another redirector's public id", $result['errors'][0]);
            self::assertSame(0, $targets(), "run $run: no copy on the target");
        }

        try {
            self::rotators(self::TARGET)->create(['name' => 'mine', 'default_url' => 'https://d.example/', 'public_id' => 7300022]);
            self::fail('A taken public id was accepted');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertSame(\Api\V3\ErrorCode::PUBLIC_ID_TAKEN, $e->errorCode());
            self::assertSame(['public_id' => "7300022 is another redirector's public id (the rtr link's id); leave it out and a free one is chosen"], $e->getFieldErrors());
        }
        $free = self::rotators(self::TARGET)->create(['name' => 'mine', 'default_url' => 'https://d.example/', 'public_id' => 7300023]);
        self::assertSame(7300023, (int) $free['data']['public_id'], 'a free one is kept');
    }

    /** A source redirector with no rules leaves the target's with none. */
    public function testASourceWithNoRulesLeavesTheTargetWithNone(): void
    {
        self::rotator(self::SOURCE, 7300005);
        $target = self::rotator(self::TARGET, 7300005);
        self::setRules(self::TARGET, $target, [self::rule('removed', 'country ALL', 'https://old.example/')]);

        [$result] = $this->sync();

        self::assertSame([0, 1], [$result['failed'], $result['updated']], json_encode($result) ?: '');
        self::assertSame([], self::rules(self::TARGET, $target));
    }
}
