<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\InsufficientScopeException;
use Api\V3\Support\AiConnect;
use Api\V3\Support\ScopeRefusal;
use Tests\Support\SourceScan;
use Tests\TestCase;

/**
 * A key keeps the scope it was made with, so every AI connection approved
 * before a release added to what connections may do is refused there: the
 * answer has to name the scope and say what grants it, and that differs for
 * a connection (approve it again) and any other key (a new key).
 * ScopeRefusalServedIntegrationTest holds the dispatcher to answering it.
 */
final class ScopeRefusalTest extends TestCase
{
    private const OLD_SENTENCE = "Insufficient API key scope for this operation: requires '%s' (key has: %s).";

    private function authWithScope(string $scope): Auth
    {
        $db = $this->createMysqliMock([
            "SHOW COLUMNS FROM 202_api_keys LIKE 'scope'" => ['Field' => 'scope'],
            '202_api_keys' => ['user_id' => 5, 'user_active' => 1, 'scope' => $scope],
            '202_user_role' => [['role_name' => 'admin']],
        ]);

        return Auth::fromRequest(['Authorization' => 'Bearer key'], $db);
    }

    private function refusal(Auth $auth, string $scope): InsufficientScopeException
    {
        try {
            $auth->requireScope($scope);
        } catch (InsufficientScopeException $e) {
            return $e;
        }
        self::fail("requireScope('$scope') passed");
    }

    /** A connection approved with "Read and change" before ppc-networks could be changed. */
    private static function oldWriteConnectionScope(): string
    {
        $scope = (string) AiConnect::scopeFor('write');
        self::assertStringContainsString('ppc-networks:write', $scope);

        return str_replace('ppc-networks:write', 'ppc-networks:read', $scope);
    }

    public function testRequireScopeNamesTheScopeAndTheKeysOwn(): void
    {
        $e = $this->refusal($this->authWithScope('read,campaigns:stage'), ' Campaigns:Write ');
        self::assertSame(403, $e->getCode());
        self::assertSame('campaigns:write', $e->requiredScope);
        self::assertSame(['read', 'campaigns:stage'], $e->keyScopes);
        self::assertSame(sprintf(self::OLD_SENTENCE, 'campaigns:write', 'read,campaigns:stage'), $e->getMessage());
    }

    public function testARoleRefusalIsNotAScopeRefusal(): void
    {
        $db = $this->createMysqliMock([
            '202_api_keys' => ['user_id' => 5, 'user_active' => 1],
            '202_user_role' => [['role_name' => 'user']],
        ]);
        $auth = Auth::fromRequest(['Authorization' => 'Bearer key'], $db);
        try {
            $auth->requireAdmin();
            self::fail('a user passed requireAdmin()');
        } catch (AuthException $e) {
            self::assertNotInstanceOf(InsufficientScopeException::class, $e);
            self::assertSame(403, $e->getCode());
        }
    }

    public function testAPlainKeyIsToldToMakeAKeyWithTheScope(): void
    {
        $e = $this->refusal($this->authWithScope('campaigns:read'), 'ppc-networks:write');
        [$message, $fields] = ScopeRefusal::answer($e, ScopeRefusal::API_KEY);

        $sentence = sprintf(self::OLD_SENTENCE, 'ppc-networks:write', 'campaigns:read');
        self::assertStringStartsWith($sentence . ' ', $message);
        self::assertSame([
            'code' => 'insufficient_scope',
            'required_scope' => 'ppc-networks:write',
            'key_scope' => 'campaigns:read',
            'key_source' => 'api_key',
            'remedy' => $fields['remedy'],
        ], $fields);
        self::assertStringEndsWith($fields['remedy'], $message);
        self::assertStringContainsString("make a key whose scope includes 'ppc-networks:write'", $fields['remedy']);
        self::assertStringContainsString('Personal Settings › API keys', $fields['remedy']);
        self::assertStringNotContainsString('Connect the AI app', $fields['remedy']);
    }

    public function testAConnectionApprovedEarlierIsToldToConnectAgain(): void
    {
        $e = $this->refusal($this->authWithScope(self::oldWriteConnectionScope()), 'ppc-networks:write');
        [$message, $fields] = ScopeRefusal::answer($e, ScopeRefusal::AI_CONNECTION);

        self::assertSame('ai_connection', $fields['key_source']);
        self::assertSame('ppc-networks:write', $fields['required_scope']);
        self::assertSame('write', $fields['connect_access']);
        self::assertStringContainsString('Connect the AI app again and choose "Read and change"', $fields['remedy']);
        self::assertStringNotContainsString('make a key', $fields['remedy']);
        self::assertStringEndsWith($fields['remedy'], $message);
    }

    public function testAConnectionIsNeverToldToChooseLessThanItHas(): void
    {
        // A "Read and change" connection staging a write it may not make yet,
        // and reading an area: the least access covering each is less than
        // what it holds, and choosing that would take its writes away.
        $writer = $this->authWithScope(self::oldWriteConnectionScope());
        foreach (['ppc-networks:stage', 'ppc-networks:read'] as $scope) {
            $e = new InsufficientScopeException($scope, $writer->scopes(), 'refused');
            [, $fields] = ScopeRefusal::answer($e, ScopeRefusal::AI_CONNECTION);
            self::assertSame('write', $fields['connect_access'], $scope);
        }
        $proposer = explode(',', (string) AiConnect::scopeFor('propose'));
        $e = new InsufficientScopeException('ppc-networks:read', $proposer, 'refused');
        self::assertSame('propose', ScopeRefusal::answer($e, ScopeRefusal::AI_CONNECTION)[1]['connect_access']);
        $e = new InsufficientScopeException('ppc-networks:stage', ['reports:read'], 'refused');
        [, $fields] = ScopeRefusal::answer($e, ScopeRefusal::AI_CONNECTION);
        self::assertSame('propose', $fields['connect_access']);
        self::assertStringContainsString('choose "Read, and propose changes"', $fields['remedy']);
    }

    public function testAScopeNoConnectionCanHoldIsNotSentToConnectAgain(): void
    {
        $scope = (string) AiConnect::scopeFor('write');
        foreach (['users:write', 'system:read', 'sync:write', 'write'] as $needed) {
            $e = new InsufficientScopeException($needed, explode(',', $scope), 'refused');
            [, $fields] = ScopeRefusal::answer($e, ScopeRefusal::AI_CONNECTION);
            self::assertArrayHasKey('connect_access', $fields);
            self::assertNull($fields['connect_access'], $needed);
            self::assertStringContainsString("No AI connection's key can hold '$needed'", $fields['remedy']);
            self::assertStringNotContainsString('choose "', $fields['remedy']);
        }
    }

    public function testCustomerLtvSaysToTickTheCustomerRecords(): void
    {
        $tick = 'under Advanced tick "' . AiConnect::CUSTOMER_RECORDS_LABEL . '"';
        foreach (AiConnect::ACCESSES as $access) {
            $e = $this->refusal($this->authWithScope((string) AiConnect::scopeFor($access)), 'ltv:read');
            [$message, $fields] = ScopeRefusal::answer($e, ScopeRefusal::AI_CONNECTION);
            self::assertSame($access, $fields['connect_access'], $access);
            self::assertTrue($fields['connect_customer_records'], $access);
            self::assertStringContainsString(
                'choose "' . AiConnect::ACCESS_LABELS[$access] . '" on the approval page, and ' . $tick . '.',
                $fields['remedy']
            );
            self::assertStringEndsWith($fields['remedy'], $message);
        }
        // A plain key is told to make a key, not to tick anything.
        $e = $this->refusal($this->authWithScope('reports:read'), 'ltv:read');
        [, $fields] = ScopeRefusal::answer($e, ScopeRefusal::API_KEY);
        self::assertArrayNotHasKey('connect_customer_records', $fields);
        self::assertStringNotContainsString('Advanced', $fields['remedy']);
    }

    public function testAConnectionKeepsItsCustomerRecordsWhenApprovedAgain(): void
    {
        $tick = 'under Advanced tick "' . AiConnect::CUSTOMER_RECORDS_LABEL . '"';
        $ticked = str_replace('ppc-networks:write', 'ppc-networks:read', (string) AiConnect::scopeFor('write', true));
        $e = $this->refusal($this->authWithScope($ticked), 'ppc-networks:write');
        [, $fields] = ScopeRefusal::answer($e, ScopeRefusal::AI_CONNECTION);
        self::assertSame('write', $fields['connect_access']);
        self::assertTrue($fields['connect_customer_records']);
        self::assertStringContainsString($tick, $fields['remedy']);
        // Without them, approving again does not add them.
        $e = $this->refusal($this->authWithScope(self::oldWriteConnectionScope()), 'ppc-networks:write');
        [, $fields] = ScopeRefusal::answer($e, ScopeRefusal::AI_CONNECTION);
        self::assertFalse($fields['connect_customer_records']);
        self::assertStringNotContainsString('Advanced', $fields['remedy']);
        // Nor where no connection can hold the scope.
        $e = new InsufficientScopeException('users:write', explode(',', $ticked), 'refused');
        [, $fields] = ScopeRefusal::answer($e, ScopeRefusal::AI_CONNECTION);
        self::assertNull($fields['connect_access']);
        self::assertFalse($fields['connect_customer_records']);
        self::assertStringNotContainsString('Advanced', $fields['remedy']);
    }

    public function testAKeyOfUnknownSourceIsGivenBothRemedies(): void
    {
        $e = $this->refusal($this->authWithScope(self::oldWriteConnectionScope()), 'ppc-networks:write');
        [, $fields] = ScopeRefusal::answer($e, ScopeRefusal::UNKNOWN);

        self::assertSame('unknown', $fields['key_source']);
        self::assertSame('write', $fields['connect_access']);
        self::assertStringContainsString('choose "Read and change"', $fields['remedy']);
        self::assertStringContainsString("make a key whose scope includes 'ppc-networks:write'", $fields['remedy']);
    }

    public function testEveryAccessTheRemedyNamesIsOnTheApprovalPage(): void
    {
        self::assertSame(AiConnect::ACCESSES, array_keys(AiConnect::ACCESS_LABELS));
        $page = (string) file_get_contents(dirname(__DIR__, 3) . '/202-account/connect-ai.php');
        foreach (AiConnect::ACCESSES as $access) {
            self::assertStringContainsString("AiConnect::ACCESS_LABELS['$access']", $page, $access);
        }
    }

    public function testAccessCoveringFollowsWhatEachAccessMints(): void
    {
        foreach (AiConnect::READ_AREAS as $area) {
            self::assertSame('read', AiConnect::accessCovering("$area:read"), $area);
            $changes = in_array($area, AiConnect::WRITE_AREAS, true);
            self::assertSame($changes ? 'write' : null, AiConnect::accessCovering("$area:write"), $area);
            self::assertSame($changes ? 'propose' : null, AiConnect::accessCovering("$area:stage"), $area);
        }
        foreach (['users:read', 'system:write', 'sync:read', 'read', 'write', 'stage', '*'] as $scope) {
            self::assertNull(AiConnect::accessCovering($scope), $scope);
            self::assertFalse(AiConnect::coveringNeedsCustomerRecords($scope), $scope);
        }
        foreach (AiConnect::OPT_IN_READ_AREAS as $area) {
            self::assertSame('read', AiConnect::accessCovering("$area:read"), $area);
            self::assertTrue(AiConnect::coveringNeedsCustomerRecords("$area:read"), $area);
            self::assertNull(AiConnect::accessCovering("$area:write"), $area);
            self::assertNull(AiConnect::accessCovering("$area:stage"), $area);
        }
        self::assertFalse(AiConnect::coveringNeedsCustomerRecords('reports:read'));
    }

    public function testAConnectionsLabelIsKnownForOne(): void
    {
        self::assertTrue(AiConnect::isConnectionLabel(AiConnect::label('Claude')));
        // label() cuts at 100 characters; the prefix survives any name.
        self::assertTrue(AiConnect::isConnectionLabel(AiConnect::label(str_repeat('x', 100))));
        foreach ([null, '', 'ai: lower case', 'My key', ' AI: leading space'] as $label) {
            self::assertFalse(AiConnect::isConnectionLabel($label), var_export($label, true));
        }
    }

    /** @return array<string, mixed> */
    private static function labelRow(?string $label): array
    {
        return ['label' => $label];
    }

    public function testKeySourceReadsTheKeysLabel(): void
    {
        $cases = [
            'a connection' => [self::labelRow(AiConnect::label('Claude')), ScopeRefusal::AI_CONNECTION],
            'no label' => [self::labelRow(null), ScopeRefusal::API_KEY],
            'another label' => [self::labelRow('CI deploy'), ScopeRefusal::API_KEY],
        ];
        foreach ($cases as $name => [$row, $want]) {
            $db = $this->createMysqliMock([
                "SHOW COLUMNS FROM 202_api_keys LIKE 'label'" => ['Field' => 'label'],
                'SELECT label FROM 202_api_keys' => $row,
            ]);
            self::assertSame($want, ScopeRefusal::keySource($db, 'key', 5), $name);
        }
    }

    public function testKeySourceBeforeTheLabelColumnIsAPlainKey(): void
    {
        $db = $this->createMysqliMock(["SHOW COLUMNS FROM 202_api_keys LIKE 'label'" => []]);
        self::assertSame(ScopeRefusal::API_KEY, ScopeRefusal::keySource($db, 'key', 5));
    }

    public function testKeySourceThatCannotBeReadIsUnknownNotAPlainKey(): void
    {
        $removed = $this->createMysqliMock([
            "SHOW COLUMNS FROM 202_api_keys LIKE 'label'" => ['Field' => 'label'],
            'SELECT label FROM 202_api_keys' => [],
        ]);
        self::assertSame(ScopeRefusal::UNKNOWN, ScopeRefusal::keySource($removed, 'key', 5));

        /** @var \mysqli&\PHPUnit\Framework\MockObject\MockObject $failing */
        $failing = $this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock();
        $failing->method('prepare')->willReturn(false);
        $log = ini_set('error_log', '/dev/null');
        try {
            self::assertSame(ScopeRefusal::UNKNOWN, ScopeRefusal::keySource($failing, 'key', 5));
        } finally {
            ini_set('error_log', (string) $log);
        }
    }

    /**
     * keySource() reads "AI: " as a connection's label because AiConnect is
     * the only writer of a label that starts so. The other writers are held
     * to that: a name a person gives a key goes through
     * ApiKeyStore::labelFrom(), which refuses the prefix, and Replace carries
     * a label over only after refusing a connection's key. A writer not
     * listed here fails until the reading is decided again.
     */
    public function testOnlyTheAiConnectionWritesAKeysLabel(): void
    {
        $write = '/(?:INSERT\s+INTO|UPDATE|REPLACE\s+INTO)\s+`?202_api_keys`?[^;]*?\blabel\b/is';
        $writers = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (preg_match($write, $source) === 1) {
                $writers[] = $path;
            }
        }
        // No literal statement writes it: ApiKeyStore::insert() builds the one
        // that does, from its fifth argument.
        self::assertSame([], $writers);
        self::assertStringContainsString(
            "\$add('label', 's', \$label)",
            (string) file_get_contents(dirname(__DIR__, 3) . '/202-config/User/ApiKeyStore.php')
        );

        $labelled = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (preg_match_all('/ApiKeyStore::insert\(([^;]*)\);/', $source, $calls) < 1) {
                continue;
            }
            foreach ($calls[1] as $args) {
                $parts = array_map('trim', explode(',', $args));
                if (count($parts) >= 5 && $parts[4] !== 'null') {
                    $labelled[] = $path;
                }
            }
        }
        $labelled = array_values(array_unique($labelled));
        sort($labelled);
        // And ApiKeyStore::replace(), which calls self::insert() (below).
        self::assertSame(
            [
                '202-account/account.php',
                '202-config/Extension/ExtensionLifecycle.php',
                'api/v3/Controllers/UsersController.php',
                'api/v3/Support/AiConnect.php',
                'api/v3/Support/AppSignIn.php',
            ],
            $labelled
        );

        // An app's sign-in is labelled with the name its link gives, which
        // readRequest() refuses when the label would read as a connection's.
        $link = static fn (string $app): array => [
            'redirect_uri' => 'http://127.0.0.1:49152/callback', 'state' => str_repeat('s', 22),
            'code_challenge' => str_repeat('c', 43), 'code_challenge_method' => 'S256',
            'client_name' => $app, 'device_name' => 'Mac', 'install' => 'https://track.example/',
        ];
        self::assertIsArray(\Api\V3\Support\AppSignIn::readRequest($link('Desktop')));
        foreach (['AI:', 'AI: Claude', ' ai:claude', 'Ai: x'] as $app) {
            $refused = \Api\V3\Support\AppSignIn::readRequest($link($app));
            self::assertIsString($refused, $app);
            self::assertStringContainsString('cannot start with "AI:"', $refused);
        }

        $root = dirname(__DIR__, 3);
        $page = (string) file_get_contents($root . '/202-account/account.php');
        self::assertSame(1, substr_count($page, 'ApiKeyStore::insert('));
        self::assertStringContainsString(
            "\$newKeyLabel = \\Prosper202\\User\\ApiKeyStore::labelFrom(\$_POST['rest_api_key_label'] ?? '');",
            $page
        );
        self::assertStringContainsString('$newKey, null, $newKeyLabel, $keyCreated);', $page);
        self::assertFalse(\Prosper202\User\ApiKeyStore::labelFrom(AiConnect::LABEL_PREFIX . 'Claude'));
        self::assertFalse(\Prosper202\User\ApiKeyStore::labelFrom(strtolower(AiConnect::LABEL_PREFIX) . 'claude'));

        $api = (string) file_get_contents($root . '/api/v3/Controllers/UsersController.php');
        self::assertSame(1, substr_count($api, 'ApiKeyStore::insert('));
        self::assertStringContainsString(
            "\$keyLabel = isset(\$payload['label']) ? ApiKeyStore::labelFrom(\$payload['label']) : null;",
            $api
        );
        self::assertStringContainsString('$key, $storedScope, $keyLabel, $now);', $api);

        $store = (string) file_get_contents($root . '/202-config/User/ApiKeyStore.php');
        self::assertSame(1, substr_count($store, 'self::insert('));
        $refuses = 'if (AiConnect::isConnectionLabel($label)) {' . "\n" . '                throw new \DomainException(';
        $refusal = strpos($store, $refuses);
        self::assertNotFalse($refusal);
        self::assertLessThan(strpos($store, 'self::insert($db, $userId, $newKey, $scope, $label, $now);'), $refusal);
    }
}
