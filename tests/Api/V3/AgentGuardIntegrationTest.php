<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\AgentGuardController;
use Api\V3\ErrorCode;
use Api\V3\Exception\GuardRefusedException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\HttpException;
use Api\V3\Support\AgentGuardBudgets;
use Api\V3\Support\AgentGuardGate;
use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\GuardState;
use Prosper202\AgentGuard\Policy;
use Prosper202\AgentGuard\UnreadableGuardException;

/**
 * The AI agent limits against a real server: the controller's answers and
 * refusals, the log, the kill switch, a check made before a change elsewhere,
 * and the gate's decision for each kind of caller: a person signed in, a key
 * made by connecting an AI assistant, and a plain API key.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST, ...); it
 * writes users 6191-6192's rows.
 *
 * @group integration
 */
final class AgentGuardIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 6191;
    private const OTHER = 6192;
    private const NOW_MS = 1767182400000; // 2025-12-31T12:00:00Z
    private const AI_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa61910001';
    /** Approvals off, so the caps and steps are what decides. */
    private const RULES_DECIDE = ['any_increase' => false, 'budget_increase_over' => 0, 'new_spend' => false];
    private const OTHER_AI_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa61910003';
    private const PLAIN_KEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb61910002';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'USD'");
        }
        foreach ([self::AI_KEY => 'AI: Claude', self::OTHER_AI_KEY => 'AI: Claude', self::PLAIN_KEY => 'reporting script'] as $key => $label) {
            self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES (' . self::USER . ', '
                . self::str($key) . ', NULL, ' . self::str($label) . ', ' . time() . ')');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        foreach (['202_agent_guard', '202_agent_guard_log', '202_agent_guard_pauses', '202_spend_ledger', '202_ad_spend_sync', '202_ad_connections', '202_conversion_logs'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
        // The tests share one connection, and an allowed check keeps the account's lock until released.
        self::q('DO RELEASE_ALL_LOCKS()');
    }

    private static function cleanUp(): void
    {
        foreach (['202_agent_guard', '202_agent_guard_log', '202_agent_guard_pauses', '202_spend_ledger', '202_ad_spend_sync', '202_ad_connections', '202_conversion_logs', '202_api_keys', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    private static function gate(
        string $key,
        bool $session = false,
        ?array $budgets = null,
        int $lockWait = 15,
        ?\Closure $targetBid = null,
    ): AgentGuardGate {
        return new AgentGuardGate(
            self::$db,
            $key,
            self::USER,
            $session,
            static fn (int $account, string $currency, array $args): array => $budgets ?? [null, 'The campaign\'s budget could not be read.'],
            static fn (): int => self::NOW_MS,
            $lockWait,
            $targetBid,
            $targetBid === null ? null : static fn (int $account, int $connection, string $group): ?array => ['status' => 'active', 'currency' => 'USD',
                'bid' => self::cpa((int) $targetBid($account, 'USD', ['connection_id' => $connection, 'object_id' => $group]))],
        );
    }

    /** @return array<string, mixed> a Target CPA as a new ad group is sent it */
    private static function cpa(int $micros): array
    {
        return ['billing_event_type' => 'click', 'strategy' => 'target_cpa', 'target_micros' => $micros];
    }

    /**
     * An ad account in memory with adgrp_201 on Target CPA 30, and the writes to it a key sends, checked and noted as
     * index.php does. A write answers the new ad group's id or 'ran', or the decision and its reasons' codes.
     */
    private static function adAccount(string $key = self::AI_KEY): object
    {
        return new class (self::$db, self::USER, $key, self::NOW_MS, self::cpa(30_000_000)) {
            /** @var array<string, array{status: string, currency: string, bid: array<string, mixed>}|null> null: cannot be read */
            public array $groups = [];
            /** @var list<string> the ad groups read */
            public array $reads = [];
            public ?\Throwable $fails = null;
            public string $connection = '4';
            private int $made = 900;

            /** @param array<string, mixed> $bid */
            public function __construct(private readonly \mysqli $db, private readonly int $user, public string $key, public int $nowMs, array $bid)
            {
                $this->groups['adgrp_201'] = ['status' => 'active', 'currency' => 'USD', 'bid' => $bid];
            }

            private function gate(): AgentGuardGate
            {
                $group = function (int $account, int $connection, string $id): ?array {
                    $this->reads[] = $id;

                    return $this->groups[$id] ?? null;
                };

                return new AgentGuardGate($this->db, $this->key, $this->user, false, static fn (): array => [['budgets' => [], 'paused_budgets' => []], null],
                    fn (): int => $this->nowMs, 5, fn (int $account, string $currency, array $args): ?int => ($this->groups[$args['object_id']]['bid']['strategy'] ?? null) === 'target_cpa'
                        ? $this->groups[$args['object_id']]['bid']['target_micros'] : null, $group);
            }

            /** @param array<string, mixed> $body */
            public function copy(string $like, ?string $target = null, string $status = 'paused', array $body = []): string
            {
                return $this->send("campaigns/cmpn_7/ad-groups", ['like_ad_group' => $like, 'status' => $status] + ($target === null ? [] : ['target' => $target]) + $body);
            }

            public function target(string $id, string $target): string
            {
                return $this->send("ad-groups/$id/target", ['target' => $target]);
            }

            public function activate(string $id): string
            {
                return $this->send("ad-groups/$id/activate");
            }

            /** @return \Closure(): string applies the proposal, with its bid as saved now */
            public function stage(string $like, ?string $target = null, string $status = 'active'): \Closure
            {
                $body = ['like_ad_group' => $like, 'status' => $status] + ($target === null ? [] : ['target' => $target]);
                $preview = ['create' => ['status' => $status, 'bidding_config' => $this->bid($body)]];
                $this->gate()->check($this->user, 'POST', "/ad-connections/{$this->connection}/campaigns/cmpn_7/ad-groups", 'ad-connections', AgentGuardGate::STAGED, true, $body, $preview);

                return fn (): string => $this->send('campaigns/cmpn_7/ad-groups', $body, $preview);
            }

            /**
             * @param array<string, mixed> $body
             * @return array<string, mixed>
             */
            private function bid(array $body): array
            {
                $bid = $this->groups[$body['like_ad_group']]['bid'];

                return isset($body['target']) ? ['strategy' => 'target_cpa', 'target_micros' => (int) round((float) $body['target'] * 1_000_000)] + array_diff_key($bid, ['max_bid_micros' => 1]) : $bid;
            }

            /**
             * @param array<string, mixed> $body
             * @param array<string, mixed>|null $preview
             */
            private function send(string $path, array $body = [], ?array $preview = null): string
            {
                $gate = $this->gate();
                try {
                    $log = $gate->check($this->user, 'POST', "/ad-connections/{$this->connection}/$path", 'ad-connections',
                        $preview === null ? AgentGuardGate::DIRECT : AgentGuardGate::APPLY, true, $body, $preview);
                } catch (GuardRefusedException $e) {
                    return $e->getDetails()['decision'] . ' ' . implode(' ', array_column($e->getDetails()['reasons'], 'code'));
                }
                try {
                    if ($this->fails !== null) {
                        $gate->notRun($this->user, $log, $this->fails);

                        return 'failed';
                    }
                    if (str_starts_with($path, 'campaigns/')) {
                        $id = 'adgrp_' . ++$this->made;
                        $this->groups[$id] = ['status' => $body['status'], 'currency' => 'USD', 'bid' => $preview['create']['bidding_config'] ?? $this->bid($body)];
                        $gate->ran($this->user, $log, ['data' => ['id' => $id, 'created' => true]]);

                        return $id;
                    }
                    [, $id, $action] = explode('/', $path);
                    if ($action === 'target') {
                        $this->groups[$id]['bid']['target_micros'] = (int) round((float) $body['target'] * 1_000_000);
                    } else {
                        $this->groups[$id]['status'] = 'active';
                    }
                    $gate->ran($this->user, $log, ['data' => ['record' => ['id' => $id]]]);

                    return 'ran';
                } finally {
                    $gate->release($this->user);
                }
            }

            /** The highest Target CPA in the account, in its currency. */
            public function highest(): float
            {
                return max(array_map(static fn (?array $g): int => $g['bid']['target_micros'] ?? 0, $this->groups)) / 1_000_000;
            }
        };
    }

    /** @param array<string, mixed> $policy limits that let an agent turn things on, over the starting ones */
    private static function agentsMayTurnOn(array $policy = []): void
    {
        self::api()->put(self::settings($policy + ['mode' => 'enforce', 'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24]]));
    }

    /** A second connection, as a request running at the same time has. */
    private static function otherConnection(): \mysqli
    {
        return mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    private static function takeLock(\mysqli $conn): string
    {
        $name = 'p202_guard_' . sha1((string) self::$db->query('SELECT DATABASE()')->fetch_row()[0]) . '_' . self::USER;

        return (string) $conn->query('SELECT GET_LOCK(' . self::str($name) . ', 0)')->fetch_row()[0];
    }

    private static function api(int $user = self::USER, string $key = ''): AgentGuardController
    {
        return new AgentGuardController(self::$db, $user, self::gate($key, $key === ''), 'signed in as user ' . $user, static fn (): int => self::NOW_MS);
    }

    /** @return array<string, mixed> */
    private static function settings(array $policy = [], bool $enabled = true, string $appliesTo = 'ai_connections'): array
    {
        return ['enabled' => $enabled, 'applies_to' => $appliesTo, 'policy' => array_replace(Policy::starting('USD'), $policy)];
    }

    /** @param callable(): mixed $call @return array<string, string> */
    private static function refused(callable $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->getFieldErrors();
        }
        self::fail('accepted');
    }

    private static function guardRefusal(callable $call): GuardRefusedException
    {
        try {
            $call();
        } catch (GuardRefusedException $e) {
            return $e;
        }
        self::fail('let through');
    }

    /** @return list<array<string, mixed>> */
    private static function log(): array
    {
        return self::api()->log([])['data'];
    }

    public function testAnAccountThatNeverSavedThemIsHeldToTheStartingLimits(): void
    {
        $data = self::api()->get()['data'];
        self::assertSame([false, true, 'ai_connections', false, null], [$data['saved'], $data['enabled'], $data['applies_to'], $data['killed'], $data['pauses']]);
        self::assertSame(Policy::starting('USD'), $data['policy']);
        self::assertSame([], Policy::errors($data['policy']), 'the starting policy is one PUT accepts');

        $gate = self::gate(self::AI_KEY);
        self::assertTrue($gate->holds(self::USER));
        $on = self::guardRefusal(fn () => $gate->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_1/activate', 'ad-connections', AgentGuardGate::DIRECT, true));
        self::assertSame([ErrorCode::GUARD_ASK, 'new_spend'], [$on->errorCode(), $on->getDetails()['reasons'][0]['code']]);
        foreach ([['POST', '/ppc-networks', 'ppc-networks'], ['DELETE', '/ppc-networks/5', 'ppc-networks'], ['POST', '/ad-connections/4/campaigns/cmp_1/pause', 'ad-connections']] as [$method, $path, $area]) {
            self::assertIsInt($gate->check(self::USER, $method, $path, $area, AgentGuardGate::DIRECT, true), $method . ' ' . $path . ' runs, and is logged');
        }
        self::assertCount(4, self::log());
        self::assertNull(self::gate(self::PLAIN_KEY)->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_1/activate', 'ad-connections', AgentGuardGate::DIRECT, true), 'a plain API key is not held');

        $check = self::api()->check(['tool' => 'google_ads.set_budget', 'args' => ['campaign_id' => '1', 'amount' => 11], 'budgets' => ['1' => 10]])['data'];
        self::assertSame(['ask', false, true], [$check['decision'], $check['may_run'], $check['enabled']], 'a tool the policy does not list waits for a person');
        self::assertFalse(self::api()->get()['data']['saved'], 'none of it saved anything');
    }

    public function testLimitsSavedBeforeEveryRaiseAskedNowAsk(): void
    {
        $budgetTool = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount'];
        self::api()->put(self::settings(['anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24], 'tools' => Policy::starting('USD')['tools'] + ['meta.set_budget' => $budgetTool]]));
        self::q("UPDATE 202_agent_guard SET policy = JSON_REMOVE(policy, '$.approval.any_increase', '$.steps.max_budget_cut_pct', '$.kill_switch.pause_hours') WHERE user_id = " . self::USER);
        $policy = self::api()->get()['data']['policy'];
        self::assertSame([true, 0, 72], [$policy['approval']['any_increase'], $policy['steps']['max_budget_cut_pct'], $policy['kill_switch']['pause_hours']]);
        $asked = self::api()->check(['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '1', 'amount' => 100.01], 'budgets' => ['1' => 100]])['data'];
        self::assertSame(['ask', 'any_increase'], [$asked['decision'], $asked['reasons'][0]['code']]);
        self::assertSame('allow', self::api()->check(['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '1', 'amount' => 1], 'budgets' => ['1' => 100]])['data']['decision'], 'a cut of any size runs until a limit is set');
    }

    public function testSmallCutsAddUpToTheDaysLimit(): void
    {
        $budgetTool = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount'];
        self::api()->put(self::settings(['steps' => ['max_budget_cut_pct' => 20, 'cooldown_hours' => 0] + Policy::starting('USD')['steps'],
            'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24], 'tools' => Policy::starting('USD')['tools'] + ['meta.set_budget' => $budgetTool]]));
        $cut = static fn (float $from, float $to): array => self::api()->check(['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '1', 'amount' => $to], 'budgets' => ['1' => $from], 'will_run' => true])['data'];
        self::assertSame('allow', $cut(100, 90)['decision']);
        self::assertSame('allow', $cut(90, 80)['decision'], '20% under the day\'s 100');
        $third = $cut(80, 79);
        self::assertSame(['ask', 'cut_too_big'], [$third['decision'], $third['reasons'][0]['code']]);
        self::q('UPDATE 202_agent_guard_log SET created_ms = created_ms - 86400000 WHERE user_id = ' . self::USER);
        self::assertSame('allow', $cut(80, 79)['decision'], 'a day later it is measured from 80');
    }

    public function testSavingTakesTheWholeBodyAndRefusesByNameWhatItCannotTake(): void
    {
        $errors = self::refused(fn () => self::api()->put(['enabled' => true]));
        self::assertSame(['applies_to', 'policy'], array_keys($errors));
        self::assertArrayHasKey('enabld', self::refused(fn () => self::api()->put(self::settings() + ['enabld' => true])));
        self::assertArrayHasKey('enabled', self::refused(fn () => self::api()->put(['enabled' => 'true'] + self::settings())));
        self::assertArrayHasKey('applies_to', self::refused(fn () => self::api()->put(['applies_to' => 'everyone'] + self::settings())));
        self::assertArrayHasKey('policy.caps.daily_spend', self::refused(fn () => self::api()->put(self::settings(['caps' => ['daily_spend' => '500']]))));
        self::assertArrayHasKey('policy.caps.dialy_spend', self::refused(fn () => self::api()->put(self::settings(['caps' => ['dialy_spend' => 5]]))));
        self::assertArrayHasKey('policy.currency', self::refused(fn () => self::api()->put(self::settings(['currency' => 'usd']))));
        self::assertArrayHasKey('policy.tools.set budget', self::refused(fn () => self::api()->put(self::settings(['tools' => ['set budget' => ['kind' => 'budget', 'action' => 'allow']]]))));
        self::assertArrayHasKey('policy.rules', self::refused(fn () => self::api()->put(self::settings(['tools' => ['b' => ['kind' => 'budget', 'action' => 'check']]]))));
        self::assertFalse(self::api()->get()['data']['saved'], 'nothing refused was written');

        $policy = self::settings()['policy'];
        unset($policy['caps'], $policy['currency']);
        $policy['steps'] = ['max_budget_change_pct' => 50];
        $saved = self::api()->put(['enabled' => true, 'applies_to' => 'api_keys', 'policy' => $policy])['data'];
        self::assertTrue($saved['saved']);
        self::assertSame('USD', $saved['policy']['currency'], 'a policy without a currency takes the account\'s');
        self::assertSame(['daily_spend' => 0, 'monthly_spend' => 0, 'campaign_daily_budget' => 0], $saved['policy']['caps'], 'every group is stored');
        self::assertSame(['max_budget_change_pct' => 50, 'max_bid_change_pct' => 15, 'max_budget_cut_pct' => 0, 'max_changes_per_24h' => 12, 'cooldown_hours' => 24], $saved['policy']['steps'], 'a limit left out is the starting one, not 0 (off)');
        self::assertSame('signed in as user ' . self::USER, $saved['updated_by']);

        $back = self::api()->get()['data'];
        self::assertSame($saved['policy'], self::api()->put(array_intersect_key($back, array_flip(['enabled', 'applies_to', 'policy'])))['data']['policy'], 'a GET body goes back whole');
        self::assertFalse(self::api(self::OTHER)->get()['data']['saved'], 'another account is untouched');
    }

    public function testTheKillSwitchWorksBeforeAnyLimitsAreSavedAndStaysUntilReset(): void
    {
        self::assertFalse(self::api()->kill([], false)['data']['saved'], 'a reset of what was never on saves nothing');
        self::assertArrayHasKey('why', self::refused(fn () => self::api()->kill(['why' => 'x'], true)));

        $on = self::api()->kill([], true)['data'];
        self::assertSame([true, true, Policy::starting('USD')], [$on['killed'], $on['saved'], $on['policy']], 'the starting limits are saved with it');
        self::assertSame([true, []], [$on['pauses']['listed'], $on['pauses']['items']], 'no agent changed anything');
        self::assertSame(['tripped' => true, 'code' => 'kill_manual', 'text' => 'The kill switch is on.'], $on['status']['kill_switch']);
        $gate = self::gate(self::AI_KEY);
        $e = self::guardRefusal(fn () => $gate->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true));
        self::assertSame(ErrorCode::GUARD_DENIED, $e->errorCode());
        self::assertSame('kill_manual', $e->getDetails()['reasons'][0]['code']);
        self::assertIsInt(
            self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_1/pause', 'ad-connections', AgentGuardGate::DIRECT, true),
            'pausing runs while the kill switch is on'
        );

        $off = self::api()->kill([], false)['data'];
        self::assertFalse($off['killed']);
        self::assertNull($off['killed_by']);
    }

    public function testLimitsThatDoNotReadRefuseEveryKeyAndAPersonStartsOver(): void
    {
        self::api()->put(self::settings(['mode' => 'enforce']));
        self::q("UPDATE 202_agent_guard SET policy = '{\"mode\": 7}' WHERE user_id = " . self::USER);
        foreach ([self::AI_KEY, self::PLAIN_KEY] as $key) {
            try {
                self::gate($key)->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true);
                self::fail('a key wrote under limits that do not read');
            } catch (UnreadableGuardException $e) {
                self::assertStringContainsString('start over', $e->getMessage());
            }
        }

        try {
            self::api()->kill([], true);
            self::fail('the limits read');
        } catch (UnreadableGuardException) {
        }
        self::assertSame('1', (string) self::$db->query('SELECT killed FROM 202_agent_guard WHERE user_id = ' . self::USER)->fetch_row()[0], 'the kill switch is written though the policy does not read');
        $store = new \Prosper202\AgentGuard\GuardStore(new \Prosper202\Database\Connection(self::$db));
        self::assertTrue($store->setKilled(self::USER, true, 'test', 1), 'switching it answers that the limits are there, read or not');

        $fresh = self::api()->startOver()['data'];
        self::assertSame(['api_keys', 'dry_run', true, true], [$fresh['applies_to'], $fresh['policy']['mode'], $fresh['enabled'], $fresh['killed']], 'every key held, in a dry run, the kill switch kept');
        self::assertSame(Policy::startingOver('USD'), $fresh['policy']);
        self::assertSame(ErrorCode::GUARD_DRY_RUN, self::guardRefusal(fn () => self::gate(self::PLAIN_KEY)->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true))->errorCode(), 'a plain key is held now');
    }

    public function testAMissingTableIsNoLimitsOnlyBeforeTheUpgradeThatMakesIt(): void
    {
        self::api()->put(self::settings(['mode' => 'enforce']));
        $versions = array_column(self::$db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC), 'version');
        $store = static function (?string $version): void {
            self::q('DELETE FROM 202_version');
            if ($version !== null) {
                self::q('INSERT INTO 202_version (version) VALUES (' . self::str($version) . ')');
            }
        };
        self::q('RENAME TABLE 202_agent_guard TO 202_agent_guard_away');
        try {
            $store('1.9.79');
            self::assertFalse(self::gate(self::AI_KEY)->holds(self::USER), 'before 1.9.80 no limits can have been saved');
            foreach (['1.9.80', '1.9.90', 'not a version', null] as $stored) {
                $store($stored);
                $refused = null;
                try {
                    self::gate(self::AI_KEY)->holds(self::USER);
                } catch (\Prosper202\Database\Exceptions\QueryException $e) {
                    $refused = $e->getMessage();
                }
                self::assertNotNull($refused, 'a missing table read as no limits at ' . ($stored ?? 'no version'));
                self::assertStringContainsString('202_agent_guard', $refused, $stored ?? 'no version');
            }
        } finally {
            self::q('RENAME TABLE 202_agent_guard_away TO 202_agent_guard');
            self::q('DELETE FROM 202_version');
            foreach ($versions as $version) {
                self::q('INSERT INTO 202_version (version) VALUES (' . self::str((string) $version) . ')');
            }
        }
    }

    public function testWhoIsHeld(): void
    {
        self::api()->put(self::settings(['mode' => 'enforce']));
        self::assertTrue(self::gate(self::AI_KEY)->holds(self::USER));
        self::assertFalse(self::gate(self::PLAIN_KEY)->holds(self::USER), 'only AI connections, as applies_to says');
        self::assertFalse(self::gate('', true)->holds(self::USER), 'a person signed in is never held');
        self::assertTrue(self::gate('cccccccccccccccccccccccccccccccc61910003')->holds(self::USER), 'a key whose kind cannot be read counts as an AI connection\'s');
        self::assertNull(self::gate(self::PLAIN_KEY)->check(self::USER, 'DELETE', '/campaigns/3', 'campaigns', AgentGuardGate::DIRECT, true));
        self::assertSame('AI: Claude', self::gate(self::AI_KEY)->callerLabel());

        self::api()->put(self::settings(['mode' => 'enforce'], true, 'api_keys'));
        self::assertTrue(self::gate(self::PLAIN_KEY)->holds(self::USER));
        self::api()->put(self::settings(['mode' => 'enforce'], false, 'api_keys'));
        self::assertFalse(self::gate(self::AI_KEY)->holds(self::USER), 'switched off, the limits hold nobody');
        self::assertSame([], self::log(), 'nothing was logged for callers not held');
    }

    public function testADryRunRefusesAndLogsWhatItWouldDecide(): void
    {
        self::api()->put(self::settings(['mode' => 'dry_run']));
        $e = self::guardRefusal(fn () => self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true));
        self::assertSame(ErrorCode::GUARD_DRY_RUN, $e->errorCode());
        self::assertSame(403, $e->getHttpStatus());
        self::assertSame(['allow', 'setup_change', 'dry_run'], [$e->getDetails()['decision'], $e->getDetails()['tool'], $e->getDetails()['mode']]);
        self::assertStringContainsString('would allow it', $e->getMessage());
        $entry = self::log()[0];
        self::assertSame([$e->getDetails()['log_id'], 'AI: Claude', 'direct', 'allow', false], [$entry['id'], $entry['agent'], $entry['source'], $entry['decision'], $entry['executed']]);
    }

    /** @return array<string, array<string, mixed>> the starting tools, with deletes waiting for a person */
    private static function deletesWait(): array
    {
        return [Policy::DELETE_TOOL => ['kind' => 'delete', 'action' => 'ask']] + Policy::starting('USD')['tools'];
    }

    public function testEnforceRunsWhatItAllowsAndAsksOrRefusesTheRest(): void
    {
        self::api()->put(self::settings(['mode' => 'enforce', 'tools' => self::deletesWait()]));
        $gate = self::gate(self::AI_KEY);
        $logId = $gate->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true);
        self::assertIsInt($logId);

        $ask = self::guardRefusal(fn () => $gate->check(self::USER, 'DELETE', '/ppc-networks/5', 'ppc-networks', AgentGuardGate::DIRECT, true));
        self::assertSame(ErrorCode::GUARD_ASK, $ask->errorCode());
        self::assertStringContainsString('staged=1', $ask->getMessage());
        $unstageable = self::guardRefusal(fn () => $gate->check(self::USER, 'DELETE', '/ppc-networks/5', 'ppc-networks', AgentGuardGate::DIRECT, false));
        self::assertStringContainsString('cannot be proposed', $unstageable->getMessage());
        self::assertNull($gate->check(self::USER, 'DELETE', '/ppc-networks/5', 'ppc-networks', AgentGuardGate::STAGED, true), 'an ask may be proposed');
        $apply = self::guardRefusal(fn () => $gate->check(self::USER, 'DELETE', '/ppc-networks/5', 'ppc-networks', AgentGuardGate::APPLY, true));
        self::assertStringContainsString('a person applies', $apply->getMessage());

        self::api()->put(self::settings(['mode' => 'enforce', 'tools' => Policy::starting('USD')['tools'] + ['ppc-networks.delete' => ['kind' => 'delete', 'action' => 'deny']]]));
        $deny = self::guardRefusal(fn () => self::gate(self::AI_KEY)->check(self::USER, 'DELETE', '/ppc-networks/5', 'ppc-networks', AgentGuardGate::STAGED, true));
        self::assertSame(ErrorCode::GUARD_DENIED, $deny->errorCode(), 'a proposal the policy refuses is not recorded');

        $held = $this->expectHttp(fn () => self::gate(self::AI_KEY)->check(self::USER, 'PUT', '/agent-guard', 'agent-guard', AgentGuardGate::DIRECT, false));
        self::assertSame([403, ErrorCode::FORBIDDEN], [$held->getHttpStatus(), $held->errorCode()]);

        $staged = array_column(array_values(array_filter(self::log(), static fn (array $e): bool => $e['source'] === 'staged')), 'note');
        self::assertSame(['refused, not proposed', 'proposed for a person to apply'], $staged);
        self::assertCount(6, self::log(), 'every decision was logged, the held change of the limits excepted');
    }

    public function testAWriteThatDidNotRunStopsCountingUnlessItMayHaveLanded(): void
    {
        self::api()->put(self::settings(['mode' => 'enforce']));
        $gate = self::gate(self::AI_KEY);
        $failed = $gate->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_1/pause', 'ad-connections', AgentGuardGate::DIRECT, true);
        $gate->notRun(self::USER, (int) $failed, (new ValidationException('a.example earned more', ['x' => 'y']))->recordedAs('bad'));
        $landed = $gate->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_2/pause', 'ad-connections', AgentGuardGate::DIRECT, true);
        $gate->notRun(self::USER, (int) $landed, new WriteCommittedException('a campaign', new \RuntimeException('after the write')));

        $byId = array_column(self::log(), null, 'id');
        self::assertFalse($byId[$failed]['executed']);
        self::assertSame('did not run: bad', $byId[$failed]['note'], 'as the account\'s roles may read it');
        self::assertTrue($byId[$landed]['executed'], 'a write that may have landed still counts');
        self::assertSame(1, self::api()->get()['data']['status']['changes_24h']);
    }

    public function testWhatCannotBeReadTurnsAnAllowIntoAnAsk(): void
    {
        // Turning a campaign on is checked against the caps; its budget could
        // not be read and no connection syncs spend.
        $starting = Policy::starting('USD');
        self::api()->put(self::settings(['mode' => 'enforce', 'caps' => ['daily_spend' => 500, 'monthly_spend' => 0, 'campaign_daily_budget' => 0],
            'approval' => self::RULES_DECIDE]));
        $e = self::guardRefusal(fn () => self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_1/activate', 'ad-connections', AgentGuardGate::DIRECT, true));
        self::assertSame(ErrorCode::GUARD_ASK, $e->errorCode());
        $codes = array_column($e->getDetails()['reasons'], 'code');
        self::assertSame(['state_unknown', 'state_unknown'], $codes);
        self::assertSame($starting['tools']['ad_campaign_activate'], self::api()->get()['data']['policy']['tools']['ad_campaign_activate']);

        // Pausing rests on nothing it cannot read.
        self::assertIsInt(self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_1/pause', 'ad-connections', AgentGuardGate::DIRECT, true));
    }

    /** The hour under way at NOW_MS. */
    private static function hourNow(): int
    {
        $now = intdiv(self::NOW_MS, 1000);

        return $now - $now % 3600;
    }

    /** $perHour of spend in each of the twelve hours before the one under way, and in that one. */
    private static function spendHours(float $perHour): void
    {
        $hour = self::hourNow();
        for ($i = 0; $i <= 12; $i++) {
            self::q('INSERT INTO 202_spend_ledger (user_id, platform, account_ref, campaign_ref, ad_ref, hour_start, spend, currency, created_at, updated_at)'
                . ' VALUES (' . self::USER . ", 'chatgpt_ads', 'acct', 'cmp', 'ad$i', " . ($hour - $i * 3600) . ", $perHour, 'USD', $hour, $hour)");
        }
    }

    /** A counted sale on click 619100 + $n, of a click made $clickAgo seconds before NOW_MS, $lag seconds before the sale. */
    private static function sale(int $n, int $clickAgo, int $lag, string $currency = 'USD', float $payout = 0.0): void
    {
        $click = intdiv(self::NOW_MS, 1000) - $clickAgo;
        self::q('INSERT INTO 202_conversion_logs SET click_id = ' . (619100 + $n) . ', user_id = ' . self::USER . ', campaign_id = 0, click_payout = ' . $payout . ','
            . ' click_time = ' . $click . ', conv_time = ' . ($click + $lag) . ", time_difference = '', ip = '', pixel_type = 0, user_agent = '',"
            . " deleted = 0, source = 'pixel', payable = 1, dedupe_key = 'guard-$n', currency = " . self::str($currency));
    }

    /**
     * Forty sales worth 30 on clicks 31 to 92 days old, each 10 minutes to
     * 3 hours 10 minutes after its click: the delay the kill switch reads
     * (half of a sale's chance is in two hours after the click), and the
     * value a sale brings.
     */
    private static function salesHistory(): void
    {
        for ($i = 0; $i < 40; $i++) {
            self::sale(500 + $i, 31 * 86400 + $i * 37 * 3600, 600 + ($i % 4) * 3600, 'USD', 30.0);
        }
    }

    /** Removes the sales on the kill switch's hours, and keeps the history. */
    private static function deleteRecentSales(): void
    {
        self::q('DELETE FROM 202_conversion_logs WHERE user_id = ' . self::USER . ' AND click_id < 619600');
    }

    public function testTheFiguresTripTheKillSwitchInEnforceModeOnly(): void
    {
        self::spendHours(100);
        // Six hours of 100 at a cost per sale of 40 would bring about 15 sales; none came.
        $kill = ['target_cpa' => 20, 'cpa_multiple' => 2, 'hours' => 6, 'min_spend' => 0, 'roas_floor' => 0];
        self::api()->put(self::settings(['mode' => 'dry_run', 'kill_switch' => $kill]));
        $status = self::api()->get()['data']['status'];
        self::assertFalse($status['kill_switch']['tripped'], 'without a measured delay from click to sale, missing sales may still be coming');
        self::assertStringContainsString('0 of the 20 sales it needs', ((array) $status['unknown'])['sales_delay'] ?? '');

        self::salesHistory();
        $status = self::api()->get()['data']['status'];
        self::assertSame('kill_cpa', $status['kill_switch']['code']);
        self::assertStringContainsString('at that cost per sale so few comes by chance less than once in 2,400 checks', $status['kill_switch']['text']);
        self::guardRefusal(fn () => self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true));
        self::assertFalse(self::api()->get()['data']['killed'], 'a dry run turns nothing on');

        self::api()->put(self::settings(['mode' => 'enforce', 'kill_switch' => $kill]));
        $e = self::guardRefusal(fn () => self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true));
        self::assertSame('kill_cpa', $e->getDetails()['reasons'][0]['code']);
        $data = self::api()->get()['data'];
        self::assertTrue($data['killed'], 'enforced, the switch stays on until a person resets it');
        self::assertSame([true, []], [$data['pauses']['listed'], $data['pauses']['items']], 'the write that tripped it made the list, of nothing here');
        self::assertSame('guard: kill_cpa', $data['killed_by']);
        self::assertEqualsWithDelta(1300.0, $data['status']['spend_month'], 1e-9);
    }

    public function testTheKillSwitchJudgesSalesByTheHourOfTheirClickAndLeavesOutHoursTooYoung(): void
    {
        self::salesHistory();
        self::spendHours(100);
        self::api()->put(self::settings(['kill_switch' => ['target_cpa' => 40, 'cpa_multiple' => 1, 'hours' => 6, 'min_spend' => 0, 'roas_floor' => 0]]));
        // About 15 sales expected at 40 each; 10 within chance of that, 2 not.
        // Eight of them came four hours after the click, after the hours judged end: they are those hours' sales still.
        for ($i = 0; $i < 10; $i++) {
            self::sale($i, 5 * 3600, $i < 8 ? 4 * 3600 : 1800);
        }
        self::assertFalse(self::api()->get()['data']['status']['kill_switch']['tripped'], 'ten sales where about fifteen were expected is chance');
        self::q('UPDATE 202_conversion_logs SET click_time = click_time - 86400 WHERE user_id = ' . self::USER . ' AND click_id >= 619102 AND click_id < 619110');
        self::assertSame('kill_cpa', self::api()->get()['data']['status']['kill_switch']['code'] ?? null, 'a sale of a click made before the hours watched is not theirs');
        self::q('UPDATE 202_conversion_logs SET click_time = ' . (self::hourNow() - 1800) . ', conv_time = ' . (self::hourNow() - 1200) . ' WHERE user_id = ' . self::USER . ' AND click_id >= 619102 AND click_id < 619110');
        self::assertSame('kill_cpa', self::api()->get()['data']['status']['kill_switch']['code'] ?? null, 'nor of a click too young to judge');
        $text = self::api()->get()['data']['status']['kill_switch']['text'];
        self::assertStringContainsString('2 sales where', $text);
        self::assertStringContainsString('on 600 of spend over 6 hours of clicks old enough to judge', $text, 'the hours too young are left out, spend and all');
    }

    public function testACheckDecidesOnTheAmountsGivenAndLogsARunOnlyWhenAllowed(): void
    {
        $budgetTool = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount_micros', 'scale' => 1000000];
        // No connection syncs spend here; with the spike check on, an allow would rest on that and ask.
        $policy = ['mode' => 'enforce', 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
            'approval' => self::RULES_DECIDE, 'tools' => Policy::starting('USD')['tools'] + ['google_ads.set_budget' => $budgetTool]];
        self::api()->put(self::settings($policy));

        $call = ['tool' => 'google_ads.set_budget', 'args' => ['campaign_id' => '123', 'amount_micros' => 55000000], 'budgets' => ['123' => 50], 'will_run' => true];
        $allowed = self::api()->check($call)['data'];
        self::assertSame(['allow', true, true], [$allowed['decision'], $allowed['may_run'], $allowed['logged_as_run']]);
        self::assertEqualsWithDelta(10.0, $allowed['change_pct'], 1e-9);
        $tooBig = self::api()->check(['args' => ['campaign_id' => '124', 'amount_micros' => 65000000], 'budgets' => ['124' => 50]] + $call)['data'];
        self::assertSame(['ask', false, false], [$tooBig['decision'], $tooBig['may_run'], $tooBig['logged_as_run']], 'a step over the limit waits for a person');
        self::assertSame('step_too_big', $tooBig['reasons'][0]['code']);
        $cooldown = self::api()->check($call)['data'];
        self::assertSame('cooldown', $cooldown['reasons'][0]['code'], 'the run that was logged counts');
        self::assertSame('ask', self::api()->check(['budgets' => []] + $call)['data']['decision'], 'a budget not given is not known');

        self::assertArrayHasKey('tool', self::refused(fn () => self::api()->check(['tool' => 'a b'])));
        self::assertArrayHasKey('args', self::refused(fn () => self::api()->check(['tool' => 'x', 'args' => [1, 2]])));
        self::assertArrayHasKey('budgets.123', self::refused(fn () => self::api()->check(['tool' => 'x', 'budgets' => ['123' => '50']])));
        self::assertArrayHasKey('bids.9', self::refused(fn () => self::api()->check(['tool' => 'x', 'bids' => ['9' => 'abc']])));
        self::assertArrayHasKey('budgets.123', self::refused(fn () => self::api()->check(['tool' => 'x', 'budgets' => ['123' => -1]])));
        self::assertArrayHasKey('will_run', self::refused(fn () => self::api()->check(['tool' => 'x', 'will_run' => 'perhaps'])));
        self::assertArrayHasKey('bdugets', self::refused(fn () => self::api()->check(['tool' => 'x', 'bdugets' => []])));

        self::api()->put(self::settings($policy, false));
        $off = self::api()->check($call)['data'];
        self::assertSame([true, false], [$off['may_run'], $off['enabled']], 'switched off, the limits hold nobody, and say so');
    }

    public function testTheLogPagesNewestFirstAndShowsAnEntryThatDoesNotRead(): void
    {
        self::api()->put(self::settings(['mode' => 'dry_run']));
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = self::guardRefusal(fn () => self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true))->getDetails()['log_id'];
        }
        $first = self::api()->log(['limit' => '2']);
        self::assertSame([$ids[4], $ids[3]], array_column($first['data'], 'id'));
        self::assertSame(['has_more' => true, 'before' => $ids[3]], $first['meta']);
        $last = self::api()->log(['limit' => '2', 'before' => (string) $ids[1]]);
        self::assertSame([$ids[0]], array_column($last['data'], 'id'));
        self::assertFalse($last['meta']['has_more']);
        self::assertSame([], self::api(self::OTHER)->log([])['data'], 'another account\'s log is its own');

        self::q("UPDATE 202_agent_guard_log SET reasons = '{not json' WHERE log_id = " . $ids[2]);
        $byId = array_column(self::api()->log([])['data'], null, 'id');
        self::assertCount(5, $byId, 'one entry that does not read hides none of the rest');
        self::assertSame('entry_unreadable', $byId[$ids[2]]['reasons'][0]['code']);

        self::assertArrayHasKey('limit', self::refused(fn () => self::api()->log(['limit' => '0'])));
        self::assertArrayHasKey('limit', self::refused(fn () => self::api()->log(['limit' => '5x'])));
        self::assertArrayHasKey('before', self::refused(fn () => self::api()->log(['before' => '0'])));
        self::assertArrayHasKey('page', self::refused(fn () => self::api()->log(['page' => '2'])));
    }

    public function testAHeldWriteHoldsTheAccountUntilItHasRun(): void
    {
        self::api()->put(self::settings(['mode' => 'enforce', 'tools' => self::deletesWait()]));
        $other = self::otherConnection();
        try {
            $gate = self::gate(self::AI_KEY);
            self::assertIsInt($gate->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true));
            self::assertSame('0', self::takeLock($other), 'a write let through holds the account while it runs');
            $gate->release(self::USER);
            self::assertSame('1', self::takeLock($other), 'and lets it go once it has run');

            // Another request holds the account: this one is not checked, not logged and not run.
            $logged = count(self::log());
            $busy = $this->expectHttp(fn () => self::gate(self::AI_KEY, false, null, 0)->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true));
            self::assertSame([409, ErrorCode::CONFLICT], [$busy->getHttpStatus(), $busy->errorCode()]);
            self::assertStringContainsString('still running for this account', $busy->getMessage());
            self::assertSame(['reason' => 'agent_limits_busy'], $busy->getDetails());
            $api = new AgentGuardController(self::$db, self::USER, self::gate('', true, null, 0), 'signed in as user ' . self::USER, static fn (): int => self::NOW_MS);
            $busyCheck = $this->expectHttp(fn () => $api->check(['tool' => 'ad_campaign_pause', 'args' => ['object_id' => 'cmp_1'], 'will_run' => true]));
            self::assertSame(409, $busyCheck->getHttpStatus(), 'a check that reserves a change waits its turn too');
            $quietCheck = $this->expectHttp(fn () => $api->check(['tool' => 'ad_campaign_pause', 'args' => ['object_id' => 'cmp_1']]));
            self::assertSame(409, $quietCheck->getHttpStatus(), 'so does one that reserves nothing: its answer reads the same counts');
            self::assertSame($logged, count(self::log()));
            $other->query('DO RELEASE_ALL_LOCKS()');
            self::assertSame('pause', $api->check(['tool' => 'ad_campaign_pause', 'args' => ['object_id' => 'cmp_1']])['data']['kind'], 'and is answered once the account is free');

            // A write the limits refuse lets the account go at once.
            self::guardRefusal(fn () => self::gate(self::AI_KEY)->check(self::USER, 'DELETE', '/ppc-networks/5', 'ppc-networks', AgentGuardGate::DIRECT, true));
            self::assertSame('1', self::takeLock($other));
        } finally {
            $other->close();
        }
    }

    public function testTheLogKeepsOnlyTheFieldsThePolicyAudits(): void
    {
        self::api()->put(self::settings(['mode' => 'enforce', 'audit' => ['ts', 'tool', 'decision', 'executed']]));
        $logId = self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_1/pause', 'ad-connections', AgentGuardGate::DIRECT, true);
        $entry = self::log()[0];
        self::assertSame(['id', 'ts', 'source', 'method', 'path', 'tool', 'decision', 'executed', 'note'], array_keys($entry));
        self::assertSame([$logId, 'ad_campaign_pause', 'allow', true], [$entry['id'], $entry['tool'], $entry['decision'], $entry['executed']]);
        $row = self::$db->query('SELECT agent, args, reasons, campaign FROM 202_agent_guard_log WHERE log_id = ' . (int) $logId)->fetch_assoc();
        self::assertSame(['', '{}', '[]'], [$row['agent'], $row['args'], $row['reasons']], 'what the policy does not audit is not kept');
        self::assertSame('cmp_1', $row['campaign'], 'the campaign is kept for the cooldown, and shown only when audited');
    }

    /** As the limits start, a person says yes to every raise of a bid, inside the step or not; a lower bid runs. */
    public function testEveryRaiseOfAnAdGroupsBidAsksAtFirst(): void
    {
        self::api()->put(self::settings(['mode' => 'enforce', 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24]]));
        $gate = self::gate(self::AI_KEY, targetBid: static fn (): int => 30_000_000);
        $set = static function (string $target) use (&$gate): ?int { return $gate->check(
            self::USER, 'POST', '/ad-connections/4/ad-groups/adgrp_7/target', 'ad-connections', AgentGuardGate::DIRECT, true, ['target' => $target]
        ); };
        $asked = self::guardRefusal(static fn () => $set('31'))->getDetails();
        self::assertSame(['ask', ['any_increase']], [$asked['decision'], array_column($asked['reasons'], 'code')]);
        self::assertIsInt($set('29'));
        $gate->release(self::USER);

        // Pausing waits for the lock a write holds, so with the kill switch on none is held over a read at OpenAI.
        self::api()->kill([], true);
        $gate = self::gate(self::AI_KEY, targetBid: static fn () => self::fail('read the bid of a change the kill switch refuses'));
        $refused = self::guardRefusal(static fn () => $set('28'))->getDetails();
        self::assertContains('kill_manual', array_column($refused['reasons'], 'code'));
    }

    public function testAdGroupTargetChecksTheBidStepUnderAnExistingPolicy(): void
    {
        $oldTools = Policy::starting('USD')['tools'];
        unset($oldTools[Policy::AD_GROUP_TARGET_TOOL]);
        self::api()->put(self::settings([
            'mode' => 'enforce', 'default_action' => 'allow', 'tools' => $oldTools,
            'approval' => self::RULES_DECIDE,
            'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
        ]));
        $lane = '/ad-connections/4/ad-groups/adgrp_7/target';
        $gate = self::gate(self::AI_KEY, targetBid: static function (int $account, string $currency, array $args): int {
            self::assertSame([self::USER, 'USD', 4, 'adgrp_7'], [$account, $currency, $args['connection_id'], $args['object_id']]);
            return 30_000_000;
        });
        $blocked = self::guardRefusal(fn () => $gate->check(
            self::USER, 'POST', $lane, 'ad-connections', AgentGuardGate::DIRECT, true, ['target' => '42.50']
        ));
        self::assertSame(['ask', 'step_too_big'], [$blocked->getDetails()['decision'], $blocked->getDetails()['reasons'][0]['code']]);
        self::assertNull($gate->checkedTargetBid(self::USER, 4, 'adgrp_7'));

        $allowed = $gate->check(self::USER, 'POST', $lane, 'ad-connections', AgentGuardGate::DIRECT, true, ['target' => '31']);
        try {
            self::assertIsInt($allowed);
            self::assertSame(30_000_000, $gate->checkedTargetBid(self::USER, 4, 'adgrp_7'));
            self::assertNull($gate->checkedTargetBid(self::USER, 5, 'adgrp_7'));
        } finally {
            $gate->release(self::USER);
        }

        $unread = self::gate(self::AI_KEY, targetBid: static fn (): ?int => null);
        $unknown = self::guardRefusal(fn () => $unread->check(
            self::USER, 'POST', $lane, 'ad-connections', AgentGuardGate::DIRECT, true, ['target' => '31', 'switch_strategy' => true]
        ));
        self::assertSame(['ask', 'unknown_current'], [$unknown->getDetails()['decision'], $unknown->getDetails()['reasons'][0]['code']]);
    }

    public function testTargetAdvisoryChecksAndProposalsDoNotReadTheProviderBid(): void
    {
        $settings = self::settings(['mode' => 'enforce']);
        self::api()->put($settings);
        $gate = self::gate(self::AI_KEY, targetBid: static fn () => self::fail('an advisory check read the provider bid'));
        $body = ['target' => '31'];
        $path = '/ad-connections/4/ad-groups/adgrp_7/target';
        $policy = Policy::normalized($settings['policy'], 'USD');
        $call = \Prosper202\AgentGuard\RouteTool::of('POST', $path, 'ad-connections', $policy, $body);
        $decision = $gate->decide(self::USER, ['policy' => $policy, 'killed' => false, 'enabled' => true], $call, self::NOW_MS);
        self::assertSame(['ask', 'unknown_current'], [$decision['decision'], $decision['reasons'][0]['code']]);
        self::assertNull($gate->check(self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::STAGED, true, $body));
    }

    public static function unlistedAdGroupWrites(): iterable
    {
        $target = '/ad-connections/4/ad-groups/adgrp_7/target';
        $create = '/ad-connections/4/campaigns/cmpn_7/ad-groups';
        foreach (['deny' => 'deny', 'ask' => 'ask', 'allow' => 'allow'] as $default => $expected) {
            yield "$default: a bid change" => [$default, $target, ['target' => '33'], $expected];
            yield "$default: an active ad group" => [$default, $create, ['like_ad_group' => 'adgrp_7', 'status' => 'active'], $expected];
            yield "$default: an active ad group at its own target" => [$default, $create, ['like_ad_group' => 'adgrp_7', 'status' => 'active', 'target' => '33'], $expected];
        }
        yield 'allow: a bid change over the step' => ['allow', $target, ['target' => '60'], 'ask', 'step_too_big'];
        yield 'allow: an active ad group over the step' => ['allow', $create, ['like_ad_group' => 'adgrp_7', 'status' => 'active', 'target' => '60'], 'ask', 'step_too_big'];
    }

    /**
     * A write the policy does not list gets default_action, or a stricter answer, sent directly, proposed or applied,
     * and the check answers what the write gets.
     *
     * @dataProvider unlistedAdGroupWrites
     * @param array<string, string> $body
     */
    public function testAnUnlistedAdGroupWriteIsNeverLooserThanTheDefault(string $default, string $path, array $body, string $expected, string $code = 'unknown_tool'): void
    {
        self::api()->put(self::settings([
            'mode' => 'enforce', 'default_action' => $default, 'approval' => self::RULES_DECIDE,
            'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
            'tools' => ['ad_group_pause' => ['kind' => 'pause', 'action' => 'check', 'campaign_arg' => 'object_id']],
        ]));
        $gate = self::gate(self::AI_KEY, targetBid: static fn (): int => 30_000_000);
        $preview = isset($body['status'])
            ? ['create' => ['status' => 'active', 'bidding_config' => self::cpa(isset($body['target']) ? (int) $body['target'] * 1_000_000 : 30_000_000)]]
            : null;
        $call = \Prosper202\AgentGuard\RouteTool::of('POST', $path, 'ad-connections', ['tools' => []], $body);
        $check = self::api()->check(['tool' => $call['tool'], 'args' => $call['args'], 'bids' => ['adgrp_7' => 30]])['data'];
        self::assertSame([$expected, $expected === 'allow'], [$check['decision'], $check['may_run']]);

        foreach ([AgentGuardGate::DIRECT => null, AgentGuardGate::APPLY => $preview] as $source => $saved) {
            $write = static fn (): ?int => $gate->check(self::USER, 'POST', $path, 'ad-connections', $source, true, $body, $saved);
            if ($expected === 'allow') {
                try {
                    self::assertIsInt($write(), $source);
                } finally {
                    $gate->release(self::USER);
                }
                self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
                continue;
            }
            $refusal = self::guardRefusal($write);
            self::assertSame($expected === 'deny' ? ErrorCode::GUARD_DENIED : ErrorCode::GUARD_ASK, $refusal->errorCode(), $source);
            self::assertSame([$expected, $code], [$refusal->getDetails()['decision'], $refusal->getDetails()['reasons'][0]['code']], $source);
            self::assertSame($check['reasons'], $refusal->getDetails()['reasons'], $source);
        }

        $propose = static fn (): ?int => $gate->check(self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::STAGED, true, $body, $preview);
        if ($expected === 'deny') {
            self::assertSame(['deny', 'unknown_tool'], [self::guardRefusal($propose)->getDetails()['decision'], self::log()[0]['reasons'][0]['code']]);
        } else {
            self::assertNull($propose(), 'proposed for a person to apply');
        }
    }

    public function testANewAdGroupsTargetIsJudgedAndLoggedAsRaisingTheBidItCopies(): void
    {
        $settings = ['mode' => 'enforce', 'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24]];
        self::api()->put(self::settings($settings));
        $raise = '/ad-connections/4/ad-groups/adgrp_7/target';
        $create = '/ad-connections/4/campaigns/cmpn_7/ad-groups';
        $gate = self::gate(self::AI_KEY, targetBid: static function (int $account, string $currency, array $args): int {
            self::assertSame([self::USER, 'USD', 4, 'adgrp_7'], [$account, $currency, $args['connection_id'], $args['object_id']]);
            return 30_000_000;
        });
        $send = static fn (string $path, array $body, string $source = AgentGuardGate::DIRECT, ?array $preview = null): ?int
            => $gate->check(self::USER, 'POST', $path, 'ad-connections', $source, true, $body, $preview);
        $raised = self::guardRefusal(fn () => $send($raise, ['target' => '60']))->getDetails();
        self::assertSame(['ask', ['step_too_big']], [$raised['decision'], array_column($raised['reasons'], 'code')]);

        foreach (['active', 'paused'] as $status) {
            $body = ['like_ad_group' => 'adgrp_7', 'status' => $status, 'target' => '60'];
            $preview = ['create' => ['status' => $status, 'bidding_config' => self::cpa(60_000_000)]];
            foreach ([[AgentGuardGate::DIRECT, null], [AgentGuardGate::APPLY, $preview]] as [$source, $saved]) {
                $refusal = self::guardRefusal(fn () => $send($create, $body, $source, $saved))->getDetails();
                self::assertSame(['ask', $raised['reasons']], [$refusal['decision'], $refusal['reasons']], "$status $source");
                $entry = self::log()[0];
                self::assertEquals([30, 60, 100], [$entry['from'], $entry['to'], $entry['change_pct']], "$status $source");
                self::assertSame(['adgrp_7', 60_000_000, false], [$entry['args']['like_ad_group'], $entry['args']['target_micros'], $entry['executed']]);
            }
            $below = $send($create, ['target' => '33'] + $body);
            $gate->release(self::USER);
            self::assertIsInt($below, $status);
            $entry = self::log()[0];
            self::assertEquals([$below, 'allow', true, 30, 33, 10], [$entry['id'], $entry['decision'], $entry['executed'], $entry['from'], $entry['to'], $entry['change_pct']], $status);
            self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
        }
        self::assertSame('bad_value', self::guardRefusal(fn () => $send($create, ['like_ad_group' => 'adgrp_7', 'status' => 'active', 'target' => 60]))->getDetails()['reasons'][0]['code']);

        // The check answers the same from the bid it is given.
        foreach (['ad_group_activate' => ['level' => 'campaigns', 'object_id' => 'cmpn_7'], Policy::SETUP_TOOL => []] as $tool => $args) {
            $given = ['tool' => $tool, 'args' => $args + ['like_ad_group' => 'adgrp_7', 'target_micros' => 60_000_000]];
            $check = self::api()->check($given + ['bids' => ['adgrp_7' => 30]])['data'];
            self::assertSame(['ask', $raised['reasons']], [$check['decision'], $check['reasons']], $tool);
            self::assertEquals([30, 60, 100], [$check['from'], $check['to'], $check['change_pct']], $tool);
            self::assertSame('unknown_current', self::api()->check($given)['data']['reasons'][0]['code'], $tool);
        }

        // A rule for bid changes holds a new ad group's own target, and not a copied bid.
        $tools = Policy::starting('USD')['tools'];
        $tools[Policy::AD_GROUP_TARGET_TOOL] = ['action' => 'deny'] + $tools[Policy::AD_GROUP_TARGET_TOOL];
        self::api()->put(self::settings($settings + ['tools' => $tools]));
        $denied = self::guardRefusal(fn () => $send($create, ['like_ad_group' => 'adgrp_7', 'status' => 'active', 'target' => '30']))->getDetails();
        self::assertSame(['deny', 'tool_denied'], [$denied['decision'], $denied['reasons'][0]['code']]);
        $unread = self::gate(self::AI_KEY, targetBid: static fn () => self::fail('a copied bid needs no read'));
        self::assertIsInt($unread->check(self::USER, 'POST', $create, 'ad-connections', AgentGuardGate::DIRECT, true, ['like_ad_group' => 'adgrp_7', 'status' => 'active']));
        $unread->release(self::USER);
    }

    /** However an ad group is copied, its bid goes up no faster than one ad group's own: one step in a cooldown. */
    public function testCopiesRaiseABidNoFasterThanOneAdGroupsOwnRaises(): void
    {
        self::agentsMayTurnOn(['steps' => ['max_changes_per_24h' => 100]]);
        $ads = self::adAccount();
        $first = $ads->copy('adgrp_201', '34.50');
        self::assertSame('adgrp_901', $first);
        $raises = static fn (string $id): array => [
            'copied higher' => $ads->copy($id, '39.67'), 'copied higher, live' => $ads->copy($id, '39.67', 'active'),
            'raised' => $ads->target($id, '39.67'), 'turned on' => $ads->activate($id), 'proposed and applied' => $ads->stage($id, '39.67')(),
        ];
        // One that goes live is judged from the ad group the copies started from.
        $held = ['copied higher' => 'ask cooldown', 'copied higher, live' => 'ask step_too_big', 'raised' => 'ask cooldown', 'turned on' => 'ask cooldown', 'proposed and applied' => 'ask step_too_big'];
        self::assertSame($held, $raises($first));

        // A plain copy is made now too, and so is a copy of it, a second and third copy of the first group, and one applied from a proposal.
        $plain = $ads->copy($first);
        $made = [$plain, $ads->copy($plain), $ads->copy('adgrp_201', '34.50'), $ads->copy('adgrp_201', '34.50'), $ads->stage('adgrp_201', '34.50', 'paused')()];
        foreach ($made as $id) {
            self::assertStringStartsWith('adgrp_', $id);
            self::assertSame($held, $raises($id), $id);
        }
        // The same ad group through another connection, and another key.
        $ads->connection = '9';
        self::assertSame($held, $raises($first));
        $ads->connection = '4';
        $ads->key = self::OTHER_AI_KEY;
        self::assertSame($held, $raises($first));
        $ads->key = self::AI_KEY;
        self::assertSame(34.5, $ads->highest());

        // The window ends: one more step, for each, and the next one waits again.
        $ads->nowMs += 24 * 3600000 - 1;
        self::assertSame($held, $raises($first));
        $ads->nowMs++;
        self::assertSame('ran', $ads->target($first, '39.67'));
        self::assertSame('ask cooldown', $ads->target($first, '45.62'));
        $second = $ads->copy($plain, '39.67');
        self::assertStringStartsWith('adgrp_', $second);
        self::assertSame('ask cooldown', $ads->copy($second, '45.62'));
        self::assertSame('ask cooldown', $ads->copy($ads->copy($first), '45.62'));
        self::assertSame(39.67, $ads->highest());

        // A live one is under its own id as well, not its campaign's alone.
        self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
        $live = $ads->copy('adgrp_201', '34.50', 'active');
        self::assertStringStartsWith('adgrp_', $live);
        self::assertSame(['ask cooldown', 'ask cooldown'], [$ads->target($live, '39.67'), $ads->copy($live, '39.67')]);
        $entry = self::log()[2];
        self::assertSame(['cmpn_7', "made ad group $live like adgrp_201", 'adgrp_201'], [$entry['campaign'], $entry['note'], $entry['args']['like_ad_group']]);
        $check = self::api()->check(['tool' => Policy::AD_GROUP_TARGET_TOOL, 'args' => ['object_id' => $live, 'target_micros' => 39_670_000], 'bids' => [$live => 34.5]])['data'];
        self::assertSame(['cooldown'], [...array_unique(array_column($check['reasons'], 'code'))], 'the check answers the same');
    }

    public function testEachNewAdGroupIsOneChange(): void
    {
        self::agentsMayTurnOn(['steps' => ['max_changes_per_24h' => 3, 'cooldown_hours' => 72], 'audit' => ['tool']]);
        $ads = self::adAccount();
        $made = $ads->copy('adgrp_201', null, 'active');
        self::assertSame(1, self::changesCounted($ads->nowMs), 'a live one counts once');
        $ads->copy('adgrp_201');
        self::assertSame('ran', $ads->target('adgrp_201', '31'), 'under the limit');
        self::assertSame(3, self::changesCounted($ads->nowMs));
        self::assertSame('deny too_many_changes', $ads->target('adgrp_201', '30.50'));
        self::assertStringStartsWith('deny too_many_changes', $ads->copy('adgrp_201', '31.50'));

        // A cooldown longer than the day the changes are counted over.
        $ads->nowMs += 71 * 3600000;
        self::assertSame(['ask cooldown', 0], [$ads->target($made, '31'), self::changesCounted($ads->nowMs)]);
        $ads->nowMs += 3600000;
        self::assertSame('ran', $ads->target($made, '31'));

        // For a call about it, its making is still one of the changes, not two.
        self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
        self::agentsMayTurnOn(['steps' => ['max_changes_per_24h' => 2, 'cooldown_hours' => 0]]);
        foreach (['paused', 'active'] as $status) {
            $ads = self::adAccount();
            self::assertSame('ran', $ads->target($ads->copy('adgrp_201', null, $status), '31'), $status);
            self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
        }
    }

    private static function changesCounted(int $nowMs): int
    {
        $changes = (new \Prosper202\AgentGuard\GuardStore(new \Prosper202\Database\Connection(self::$db)))->changesSince(self::USER, $nowMs, 86400000);

        return count(array_filter($changes, static fn (array $c): bool => $nowMs - $c['ts'] < 86400000));
    }

    /** OpenAI may have made an ad group whose id it never answered: until the cooldown is over, any other may be that one. */
    public function testAnAdGroupWhoseIdWasNotAnsweredHoldsWhatMayBeIt(): void
    {
        self::agentsMayTurnOn();
        $unconfirmed = new \Api\V3\Exception\UpstreamUnavailableException('not confirmed', null, ['reason' => 'unconfirmed']);
        foreach ([[$unconfirmed, true], [new \RuntimeException('cut off'), true], [new \Api\V3\Exception\WriteCommittedException('made'), true],
            [new \Api\V3\Exception\UpstreamUnavailableException('Nothing was sent', 60, ['reason' => 'unreachable']), false], [new \Api\V3\HttpException('refused', 422), false]] as [$why, $mayExist]) {
            self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
            $ads = self::adAccount();
            $ads->groups['adgrp_555'] = ['status' => 'paused', 'currency' => 'USD', 'bid' => self::cpa(34_500_000)];
            $ads->fails = $why;
            self::assertSame('failed', $ads->copy('adgrp_201', '34.50'));
            $ads->fails = null;
            self::assertSame([$mayExist, $mayExist ? 'made an ad group, id not known, like adgrp_201' : 'did not run: ' . $why->getMessage()], [self::log()[0]['executed'], self::log()[0]['note']]);
            $held = $mayExist ? 'ask state_unknown' : null;
            self::assertSame($held ?? 'adgrp_901', $ads->copy('adgrp_555', '39.67'), $why->getMessage());
            self::assertSame($held ?? 'ran', $ads->activate('adgrp_555'), $why->getMessage());
            // Lowering it is no raise, and the ad group it was copied from is not it: the same request can be sent again.
            self::assertSame('ran', $ads->target('adgrp_555', '34'));
            self::assertStringStartsWith('adgrp_', $ads->copy('adgrp_201', '34.50'));
            $ads->nowMs += 24 * 3600000;
            self::assertSame('ran', $ads->activate('adgrp_555'));
        }
    }

    public function testAnAppliedCopyIsJudgedFromTheBidItsSourceHasThen(): void
    {
        self::agentsMayTurnOn(['steps' => ['max_changes_per_24h' => 100, 'cooldown_hours' => 0]]);
        $audience = static fn (int $micros): array => ['custom_audience_bid_multipliers' => [['custom_audience_id' => 'aud_9', 'bid_multiplier_micros' => $micros]]];
        $auto = ['billing_event_type' => 'click'];
        $fixed = static fn (int $micros): array => ['billing_event_type' => 'click', 'strategy' => 'fixed_bid', 'max_bid_micros' => $micros];
        $cases = [
            'unchanged' => [self::cpa(30_000_000), self::cpa(30_000_000), null],
            'unchanged, its fields in another order' => [self::cpa(30_000_000) + $audience(1_500_000), array_reverse(self::cpa(30_000_000) + $audience(1_500_000), true), null],
            'raised' => [self::cpa(30_000_000), self::cpa(60_000_000), null],
            'lowered within the step' => [self::cpa(30_000_000), self::cpa(27_000_000), null],
            'lowered to 5' => [self::cpa(30_000_000), self::cpa(5_000_000), 'ask step_too_big'],
            'another audience multiplier' => [self::cpa(30_000_000) + $audience(1_500_000), self::cpa(30_000_000) + $audience(500_000), 'ask unknown_current'],
            'automatic, unchanged' => [$auto, $auto, null],
            'automatic, now a target' => [$auto, self::cpa(5_000_000), 'ask unknown_current'],
            'a target, now automatic' => [self::cpa(30_000_000), $auto, 'ask unknown_current'],
            'a fixed bid, unchanged' => [$fixed(10_000_000), $fixed(10_000_000), null],
            'a fixed bid, lowered' => [$fixed(10_000_000), $fixed(1_000_000), 'ask unknown_current'],
            'not readable' => [self::cpa(30_000_000), null, 'ask unknown_current'],
            'automatic, not readable' => [$auto, null, 'ask unknown_current'],
        ];
        foreach ($cases as $case => [$then, $now, $held]) {
            foreach (['active', 'paused'] as $status) {
                self::q('DELETE FROM 202_agent_guard_log WHERE user_id = ' . self::USER);
                $ads = self::adAccount();
                $ads->groups['adgrp_201']['bid'] = $then;
                $apply = $ads->stage('adgrp_201', null, $status);
                $now === null ? $ads->groups['adgrp_201'] = null : $ads->groups['adgrp_201']['bid'] = $now;
                self::assertSame($held ?? 'adgrp_901', $apply(), "$case, $status");
            }
        }
        $ads = self::adAccount();
        $apply = [$ads->stage('adgrp_201'), $ads->stage('adgrp_201', '33')];
        $ads->groups['adgrp_201']['bid'] = self::cpa(5_000_000);
        self::assertSame(['ask step_too_big', 'ask step_too_big'], [$apply[0](), $apply[1]()]);
        self::assertEquals([5, 33, 560], [self::log()[0]['from'], self::log()[0]['to'], self::log()[0]['change_pct']]);
        self::assertEquals([5, 30, 500], [self::log()[1]['from'], self::log()[1]['to'], self::log()[1]['change_pct']]);
        self::assertSame('adgrp_201', self::log()[1]['args']['bid_from']);

        // The rule for bid changes answers: always allowed, and never.
        foreach (['allow' => 'adgrp_901', 'deny' => 'deny tool_denied'] as $action => $answer) {
            $tools = Policy::starting('USD')['tools'];
            $tools[Policy::AD_GROUP_TARGET_TOOL] = ['action' => $action] + $tools[Policy::AD_GROUP_TARGET_TOOL];
            self::agentsMayTurnOn(['tools' => $tools, 'steps' => ['cooldown_hours' => 0]]);
            self::assertSame($answer, $apply[0](), $action);
        }
    }

    /** A copy a held key made and left paused keeps no bid that the ad group it started from has lost. */
    public function testACopyPutAsideIsTurnedOnAtNoMoreThanItsSourceNowAllows(): void
    {
        self::agentsMayTurnOn(['steps' => ['max_changes_per_24h' => 100, 'cooldown_hours' => 0]]);
        $ads = self::adAccount();
        $ads->groups['adgrp_555'] = ['status' => 'paused', 'currency' => 'USD', 'bid' => self::cpa(900_000_000)];
        $aside = $ads->copy('adgrp_201');
        $copyOfIt = $ads->copy($aside);
        $live = $ads->copy('adgrp_201', null, 'active');
        $ways = static fn (string $id): array => ['turned on' => $ads->activate($id), 'copied live' => $ads->copy($id, null, 'active'),
            'copied live, a step up' => $ads->copy($id, '33', 'active'), 'proposed live and applied' => $ads->stage($id)()];
        $ads->groups['adgrp_201']['bid'] = self::cpa(5_000_000);
        foreach ([$aside, $copyOfIt] as $id) {
            self::assertSame(['turned on' => 'ask step_too_big', 'copied live' => 'ask step_too_big', 'copied live, a step up' => 'ask step_too_big',
                'proposed live and applied' => 'ask step_too_big'], $ways($id), $id);
            $entry = array_values(array_filter(self::log(), static fn (array $e): bool => ($e['args']['level'] ?? null) === 'ad-groups'))[0];
            self::assertEquals(['adgrp_201', 5, 30, 500, false], [$entry['args']['bid_from'], $entry['from'], $entry['to'], $entry['change_pct'], $entry['executed']]);
        }
        self::assertStringStartsWith('adgrp_', $ads->copy($aside), 'another paused one is still put aside');
        $ads->groups['adgrp_201'] = null;
        self::assertSame(['ask unknown_current', 'ask unknown_current'], [$ads->activate($aside), $ads->activate($copyOfIt)], 'a source that cannot be read');

        // Its source allows it again; and a copy that is live has its own bid, as one no held key made does.
        $ads->groups['adgrp_201'] = ['status' => 'active', 'currency' => 'USD', 'bid' => self::cpa(28_000_000)];
        self::assertSame('ran', $ads->activate($aside));
        $ads->groups['adgrp_201']['bid'] = self::cpa(5_000_000);
        self::assertStringStartsWith('adgrp_', $ads->copy($live, null, 'active'));
        $ads->reads = [];
        self::assertSame('ran', $ads->activate('adgrp_555'));
        self::assertStringStartsWith('adgrp_', $ads->copy('adgrp_555', null, 'active'));
        self::assertSame([], $ads->reads, 'nothing is read for an ad group no held key made');
    }

    public function testANewAdGroupsBidIsNotCountedAsADailyBudget(): void
    {
        self::syncSpend();
        $tools = Policy::starting('USD')['tools'];
        $tools['ad_group_activate'] = ['kind' => 'create', 'action' => 'check', 'campaign_arg' => 'object_id'];
        self::api()->put(self::settings(['mode' => 'enforce', 'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24], 'tools' => $tools]));
        $gate = self::gate(self::AI_KEY, targetBid: static fn (): int => 30_000_000);
        $id = $gate->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmpn_7/ad-groups', 'ad-connections', AgentGuardGate::DIRECT, true,
            ['like_ad_group' => 'adgrp_7', 'status' => 'active', 'target' => '33']);
        $gate->release(self::USER);
        $entry = self::log()[0];
        self::assertSame([$id, 'create', true, null, 33_000_000], [$entry['id'], $entry['kind'], $entry['executed'], $entry['to'], $entry['args']['target_micros']]);
    }

    public function testActiveAdGroupCreationNeedsApprovalAndHonorsTheKillSwitch(): void
    {
        $oldTools = Policy::starting('USD')['tools'];
        unset($oldTools['ad_group_activate']);
        self::api()->put(self::settings(['mode' => 'enforce', 'default_action' => 'allow', 'tools' => $oldTools]));
        $path = '/ad-connections/4/campaigns/cmpn_7/ad-groups';
        $gate = self::gate(self::AI_KEY);
        $ask = self::guardRefusal(fn () => $gate->check(
            self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::DIRECT, true, ['status' => 'active']
        ));
        self::assertSame(['ask', 'new_spend'], [$ask->getDetails()['decision'], $ask->getDetails()['reasons'][0]['code']]);
        $approved = self::guardRefusal(fn () => $gate->check(
            self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::APPLY, true,
            ['status' => 'paused'], ['create' => ['status' => 'active']]
        ));
        self::assertSame('new_spend', $approved->getDetails()['reasons'][0]['code']);

        $paused = $gate->check(self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::DIRECT, true, ['status' => 'paused']);
        $gate->release(self::USER);
        self::assertIsInt($paused);
        self::q('UPDATE 202_agent_guard SET killed = 1 WHERE user_id = ' . self::USER);
        $killed = self::guardRefusal(fn () => $gate->check(
            self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::DIRECT, true, ['status' => 'active']
        ));
        self::assertSame('deny', $killed->getDetails()['decision']);
        self::assertContains('kill_manual', array_column($killed->getDetails()['reasons'], 'code'));
    }

    public function testActiveAdGroupCreationChecksAccountBudgetsWithoutActivatingTheParent(): void
    {
        self::syncSpend();
        self::api()->put(self::settings([
            'mode' => 'enforce', 'caps' => ['daily_spend' => 100], 'approval' => self::RULES_DECIDE,
            'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
        ]));
        $path = '/ad-connections/4/campaigns/cmpn_7/ad-groups';
        $over = self::gate(self::AI_KEY, budgets: [['budgets' => ['cmpn_7' => 150], 'paused_budgets' => []], null]);
        $refusal = self::guardRefusal(fn () => $over->check(
            self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::DIRECT, true, ['status' => 'active']
        ));
        self::assertSame(['deny', 'daily_cap'], [$refusal->getDetails()['decision'], $refusal->getDetails()['reasons'][0]['code']]);

        $pausedParent = self::gate(self::AI_KEY, budgets: [['budgets' => ['cmpn_6' => 75], 'paused_budgets' => ['cmpn_7' => 250]], null]);
        try {
            self::assertIsInt($pausedParent->check(
                self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::DIRECT, true, ['status' => 'active']
            ));
        } finally {
            $pausedParent->release(self::USER);
        }
    }

    public function testTurningOnIsHeldToTheCapPerCampaign(): void
    {
        self::api()->put(self::settings(['mode' => 'enforce', 'caps' => ['daily_spend' => 0, 'monthly_spend' => 0, 'campaign_daily_budget' => 150],
            'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24]]));
        $path = '/ad-connections/4/campaigns/cmp_1/activate';
        $over = self::guardRefusal(fn () => self::gate(self::AI_KEY, false, [['budgets' => [], 'paused_budgets' => ['cmp_1' => 200]], null])
            ->check(self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::DIRECT, true));
        self::assertSame(['deny', 'campaign_cap'], [$over->getDetails()['decision'], $over->getDetails()['reasons'][0]['code']]);
        self::assertIsInt(self::gate(self::AI_KEY, false, [['budgets' => [], 'paused_budgets' => ['cmp_1' => 150]], null])
            ->check(self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::DIRECT, true));
        $unread = self::guardRefusal(fn () => self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_2/activate', 'ad-connections', AgentGuardGate::DIRECT, true));
        self::assertSame(['ask', 'state_unknown'], [$unread->getDetails()['decision'], $unread->getDetails()['reasons'][0]['code']], 'a budget not read is not known');

        // An ad group or ad is turned on within its campaign's budget, which is
        // counted already: it is not a campaign missing from the lists.
        $given = [['budgets' => ['cmp_1' => 100], 'paused_budgets' => []], null];
        foreach (['ad-groups/g7' => 'ad_group_activate', 'ads/ad7' => 'ad_activate'] as $object => $tool) {
            self::assertIsInt(self::gate(self::AI_KEY, false, $given)->check(self::USER, 'POST', "/ad-connections/4/$object/activate", 'ad-connections', AgentGuardGate::DIRECT, true), $tool);
        }
        $campaign = self::guardRefusal(fn () => self::gate(self::AI_KEY, false, $given)->check(self::USER, 'POST', '/ad-connections/4/campaigns/cmp_9/activate', 'ad-connections', AgentGuardGate::DIRECT, true));
        self::assertStringContainsString('The daily budget of cmp_9 was not among the budgets given', $campaign->getDetails()['reasons'][0]['text']);
    }

    public function testACheckWithoutTheAccountsBudgetsDoesNotAddThemUpAsNone(): void
    {
        $enable = ['kind' => 'enable', 'action' => 'check', 'campaign_arg' => 'campaign_id'];
        self::api()->put(self::settings(['mode' => 'enforce', 'caps' => ['daily_spend' => 500, 'monthly_spend' => 0, 'campaign_daily_budget' => 0],
            'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
            'tools' => Policy::starting('USD')['tools'] + ['meta.enable_campaign' => $enable]]));
        // No connection syncs spend here, so every allow under a cap asks; the budgets are the second unknown.
        $call = ['tool' => 'meta.enable_campaign', 'args' => ['campaign_id' => '9']];
        $texts = static fn (array $data): string => implode(' ', array_column($data['reasons'], 'text'));
        $unknown = self::api()->check($call)['data'];
        self::assertSame(['ask', ['state_unknown', 'state_unknown']], [$unknown['decision'], array_column($unknown['reasons'], 'code')]);
        self::assertStringContainsString('daily budgets were not given', $texts($unknown));
        $given = self::api()->check($call + ['budgets' => ['1' => 100], 'paused_budgets' => ['9' => 50]])['data'];
        self::assertSame(['state_unknown'], array_column($given['reasons'], 'code'));
        self::assertStringNotContainsString('daily budgets', $texts($given));
        self::assertSame('daily_cap', self::api()->check($call + ['budgets' => ['1' => 480], 'paused_budgets' => ['9' => 50]])['data']['reasons'][0]['code']);
    }

    /** A connection that syncs its spend, so spend so far is known and no allow asks for want of it. */
    private static function syncSpend(): void
    {
        self::q('INSERT INTO 202_ad_connections (user_id, platform, ppc_account_id, account_ref, name, currency, timezone, credentials, setup, status, created_at, updated_at, deleted_at)'
            . ' VALUES (' . self::USER . ", 'chatgpt_ads', 0, 'acct', 'Ads', 'USD', 'UTC', '', '', 'ok', 1, 1, NULL)");
        self::q('INSERT INTO 202_ad_spend_sync (connection_id, user_id, enabled, updated_at) VALUES (' . self::$db->insert_id . ', ' . self::USER . ', 1, 1)');
    }

    public function testABudgetTheCallDoesNotGiveIsNotAddedToTheCapsAsNone(): void
    {
        self::syncSpend();
        $tools = Policy::starting('USD')['tools'] + [
            'meta.enable_campaign' => ['kind' => 'enable', 'action' => 'check', 'campaign_arg' => 'campaign_id'],
            'meta.create_campaign' => ['kind' => 'create', 'action' => 'check'],
            'meta.create_budgeted' => ['kind' => 'create', 'action' => 'check', 'value_arg' => 'daily_budget'],
        ];
        self::api()->put(self::settings(['mode' => 'enforce', 'caps' => ['daily_spend' => 500, 'monthly_spend' => 0, 'campaign_daily_budget' => 0],
            'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24], 'tools' => $tools]));
        $budgets = ['budgets' => ['1' => 100], 'paused_budgets' => ['2' => 30]];

        $enable = ['tool' => 'meta.enable_campaign', 'args' => ['campaign_id' => '9']] + $budgets;
        $missing = self::api()->check($enable)['data'];
        self::assertSame(['ask', ['state_unknown']], [$missing['decision'], array_column($missing['reasons'], 'code')], 'a campaign in neither list');
        self::assertStringContainsString('The daily budget of 9 was not among the budgets given', $missing['reasons'][0]['text']);
        self::assertSame('allow', self::api()->check(['paused_budgets' => ['9' => 50]] + $enable)['data']['decision'], 'its budget given, it is added');
        self::assertSame('allow', self::api()->check(['budgets' => ['1' => 100, '9' => 50]] + $enable)['data']['decision'], 'already running, it adds nothing');

        $create = self::api()->check(['tool' => 'meta.create_campaign', 'args' => ['name' => 'Spring']] + $budgets)['data'];
        self::assertSame(['ask', ['state_unknown']], [$create['decision'], array_column($create['reasons'], 'code')], 'a create whose budget the policy cannot find');
        self::assertStringContainsString('(value_arg)', $create['reasons'][0]['text']);
        self::assertSame('allow', self::api()->check(['tool' => 'meta.create_budgeted', 'args' => ['daily_budget' => 50]] + $budgets)['data']['decision']);
        self::assertSame('daily_cap', self::api()->check(['tool' => 'meta.create_budgeted', 'args' => ['daily_budget' => 450]] + $budgets)['data']['reasons'][0]['code']);

        self::api()->put(self::settings(['mode' => 'enforce', 'approval' => self::RULES_DECIDE,
            'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24], 'tools' => $tools]));
        self::assertSame('allow', self::api()->check($enable)['data']['decision'], 'with no cap, nothing rests on the budget');
        self::assertSame('allow', self::api()->check(['tool' => 'meta.create_campaign', 'args' => []] + $budgets)['data']['decision']);
    }

    public function testConversionsInAnotherCurrencyLeaveTheKillSwitchUnknownNotTripped(): void
    {
        self::syncSpend();
        self::salesHistory();
        self::spendHours(200);
        $sale = static fn (int $n, string $currency, float $payout = 0.0) => self::sale($n, 5 * 3600, 1800, $currency, $payout);
        $budgetTool = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount'];
        $setBudget = ['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '1', 'amount' => 100], 'budgets' => ['1' => 100]];
        $write = fn () => self::gate(self::AI_KEY)->check(self::USER, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true);
        $base = ['mode' => 'enforce', 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24], 'tools' => Policy::starting('USD')['tools'] + ['meta.set_budget' => $budgetTool]];

        // 1200 of spend over the six hours judged, at a line of 80 per sale: about 15 sales.
        self::api()->put(self::settings($base + ['kill_switch' => ['target_cpa' => 40, 'cpa_multiple' => 2, 'hours' => 6, 'min_spend' => 0, 'roas_floor' => 0]]));
        for ($n = 10; $n < 16; $n++) {
            $sale($n, 'USD');
        }
        $status = self::api()->get()['data']['status'];
        self::assertSame([false, false], [$status['kill_switch']['tripped'], isset(((array) $status['unknown'])['conv_currency'])], 'six sales where 15 were expected comes by chance 1% of the time');
        self::assertSame('allow', self::api()->check($setBudget)['data']['decision']);

        foreach (['EUR' => 'Some conversions are in EUR', '' => 'Some conversions are in no recorded currency'] as $currency => $said) {
            self::deleteRecentSales();
            for ($n = 10; $n < 16; $n++) {
                $sale($n, $currency);
            }
            $status = self::api()->get()['data']['status'];
            self::assertFalse($status['kill_switch']['tripped'], "sales in '$currency' answer spend in that currency: the cost per conversion is not known, not over");
            self::assertStringContainsString($said, ((array) $status['unknown'])['conv_currency'] ?? '');
            self::assertIsInt($write(), "a held write is not refused by a kill switch that is not known ('$currency')");
            self::assertFalse(self::api()->get()['data']['killed'], "nor is the switch kept on ('$currency')");
            $asked = self::api()->check($setBudget)['data'];
            self::assertSame(['ask', ['state_unknown']], [$asked['decision'], array_column($asked['reasons'], 'code')], "an allow resting on it asks ('$currency')");
            self::assertStringContainsString($said, $asked['reasons'][0]['text']);
        }

        self::deleteRecentSales();
        self::assertSame('kill_cpa', self::api()->get()['data']['status']['kill_switch']['code'] ?? null, 'no sales at all where 15 were expected');
        $e = self::guardRefusal($write);
        self::assertSame('kill_cpa', $e->getDetails()['reasons'][0]['code']);
        self::assertTrue(self::api()->get()['data']['killed']);

        // The return-on-spend floor: sales in euros are not a return on dollars.
        self::api()->put(self::settings($base + ['kill_switch' => ['target_cpa' => 0, 'cpa_multiple' => 2, 'hours' => 6, 'min_spend' => 0, 'roas_floor' => 2]]));
        self::api()->kill([], false);
        $sale(5, 'EUR', 500.0);
        $status = self::api()->get()['data']['status'];
        self::assertFalse($status['kill_switch']['tripped'], 'a return in euros is not known in dollars');
        self::assertStringContainsString('Some sales are in EUR', ((array) $status['unknown'])['value_currency'] ?? '');
        self::assertIsInt($write());
        self::assertFalse(self::api()->get()['data']['killed']);
        self::assertSame('ask', self::api()->check($setBudget)['data']['decision']);
        self::q('UPDATE 202_conversion_logs SET click_time = click_time - 86400, conv_time = conv_time - 86400 WHERE user_id = ' . self::USER . ' AND click_id = 619105');
        self::assertSame('kill_roas', self::api()->get()['data']['status']['kill_switch']['code'] ?? null, 'a sale of a click before the hours watched is not theirs');
        self::deleteRecentSales();
        $roas = self::api()->get()['data']['status']['kill_switch'];
        self::assertSame('kill_roas', $roas['code'] ?? null, 'no return at all where about 2400 was expected (98% of those hours\' sales are in by now)');
        self::assertStringContainsString('Sales worth 0 where 2350 were expected at the 2x return floor', $roas['text']);

        // Too few sales in dollars to know how much one's value varies: the floor is not judged.
        self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE user_id = " . self::USER . ' AND click_id >= 619610');
        $status = self::api()->get()['data']['status'];
        self::assertFalse($status['kill_switch']['tripped']);
        self::assertStringContainsString('fewer than the 20 with a value', ((array) $status['unknown'])['sale_value'] ?? '');

        $policy = self::api()->get()['data']['policy'];
        self::assertArrayHasKey('value_currency', GuardState::relevantUnknowns($policy, 'budget', ['value_currency' => 'x']));
        self::assertArrayHasKey('sale_value', GuardState::relevantUnknowns($policy, 'budget', ['sale_value' => 'x']));
        $policy['kill_switch']['roas_floor'] = 0;
        self::assertSame([], GuardState::relevantUnknowns($policy, 'budget', ['value_currency' => 'x', 'sale_value' => 'x']), 'without a return floor nothing rests on them');
    }

    /**
     * Two checks of budget raises sent at once, each with the budgets as
     * they were before either ran: together they would take a 500 cap to
     * 540. They are checked one after the other, and the second counts the
     * first's raise.
     */
    public function testTwoChecksAtOnceOnTheSameBudgetsCannotBothPassTheCap(): void
    {
        $budgetTool = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount'];
        self::api()->put(self::settings(['mode' => 'enforce', 'caps' => ['daily_spend' => 500, 'monthly_spend' => 0, 'campaign_daily_budget' => 0],
            'steps' => ['max_budget_change_pct' => 50, 'max_bid_change_pct' => 50, 'max_changes_per_24h' => 0, 'cooldown_hours' => 0],
            'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
            'tools' => Policy::starting('USD')['tools'] + ['meta.set_budget' => $budgetTool]]));
        self::syncSpend();
        $budgets = ['1' => 200, '2' => 250];
        $barrier = 'p202_guard_test_barrier_' . getmypid();
        self::assertSame('1', (string) self::$db->query("SELECT GET_LOCK('$barrier', 0)")->fetch_row()[0]);
        $children = [];
        foreach (['1' => 245, '2' => 295] as $campaign => $to) {
            $payload = json_encode(['tool' => 'meta.set_budget', 'args' => ['campaign_id' => (string) $campaign, 'amount' => $to], 'budgets' => $budgets, 'will_run' => true]);
            $proc = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/fixtures/agent-guard-check-runner.php', (string) self::USER, (string) self::NOW_MS, $barrier, (string) $payload],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            self::assertIsResource($proc);
            $children[] = [$proc, $pipes];
        }
        // Both children wait on the barrier, then on the account's lock.
        $deadline = microtime(true) + 15;
        do {
            usleep(100000);
            $waiting = (int) self::$db->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE INFO LIKE 'SELECT GET_LOCK(''$barrier''%'")->fetch_row()[0];
        } while ($waiting < 2 && microtime(true) < $deadline);
        self::assertSame(2, $waiting, 'both checks are waiting to start');
        self::$db->query("DO RELEASE_LOCK('$barrier')");
        $answers = [];
        foreach ($children as [$proc, $pipes]) {
            $out = trim((string) stream_get_contents($pipes[1]));
            $err = (string) stream_get_contents($pipes[2]);
            proc_close($proc);
            $answer = json_decode($out, true);
            self::assertIsArray($answer, $out . $err);
            $answers[] = [$answer['decision'], $answer['logged_as_run'], array_column($answer['reasons'], 'code')];
        }
        sort($answers);
        self::assertSame([['allow', true, []], ['deny', false, ['daily_cap']]], $answers, 'one raise runs; the other is counted on top of it: 540, over the cap');
        $ran = array_values(array_filter(self::log(), static fn (array $e): bool => $e['executed'] === true));
        self::assertCount(1, $ran);
        self::assertSame(495.0, 450.0 + (float) $ran[0]['to'] - (float) $ran[0]['from'], 'what ran keeps the budgets within the cap');
    }

    public function testTheCapsCountAChangeThatRanOnBudgetsReadBeforeIt(): void
    {
        self::assertSame(['1' => 245.0, '2' => 250.0], GuardState::countedBudgets(['1' => 200.0, '2' => 250.0], [], [['kind' => 'budget', 'campaign' => '1', 'to' => 245.0, 'log_id' => 1]]));
        self::assertSame(['1' => 260.0], GuardState::countedBudgets(['1' => 260.0], [], [['kind' => 'budget', 'campaign' => '1', 'to' => 245.0, 'log_id' => 1]]), 'a budget read higher than the change stays');
        self::assertSame(['1' => 200.0, '9' => 50.0], GuardState::countedBudgets(['1' => 200.0], ['9' => 50.0], [['kind' => 'enable', 'campaign' => '9', 'to' => null, 'log_id' => 2]]), 'a campaign turned on counts its paused budget');
        self::assertSame(['1' => 200.0], GuardState::countedBudgets(['1' => 200.0], ['9' => 50.0], [['kind' => 'budget', 'campaign' => '9', 'to' => 80.0, 'log_id' => 3]]), 'a raise of a campaign still paused adds nothing running');
        self::assertSame(['1' => 200.0, 'made by logged change 4' => 70.0, '7' => 30.0], GuardState::countedBudgets(['1' => 200.0], [], [
            ['kind' => 'create', 'campaign' => null, 'to' => 70.0, 'log_id' => 4],
            ['kind' => 'create', 'campaign' => '7', 'to' => 30.0, 'log_id' => 5],
        ]), 'a campaign made counts its budget, whether or not the call lists it yet');
        self::assertSame(['1' => 200.0, '3' => 90.0], GuardState::countedBudgets(['1' => 200.0], [], [['kind' => 'budget', 'campaign' => '3', 'to' => 90.0, 'log_id' => 6]]), 'a running campaign the call did not list counts at its logged budget');

        // Through the check: a raise logged as run, then a check given the budgets from before it.
        $budgetTool = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount'];
        self::api()->put(self::settings(['mode' => 'enforce', 'caps' => ['daily_spend' => 500, 'monthly_spend' => 0, 'campaign_daily_budget' => 0],
            'steps' => ['max_budget_change_pct' => 50, 'max_bid_change_pct' => 50, 'max_changes_per_24h' => 0, 'cooldown_hours' => 0],
            'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
            'tools' => Policy::starting('USD')['tools'] + ['meta.set_budget' => $budgetTool]]));
        self::syncSpend();
        $stale = ['1' => 200, '2' => 250];
        $first = self::api()->check(['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '1', 'amount' => 245], 'budgets' => $stale, 'will_run' => true])['data'];
        self::assertSame(['allow', true], [$first['decision'], $first['logged_as_run']]);
        $second = self::api()->check(['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '2', 'amount' => 295], 'budgets' => $stale, 'will_run' => true])['data'];
        self::assertSame('daily_cap', $second['reasons'][0]['code'] ?? null);
        self::assertStringContainsString('would add up to 540', $second['reasons'][0]['text']);
        self::assertSame('allow', self::api()->check(['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '2', 'amount' => 255], 'budgets' => $stale])['data']['decision'], '500 exactly is within the cap');
        $notRun = self::api()->check(['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '2', 'amount' => 255], 'budgets' => $stale])['data'];
        self::assertSame('allow', $notRun['decision'], 'a check that does not run reserves nothing');
    }

    private static function spendAt(int $hourStart, float $spend, string $platform = 'openai_ads'): void
    {
        self::q('INSERT INTO 202_spend_ledger (user_id, platform, account_ref, campaign_ref, ad_ref, hour_start, spend, currency, created_at, updated_at)'
            . ' VALUES (' . self::USER . ', ' . self::str($platform) . ", 'acct', 'cmp', 'ad$hourStart', $hourStart, $spend, 'USD', $hourStart, $hourStart)");
    }

    public function testTheCapsCountTheAccountsOwnDayAndMonth(): void
    {
        $budgetTool = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount'];
        $hour = self::hourNow();
        // NOW_MS is 12:00 UTC on 31 December: 01:00 on 1 January in Auckland (UTC+13).
        self::spendAt($hour - 2 * 3600, 7);  // 23:00 on 31 December there
        self::spendAt($hour - 3600, 3);      // 00:00 on 1 January there
        self::spendAt($hour, 5);
        self::syncSpend();
        self::api()->put(self::settings(['mode' => 'enforce', 'caps' => ['daily_spend' => 0, 'monthly_spend' => 3000, 'campaign_daily_budget' => 0],
            'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
            'tools' => Policy::starting('USD')['tools'] + ['meta.set_budget' => $budgetTool]]));
        $call = ['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '1', 'amount' => 101], 'budgets' => ['1' => 100]];

        $utc = self::api()->get()['data']['status'];
        self::assertSame([15.0, 15.0], [$utc['spend_today'], $utc['spend_month']]);
        self::assertSame('allow', self::api()->check($call)['data']['decision'], 'in UTC the month ends today: 15 + 86');

        self::q("UPDATE 202_users SET user_timezone = 'Pacific/Auckland' WHERE user_id = " . self::USER);
        try {
            $local = self::api()->get()['data']['status'];
            self::assertSame([8.0, 8.0], [$local['spend_today'], $local['spend_month']], 'the account\'s day and month began at its own midnight');
            $refused = self::api()->check($call)['data'];
            self::assertSame('monthly_cap', $refused['reasons'][0]['code'] ?? null);
            self::assertStringContainsString('near 3131', $refused['reasons'][0]['text'], '8 + 93 today, and 101 on each of the 30 days left in its January');
        } finally {
            self::q("UPDATE 202_users SET user_timezone = 'UTC' WHERE user_id = " . self::USER);
        }
        self::assertSame([1767178800, 1767178800, 30], GuardState::accountCalendar('Pacific/Auckland', intdiv(self::NOW_MS, 1000)), 'Auckland: 11:00 UTC on 31 December, the 30 days after 1 January');
        [$day, $month, $left] = GuardState::accountCalendar('America/New_York', intdiv(self::NOW_MS, 1000));
        self::assertSame([1767157200, 1764565200, 0], [$day, $month, $left], 'New York: 05:00 UTC on 31 December and on 1 December, none left');
    }

    public function testTheSpikeCheckComparesFullHoursAndNotTheHourUnderWay(): void
    {
        $budgetTool = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount'];
        $hour = self::hourNow();
        for ($i = 1; $i <= 25; $i++) {
            self::spendAt($hour - $i * 3600, 10);
        }
        self::syncSpend();
        self::api()->put(self::settings(['mode' => 'enforce', 'approval' => self::RULES_DECIDE,
            'anomaly' => ['spend_multiple' => 3, 'baseline_hours' => 24], 'tools' => Policy::starting('USD')['tools'] + ['meta.set_budget' => $budgetTool]]));
        $call = ['tool' => 'meta.set_budget', 'args' => ['campaign_id' => '1', 'amount' => 110], 'budgets' => ['1' => 100]];
        self::assertSame('allow', self::api()->check($call)['data']['decision']);

        self::spendAt($hour, 2);
        self::assertSame('allow', self::api()->check($call)['data']['decision'], 'a few minutes into an hour is not a quiet hour');
        self::q('UPDATE 202_spend_ledger SET spend = 50 WHERE user_id = ' . self::USER . " AND hour_start = $hour");
        self::assertSame('allow', self::api()->check($call)['data']['decision'], 'nor is the hour under way compared with full ones');

        self::q('UPDATE 202_spend_ledger SET spend = 40 WHERE user_id = ' . self::USER . ' AND hour_start = ' . ($hour - 3600));
        $asked = self::api()->check($call)['data'];
        self::assertSame(['ask', 'anomaly'], [$asked['decision'], $asked['reasons'][0]['code'] ?? null]);
        self::assertStringContainsString('last full hour', $asked['reasons'][0]['text']);
    }

    public function testBudgetsOnAPlatformProsper202CannotReadAreNotAddedUpAsNone(): void
    {
        $now = intdiv(self::NOW_MS, 1000);
        $read = static fn (): array => (new AgentGuardBudgets(self::$db, self::USER, $now))->read('USD', []);
        self::spendAt(self::hourNow() - 8 * 86400, 30, 'google_ads');
        self::spendAt(self::hourNow() - 3600, 30, 'openai_ads');
        self::assertStringNotContainsString('google_ads', (string) $read()[1], 'spend more than a week old is not a running campaign');

        self::spendAt(self::hourNow() - 6 * 86400, 30, 'google_ads');
        [$budgets, $why] = $read();
        self::assertNull($budgets);
        self::assertStringContainsString('The spend ledger shows spend on google_ads in the last 7 days', (string) $why);
    }

    public function testACheckLogsTheToolsArgumentsWithoutTheirSecrets(): void
    {
        self::api()->put(self::settings());
        $logId = self::api()->check(['tool' => 'google_ads.anything', 'args' => ['campaign_id' => '9', 'access_token' => 'ya29.secret', 'nested' => ['client_secret' => 'shh']]])['data']['log_id'];
        $args = json_decode((string) self::$db->query('SELECT args FROM 202_agent_guard_log WHERE log_id = ' . (int) $logId)->fetch_row()[0], true);
        self::assertSame(['campaign_id' => '9', 'access_token' => '[redacted]', 'nested' => ['client_secret' => '[redacted]']], $args);
    }

    public function testRefundDoesNotPersistARoasTripUntilThereIsSpend(): void
    {
        self::syncSpend();
        self::salesHistory();
        $policy = [
            'mode' => 'enforce',
            'kill_switch' => ['target_cpa' => 0, 'cpa_multiple' => 1, 'hours' => 6, 'min_spend' => 0, 'roas_floor' => 2],
        ];
        self::api()->put(self::settings($policy));
        // A sale and its refund on a click in the hours judged: no return, and no spend yet.
        $saleAt = intdiv(self::NOW_MS, 1000) - 5 * 3600;
        $refundAt = intdiv(self::NOW_MS, 1000) - 1800;
        $user = self::USER;
        self::q("INSERT INTO 202_conversion_logs SET click_id = 619150, user_id = $user, campaign_id = 0, click_payout = 12,"
            . " click_time = $saleAt, conv_time = $saleAt, time_difference = '', ip = '', pixel_type = 0, user_agent = '',"
            . " deleted = 0, source = 'pixel', payable = 1, dedupe_key = 'guard-original', currency = 'USD'");
        $original = self::$db->insert_id;
        self::q("INSERT INTO 202_conversion_logs SET click_id = 619150, user_id = $user, campaign_id = 0, click_payout = -12,"
            . " click_time = $saleAt, conv_time = $refundAt, time_difference = '', ip = '', pixel_type = 0, user_agent = '',"
            . " deleted = 0, source = 'pixel', payable = 1, dedupe_key = 'guard-refund', currency = 'USD', reverses_conv_id = $original");
        $write = fn () => self::gate(self::AI_KEY)->check($user, 'POST', '/ppc-networks', 'ppc-networks', AgentGuardGate::DIRECT, true);

        self::assertFalse(self::api()->get()['data']['status']['kill_switch']['tripped']);
        self::assertIsInt($write());
        self::assertFalse(self::api()->get()['data']['killed']);

        self::spendHours(100);
        self::api()->put(self::settings($policy, enabled: false));
        $advice = self::api()->check(['tool' => 'ppc-networks'])['data'];
        self::assertSame([false, true, false], [$advice['enabled'], $advice['may_run'], $advice['logged_as_run']]);
        self::assertContains('kill_roas', array_column($advice['reasons'], 'code'));
        $off = self::api()->get()['data'];
        self::assertSame([false, null, null], [$off['killed'], $off['killed_at'], $off['killed_by']]);
        self::assertSame($advice['log_id'], self::log()[0]['id']);

        self::q("DELETE FROM 202_spend_ledger WHERE user_id = $user");
        $on = self::api()->put(self::settings($policy))['data'];
        self::assertFalse($on['status']['kill_switch']['tripped']);
        self::assertFalse($on['killed']);
        self::assertIsInt($write());

        self::spendHours(100);
        self::assertSame('kill_roas', self::api()->get()['data']['status']['kill_switch']['code']);
        self::assertSame('kill_roas', self::guardRefusal($write)->getDetails()['reasons'][0]['code']);
        self::assertTrue(self::api()->get()['data']['killed']);
    }

    public function testTheCooldownSeesAChangeBehindMoreChangesThanAnyLimit(): void
    {
        $budgetTool = ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount'];
        self::api()->put(self::settings(['mode' => 'enforce', 'steps' => ['max_budget_change_pct' => 50, 'max_bid_change_pct' => 50, 'max_changes_per_24h' => 0, 'cooldown_hours' => 48],
            'approval' => self::RULES_DECIDE, 'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
            'tools' => Policy::starting('USD')['tools'] + ['x.set_budget' => $budgetTool]]));
        $values = ['(' . self::USER . ', ' . (self::NOW_MS - 30 * 3600000) . ", 'check', 'x.set_budget', 'budget', 'A', 'allow', 1, 'enforce', '[]', '{}')"];
        for ($i = 0; $i < Policy::MAX_CHANGES_PER_24H + 10; $i++) {
            $values[] = '(' . self::USER . ', ' . (self::NOW_MS - 3600000 - $i) . ", 'check', 'x.set_budget', 'budget', 'b$i', 'allow', 1, 'enforce', '[]', '{}')";
        }
        self::q('INSERT INTO 202_agent_guard_log (user_id, created_ms, source, tool, kind, campaign, decision, executed, mode, reasons, args) VALUES ' . implode(',', $values));
        $call = ['tool' => 'x.set_budget', 'args' => ['campaign_id' => 'A', 'amount' => 11], 'budgets' => ['A' => 10]];
        self::assertSame('cooldown', self::api()->check($call)['data']['reasons'][0]['code']);
        self::assertSame('allow', self::api()->check(['args' => ['campaign_id' => 'a', 'amount' => 11], 'budgets' => ['a' => 10]] + $call)['data']['decision'], 'campaign ids differ by case');
        self::assertGreaterThan(Policy::MAX_CHANGES_PER_24H, self::api()->get()['data']['status']['changes_24h'], 'more than any limit is read');

        $long = str_repeat('c', 129);
        $first = self::api()->check(['args' => ['campaign_id' => $long, 'amount' => 11], 'budgets' => [$long => 10]] + $call)['data'];
        self::assertSame(['ask', ['state_unknown']], [$first['decision'], array_column($first['reasons'], 'code')], 'a campaign id longer than the log keeps');
        self::assertStringContainsString('over 128 characters', $first['reasons'][0]['text']);
        $edge = str_repeat('d', 128);
        self::assertSame('allow', self::api()->check(['args' => ['campaign_id' => $edge, 'amount' => 11], 'budgets' => [$edge => 10]] + $call)['data']['decision']);
    }

    private function expectHttp(callable $call): HttpException
    {
        try {
            $call();
        } catch (HttpException $e) {
            return $e;
        }
        self::fail('let through');
    }
}
