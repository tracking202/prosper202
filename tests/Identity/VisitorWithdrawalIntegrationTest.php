<?php

declare(strict_types=1);

namespace Tests\Identity;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;
use Prosper202\Identity\VisitorWithdrawal;

/**
 * A visitor who refuses after being linked: their rows leave the account's
 * graph, their earlier clicks count as refused, and the old p202vid links
 * nothing again (Prosper202\Identity\VisitorWithdrawal).
 *
 * @group integration
 */
final class VisitorWithdrawalIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990881;
    private const OTHER = 990882;
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const PAGE = 'cccccccccccccccccccccccccccccccc';

    private static int $click = 99088100;

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::connectScratch();
        }
        self::requireScratch();
        foreach (
            ['202_identity_keys', '202_identity_visitors', '202_identity_signals', '202_identity_observations', '202_identity_merges',
            '202_clicks_visitor', '202_click_consent_refusals', '202_clicks', '202_click_latest_visits'] as $table
        ) {
            self::q("TRUNCATE TABLE $table");
        }
    }

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    /** One click as dl.php records it. */
    private static function click(string $cookie, array $get = [], int $user = self::USER, int $at = 0): int
    {
        $clickId = ++self::$click;
        (new MysqlClickRepository(self::conn()))->recordClick(new ClickRecord(
            clickId: $clickId,
            userId: $user,
            clickTime: $at ?: time() - 60,
            affCampaignId: 0,
            landingPageId: 0,
            clickPayout: '0',
            clickCpc: '0',
            clickIdPublic: (string) ($clickId - 98000000),
            identity: ClickIdentity::fromRequest($get, ['p202vid' => $cookie], true, held: $cookie),
        ));

        return $clickId;
    }

    private static function rows(string $table, string $where = '1'): int
    {
        return (int) self::requireScratch()->query("SELECT COUNT(*) FROM $table WHERE $where")->fetch_row()[0];
    }

    private static function sweep(): array
    {
        return (new VisitorWithdrawal(self::conn()))->run(time(), microtime(true) + 60);
    }

    public function testARefusalTakesTheVisitorOutOfTheAccountsGraph(): void
    {
        $first = self::click(self::A, ['p202lpid' => self::PAGE]);
        $second = self::click(self::A);
        $bystander = self::click(self::B);
        $elsewhere = self::click(self::A, [], self::OTHER);
        self::assertSame(3, self::rows('202_identity_visitors'));

        $refused = self::click(self::A, ['p202_consent' => '0']);

        foreach ([$first, $second, $refused] as $clickId) {
            self::assertSame(1, self::rows('202_click_consent_refusals', "click_id = $clickId"), "click $clickId is sent to no one");
            self::assertSame(0, self::rows('202_identity_observations', "click_id = $clickId"));
            self::assertSame(0, self::rows('202_clicks_visitor', "click_id = $clickId"));
        }
        foreach ([$bystander, $elsewhere] as $clickId) {
            self::assertSame(0, self::rows('202_click_consent_refusals', "click_id = $clickId"));
            self::assertSame(1, self::rows('202_clicks_visitor', "click_id = $clickId"), 'another visitor, and another account');
        }
        self::sweep();
        self::assertSame(2, self::rows('202_identity_visitors'), 'their visitor is gone');
        self::assertSame(1, self::rows('202_identity_signals', 'withdrawn_at IS NOT NULL AND visitor_key = 0'), 'the cookie stays refused');

        $withdrawal = new VisitorWithdrawal(self::conn());
        self::assertTrue($withdrawal->isWithdrawn(self::USER, self::A));
        self::assertFalse($withdrawal->isWithdrawn(self::USER, self::B));
        self::assertFalse($withdrawal->isWithdrawn(self::OTHER, self::A));
    }

    public function testAStaleCookieLinksNothing(): void
    {
        self::click(self::A);
        self::click(self::A, ['p202_consent' => '0']);
        $stale = self::click(self::A, ['p202_consent' => '1']);
        self::assertSame(0, self::rows('202_clicks_visitor', "click_id = $stale"));
        self::assertSame(0, self::rows('202_identity_observations', "click_id = $stale"));
        $new = self::click(self::A, ['p202_consent' => '1', 'p202lpid' => self::PAGE]);
        self::assertSame(1, self::rows('202_identity_observations', "click_id = $new"), 'a signal they did not withdraw is read, the old cookie is not');
    }

    public function testAnotherBrowserOfTheSameCustomerStaysLinked(): void
    {
        $a = self::click(self::A);
        $b = self::click(self::B);
        $customer = new IdentitySignal(SignalType::CUSTOMER, 'internal:7');
        foreach ([$a, $b] as $clickId) {
            self::conn()->transaction(static fn (): ?int => (new IdentityGraph(self::conn()))->attachClick(self::USER, $clickId, time(), [$customer]));
        }
        self::click(self::A, ['p202_consent' => '0']);
        self::assertSame(0, self::rows('202_clicks_visitor', "click_id = $a"));
        self::assertSame(1, self::rows('202_clicks_visitor', "click_id = $b"));
        self::assertSame(1, self::rows('202_identity_signals', "signal_type = 'cust' AND withdrawn_at IS NULL"));
        self::assertNotNull(self::conn()->transaction(static fn (): ?int => (new IdentityGraph(self::conn()))->attachClick(self::USER, $b, time(), [$customer])));
    }

    public function testALongHistoryIsFinishedByTheCron(): void
    {
        self::click(self::A);
        $row = self::requireScratch()->query("SELECT signal_hash FROM 202_identity_observations LIMIT 1")->fetch_row();
        $key = self::requireScratch()->query('SELECT visitor_key FROM 202_clicks_visitor LIMIT 1')->fetch_row()[0];
        foreach (array_chunk(range(1, 950), 100) as $ids) {
            self::q('INSERT INTO 202_identity_observations (click_id, signal_type, signal_hash, observed_at) VALUES '
                . implode(',', array_map(static fn (int $id): string => "($id, 'vid', '{$row[0]}', 1)", $ids)));
            self::q('INSERT INTO 202_clicks_visitor (click_id, user_id, visitor_key, click_time) VALUES '
                . implode(',', array_map(static fn (int $id): string => "($id, " . self::USER . ", $key, 1)", $ids)));
        }
        self::click(self::A, ['p202_consent' => '0']);
        self::assertSame(551, self::rows('202_clicks_visitor'), 'a request erases two batches of 200');
        self::assertTrue((new VisitorWithdrawal(self::conn()))->isWithdrawn(self::USER, self::A));
        self::assertSame(1, self::sweep()['erased']);
        self::assertSame([0, 0, 0], [self::rows('202_clicks_visitor'), self::rows('202_identity_observations'), self::rows('202_identity_visitors')]);
        self::assertSame(952, self::rows('202_click_consent_refusals'));
        self::assertSame(['refusals' => 0, 'erased' => 0, 'pruned' => 0, 'failed' => 0], self::sweep(), 'nothing is left to find');
    }

    /** gpx.php?subid=<a guessed id>&p202_consent=0: it names a click, not a browser. */
    public function testARefusalThatBringsNoCookieReachesItsClickOnly(): void
    {
        $earlier = self::click(self::A);
        $converted = self::click(self::A);
        ConsentRefusal::record(self::conn(), $converted, time());
        self::assertSame(0, self::sweep()['failed']);
        self::assertSame([0, 1], [self::rows('202_clicks_visitor', "click_id = $converted"), self::rows('202_clicks_visitor', "click_id = $earlier")]);
        self::assertSame(0, self::rows('202_click_consent_refusals', "click_id = $earlier"));
        self::assertFalse((new VisitorWithdrawal(self::conn()))->isWithdrawn(self::USER, self::A));
        self::assertSame(['refusals' => 0, 'erased' => 0, 'pruned' => 0, 'failed' => 0], self::sweep(), 'the click is not found again');
    }

    /** A link copied from a page carries that visitor's p202lpid; whoever opens it may refuse for themselves alone. */
    public function testAPageIdInACopiedLinkRefusesForNobodyElse(): void
    {
        $owner = self::click(self::A, ['p202lpid' => self::PAGE]);
        $copied = self::click(self::B, ['p202lpid' => self::PAGE]);
        $refused = self::click(self::B, ['p202lpid' => self::PAGE, 'p202_consent' => '0']);
        self::sweep();
        self::assertSame([1, 0, 0], array_map(static fn (int $id): int => self::rows('202_clicks_visitor', "click_id = $id"), [$owner, $copied, $refused]));
        self::assertSame(0, self::rows('202_click_consent_refusals', "click_id = $owner"));
        self::assertFalse((new VisitorWithdrawal(self::conn()))->isWithdrawn(self::USER, self::A));
        self::assertSame(1, self::rows('202_identity_signals', "signal_type = 'lpid' AND withdrawn_at IS NULL"));
    }

    public function testAMarkGoesOnceNoCookieCanCarryItsId(): void
    {
        self::click(self::A);
        self::click(self::A, ['p202_consent' => '0']);
        self::q('UPDATE 202_identity_signals SET withdrawn_at = ' . (time() - VisitorWithdrawal::KEPT + 3600));
        self::assertSame(0, self::sweep()['pruned']);
        self::q('UPDATE 202_identity_signals SET withdrawn_at = ' . (time() - VisitorWithdrawal::KEPT - 1));
        self::assertSame(1, self::sweep()['pruned']);
    }

    public function testBeforeTheUpgradeAClickLinksAndARefusalIsKept(): void
    {
        self::q('ALTER TABLE 202_identity_signals DROP COLUMN withdrawn_at');
        $log = ini_set('error_log', '/dev/null');
        try {
            $clickId = self::click(self::A);
            self::assertSame(1, self::rows('202_clicks_visitor', "click_id = $clickId"));
            self::assertFalse((new VisitorWithdrawal(self::conn()))->isWithdrawn(self::USER, self::A));
            $refused = self::click(self::A, ['p202_consent' => '0']);
            self::assertSame(1, self::rows('202_click_consent_refusals', "click_id = $refused"));
        } finally {
            ini_set('error_log', (string) $log);
            self::q('ALTER TABLE 202_identity_signals ADD COLUMN withdrawn_at int(10) unsigned DEFAULT NULL, ADD KEY withdrawn (withdrawn_at)');
        }
    }
}
