<?php

declare(strict_types=1);

namespace Tests\Consent;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\PurLinkProof;
use Prosper202\Click\RecordedClicks;
use Prosper202\Consent\ConsentIntake;
use Prosper202\Consent\ConsentProof;
use Prosper202\Conversion\AdPlatformConsent;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Identity\ClickIdentity;

/**
 * What a visitor answered at the click, on the conversion recorded for it
 * (Prosper202\Consent\ConsentState), and a refusal made after the sale
 * holding back that sale all the same.
 *
 * @group integration
 */
final class ConsentStateIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990871;
    private const FIRST = 99087100;
    private const KEY = 'consent-state-test-key-012345678';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::user(self::USER);
        self::q('INSERT INTO 202_landing_pages SET landing_page_id = ' . self::USER . ', user_id = ' . self::USER
            . ", aff_campaign_id = 0, landing_page_type = 0, landing_page_nickname = 'cs', landing_page_url = 'https://lp.example/', landing_page_time = 1");
    }

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    /** @param array<string, string> $get */
    private static function click(int $n, array $get, bool $askFirst, bool $campaignAllows = true): int
    {
        (new MysqlClickRepository(self::conn()))->recordClick(new ClickRecord(
            clickId: self::FIRST + $n,
            userId: self::USER,
            clickTime: time() - 60,
            affCampaignId: 0,
            landingPageId: self::USER,
            clickPayout: '0',
            clickCpc: '0',
            clickIdPublic: (string) (870000 + $n),
            identity: ClickIdentity::fromRequest($get, [], $campaignAllows, true, $askFirst),
        ));

        RecordedClicks::note(self::FIRST + $n);

        return self::FIRST + $n;
    }

    private static function convert(int $clickId, string $tx, bool $refused = false): int
    {
        $result = (new MysqlConversionRepository(self::conn()))->record(self::USER, [
            'click_id' => $clickId, 'transaction_id' => $tx, 'payout' => '5.00', 'consent_withheld' => $refused,
        ], MatchMethod::CLICK_ID);

        return (int) $result['convId'];
    }

    private static function state(int $convId): ?string
    {
        return self::requireScratch()->query("SELECT consent_state FROM 202_conversion_logs WHERE conv_id = $convId")->fetch_row()[0];
    }

    /** @return array<string, array{int, array<string, string>, bool, string}> */
    public static function answers(): array
    {
        return [
            'a yes, asked first' => [1, ['p202_consent' => '1'], true, 'granted'],
            'a yes nobody asked for' => [2, ['p202_consent' => '1'], false, 'granted'],
            'asked first, no answer' => [3, [], true, 'pending'],
            'no answer needed' => [4, [], false, 'implied'],
            'a refusal' => [5, ['p202_consent' => '0'], false, 'refused'],
        ];
    }

    /** @dataProvider answers */
    public function testTheClicksAnswerTravelsWithItsConversion(int $n, array $get, bool $askFirst, string $expected): void
    {
        self::requireScratch();
        self::assertSame($expected, self::state(self::convert(self::click($n, $get, $askFirst), 'tx-' . $n)));
    }

    public function testACampaignThatCapturesNothingStillKeepsTheAnswer(): void
    {
        self::requireScratch();
        self::assertSame('granted', self::state(self::convert(self::click(6, ['p202_consent' => '1'], true, false), 'tx-6')));
    }

    public function testAnAnswerOnThePageAndAWithdrawalAfterTheSale(): void
    {
        self::requireScratch();
        $clickId = self::click(10, [], true);
        $before = self::convert($clickId, 'before');
        self::assertSame('pending', self::state($before));
        self::answer($clickId, 'granted');
        $yes = self::convert($clickId, 'yes');
        self::assertSame('granted', self::state($yes));
        self::assertTrue(AdPlatformConsent::ofConversion(self::conn(), self::USER, $yes, false)->allows());

        self::answer($clickId, 'withdrawn');
        self::assertSame('refused', self::state(self::convert($clickId, 'after')));
        self::assertSame('granted', self::state($yes), 'the record of what the sale was made under');
        self::assertFalse(AdPlatformConsent::ofConversion(self::conn(), self::USER, $yes, false)->allows(), 'and nothing is sent');

        $other = self::convert(self::click(11, ['p202_consent' => '1'], true), 'other');
        self::assertTrue(AdPlatformConsent::ofConversion(self::conn(), self::USER, $other, false)->allows(), 'nobody else is held back');
    }

    public function testAConversionsOwnRefusalIsItsState(): void
    {
        self::requireScratch();
        self::assertSame('refused', self::state(self::convert(self::click(12, ['p202_consent' => '1'], true), 'own', true)));
    }

    public function testBeforeTheUpgradeClicksAndSalesAreRecordedWithoutIt(): void
    {
        $db = self::requireScratch();
        // A handle that has not seen the storage, as a new request's has not.
        self::assertTrue(self::connectScratch());
        self::q('RENAME TABLE 202_click_consent_states TO 202_click_consent_states_away');
        try {
            // An upgrade that added the column and could not make the table, then none at all.
            self::assertNull(self::state(self::convert(self::click(13, ['p202_consent' => '1'], true), 'half')));
            self::q('ALTER TABLE 202_conversion_logs DROP COLUMN consent_state');
            try {
                self::assertGreaterThan(0, self::convert(self::click(14, ['p202_consent' => '1'], true), 'early'));
            } finally {
                self::q('ALTER TABLE 202_conversion_logs ADD COLUMN consent_state varchar(8) DEFAULT NULL');
            }
        } finally {
            self::q('RENAME TABLE 202_click_consent_states_away TO 202_click_consent_states');
            self::$db->close();
            self::$db = $db;
        }
    }

    private static function answer(int $clickId, string $choice): void
    {
        $parsed = ConsentIntake::parse(['proof' => PurLinkProof::issue(
            PurLinkProof::CONSENT,
            $clickId,
            self::USER,
            self::USER,
            time(),
            ConsentProof::LIFETIME,
            self::KEY
        ), 'choice' => $choice, 'source' => 'page']);
        self::assertIsArray($parsed);
        self::assertSame('applied', (new ConsentIntake(self::conn()))->apply($parsed, time(), self::KEY));
    }
}
