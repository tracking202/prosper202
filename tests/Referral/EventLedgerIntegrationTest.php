<?php

declare(strict_types=1);

namespace Tests\Referral;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRetention;
use Prosper202\Database\Connection;
use Prosper202\Referral\ClickCommitment;
use Prosper202\Referral\Envelope;
use Prosper202\Referral\EventLedger;
use Prosper202\Referral\KeyDocument;
use Prosper202\Referral\LedgerChain;
use Prosper202\Referral\ReferralKeys;

/** @group integration */
final class EventLedgerIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 9861;
    private const START = 1792570000;
    private const LATER = self::START + 900;

    private Connection $conn;
    private ReferralKeys $keys;
    private EventLedger $ledger;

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
    }

    protected function setUp(): void
    {
        $db = self::requireScratch();
        self::clean();
        self::user(self::USER);
        $this->conn = new Connection($db);
        $this->keys = new ReferralKeys($this->conn);
        $this->ledger = new EventLedger($this->conn, $this->keys);
        self::assertSame(0, $this->runAt(self::START)['clicks'], 'the ledger starts empty');
    }

    public function testClicksAndConversionsAreRecordedOnceChainedAndSigned(): void
    {
        self::click(101, self::START + 10, '0.25000', bot: 1);
        self::click(102, self::START + 20);
        $conversion = self::conversion(101, '-40.00000');

        $first = $this->runAt(self::LATER);
        self::assertSame([2, 1, 3, 3, true], [
            $first['clicks'], $first['conversions'], $first['sealed'], $first['checkpoint'], $first['complete'],
        ]);
        $second = $this->runAt(self::LATER + 60);
        self::assertSame([0, 0, 0, null], [$second['clicks'], $second['conversions'], $second['sealed'], $second['checkpoint']]);

        $click = json_decode(self::scalar('SELECT record FROM 202_ledger_records WHERE click_id = 101 AND conv_id = 0'), true);
        self::assertSame(['0.25000', true, false], [$click['cost'], $click['bot'], $click['filtered']]);
        $sale = json_decode(self::scalar("SELECT record FROM 202_ledger_records WHERE conv_id = $conversion"), true);
        self::assertSame(['-40.00000', 'USD', 'postback'], [$sale['amount'], $sale['currency'], $sale['source']]);

        $read = $this->ledger->verify();
        self::assertSame([], $read['problems']);
        self::assertSame([true, 3, 1, 3], [$read['intact'], $read['entries'], $read['checkpoints'], $read['records']]);
    }

    /** An edge sends its clicks when it can: days late, and while a run is reading. */
    public function testAClickThatArrivesDaysLateIsRecordedByTheNextRun(): void
    {
        $now = self::START + 10 * 86400;
        self::click(100, self::START + 50);
        self::assertSame(1, $this->runAt($now)['clicks']);

        self::click(101, self::START + 100);
        self::assertSame(0, $this->runAt($now + 60)['clicks'], 'nothing said it arrived');
        self::click(102, self::START + 200);
        self::click(103, self::START - 10);
        EventLedger::lookAgainFrom($this->conn, self::START + 200, $now + 60);
        EventLedger::lookAgainFrom($this->conn, self::START + 100, $now + 60);
        EventLedger::lookAgainFrom($this->conn, self::START + 200, $now + 60);
        self::assertSame(2, $this->runAt($now + 120)['clicks'], 'both, and none from before the ledger');

        // Stored and marked while the run is past them: the run's own place does not cover the mark.
        $asked = 0;
        $during = $this->ledger->run($now + 1000, function () use ($now, &$asked): int {
            if (++$asked === 3) {
                self::click(104, self::START + 200);
                EventLedger::lookAgainFrom($this->conn, self::START + 200, $now + 180);
            }

            return $now + 180;
        });
        self::assertSame([0, true], [$during['clicks'], $during['complete']]);
        self::assertSame(1, $this->runAt($now + 240)['clicks']);
        self::assertSame(0, $this->runAt($now + 300)['clicks']);
        self::assertSame([], $this->ledger->verify()['problems']);
        EventLedger::lookAgainFrom($this->conn, $now, $now + 300);
        self::assertSame('0', self::scalar('SELECT late_from FROM 202_ledger_state'), 'every run reads the last hour anyway');
    }

    public function testAClickStillInItsRequestAndOneFromBeforeTheLedgerAreLeftOut(): void
    {
        self::click(101, self::START - 10);
        self::click(102, self::LATER - 10);
        self::assertSame(0, $this->runAt(self::LATER)['clicks']);
        self::assertSame(1, $this->runAt(self::LATER + 600)['clicks'], 'the later one is read once it settled');
    }

    /** @dataProvider tampers */
    public function testAPlantedTamperIsDetected(string $sql, string $says): void
    {
        foreach ([101, 102, 103] as $i => $click) {
            self::click($click, self::START + 10 + $i);
        }
        $this->runAt(self::LATER);
        self::assertSame([], $this->ledger->verify()['problems'], 'intact before the tamper');

        self::q($sql);
        self::assertGreaterThan(0, self::$db->affected_rows, 'the tamper landed');
        $read = $this->ledger->verify();
        self::assertFalse($read['intact']);
        self::assertStringContainsString($says, implode("\n", $read['problems']));
    }

    /** @return array<string, array{string, string}> */
    public static function tampers(): array
    {
        return [
            'a cost rewritten' => [
                "UPDATE 202_ledger_records SET record = REPLACE(record, '\"cost\":\"0.10000\"', '\"cost\":\"9.10000\"') WHERE click_id = 102",
                "click 102's record is not the one entry 2 commits to",
            ],
            'a commitment replaced' => ['UPDATE 202_ledger_entries SET commitment = REPEAT(CHAR(7), 32) WHERE seq = 2', 'entry 2 was changed'],
            'an entry removed' => ['DELETE FROM 202_ledger_entries WHERE seq = 2', 'entry 2 is missing'],
            'the last entry removed' => ['DELETE FROM 202_ledger_entries WHERE seq = 3', 'the chain ends at entry 2, not at entry 3'],
            'a checkpoint edited' => [
                "UPDATE 202_ledger_checkpoints SET envelope = REPLACE(envelope, '\"payload\":\"e', '\"payload\":\"f')",
                'is not one this install\'s keys vouch for',
            ],
        ];
    }

    /** The chain, its head and its records all rebuilt to agree: only the signature is left to tell. */
    public function testAChainRebuiltInFullIsCaughtByTheSignedCheckpoint(): void
    {
        self::click(101, self::START + 10);
        $this->runAt(self::LATER);

        $made = ClickCommitment::of('{"doctored":1}');
        $hash = LedgerChain::entryHash(1, LedgerChain::CLICK, self::LATER, $made->commitment, LedgerChain::GENESIS);
        self::q("UPDATE 202_ledger_records SET record = '{\"doctored\":1}', nonce = " . self::str($made->nonce)
            . ', commitment = ' . self::str($made->commitment));
        self::q('UPDATE 202_ledger_entries SET sealed_at = ' . self::LATER . ', commitment = ' . self::str($made->commitment)
            . ', entry_hash = ' . self::str($hash));
        self::q('UPDATE 202_ledger_state SET head = ' . self::str($hash));

        self::assertSame(['entry 1 is not the one the signed checkpoint names'], $this->ledger->verify()['problems']);
    }

    public function testDeletingAClickTakesItsRecordAndLeavesTheChainWhole(): void
    {
        self::click(101, self::START + 10);
        self::click(102, self::START + 20);
        self::conversion(101, '40.00000');
        $this->runAt(self::LATER);

        (new ClickRetention($this->conn))->deleteClicks([101]);
        self::assertSame('0', self::scalar('SELECT COUNT(*) FROM 202_ledger_records WHERE click_id = 101'));
        $after = $this->runAt(self::LATER + 60);
        self::assertSame([0, 0], [$after['clicks'], $after['conversions']], 'the kept conversion is not recorded again');
        $read = $this->ledger->verify();
        self::assertSame([[], 3, 1], [$read['problems'], $read['entries'], $read['records']]);
    }

    public function testSwitchedOffItRecordsNothing(): void
    {
        $this->ledger->setEnabled(false, self::START);
        self::click(101, self::START + 10);
        self::assertSame([false, 0, 0], array_values(array_intersect_key(
            $this->runAt(self::LATER),
            ['enabled' => 1, 'clicks' => 1, 'sealed' => 1]
        )));
        self::assertSame('0', self::scalar('SELECT COUNT(*) FROM 202_ledger_records'));
    }

    public function testRotationKeepsTheReferrerIdAndOldSignatures(): void
    {
        $id = $this->keys->ensure('cli', self::START);
        $old = $this->keys->sign(Envelope::CLAIM, '{}', self::START);
        $this->keys->rotate(false, self::USER, 'api', self::START + 100);
        $new = $this->keys->sign(Envelope::CLAIM, '{}', self::START + 100);
        self::assertNotSame($old['signatures'][0]['keyid'], $new['signatures'][0]['keyid']);

        $published = KeyDocument::parse($this->keys->document('https://track.example/r.php'));
        self::assertSame($id, $published->referrerId);
        self::assertSame(['{}', '{}'], [$published->open($old, Envelope::CLAIM), $published->open($new, Envelope::CLAIM)]);

        $this->keys->rotate(true, self::USER, 'api', self::START + 200);
        $published = KeyDocument::parse($this->keys->document(null));
        self::assertSame($id, $published->referrerId);
        self::assertNull($published->open($new, Envelope::CLAIM), 'a leaked key vouches for nothing');
        self::assertSame('{}', $published->open($old, Envelope::CLAIM));
    }

    public function testTheSecretHalfIsNotStoredInTheOpen(): void
    {
        $this->keys->ensure('cli', self::START);
        $stored = self::$db->query('SELECT * FROM 202_integration_secrets WHERE user_id = 0')->fetch_assoc();
        self::assertSame('referral_signing_key', $stored['secret_name']);
        self::assertFalse(base64_decode((string) $stored['sealed'], true) !== false
            && strlen((string) base64_decode((string) $stored['sealed'], true)) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        self::assertStringNotContainsString('secret', json_encode($this->keys->document(null), JSON_THROW_ON_ERROR));
    }

    public function testRunsAtOnceBesideClicksLoseNothingAndForkNothing(): void
    {
        $started = [];
        foreach ([['seal', 0, 30], ['seal', 0, 30], ['seal', 0, 30], ['click', 5000, 400], ['click', 6000, 400]] as [$what, $first, $count]) {
            $child = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/fixtures/ledger-runner.php',
                    $what, (string) self::USER, (string) (self::LATER + 1000), (string) $first, (string) $count],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            self::assertIsResource($child);
            $started[] = [$child, $pipes];
        }
        foreach ($started as [$child, $pipes]) {
            self::assertSame('done', stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2]));
            self::assertSame(0, proc_close($child));
        }
        $last = $this->runAt(self::LATER + 1000);
        self::assertTrue($last['complete']);
        self::assertSame('800', self::scalar('SELECT COUNT(*) FROM 202_clicks WHERE user_id = ' . self::USER), 'no click was refused');
        self::assertSame(['800', '800', '0'], [
            self::scalar('SELECT COUNT(*) FROM 202_ledger_entries'),
            self::scalar('SELECT COUNT(DISTINCT sealed_seq) FROM 202_ledger_records'),
            self::scalar('SELECT COUNT(*) FROM 202_ledger_records WHERE sealed_seq IS NULL'),
        ], 'each click is chained once');
        $read = $this->ledger->verify();
        self::assertSame([[], 800, 800], [$read['problems'], $read['entries'], $read['records']]);
    }

    /** @return array{enabled: bool, clicks: int, conversions: int, sealed: int, checkpoint: int|null, complete: bool} */
    private function runAt(int $now): array
    {
        return $this->ledger->run($now + 60, static fn (): int => $now);
    }

    private static function click(int $id, int $time, string $cost = '0.10000', int $bot = 0): void
    {
        self::row('202_clicks', [
            'click_id' => $id, 'user_id' => self::USER, 'aff_campaign_id' => 7, 'ppc_account_id' => 3,
            'click_cpc' => $cost, 'click_payout' => '40.00000', 'click_bot' => $bot, 'click_time' => $time,
        ]);
    }

    private static function conversion(int $clickId, string $amount): int
    {
        self::row('202_conversion_logs', [
            'click_id' => $clickId, 'campaign_id' => 7, 'click_payout' => $amount, 'user_id' => self::USER,
            'click_time' => self::START, 'conv_time' => self::START + 30, 'time_difference' => '', 'pixel_type' => 1,
            'user_agent' => '', 'source' => 'postback', 'currency' => 'USD', 'dedupe_key' => 'ledger-' . $clickId,
            'ingested_at' => self::START + 30,
        ]);

        return (int) self::$db->insert_id;
    }

    private static function scalar(string $sql): string
    {
        return (string) self::$db->query($sql)->fetch_row()[0];
    }

    private static function clean(): void
    {
        foreach (['202_clicks', '202_conversion_logs', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::q('DELETE FROM 202_integration_secrets WHERE user_id = 0');
        foreach (['202_referral_keys', '202_ledger_state', '202_ledger_records', '202_ledger_entries', '202_ledger_checkpoints'] as $table) {
            self::q("DELETE FROM $table");
        }
    }
}
