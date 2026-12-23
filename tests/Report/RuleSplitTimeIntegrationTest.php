<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\PriceTestsController;
use Api\V3\Controllers\RotatorsController;
use Api\V3\Controllers\SplitTestsController;
use Api\V3\Controllers\SplitTestWinnerController;
use Api\V3\Controllers\TestPlansController;
use Api\V3\Exception\ConflictException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Rotator\RuleSplitTime;

/**
 * A redirector rule keeps when its split was last set (RuleSplitTime): every
 * write of the rule through RotatorsController moves it when the split
 * changed and leaves it when it did not, and every answer read from the
 * rule's clicks counts from it. Setup › Redirector's save is
 * setDefaultAndRules(); the CLI's clone and import are the API's create and
 * createRule.
 *
 * @group integration
 */
final class RuleSplitTimeIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use SeedsSplitTests;

    private const USER = 5741;
    private const A = 'https://a.example/';
    private const B = 'https://b.example/';

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::removeSplitTests(self::USER);
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::removeSplitTests(self::USER);
        self::$nextClick = 575000000;
        self::user(self::USER);
        self::row('202_users_pref', ['user_id' => self::USER, 'user_account_currency' => 'USD']);
    }

    private static function rotators(): RotatorsController
    {
        return new RotatorsController(self::$db, self::USER);
    }

    /** @param array{rotator: int, rule: int} $t */
    private static function setAt(array $t): ?int
    {
        return RuleSplitTime::of(new Connection(self::$db), $t['rotator'], $t['rule']);
    }

    /** @return array<string, mixed> the rule as GET answers it, which a client edits and sends back */
    private static function rule(array $t): array
    {
        return self::rotators()->get($t['rotator'])['data']['rules'][0];
    }

    /** Each way a stored rule is written, handed the rule as it should be. */
    private static function writers(array $t): array
    {
        return [
            'PUT /rotators/{id}/rules/{ruleId}' => static fn (array $rule) => self::rotators()->updateRule($t['rotator'], $t['rule'], $rule),
            'PUT /rotators/{id}/rules' => static fn (array $rule) => self::rotators()->setRules($t['rotator'], ['rules' => [$rule]], false, static fn (): bool => true),
            'Setup › Redirector\'s save' => static fn (array $rule) => self::rotators()->setDefaultAndRules($t['rotator'],
                ['default_url' => 'https://default.example/', 'rules' => [$rule]], static fn (): bool => true),
        ];
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, bool}> */
    public static function edits(): iterable
    {
        yield 'nothing' => [static fn (array $r): array => $r, false];
        yield 'the rule\'s name' => [static fn (array $r): array => ['rule_name' => 'renamed'] + $r, false];
        yield 'a destination\'s name' => [static fn (array $r): array => array_replace_recursive($r, ['redirects' => [['name' => 'renamed']]]), false];
        yield 'the split test switch, which the redirects do not read' => [static fn (array $r): array => ['splittest' => 0] + $r, false];
        yield 'the order the destinations are sent in' => [static fn (array $r): array => ['redirects' => array_reverse($r['redirects'])] + $r, false];
        yield 'a weight' => [static fn (array $r): array => array_replace_recursive($r, ['redirects' => [['weight' => 49]]]), true];
        yield 'a destination\'s URL' => [static fn (array $r): array => array_replace_recursive($r, ['redirects' => [1 => ['redirect_url' => 'https://new.example/']]]), true];
        yield 'the same URL as a new destination' => [static function (array $r): array {
            unset($r['redirects'][1]['id']);

            return $r;
        }, true];
        yield 'one more destination' => [static fn (array $r): array => ['redirects' => [...$r['redirects'], ['redirect_url' => 'https://c.example/', 'weight' => 0, 'name' => 'c']]] + $r, true];
        yield 'a criterion' => [static fn (array $r): array => array_replace_recursive($r, ['criteria' => [['value' => 'Canada(CA)']]]), true];
        yield 'one more criterion' => [static fn (array $r): array => ['criteria' => [...$r['criteria'], ['type' => 'device', 'statement' => 'is', 'value' => 'Mobile']]] + $r, true];
        yield 'the switch' => [static fn (array $r): array => ['status' => 0] + $r, true];
    }

    /**
     * @dataProvider edits
     * @param callable(array<string, mixed>): array<string, mixed> $edit
     */
    public function testEveryWriterSetsTheTimeWhenTheSplitChangedAndOnlyThen(callable $edit, bool $changes): void
    {
        foreach (['PUT /rotators/{id}/rules/{ruleId}', 'PUT /rotators/{id}/rules', 'Setup › Redirector\'s save'] as $name) {
            foreach ([30, null] as $daysAgo) {
                $t = self::splitRule(self::USER, [self::A => 50, self::B => 50], 1, $daysAgo);
                $before = self::setAt($t);
                $rule = $edit(self::rule($t));
                self::writers($t)[$name]($rule);
                $changes
                    ? self::assertEqualsWithDelta(time(), self::setAt($t), 30, $name)
                    : self::assertSame($before, self::setAt($t), $name);
                // Saved again as it is now.
                self::q("UPDATE 202_rotator_rules SET split_set_at = 1234 WHERE id = {$t['rule']}");
                self::writers($t)[$name](self::rule($t));
                self::assertSame(1234, self::setAt($t), "$name, again with nothing changed");
            }
        }
    }

    /** What the Redirector page's form posts for a row an old install stored in other spellings is the same split. */
    public function testAValueStoredAnotherWayIsNotAChange(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        self::q("UPDATE 202_rotator_rules_redirects SET redirect_campaign = 0, redirect_lp = 0, weight = '050' WHERE rule_id = {$t['rule']}");
        $before = self::setAt($t);
        $rule = self::rule($t);
        $rule['redirects'] = array_map(static fn (array $d): array => ['id' => $d['id'], 'redirect_url' => $d['redirect_url'], 'weight' => 50, 'name' => $d['name']], $rule['redirects']);
        self::rotators()->updateRule($t['rotator'], $t['rule'], ['redirects' => $rule['redirects']]);
        self::assertSame($before, self::setAt($t));
    }

    /** @return iterable<string, array{array<string, string>, bool}> what the row holds, and whether saving it as shown changes who goes where */
    public static function olderSpellings(): iterable
    {
        yield 'a country as its code' => [['type' => 'country', 'value' => 'US,CA'], false];
        yield 'a country\'s name, which matched nobody until it was saved with its code' => [['type' => 'country', 'value' => 'Germany'], true];
        yield 'a device in capitals' => [['type' => 'device', 'value' => 'Mobile'], false];
        yield 'an address in another form' => [['type' => 'ip', 'value' => '2001:DB8::0001, 192.0.2.1'], false];
        yield 'everyone, in small letters' => [['type' => 'country', 'value' => 'all'], false];
        yield 'the European Union in capitals' => [['type' => 'eu', 'value' => 'TRUE'], false];
        yield 'fraud in capitals' => [['type' => 'fraud', 'value' => 'True'], false];
        yield 'the visitor in capitals' => [['type' => 'visitor', 'value' => 'UNIQUE'], false];
    }

    /**
     * @dataProvider olderSpellings
     * @param array<string, string> $stored
     */
    public function testARuleSavedAsShownKeepsItsTimeUnlessItMatchesOthers(array $stored, bool $changes): void
    {
        foreach (['PUT /rotators/{id}/rules/{ruleId}', 'PUT /rotators/{id}/rules', 'Setup › Redirector\'s save'] as $name) {
            foreach ([30, null] as $daysAgo) {
                $t = self::splitRule(self::USER, [self::A . ' ' => 50, self::B => 50], 1, $daysAgo);
                self::q("UPDATE 202_rotator_rules_criteria SET type = '{$stored['type']}', value = '{$stored['value']}' WHERE rule_id = {$t['rule']}");
                $before = self::setAt($t);
                $rule = self::rule($t);
                $rule['redirects'][0]['redirect_url'] = trim((string) $rule['redirects'][0]['redirect_url']);
                self::writers($t)[$name]($rule);
                $changes
                    ? self::assertEqualsWithDelta(time(), self::setAt($t), 30, $name)
                    : self::assertSame($before, self::setAt($t), $name);
            }
        }
    }

    /** Any one of a criterion's values matches, so their order and a repeat say nothing; capitals do where the redirects read them. */
    public function testTheOrderAndTheSpellingOfACriterionsValues(): void
    {
        foreach ([
            ['country', 'United States(US),Canada(CA)', 'Canada(CA),United States(US)', false],
            ['c1', 'red,blue', 'blue,red,blue', false],
            ['eu', 'true,Unknown', 'unknown,TRUE', false],
            ['fraud', 'false', 'FALSE', false],
            ['visitor', 'filtered', 'Filtered', false],
            ['c1', 'red', 'Red', true],
            ['c1', 'red,blue', 'red', true],
            ['visitor', 'filtered', 'unique', true],
        ] as [$type, $stored, $sent, $changes]) {
            $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
            self::q("UPDATE 202_rotator_rules_criteria SET type = '$type', value = '$stored' WHERE rule_id = {$t['rule']}");
            $before = self::setAt($t);
            $rule = self::rule($t);
            $rule['criteria'][0]['value'] = $sent;
            self::rotators()->updateRule($t['rotator'], $t['rule'], $rule);
            $changes
                ? self::assertEqualsWithDelta(time(), self::setAt($t), 30, "$type $stored to $sent")
                : self::assertSame($before, self::setAt($t), "$type $stored to $sent");
        }
    }

    /**
     * The time is the last thing written: a click made while a slow save reads
     * its answer back is still sent by the split before, and must not be
     * counted for the new one. Every read here ends in a later second.
     */
    public function testTheTimeIsTakenAfterTheAnswerIsReadBack(): void
    {
        $slow = new class (self::$db, self::USER) extends RotatorsController {
            public int $readAt = 0;

            public function get(int $id): array
            {
                $answer = parent::get($id);
                usleep(1_100_000);
                $this->readAt = time();

                return $answer;
            }
        };
        $weights = static fn (array $rule): array => array_replace_recursive($rule, ['redirects' => [['weight' => 20]]]);
        foreach ([
            'PUT /rotators/{id}/rules/{ruleId}' => static fn (array $t, array $rule) => $slow->updateRule($t['rotator'], $t['rule'], $rule),
            'PUT /rotators/{id}/rules' => static fn (array $t, array $rule) => $slow->setRules($t['rotator'], ['rules' => [$rule]], false, static fn (): bool => true),
            'Setup › Redirector\'s save' => static fn (array $t, array $rule) => $slow->setDefaultAndRules($t['rotator'],
                ['default_url' => 'https://default.example/', 'rules' => [$rule]], static fn (): bool => true),
            'POST /rotators/{id}/rules' => static fn (array $t, array $rule) => $slow->createRule($t['rotator'], ['rule_name' => 'added',
                'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => 'ALL']], 'redirects' => [['redirect_url' => self::A, 'weight' => 100]]]),
        ] as $name => $write) {
            $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
            $write($t, $weights(self::rule($t)));
            $setAt = (int) self::$db->query("SELECT MAX(split_set_at) FROM 202_rotator_rules WHERE rotator_id = {$t['rotator']}")->fetch_row()[0];
            self::assertGreaterThan(0, $slow->readAt);
            self::assertGreaterThanOrEqual($slow->readAt, $setAt, $name);
        }
    }

    /** The destination keeps its id and has no URL of its own. */
    public function testAnotherCampaignOrLandingPageUnderTheSameDestinationSetsTheTime(): void
    {
        $new = [
            'redirect_campaign' => static fn (): int => self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER . ", aff_campaign_name = 'c', aff_campaign_url = 'https://o.example/',"
                . ' aff_campaign_payout = 1, aff_campaign_foreign_payout = 1, aff_network_id = 0, aff_campaign_time = 0'),
            'redirect_lp' => static fn (): int => self::insert('INSERT INTO 202_landing_pages SET user_id = ' . self::USER . ", aff_campaign_id = 0, landing_page_nickname = 'p',"
                . " landing_page_url = 'https://lp.example/', landing_page_time = 0"),
        ];
        foreach ($new as $column => $make) {
            foreach (['PUT /rotators/{id}/rules/{ruleId}', 'PUT /rotators/{id}/rules', 'Setup › Redirector\'s save'] as $name) {
                $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
                self::q("UPDATE 202_rotator_rules_redirects SET redirect_url = NULL, $column = " . $make() . ' WHERE id = ' . $t['to'][self::A]);
                $before = self::setAt($t);
                $rule = self::rule($t);
                self::writers($t)[$name]($rule);
                self::assertSame($before, self::setAt($t), "$name, $column as it was");
                $rule['redirects'][0][$column] = $make();
                self::writers($t)[$name]($rule);
                self::assertEqualsWithDelta(time(), self::setAt($t), 30, "$name, another $column");
            }
        }
    }

    public function testANewRuleIsSetNow(): void
    {
        $rule = ['rule_name' => 'new', 'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => 'ALL']],
            'redirects' => [['redirect_url' => self::A, 'weight' => 50], ['redirect_url' => self::B, 'weight' => 50]]];
        $id = (int) self::rotators()->create(['name' => 'swf new', 'default_url' => 'https://default.example/', 'rules' => [$rule]])['data']['id'];
        self::rotators()->createRule($id, ['rule_name' => 'second'] + $rule);
        $held = self::rotators()->get($id)['data']['rules'];
        self::rotators()->setRules($id, ['rules' => [...$held, ['rule_name' => 'third'] + $rule]], false, static fn (): bool => true);
        $rules = self::$db->query("SELECT rule_name, split_set_at FROM 202_rotator_rules WHERE rotator_id = $id ORDER BY position")->fetch_all(MYSQLI_ASSOC);
        self::assertSame(['new', 'second', 'third'], array_column($rules, 'rule_name'));
        foreach ($rules as $row) {
            self::assertEqualsWithDelta(time(), (int) $row['split_set_at'], 30, $row['rule_name']);
        }
    }

    /** One rule of a set changed; the others keep their time. */
    public function testASetMovesOnlyTheRulesItChanges(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        $other = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = {$t['rotator']}, rule_name = 'other', status = 1, position = 2, split_set_at = 4321");
        self::row('202_rotator_rules_criteria', ['rotator_id' => $t['rotator'], 'rule_id' => $other, 'type' => 'country', 'statement' => 'is', 'value' => 'ALL']);
        self::row('202_rotator_rules_redirects', ['rule_id' => $other, 'redirect_url' => self::A, 'weight' => '100', 'name' => '']);
        $rules = self::rotators()->get($t['rotator'])['data']['rules'];
        $rules[0]['redirects'][0]['weight'] = 10;
        self::rotators()->setRules($t['rotator'], ['rules' => array_reverse($rules)], false, static fn (): bool => true);
        self::assertEqualsWithDelta(time(), self::setAt($t), 30);
        self::assertSame(4321, self::setAt(['rule' => $other] + $t), 'moved in the order, not split another way');
    }

    /** @param array{rotator: int, rule: int, to: array<string, int>} $t */
    private static function clicks(array $t, string $to, int $visitors, int $sales, ?int $at = null): void
    {
        $first = self::$nextClick + 1;
        self::arm(self::USER, ['rotator_id' => $t['rotator'], 'rule_id' => $t['rule'], 'rule_redirect_id' => $t['to'][$to]], $visitors, $sales, 10.0, 0.2);
        if ($at !== null) {
            self::q("UPDATE 202_dataengine SET click_time = $at WHERE click_id BETWEEN $first AND " . self::$nextClick);
        }
    }

    /** @return array<string, mixed> */
    private static function read(array $t, array $params = []): array
    {
        return (new SplitTestsController(self::$db, self::USER))->rotatorRule($t['rotator'], $t['rule'], $params)['data'];
    }

    /** An edited destination keeps its id, and its clicks went somewhere else. */
    public function testAnEditedDestinationDoesNotInheritTheOldOnesResult(): void
    {
        foreach ([self::B => 'the winner', self::A => 'the loser'] as $url => $which) {
            $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
            self::clicks($t, self::A, 2000, 100);
            self::clicks($t, self::B, 2000, 200);
            $was = self::read($t);
            self::assertTrue($was['send_to_winner']['available']);
            $rule = self::rule($t);
            foreach ($rule['redirects'] as $i => $d) {
                if ((int) $d['id'] === $t['to'][$url]) {
                    $rule['redirects'][$i]['redirect_url'] = 'https://brand-new.example/';
                }
            }
            self::rotators()->updateRule($t['rotator'], $t['rule'], ['redirects' => $rule['redirects']]);
            $now = self::read($t);
            self::assertSame([0, 0], array_column($now['versions'], 'visitors'), "$which edited");
            self::assertSame(self::setAt($t) + 1, $now['counted_from']);
            self::assertFalse($now['send_to_winner']['available']);
            try {
                (new SplitTestWinnerController(self::$db, self::USER))->rotatorRule($t['rotator'], $t['rule'],
                    ['winner' => $t['to'][self::B], 'state' => $was['send_to_winner']['state']], false, true);
                self::fail('sent to a destination nobody has visited');
            } catch (ConflictException $e) {
                self::assertSame('split_changed', $e->getDetails()['reason']);
            }
        }
    }

    /**
     * Two identical versions, first 70/30 in good days and then 30/70 in bad
     * ones: put together, the first converts far better.
     */
    public function testAWeightChangeDoesNotMakeAWinner(): void
    {
        $day = static fn (int $ago): int => time() - $ago * 86400;
        foreach ([null, 10] as $setDaysAgo) {
            $t = self::splitRule(self::USER, [self::A => 50, self::B => 50], 1, $setDaysAgo);
            foreach ([[3500, 1500, 0.08, 15], [1500, 3500, 0.04, 5]] as [$a, $b, $rate, $ago]) {
                self::clicks($t, self::A, $a, (int) round($a * $rate), $day($ago));
                self::clicks($t, self::B, $b, (int) round($b * $rate), $day($ago));
            }
            $data = self::read($t);
            $offer = $data['send_to_winner'];
            self::assertFalse($offer['available']);
            if ($setDaysAgo === null) {
                self::assertSame(['control', null, null], [$data['analysis']['verdict']['kind'], $data['counted_from'], $data['split_set_at']],
                    'a rule from before the time was kept reads as it did');
                self::assertSame('split_time_unknown', $offer['reason_code']);
                self::assertStringContainsString('may mix visitors that were split another way', $offer['reason']);
                try {
                    (new SplitTestWinnerController(self::$db, self::USER))->rotatorRule($t['rotator'], $t['rule'],
                        ['winner' => $t['to'][self::A], 'state' => $offer['state']], false, true);
                    self::fail('sent to a winner no split had');
                } catch (ConflictException $e) {
                    self::assertStringContainsString('Name the day to count from', $e->getMessage());
                }
            } else {
                self::assertSame([1500, 3500], array_column($data['versions'], 'visitors'));
            }
        }
    }

    /** NULL: nobody is offered until the reader says from when, and that is taken. */
    public function testTheReaderMayNameTheDayARulesSplitWasSet(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50], 1, null);
        self::clicks($t, self::A, 2000, 100);
        self::clicks($t, self::B, 2000, 200);
        self::assertFalse(self::read($t)['send_to_winner']['available']);
        self::assertFalse(self::read($t, ['time_from' => ''])['send_to_winner']['available'], 'an empty day is no day');
        $day = gmdate('Y-m-d', time() - 25 * 86400);
        $data = self::read($t, ['time_from' => $day]);
        self::assertSame([null, true], [$data['counted_from'], $data['send_to_winner']['available']]);
        (new SplitTestWinnerController(self::$db, self::USER))->rotatorRule($t['rotator'], $t['rule'],
            ['winner' => $t['to'][self::B], 'state' => $data['send_to_winner']['state'], 'time_from' => $day], false, true);
        self::assertSame([$t['to'][self::A] => '0', $t['to'][self::B] => '100'], self::weights($t['rule']));
        self::assertEqualsWithDelta(time(), self::setAt($t), 30, 'the results count from the change');
    }

    public function testADayBeforeTheRecordedTimeCountsFromTheRecordedTime(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50], 1, 10);
        $setAt = self::setAt($t);
        foreach ([-86400, 0, 1, 3600] as $offset) {
            self::clicks($t, self::A, 5, 1, $setAt + $offset);
        }
        // A click of the same second may have been sent by the split before the change.
        foreach ([[], ['time_from' => gmdate('Y-m-d', $setAt - 5 * 86400)], ['time_from' => (string) $setAt]] as $params) {
            $data = self::read($t, $params);
            self::assertSame([$setAt + 1, 10], [$data['counted_from'], $data['versions'][0]['visitors']]);
        }
        $later = self::read($t, ['time_from' => (string) ($setAt + 2)]);
        self::assertSame([null, 5], [$later['counted_from'], $later['versions'][0]['visitors']]);
    }

    /** The price test and the test plan read the same clicks. */
    public function testThePriceTestAndThePlanCountFromTheSameTime(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50], 1, 10);
        $setAt = self::setAt($t);
        self::clicks($t, self::A, 4000, 400, $setAt - 86400);
        self::clicks($t, self::A, 500, 50, time() - 86400);
        self::clicks($t, self::B, 500, 60, time() - 86400);
        $price = (new PriceTestsController(self::$db, self::USER))->rotatorRule($t['rotator'], $t['rule'], [])['data'];
        self::assertSame([$setAt + 1, [500, 500]], [$price['counted_from'], array_column($price['versions'], 'visitors')]);
        $plan = (new TestPlansController(self::$db, self::USER))->rotatorRule($t['rotator'], $t['rule'], [])['data'];
        self::assertSame([$setAt + 1, [500, 500]], [$plan['measured']['counted_from'], array_column($plan['versions'], 'visitors')]);
        self::assertSame($setAt, (new TestPlansController(self::$db, self::USER))->tests()[0]['weights_set_at']);
    }

    /** Code can be served before the 1.9.82 upgrade adds the column: a save works, and the rule reads as not known. */
    public function testARuleIsReadAndWrittenBeforeTheUpgradeAddsTheColumn(): void
    {
        $t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        self::q('ALTER TABLE 202_rotator_rules DROP COLUMN split_set_at');
        try {
            $rule = self::rule($t);
            $rule['redirects'][0]['weight'] = 20;
            self::rotators()->updateRule($t['rotator'], $t['rule'], $rule);
            self::assertSame('20', self::weights($t['rule'])[$t['to'][self::A]]);
            self::assertNull(self::read($t)['split_set_at']);
        } finally {
            self::q('ALTER TABLE 202_rotator_rules ADD COLUMN split_set_at int(10) unsigned DEFAULT NULL AFTER position');
        }
    }
}
