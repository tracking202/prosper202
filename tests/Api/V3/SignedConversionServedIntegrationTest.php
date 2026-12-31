<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\SignedConversion;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackCredential;
use Prosper202\Database\Connection;

/**
 * POST /conversions/signed through api/v3/index.php, served by `php -S`: the
 * account's postback signing secret records a conversion on the account's own
 * click and does nothing else, and no answer tells an unsigned request
 * whether a click exists.
 *
 * @group integration
 */
final class SignedConversionServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 3981;
    private const OTHER = 3982;
    private const CLICK = 398100;
    private const FOREIGN = 398200;

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';
    /** @var array<int, string> */
    private static array $secrets = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 3);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null; // no config for the served tree: skipped, as without a database

            return;
        }
        self::seed();

        self::$state = sys_get_temp_dir() . '/p202-served-state-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$state;
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env
        );
        self::$base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (self::$log !== '') {
            @unlink(self::$log);
        }
        if (self::$state !== '') {
            exec('rm -rf ' . escapeshellarg(self::$state));
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        $users = self::USER . ', ' . self::OTHER;
        foreach (
            [
            '202_conversion_contact_hashes',
            '202_conversion_logs',
            '202_clicks',
            '202_postback_auth',
            '202_aff_campaigns',
            '202_users_pref',
            '202_users',
            ] as $table
        ) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        $store = new PostbackAuthStore(new Connection(self::requireScratch()));
        foreach ([self::USER => self::CLICK, self::OTHER => self::FOREIGN] as $user => $click) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'USD'");
            self::q("INSERT INTO 202_aff_campaigns SET"
                . " aff_campaign_id = $user, user_id = $user, aff_network_id = 1, aff_campaign_name = 'c',"
                . " aff_campaign_url = 'http://x', aff_campaign_payout = 2.5, aff_campaign_time = 1,"
                . " aff_campaign_foreign_payout = 2.5, payout_mode = 'accumulate'");
            foreach ([$click, $click + 1] as $id) {
                self::q("INSERT INTO 202_clicks SET"
                    . " click_id = $id, user_id = $user, aff_campaign_id = $user, ppc_account_id = 0,"
                    . ' click_payout = 2.5, click_cpc = 0, click_lead = 0, click_time = ' . (time() - 3600));
            }
            self::$secrets[$user] = (string) $store->ensureCredentials($user, time())->secret;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_conversion_logs WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
    }

    /**
     * @param array<string, mixed>|string $body
     * @param array<string, string|null> $headers replacing the signed ones; null leaves one out
     * @return array{0: int, 1: array<string, mixed>, 2: string} status, decoded body, raw body
     */
    private static function send(
        array|string $body,
        ?string $secret = null,
        array $headers = [],
        string $query = '',
        string $method = 'POST',
        ?int $at = null
    ): array {
        $raw = is_string($body) ? $body : (string) json_encode($body);
        $at = (string) ($at ?? time());
        $headers += [
            SignedConversion::TIMESTAMP => $at,
            SignedConversion::SIGNATURE => SignedConversion::sign($at, $raw, $secret ?? self::$secrets[self::USER]),
        ];
        $lines = ['Content-Type: application/json'];
        foreach ($headers as $name => $value) {
            if ($value !== null) {
                $lines[] = "$name: $value";
            }
        }
        $ch = curl_init(self::$base . '/api/v3/conversions/signed' . $query);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $raw, CURLOPT_HTTPHEADER => $lines]);
        $answer = (string) curl_exec($ch);
        $decoded = json_decode($answer, true);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_array($decoded) ? $decoded : [],
            $answer . "\nserver log:\n" . (string) @file_get_contents(self::$log)];
    }

    /** @return list<array<string, mixed>> */
    private static function recorded(): array
    {
        return self::$db->query('SELECT user_id, click_id, transaction_id, click_payout, currency, source,'
            . ' confirmed_by FROM 202_conversion_logs'
            . ' WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ') ORDER BY conv_id')->fetch_all(MYSQLI_ASSOC);
    }

    public function testASignedSaleIsRecordedOnceAndAnsweredWithWhatWasSent(): void
    {
        $body = [
            'click_id' => self::CLICK,
            'transaction_id' => 'S-1',
            'payout' => '40.00',
            'currency' => 'EUR',
            'hashed_email' => hash('sha256', 'jane@example.com'),
        ];
        [$status, $answer, $raw] = self::send($body);

        self::assertSame(201, $status, $raw);
        self::assertSame(
            ['conv_id', 'click_id', 'transaction_id', 'click_payout', 'currency', 'conv_time'],
            array_keys($answer['data'])
        );
        self::assertSame(
            ['S-1', 40, 'EUR'],
            [$answer['data']['transaction_id'], $answer['data']['click_payout'], $answer['data']['currency']]
        );
        self::assertSame([[
            'user_id' => (string) self::USER, 'click_id' => (string) self::CLICK, 'transaction_id' => 'S-1',
            'click_payout' => '40.00000',
            'currency' => 'EUR', 'source' => 'api', 'confirmed_by' => 'signature',
        ]], self::recorded());

        [$status, $again, $raw] = self::send($body);
        self::assertSame([201, true, $answer['data']], [$status, $again['duplicate'] ?? null, $again['data']], $raw);
        self::assertCount(1, self::recorded());
        // The bytes are signed, not what they decode to.
        $spaced = (string) json_encode($body, JSON_PRETTY_PRINT);
        self::assertTrue(self::send($spaced)[1]['duplicate'] ?? null);
        self::assertSame(422, self::send(['payout' => 41] + $body)[0], 'another sale under the same transaction id');
        [$status, , $raw] = self::send(['paid' => 1, 'transaction_id' => 'S-2'] + $body);
        self::assertSame(422, $status, $raw);
        self::assertStringContainsString('paid', $raw);
        self::assertCount(1, self::recorded(), 'a key nobody reads is refused');
    }

    public function testTheSecretBeforeARotationStillSignsForItsGrace(): void
    {
        $old = self::$secrets[self::USER];
        $store = new PostbackAuthStore(new Connection(self::$db));
        $now = time();
        self::$secrets[self::USER] = (string) $store->rotate(
            self::USER,
            PostbackCredential::SIGNING_SECRET,
            3600,
            $now
        )->secret;
        foreach ([$old, self::$secrets[self::USER]] as $i => $secret) {
            [$status, , $raw] = self::send(['click_id' => self::CLICK, 'transaction_id' => "R-$i"], $secret);
            self::assertSame(201, $status, $raw);
        }
        self::$secrets[self::USER] = (string) $store->rotate(
            self::USER,
            PostbackCredential::SIGNING_SECRET,
            0,
            $now
        )->secret;
        self::assertSame(401, self::send(['click_id' => self::CLICK, 'transaction_id' => 'R-3'], $old)[0]);
    }

    public function testWhatIsNotSignedForTheClicksAccountIsRefusedAlikeAndRecordsNothing(): void
    {
        $own = ['click_id' => self::CLICK, 'transaction_id' => 'X'];
        $at = (string) time();
        $signed = SignedConversion::sign($at, (string) json_encode($own), self::$secrets[self::USER]);
        $refused = [
            'no such click' => self::send(['click_id' => 398999] + $own),
            'another account\'s click' => self::send(['click_id' => self::FOREIGN] + $own),
            'another account\'s secret' => self::send($own, self::$secrets[self::OTHER]),
            'the body changed' => self::send(
                ['payout' => 99] + $own,
                null,
                [SignedConversion::TIMESTAMP => $at, SignedConversion::SIGNATURE => $signed]
            ),
            'the time changed' => self::send(
                $own,
                null,
                [SignedConversion::TIMESTAMP => (string) ((int) $at + 1), SignedConversion::SIGNATURE => $signed]
            ),
            'not a signature' => self::send($own, null, [SignedConversion::SIGNATURE => 'x']),
            'signed with nothing' => self::send($own, ''),
        ];
        foreach ($refused as $why => [$status, $answer, $raw]) {
            self::assertSame(401, $status, "$why: $raw");
            self::assertSame($refused['no such click'][1]['message'], $answer['message'], $why);
        }
        foreach ([SignedConversion::TIMESTAMP, SignedConversion::SIGNATURE] as $header) {
            [$status, $answer] = self::send($own, null, [$header => null]);
            self::assertSame(401, $status);
            self::assertStringContainsString($header, $answer['message']);
        }
        foreach ([time() - 400, time() + 400] as $when) {
            [$status, $answer] = self::send($own, null, [], '', 'POST', $when);
            self::assertSame(401, $status);
            self::assertStringContainsString('within 300 seconds', $answer['message']);
        }
        self::assertSame([], self::recorded());
    }

    public function testItIsReadAsStrictlyAsTheOneWithAKey(): void
    {
        [$status, $answer, $raw] = self::send(['click_id' => self::CLICK, 'transction_id' => 'X']);
        self::assertSame(422, $status, $raw);
        self::assertArrayHasKey('transction_id', $answer['field_errors']);
        self::assertSame(422, self::send(['transaction_id' => 'X'])[0], 'no click');
        self::assertSame(400, self::send('{"click_id":')[0]);
        foreach (['?dry_run=1', '?staged=1'] as $query) {
            self::assertSame(422, self::send(['click_id' => self::CLICK], null, [], $query)[0], $query);
        }
        self::assertSame(405, self::send(['click_id' => self::CLICK], null, [], '', 'PUT')[0]);
        self::assertSame([], self::recorded());
    }
}
