<?php

declare(strict_types=1);

namespace Tests\Proposals;

use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Database\Connection;
use Prosper202\Notifications\TelegramBot;
use Prosper202\Proposals\ProposalLink;
use Prosper202\Proposals\ProposalNotices;
use Prosper202\Security\IntegrationSecretStore;
use Tests\Report\ScratchReportDatabase;

/**
 * The notices of proposed changes on a real server: off until asked for, one
 * for several proposals, on the channels the alert settings name.
 *
 * @group integration
 */
final class ProposalNoticesIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 3971;
    private const OTHER = 3972;
    private const T = 1800000000;
    private const URL = 'https://track.example/p202/';

    /** @var list<array{0: string, 1: string, 2: string}> to, subject, body */
    private array $mailed = [];
    private bool $mailTakes = true;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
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
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::row('202_users_pref', [
                'user_id' => $user,
                'user_slack_incoming_webhook' => 'https://hooks.slack.example/' . $user,
                'user_tracking_domain' => 'track.example',
            ]);
        }
        $this->mailed = [];
        $this->mailTakes = true;
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $user) {
            foreach (['202_proposal_notices', '202_outbox', '202_alert_settings', '202_users_pref', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
    }

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    private function channels(int $user, bool $slack, bool $email): void
    {
        self::q("REPLACE INTO 202_alert_settings SET user_id = $user, enabled = 0, notify_slack = " . (int) $slack
            . ', notify_email = ' . (int) $email . ', notify_webhook = 1, gap_multiple = 6, min_conversions = 5, updated_at = 0');
    }

    private function run202(int $now, ?string $url = self::URL): int
    {
        $notifier = new AlertNotifier(self::conn(), mailer: function (string $to, string $subject, string $body, string $headers): bool {
            $this->mailed[] = [$to, $subject, $body];

            return $this->mailTakes;
        });

        return (new ProposalNotices(self::conn(), $notifier, $url))->sendDue($now);
    }

    private static function stage(int $user, string $digit, int $now): void
    {
        ProposalNotices::noteStaged(self::requireScratch(), $user, 'chg_' . str_repeat($digit, 24), $now + 86400, $now);
    }

    /** @return list<string> the Slack texts queued for the user */
    private static function slack(int $user): array
    {
        $rows = self::requireScratch()->query("SELECT payload FROM 202_outbox WHERE channel = 'slack' AND user_id = $user ORDER BY 1")->fetch_all(MYSQLI_ASSOC);

        return array_map(static function (array $row): string {
            parse_str($row['payload'], $form);

            return json_decode($form['payload'], true, 8, JSON_THROW_ON_ERROR)['text'];
        }, $rows);
    }

    public function testNobodyIsToldUntilTheyAskToBe(): void
    {
        $this->channels(self::USER, true, true);
        self::assertFalse(ProposalNotices::enabled(self::conn(), self::USER));
        self::stage(self::USER, 'a', self::T);
        self::assertSame(0, $this->run202(self::T + 3600));

        ProposalNotices::save(self::conn(), self::USER, true);
        self::assertTrue(ProposalNotices::enabled(self::conn(), self::USER));
        self::assertSame(0, $this->run202(self::T + 3600), 'what was proposed before is not told of');
        self::stage(self::USER, 'b', self::T + 3600);
        ProposalNotices::save(self::conn(), self::USER, false);
        self::assertSame(0, $this->run202(self::T + 7200), 'nor after it is turned off');
        self::assertSame([[], []], [$this->mailed, self::slack(self::USER)]);
    }

    public function testSeveralProposalsMakeOneNotice(): void
    {
        $this->channels(self::USER, true, true);
        ProposalNotices::save(self::conn(), self::USER, true);
        self::stage(self::USER, 'a', self::T);
        self::stage(self::USER, 'b', self::T + 5);
        self::stage(self::USER, 'c', self::T + 60);
        self::assertSame(0, $this->run202(self::T + ProposalNotices::WAIT - 1), 'it waits for more to join');
        self::assertSame(1, $this->run202(self::T + ProposalNotices::WAIT));
        self::assertSame(0, $this->run202(self::T + ProposalNotices::WAIT + 60), 'once');

        self::assertCount(1, $this->mailed);
        [$to, $subject, $body] = $this->mailed[0];
        self::assertSame(['rp' . self::USER . '@example.com', '[Prosper202] 3 changes were proposed for your approval'], [$to, $subject]);
        self::assertSame(1, preg_match('#Look at the first one: ' . preg_quote(self::URL . ProposalNotices::PAGE . '?link=', '#') . '(\S+)#', $body, $m), $body);
        self::assertSame(
            'chg_' . str_repeat('a', 24),
            ProposalLink::read($m[1], self::USER, self::T + 86400, ProposalLink::key(self::conn()))
        );
        $slack = self::slack(self::USER);
        self::assertCount(1, $slack);
        self::assertStringContainsString('*3 changes were proposed for your approval.*', $slack[0]);
        self::assertStringContainsString('<' . self::URL . ProposalNotices::PAGE . '?link=' . $m[1] . '|Look at the first one>', $slack[0]);
        self::assertSame([], self::slack(self::OTHER));

        self::stage(self::USER, 'd', self::T + 200);
        self::assertSame(0, $this->run202(self::T + 400), 'no second notice so soon');
        self::assertSame(1, $this->run202(self::T + ProposalNotices::WAIT + ProposalNotices::BETWEEN));
        self::assertSame('[Prosper202] A change was proposed for your approval', $this->mailed[1][1]);
    }

    public function testAProposalDecidedFirstIsNotToldOf(): void
    {
        $this->channels(self::USER, true, true);
        ProposalNotices::save(self::conn(), self::USER, true);
        self::stage(self::USER, 'a', self::T);
        self::stage(self::USER, 'b', self::T + 5);
        $decide = static fn (string $digit, int $stagedAt) => ProposalNotices::noteDecided(
            self::requireScratch(), self::USER, 'chg_' . str_repeat($digit, 24), $stagedAt
        );
        $decide('z', self::T - 1); // staged before the count began, so never in it
        $decide('b', self::T + 5);
        self::assertSame(1, $this->run202(self::T + 300));
        self::assertSame('[Prosper202] A change was proposed for your approval', $this->mailed[0][1]);

        self::stage(self::USER, 'c', self::T + 2000);
        $decide('c', self::T + 2000);
        $decide('c', self::T + 2000);
        self::assertSame(0, $this->run202(self::T + 3000), 'nothing waits');
        self::stage(self::USER, 'd', self::T + 4000);
        self::assertSame(1, $this->run202(self::T + 4000 + ProposalNotices::WAIT), 'and the next is told of');
        self::assertCount(2, $this->mailed);
    }

    public function testANoticeNeverLinksToADecidedChange(): void
    {
        $this->channels(self::USER, true, true);
        ProposalNotices::save(self::conn(), self::USER, true);
        self::stage(self::USER, 'a', self::T);
        self::stage(self::USER, 'b', self::T + 5);
        ProposalNotices::noteDecided(self::requireScratch(), self::USER, 'chg_' . str_repeat('a', 24), self::T);
        self::assertSame(1, $this->run202(self::T + 300));
        foreach ([$this->mailed[0][2], self::slack(self::USER)[0]] as $text) {
            self::assertStringNotContainsString('?link=', $text);
            self::assertStringContainsString(self::URL . ProposalNotices::PAGE, $text);
        }
    }

    public function testAProposalDecidedWhileItsNoticeWaitsForARetryIsNotToldOf(): void
    {
        $this->channels(self::USER, false, true);
        ProposalNotices::save(self::conn(), self::USER, true);
        self::stage(self::USER, 'a', self::T);
        $this->mailTakes = false;
        self::assertSame(0, $this->run202(self::T + 300));
        self::assertCount(1, $this->mailed);
        ProposalNotices::noteDecided(self::requireScratch(), self::USER, 'chg_' . str_repeat('a', 24), self::T);
        $this->mailTakes = true;
        self::assertSame(0, $this->run202(self::T + 300 + ProposalNotices::RETRY + ProposalNotices::WAIT));
        self::assertCount(1, $this->mailed);
        self::stage(self::USER, 'b', self::T + 5000);
        self::assertSame(1, $this->run202(self::T + 5000 + ProposalNotices::WAIT), 'the next is not held back by the retry');
    }

    public function testTheChannelsAreTheOnesTheAlertsUse(): void
    {
        foreach ([[true, false], [false, true], [false, false]] as [$slack, $email]) {
            $this->setUp();
            $this->channels(self::USER, $slack, $email);
            ProposalNotices::save(self::conn(), self::USER, true);
            self::stage(self::USER, 'a', self::T);
            self::assertSame($slack || $email ? 1 : 0, $this->run202(self::T + 300));
            self::assertSame([(int) $slack, (int) $email], [count(self::slack(self::USER)), count($this->mailed)]);
            self::assertSame(0, $this->run202(self::T + 9000), 'nothing is left waiting');
        }
    }

    /** ZG15: an account whose only chat is Telegram's. */
    public function testATelegramChatIsToldInTheSameTransaction(): void
    {
        $this->channels(self::USER, true, false);
        self::q("UPDATE 202_users_pref SET user_slack_incoming_webhook = '' WHERE user_id = " . self::USER);
        (new IntegrationSecretStore(self::conn()))->put(
            self::USER,
            TelegramBot::NAME,
            '123456789:AAsecretTokenPart_-secretTokenPart1 42',
            0,
            self::USER,
            'page',
            self::T
        );
        try {
            ProposalNotices::save(self::conn(), self::USER, true);
            self::stage(self::USER, 'a', self::T);
            self::assertSame(1, $this->run202(self::T + 300));
            $queued = self::requireScratch()->query(
                "SELECT channel, event_name, payload FROM 202_outbox WHERE user_id = " . self::USER
            )->fetch_all(MYSQLI_ASSOC);
            self::assertSame(
                [['telegram', 'changes_proposed']],
                array_map(static fn (array $r): array => [$r['channel'], $r['event_name']], $queued)
            );
            self::assertStringContainsString('<b>A change was proposed for your approval.</b>', $queued[0]['payload']);
            self::assertStringContainsString(
                '<a href="' . self::URL . ProposalNotices::PAGE . '?link=',
                $queued[0]['payload']
            );
            self::assertSame(0, $this->run202(self::T + 9000), 'nothing is left waiting');

            self::q('UPDATE 202_alert_settings SET notify_telegram = 0 WHERE user_id = ' . self::USER);
            self::stage(self::USER, 'b', self::T + 20000);
            self::assertSame(0, $this->run202(self::T + 21000), 'the alerts\' switch is this notice\'s too');
        } finally {
            self::q('DELETE FROM 202_integration_secrets WHERE user_id = ' . self::USER);
        }
    }

    public function testAnEmailNobodyTookIsTriedAgainWhileItsChangeCanBeApproved(): void
    {
        $this->channels(self::USER, false, true);
        ProposalNotices::save(self::conn(), self::USER, true);
        self::stage(self::USER, 'a', self::T);
        $this->mailTakes = false;
        self::assertSame(0, $this->run202(self::T + 300));
        self::stage(self::USER, 'b', self::T + 400);
        $this->mailTakes = true;
        self::assertSame(0, $this->run202(self::T + 1000), 'not at once');
        self::assertSame(1, $this->run202(self::T + 300 + ProposalNotices::RETRY + ProposalNotices::WAIT));
        self::assertCount(2, $this->mailed);
        self::assertSame('[Prosper202] 2 changes were proposed for your approval', $this->mailed[1][1]);
        self::assertStringContainsString('?link=' . str_repeat('a', 24) . '.', $this->mailed[1][2]);

        self::stage(self::USER, 'c', self::T + 10000);
        $this->mailTakes = false;
        self::assertSame(0, $this->run202(self::T + 10000 + 86400 - 60));
        self::assertSame(0, $this->run202(self::T + 10000 + 90000), 'a change that expired is not told of again');
        self::assertCount(3, $this->mailed);
    }

    public function testAnInstallWhoseAddressIsUnknownNamesThePage(): void
    {
        $this->channels(self::USER, true, true);
        ProposalNotices::save(self::conn(), self::USER, true);
        self::stage(self::USER, 'a', self::T);
        self::assertSame(1, $this->run202(self::T + 300, null));
        foreach ([$this->mailed[0][2], self::slack(self::USER)[0]] as $text) {
            self::assertStringContainsString('Open Account › Proposed changes in Prosper202 to look at it.', $text);
            self::assertStringNotContainsString('http', $text);
        }
    }

    public function testAUserWhoMayNoLongerActIsNotTold(): void
    {
        $this->channels(self::USER, true, true);
        ProposalNotices::save(self::conn(), self::USER, true);
        self::stage(self::USER, 'a', self::T);
        self::q('UPDATE 202_users SET user_active = 0 WHERE user_id = ' . self::USER);
        self::assertSame(0, $this->run202(self::T + 300));
    }

    public function testAFailureToCountNeverReachesTheProposal(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'p202-log');
        $was = ini_set('error_log', $log);
        self::q('RENAME TABLE 202_proposal_notices TO 202_proposal_notices_away');
        try {
            self::stage(self::USER, 'a', self::T);
        } finally {
            self::q('RENAME TABLE 202_proposal_notices_away TO 202_proposal_notices');
            ini_set('error_log', (string) $was);
        }
        self::assertStringContainsString('chg_' . str_repeat('a', 24) . ': its notice was not queued', (string) file_get_contents($log));
        unlink($log);
    }
}
