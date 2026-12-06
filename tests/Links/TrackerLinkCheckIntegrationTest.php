<?php

declare(strict_types=1);

namespace Tests\Links;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Links\TrackerLinkCheck;
use Prosper202\Links\TrackingLinkLint;

/**
 * Setup › Check Links' install half on a real server: a link with t202id held
 * to the tracker it names in the account, its campaign and its traffic
 * source's variables; another account's tracker, campaign or source names
 * nothing.
 *
 * @group integration
 */
final class TrackerLinkCheckIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 990601;
    private const OTHER = 990602;
    private const ID = 990601; // the first id of every seeded row
    private const LIVE = 99060101;      // tracker_id_public: the owner's, on a live campaign
    private const DELETED = 99060102;   // the owner's, its campaign deleted
    private const ELSEWHERE = 99060103; // the owner's, on an account whose source id is the other account's
    private const THEIRS = 99060104;    // the other account's
    private const ROTATOR = 99060105;    // the owner's redirector tracker (campaign 0)
    private const ROTATOR_GONE = 99060106; // a redirector tracker naming the other account's redirector
    private const LANDING = 99060107;    // the owner's advanced landing page tracker (campaign 0)
    private const LANDING_DELETED = 99060108; // the same on a deleted advanced landing page
    private const SIMPLE = 99060109;     // the owner's simple landing page tracker, on a live campaign
    private const SIMPLE_DELETED = 99060110; // the same on a deleted simple landing page
    private const SIMPLE_GONE = 99060111; // the same naming a landing page that is not the account's
    private const REDIRECT = 'https://t.example/tracking202/redirect/dl.php?';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        $id = self::ID;
        $now = time();
        self::q("INSERT INTO 202_ppc_networks (ppc_network_id, user_id, ppc_network_name, ppc_network_time) VALUES
            ($id, " . self::OWNER . ", 'Google Ads', $now), ($id + 1, " . self::OTHER . ", 'Their Source', $now)");
        self::q("INSERT INTO 202_ppc_network_variables (ppc_network_id, name, parameter, placeholder, deleted) VALUES
            ($id, 'Ad group', 'c1', '{adgroupid}', 0), ($id, 'Old', 'c2', '{old}', 1),
            ($id + 1, 'Their placement', 'c3', '{placement}', 0)");
        self::q("INSERT INTO 202_ppc_accounts
                (ppc_account_id, user_id, ppc_network_id, ppc_account_name, ppc_account_time) VALUES
            ($id, " . self::OWNER . ", $id, 'Main', $now), ($id + 1, " . self::OWNER . ", $id + 1, 'Stray', $now),
            ($id + 2, " . self::OTHER . ", $id + 1, 'Theirs', $now)");
        self::q("INSERT INTO 202_aff_campaigns
                (aff_campaign_id, user_id, aff_network_id, aff_campaign_deleted, aff_campaign_name,
                aff_campaign_url, aff_campaign_payout, aff_campaign_time, aff_campaign_foreign_payout) VALUES
            ($id, " . self::OWNER . ", 1, 0, 'Spring', 'https://offer.example/', 1, $now, 1),
            ($id + 1, " . self::OWNER . ", 1, 1, 'Old offer', 'https://offer.example/', 1, $now, 1),
            ($id + 2, " . self::OTHER . ", 1, 0, 'Their offer', 'https://offer.example/', 1, $now, 1)");
        self::q("INSERT INTO 202_trackers
                (tracker_id, user_id, tracker_id_public, aff_campaign_id, text_ad_id, ppc_account_id,
                landing_page_id, click_cloaking, tracker_time) VALUES
            ($id, " . self::OWNER . ', ' . self::LIVE . ", $id, 0, $id, 0, 0, $now),
            ($id + 1, " . self::OWNER . ', ' . self::DELETED . ", $id + 1, 0, $id, 0, 0, $now),
            ($id + 2, " . self::OWNER . ', ' . self::ELSEWHERE . ", $id, 0, $id + 1, 0, 0, $now),
            ($id + 3, " . self::OTHER . ', ' . self::THEIRS . ", $id + 2, 0, $id + 2, 0, 0, $now)");
        self::q("INSERT INTO 202_rotators (id, public_id, user_id, name) VALUES
            ($id, $id, " . self::OWNER . ", 'Main redirector'), ($id + 1, $id + 1, " . self::OTHER . ", 'Theirs')");
        self::q("INSERT INTO 202_landing_pages
                (landing_page_id, user_id, aff_campaign_id, landing_page_nickname, landing_page_url,
                landing_page_deleted, landing_page_time, landing_page_type) VALUES
            ($id, " . self::OWNER . ", 0, 'Advanced page', 'https://lp.example/', 0, $now, 1),
            ($id + 1, " . self::OWNER . ", 0, 'Retired page', 'https://lp.example/old', 1, $now, 1),
            ($id + 2, " . self::OWNER . ", $id, 'Simple page', 'https://lp.example/simple', 0, $now, 0),
            ($id + 3, " . self::OWNER . ", $id, 'Old simple page', 'https://lp.example/s-old', 1, $now, 0),
            ($id + 4, " . self::OTHER . ", $id + 2, 'Their page', 'https://lp.example/theirs', 0, $now, 0)");
        self::q("INSERT INTO 202_trackers
                (tracker_id, user_id, tracker_id_public, aff_campaign_id, text_ad_id, ppc_account_id,
                landing_page_id, rotator_id, click_cloaking, tracker_time) VALUES
            ($id + 4, " . self::OWNER . ', ' . self::ROTATOR . ", 0, 0, $id, 0, $id, 0, $now),
            ($id + 5, " . self::OWNER . ', ' . self::ROTATOR_GONE . ", 0, 0, $id, 0, $id + 1, 0, $now),
            ($id + 6, " . self::OWNER . ', ' . self::LANDING . ", 0, 0, $id, $id, 0, 0, $now),
            ($id + 7, " . self::OWNER . ', ' . self::LANDING_DELETED . ", 0, 0, $id, $id + 1, 0, 0, $now),
            ($id + 8, " . self::OWNER . ', ' . self::SIMPLE . ", $id, 0, $id, $id + 2, 0, 0, $now),
            ($id + 9, " . self::OWNER . ', ' . self::SIMPLE_DELETED . ", $id, 0, $id, $id + 3, 0, 0, $now),
            ($id + 10, " . self::OWNER . ', ' . self::SIMPLE_GONE . ", $id, 0, $id, $id + 4, 0, 0, $now)");
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    private static function cleanUp(): void
    {
        $users = self::OWNER . ', ' . self::OTHER;
        self::q("DELETE FROM 202_trackers WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_rotators WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_landing_pages WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_aff_campaigns WHERE user_id IN ($users)");
        self::q("DELETE FROM 202_ppc_accounts WHERE user_id IN ($users)");
        self::q(
            'DELETE FROM 202_ppc_network_variables WHERE ppc_network_id BETWEEN ' . self::ID . ' AND ' . (self::ID + 9)
        );
        self::q("DELETE FROM 202_ppc_networks WHERE user_id IN ($users)");
    }

    /**
     * @param list<string> $links
     * @return list<array<string, mixed>>
     */
    private static function check(array $links, string $domain = 't.example'): array
    {
        $checked = (new TrackerLinkCheck(new Connection(self::requireScratch()), self::OWNER, $domain))
            ->apply(TrackingLinkLint::checkAll($links, 'google'));
        $counts = ['break' => 0, 'warn' => 0, 'ok' => 0];
        foreach ($checked['links'] as $link) {
            $counts[$link['status']]++;
        }
        self::assertSame($counts, $checked['counts'], 'the counts are the statuses after the tracker check');

        return $checked['links'];
    }

    /** @param array<string, mixed> $result */
    private static function codes(array $result): array
    {
        return array_column($result['issues'], 'code');
    }

    public function testALinkFromGetLinksNamesItsTrackerAndIsClean(): void
    {
        [$result] = self::check([self::REDIRECT . 't202id=' . self::LIVE . '&t202kw={keyword}&c1={adgroupid}']);

        self::assertSame([], self::codes($result));
        self::assertSame('ok', $result['status']);
        self::assertSame([
            'tracker_id' => self::ID, 'tracker_id_public' => self::LIVE, 'campaign' => 'Spring',
            'traffic_source' => 'Google Ads', 'traffic_source_account' => 'Main',
        ], $result['tracker']);
    }

    public function testTheCheckerRecognizesEncodedTrackerKeysAndDuplicateSpellings(): void
    {
        $encoded = '%74202id';
        $suffix = '&t202kw={keyword}&c1={adgroupid}';
        [$valid, $missing, $duplicate, $wrongCase] = self::check([
            self::REDIRECT . $encoded . '=' . self::LIVE . $suffix,
            self::REDIRECT . substr($suffix, 1),
            self::REDIRECT . $encoded . '=' . self::LIVE . '&t202id=' . self::THEIRS . $suffix,
            self::REDIRECT . '%54202id=' . self::LIVE . $suffix,
        ]);

        self::assertSame([], self::codes($valid));
        self::assertSame(self::LIVE, $valid['tracker']['tracker_id_public']);
        self::assertSame($encoded, $valid['params'][0]['key']);
        self::assertSame(['notrackerid'], self::codes($missing));
        self::assertContains('dup', self::codes($duplicate));
        self::assertContains('notracker', self::codes($duplicate), 'PHP retains the last conflicting value');
        self::assertSame(['trackercase'], self::codes($wrongCase));
        self::assertStringContainsString('%54202id', $wrongCase['issues'][0]['text']);
    }

    public function testCaseVariantsDoNotHideTheTrackerPHPReads(): void
    {
        $upper = '%54202id=' . self::THEIRS;
        $lower = '%74202id=' . self::LIVE;
        $suffix = '&t202kw={keyword}&c1={adgroupid}';
        $links = [
            self::REDIRECT . "$upper&$lower" . $suffix,
            self::REDIRECT . "$lower&$upper" . $suffix,
            self::REDIRECT . "$lower&t202id=" . self::LIVE . $suffix,
        ];
        foreach (self::check($links) as $index => $result) {
            self::assertSame($links[$index], $result['link']);
            self::assertSame(self::LIVE, $result['tracker']['tracker_id_public']);
            self::assertSame($index === 2 ? ['dupsame'] : [], self::codes($result));
        }
    }

    public function testAVariableItsSourcePassesAndTheKeywordAreAskedFor(): void
    {
        [$result] = self::check([self::REDIRECT . 't202id=' . self::LIVE]);

        self::assertSame(['trackervar', 'nokeyword'], self::codes($result), 'the deleted variable c2 is not asked for');
        self::assertSame('warn', $result['status']);
        self::assertStringContainsString('c1={adgroupid}', $result['issues'][0]['text']);
    }

    public function testADeletedCampaignBreaksTheLink(): void
    {
        [$result] = self::check([self::REDIRECT . 't202id=' . self::DELETED . '&t202kw={keyword}&c1={adgroupid}']);

        self::assertSame(['trackercampaign'], self::codes($result));
        self::assertSame('break', $result['status']);
        self::assertStringContainsString('Old offer', $result['issues'][0]['text']);
    }

    public function testARedirectorTrackerIsHeldToItsRedirectorNotACampaign(): void
    {
        $rtr = 'https://t.example/tracking202/redirect/rtr.php?';
        [$live, $gone] = self::check([
            $rtr . 't202id=' . self::ROTATOR . '&t202kw={keyword}&c1={adgroupid}',
            $rtr . 't202id=' . self::ROTATOR_GONE . '&t202kw={keyword}&c1={adgroupid}',
        ]);

        self::assertSame([], self::codes($live), 'campaign 0 is how Get Links stores a redirector tracker');
        self::assertSame('ok', $live['status']);
        self::assertSame(['trackerredirector'], self::codes($gone), 'another account\'s redirector names nothing');
        self::assertSame('break', $gone['status']);

        foreach (['dl.php', 'pt.php'] as $script) {
            [$wrong] = self::check([
                'https://t.example/tracking202/redirect/' . $script . '?t202id=' . self::ROTATOR
                . '&t202kw={keyword}&c1={adgroupid}',
            ]);
            self::assertSame(['trackerpath'], self::codes($wrong), $script . ' runs no redirector');
            self::assertSame('break', $wrong['status']);
        }
    }

    public function testAnAdvancedLandingPageTrackerIsHeldToItsPage(): void
    {
        $page = 'https://lp.example/?';
        [$live, $deleted, $template, $direct, $rotator] = self::check([
            $page . 't202id=' . self::LANDING . '&t202kw={keyword}&c1={adgroupid}',
            $page . 't202id=' . self::LANDING_DELETED . '&t202kw={keyword}&c1={adgroupid}',
            'https://t.example/tracking202/redirect/pt.php?t202id=' . self::LANDING . '&t202kw={keyword}&c1={adgroupid}',
            self::REDIRECT . 't202id=' . self::LANDING . '&t202kw={keyword}&c1={adgroupid}',
            'https://t.example/tracking202/redirect/rtr.php?t202id=' . self::LANDING . '&t202kw={keyword}&c1={adgroupid}',
        ]);

        self::assertSame([], self::codes($template), 'pt.php records an advanced landing page\'s click');
        foreach (['dl.php' => $direct, 'rtr.php' => $rotator] as $script => $wrong) {
            self::assertSame(['trackerpath'], self::codes($wrong), $script . ' has no campaign for this tracker');
            self::assertSame('break', $wrong['status']);
        }

        self::assertSame([], self::codes($live), 'campaign 0 is how Get Links stores an advanced landing page tracker');
        self::assertSame('ok', $live['status']);
        self::assertSame(['trackerlanding'], self::codes($deleted));
        self::assertSame('break', $deleted['status']);
        self::assertStringContainsString('Retired page', $deleted['issues'][0]['text']);
    }

    /**
     * Every tracker kind through every place a link can send it. Each
     * tracker here is otherwise right (live campaign, page or redirector),
     * so a break is the script's alone.
     *
     * @return array<string, array{int, string, list<string>}>
     */
    public static function kindsAndScripts(): array
    {
        $t = 'https://t.example/tracking202/redirect/';
        $kinds = [
            'direct' => [self::LIVE, 'https://lp.example/own?'],
            'simple landing page' => [self::SIMPLE, 'https://lp.example/simple?'],
            'advanced landing page' => [self::LANDING, 'https://lp.example/?'],
            'redirector' => [self::ROTATOR, 'https://lp.example/own?'],
        ];
        // What each kind answers through each script: [] is ok.
        $answers = [
            'direct' => ['dl.php' => [], 'pt.php' => [], 'rtr.php' => ['trackerpath'], 'page' => []],
            'simple landing page' => ['dl.php' => [], 'pt.php' => [], 'rtr.php' => ['trackerpath'], 'page' => []],
            'advanced landing page' => [
                'dl.php' => ['trackerpath'], 'pt.php' => [], 'rtr.php' => ['trackerpath'], 'page' => [],
            ],
            'redirector' => [
                'dl.php' => ['trackerpath'], 'pt.php' => ['trackerpath'], 'rtr.php' => [], 'page' => [],
            ],
        ];
        $cases = [];
        foreach ($kinds as $kind => [$tracker, $page]) {
            $query = 't202id=' . $tracker . '&t202kw={keyword}&c1={adgroupid}';
            foreach ($answers[$kind] as $where => $codes) {
                $link = $where === 'page' ? $page . $query : $t . $where . '?' . $query;
                $cases["$kind via $where"] = [$tracker, $link, $codes];
            }
            // Scripts that never read t202id, a path after the script, and a
            // script name in the wrong case, which Linux does not serve.
            foreach (['go.php', 'off.php', 'cl.php', 'lp.php', '', 'RTR.PHP', 'DL.php'] as $other) {
                $cases["$kind via '$other'"] = [$tracker, $t . $other . '?' . $query, ['trackerpath']];
            }
            $good = $kind === 'redirector' ? 'rtr.php' : ($kind === 'advanced landing page' ? 'pt.php' : 'dl.php');
            $cases["$kind via $good/extra"] = [$tracker, $t . $good . '/extra?' . $query, []];
            // The directory in the wrong case: Linux serves no such script.
            foreach (['https://t.example/tracking202/Redirect/', 'https://t.example/TRACKING202/REDIRECT/'] as $dir) {
                $cases["$kind via $dir$good"] = [$tracker, $dir . $good . '?' . $query, ['trackerpath']];
            }
        }

        return $cases;
    }

    /**
     * @dataProvider kindsAndScripts
     * @param list<string> $codes
     */
    public function testEachTrackerKindRunsOnlyThroughTheScriptsThatRunIt(int $tracker, string $link, array $codes): void
    {
        [$result] = self::check([$link]);

        self::assertSame($codes, self::codes($result), $link);
        self::assertSame($codes === [] ? 'ok' : 'break', $result['status'], $link);
        self::assertSame($tracker, $result['tracker']['tracker_id_public'] ?? null);
    }

    public function testALinkToAScriptThatTakesNoTrackerIsNotAskedForOne(): void
    {
        $t = 'https://t.example/tracking202/redirect/';
        [$offer, $go, $bare, $direct] = self::check([
            $t . 'off.php?acip=12', $t . 'go.php?lpip=3', $t . '?c1=x', $t . 'dl.php?c1=x',
        ]);

        self::assertNotContains('notrackerid', self::codes($offer), 'off.php never reads t202id');
        self::assertNotContains('notrackerid', self::codes($go), 'go.php never reads t202id');
        self::assertContains('notrackerid', self::codes($bare));
        self::assertContains('notrackerid', self::codes($direct));
    }

    public function testASimpleLandingPageTrackersPageIsHeldToItsAccount(): void
    {
        [$deleted, $gone, $goneViaPt] = self::check([
            'https://lp.example/s-old?t202id=' . self::SIMPLE_DELETED . '&t202kw={keyword}&c1={adgroupid}',
            self::REDIRECT . 't202id=' . self::SIMPLE_GONE . '&t202kw={keyword}&c1={adgroupid}',
            'https://t.example/tracking202/redirect/pt.php?t202id=' . self::SIMPLE_GONE
                . '&t202kw={keyword}&c1={adgroupid}',
        ]);

        self::assertSame(['trackerlanding'], self::codes($deleted));
        self::assertSame('warn', $deleted['status'], 'dl.php still reaches the campaign');
        self::assertStringContainsString('Old simple page', $deleted['issues'][0]['text']);
        self::assertSame(['trackerlanding'], self::codes($gone), 'another account\'s page names nothing');
        self::assertSame('warn', $gone['status']);
        self::assertSame(['trackerlanding'], self::codes($goneViaPt));
        self::assertSame('break', $goneViaPt['status'], 'pt.php answers 404 to a tracker whose page is not the account\'s');
    }

    public function testOnePasteNamingSeveralTrackersAnswersEachLinkForItsOwn(): void
    {
        $results = self::check([
            self::REDIRECT . 't202id=' . self::THEIRS . '&t202kw={keyword}',
            self::REDIRECT . 't202id=' . self::DELETED . '&t202kw={keyword}&c1={adgroupid}',
            self::REDIRECT . 't202id=' . self::LIVE . '&t202kw={keyword}&c1={adgroupid}',
            self::REDIRECT . 't202id=99069999&t202kw={keyword}',
            self::REDIRECT . 't202id=' . self::LIVE . '&t202kw={keyword}',
        ]);

        self::assertSame(['notracker'], self::codes($results[0]));
        self::assertSame(['trackercampaign'], self::codes($results[1]));
        self::assertSame('Old offer', $results[1]['tracker']['campaign']);
        self::assertSame([], self::codes($results[2]));
        self::assertSame(self::ID, $results[2]['tracker']['tracker_id']);
        self::assertSame(['notracker'], self::codes($results[3]));
        self::assertSame(['trackervar'], self::codes($results[4]));
    }

    public function testAnotherAccountsTrackerIsNoneOfOurs(): void
    {
        [$result] = self::check([self::REDIRECT . 't202id=' . self::THEIRS . '&t202kw={keyword}']);

        self::assertSame(['notracker'], self::codes($result));
        self::assertNull($result['tracker']);
    }

    public function testAnotherAccountsSourceLendsNoNameAndNoVariables(): void
    {
        [$result] = self::check([self::REDIRECT . 't202id=' . self::ELSEWHERE . '&t202kw={keyword}']);

        self::assertSame([], self::codes($result), 'c3 is the other account\'s source\'s variable');
        self::assertNull($result['tracker']['traffic_source']);
        self::assertSame('Stray', $result['tracker']['traffic_source_account']);
    }

    public function testATrackerIdThatIsNotOneIsRefused(): void
    {
        $results = self::check([
            self::REDIRECT . 't202id=abc&t202kw={keyword}',
            self::REDIRECT . 'T202ID=' . self::LIVE . '&t202kw={keyword}',
            self::REDIRECT . 'c1=1',
            'https://lp.example/a?utm_source=google&utm_medium=cpc&utm_campaign=x',
        ]);

        self::assertSame(['trackerid'], self::codes($results[0]));
        self::assertSame(['trackercase'], self::codes($results[1]));
        self::assertSame(['notrackerid'], self::codes($results[2]));
        self::assertSame(
            [],
            self::codes($results[3]),
            'a link that names no tracker and does not go to the redirect is the ad platform\'s alone'
        );
    }

    public function testAFixedLinkIsHandedBackOnlyWhenItsTrackerIsRight(): void
    {
        $http = 'http://t.example/tracking202/redirect/dl.php?';
        [$wrong, $missingVariable] = self::check([
            $http . 't202id=' . self::THEIRS . '&t202kw={keyword}',
            $http . 't202id=' . self::LIVE . '&t202kw={keyword}',
        ]);

        self::assertSame(['notracker', 'http'], self::codes($wrong));
        self::assertNull($wrong['fixed'], 'https alone leaves a link naming no tracker of the account');
        self::assertSame(['trackervar', 'http'], self::codes($missingVariable));
        self::assertSame(
            'https://t.example/tracking202/redirect/dl.php?t202id=' . self::LIVE . '&t202kw={keyword}',
            $missingVariable['fixed']
        );
    }

    public function testAnotherHostThanTheTrackingDomainIsNoted(): void
    {
        $link = 'https://other.example/tracking202/redirect/dl.php?t202id=' . self::LIVE
            . '&t202kw={keyword}&c1={adgroupid}';

        self::assertSame(['trackerdomain'], self::codes(self::check([$link], 'https://t.example/')[0]));
        self::assertSame([], self::codes(self::check([$link], 'other.example')[0]));
        self::assertSame(
            [],
            self::codes(self::check([$link], '')[0]),
            'with no tracking domain there is nothing to compare'
        );
    }

    public function testTrackerParametersPastTheDisplayCapStillResolveWithinTheInputLimit(): void
    {
        $filler = implode('&', array_map(static fn (int $j): string => 'a' . $j . '=1', range(1, 997)));
        [$first, $last, $missing] = self::check([
            self::REDIRECT . 't202id=' . self::LIVE . '&t202kw={keyword}&c1={adgroupid}&' . $filler,
            self::REDIRECT . $filler . '&%74202id=' . self::LIVE . '&t202kw={keyword}&c1={adgroupid}',
            self::REDIRECT . $filler . '&t202id=' . self::LIVE . '&t202kw={keyword}',
        ]);

        self::assertSame(1000, $last['params_total']);
        self::assertLessThan(1000, count($last['params']), 'the list is cut');
        self::assertSame(self::codes($first), self::codes($last));
        self::assertSame(['long'], self::codes($last), 'c1 and t202kw are found past the cut');
        self::assertSame(self::LIVE, $last['tracker']['tracker_id_public']);
        self::assertSame(['trackervar', 'long'], self::codes($missing), 'and a missing one is still missing');
        foreach ([$first, $last, $missing] as $result) {
            self::assertArrayNotHasKey('_keys', $result);
            self::assertArrayNotHasKey('_utm', $result);
        }
    }

    public function testTheCheckerDoesNotResolveATrackerPastPhpInputLimit(): void
    {
        $limit = (int) ini_get('max_input_vars');
        self::assertGreaterThan(0, $limit);
        $filler = implode('&', array_map(static fn (int $j): string => 'a' . $j . '=1', range(1, $limit)));
        [$dropped] = self::check([self::REDIRECT . $filler . '&%74202id=' . self::LIVE]);

        self::assertNull($dropped['tracker']);
        self::assertContains('trackerinput', self::codes($dropped));
        self::assertSame('break', $dropped['status']);
    }

    public function testTrackerFieldsAreCheckedWithinPhpInputLimit(): void
    {
        $limit = (int) ini_get('max_input_vars');
        self::assertGreaterThan(3, $limit);
        $fields = array_map(static fn (int $j): string => 'a' . $j . '=1', range(1, $limit - 1));
        $filler = implode('&', $fields);
        $shorter = implode('&', array_slice($fields, 0, -2));
        $prefix = self::REDIRECT . 't202id=' . self::LIVE;
        $encoded = '&%74202kw={keyword}&%631={adgroupid}';
        [$retained, $dropped, $encodedAfterDisplayCap] = self::check([
            $prefix . $encoded . '&' . $filler,
            $prefix . '&' . $filler . $encoded,
            $prefix . '&' . $shorter . $encoded,
        ]);

        $codes = static fn (array $result): array => array_values(array_diff(self::codes($result), ['long']));
        self::assertSame([], $codes($retained));
        self::assertSame(['trackervar', 'nokeyword'], $codes($dropped));
        self::assertSame([], $codes($encodedAfterDisplayCap));
        self::assertSame($prefix . '&' . $filler . $encoded, $dropped['link']);
        self::assertLessThan($encodedAfterDisplayCap['params_total'], count($encodedAfterDisplayCap['params']));
        foreach ([$retained, $dropped, $encodedAfterDisplayCap] as $result) {
            self::assertSame(self::LIVE, $result['tracker']['tracker_id_public']);
        }
    }

    public function testTheTrackersIssuesAreListedWhenTheLinkHasMoreThanTheBound(): void
    {
        $bad = implode('&', array_map(static fn (int $j): string => 'a' . $j . '=%', range(1, 30)));
        [$result] = self::check([self::REDIRECT . 't202id=' . self::THEIRS . '&' . $bad]);

        self::assertCount(TrackingLinkLint::MAX_ISSUES, $result['issues']);
        self::assertSame('notracker', $result['issues'][0]['code']);
        self::assertSame('more', $result['issues'][TrackingLinkLint::MAX_ISSUES - 1]['code']);
        self::assertSame(1, array_count_values(self::codes($result))['more']);
    }

    /** @return iterable<string, array{string}> */
    public static function reviewedShapes(): iterable
    {
        yield 'one parameter repeated' => ['repeated'];
        yield 'utm values spelled many ways' => ['split'];
    }

    /**
     * POST /trackers/check-links' handler, trackers read and all, at PHP's
     * default memory limit, for 300 links that each hold many problems.
     *
     * @dataProvider reviewedShapes
     */
    public function testTheHandlerAnswersHeavyLinksInABoundedSize(string $shape): void
    {
        self::requireScratch();
        $answer = TrackingLinkLintTest::runBounded($shape, self::OWNER);

        self::assertLessThan(4 * $answer['request_bytes'] + 1_000_000, $answer['answer_bytes']);
        self::assertLessThan(15.0, $answer['seconds']);
        $codes = array_column($answer['first']['issues'], 'count', 'code');
        if ($shape === 'repeated') {
            self::assertSame(2033, $codes['dupsame']);
            self::assertArrayHasKey('notracker', $codes, 't202id=1 is none of the account\'s trackers');
        } else {
            self::assertSame(1, $codes['split']);
        }
        self::assertArrayNotHasKey('_keys', $answer['first']);
    }
}
