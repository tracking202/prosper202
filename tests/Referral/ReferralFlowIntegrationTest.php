<?php

declare(strict_types=1);

namespace Tests\Referral;

use Api\V3\Controllers\ConversionsController;
use Api\V3\Controllers\ReferralController;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Click\ClickRef;
use Prosper202\Database\Connection;
use Prosper202\Referral\ClickCommitment;
use Prosper202\Referral\Envelope;
use Prosper202\Referral\EventLedger;
use Prosper202\Referral\KeyDocument;
use Prosper202\Referral\LinkTokens;
use Prosper202\Referral\MerchantDocuments;
use Prosper202\Referral\MerchantKeys;
use Prosper202\Referral\ReferralHash;
use Prosper202\Referral\ReferralIdentity;
use Prosper202\Referral\ReferralKeys;
use Prosper202\Referral\ReferralSettings;
use Prosper202\Referral\ReferralToken;
use Prosper202\Referral\Registry;
use Prosper202\Referral\RemoteJson;
use Prosper202\Referral\Witness;

/** @group integration */
final class ReferralFlowIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 9871;
    private const OTHER = 9872;
    private const START = 1792570000;
    private const NOW = self::START + 7200;

    private Connection $conn;
    private ReferralKeys $keys;
    private string $referrer;
    /** @var array<string, array{status: int, body: string}> answers by URL */
    private array $web = [];
    /** @var list<string> */
    private array $asked = [];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clean();
            self::$db->close();
            self::$db = null;
        }
        ReferralIdentity::readFrom(null);
    }

    protected function setUp(): void
    {
        $db = self::requireScratch();
        self::clean();
        self::user(self::USER);
        self::user(self::OTHER);
        $this->conn = new Connection($db);
        $this->keys = new ReferralKeys($this->conn);
        $this->referrer = $this->keys->ensure('api', self::START);
        ReferralIdentity::readFrom($this->keys->referrerId(...));
        $this->web = [];
        $this->asked = [];
    }

    public function testALinkCarriesTheTokenOnlyWhereItIsAskedForOrSwitchedOn(): void
    {
        self::click(201);
        $url = 'https://n.example/?s1=[[subid]]&ref=[[t202ref]]&k=[[t202kw]]';
        $plain = LinkTokens::forStoredClick($this->conn, $url, self::USER, 201);
        self::assertSame(1, preg_match('/ref=([0-9a-f-]+)&/', $plain, $m));
        self::assertSame("https://n.example/?s1=[[subid]]&ref={$m[1]}&k=[[t202kw]]", $plain, 'the subid is left for the bare id');
        self::assertSame('https://n.example/?s1=[[subid]]', LinkTokens::forStoredClick($this->conn, 'https://n.example/?s1=[[subid]]', self::USER, 201));

        (new ReferralSettings($this->conn))->setEmitsToken(self::USER, true, self::START);
        self::assertSame("https://n.example/?s1={$m[1]}", LinkTokens::forStoredClick($this->conn, 'https://n.example/?s1=[[subid]]', self::USER, 201));

        $token = ReferralToken::parse($m[1]);
        self::assertNotNull($token);
        self::assertSame([$this->referrer, 201], [$token->referrerId, $token->clickId]);
        self::assertTrue($token->matches(self::scalar('SELECT commitment FROM 202_ledger_records WHERE click_id = 201')));
        self::assertSame(201, ClickRef::plain($m[1]));
        self::assertSame(201, ClickRef::plain('201'), 'a bare id still reads');
        self::assertNull(ClickRef::plain('ffffffffffff' . substr($m[1], 12)), 'another install\'s click ids are not ours');
    }

    /** connect2.php's functions as shipped, lifted out of the bootstrap. */
    public function testAStoredClicksUrlIsFilledByTheRedirectsOwnFunction(): void
    {
        self::click(201);
        require_once __DIR__ . '/../Config/fixtures/lift-function.php';
        foreach (['p202FillReferralToken', 'replaceTrackerPlaceholders', 'replaceClickPlaceholders', 'p202ClickUrlTokens', 'replaceTokens'] as $name) {
            if (!function_exists($name)) {
                eval(lift_function(__DIR__ . '/../../202-config/connect2.php', $name));
            }
        }
        $token = LinkTokens::forStoredClick($this->conn, '[[t202ref]]', self::USER, 201);

        self::assertNotNull(ReferralToken::parse($token));
        self::assertSame(
            "https://n.example/?s1=201&t=$token",
            replaceTrackerPlaceholders(self::$db, 'https://n.example/?s1=[[subid]]&t=[[t202ref]]', '201', self::USER)
        );
        self::assertSame(
            'https://n.example/?s1=12abc&t=12abc',
            replaceTrackerPlaceholders(self::$db, 'https://n.example/?s1=[[subid]]&t=[[t202ref]]', '12abc', self::USER),
            'no click id: what [[subid]] holds'
        );
    }

    public function testATokenOfAnotherAccountsClickIsNotMade(): void
    {
        self::click(201);
        self::assertSame('[[t202ref]]', LinkTokens::forStoredClick($this->conn, '[[t202ref]]', self::OTHER, 201));
        self::assertSame('0', self::scalar('SELECT COUNT(*) FROM 202_ledger_records'));
    }

    public function testATokenMadeBeforeTheClickIsWrittenIsTheOneTheLedgerSeals(): void
    {
        $ledger = new EventLedger($this->conn, $this->keys);
        $ledger->run(self::START + 60, static fn (): int => self::START);
        $made = LinkTokens::forNewClick($this->conn, '[[t202ref]]', self::USER, 201, static fn (): ClickCommitment
            => ClickCommitment::click(201, self::USER, self::START + 5, 7, 3, 0, '0.10000', '40.00000', false, false));
        self::click(201, self::START + 5);
        LinkTokens::store($this->conn, self::USER, 201, $made['made']);
        $ledger->run(self::NOW + 60, static fn (): int => self::NOW);
        $token = ReferralToken::parse($made['url']);
        self::assertNotNull($token);
        self::assertTrue($token->matches(self::scalar('SELECT commitment FROM 202_ledger_entries WHERE seq = 1')));
        self::assertSame([], $ledger->verify()['problems']);
    }

    public function testABrokenRecordKeepsTheBareId(): void
    {
        self::click(201);
        $log = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
        try {
            $new = LinkTokens::forNewClick($this->conn, '[[t202ref]]', self::USER, 201, static fn () => throw new \RuntimeException('no'));
        } finally {
            ini_set('error_log', $log);
        }
        self::assertSame('[[t202ref]]', $new['url']);
    }

    public function testAReceiptIsFiledOnceAgainstItsClick(): void
    {
        [$token, $merchant] = $this->tokenAndMerchant();
        $receipt = self::receipt($merchant, $token);
        self::assertSame(201, $this->file($receipt)['status']);
        self::assertSame(200, $this->file($receipt)['status'], 'sent again');
        self::assertSame(403, $this->file(self::receipt(sodium_crypto_sign_keypair(), $token))['status'], 'its words, under another signature');
        self::assertSame(['https://shop.example/.well-known/referral-keys/'], $this->asked, 'the keys are read once');
        self::assertSame(409, $this->file(self::receipt($merchant, $token, ['amount' => '900.00']))['status']);
        $kept = $this->documents()->list(self::USER, 201, null, 10);
        self::assertSame([['receipt', 'shop.example', 89.5, 'USD', 'last_touch']], array_map(
            static fn (array $d): array => [$d['kind'], $d['merchant'], $d['amount'], $d['currency'], $d['rule']],
            $kept
        ));
        self::assertSame([], $this->documents()->list(self::OTHER, 201, null, 10));
        self::assertSame('0', self::scalar('SELECT COUNT(*) FROM 202_conversion_logs WHERE user_id = ' . self::USER), 'no conversion is recorded');

        $ack = self::signed($merchant, Envelope::ACK, ['v' => 1, 'merchant' => 'shop.example', 'token' => $token, 'seen_at' => self::START + 9]);
        self::assertSame(201, $this->file($ack)['status']);
        self::assertSame(200, $this->file($ack)['status']);
    }

    public function testWhatIsNotTheMerchantsIsRefused(): void
    {
        [$token, $merchant] = $this->tokenAndMerchant();
        $other = sodium_crypto_sign_keypair();
        self::assertSame(403, $this->file(self::receipt($other, $token))['status'], 'a key the domain does not publish');
        $envelope = json_decode(self::receipt($merchant, $token), true);
        $envelope['payload'] = base64_encode(str_replace('89.50', '99.50', (string) base64_decode($envelope['payload'], true)));
        self::assertSame(403, $this->file((string) json_encode($envelope))['status'], 'changed after it was signed');
        self::assertSame(400, $this->file('{"a":1}')['status']);
        self::assertSame(400, $this->file(self::receipt($merchant, $token, ['completed_at' => self::NOW + 9999]))['status']);
        self::assertSame(400, $this->file(self::receipt($merchant, $token, ['completed_at' => self::START - 9999]))['status']);

        $this->asked = [];
        $wrong = substr($token, 0, -1) . ($token[-1] === '0' ? '1' : '0');
        self::assertSame(404, $this->file(self::receipt($merchant, $wrong))['status'], 'the commitment is not the click\'s');
        self::assertSame(404, $this->file(self::receipt($merchant, 'ffffffffffff' . substr($token, 12)))['status'], 'another referrer\'s');
        self::assertSame([], $this->asked, 'nobody without a token of ours has this server fetch');

        // Published under another name: the domain's document names a different merchant.
        $this->publish('shop.example', $merchant, 'elsewhere.example');
        self::q('DELETE FROM 202_referral_merchant_keys');
        self::assertSame(403, $this->file(self::receipt($merchant, $token))['status']);
        self::assertSame('0', self::scalar('SELECT COUNT(*) FROM 202_referral_documents'));
    }

    public function testAConversionIsWrittenAndFoundByItsToken(): void
    {
        [$token] = $this->tokenAndMerchant();
        $api = new ConversionsController($this->conn->writeConnection(), self::USER);
        $made = $api->create(['click_id' => $token, 'payout' => 3, 'transaction_id' => 'n-1']);
        self::assertSame(201, $made['data']['click_id']);
        self::assertSame([201], array_column($api->list(['click_id' => strtoupper($token)])['data'], 'click_id'));
        $this->expectException(\Api\V3\Exception\ValidationException::class);
        $api->create(['click_id' => 'ffffffffffff' . substr($token, 12), 'payout' => 3]);
    }

    /** m2183.example shares shop.example's slot in the key cache. */
    public function testADomainThatTakesAnothersPlaceInTheCacheNeverAnswersForIt(): void
    {
        [$token, $merchant] = $this->tokenAndMerchant();
        $other = sodium_crypto_sign_keypair();
        $this->publish('m2183.example', $other, 'm2183.example');
        $theirs = self::receipt($other, $token, ['merchant' => 'm2183.example']);
        self::assertSame(201, $this->file($theirs)['status']);
        self::assertSame(201, $this->file(self::receipt($merchant, $token))['status']);
        self::assertSame(403, $this->file(self::receipt($merchant, $token, ['merchant' => 'm2183.example']))['status']);
        self::assertSame(200, $this->file($theirs)['status']);
        self::assertSame('1', self::scalar('SELECT COUNT(*) FROM 202_referral_merchant_keys'));

        // Its keys gone, the domain that evicted it does not lend its document.
        $this->web = [];
        self::assertSame(503, $this->file(self::receipt($merchant, $token))['status']);
    }

    public function testAMerchantWhoseKeysCannotBeReadIsAskedToSendAgain(): void
    {
        [$token, $merchant] = $this->tokenAndMerchant();
        $this->web = [];
        $log = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
        try {
            self::assertSame(503, $this->file(self::receipt($merchant, $token))['status']);
            self::assertSame(503, $this->file(self::receipt($merchant, $token))['status']);
            self::assertCount(1, $this->asked, 'a domain that failed is not asked again at once');
            $this->publish('shop.example', $merchant, 'shop.example');
            self::assertSame(201, $this->file(self::receipt($merchant, $token), self::NOW + 61)['status']);
        } finally {
            ini_set('error_log', $log);
        }
    }

    public function testAClaimSignsThePeriodsCountedClicks(): void
    {
        // The controller reads the clock itself.
        $start = time() - 9000;
        foreach ([201 => 0, 202 => 1, 203 => 0] as $id => $bot) {
            self::click($id, $start + $id, $bot);
        }
        $campaign = self::campaign(self::USER);
        self::q("UPDATE 202_clicks SET aff_campaign_id = $campaign WHERE user_id = " . self::USER);
        $foreign = self::campaign(self::OTHER);
        $ledger = new EventLedger($this->conn, $this->keys);
        $ledger->run($start + 60, static fn (): int => $start);
        $ledger->run($start + 7260, static fn (): int => $start + 7200);
        self::q('DELETE FROM 202_ledger_records WHERE click_id = 203');
        $api = new ReferralController(self::$db, self::USER);
        $body = ['merchant' => 'shop.example', 'time_from' => $start, 'time_to' => $start + 7200, 'campaign_ids' => [$campaign]];

        $claim = $api->createClaim($body)['data'];
        self::assertSame([1, 1], [$claim['clicks'], $claim['clicks_without_record']], 'the bot is left out and the unrecorded click counted');
        $payload = KeyDocument::parse($this->keys->document(null))->open($claim['document'], Envelope::CLAIM);
        self::assertNotNull($payload, 'the published key vouches for it');
        $signed = json_decode($payload, true);
        self::assertSame([$this->referrer, 'shop.example', [201]], [$signed['referrer'], $signed['merchant'], array_column($signed['clicks'], 'click')]);
        self::assertSame(substr($signed['clicks'][0]['commitment'], 0, 15), substr($signed['clicks'][0]['token'], -15));
        self::assertSame(2, $api->createClaim($body + ['include_excluded' => true])['data']['clicks']);
        self::assertNull((new \Prosper202\Referral\Claims($this->conn, $this->keys))->get(self::OTHER, $claim['claim_id']));

        foreach (['campaign_ids' => ['campaign_ids' => [$foreign]], 'merchant' => ['merchant' => 'https://shop.example'], 'time_to' => ['time_to' => time()]] as $field => $change) {
            try {
                $api->createClaim($change + $body);
                self::fail("$field was accepted");
            } catch (ValidationException $e) {
                self::assertSame([$field], array_keys($e->getFieldErrors()));
            }
        }
        self::q('UPDATE 202_clicks SET click_bot = 1 WHERE user_id = ' . self::USER);
        try {
            $api->createClaim($body);
            self::fail('a claim of nothing was signed');
        } catch (ValidationException $e) {
            self::assertStringStartsWith('the campaigns sent no clicks in the period that were not bots', $e->getFieldErrors()['time_from']);
        }
    }

    public function testTheWitnessDatesTheNewestHead(): void
    {
        $ledger = new EventLedger($this->conn, $this->keys);
        $ledger->run(self::START + 60, static fn (): int => self::START);
        self::click(201);
        $ledger->run(self::NOW + 60, static fn (): int => self::NOW);
        self::assertNull($this->witness()->submit(self::NOW), 'none is set by default');
        self::assertSame([], $this->asked);

        $pair = sodium_crypto_sign_keypair();
        $settings = new ReferralSettings($this->conn);
        $settings->setInstall(['witness_url' => 'https://witness.example/date', 'witness_public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'registry_open' => false, 'registry_url' => null], self::NOW);
        $checkpoint = self::scalar('SELECT envelope FROM 202_ledger_checkpoints');
        $log = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
        try {
            foreach (['another checkpoint' => [$pair, 'x'], 'another key' => [sodium_crypto_sign_keypair(), $checkpoint]] as $what => [$signer, $about]) {
                $this->web['https://witness.example/date'] = ['status' => 200, 'body' => self::signed($signer, Envelope::WITNESS, [
                    'v' => 1, 'checkpoint' => hash('sha256', $about), 'at' => self::NOW + 1,
                ])];
                self::assertNull($this->witness()->submit(self::NOW), $what);
            }
        } finally {
            ini_set('error_log', $log);
        }
        self::assertNull($ledger->status()['witnessed']);
        $this->web['https://witness.example/date'] = ['status' => 200, 'body' => self::signed($pair, Envelope::WITNESS, [
            'v' => 1, 'checkpoint' => hash('sha256', $checkpoint), 'at' => self::NOW + 1,
        ])];
        self::assertSame(1, $this->witness()->submit(self::NOW));
        self::assertSame(['entry' => 1, 'at' => self::NOW + 1], $ledger->status()['witnessed']);
        $asked = count($this->asked);
        self::assertNull($this->witness()->submit(self::NOW + 60), 'a dated head is not sent again');
        self::assertCount($asked, $this->asked);
    }

    public function testTheRegistryAnswersByReferrerIdAndKeepsTheFirstKeysOwner(): void
    {
        $registry = new Registry($this->conn, $this->remote());
        $published = fn (): string => (string) json_encode($this->keys->document(null));
        $this->web['https://track.example/.well-known/referral-keys/'] = ['status' => 200, 'body' => $published()];
        self::assertSame($this->referrer, $registry->register('track.example', self::NOW));
        $entry = $registry->find($this->referrer);
        self::assertSame(['track.example', $this->referrer], [$entry['domain'] ?? null, $entry['document']['referrer'] ?? null]);
        self::assertNull($registry->find('ffffffffffff'));

        $before = $published();
        $this->keys->rotate(true, null, 'api', self::NOW + 10);
        $this->web['https://track.example/.well-known/referral-keys/'] = ['status' => 200, 'body' => $published()];
        self::assertSame(0, $registry->refresh(self::NOW + 3600, PHP_INT_MAX), 'not due yet');
        self::assertSame(1, $registry->refresh(self::NOW + 90000, PHP_INT_MAX));
        self::assertTrue($registry->find($this->referrer)['document']['keys'][0]['revoked'] ?? null);

        // The document from before the revocation, served again.
        $this->web['https://track.example/.well-known/referral-keys/'] = ['status' => 200, 'body' => $before];
        try {
            $registry->register('track.example', self::NOW + 90001);
            self::fail('a revoked key was trusted again');
        } catch (\Prosper202\Referral\InvalidDocument $e) {
            self::assertStringContainsString('older than the one registered', $e->getMessage());
        }

        // Another install, asking this registry.
        $url = 'https://registry.example/api/v3/referral/registry';
        self::q('DELETE FROM 202_referral_registry');
        $this->web[$url . '/' . $this->referrer] = ['status' => 200, 'body' => (string) json_encode(['data' => ['domain' => 'track.example', 'document' => json_decode($published())]])];
        self::assertSame(['registry.example', 'track.example'], array_values(array_intersect_key(
            $registry->resolve($this->referrer, $url) ?? [],
            ['source' => 1, 'domain' => 1]
        )));
        $this->web[$url . '/ffffffffffff'] = $this->web[$url . '/' . $this->referrer];
        $this->expectExceptionMessage('the registry answered with the keys of ' . $this->referrer);
        $registry->resolve('ffffffffffff', $url);
    }

    public function testRegisteringSaysWhatTheRegistryAnswered(): void
    {
        $url = 'https://registry.example/api/v3/referral/registry';
        self::q("REPLACE INTO 202_users_pref SET user_id = 1, user_tracking_domain = 'track.example'");
        $api = new ReferralController(self::$db, self::USER, $this->remote());
        $api->updateSettings(['registry_url' => $url], static fn () => null, static fn () => null);
        $this->web[$url] = ['status' => 200, 'body' => (string) json_encode(['data' => ['referrer' => $this->referrer]])];
        self::assertSame($this->referrer, $api->register([])['data']['referrer']);

        $statuses = [];
        foreach (['refused' => ['status' => 409, 'body' => '{"message":"keys is not valid"}'], 'not reached' => ['status' => 0, 'body' => '', 'error' => 'timed out']] as $answer) {
            $this->web[$url] = $answer;
            try {
                $api->register([]);
                self::fail('a registry that did not list the domain was believed');
            } catch (UpstreamUnavailableException $e) {
                $statuses[] = [$e->getCode(), $e->retryAfter, $e->getMessage()];
            }
        }
        self::assertSame([
            [502, null, 'The registry did not list track.example (HTTP 409): keys is not valid'],
            [503, 60, 'registry.example could not be asked: timed out'],
        ], $statuses);
    }

    /** @return array{string, string} a token of click 201 and the keypair shop.example publishes */
    private function tokenAndMerchant(): array
    {
        self::click(201);
        $pair = sodium_crypto_sign_keypair();
        $this->publish('shop.example', $pair, 'shop.example');

        return [LinkTokens::forStoredClick($this->conn, '[[t202ref]]', self::USER, 201), $pair];
    }

    private function publish(string $domain, string $pair, string $merchant): void
    {
        $public = sodium_crypto_sign_publickey($pair);
        $this->web['https://' . $domain . '/.well-known/referral-keys/'] = ['status' => 200, 'body' => (string) json_encode([
            'v' => 1, 'merchant' => $merchant, 'keys' => [[
                'id' => ReferralHash::keyId($public), 'alg' => 'Ed25519', 'public' => base64_encode($public),
                'from' => self::START, 'until' => null, 'handover' => null,
            ]],
        ])];
    }

    /** @param array<string, mixed> $change */
    private static function receipt(string $pair, string $token, array $change = []): string
    {
        return self::signed($pair, Envelope::RECEIPT, $change + [
            'v' => 1, 'merchant' => 'shop.example', 'order' => ReferralHash::orderHash('shop.example', '1001'), 'amount' => '89.50',
            'currency' => 'USD', 'completed_at' => self::START + 600, 'credited' => ['token' => $token, 'rule' => 'last_touch'],
        ]);
    }

    /** @param array<string, mixed> $payload */
    private static function signed(string $pair, string $type, array $payload): string
    {
        return (string) json_encode(Envelope::sign($type, (string) json_encode($payload), sodium_crypto_sign_secretkey($pair)));
    }

    /** @return array{status: int, message: string} */
    private function file(string $body, int $now = self::NOW): array
    {
        return $this->documents()->file($body, $this->keys, $now);
    }

    private function documents(): MerchantDocuments
    {
        return new MerchantDocuments($this->conn, new MerchantKeys($this->conn, $this->remote()));
    }

    private function witness(): Witness
    {
        return new Witness($this->conn, $this->remote());
    }

    private function remote(): RemoteJson
    {
        return new RemoteJson(new WebhookSender(
            new WebhookGuard(static fn (string $host): array => ['93.184.216.34'], ''),
            function (array $options): array {
                $url = (string) $options[CURLOPT_URL];
                $this->asked[] = $url;

                return ($this->web[$url] ?? ['status' => 404, 'body' => '{}'])
                    + ['error' => null, 'primary_ip' => '93.184.216.34', 'location' => null];
            }
        ));
    }

    private static function click(int $id, int $time = self::START + 5, int $bot = 0): void
    {
        self::row('202_clicks', [
            'click_id' => $id, 'user_id' => self::USER, 'aff_campaign_id' => 7, 'ppc_account_id' => 3,
            'click_cpc' => '0.10000', 'click_payout' => '40.00000', 'click_bot' => $bot, 'click_time' => $time,
        ]);
    }

    private static function campaign(int $userId): int
    {
        self::row('202_aff_campaigns', [
            'user_id' => $userId, 'aff_network_id' => 1, 'aff_campaign_deleted' => 0, 'aff_campaign_name' => 'Offer',
            'aff_campaign_url' => 'https://n.example/', 'aff_campaign_payout' => '40.00', 'aff_campaign_foreign_payout' => '0', 'aff_campaign_time' => self::START,
        ]);

        return (int) self::$db->insert_id;
    }

    private static function scalar(string $sql): string
    {
        return (string) self::$db->query($sql)->fetch_row()[0];
    }

    private static function clean(): void
    {
        foreach (['202_clicks', '202_conversion_logs', '202_aff_campaigns', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
        self::q('DELETE FROM 202_integration_secrets WHERE user_id = 0');
        self::q('DELETE FROM 202_users_pref WHERE user_id = 1');
        foreach (['keys', 'settings', 'install', 'claims', 'documents', 'merchant_keys', 'registry'] as $table) {
            self::q("DELETE FROM 202_referral_$table");
        }
        foreach (['state', 'records', 'entries', 'checkpoints'] as $table) {
            self::q("DELETE FROM 202_ledger_$table");
        }
    }
}
