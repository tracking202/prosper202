<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\RotatorsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Rotator\CountryNames;
use Prosper202\Rotator\Criterion;
use Prosper202\Rotator\RuleOrder;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * A redirector's rule set is written as one unit: what is read back is
 * what was sent, in the order sent, and sending it back changes no row
 * (documentation/invariants/rotator.md, ROTATOR-03, ROTATOR-04 and
 * ROTATOR-12).
 *
 * A criterion's value is a TEXT column. Under the pages' empty sql_mode a
 * value longer than 65,535 bytes was cut there, in the middle of a value,
 * and the save answered as stored: every address of an IP list after the
 * cut was gone. It is refused now.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*).
 *
 * @group integration
 */
final class RotatorRuleSetInvariantsIntegrationTest extends TestCase
{
    private const USER = 5551;

    private static ?\mysqli $db = null;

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
        // The pages' sql_mode (connect.php), under which a long value is cut, not refused.
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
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
        self::$db->query('DELETE rr FROM 202_rotator_rules_redirects rr JOIN 202_rotator_rules r ON r.id = rr.rule_id'
            . " JOIN 202_rotators ro ON ro.id = r.rotator_id WHERE ro.user_id = $u");
        self::$db->query('DELETE c FROM 202_rotator_rules_criteria c'
            . " JOIN 202_rotators ro ON ro.id = c.rotator_id WHERE ro.user_id = $u");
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

    private static function rotator(): int
    {
        return (int) self::rotators()->create(['name' => 'r', 'default_url' => 'https://default.example/'])['data']['id'];
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @return array<string, mixed>
     */
    private static function set(int $rotator, array $rules): array
    {
        return self::rotators()->setRules($rotator, ['rules' => $rules], false, static function (): void {
        })['data'];
    }

    /** Every row of the redirector's rules, criteria and destinations, as stored. */
    private static function rows(int $rotator): string
    {
        $rows = [];
        foreach ([
            "SELECT * FROM 202_rotator_rules WHERE rotator_id = $rotator ORDER BY id",
            "SELECT * FROM 202_rotator_rules_criteria WHERE rotator_id = $rotator ORDER BY id",
            'SELECT rr.* FROM 202_rotator_rules_redirects rr JOIN 202_rotator_rules r ON r.id = rr.rule_id'
                . " WHERE r.rotator_id = $rotator ORDER BY rr.id",
        ] as $sql) {
            $rows[] = self::$db->query($sql)->fetch_all(MYSQLI_ASSOC);
        }

        return json_encode($rows, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function rule(string $name, string $value = 'ALL'): array
    {
        return ['rule_name' => $name, 'criteria' => [['type' => 'c1', 'statement' => 'is', 'value' => $value]],
            'redirects' => [['redirect_url' => "https://$name.example/"]]];
    }

    public function testEveryOrderOfFourRulesIsTheOrderTheRedirectsTryThemIn(): void
    {
        $rotator = self::rotator();
        $first = self::set($rotator, [self::rule('a'), self::rule('b'), self::rule('c'), self::rule('d')])['rules'];
        $ids = array_column($first, 'id', 'rule_name');
        $orders = static function (array $left, array $done = []) use (&$orders): iterable {
            if ($left === []) {
                yield $done;
            }
            foreach ($left as $i => $name) {
                $rest = $left;
                unset($rest[$i]);
                yield from $orders($rest, [...$done, $name]);
            }
        };

        $checked = Property::exhaust(
            'a set sent in an order is read back, and tried by the redirects, in that order, each rule keeping its id',
            $orders(['a', 'b', 'c', 'd']),
            static function (array $order) use ($rotator, $ids): void {
                $held = array_column(self::rotators()->listRules($rotator)['data'], null, 'rule_name');
                $back = self::set($rotator, array_map(static fn (string $name): array => $held[$name], $order))['rules'];

                self::assertSame($order, array_column($back, 'rule_name'));
                self::assertSame(array_map(static fn (string $name): int => (int) $ids[$name], $order), array_map('intval', array_column($back, 'id')));
                $tried = RuleOrder::activeRules(self::$db, $rotator, static fn (string $sql): array
                    => self::$db->query($sql)->fetch_all(MYSQLI_ASSOC));
                self::assertSame(array_map(static fn (string $name): int => (int) $ids[$name], $order), array_map('intval', array_column($tried, 'rule_id')));
                $positions = self::$db->query("SELECT position FROM 202_rotator_rules WHERE rotator_id = $rotator ORDER BY position")
                    ->fetch_all(MYSQLI_NUM);
                self::assertSame(['1', '2', '3', '4'], array_map('strval', array_column($positions, 0)));
            }
        );

        self::assertSame(24, $checked);
    }

    public function testAValueLongerThanItsColumnIsRefusedAndTheLongestItKeepsIsReadBackWhole(): void
    {
        $rotator = self::rotator();
        self::set($rotator, [self::rule('kept')]);
        $before = self::rows($rotator);
        // 65,535 bytes: 5,461 values of eleven characters, their commas, and one of three.
        $fits = implode(',', array_map(static fn (int $i): string => sprintf('value-%05d', $i), range(1, 5461))) . ',end';
        self::assertSame(65535, strlen($fits));

        try {
            self::set($rotator, [self::rule('kept', $fits . 'x')]);
            self::fail('a value of 65,536 bytes was taken');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('rules.0.criteria.0.value', $e->getFieldErrors());
            self::assertStringContainsString('65535 bytes as stored', $e->getFieldErrors()['rules.0.criteria.0.value']);
        }
        self::assertSame($before, self::rows($rotator), 'a refused set wrote something');

        $back = self::set($rotator, [self::rule('kept', $fits)])['rules'][0]['criteria'][0]['value'];
        self::assertSame($fits, $back);

        // Measured as stored: the 250 country codes are 749 bytes typed and several
        // times that as Name(CC), beside values that are stored as typed.
        $typed = implode(',', array_map(static fn (int $i): string => sprintf('x%05d(US)', $i), range(1, 5800)))
            . ',' . strtolower(implode(',', array_keys(CountryNames::BY_CODE)));
        $codes = ['rule_name' => 'kept', 'redirects' => [['redirect_url' => 'https://kept.example/']],
            'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => $typed]]];
        self::assertGreaterThan(65535, strlen(Criterion::stored('country', $typed)));
        self::assertLessThan(65535, strlen($codes['criteria'][0]['value']));
        $before = self::rows($rotator);
        try {
            self::set($rotator, [$codes]);
            self::fail('a value that is longer than the column once stored was taken');
        } catch (ValidationException $e) {
            self::assertStringContainsString('65535 bytes as stored', $e->getFieldErrors()['rules.0.criteria.0.value'] ?? '');
        }
        self::assertSame($before, self::rows($rotator));
    }

    /** A rule the API takes, from the forms people send. */
    private static function generated(Randomizer $r): array
    {
        $pick = static fn (array $from): mixed => $from[$r->getInt(0, count($from) - 1)];
        $values = [
            'country' => ['ALL', 'all', 'US', 'us, de', 'Germany(DE)', 'France(FR) ,Spain(ES)'],
            'device' => ['mobile', 'Mobile', 'bot, Tablet'],
            'c1' => ['a', 'A,b', ' x , y ,, '],
            'ip' => ['203.0.113.5', '2001:DB8::1, 198.51.100.7'],
            'iprange' => ['203.0.113.0/24', '10.1/16,198.51.100.*'],
            'eu' => ['true', 'FALSE'],
        ];
        $rules = [];
        for ($n = $r->getInt(1, 4), $i = 0; $i < $n; $i++) {
            $criteria = [];
            for ($m = $r->getInt(1, 3), $j = 0; $j < $m; $j++) {
                $type = $pick(array_keys($values));
                $criteria[] = ['type' => $type, 'statement' => $pick(['is', 'is_not']), 'value' => $pick($values[$type])];
            }
            $redirects = [];
            for ($m = $r->getInt(1, 3), $j = 0; $j < $m; $j++) {
                $redirects[] = ['redirect_url' => 'https://d' . $r->getInt(1, 4) . '.example/', 'weight' => $pick([1, '50', 100, '7']),
                    'name' => $pick(['', 'x', 'offer A'])];
            }
            $rules[] = ['rule_name' => $pick(['a', 'b', 'c']), 'splittest' => $pick([0, 1]), 'status' => $pick([0, 1, 1]),
                'criteria' => $criteria, 'redirects' => $redirects];
        }

        return $rules;
    }

    /**
     * A set as the redirects read it: rules in order, each rule's criteria
     * and destinations whatever order they are listed in.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<array<string, mixed>>
     */
    private static function meaning(array $rules): array
    {
        $out = [];
        foreach ($rules as $rule) {
            $criteria = array_map(static fn (array $c): string => json_encode([
                $c['type'], $c['statement'], Criterion::compared((string) $c['type'], (string) $c['value']),
            ], JSON_THROW_ON_ERROR), $rule['criteria']);
            $redirects = array_map(static fn (array $d): string => json_encode([
                (string) $d['redirect_url'], (string) $d['weight'], (string) $d['name'],
            ], JSON_THROW_ON_ERROR), $rule['redirects']);
            sort($criteria);
            sort($redirects);
            $out[] = [(string) $rule['rule_name'], (int) $rule['splittest'], (int) $rule['status'], $criteria, $redirects];
        }

        return $out;
    }

    /**
     * The rules to send, some of them named as rules the redirector holds
     * and some of their entries as entries those rules hold, by id.
     *
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $held the redirector's rules, as GET answers them
     * @return list<array<string, mixed>>
     */
    private static function namingSomeOfTheHeld(array $rules, array $held, Randomizer $r): array
    {
        $held = $r->shuffleArray($held);
        foreach ($rules as $i => $rule) {
            $keeps = $held[$i] ?? null;
            if ($keeps === null || $r->getInt(0, 2) === 0) {
                continue;
            }
            $rules[$i] = ['id' => $keeps['id']] + $rule;
            foreach (['criteria', 'redirects'] as $list) {
                foreach ($rules[$i][$list] as $j => $entry) {
                    if (isset($keeps[$list][$j]) && $r->getInt(0, 1) === 1) {
                        $rules[$i][$list][$j] = ['id' => $keeps[$list][$j]['id']] + $entry;
                    }
                }
            }
        }

        return $rules;
    }

    /** @return list<int> the ids a list of rules or entries names */
    private static function ids(array $entries): array
    {
        return array_map('intval', array_column($entries, 'id'));
    }

    public function testASetIsReadBackAsSentKeepsTheIdsItNamesAndSentBackChangesNoRow(): void
    {
        Property::forAllSequences(
            'each set written is read back with the meaning sent and the ids it named, and its GET body sent back keeps every row',
            static fn (): int => self::rotator(),
            static fn (Randomizer $r, int $n): array => [self::generated($r), $r->getInt(0, 0x7FFFFFFF)],
            static function (int $rotator, array $operation): void {
                $held = self::rotators()->listRules($rotator)['data'];
                $rules = self::namingSomeOfTheHeld($operation[0], $held, new Randomizer(new \Random\Engine\Mt19937($operation[1])));

                $written = self::set($rotator, $rules);
                $read = self::rotators()->listRules($rotator)['data'];
                self::assertSame(self::meaning($rules), self::meaning($read));
                self::assertSame($read, $written['rules'], 'the write answered another set than GET reads');
                foreach ($rules as $i => $rule) {
                    if (!isset($rule['id'])) {
                        self::assertNotContains((int) $read[$i]['id'], self::ids($held), 'a rule sent without an id took a held rule\'s');
                        continue;
                    }
                    self::assertSame((int) $rule['id'], (int) $read[$i]['id']);
                    foreach (['criteria', 'redirects'] as $list) {
                        $named = self::ids(array_filter($rule[$list], static fn (array $entry): bool => isset($entry['id'])));
                        self::assertSame([], array_values(array_diff($named, self::ids($read[$i][$list]))), "$list ids named were not kept");
                    }
                }

                $rows = self::rows($rotator);
                $again = self::set($rotator, $read);
                self::assertSame(
                    [0, 0, count($read), 0],
                    [$again['changes']['added'], $again['changes']['updated'], $again['changes']['unchanged'], $again['changes']['removed']]
                );
                self::assertSame($rows, self::rows($rotator));
            },
            40,
            5
        );
    }
}
