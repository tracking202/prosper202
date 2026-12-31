<?php

declare(strict_types=1);

namespace Tests\Schema;

use Api\V3\Auth;
use Api\V3\Controllers\ConversionsController;
use Api\V3\Controllers\PlatformClaimsController;
use Api\V3\Controllers\SpendLedgerController;
use Api\V3\Controllers\StagedChangesController;
use Api\V3\Controllers\UpdateController;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\ServerStateStore;
use Prosper202\Alerts\Alert;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Click\ClickRef;
use Prosper202\Click\PublicClickId;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Spend\SpendRow;
use Prosper202\Webhooks\StandardWebhook;
use stdClass;
use Tests\Support\FakeMysqliConnection;
use Tests\Support\JsonSchema;
use Tests\Support\ScratchDir;
use Tests\TestCase;

/**
 * schemas/current says what the running code takes and answers, so the two
 * are asked the same questions here: every example, every counter-example,
 * and for each field a set of values of every type and at each side of its
 * limits. A value one takes and the other refuses fails, naming it, unless
 * the difference is listed: BEYOND for a rule no schema can state, STRICTER
 * for a spelling the code tolerates and the schema does not offer.
 */
final class InterfaceSchemasMatchCodeTest extends TestCase
{
    /** Refusals that need more than the body: the clock, the account, another row, the report's header. */
    private const BEYOND = [
        'spend-ledger-write' => [
            '/is an hour that has not started yet/',
            '/and this account records money in/',
            '/names the same platform, ad account, ad and hour as/',
            '/must have at most six decimals; send it as a string/',
        ],
        'conversion-upload' => ['/^index \d+ is not a column of the header/', '/^no header is named/', '/^is the subid column too/', '/^has no header line/'],
        'platform-claims-query' => ['/is named twice/', '/which claimed_conversions does not/', '/^Click-only comparison needs claimed_view_through/'],
    ];

    private const LOOSE_NUMBER = ['" 1"' => 'a space before', '"1e2"' => 'an exponent'];

    /** What the code takes and the schema does not offer: field => the values, as JSON. */
    private const STRICTER = [
        'spend-ledger-write' => [
            '/rows/0/hour_start' => ['"1767225600"' => 'digits as text'],
        ],
        'conversion-create' => [
            '/currency' => ['"usd"' => 'any case'],
            '/customer_crm' => ['[]' => 'an empty list for an empty object'],
            '/customer_ref_type' => ['"Email_MD5"' => 'any case', '" "' => 'spaces for none'],
            '/items' => ['{}' => 'an empty object for an empty list'],
            '/items/0/quantity' => self::LOOSE_NUMBER,
            '/items/0/unit_price' => self::LOOSE_NUMBER,
            '/items/0/amount' => self::LOOSE_NUMBER,
            '/items/0/price' => self::LOOSE_NUMBER,
        ],
        'platform-claims-query' => [
            '/click_only' => ['"true"' => 'another word for 1', '""' => 'empty for none'],
            '/claimed_revenue' => ['""' => 'empty for none', '" "' => 'empty for none'],
            '/claimed_view_through' => ['""' => 'empty for none', '" "' => 'empty for none'],
            '/counting' => ['""' => 'empty for the default'],
        ],
    ];

    private string $dir = '';

    protected function tearDown(): void
    {
        ScratchDir::remove($this->dir);
        parent::tearDown();
    }

    // ─── What the routes take ───────────────────────────────────────────

    /**
     * The code's refusals of a body, by field; none when it goes on to the
     * database with it.
     *
     * @return array<string, string>
     */
    private static function refusals(string $name, mixed $body): array
    {
        $payload = json_decode(json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $conn = new FakeMysqliConnection();
        try {
            match ($name) {
                'spend-ledger-write' => (new SpendLedgerController($conn, 7))->write($payload, true),
                'conversion-create' => (new ConversionsController($conn, 7))->create($payload),
                'conversion-upload' => (new UpdateController($conn, 7))->uploadRevenue($payload, true),
                'platform-claims-query' => (new PlatformClaimsController($conn, 7))->claims($payload),
            };
        } catch (ValidationException $e) {
            // The spend ledger reads the account's currency before the rows.
            if ($conn->preparedSql === [] || $name === 'spend-ledger-write') {
                self::assertNotSame([], $e->getFieldErrors());

                return array_filter($e->getFieldErrors(), static function (string $why) use ($name): bool {
                    foreach (self::BEYOND[$name] ?? [] as $rule) {
                        if (preg_match($rule, $why) === 1) {
                            return false;
                        }
                    }

                    return true;
                });
            }
        } catch (\Throwable) {
            // The fake database holds nothing: the body was read.
        }
        if ($name !== 'conversion-upload') {
            self::assertNotSame([], $conn->preparedSql, 'the body was read, so the database was asked');
        }

        return [];
    }

    private static function field(string $pointer): string
    {
        return str_replace('/', '.', substr($pointer, 1));
    }

    /** @return iterable<string, array{string}> */
    public static function bodies(): iterable
    {
        foreach (['spend-ledger-write', 'conversion-create', 'conversion-upload', 'platform-claims-query'] as $name) {
            yield $name => [$name];
        }
    }

    /** @dataProvider bodies */
    public function testTheCodeTakesEveryExample(string $name): void
    {
        foreach (get_object_vars(self::cases($name)->examples) as $label => $body) {
            self::assertSame([], self::refusals($name, $body), $label);
        }
    }

    /** @dataProvider bodies */
    public function testTheCodeRefusesEveryCounterExampleAtTheSameField(string $name): void
    {
        $cases = self::cases($name);
        foreach ($cases->refused as $case) {
            $refusals = self::refusals($name, InterfaceSchemasTest::changed($cases, $case));
            // One field sent without another: the code names the one sent, the schema the one missing.
            $field = ['reversal_id_alone' => 'reversal_id', 'currency_alone' => 'currency'][$case->name]
                ?? self::field($case->at);
            self::assertSame([$field], array_keys($refusals), $case->name);
        }
    }

    /** @dataProvider bodies */
    public function testTheCodeAndTheSchemaAgreeOnEveryFieldsValues(string $name): void
    {
        $schema = InterfaceSchemasTest::schema("current/$name");
        $found = [];
        $asked = $refused = 0;
        foreach (self::fields($name) as [$example, $pointer, $limits]) {
            foreach (self::values($name, $limits) as $value) {
                $body = InterfaceSchemasTest::put(unserialize(serialize($example)), $pointer, $value);
                $errors = $schema->errors($body);
                $refusals = self::refusals($name, $body);
                $asked++;
                $refused += $errors === [] ? 0 : 1;
                $shown = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                if ($errors !== [] && $refusals === [] && isset(self::STRICTER[$name][$pointer][$shown])) {
                    $found[$pointer][$shown] = self::STRICTER[$name][$pointer][$shown];
                    continue;
                }
                self::assertSame(
                    $errors === [],
                    $refusals === [],
                    "$name $pointer = " . substr($shown, 0, 80) . ': the schema says ' . json_encode($errors) . ' and the code ' . json_encode($refusals)
                );
            }
        }
        self::assertGreaterThan(5, $refused);
        self::assertGreaterThan(5, $asked - $refused);
        self::assertEquals(self::STRICTER[$name] ?? [], $found, 'every listed difference is still one');
    }

    /** What the code says it accepts, when it refuses a field no one has, is what the schema names. */
    public function testTheFieldsAreTheOnesTheCodeReads(): void
    {
        foreach ([
            ['spend-ledger-write', '', 'rows'],
            ['spend-ledger-write', '/rows/0', null],
            ['conversion-create', '', null],
            ['conversion-create', '/items/0', null],
            ['conversion-upload', '', null],
        ] as [$name, $parent, $only]) {
            $example = array_values(get_object_vars(self::cases($name)->examples))[$name === 'conversion-create' ? 1 : 0];
            $why = self::refusals($name, InterfaceSchemasTest::put(unserialize(serialize($example)), "$parent/no_such_field", 1));
            $key = self::field("$parent/no_such_field");
            self::assertSame([$key], array_keys($why));
            self::assertSame(1, preg_match('/\(accepted: ([^)]+)\)/', $why[$key], $m), $why[$key]);
            $schema = JsonSchema::decodeFile(self::file($name));
            $object = match ($parent) {
                '' => $schema,
                '/rows/0' => $schema->{'$defs'}->row,
                '/items/0' => $schema->{'$defs'}->item,
            };
            self::assertEqualsCanonicalizing(explode(', ', $only ?? $m[1]), array_keys(get_object_vars($object->properties)), "$name $parent");
            self::assertFalse($object->additionalProperties);
        }
        $crm = JsonSchema::decodeFile(self::file('conversion-create'))->properties->customer_crm->properties;
        self::assertSame(
            \Api\V3\Support\LtvBody::CRM_MAX_LENGTH,
            array_map(static fn (stdClass $p): int => $p->maxLength, get_object_vars($crm))
        );
        self::assertSame(SpendRow::MAX_ROWS, JsonSchema::decodeFile(self::file('spend-ledger-write'))->properties->rows->maxItems);
        $claims = InterfaceSchemasTest::schema('current/platform-claims-query');
        foreach ([PlatformClaimsController::MAX_SOURCES, PlatformClaimsController::MAX_SOURCES + 1] as $n) {
            $query = (object) ['claimed_conversions' => implode(',', array_map(static fn (int $i): string => "$i:1", range(1, $n)))];
            self::assertSame($n <= PlatformClaimsController::MAX_SOURCES, $claims->errors($query) === []);
            self::assertSame($n <= PlatformClaimsController::MAX_SOURCES, self::refusals('platform-claims-query', $query) === []);
        }
    }

    /** Each rule listed as beyond a schema is one the code has, on a body the schema passes. */
    public function testTheRulesBeyondTheSchemasAreTheCodes(): void
    {
        $row = self::cases('spend-ledger-write')->examples->one_row->rows[0];
        $with = static fn (array $over): stdClass => (object) array_merge(get_object_vars($row), $over);
        $csv = "subid,commission\n940418,25.50\n";
        $seen = [];
        foreach ([
            ['spend-ledger-write', ['rows' => [$with(['hour_start' => 4102444800])]]],
            ['spend-ledger-write', ['rows' => [$with(['currency' => 'EUR'])]]],
            ['spend-ledger-write', ['rows' => [$row, $row]]],
            ['spend-ledger-write', ['rows' => [$with(['spend' => 0.1234567])]]],
            ['conversion-upload', ['csv' => $csv, 'subid_column' => 2]],
            ['conversion-upload', ['csv' => $csv, 'subid_column' => 'click']],
            ['conversion-upload', ['csv' => $csv, 'subid_column' => 0, 'amount_column' => 0]],
            ['conversion-upload', ['csv' => "\nsubid,commission\n"]],
            ['platform-claims-query', ['claimed_conversions' => '3:1,3:2']],
            ['platform-claims-query', ['claimed_conversions' => '3:1', 'claimed_revenue' => '5:1']],
            ['platform-claims-query', ['claimed_conversions' => '3:1', 'click_only' => '1']],
        ] as [$name, $body]) {
            self::assertSame([], InterfaceSchemasTest::schema("current/$name")->errors(JsonSchema::fromPhp($body)));
            $payload = json_decode(json_encode($body, JSON_THROW_ON_ERROR), true);
            try {
                match ($name) {
                    'spend-ledger-write' => (new SpendLedgerController(new FakeMysqliConnection(), 7))->write($payload, true),
                    'conversion-upload' => (new UpdateController(new FakeMysqliConnection(), 7))->uploadRevenue($payload, true),
                    'platform-claims-query' => (new PlatformClaimsController(new FakeMysqliConnection(), 7))->claims($payload),
                };
                self::fail("$name took " . json_encode($body));
            } catch (ValidationException $e) {
                foreach (self::BEYOND[$name] as $rule) {
                    if (preg_grep($rule, $e->getFieldErrors()) !== []) {
                        $seen[$name][] = $rule;
                    }
                }
            }
        }
        foreach (self::BEYOND as $name => $rules) {
            self::assertEqualsCanonicalizing($rules, array_values(array_unique($seen[$name])), $name);
        }
    }

    /**
     * Each field of a body, where it is, and the limits its schema states.
     *
     * @return iterable<array{0: stdClass, 1: string, 2: stdClass}>
     */
    private static function fields(string $name): iterable
    {
        $schema = JsonSchema::decodeFile(self::file($name));
        $examples = self::cases($name)->examples;
        [$example, $objects] = match ($name) {
            'spend-ledger-write' => [$examples->one_row, ['' => $schema, '/rows/0' => $schema->{'$defs'}->row]],
            'conversion-create' => [$examples->full, ['' => $schema, '/items/0' => $schema->{'$defs'}->item, '/customer_crm' => $schema->properties->customer_crm]],
            'conversion-upload' => [$examples->named, ['' => $schema]],
            'platform-claims-query' => [$examples->two, ['' => $schema]],
        };
        foreach ($objects as $parent => $object) {
            foreach (get_object_vars($object->properties) as $field => $limits) {
                yield [$example, "$parent/$field", $limits];
            }
        }
        if ($name === 'conversion-create') {
            yield [$examples->reversal, '/reversal_id', $schema->properties->reversal_id];
            yield [$examples->reversal, '/status', $schema->properties->status];
        }
    }

    /** @return list<mixed> */
    private static function values(string $name, stdClass $limits): array
    {
        $values = ['', ' ', '0', '1', '-1', '1.5', '007', 'abc', '12abc', '1767225600', '1,000', '$5', 'USD', 'usd', 'reversed', 'custom',
            'Email_MD5', ' 1', '1e2', "a\nb", 'a b', 'é', 'a@example.com', '3:480', '3:480,5:1.25', '3:x', 'every', '3:480,3:1', '3:1.23456', ' 3:480 , 5:1 ', '0:4', 'true', '0.0000001'];
        if ($name !== 'platform-claims-query') {
            $values = [...$values, null, true, false, 0, 1, -1, 1.5, -0.5, 3600, 1767225600, [], [1], new stdClass(), (object) ['a' => 1], ['x', 'y']];
        }
        foreach ([$limits, ...($limits->anyOf ?? [])] as $one) {
            if (isset($one->maxLength)) {
                $values[] = str_repeat('a', $one->maxLength);
                $values[] = str_repeat('a', $one->maxLength + 1);
            }
            foreach (['minimum' => -1, 'maximum' => 1] as $limit => $past) {
                if (isset($one->{$limit}) && $name !== 'platform-claims-query') {
                    $values[] = $one->{$limit};
                    $values[] = $one->{$limit} + $past;
                }
            }
        }

        return $values;
    }

    // ─── What the code answers ──────────────────────────────────────────

    public function testTheSpendLedgerAnswersTheSchema(): void
    {
        $body = json_decode(json_encode(self::cases('spend-ledger-write')->examples->two_rows, JSON_THROW_ON_ERROR), true);
        $answer = (new SpendLedgerController(new FakeMysqliConnection(), 7))->write($body, true);
        self::assertSame(['dry_run' => true, 'received' => 2, 'inserted' => 2, 'replaced' => 0, 'unchanged' => 0], $answer['data']);
        self::assertAnswers('spend-ledger-write-answer', $answer);
    }

    public function testStagedChangesAnswerTheSchemaInEveryState(): void
    {
        $this->dir = sys_get_temp_dir() . '/p202-iface-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $db = $this->createMysqliMock([
            "SHOW COLUMNS FROM 202_api_keys LIKE 'scope'" => ['Field' => 'scope'],
            '202_api_keys' => ['user_id' => 5, 'user_active' => 1, 'scope' => '*'],
            '202_user_role' => [['role_name' => 'user']],
        ]);
        $changes = new StagedChangesController(new ServerStateStore($this->dir), Auth::fromRequest(['Authorization' => 'Bearer key'], $db), new \Api\V3\Support\AgentRemovals(static fn (): string => \Api\V3\Support\ScopeRefusal::API_KEY, false, null));

        $seen = [];
        $keep = static function (array $change) use (&$seen): string {
            self::assertAnswers('staged-change', $change);
            $seen[] = $change['status'];

            return $change['change_id'];
        };
        $applied = $keep($changes->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null)['data']);
        $dropped = $keep($changes->stage('DELETE', '/campaigns/42', [], ['data' => ['aff_campaign_id' => 42]])['data']);
        // A write to an ad platform is staged as the route that performs it.
        $external = $keep($changes->stage('POST', '/ad-connections/3/campaigns/cmp_7/pause', [], null)['data']);
        $changes->apply($applied, static fn (): array => ['data' => []]);
        $changes->discard($dropped);
        try {
            $changes->apply($external, static fn (): array => throw new \RuntimeException('the platform did not answer'));
        } catch (\Throwable) {
            // The record is what is read.
        }
        $unknown = $keep($changes->stage('POST', '/campaigns', ['aff_campaign_name' => 'A'], null)['data']);
        try {
            $changes->apply($unknown, static fn (): array => throw new WriteCommittedException('campaign', new \RuntimeException('the read back failed')));
        } catch (\Throwable) {
            // As above.
        }
        foreach ([$applied, $dropped, $external, $unknown] as $id) {
            $keep($changes->get($id)['data']);
        }
        foreach ($changes->list([])['data'] as $change) {
            $keep($change);
        }
        self::assertEqualsCanonicalizing(['staged', 'applied', 'discarded', 'apply_interrupted'], array_unique($seen));

        $statuses = array_filter(
            (new \ReflectionClass(StagedChangesController::class))->getConstants(),
            static fn (string $constant): bool => str_starts_with($constant, 'STATUS_'),
            ARRAY_FILTER_USE_KEY
        );
        self::assertEqualsCanonicalizing(array_values($statuses), JsonSchema::decodeFile(self::file('staged-change'))->properties->status->enum);
    }

    /** The alerts' own data is held to the schema where the detectors run, in tests/Alerts. */
    public function testWebhookEventsAnswerTheSchema(): void
    {
        self::assertEqualsCanonicalizing(
            MysqlWebhookRepository::KNOWN_EVENTS,
            JsonSchema::decodeFile(self::file('webhook-event'))->properties->event->enum
        );
        foreach (MysqlWebhookRepository::KNOWN_EVENTS as $event) {
            if (!str_starts_with($event, 'alert.')) {
                self::assertAnswers('webhook-event', MysqlWebhookRepository::envelope($event, ['a' => 1], 1798020000, StandardWebhook::newMessageId()));
            }
        }
        self::assertAlertAnswers(AlertNotifier::testAlert(7, 1798020000));
    }

    public function testClickIdsAreReadAsTheSchemaSays(): void
    {
        $schema = InterfaceSchemasTest::schema('current/click-subid');
        $cases = self::cases('click-subid');
        $values = [...array_values(get_object_vars($cases->examples)), null, true, 1.5, -1, 0, 1, '', '0', '1', '-1', '+1', ' 1', "1\n", '1.0',
            '9223372036854775807', '12345678901234567890', '1-1-0123456789ab', '1-0-0123456789ab', '0-1-0123456789ab', '1-1-0123456789abc', [], new stdClass()];
        foreach ($cases->refused as $case) {
            $values[] = InterfaceSchemasTest::changed($cases, $case);
        }
        foreach ($values as $value) {
            self::assertSame(ClickRef::parse($value) !== null, $schema->errors($value) === [], 'SubID ' . json_encode($value));
        }
        // Beyond a pattern: nineteen digits that no 64-bit id reaches.
        self::assertSame([], $schema->errors('9999999999999999999'));
        self::assertNull(ClickRef::parse('9999999999999999999'));

        $public = InterfaceSchemasTest::schema('current/click-public-id');
        $key = str_repeat('k', 32);
        foreach ([1, 940418, 10_000_000_000, PublicClickId::MAX_CLICK_ID] as $click) {
            $id = PublicClickId::issue($click, $key);
            self::assertSame([], $public->errors($id));
            self::assertSame($click, PublicClickId::clickOf($id, $key));
        }
        $cases = self::cases('click-public-id');
        foreach ($cases->refused as $case) {
            self::assertNull(PublicClickId::clickOf(InterfaceSchemasTest::changed($cases, $case), $key), $case->name);
        }
    }

    /** An alert a detector raised, as the notifier queues it. */
    public static function assertAlertAnswers(Alert $alert): void
    {
        self::assertAnswers('webhook-event', MysqlWebhookRepository::envelope(
            $alert->kind->value,
            $alert->payload() + ['url' => null, 'incident' => MysqlAlertStore::incidentId($alert) . ':' . $alert->incidentKey],
            1798020000,
            StandardWebhook::newMessageId()
        ));
    }

    /** @param array<string, mixed> $answer as the code hands it to json_encode() */
    public static function assertAnswers(string $name, array $answer): void
    {
        self::assertSame([], InterfaceSchemasTest::schema("current/$name")->errors(JsonSchema::fromPhp($answer)), json_encode($answer, JSON_THROW_ON_ERROR));
    }

    private static function cases(string $name): stdClass
    {
        return InterfaceSchemasTest::caseFiles()["current/$name"];
    }

    private static function file(string $name): string
    {
        return dirname(__DIR__, 2) . "/schemas/current/$name.schema.json";
    }
}
