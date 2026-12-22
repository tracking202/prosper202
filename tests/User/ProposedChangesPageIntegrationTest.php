<?php

declare(strict_types=1);

namespace Tests\User;

use Api\V3\Support\AiConnect;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Proposals\ProposalLink;
use Prosper202\Proposals\ProposalNotices;
use Tests\Report\ScratchReportDatabase;
use Tests\Support\ServedInstall;

/**
 * Account › Proposed changes and its API calls, as served: what a notice's
 * link opens and for whom, and what the page's own session may do.
 * tests/browser/specs/proposed-changes.spec.js drives the script itself.
 *
 * @group integration
 */
final class ProposedChangesPageIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use ServedInstall;

    private const OWNER = 3981;
    private const OTHER = 3982;
    private const PAGE = '/202-account/proposed-changes.php';
    private const UNAVAILABLE = 'That proposed change is not available.';

    public static function setUpBeforeClass(): void
    {
        self::serve();
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServing();
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireServed();
        self::cleanUp();
        self::served(self::OWNER, 3);
        self::served(self::OTHER, 3);
    }

    private static function cleanUp(): void
    {
        foreach ([self::OWNER, self::OTHER] as $user) {
            self::q("DELETE FROM 202_aff_networks WHERE user_id = $user");
            self::q("DELETE FROM 202_proposal_notices WHERE user_id = $user");
            self::forget($user);
        }
    }

    private static function propose(int $userId, string $name): string
    {
        $key = self::key($userId, (string) AiConnect::scopeFor('propose'), 'AI: Helper app');
        [$status, $answer, $raw] = self::api('POST', '/aff-networks?staged=1', $key, ['aff_network_name' => $name]);
        self::assertSame(202, $status, $raw . self::serverLog());

        return (string) $answer['data']['change_id'];
    }

    private static function link(string $changeId, int $userId, int $expires): string
    {
        return ProposalLink::issue($changeId, $userId, $expires, ProposalLink::key(new Connection(self::requireScratch())));
    }

    private static function open(string $page): string
    {
        self::assertSame(1, preg_match('/data-open="([^"]*)"/', $page, $m), 'the page was drawn: ' . substr($page, 0, 500) . self::serverLog());

        return $m[1];
    }

    /** What two pages say, without what differs between any two answers: a token, and the footer's clock. */
    private static function said(string $page): string
    {
        return (string) preg_replace(['/[0-9a-f]{32,}/', '/Local time: [^<]*/'], '*', $page);
    }

    public function testALinkOpenedSignedOutGoesToTheSignInAndComesBackToItsChange(): void
    {
        $id = self::propose(self::OWNER, 'Linked');
        $target = self::PAGE . '?link=' . self::link($id, self::OWNER, time() + 600);
        $jar = self::$dir . '/jar-link';
        [$status, , $body, $login] = self::call('GET', $target, $jar);
        self::assertSame(302, $status);
        self::assertStringNotContainsString($id, $body);
        self::assertSame('/202-login.php', parse_url($login, PHP_URL_PATH));

        self::signIn(self::OWNER, '?' . parse_url($login, PHP_URL_QUERY), $landing, $jar);
        self::assertSame($target, parse_url((string) $landing, PHP_URL_PATH) . '?' . parse_url((string) $landing, PHP_URL_QUERY));
        [$status, , $page] = self::call('GET', $target, $jar);
        self::assertSame([200, $id], [$status, self::open($page)]);
        self::assertStringNotContainsString(self::UNAVAILABLE . '</div>', $page);

        [, $answer] = self::call('GET', '/api/v3/staged-changes/' . $id, $jar);
        self::assertSame('staged', $answer['data']['status'] ?? null, 'opening it decided nothing');
    }

    public function testThePageIsNotDrawnInsideAnother(): void
    {
        $headers = [];
        $ch = curl_init(self::$base . self::PAGE);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => self::signIn(self::OWNER),
            CURLOPT_USERAGENT => self::$agent, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $headers[] = strtolower(trim($line));

                return strlen($line);
            }]);
        self::open((string) curl_exec($ch));
        curl_close($ch);
        self::assertContains('x-frame-options: deny', $headers);
    }

    public function testEveryLinkThatOpensNothingGetsOneAnswer(): void
    {
        $id = self::propose(self::OWNER, 'Mine');
        $others = self::propose(self::OTHER, 'Theirs');
        $jar = self::signIn(self::OWNER);
        self::call('GET', self::PAGE, $jar); // a session's first page carries the consent banner
        $good = self::link($id, self::OWNER, time() + 600);
        $links = [
            'ended' => self::link($id, self::OWNER, time() - 1),
            'altered' => substr($good, 0, -1) . ($good[-1] === '0' ? '1' : '0'),
            'for another user' => self::link($others, self::OTHER, time() + 600),
            'for another user\'s sign-in to one\'s own change' => self::link($id, self::OTHER, time() + 600),
            'not a link' => 'x',
            'a change id' => $id,
        ];
        $said = [];
        foreach ($links as $what => $link) {
            [$status, , $page] = self::call('GET', self::PAGE . '?link=' . rawurlencode($link), $jar);
            self::assertSame([200, ''], [$status, self::open($page)], $what);
            self::assertStringContainsString('<div class="p202-flash__body">' . self::UNAVAILABLE . '</div>', $page, $what);
            $said[$what] = self::said($page);
        }
        foreach ($said as $what => $page) {
            self::assertSame($said['ended'], $page, 'the page does not say which: ' . $what);
        }
        [$status, , $page] = self::call('GET', self::PAGE . '?link%5B%5D=x', $jar);
        self::assertSame([200, ''], [$status, self::open($page)]);
    }

    public function testThePagesSessionMayApproveOnlyWithItsToken(): void
    {
        $id = self::propose(self::OWNER, 'From the page');
        $jar = self::signIn(self::OWNER);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertSame(1, preg_match('/data-token="([^"]+)"/', $page, $m), $page);
        [, $review] = self::call('GET', "/api/v3/staged-changes/$id/review", $jar);
        $body = (string) json_encode(['shown' => $review['data']['shown']]);

        foreach (['apply', 'discard'] as $verb) {
            [$status] = self::call('POST', "/api/v3/staged-changes/$id/$verb", $jar, [], $body);
            self::assertSame(403, $status, $verb . ' without the token');
            [$status] = self::call('POST', "/api/v3/staged-changes/$id/$verb", $jar, ['X-P202-CSRF: wrong'], $body);
            self::assertSame(403, $status, $verb . ' with another');
            [$status] = self::call('POST', "/api/v3/staged-changes/$id/$verb", '', ['X-P202-CSRF: ' . $m[1]], $body);
            self::assertSame(401, $status, $verb . ' signed out');
        }
        $theirs = self::signIn(self::OTHER);
        [$status] = self::call('POST', "/api/v3/staged-changes/$id/apply", $theirs, ['X-P202-CSRF: ' . self::csrf($theirs)], $body);
        self::assertSame(403, $status, 'another user, signed in');

        [$status, , $raw] = self::call('POST', "/api/v3/staged-changes/$id/apply", $jar, ['X-P202-CSRF: ' . $m[1]], $body);
        self::assertSame(200, $status, $raw . self::serverLog());
        $made = self::requireScratch()->query('SELECT aff_network_name FROM 202_aff_networks WHERE user_id = ' . self::OWNER)->fetch_all();
        self::assertSame([['From the page']], $made);
    }

    public function testApprovingAsksForThePermissionTheWriteDoes(): void
    {
        self::q('UPDATE 202_user_role SET role_id = 2 WHERE user_id = ' . self::OWNER);
        $jar = self::signIn(self::OWNER);
        self::q('INSERT INTO 202_aff_networks SET user_id = ' . self::OWNER . ", aff_network_name = 'Kept', aff_network_time = 1");
        $network = self::$db->insert_id;
        [$status, $answer, $raw] = self::api('DELETE', "/aff-networks/$network?staged=1", self::key(self::OWNER, (string) AiConnect::scopeFor('propose'), 'AI: x'));
        self::assertSame(202, $status, $raw);
        $id = $answer['data']['change_id'];
        self::q('UPDATE 202_user_role SET role_id = 3 WHERE user_id = ' . self::OWNER);
        [$status, , $raw] = self::call('POST', "/api/v3/staged-changes/$id/apply", $jar, ['X-P202-CSRF: ' . self::csrf($jar)], '{}');
        self::assertSame(403, $status, $raw);
        self::assertStringContainsString('remove_campaign_category', $raw);
        self::assertSame('0', (string) self::$db->query("SELECT aff_network_deleted FROM 202_aff_networks WHERE aff_network_id = $network")->fetch_row()[0]);
    }

    public function testTheNoticeSettingIsOffUntilSavedWithTheToken(): void
    {
        self::q('UPDATE 202_user_role SET role_id = 2 WHERE user_id = ' . self::OWNER); // has the personal settings
        $jar = self::signIn(self::OWNER);
        $conn = new Connection(self::requireScratch());
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertSame(1, preg_match('#<section[^>]* id="notices">.*?</section>#s', $page, $form), $page);
        self::assertStringNotContainsString(' checked', $form[0]);
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $form[0], $m);
        $fields = array_combine($m[1], $m[2]) + ['notify_proposals' => '1'];

        self::call('POST', self::PAGE, $jar, [], null, ['token' => 'wrong'] + $fields);
        self::assertFalse(ProposalNotices::enabled($conn, self::OWNER), 'refused without the session\'s token');
        [$status] = self::call('POST', self::PAGE, $jar, [], null, $fields);
        self::assertSame(303, $status);
        self::assertTrue(ProposalNotices::enabled($conn, self::OWNER), self::serverLog());
        self::assertFalse(ProposalNotices::enabled($conn, self::OTHER));

        self::propose(self::OWNER, 'Counted');
        $row = self::$db->query('SELECT waiting FROM 202_proposal_notices WHERE user_id = ' . self::OWNER)->fetch_row();
        self::assertSame('1', (string) $row[0], 'staging through the API counts it');

        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertStringContainsString('name="notify_proposals" value="1" checked', $page);
    }
}
