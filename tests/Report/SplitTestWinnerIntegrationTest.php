<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\RotatorsController;
use Api\V3\Controllers\SplitTestsController;
use Api\V3\Controllers\SplitTestWinnerController;
use Api\V3\Exception\ConflictException;
use Api\V3\HttpException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Rotator\RuleSplitTime;
use Prosper202\Setup\LandingPageSplitTest;

/**
 * A split test's profit per visitor, and sending everyone to its winner:
 * decided on the test's own certain call, worked out again when it is asked
 * for, and written only over the split its sender was shown.
 *
 * @group integration
 */
final class SplitTestWinnerIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use SeedsSplitTests;

    private const USER = 5731;
    private const OTHER = 5732;
    private const A = 'https://a.example/';
    private const B = 'https://b.example/';
    private const C = 'https://c.example/';

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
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
        self::removeSplitTests(self::USER);
        self::removeSplitTests(self::OTHER);
        self::q('DELETE FROM 202_cpa_trackers WHERE click_id BETWEEN 573000000 AND 573999999');
        self::q("DELETE FROM 202_tracking_c4 WHERE c4 IN ('swf-a', 'swf-b')");
        foreach (['202_ppc_networks' => 'ppc_network_id', '202_ppc_network_variables' => 'ppc_variable_id',
            '202_custom_variables' => 'custom_variable_id', '202_variable_sets2' => 'variable_set_id'] as $table => $id) {
            self::q("DELETE FROM $table WHERE $id = 573001");
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::$nextClick = 573000000;
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user, 'user_account_currency' => 'USD']);
        }
    }

    /**
     * A rule whose destination B sells twice as often as A at the same price:
     * certain at 2,000 visitors each.
     *
     * @return array{rotator: int, rule: int, to: array<string, int>}
     */
    private static function wonByB(float $payoutA = 10.0, float $costA = 0.2, float $costB = 0.2, string $currencyB = 'USD', int $user = self::USER): array
    {
        $t = self::splitRule($user, [self::A => 50, self::B => 50, self::C => 0]);
        self::clicks($t, self::A, 2000, 100, $payoutA, $costA, 'USD', $user);
        self::clicks($t, self::B, 2000, 200, 10.0, $costB, $currencyB, $user);

        return $t;
    }

    /** @param array{rotator: int, rule: int, to: array<string, int>} $t */
    private static function clicks(array $t, string $to, int $visitors, int $sales, float $payout, float $cost, string $currency = 'USD', int $user = self::USER): void
    {
        self::arm($user, ['rotator_id' => $t['rotator'], 'rule_id' => $t['rule'], 'rule_redirect_id' => $t['to'][$to]],
            $visitors, $sales, $payout, $cost, $currency);
    }

    /**
     * @param array{rotator: int, rule: int, to: array<string, int>} $t
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function read(array $t, array $params = [], int $user = self::USER): array
    {
        return (new SplitTestsController(self::$db, $user))->rotatorRule($t['rotator'], $t['rule'], $params)['data'];
    }

    /**
     * @param array{rotator: int, rule: int, to: array<string, int>} $t
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function send(array $t, array $body, bool $dryRun = false, int $user = self::USER): array
    {
        return (new SplitTestWinnerController(self::$db, $user))->rotatorRule($t['rotator'], $t['rule'], $body, $dryRun, true)['data'];
    }

    /** @param array<string, mixed> $data */
    private static function shown(array $data): array
    {
        return ['winner' => $data['send_to_winner']['winner_id'], 'state' => $data['send_to_winner']['state']];
    }

    /** The refusal's reason; the weights are as they were. */
    private function refused(array $t, array $body, int $user = self::USER): string
    {
        $before = self::weights($t['rule']);
        try {
            self::send($t, $body, false, $user);
        } catch (ConflictException $e) {
            self::assertSame($before, self::weights($t['rule']), 'nothing is written');
            self::assertStringContainsString('Nothing was changed', $e->getMessage());

            return (string) $e->getDetails()['reason'];
        }
        self::fail('the request was not refused');
    }

    public function testTheWinnerTakesEveryVisitorAndNothingIsRemoved(): void
    {
        $t = self::wonByB();
        $data = self::read($t);
        self::assertSame('winner', $data['analysis']['verdict']['kind']);
        $b = $t['to'][self::B];
        self::assertSame([
            ['id' => $t['to'][self::A], 'name' => 'a.example', 'from' => 50, 'to' => 0],
            ['id' => $b, 'name' => 'b.example', 'from' => 50, 'to' => 100],
            ['id' => $t['to'][self::C], 'name' => 'c.example', 'from' => 0, 'to' => 0],
        ], $data['send_to_winner']['weights']);
        self::assertTrue($data['send_to_winner']['available']);
        self::assertSame(['b.example', $b, null], [$data['send_to_winner']['winner'], $data['send_to_winner']['winner_id'], $data['send_to_winner']['reason']]);

        $rules = static fn (): array => (new RotatorsController(self::$db, self::USER))->get($t['rotator'])['data']['rules'];
        $before = $rules();
        $dry = self::send($t, self::shown($data), true);
        self::assertTrue($dry['dry_run']);
        self::assertSame($before, $rules(), 'a preview writes nothing');

        $sent = self::send($t, self::shown($data));
        self::assertFalse($sent['dry_run']);
        self::assertSame($dry['weights'], $sent['weights'], 'the preview says what the write does');
        self::assertSame('Every visitor of swf redirector › swf split now goes to b.example. The weights were: a.example 50, b.example 50,'
            . ' c.example 0. Set them again to go back. The results count from this change on, and again from the next.', $sent['message']);
        self::assertSame('Every visitor of swf redirector › swf split would go to b.example. The weights are: a.example 50, b.example 50,'
            . ' c.example 0.', $dry['message']);
        self::assertSame([true, true], [$dry['changed'], $sent['changed']]);
        self::assertSame([$t['to'][self::A] => '0', $b => '100', $t['to'][self::C] => '0'], self::weights($t['rule']));
        foreach ($before[0]['redirects'] as $i => $d) {
            $before[0]['redirects'][$i]['weight'] = (int) $d['id'] === $b ? '100' : '0';
        }
        self::assertEquals($before, $rules(), 'only the weights changed');

        $after = self::read($t);
        self::assertFalse($after['send_to_winner']['available']);
        self::assertSame(['Every visitor goes to b.example already.', 'already'], [$after['send_to_winner']['reason'], $after['send_to_winner']['reason_code']]);
        $setAt = RuleSplitTime::of(new Connection(self::$db), $t['rotator'], $t['rule']);
        self::q("UPDATE 202_rotator_rules SET split_set_at = split_set_at - 500 WHERE id = {$t['rule']}");
        $again = self::send($t, self::shown($data));
        self::assertSame([false, 'b.example', $b, null], [$again['changed'], $again['winner'], $again['winner_id'], $again['result']]);
        self::assertSame([[0, 0], [100, 100], [0, 0]], array_map(static fn (array $w): array => [$w['from'], $w['to']], $again['weights']));
        self::assertStringContainsString('goes to b.example already, so nothing needed changing. The weights are: a.example 0, b.example 100, c.example 0.', $again['message']);
        self::assertSame($setAt - 500, RuleSplitTime::of(new Connection(self::$db), $t['rotator'], $t['rule']), 'sent twice, set once');
        self::assertSame('split_changed', $this->refused($t, ['winner' => $t['to'][self::A]] + self::shown($data)), 'another version than the one it went to');
    }

    public function testTheControlCanWinToo(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        self::clicks($t, self::A, 2000, 200, 10.0, 0.2);
        self::clicks($t, self::B, 2000, 100, 10.0, 0.2);
        $data = self::read($t);
        self::assertSame('control', $data['analysis']['verdict']['kind']);
        self::send($t, self::shown($data));
        self::assertSame([$t['to'][self::A] => '100', $t['to'][self::B] => '0'], self::weights($t['rule']));
    }

    public function testAResultThatStoppedBeingCertainIsRefused(): void
    {
        $t = self::wonByB();
        $shown = self::shown(self::read($t));
        // A's late sales close the gap; the split still follows the weights.
        self::clicks($t, self::A, 1000, 200, 10.0, 0.2);
        self::clicks($t, self::B, 1000, 50, 10.0, 0.2);
        self::assertSame('not_certain', $this->refused($t, $shown));
        $now = self::read($t)['send_to_winner'];
        self::assertSame([false, null], [$now['available'], $now['winner_id']]);
        self::assertSame($shown['state'], $now['state'], 'the split itself was not edited');
    }

    public function testAnUncalledTestOffersNothing(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        self::clicks($t, self::A, 500, 25, 10.0, 0.2);
        self::clicks($t, self::B, 500, 27, 10.0, 0.2);
        $data = self::read($t);
        self::assertSame('running', $data['analysis']['verdict']['kind']);
        self::assertGreaterThan(0, $data['analysis']['plan']['more_visitors']);
        self::assertFalse($data['send_to_winner']['available']);
        self::assertArrayNotHasKey('to', $data['send_to_winner']['weights'][0]);
        self::assertSame('not_certain', $this->refused($t, ['winner' => $t['to'][self::B], 'state' => $data['send_to_winner']['state']]));
    }

    /** @return iterable<string, array{string}> */
    public static function edits(): iterable
    {
        yield 'a weight' => ["UPDATE 202_rotator_rules_redirects SET weight = '51' WHERE rule_id = %d AND weight = '50' ORDER BY id LIMIT 1"];
        yield 'where a destination goes' => ["UPDATE 202_rotator_rules_redirects SET redirect_url = 'https://new.example/' WHERE rule_id = %d ORDER BY id LIMIT 1"];
        yield 'who the rule matches' => ["UPDATE 202_rotator_rules_criteria SET value = 'Canada(CA)' WHERE rule_id = %d"];
        yield 'the rule switched off' => ['UPDATE 202_rotator_rules SET status = 0 WHERE id = %d'];
    }

    /** @dataProvider edits */
    public function testRulesEditedSinceTheyWereShownAreRefused(string $edit): void
    {
        $t = self::wonByB();
        $shown = self::shown(self::read($t));
        self::q(sprintf($edit, $t['rule']));
        self::assertSame(1, self::$db->affected_rows);
        self::assertSame('split_changed', $this->refused($t, $shown));
    }

    /** The split is compared under its lock too, not only when the result is worked out. */
    public function testAnEditAfterTheDecisionIsCaughtUnderTheLock(): void
    {
        $t = self::wonByB();
        $seen = null;
        (new RotatorsController(self::$db, self::USER))->sendRuleTo($t['rotator'], $t['rule'], $t['to'][self::B],
            static function (array $rule, ?int $setAt) use (&$seen): void {
                $seen = $rule + ['set_at' => $setAt];
            });
        self::assertSame('50', (string) $seen['redirects'][0]['weight'], 'the check is handed the rule before the write');
        self::assertEqualsWithDelta(time() - 30 * 86400, $seen['set_at'], 60);
        try {
            (new RotatorsController(self::$db, self::USER))->sendRuleTo($t['rotator'], $t['rule'], $t['to'][self::A],
                static fn (array $rule) => throw new ConflictException('changed'));
            self::fail('the check did not refuse');
        } catch (ConflictException) {
            self::assertSame('0', self::weights($t['rule'])[$t['to'][self::A]]);
        }
    }

    /** The same request, answered between this one's reading and its write: one of the two writes, and neither reads as failed. */
    public function testARequestThatLosesTheRaceToItsTwinIsAnsweredAsDone(): void
    {
        $t = self::wonByB();
        $page = self::pageWonByB();
        $body = self::shown(self::read($t));
        $offer = (new SplitTestsController(self::$db, self::USER))->landingPage($page, [])['data']['send_to_winner'];
        $sends = [
            static fn (\mysqli $db): array => (new SplitTestWinnerController($db, self::USER))->rotatorRule($t['rotator'], $t['rule'], $body, false, true)['data'],
            static fn (\mysqli $db): array => (new SplitTestWinnerController($db, self::USER))
                ->landingPage($page, ['winner' => $offer['winner'], 'state' => $offer['state']], false, true)['data'],
        ];
        foreach ($sends as $send) {
            $late = new class ((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'),
                (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306)) extends \mysqli {
                public ?\Closure $meanwhile = null;
                private int $begun = 0;

                public function begin_transaction(int $flags = 0, ?string $name = null): bool
                {
                    // The first is the snapshot the test is read from, the second the write's.
                    if (++$this->begun === 2 && $this->meanwhile !== null) {
                        ($this->meanwhile)();
                    }

                    return parent::begin_transaction($flags, $name);
                }
            };
            $twin = null;
            $late->meanwhile = static function () use (&$twin, $send): void {
                $twin = $send(self::$db);
            };
            try {
                $answer = $send($late);
            } finally {
                $late->close();
            }
            self::assertSame([true, false], [$twin['changed'] ?? null, $answer['changed']]);
            self::assertStringContainsString('already, so nothing needed changing', $answer['message']);
        }
        self::assertSame(['0', '100', '0'], array_values(self::weights($t['rule'])));
    }

    /** Changed and set back: the weights are those shown, the visitors counted are not. */
    public function testASplitChangedAndSetBackIsNotTheOneShown(): void
    {
        $t = self::wonByB();
        $shown = self::shown(self::read($t));
        self::q('UPDATE 202_rotator_rules SET split_set_at = split_set_at + 86400 WHERE id = ' . $t['rule']);
        self::assertSame($shown['winner'], self::shown(self::read($t))['winner'], 'the same winner, as certain as before');
        self::assertSame('split_changed', $this->refused($t, $shown));
    }

    /** Setup stores a link as the name of a destination that is a URL. */
    public function testADestinationSavedOnThePageIsNamedByItsUrl(): void
    {
        $t = self::wonByB();
        self::q("UPDATE 202_rotator_rules_redirects SET name = CONCAT('URL: <a href=', redirect_url, '>link</a>') WHERE rule_id = " . $t['rule']);
        $data = self::read($t);
        self::assertSame([self::A, self::B], array_slice(array_column($data['versions'], 'name'), 0, 2));
        self::assertSame(self::B, $data['send_to_winner']['winner']);
        $long = 'https://b.example/' . str_repeat('x', 300);
        self::q("UPDATE 202_rotator_rules_redirects SET redirect_url = '$long', name = LEFT('URL: <a href=$long>link</a>', 255) WHERE id = " . $t['to'][self::B]);
        self::assertSame(substr($long, 0, 80), self::read($t)['send_to_winner']['winner'], 'stored cut at 255');
        self::q("UPDATE 202_rotator_rules_redirects SET name = 'Offer <b>' WHERE id = " . $t['to'][self::B]);
        self::assertSame('Offer <b>', self::read($t)['send_to_winner']['winner'], 'a name someone gave it is kept');
    }

    public function testAnotherAccountsRotatorIsNotFound(): void
    {
        $t = self::wonByB(user: self::OTHER);
        $shown = self::shown(self::read($t, [], self::OTHER));
        $before = self::weights($t['rule']);
        foreach ([
            fn () => self::send($t, $shown),
            fn () => (new RotatorsController(self::$db, self::USER))->sendRuleTo($t['rotator'], $t['rule'], $shown['winner'], static fn () => null),
        ] as $act) {
            try {
                $act();
                self::fail('another account\'s rule was found');
            } catch (NotFoundException) {
                self::assertSame($before, self::weights($t['rule']));
            }
        }
    }

    public function testAnotherWinnerThanTheOneShownIsRefused(): void
    {
        $t = self::wonByB();
        $shown = self::shown(self::read($t));
        self::assertSame('other_winner', $this->refused($t, ['winner' => $t['to'][self::A]] + $shown));
    }

    public function testTheBodyIsReadStrictly(): void
    {
        $t = self::wonByB();
        $shown = self::shown(self::read($t));
        foreach ([
            'winner' => ['winner' => '12abc'] + $shown,
            'state' => ['winner' => $shown['winner']],
            'confidence' => $shown + ['confidence' => 51],
            'time_from' => $shown + ['time_from' => 'soon'],
        ] as $field => $body) {
            try {
                self::send($t, $body);
                self::fail("$field was taken");
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->getFieldErrors());
            }
        }
        self::assertSame('50', self::weights($t['rule'])[$t['to'][self::A]]);
    }

    /** A reader who picks the confidence, the filter or the control could pick the winner. */
    public function testOnlyTheTestAsEveryoneReadsItOffersAWinner(): void
    {
        $t = self::wonByB();
        foreach ([['confidence' => '51'], ['show' => 'all'], ['control' => (string) $t['to'][self::B]], ['period' => 'last30']] as $params) {
            $offer = self::read($t, $params)['send_to_winner'];
            self::assertFalse($offer['available']);
            self::assertStringContainsString('without ' . array_key_first($params), $offer['reason']);
        }
        $from = (string) (time() - 30 * 86400);
        $data = self::read($t, ['time_from' => $from]);
        self::assertTrue($data['send_to_winner']['available']);
        self::send($t, self::shown($data) + ['time_from' => $from]);
        self::assertSame('100', self::weights($t['rule'])[$t['to'][self::B]]);
    }

    public function testProfitPerVisitorIsRevenueLessCost(): void
    {
        $data = self::read(self::wonByB(costB: 0.3));
        // A: (1000 - 400) / 2000; B: (2000 - 600) / 2000.
        self::assertSame([0.3, 0.7, null], array_column($data['versions'], 'profit_per_visitor'));
        self::assertEqualsWithDelta(400.0, $data['versions'][0]['cost'], 0.001);
        self::assertSame(['USD', 'b.example', 0.4, null], [$data['profit']['currency'], $data['profit']['leader'], $data['profit']['ahead_by'], $data['profit']['note']]);
        self::assertStringContainsString('Only the conversion rate is tested for certainty', $data['profit']['summary']);
    }

    public function testAnArmWithNoCostHasNoProfitAndNoLeader(): void
    {
        $t = self::wonByB(costA: 0.0);
        $data = self::read($t);
        self::assertSame([null, 0.8], array_slice(array_column($data['versions'], 'profit_per_visitor'), 0, 2));
        self::assertNull($data['versions'][0]['cost'], 'an unrecorded cost is not 0');
        self::assertNull($data['profit']['leader']);
        self::assertStringContainsString('2,000 of 2,000 visitors of a.example have no cost recorded', $data['profit']['note']);
        self::assertTrue($data['send_to_winner']['available'], 'the conversion rate is certain all the same');
    }

    /** A tracker that pays per action costs nothing until its click converts, and that is known. */
    public function testAnUnconvertedPayPerActionClickCostsNothing(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        self::clicks($t, self::A, 50, 0, 0.0, 0.0);
        self::clicks($t, self::B, 50, 0, 0.0, 0.0);
        self::q('INSERT INTO 202_cpa_trackers (click_id, tracker_id_public) SELECT click_id, 1 FROM 202_dataengine WHERE user_id = ' . self::USER);
        self::assertSame([0.0, 0.0], array_column(self::read($t)['versions'], 'cost'));
        // Converted, and still no cost: nothing recorded what the action cost.
        self::q('UPDATE 202_dataengine SET leads = 1 WHERE click_id = 573000001');
        self::assertSame([null, 0.0], array_column(self::read($t)['versions'], 'cost'));
    }

    public function testRevenueInTwoCurrenciesHasNoProfit(): void
    {
        $t = self::wonByB(currencyB: 'EUR');
        $data = self::read($t);
        self::assertSame([null, null, null], array_column($data['versions'], 'profit_per_visitor'));
        self::assertSame([null, null], [$data['profit']['currency'], $data['profit']['leader']]);
        self::assertStringContainsString('not in one currency', $data['profit']['note']);
    }

    public function testRevenueInAnotherCurrencyThanTheCostsHasNoProfit(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        self::clicks($t, self::A, 100, 10, 10.0, 0.2, 'EUR');
        self::clicks($t, self::B, 100, 20, 10.0, 0.2, 'EUR');
        $data = self::read($t);
        self::assertSame('EUR', $data['currency']);
        self::assertSame([null, null], array_column($data['versions'], 'profit_per_visitor'));
        self::assertStringContainsString('revenue is in EUR and the costs are in USD', $data['profit']['note']);
    }

    public function testCostsFromBeforeACurrencyChangeHaveNoProfit(): void
    {
        $t = self::wonByB();
        $change = static fn (int $at): array => ['user_id' => self::USER, 'changed_at' => $at, 'from_currency' => 'EUR', 'to_currency' => 'USD', 'kind' => 'change'];
        self::row('202_currency_changes', $change(time() - 60 * 86400));
        self::assertSame('b.example', self::read($t)['profit']['leader'], 'a change before the first click changes nothing');
        self::row('202_currency_changes', $change(time() - 5 * 86400));
        $data = self::read($t);
        self::assertSame([null, null, null], array_column($data['versions'], 'cost'));
        self::assertStringContainsString('currency changed while this test ran', $data['profit']['note']);
    }

    /** The certain call is the conversion rate's; money that says otherwise is the person's to weigh. */
    public function testTheConversionWinnerIsNotOfferedWhenAnotherEarnsMore(): void
    {
        $t = self::wonByB(payoutA: 40.0);
        $data = self::read($t);
        self::assertSame(['winner', 'b.example', 'a.example'], [$data['analysis']['verdict']['kind'], $data['analysis']['verdict']['best'], $data['profit']['leader']]);
        self::assertFalse($data['send_to_winner']['available']);
        self::assertStringContainsString('a.example has the better profit per visitor', $data['send_to_winner']['reason']);
        self::assertSame('earnings', $this->refused($t, ['winner' => $t['to'][self::B], 'state' => $data['send_to_winner']['state']]));

        self::q('UPDATE 202_dataengine SET cost = 0 WHERE user_id = ' . self::USER);
        $unknown = self::read($t);
        self::assertNull($unknown['profit']['leader']);
        self::assertStringContainsString('a.example has earned more revenue per visitor', $unknown['send_to_winner']['reason'], 'revenue decides where profit is not known');
    }

    public function testAWinnerWithNowhereToGoIsNotOffered(): void
    {
        $t = self::wonByB();
        self::q('UPDATE 202_rotator_rules_redirects SET redirect_url = NULL, redirect_campaign = 999999991 WHERE id = ' . $t['to'][self::B]);
        $offer = self::read($t)['send_to_winner'];
        self::assertFalse($offer['available']);
        self::assertSame('destination_gone', $offer['reason_code']);
        self::assertStringContainsString('no campaign, landing page or URL of this account', $offer['reason']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function removals(): iterable
    {
        yield 'a campaign' => ['redirect_campaign', "INSERT INTO 202_aff_campaigns SET user_id = " . self::USER . ", aff_campaign_name = 'gone', aff_campaign_url = 'https://o.example/',"
            . ' aff_campaign_payout = 1, aff_campaign_foreign_payout = 1, aff_network_id = 0, aff_campaign_time = 0, aff_campaign_deleted = %d', 'its campaign was removed in Setup'];
        yield 'a landing page' => ['redirect_lp', "INSERT INTO 202_landing_pages SET user_id = " . self::USER . ", aff_campaign_id = 0, landing_page_nickname = 'gone',"
            . " landing_page_url = 'https://lp.example/', landing_page_time = 0, landing_page_deleted = %d", 'its landing page was removed in Setup'];
    }

    /**
     * The redirect goes on sending visitors there, so a running split does not stop; everyone is not sent there.
     *
     * @dataProvider removals
     */
    public function testAWinnerRemovedInSetupIsNotOffered(string $column, string $sql, string $said): void
    {
        foreach ([0, 1] as $deleted) {
            $t = self::wonByB();
            self::q("UPDATE 202_rotator_rules_redirects SET redirect_url = NULL, $column = " . self::insert(sprintf($sql, $deleted)) . ' WHERE id = ' . $t['to'][self::B]);
            $offer = self::read($t)['send_to_winner'];
            self::assertSame($deleted === 0, $offer['available'], (string) json_encode($offer));
            if ($deleted === 1) {
                self::assertSame('destination_gone', $offer['reason_code']);
                self::assertStringContainsString($said, $offer['reason']);
                self::assertSame('destination_gone', $this->refused($t, ['winner' => $t['to'][self::B], 'state' => $offer['state']]));
            }
        }
    }

    /** What the versions earned cannot be compared: that is not "nobody is ahead". */
    public function testNothingIsOfferedWhenNeitherProfitNorRevenueCanBeCompared(): void
    {
        $t = self::wonByB(payoutA: 200.0, currencyB: 'EUR');
        $data = self::read($t);
        self::assertSame(['winner', null, null], [$data['analysis']['verdict']['kind'], $data['currency'], $data['profit']['leader']]);
        $offer = $data['send_to_winner'];
        self::assertSame([false, null, 'earnings'], [$offer['available'], $offer['winner_id'], $offer['reason_code']]);
        self::assertStringContainsString('neither profit nor revenue per visitor can be compared', $offer['reason']);
        self::assertStringContainsString($data['revenue_note'], $offer['reason']);
        self::assertSame('earnings', $this->refused($t, ['winner' => $t['to'][self::B], 'state' => $offer['state']]));
    }

    public function testNoCertaintyWhereTheTestDoesNotGiveIt(): void
    {
        // Visitors did not split as the weights say.
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        self::clicks($t, self::A, 1400, 70, 10.0, 0.2);
        self::clicks($t, self::B, 2600, 260, 10.0, 0.2);
        $data = self::read($t);
        self::assertSame('srm', $data['analysis']['verdict']['kind']);
        self::assertSame([false, 'not_certain'], [$data['send_to_winner']['available'], $data['send_to_winner']['reason_code']]);
        self::assertStringContainsString('did not split as the weights say', $data['send_to_winner']['reason']);

        // Two versions beat the first and nothing says which of them is best.
        $t = self::splitRule(self::USER, [self::A => 34, self::B => 33, self::C => 33]);
        self::clicks($t, self::A, 2040, 100, 10.0, 0.2);
        self::clicks($t, self::B, 1980, 200, 10.0, 0.2);
        self::clicks($t, self::C, 1980, 198, 10.0, 0.2);
        $data = self::read($t);
        self::assertSame('beats_control', $data['analysis']['verdict']['kind']);
        self::assertSame([false, 'not_certain'], [$data['send_to_winner']['available'], $data['send_to_winner']['reason_code']]);
        self::assertSame('not_certain', $this->refused($t, ['winner' => $t['to'][self::B], 'state' => $data['send_to_winner']['state']]));
    }

    public function testARuleSwitchedOffOffersNothing(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50], 0);
        self::clicks($t, self::A, 2000, 100, 10.0, 0.2);
        self::clicks($t, self::B, 2000, 200, 10.0, 0.2);
        $data = self::read($t);
        self::assertSame('winner', $data['analysis']['verdict']['kind']);
        self::assertSame([false, 'switched_off'], [$data['send_to_winner']['available'], $data['send_to_winner']['reason_code']]);
        self::assertSame('switched_off', $this->refused($t, ['winner' => $t['to'][self::B], 'state' => $data['send_to_winner']['state']]));

        // Off with one version left: nobody goes there, so it is not "already".
        self::q("UPDATE 202_rotator_rules_redirects SET weight = '0' WHERE id = " . $t['to'][self::A]);
        self::assertSame('switched_off', $this->refused($t, ['winner' => $t['to'][self::B], 'state' => self::read($t)['send_to_winner']['state']]));
    }

    /** The split read for the state and the one its clicks were counted by are two reads. */
    public function testAnEditBetweenTheTwoReadsOffersNothing(): void
    {
        $t = self::wonByB();
        $tests = new SplitTestsController(self::$db, self::USER);
        $data = self::read($t);
        $versions = $tests->rotatorRuleVersions($t['rotator'], $t['rule'], [])['versions'];
        $winner = $tests->rotatorRuleWinner($t['rotator'], $t['rule']);
        self::assertTrue($winner->offer($data, $versions, [], [])['available']);
        $reweighed = $versions;
        $reweighed[0]['weight'] = 49;
        foreach ([[$data, $reweighed], [['split_set_at' => $data['split_set_at'] + 1] + $data, $versions]] as [$answer, $read]) {
            $offer = $winner->offer($answer, $read, [], []);
            self::assertSame([false, 'changed'], [$offer['available'], $offer['reason_code']]);
        }
    }

    private static function spend(string $ad, int $at, string $spend, string $currency): void
    {
        self::row('202_spend_ledger', ['user_id' => self::USER, 'platform' => 'other_ads', 'account_ref' => 'swf', 'ad_ref' => $ad,
            'hour_start' => intdiv($at, 3600) * 3600, 'spend' => $spend, 'currency' => $currency, 'created_at' => 0, 'updated_at' => 0]);
    }

    /** A click whose own CPC is 0 has a cost where the spend ledger has its ad and hour. */
    public function testACostTheSpendLedgerHasIsRecorded(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        self::clicks($t, self::A, 10, 1, 10.0, 0.0);
        self::clicks($t, self::B, 10, 2, 10.0, 0.0);
        self::assertSame([null, null], array_column(self::read($t)['versions'], 'cost'));
        $at = intdiv(time() - 5 * 86400, 3600) * 3600;
        self::row('202_ppc_networks', ['ppc_network_id' => 573001, 'user_id' => self::USER, 'ppc_network_name' => 'swf', 'ppc_network_time' => 0]);
        self::row('202_ppc_network_variables', ['ppc_variable_id' => 573001, 'ppc_network_id' => 573001, 'name' => 'ad_id', 'parameter' => 'ad_id', 'placeholder' => '{ad}']);
        self::row('202_custom_variables', ['custom_variable_id' => 573001, 'ppc_variable_id' => 573001, 'variable' => 'ad_x']);
        self::row('202_variable_sets2', ['variable_set_id' => 573001, 'variables' => '573001']);
        self::q("UPDATE 202_dataengine SET click_time = $at + 60, ppc_network_id = 573001, variable_set_id = '573001' WHERE user_id = " . self::USER);
        self::spend('ad_x', $at, '5.00', 'USD');
        $data = self::read($t);
        self::assertEqualsWithDelta([2.5, 2.5], array_column($data['versions'], 'cost'), 0.0001, 'the hour\'s 5.00 over its 20 clicks');
        self::assertSame(['b.example', null], [$data['profit']['leader'], $data['profit']['note']]);

        // The connection's character set is the server's default, which need not be utf8mb4.
        $before = (string) self::$db->query('SELECT @@character_set_connection')->fetch_row()[0];
        try {
            foreach (['latin1', 'utf8mb3', 'utf8mb4'] as $charset) {
                self::q("SET NAMES $charset");
                $again = self::read($t);
                self::assertSame($data['versions'], $again['versions'], $charset);
                self::assertSame($data['profit'], $again['profit'], $charset);
            }
        } finally {
            self::q("SET NAMES $before");
        }
    }

    public function testSpendInAnotherCurrencyHasNoProfit(): void
    {
        $t = self::wonByB();
        self::spend('ad_x', time() - 5 * 86400, '1.00', 'USD');
        self::assertSame('b.example', self::read($t)['profit']['leader']);
        self::spend('ad_y', time() - 5 * 86400, '1.00', 'EUR');
        $data = self::read($t);
        self::assertSame([null, null, null], array_column($data['versions'], 'cost'));
        self::assertStringContainsString('some ad spend in this time is recorded in another currency than USD', $data['profit']['note']);
    }

    public function testAnAccountWithNoCurrencyHasNoProfit(): void
    {
        $t = self::wonByB();
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::USER);
        $data = self::read($t);
        self::assertSame([null, null, null], array_column($data['versions'], 'profit_per_visitor'));
        self::assertStringContainsString('this account has no currency recorded', $data['profit']['note']);
    }

    /** RowCurrency::inForceAt(): before the history begins the currency is a guess until the owner says it. */
    public function testCostsFromBeforeTheCurrencyHistoryAreNotKnownUntilTheOwnerSaysIt(): void
    {
        $t = self::wonByB();
        $at = time() - 5 * 86400;
        self::row('202_currency_changes', ['user_id' => self::USER, 'changed_at' => $at, 'from_currency' => 'USD', 'to_currency' => 'USD', 'kind' => 'upgrade']);
        $data = self::read($t);
        self::assertSame([null, null, null], array_column($data['versions'], 'cost'));
        self::assertStringContainsString('currency was not recorded when this test\'s first visitors came', $data['profit']['note']);

        RowCurrency::recordBefore(new Connection(self::$db), self::USER, 'USD', $at + 100);
        self::assertSame('b.example', self::read($t)['profit']['leader'], 'the owner said it was USD');
        RowCurrency::recordBefore(new Connection(self::$db), self::USER, 'EUR', $at + 100);
        self::assertStringContainsString('currency changed while this test ran', self::read($t)['profit']['note']);
    }

    /** A version at weight 0 can have visitors from before the test's first, whose cost is in another currency. */
    public function testAnOldVersionsCostFromBeforeACurrencyChangeIsNotKnown(): void
    {
        $t = self::wonByB();
        self::clicks($t, self::C, 40, 2, 10.0, 0.2);
        self::q('UPDATE 202_dataengine SET click_time = click_time - 8 * 86400 WHERE rule_redirect_id = ' . $t['to'][self::C]);
        self::assertSame(0.3, self::read($t)['versions'][2]['profit_per_visitor']);
        self::row('202_currency_changes', ['user_id' => self::USER, 'changed_at' => time() - 25 * 86400, 'from_currency' => 'EUR', 'to_currency' => 'USD', 'kind' => 'change']);
        $data = self::read($t);
        self::assertSame([null, null], [$data['versions'][2]['cost'], $data['versions'][2]['profit_per_visitor']]);
        self::assertSame('b.example', $data['profit']['leader'], 'the versions under test came after the change');
    }

    public function testARoleWithoutCampaignDataSeesNoCostOrProfit(): void
    {
        $t = self::wonByB();
        $seen = SplitTestsController::asSeenBy(['data' => self::read($t)], false)['data'];
        self::assertSame([null, null, null], array_column($seen['versions'], 'cost'));
        self::assertSame([null, null, null], array_column($seen['versions'], 'profit_per_visitor'));
        self::assertSame([null, null, null], [$seen['profit']['currency'], $seen['profit']['leader'], $seen['profit']['ahead_by']]);
        self::assertTrue($seen['send_to_winner']['available']);

        // A refusal over what the versions earned names no version that earned more, in the answer or in the write's refusal.
        $behind = self::wonByB(payoutA: 40.0);
        $mixed = self::wonByB(currencyB: 'EUR');
        $said = [];
        foreach ([$behind, $mixed] as $t) {
            $data = self::read($t);
            $said[] = $masked = SplitTestsController::asSeenBy(['data' => $data], false)['data']['send_to_winner'];
            self::assertSame('earnings', $masked['reason_code']);
            self::assertStringNotContainsString('a.example', $masked['reason']);
            self::assertNotSame($data['send_to_winner']['reason'], $masked['reason']);
            try {
                (new SplitTestWinnerController(self::$db, self::USER))->rotatorRule($t['rotator'], $t['rule'],
                    ['winner' => $t['to'][self::B], 'state' => $masked['state']], false, false);
                self::fail('sent to a version that is not offered');
            } catch (ConflictException $e) {
                self::assertSame('Nothing was changed. ' . $masked['reason'], $e->getMessage());
            }
            // Told in full to a role that sees figures, and kept as the other reads it.
            try {
                self::send($t, ['winner' => $t['to'][self::B], 'state' => $masked['state']]);
                self::fail('sent to a version that is not offered');
            } catch (ConflictException $e) {
                self::assertSame('Nothing was changed. ' . $data['send_to_winner']['reason'], $e->getMessage());
                self::assertSame('Nothing was changed. ' . $masked['reason'], HttpException::forRecord($e));
            }
        }
        self::assertSame($said[0]['reason'], $said[1]['reason'], 'behind and not known read alike');

        // What it answers of the result is what that role's split test says of it: here with another chance.
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        self::clicks($t, self::A, 2000, 100, 10.0, 0.2);
        self::clicks($t, self::B, 2000, 165, 10.0, 0.2);
        $data = self::read($t);
        $body = self::shown($data);
        $act = new SplitTestWinnerController(self::$db, self::USER);
        $told = array_map(static fn (bool $figures): string => $act->rotatorRule($t['rotator'], $t['rule'], $body, true, $figures)['data']['result'], [true, false]);
        self::assertSame($data['analysis']['verdict']['summary'], $told[0]);
        self::assertSame(SplitTestsController::asSeenBy(['data' => $data], false)['data']['analysis']['verdict']['summary'], $told[1]);
        self::assertNotSame($told[0], $told[1], 'the full sentence says more than the role may read');
    }

    /** @return int the page's id */
    private static function pageWonByB(): int
    {
        $page = self::insert('INSERT INTO 202_landing_pages SET user_id = ' . self::USER . ", aff_campaign_id = 0, landing_page_nickname = 'swf page',"
            . " landing_page_url = 'https://lp.example/', landing_page_time = 0");
        self::row('202_landing_page_split_tests', [
            'landing_page_id' => $page, 'user_id' => self::USER, 'split_status' => 1, 'split_overwrite_c4' => 1,
            'split_variants' => '[{"name":"swf-A","weight":5},{"name":"swf-b","weight":5}]', 'split_updated_at' => time() - 30 * 86400,
        ]);
        foreach (['swf-a' => 100, 'swf-b' => 200] as $c4 => $sales) {
            $id = self::insert('INSERT INTO 202_tracking_c4 SET c4 = ' . self::str($c4));
            self::arm(self::USER, ['landing_page_id' => $page, 'c4_id' => $id], 2000, $sales, 10.0, 0.2);
        }

        return $page;
    }

    public function testALandingPagesVisitorsAllGetTheWinner(): void
    {
        $page = self::pageWonByB();
        $tests = new SplitTestsController(self::$db, self::USER);
        $act = new SplitTestWinnerController(self::$db, self::USER);
        $store = new LandingPageSplitTest(new Connection(self::$db));
        $offer = $tests->landingPage($page, [])['data']['send_to_winner'];
        self::assertSame(['swf-b', true], [$offer['winner'], $offer['available']]);
        self::assertArrayNotHasKey('winner_id', $offer);
        $body = ['winner' => 'swf-b', 'state' => $offer['state']];

        $before = $store->load(self::USER, $page);
        self::assertTrue($act->landingPage($page, $body, true, true)['data']['dry_run']);
        self::assertSame($before, $store->load(self::USER, $page));

        // Off and on again, in between: the split is not the one shown until it is back.
        $store->save(self::USER, $page, ['status' => 0] + $before);
        try {
            $act->landingPage($page, $body, false, true);
            self::fail('an edited split was written over');
        } catch (ConflictException $e) {
            self::assertSame('split_changed', $e->getDetails()['reason']);
        }
        $store->save(self::USER, $page, $before);

        // The weights set another way and back: the visitors counted are others.
        self::q('UPDATE 202_landing_page_split_tests SET split_updated_at = split_updated_at + 86400 WHERE landing_page_id = ' . $page);
        self::assertTrue($tests->landingPage($page, [])['data']['send_to_winner']['available']);
        try {
            $act->landingPage($page, $body, false, true);
            self::fail('results counted from another day were taken for the ones shown');
        } catch (ConflictException $e) {
            self::assertSame('split_changed', $e->getDetails()['reason']);
        }
        self::q('UPDATE 202_landing_page_split_tests SET split_updated_at = split_updated_at - 86400 WHERE landing_page_id = ' . $page);

        // Removed in Setup after the result was read.
        self::q('UPDATE 202_landing_pages SET landing_page_deleted = 1 WHERE landing_page_id = ' . $page);
        self::assertFalse($store->sendAllTo(self::USER, $page, 'swf-b', 100, static fn () => null));
        self::q('UPDATE 202_landing_pages SET landing_page_deleted = 0 WHERE landing_page_id = ' . $page);
        self::assertSame($before, $store->load(self::USER, $page));

        $sent = $act->landingPage($page, $body, false, true)['data'];
        self::assertSame([['name' => 'swf-A', 'from' => 5, 'to' => 0], ['name' => 'swf-b', 'from' => 5, 'to' => 100]], $sent['weights']);
        self::assertStringContainsString('Every visitor of swf page now goes to swf-b.', $sent['message']);
        $setAt = $store->variantsSetAt(self::USER, $page);
        self::assertEqualsWithDelta(time(), $setAt, 60, 'the results count from here');
        $again = $act->landingPage($page, ['winner' => 'SWF-B'] + $body, false, true)['data'];
        self::assertSame([false, 'swf-b', null], [$again['changed'], $again['winner'], $again['result']]);
        self::assertArrayNotHasKey('winner_id', $again);
        self::assertSame($setAt, $store->variantsSetAt(self::USER, $page));
        $after = $store->load(self::USER, $page);
        self::assertSame(['status' => 1, 'overwrite_c4' => 1, 'variants' => [['name' => 'swf-A', 'weight' => 0], ['name' => 'swf-b', 'weight' => 100]]], $after);
        self::assertSame([['name' => 'swf-b', 'weight' => 100]], LandingPageSplitTest::forScript($after)['variants'], 'the page shows one variant');

        try {
            (new SplitTestWinnerController(self::$db, self::OTHER))->landingPage($page, $body, false, true);
            self::fail('another account\'s page was found');
        } catch (NotFoundException) {
            self::assertFalse($store->sendAllTo(self::OTHER, $page, 'swf-A', 100, static fn () => null));
            self::assertSame($after, $store->load(self::USER, $page));
        }
    }
}
