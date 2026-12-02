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
        self::assertSame(['http', 'trackervar'], self::codes($missingVariable));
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
}
