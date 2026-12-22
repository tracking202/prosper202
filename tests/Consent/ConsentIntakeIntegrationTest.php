<?php

declare(strict_types=1);

namespace Tests\Consent;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\PurLinkProof;
use Prosper202\Click\RecordedClicks;
use Prosper202\Consent\BannerSettings;
use Prosper202\Consent\ConsentIntake;
use Prosper202\Consent\ConsentProof;
use Prosper202\Consent\ConsentRecords;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\Ga4Destination;

/**
 * A consent choice posted after the pageview, on a real server in strict
 * mode: a yes links the page's visitor id to the proof's click, a refusal or
 * withdrawal holds the click back for good and takes back its marks, each is
 * recorded with the banner wording it was made under, and a proof of another
 * account, page or purpose changes and records nothing.
 *
 * @group integration
 */
final class ConsentIntakeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 990811;
    private const OTHER = 990812;
    private const FIRST_CLICK = 99081101;
    private const KEY = 'consent-intake-integration-key!!';
    private const LPID = '0123456789abcdef0123456789abcdef';

    private static int $page = 0;
    private static int $otherPage = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::user(self::OWNER);
        self::user(self::OTHER);
        self::$page = self::page(self::OWNER);
        self::$otherPage = self::page(self::OTHER);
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
        RecordedClicks::reset();
    }

    private ?string $installPrivacy = null;

    protected function tearDown(): void
    {
        if ($this->installPrivacy !== null) {
            self::q('UPDATE 202_users_pref SET user_pref_privacy = ' . self::str($this->installPrivacy) . ' WHERE user_id = 1');
        }
    }

    private static function cleanUp(): void
    {
        $range = 'BETWEEN ' . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 99);
        foreach (
            [
            '202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_record',
            '202_clicks_site', '202_clicks_variable', '202_google', '202_clicks_rotator', '202_click_latest_visits',
            '202_dataengine', '202_attribution_rollup_dirty_clicks', '202_click_consent_refusals',
            '202_identity_observations', '202_consent_records', '202_clicks_visitor', '202_conversion_logs',
            ] as $table
        ) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
        $users = self::OWNER . ', ' . self::OTHER;
        foreach (
            ['202_destination_deliveries', '202_destinations', '202_consent_notices', '202_identity_merges', '202_identity_signals', '202_identity_visitors',
            '202_identity_keys', '202_aff_campaigns', '202_landing_pages', '202_users_pref', '202_users'] as $table
        ) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    private static function page(int $userId): int
    {
        return self::insert("INSERT INTO 202_landing_pages SET user_id = $userId, aff_campaign_id = 0,"
            . " landing_page_type = 0, landing_page_nickname = 'consent', landing_page_url = 'https://lp.example/',"
            . ' landing_page_time = 1');
    }

    private static function click(int $clickId, int $userId = self::OWNER, ?int $page = null, int $campaign = 0): void
    {
        (new MysqlClickRepository(self::conn()))->recordClick(new ClickRecord(
            clickId: $clickId,
            userId: $userId,
            clickTime: time() - 60,
            affCampaignId: $campaign,
            landingPageId: $page ?? self::$page,
            clickPayout: '0',
            clickCpc: '0',
            clickIdPublic: (string) ($clickId - self::FIRST_CLICK + 810000),
        ));
        RecordedClicks::note($clickId);
    }

    private static function proof(
        int $clickId,
        int $page,
        int $user = self::OWNER,
        int $now = 0,
        string $purpose = PurLinkProof::CONSENT
    ): string {
        return PurLinkProof::issue($purpose, $clickId, $page, $user, $now ?: time(), ConsentProof::LIFETIME, self::KEY);
    }

    /** @param array<string, string> $fields */
    private static function apply(array $fields): string
    {
        $parsed = ConsentIntake::parse($fields);
        self::assertIsArray($parsed, is_string($parsed) ? $parsed : '');

        return (new ConsentIntake(self::conn()))->apply($parsed, time(), self::KEY);
    }

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    private static function value(string $sql): ?string
    {
        $result = self::requireScratch()->query($sql);
        if ($result === false) {
            throw new \RuntimeException(self::$db->error . ' in ' . $sql);
        }
        $row = $result->fetch_row();

        return $row === null || $row[0] === null ? null : (string) $row[0];
    }

    private static function linkedMarks(int $clickId): int
    {
        return (int) self::value(
            "SELECT COUNT(*) FROM 202_identity_observations WHERE click_id = $clickId AND observed_at > 0"
        );
    }

    private static function refused(int $clickId): bool
    {
        return self::value("SELECT COUNT(*) FROM 202_click_consent_refusals WHERE click_id = $clickId") !== '0';
    }

    /** @return list<array{string, string, ?string}> choice, source and notice of each record, oldest first */
    private static function records(int $clickId): array
    {
        $rows = [];
        $sql = 'SELECT choice, source, notice_hash, user_id, landing_page_id FROM 202_consent_records'
            . " WHERE click_id = $clickId ORDER BY consent_record_id";
        $result = self::requireScratch()->query($sql);
        if ($result === false) {
            throw new \RuntimeException(self::requireScratch()->error . ' in ' . $sql);
        }
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            self::assertSame(
                [(string) self::OWNER, (string) self::$page],
                [(string) $row['user_id'], (string) $row['landing_page_id']]
            );
            $rows[] = [$row['choice'], $row['source'], $row['notice_hash']];
        }

        return $rows;
    }

    public function testAYesLinksTheClickAndAWithdrawalHoldsItBackForGood(): void
    {
        $clickId = self::FIRST_CLICK + 1;
        self::click($clickId);
        self::assertSame(0, self::linkedMarks($clickId), 'a pageview withheld links nothing');

        $notice = BannerSettings::forAccount(self::conn(), self::OWNER)->noticeHash();
        self::assertSame('applied', self::apply(['proof' => self::proof($clickId, self::$page), 'choice' => 'granted',
            'source' => 'banner', 'notice' => $notice, 'p202lpid' => self::LPID]));
        self::assertSame(1, self::linkedMarks($clickId), 'the page id is linked');
        self::assertFalse(self::refused($clickId));
        self::assertSame(1, (int) self::value('SELECT COUNT(*) FROM 202_consent_notices WHERE user_id = ' . self::OWNER
            . ' AND notice_hash = ' . self::str($notice)), 'the wording is kept once');

        self::assertSame('applied', self::apply([
            'proof' => self::proof($clickId, self::$page),
            'choice' => 'withdrawn',
            'source' => 'page',
        ]));
        self::assertSame(0, self::linkedMarks($clickId), 'its marks are taken back');
        self::assertTrue(self::refused($clickId));

        self::assertSame('applied', self::apply(['proof' => self::proof($clickId, self::$page), 'choice' => 'granted',
            'source' => 'tcf', 'p202lpid' => self::LPID]));
        self::assertSame(0, self::linkedMarks($clickId), 'a later yes does not give back what was refused');
        self::assertSame([
            ['granted', 'banner', $notice],
            ['withdrawn', 'page', null],
            ['granted', 'tcf', null],
        ], self::records($clickId));
        self::assertSame(
            ['granted' => 2, 'refused' => 0, 'withdrawn' => 1],
            (new ConsentRecords(self::conn()))->countsSince(self::OWNER, time() - 600)
        );
        self::assertSame(
            ['granted' => 0, 'refused' => 0, 'withdrawn' => 0],
            (new ConsentRecords(self::conn()))->countsSince(self::OTHER, time() - 600),
            'another account counts none'
        );
    }

    /**
     * The visitor's answer reaches a queued conversion: withheld from GA4
     * until the page's yes arrives, sent by the worker's next run, and not
     * when they withdraw before it. Only the call to Google is stood in for.
     */
    public function testAYesPutsTheClicksWithheldConversionsBackAndAWithdrawalStopsThem(): void
    {
        self::q('DELETE FROM 202_users_pref WHERE user_id IN (' . self::OWNER . ', ' . self::OTHER . ')');
        foreach ([self::OWNER, self::OTHER] as $user) {
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_pref_privacy = 'disabled', user_account_currency = 'USD'");
        }
        self::q('UPDATE 202_users SET user_active = 1, user_deleted = 0 WHERE user_id = ' . self::OWNER);
        // The stricter of the install owner's setting and the account's applies.
        $this->installPrivacy = self::value('SELECT user_pref_privacy FROM 202_users_pref WHERE user_id = 1');
        self::q("UPDATE 202_users_pref SET user_pref_privacy = 'disabled' WHERE user_id = 1");
        // The worker takes every account's rows, another suite's included.
        self::q('TRUNCATE TABLE 202_destination_deliveries');
        self::q('TRUNCATE TABLE 202_destinations');
        $bodies = [];
        $transport = static function (array $options) use (&$bodies): array {
            $bodies[] = json_decode((string) $options[CURLOPT_POSTFIELDS], true);

            return ['status' => 204, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => ''];
        };
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
        $store = new DestinationStore(self::conn(), [Ga4Destination::TYPE => new Ga4Destination(new WebhookSender($guard, $transport))]);
        $queue = new DestinationQueue(self::conn(), $store, static fn (string $ip): bool => true);
        $destination = (int) $store->create(self::OWNER, Ga4Destination::TYPE, 'GA4', ['measurement_id' => 'G-ABC123'], ['api_secret' => 'ga4-api-secret-for-tests'], time())['destination_id'];
        [$yes, $withdrawn, $silent] = [self::FIRST_CLICK + 30, self::FIRST_CLICK + 31, self::FIRST_CLICK + 32];
        // Google Consent Mode: ad_storage alone, ad_user_data too, and ad_user_data taken back.
        [$storage, $ads, $takenBack] = [self::FIRST_CLICK + 33, self::FIRST_CLICK + 34, self::FIRST_CLICK + 35];
        $convs = [];
        foreach ([$yes, $withdrawn, $silent, $storage, $ads, $takenBack] as $click) {
            self::click($click);
            $convs[$click] = (int) (new MysqlConversionRepository(self::conn()))->record(self::OWNER, [
                'click_id' => $click, 'payout' => '19.90', 'transaction_id' => 'ORD-' . $click, 'source' => 'api',
            ], MatchMethod::CLICK_ID)['convId'];
        }
        $rows = static function () use ($destination, $convs): array {
            $rows = [];
            foreach ($convs as $click => $conv) {
                $rows[$click] = self::value("SELECT status FROM 202_destination_deliveries WHERE destination_id = $destination AND conv_id = $conv");
            }

            return $rows;
        };
        $now = time() + 1;
        self::assertSame(6, $queue->sendDue(10, 5, $now)['withheld']);
        self::assertSame([], $bodies);

        foreach ([$yes, $withdrawn] as $click) {
            self::assertSame('applied', self::apply(['proof' => self::proof($click, self::$page), 'choice' => 'granted', 'source' => 'page']));
        }
        $answers = [[$storage, 'consent_mode'], [$ads, 'consent_mode_ads'],
            [$takenBack, 'consent_mode_ads'], [$takenBack, 'consent_mode']];
        foreach ($answers as [$click, $source]) {
            $proof = self::proof($click, self::$page);
            self::assertSame('applied', self::apply(['proof' => $proof, 'choice' => 'granted', 'source' => $source]));
        }
        self::assertSame([$yes => 'pending', $withdrawn => 'pending', $silent => 'withheld',
            $storage => 'withheld', $ads => 'pending', $takenBack => 'pending'], $rows(), 'only the clicks that said yes');
        self::assertSame('applied', self::apply(['proof' => self::proof($withdrawn, self::$page), 'choice' => 'withdrawn', 'source' => 'page']));

        $out = $queue->sendDue(10, 5, $now);
        self::assertSame([2, 2], [$out['sent'], $out['withheld']]);
        self::assertSame([$yes => 'sent', $withdrawn => 'withheld', $silent => 'withheld',
            $storage => 'withheld', $ads => 'sent', $takenBack => 'withheld'], $rows());
        $granted = ['ad_user_data' => 'GRANTED'];
        self::assertSame([$granted, $granted], array_column($bodies, 'consent'));
        self::assertFalse(self::refused($takenBack), 'ad_user_data taken back is no withdrawal');

        // A yes after the withdrawal gives nothing back.
        self::assertSame('applied', self::apply(['proof' => self::proof($withdrawn, self::$page), 'choice' => 'granted', 'source' => 'page']));
        self::assertSame('withheld', $rows()[$withdrawn]);
        self::assertSame(0, (new DestinationQueue(self::conn()))->releaseHeldForYes(self::OTHER, $silent, $now), 'another account releases none of them');
        self::assertSame(1, (new DestinationQueue(self::conn()))->releaseHeldForYes(self::OWNER, $silent, $now));
        self::assertSame(1, $queue->sendDue(10, 5, $now)['withheld'], 'released is not sent: the yes is asked for again');
        self::assertCount(2, $bodies);
    }

    /** @return iterable<string, array{string, int}> */
    public static function lateChoices(): iterable
    {
        yield 'grant' => ['granted', self::FIRST_CLICK + 20];
        yield 'refusal' => ['refused', self::FIRST_CLICK + 21];
    }

    /** @dataProvider lateChoices */
    public function testChoiceCannotRecreateRowsAfterItsClickWasDeleted(string $choice, int $clickId): void
    {
        self::click($clickId);
        $requestDb = new class extends \mysqli {
            public ?\Closure $beforeChoiceWrite = null;

            public function begin_transaction(int $flags = 0, ?string $name = null): bool
            {
                if ($this->beforeChoiceWrite !== null) {
                    $before = $this->beforeChoiceWrite;
                    $this->beforeChoiceWrite = null;
                    $before();
                }

                return parent::begin_transaction($flags, $name);
            }
        };
        $requestDb->real_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $requestDb->beforeChoiceWrite = static function () use ($clickId): void {
            $conn = self::conn();
            $deletion = new ClickDeletion($conn, new MysqlConversionRepository($conn), new ClickRetention($conn));
            $result = $deletion->delete(self::OWNER, [$clickId]);
            self::assertSame(1, $result['clicks_deleted']);
        };
        try {
            $parsed = ConsentIntake::parse([
                'proof' => self::proof($clickId, self::$page), 'choice' => $choice, 'source' => 'banner',
            ]);
            self::assertIsArray($parsed);
            self::assertSame('refused', (new ConsentIntake(new Connection($requestDb)))->apply($parsed, time(), self::KEY));
        } finally {
            $requestDb->close();
        }
        foreach (['202_clicks', '202_consent_records', '202_click_consent_refusals', '202_identity_observations'] as $table) {
            self::assertSame('0', self::value("SELECT COUNT(*) FROM $table WHERE click_id = $clickId"), $table);
        }
    }

    public function testANoticeTheAccountNeverShowedIsNotRecorded(): void
    {
        $clickId = self::FIRST_CLICK + 2;
        self::click($clickId);
        self::assertSame('applied', self::apply(['proof' => self::proof($clickId, self::$page), 'choice' => 'refused',
            'source' => 'banner', 'notice' => str_repeat('a', 64)]));
        self::assertTrue(self::refused($clickId));
        self::assertSame([['refused', 'banner', null]], self::records($clickId));
    }

    public function testACampaignWithCaptureOffLinksNothingOnAYes(): void
    {
        $campaign = self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::OWNER . ', aff_network_id = 1,'
            . " aff_campaign_name = 'consent', aff_campaign_url = 'https://offer.example/', aff_campaign_payout = 1,"
            . ' aff_campaign_time = 1, aff_campaign_foreign_payout = 0, identity_signals = 0');
        $clickId = self::FIRST_CLICK + 3;
        self::click($clickId, campaign: $campaign);
        self::assertSame('applied', self::apply(['proof' => self::proof($clickId, self::$page), 'choice' => 'granted',
            'source' => 'consent_mode', 'p202lpid' => self::LPID]));
        self::assertSame(0, self::linkedMarks($clickId));
        self::assertSame([['granted', 'consent_mode', null]], self::records($clickId), 'the choice is still recorded');
    }

    public function testAProofOfAnotherAccountPagePurposeOrTimeChangesNothing(): void
    {
        $theirs = self::FIRST_CLICK + 4;
        $mine = self::FIRST_CLICK + 5;
        self::click($theirs, self::OTHER, self::$otherPage);
        self::click($mine);
        $cases = [
            'their click, my account' => self::proof($theirs, self::$otherPage, self::OWNER),
            'their click, my page' => self::proof($theirs, self::$page),
            'my click, their account' => self::proof($mine, self::$otherPage, self::OTHER),
            'my click, their page' => self::proof($mine, self::$otherPage),
            'expired' => self::proof($mine, self::$page, now: time() - ConsentProof::LIFETIME - 5),
            'a click-out proof' => self::proof($mine, self::$page, purpose: PurLinkProof::EXIT),
            'forged' => self::proof($mine, self::$page) . 'x',
        ];
        foreach ($cases as $name => $proof) {
            foreach (['granted', 'withdrawn'] as $choice) {
                self::assertSame('refused', self::apply(['proof' => $proof, 'choice' => $choice, 'source' => 'page',
                    'p202lpid' => self::LPID]), "$name: $choice");
            }
        }
        foreach ([$theirs, $mine] as $clickId) {
            self::assertSame(0, self::linkedMarks($clickId));
            self::assertFalse(self::refused($clickId));
            self::assertSame('0', self::value("SELECT COUNT(*) FROM 202_consent_records WHERE click_id = $clickId"));
        }

        RecordedClicks::note(self::FIRST_CLICK + 99);
        self::assertSame('refused', self::apply(['proof' => self::proof(self::FIRST_CLICK + 99, self::$page),
            'choice' => 'granted', 'source' => 'page']), 'no such click');
    }
}
