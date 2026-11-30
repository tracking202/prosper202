<?php

declare(strict_types=1);

namespace Tests\Rotator;

use Api\V3\Controllers\RotatorsController;
use Api\V3\Exception\ValidationException;
use Api\V3\HttpException;
use Api\V3\Support\RemoteApiClient;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncEngine;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Rotator\RuleOrder;
use Prosper202\Rotator\RuleStatus;
use Random\Randomizer;
use Tests\Support\StatementSchedules;
use Tests\Support\Property;
use Tests\Support\RotatorControllerRemoteApiClient;
use Tests\Support\SteppedActors;

/**
 * A redirector rule's status (202_rotator_rules.status: 1, 0 or NULL) under
 * sequences of every write the API has for a rule and of syncs between two
 * installs, on a real database, with a statement refused or the connection
 * ended part way; under every order of two writers' statements; and for
 * every stored value against every value a request can send.
 *
 * What is held (documentation/invariants/seq-c-rotator.md, SEQC-R*): a write
 * that names no status for a rule leaves the one stored, NULL included; no
 * write makes a status NULL; a change is a move RuleStatus::next() lists;
 * the redirects try exactly the rules stored 1, in order; the API answers
 * the stored value; a write that was refused or failed wrote nothing; a sync
 * leaves its source as it was and its target trying the rules the source
 * tries, and a second sync writes nothing.
 *
 * The redirects' read is RuleOrder::activeRules(), the one rtr.php and the
 * landing page redirects run; the served redirect itself is
 * Tests\Setup\RedirectorRuleStatusIntegrationTest's.
 *
 * @group integration
 */
final class RuleStatusSequencesIntegrationTest extends TestCase
{
    use SteppedActors;

    private const SOURCE = 5541;
    private const TARGET = 5542;
    private const PUBLIC_ID = 7300541;
    private const MISSING = 99000000;

    /** What a request can put in `status`: [value, the state it asks for or 'none', or 'refused']. */
    private const SENT = [
        'absent' => [null, 'none'], 'null' => [null, 'none'], 'empty' => ['', 'none'],
        'int 0' => [0, 0], 'int 1' => [1, 1], 'digit 0' => ['0', 0], 'digit 1' => ['1', 1],
        'int 2' => [2, 'refused'], 'int -1' => [-1, 'refused'], 'word' => ['active', 'refused'], 'true' => [true, 'refused'],
        'false' => [false, 'refused'], 'float' => [1.0, 'refused'], 'padded' => [' 1', 'refused'], 'two digits' => ['01', 'refused'],
        'list' => [[1], 'refused'],
    ];

    private static ?\mysqli $db = null;
    private string $stateDir = '';
    private int $names = 0;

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
            $db = @mysqli_connect(...self::actorDsn());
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
        self::openActors('A', 'B');
    }

    public static function tearDownAfterClass(): void
    {
        self::closeActors();
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        $this->stateDir = sys_get_temp_dir() . '/p202-rule-status-sequences-' . bin2hex(random_bytes(4));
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

    private static function q(string $sql): void
    {
        if (self::$db->query($sql) !== true) {
            throw new \RuntimeException($sql . ': ' . self::$db->error);
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::SOURCE, self::TARGET] as $u) {
            self::q('DELETE rr FROM 202_rotator_rules_redirects rr JOIN 202_rotator_rules r ON r.id = rr.rule_id'
                . " JOIN 202_rotators ro ON ro.id = r.rotator_id WHERE ro.user_id = $u");
            self::q("DELETE c FROM 202_rotator_rules_criteria c JOIN 202_rotators ro ON ro.id = c.rotator_id WHERE ro.user_id = $u");
            self::q("DELETE r FROM 202_rotator_rules r JOIN 202_rotators ro ON ro.id = r.rotator_id WHERE ro.user_id = $u");
            self::q("DELETE FROM 202_rotators WHERE user_id = $u");
        }
    }

    /** @return array<string, mixed> a rule every visitor matches, sent to a host named for it */
    private static function rule(string $name, array $more = []): array
    {
        return ['rule_name' => $name, 'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => 'ALL']],
            'redirects' => [['redirect_url' => "https://$name.example/"]]] + $more;
    }

    /**
     * Two installs, as two accounts: each a redirector with the same public
     * id, the source's with a rule stored 1, one stored 0 and one stored
     * NULL (as a rule made before 1.9 is).
     *
     * @return \ArrayObject<string, mixed>
     */
    private function freshWorld(): \ArrayObject
    {
        self::restActors();
        self::cleanUp();
        $ids = [];
        foreach (['S' => self::SOURCE, 'T' => self::TARGET] as $side => $user) {
            $made = (new RotatorsController(self::$db, $user))->create(['name' => 'synced', 'default_url' => 'https://default.example/']);
            $ids[$side] = (int) $made['data']['id'];
            self::q('UPDATE 202_rotators SET public_id = ' . self::PUBLIC_ID . " WHERE id = {$ids[$side]}");
        }
        (new RotatorsController(self::$db, self::SOURCE))->setRules($ids['S'], ['rules' => [
            self::rule('on'), self::rule('off', ['status' => 0]), self::rule('legacy'),
        ]], false, static fn (): bool => true);
        (new RotatorsController(self::$db, self::TARGET))->setRules($ids['T'], ['rules' => [self::rule('theirs')]], false, static fn (): bool => true);
        self::q("UPDATE 202_rotator_rules SET status = NULL WHERE rule_name IN ('legacy', 'theirs') AND rotator_id IN ({$ids['S']}, {$ids['T']})");

        return new \ArrayObject($ids);
    }

    /** @return array<int, array{name: string, status: ?int}> a redirector's rules by id, in the order the redirects try them */
    private static function stored(int $rotator): array
    {
        $out = [];
        $rows = self::$db->query("SELECT ru.id, ru.rule_name, ru.status FROM 202_rotator_rules ru WHERE ru.rotator_id = $rotator " . RuleOrder::orderBy('ru'));
        foreach ($rows->fetch_all(MYSQLI_ASSOC) as $row) {
            $out[(int) $row['id']] = ['name' => (string) $row['rule_name'], 'status' => $row['status'] === null ? null : (int) $row['status']];
        }

        return $out;
    }

    /** @return list<int> the rules the redirects try, in order */
    private static function tried(int $rotator): array
    {
        $rows = RuleOrder::activeRules(self::$db, $rotator, static fn (string $sql): array => self::$db->query($sql)->fetch_all(MYSQLI_ASSOC));

        return array_map('intval', array_column($rows, 'rule_id'));
    }

    /** @return array<int|string, mixed> */
    private static function operation(Randomizer $r): array
    {
        $side = ['S', 'S', 'T'][$r->getInt(0, 2)];
        $ref = $r->getInt(0, 5);
        $sent = array_keys(self::SENT)[$r->getInt(0, count(self::SENT) - 1)];
        // Mostly requests the API takes: one in four draws from every value, refused ones included.
        $sent = $r->getInt(0, 3) === 0 ? $sent : ['absent', 'absent', 'absent', 'null', 'empty', 'int 0', 'int 1', 'digit 0', 'digit 1'][$r->getInt(0, 8)];
        $op = match ($r->getInt(0, 13)) {
            0, 1 => ['create', $side, $sent],
            2, 3, 4, 5 => ['update', $side, $ref, $sent, $r->getInt(0, 1) === 1],
            6, 7, 8 => ['set', $side, array_map(static fn (): string => ['absent', 'absent', 'absent', 'null', 'empty', 'int 0', 'int 1', 'digit 1', 'int 2'][$r->getInt(0, 8)], range(0, 5)), $r->getInt(0, 2), $r->getInt(0, 3) === 0],
            9 => ['delete', $side, $ref],
            10 => ['age', $side, $ref, [null, null, 2, -1][$r->getInt(0, 3)]],
            11, 12 => ['sync', 'S', 'T'],
            13 => ['sync', 'T', 'S'],
        };
        if (in_array($op[0], ['create', 'update', 'set', 'delete'], true) && $r->getInt(0, 4) === 0) {
            $op['fail'] = [$r->getInt(1, 14), ['refused', 'gone'][$r->getInt(0, 1)]];
        }

        return $op;
    }

    public function testEveryRuleHoldsAfterEveryOperationOfASequence(): void
    {
        Property::forAllSequences(
            'a rule keeps the status no write named, never becomes NULL, and is tried exactly when it is stored 1',
            fn (): \ArrayObject => $this->freshWorld(),
            static fn (Randomizer $r, int $i): array => self::operation($r),
            function (\ArrayObject $world, array $op): void {
                $this->apply($world, $op);
            },
            100,
            12
        );
    }

    /** What a write that sends $sent leaves a rule stored $held with: the status, or 'refused'. $held 'new' is a rule being created. */
    private static function leaves(mixed $held, string $sent): int|string|null
    {
        $asks = self::SENT[$sent][1];
        if ($asks === 'refused') {
            return 'refused';
        }
        if ($asks !== 'none') {
            return $asks;
        }
        if ($held === 'new') {
            return 1;
        }

        // Kept as stored, NULL included; a stored value that is no status is not written back.
        return in_array($held, [null, 0, 1], true) ? $held : 'refused';
    }

    /**
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private static function withStatus(array $rule, string $sent): array
    {
        return $sent === 'absent' ? $rule : $rule + ['status' => self::SENT[$sent][0]];
    }

    /**
     * @param \ArrayObject<string, mixed> $world
     * @param array<int|string, mixed> $op
     */
    private function apply(\ArrayObject $world, array $op): void
    {
        $before = ['S' => self::stored($world['S']), 'T' => self::stored($world['T'])];
        $side = $op[1];
        $rotator = $world[$side];
        $user = $side === 'S' ? self::SOURCE : self::TARGET;
        $rules = $before[$side];
        $ids = array_keys($rules);
        $id = isset($op[2]) && is_int($op[2]) ? ($op[2] === 5 || $ids === [] ? self::MISSING : $ids[$op[2] % count($ids)]) : 0;

        if ($op[0] === 'age') {
            // What no API write does: a rule as an old install or a hand-written row left it.
            if (isset($rules[$id])) {
                self::q('UPDATE 202_rotator_rules SET status = ' . ($op[3] ?? 'NULL') . " WHERE id = $id");
            }
            $this->assertHolds($world, self::stored($world['S']), self::stored($world['T']));

            return;
        }
        if ($op[0] === 'sync') {
            $this->syncAndAssert($world, $op[1], $op[2], $before);

            return;
        }

        // What the lifecycle says the write leaves.
        $expected = $rules;
        $refused = null;
        $new = null;
        switch ($op[0]) {
            case 'create':
                $to = self::leaves('new', $op[2]);
                $refused = $to === 'refused' ? ValidationException::class : null;
                $new = ['name' => 'n' . ++$this->names, 'status' => $to];
                break;
            case 'update':
                if (!isset($rules[$id])) {
                    $refused = HttpException::class;
                    break;
                }
                $to = self::leaves($rules[$id]['status'], $op[3]);
                // A request that names nothing to write (no rename, no status key) is refused whole.
                $refused = $to === 'refused' || ($op[3] === 'absent' && !$op[4]) ? ValidationException::class : null;
                $expected[$id] = ['name' => $op[4] ? 'n' . ++$this->names : $rules[$id]['name'], 'status' => $to];
                break;
            case 'set':
                // The rules kept, each sent with its id and one of the statuses; the first $op[3] of them dropped; maybe one new.
                $expected = [];
                foreach (array_slice($ids, $op[3], null) as $n => $kept) {
                    $to = self::leaves($rules[$kept]['status'], $op[2][$n] ?? 'absent');
                    $refused = $to === 'refused' ? ValidationException::class : $refused;
                    $expected[$kept] = ['name' => $rules[$kept]['name'], 'status' => $to];
                }
                if ($op[4]) {
                    $new = ['name' => 'n' . ++$this->names, 'status' => 1];
                }
                break;
            case 'delete':
                $refused = isset($rules[$id]) ? null : HttpException::class;
                unset($expected[$id]);
                break;
        }

        $actor = self::actor('A');
        $api = new RotatorsController($actor, $user);
        if (isset($op['fail'])) {
            $actor->failAt($op['fail'][0], $op['fail'][1], self::$killer);
        }
        $threw = null;
        $answer = null;
        try {
            switch ($op[0]) {
                case 'create':
                    $answer = $api->createRule($rotator, self::withStatus(self::rule($new['name']), $op[2]));
                    break;
                case 'update':
                    $answer = $api->updateRule($rotator, $id, self::withStatus($op[4] ? ['rule_name' => $expected[$id]['name'] ?? 'x'] : [], $op[3]));
                    break;
                case 'set':
                    $set = [];
                    foreach (array_slice($ids, $op[3], null) as $n => $kept) {
                        $set[] = self::withStatus(['id' => $kept, 'rule_name' => $rules[$kept]['name']] + self::keptEntries($kept), $op[2][$n] ?? 'absent');
                    }
                    if ($new !== null) {
                        $set[] = self::rule($new['name']);
                    }
                    $answer = $api->setRules($rotator, ['rules' => $set], false, static fn (): bool => true);
                    break;
                case 'delete':
                    $api->deleteRule($rotator, $id);
                    break;
            }
        } catch (\Throwable $e) {
            $threw = $e;
        }
        self::restActors();
        $after = ['S' => self::stored($world['S']), 'T' => self::stored($world['T'])];
        $said = $threw === null ? 'was answered' : 'threw ' . $threw::class . ': ' . $threw->getMessage();
        $other = $side === 'S' ? 'T' : 'S';
        self::assertSame($before[$other], $after[$other], 'a write to one install\'s redirector changed the other\'s');

        if ($threw !== null) {
            // Refused by name, or a statement that was made to fail: nothing was written (CLAUDE.md #13).
            self::assertTrue($threw instanceof HttpException || isset($op['fail']), "nothing was made to fail, and it $said");
            self::assertSame($before[$side], $after[$side], "it $said, and the rules are not as they were");
            if ($refused !== null && $threw instanceof HttpException) {
                self::assertInstanceOf($refused, $threw, "it $said");
            }
        } else {
            self::assertNull($refused, "the request is one the API refuses ($refused), and it $said");
            if ($new !== null) {
                $made = array_values(array_diff(array_keys($after[$side]), $ids));
                self::assertCount(1, $made, 'one rule was created');
                $expected[$made[0]] = $new;
            }
            self::assertSame($expected, $after[$side], "it $said, and the rules are not what the request leaves");
            if ($answer !== null) {
                // The API answers the stored value: null, 0 or 1, as JSON would carry it.
                $answered = [];
                foreach ($answer['data']['rules'] as $rule) {
                    $answered[(int) $rule['id']] = ['name' => $rule['rule_name'], 'status' => $rule['status']];
                }
                self::assertSame($after[$side], $answered, 'the answer is the stored rules');
            }
        }
        $this->assertHolds($world, $after['S'], $after['T'], $before);
    }

    /** @return array<string, mixed> a kept rule's criterion and destination, with their ids, as a set keeps them */
    private static function keptEntries(int $rule): array
    {
        $criterion = self::$db->query("SELECT id, type, statement, value FROM 202_rotator_rules_criteria WHERE rule_id = $rule")->fetch_assoc();
        $redirect = self::$db->query("SELECT id, redirect_url FROM 202_rotator_rules_redirects WHERE rule_id = $rule")->fetch_assoc();

        return [
            'criteria' => $criterion === null ? [['type' => 'country', 'statement' => 'is', 'value' => 'ALL']]
                : [['id' => (int) $criterion['id'], 'type' => $criterion['type'], 'statement' => $criterion['statement'], 'value' => $criterion['value']]],
            'redirects' => $redirect === null ? [['redirect_url' => 'https://kept.example/']]
                : [['id' => (int) $redirect['id'], 'redirect_url' => $redirect['redirect_url']]],
        ];
    }

    /**
     * What holds whatever was done.
     *
     * @param \ArrayObject<string, mixed> $world
     * @param array<int, array{name: string, status: ?int}> $source
     * @param array<int, array{name: string, status: ?int}> $target
     * @param null|array<string, array<int, array{name: string, status: ?int}>> $before the rules before an API write or a sync
     */
    private function assertHolds(\ArrayObject $world, array $source, array $target, ?array $before = null): void
    {
        foreach (['S' => $source, 'T' => $target] as $side => $rules) {
            $active = array_keys(array_filter($rules, static fn (array $rule): bool => $rule['status'] === 1));
            self::assertSame($active, self::tried($world[$side]), 'the redirects try exactly the rules stored 1, in their order');
            $answered = array_column((new RotatorsController(self::$db, $side === 'S' ? self::SOURCE : self::TARGET))->listRules($world[$side])['data'], 'status', 'id');
            self::assertSame(array_map(static fn (array $rule): ?int => $rule['status'], $rules), $answered, 'the API answers each stored status as it is');
            foreach ($rules as $id => $rule) {
                self::assertSame(RuleStatus::storedMatchesTraffic($rule['status']), in_array($id, $active, true));
                if ($before === null || !isset($before[$side][$id])) {
                    continue;
                }
                $was = $before[$side][$id]['status'];
                if ($was === $rule['status']) {
                    continue;
                }
                // Written by the API or a sync: never to NULL or to a value that is no status, and by a listed move where it had one.
                self::assertContains($rule['status'], [0, 1], "rule $id went " . var_export($was, true) . ' -> ' . var_export($rule['status'], true));
                $from = RuleStatus::tryOfStored($was);
                if ($from !== null) {
                    self::assertTrue($from->canMoveTo(RuleStatus::ofStored($rule['status'], "rule $id")), "rule $id took a move RuleStatus::next() does not list");
                }
            }
        }
    }

    /**
     * A sync of the redirectors from one install to the other, and what it must leave.
     *
     * @param \ArrayObject<string, mixed> $world
     * @param array<string, array<int, array{name: string, status: ?int}>> $before
     */
    private function syncAndAssert(\ArrayObject $world, string $from, string $to, array $before): void
    {
        $first = $this->sync($from, $to);
        $after = ['S' => self::stored($world['S']), 'T' => self::stored($world['T'])];

        self::assertSame(0, $first['failed'], json_encode($first) ?: '');
        self::assertSame($before[$from], $after[$from], 'a sync changed the install it read from');
        $names = static fn (array $rules, bool $onlyTried): array => array_values(array_map(
            static fn (array $rule): string => $rule['name'],
            array_filter($rules, static fn (array $rule): bool => !$onlyTried || $rule['status'] === 1)
        ));
        self::assertSame($names($after[$from], false), $names($after[$to], false), 'the target has the source\'s rules, in their order');
        self::assertSame($names($after[$from], true), $names($after[$to], true), 'and the redirects try there the rules they try at the source');
        foreach ($after[$to] as $id => $rule) {
            // A rule the sync wrote names its status; one it had no reason to write keeps what it had.
            $had = isset($before[$to][$id]) ? [$before[$to][$id]['status']] : [];
            self::assertContains($rule['status'], [0, 1, ...$had], "the sync left rule $id with status " . var_export($rule['status'], true));
        }
        $this->assertHolds($world, $after['S'], $after['T'], $before);

        $second = $this->sync($from, $to);
        self::assertSame([0, 0, 0], [$second['failed'], $second['updated'], $second['created'] ?? 0], 'a second sync finds nothing to write: ' . json_encode($second));
        self::assertSame($after, ['S' => self::stored($world['S']), 'T' => self::stored($world['T'])]);
    }

    /** @return array<string, mixed> the sync's result for redirectors */
    private function sync(string $from, string $to, ?\mysqli $on = null): array
    {
        $user = static fn (string $side): int => $side === 'S' ? self::SOURCE : self::TARGET;
        $source = new RotatorControllerRemoteApiClient($on ?? self::$db, $user($from));
        $target = new RotatorControllerRemoteApiClient($on ?? self::$db, $user($to));
        $engine = new class (new ServerStateStore($this->stateDir), $source, $target) extends SyncEngine {
            public function __construct(ServerStateStore $store, private readonly RemoteApiClient $sourceClient, private readonly RemoteApiClient $targetClient)
            {
                parent::__construct($store);
            }

            protected function buildClients(array $sourceProfile, array $targetProfile): array
            {
                return [$this->sourceClient, $this->targetClient];
            }
        };
        $profile = ['url' => 'http://unused.example', 'api_key' => 'key'];

        return $engine->execute($profile, $profile, 'rotators', ['force_update' => true, 'skip_errors' => true])['results']['rotators'];
    }

    /** Every stored value against every value a request can send, through each write that keeps a rule, and every value for a new rule. */
    public function testEveryStoredStatusAgainstEveryStatusARequestCanSend(): void
    {
        $pairs = [];
        foreach ([null, 0, 1, 2, -1] as $held) {
            foreach (array_keys(self::SENT) as $sent) {
                foreach (['update', 'updateWithAName', 'set'] as $write) {
                    $pairs[] = [$held, $sent, $write];
                }
            }
        }
        foreach (array_keys(self::SENT) as $sent) {
            $pairs[] = ['new', $sent, 'create'];
            $pairs[] = ['new', $sent, 'setWithANewRule'];
        }

        $checked = Property::exhaust('a write leaves a rule the status it names, or the one stored, or is refused whole', $pairs, function (array $pair): void {
            [$held, $sent, $write] = $pair;
            $world = $this->freshWorld();
            $rotator = $world['S'];
            $id = array_key_last(self::stored($rotator));
            if ($held !== 'new') {
                self::q('UPDATE 202_rotator_rules SET status = ' . ($held ?? 'NULL') . " WHERE id = $id");
            }
            $before = self::stored($rotator);
            $api = new RotatorsController(self::$db, self::SOURCE);
            $leaves = self::leaves($held, $sent);
            if ($write === 'update' && $sent === 'absent') {
                $leaves = 'refused';
            }
            $threw = null;
            try {
                match ($write) {
                    'update' => $api->updateRule($rotator, $id, self::withStatus([], $sent)),
                    'updateWithAName' => $api->updateRule($rotator, $id, self::withStatus(['rule_name' => 'renamed'], $sent)),
                    'set' => $api->setRules($rotator, ['rules' => array_map(
                        static fn (int $kept): array => self::withStatus(['id' => $kept, 'rule_name' => $before[$kept]['name']] + self::keptEntries($kept), $kept === $id ? $sent : 'absent'),
                        array_keys($before)
                    )], false, static fn (): bool => true),
                    'create' => $api->createRule($rotator, self::withStatus(self::rule('made'), $sent)),
                    'setWithANewRule' => $api->setRules($rotator, ['rules' => [self::withStatus(self::rule('made'), $sent)]], false, static fn (): bool => true),
                };
            } catch (ValidationException $e) {
                $threw = $e;
            }
            $after = self::stored($rotator);
            if ($leaves === 'refused') {
                self::assertNotNull($threw, 'it was written');
                self::assertSame($before, $after, 'a refused write wrote something');
            } else {
                self::assertNull($threw, (string) $threw?->getMessage() . json_encode($threw?->getFieldErrors()));
                $written = $held === 'new' ? array_key_last($after) : $id;
                self::assertSame($leaves, $after[$written]['status']);
                // The other rules keep theirs, the NULL one included.
                foreach ($before as $other => $rule) {
                    if ($other !== $id && $write !== 'setWithANewRule') {
                        self::assertSame($rule['status'], $after[$other]['status']);
                    }
                }
            }
            $this->assertHolds($world, $after, self::stored($world['T']));
        });

        self::assertSame(5 * count(self::SENT) * 3 + 2 * count(self::SENT), $checked);
    }

    /** A write that fails at each of its statements in turn: it wrote everything and answered, or nothing. */
    public function testAWriteThatFailsAtAnyOfItsStatementsIsAllOrNothing(): void
    {
        $cases = [];
        // A set sends 26 statements, the longest of them.
        foreach ([['update', 'S', 2, 'int 1', true], ['create', 'S', 'absent'], ['set', 'S', ['absent', 'int 1', 'absent'], 0, true], ['delete', 'S', 2]] as $op) {
            foreach (['refused', 'gone'] as $how) {
                for ($nth = 1; $nth <= 28; $nth++) {
                    $cases[] = $op + ['fail' => [$nth, $how]];
                }
            }
        }

        $checked = Property::exhaust('a rule write that fails at any statement wrote nothing', $cases, function (array $op): void {
            $this->apply($this->freshWorld(), $op);
        });
        self::assertSame(4 * 2 * 28, $checked);
    }

    private static function stops(string $statement): bool
    {
        if ($statement === 'COMMIT') {
            return true;
        }

        return preg_match('/202_rotator(s|_rules)\b/', $statement) === 1 && preg_match('/^\s*(UPDATE|INSERT|DELETE)|FOR UPDATE/i', $statement) === 1;
    }

    public function testTwoWritersOfOneRuleLeaveWhatOneOrderOfThemWould(): void
    {
        $update = static fn (string $who, array $payload): callable
            => static fn (\ArrayObject $world): array => (new RotatorsController(self::actor($who), self::SOURCE))->updateRule($world['S'], $world['rule'], $payload);
        $set = static fn (string $who, array $change): callable => static function (\ArrayObject $world) use ($who, $change): array {
            $rules = [];
            foreach (self::stored($world['S']) as $id => $rule) {
                $rules[] = ['id' => $id, 'rule_name' => $rule['name']] + self::keptEntries($id) + ($id === $world['rule'] ? $change : []);
            }

            return (new RotatorsController(self::actor($who), self::SOURCE))->setRules($world['S'], ['rules' => $rules], false, static fn (): bool => true);
        };
        // [the rule's stored status, A, B, the statuses the two serial orders leave]
        $scenarios = [
            'switched on, and renamed with no status' => [null, $update('A', ['status' => 1]), $update('B', ['rule_name' => 'renamed']), [1]],
            'switched on and switched off' => [null, $update('A', ['status' => 1]), $update('B', ['status' => 0]), [0, 1]],
            'switched off, and kept by a set that names no status' => [1, $update('A', ['status' => 0]), $set('B', []), [0]],
            'renamed, and kept by a set that names no status' => [null, $update('A', ['rule_name' => 'renamed']), $set('B', []), [null]],
            'switched on by a set, and renamed' => [0, $set('A', ['status' => 1]), $update('B', ['rule_name' => 'renamed']), [1]],
        ];
        foreach ($scenarios as $name => [$held, $a, $b, $ends]) {
            $fresh = function () use ($held): \ArrayObject {
                $world = $this->freshWorld();
                $world['rule'] = array_key_last(self::stored($world['S']));
                self::q('UPDATE 202_rotator_rules SET status = ' . ($held ?? 'NULL') . " WHERE id = {$world['rule']}");
                $world['seen'] = [$held];

                return $world;
            };
            $everyMoment = function (\ArrayObject $world) use ($held): void {
                $rules = self::stored($world['S']);
                $now = $rules[$world['rule']]['status'];
                $seen = $world['seen'];
                if ($now !== end($seen)) {
                    // What is committed never goes back to NULL, and moves as RuleStatus::next() lists.
                    self::assertNotNull($now, 'a rule that had a status has none');
                    self::assertTrue(RuleStatus::ofStored(end($seen), 'before')->canMoveTo(RuleStatus::ofStored($now, 'after')));
                    $world['seen'] = [...$seen, $now];
                }
                self::assertSame(array_keys(array_filter($rules, static fn (array $rule): bool => $rule['status'] === 1)), self::tried($world['S']));
            };
            $seen = StatementSchedules::explore(
                "a rule $name by two requests at once ends as one of them after the other would leave it",
                $fresh,
                ['A' => $a, 'B' => $b],
                static function (\ArrayObject $world, array $ended) use ($ends, $everyMoment): void {
                    $everyMoment($world);
                    self::assertSame(['returned', 'returned'], [$ended['A'][0], $ended['B'][0]], 'each waits for the other and is answered: '
                        . ($ended['A'][0] === 'threw' ? $ended['A'][1]->getMessage() : '') . ($ended['B'][0] === 'threw' ? $ended['B'][1]->getMessage() : ''));
                    self::assertContains(self::stored($world['S'])[$world['rule']]['status'], $ends);
                },
                $everyMoment,
                self::stops(...)
            );
            self::assertGreaterThan(10, $seen['schedules'], $name);
            self::assertGreaterThan(0, $seen['waits'], "$name: no schedule had one request wait for the other");
        }
    }
}
