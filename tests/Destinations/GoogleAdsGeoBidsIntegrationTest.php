<?php

declare(strict_types=1);

namespace Tests\Destinations;

use Api\V3\Controllers\DestinationsController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\GuardRefusedException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AgentGuardGate;
use Api\V3\Support\ReportFilter;
use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\GuardStore;
use Prosper202\AgentGuard\Policy;
use Prosper202\AgentGuard\RouteTool;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\GoogleAdsDestination;
use Tests\Apps\Android\AndroidDatabase;
use Tracking202\Analyze\GeoGoogleAdsPanel;

/**
 * POST /destinations/{id}/google-ads/geo-bids against a real server: the
 * geo report is judged on the account's own clicks from the traffic source
 * named, the preview writes nothing and answers Google's own check and the
 * plan, applying takes back only that plan, and what is answered done is
 * what the campaign shows afterwards. Google is FakeGoogleAds (no network).
 *
 * @group integration
 */
final class GoogleAdsGeoBidsIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private const CREDENTIALS = ['developer_token' => 'devTOKEN_abc123XYZ', 'oauth_client_id' => '1234-abcd.apps.googleusercontent.com', 'oauth_client_secret' => 'GOCSPX-clientSecret99'];
    private const REFRESH = '1//0refreshTokenValue-xyz';
    /** The traffic source the clicks came from (AndroidDatabase's, user 1's). */
    private const SOURCE = 70;

    private FakeGoogleAds $google;
    /** @var array<string, int> */
    private array $countries = [];
    /** @var array<string, int> */
    private array $regions = [];
    /** @var list<int> */
    private array $cities = [];

    protected function setUp(): void
    {
        $this->databaseSetUp();
        self::$db->query('TRUNCATE TABLE 202_destinations');
        self::$db->query('TRUNCATE TABLE 202_google_ads_geo_receipts');
        self::fixture('DELETE FROM 202_users WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users SET user_id=1, user_name='store-owner', user_email='owner@example.com', user_active=1, user_deleted=0, user_timezone='UTC'");
        self::fixture("INSERT INTO 202_users SET user_id=2, user_name='other-owner', user_email='other@example.com', user_active=1, user_deleted=0, user_timezone='UTC'");
        self::fixture('DELETE FROM 202_users_pref WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_pref_privacy='disabled', user_account_currency='USD'");
        self::fixture("INSERT INTO 202_users_pref SET user_id=2, user_pref_privacy='disabled', user_account_currency='USD'");
        $this->google = new FakeGoogleAds();
        $this->seedGeo();
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            foreach ($this->cities as $id) {
                self::$db->query("DELETE FROM 202_locations_city WHERE city_id = $id");
            }
            foreach ($this->regions as $id) {
                self::$db->query("DELETE FROM 202_locations_region WHERE region_id = $id");
            }
            foreach ($this->countries as $id) {
                self::$db->query("DELETE FROM 202_locations_country WHERE country_id = $id");
            }
        }
    }

    /**
     * Three US states, judged at the region level two months on: California
     * sells far better than break-even, Illinois about at it, Texas
     * spends for two sales.
     */
    private function seedGeo(): void
    {
        $this->countries = ['US' => 97101, 'CA' => 97102];
        $this->regions = ['California' => 97201, 'Texas' => 97202, 'Illinois' => 97203];
        $this->tearDown();
        foreach (['US' => 'United States', 'CA' => 'Canada'] as $code => $name) {
            self::fixture('INSERT INTO 202_locations_country SET country_id = ' . $this->countries[$code] . ", country_code = '$code', country_name = '$name'");
        }
        foreach ($this->regions as $name => $regionId) {
            self::fixture("INSERT INTO 202_locations_region SET region_id = $regionId, main_country_id = " . $this->countries['US'] . ", region_name = '$name'");
        }
        $this->seedGeoRows([
            [$this->regions['California'], 600.0, 40, 2000.0],
            [$this->regions['Texas'], 1000.0, 2, 100.0],
            [$this->regions['Illinois'], 1000.0, 30, 300.0],
        ], 700000);
    }

    /** @param list<array{int, float, int, float}> $rows */
    private function seedGeoRows(array $rows, int $click, ?int $at = null): void
    {
        $at ??= time() - 60 * 86400;
        foreach ($rows as [$region, $cost, $leads, $income]) {
            foreach ([1, 2] as $user) {
                $click++;
                // The other account's rows are where user 1's are: never in user 1's answer.
                $leadsHere = $user === 1 ? $leads : 500;
                self::fixture("INSERT INTO 202_dataengine SET user_id = $user, click_id = $click, click_time = $at, ppc_account_id = " . self::SOURCE . ', keyword_id = 0, clicks = 10,'
                    . ' country_id = ' . $this->countries['US'] . ', region_id = ' . $region . ', city_id = 0,'
                    . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0, utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                    . " click_out = 1, leads = $leadsHere, click_lead = 0, click_filtered = 0, click_bot = 0, payout = 0, income = $income, cost = $cost");
                self::fixture("INSERT INTO 202_conversion_logs SET user_id = $user, click_id = $click, campaign_id = 1, click_payout = $income, click_time = $at,"
                    . " conv_time = $at, currency = 'USD', payable = 1, time_difference = '', pixel_type = 0, user_agent = '', dedupe_key = 'gb-$click'");
            }
        }
    }

    private function destination(int $user = 1, bool $connected = true): int
    {
        $store = new DestinationStore(new Connection(self::$db));
        $id = (int) $store->create($user, GoogleAdsDestination::TYPE, 'Search', ['customer_id' => FakeGoogleAds::CUSTOMER, 'conversion_action' => '987654'], self::CREDENTIALS, time())['destination_id'];
        if ($connected) {
            self::assertTrue($store->authorise($user, $id, self::REFRESH, time()));
        }

        return $id;
    }

    private function api(): DestinationsController
    {
        return new DestinationsController(self::$db, 1, null, $this->google->bids());
    }

    /** @return array<string, string> */
    private function report(): array
    {
        return ['level' => 'region', 'ppc_account_id' => (string) self::SOURCE, 'time_from' => (string) (time() - 90 * 86400), 'time_to' => (string) time()];
    }

    /** @return array<string, string> the field errors of a refused call */
    private static function refused(callable $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->getFieldErrors();
        }
        self::fail('not refused');
    }

    public function testAPreviewWritesNothingAndApplyingWritesExactlyWhatItShowed(): void
    {
        $id = $this->destination();
        $judged = array_column((new ReportsController(self::$db, 1))->geo($this->report())['data'], null, 'location');
        self::assertSame('scale', $judged['California, United States']['class']);
        self::assertContains($judged['Texas, United States']['class'], ['pull', 'exclude']);

        $preview = $this->api()->googleAdsGeoBids($id, ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()], true)['data'];

        self::assertTrue($preview['dry_run']);
        self::assertSame(['accepted' => true, 'message' => null], $preview['google_check']);
        self::assertNull($preview['plan_matches']);
        self::assertSame(['level' => 'region', 'metric' => 'cpa', 'target' => $preview['report']['target'], 'all_traffic_sources' => false], $preview['report']);
        $byLocation = array_column($preview['changes'], null, 'location');
        self::assertSame(['add_bid', '21137', 'United States'], [$byLocation['California, United States']['action'], $byLocation['California, United States']['google_location']['id'], $byLocation['California, United States']['via']]);
        self::assertEqualsWithDelta($judged['California, United States']['bid_adjustment'], $byLocation['California, United States']['to'], 1e-9, 'the bid written is the one judged');
        self::assertArrayHasKey('Texas, United States', $byLocation);
        self::assertArrayNotHasKey('Illinois, United States', $byLocation, $judged['Illinois, United States']['class'] . ' is not written');
        self::assertSame([], $this->google->writes(), 'a preview writes nothing');
        self::assertSame(['1'], array_column($this->google->criteria, 'id'));
        // The account's own manager is not asked for: the destination has none.
        self::assertArrayNotHasKey('login-customer-id', $this->google->headers[1]);

        // A plan that is not the preview's is refused before anything is written.
        try {
            $this->api()->googleAdsGeoBids($id, ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report(), 'plan' => '0123456789abcdef'], false);
            self::fail('a plan nobody previewed was applied');
        } catch (ConflictException $e) {
            self::assertSame(['previewed' => '0123456789abcdef'], $e->getDetails());
        }
        self::assertSame([], $this->google->writes());

        $applied = $this->api()->googleAdsGeoBids($id, ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report(), 'plan' => $preview['plan']], false)['data'];

        self::assertFalse($applied['dry_run']);
        self::assertSame($preview['changes'], $applied['applied']);
        self::assertCount(1, $this->google->writes());
        self::assertArrayHasKey('21137', $this->google->criteria);

        // Previewed again, nothing is left to write, and the old plan no longer matches.
        $after = $this->api()->googleAdsGeoBids($id, ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report(), 'plan' => $preview['plan']], true)['data'];
        self::assertSame([], $after['changes']);
        self::assertFalse($after['plan_matches']);
    }

    public function testTheSameEvidenceIsConsumedAcrossAliasesAndDifferentPercentages(): void
    {
        $id = $this->destination();
        $alias = $this->destination();
        $this->google->criteria['2840']['modifier'] = 1.1;
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $before = array_column($preview['changes'], null, 'location')['California, United States'];
        self::assertSame(0.1, $before['from']);
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
        $row = self::$db->query("SELECT status, start_modifier, target_modifier FROM 202_google_ads_geo_receipts WHERE geo_id = '21137'")->fetch_assoc();
        self::assertSame('applied', $row['status']);
        self::assertEqualsWithDelta(1.1, (float) $row['start_modifier'], 1e-9);
        self::assertEqualsWithDelta(1.0 + $before['to'], (float) $row['target_modifier'], 1e-9);
        self::assertEqualsWithDelta(1.0 + $before['to'], $this->google->criteria['21137']['modifier'], 1e-9);

        $body['report']['max_increase'] = '15';
        $body['report']['time_to'] = (string) (time() + 60);
        $again = $this->api()->googleAdsGeoBids($alias, $body, true)['data'];
        self::assertNotSame($preview['plan'], $again['plan']);
        self::assertSame([], $again['changes']);
        self::assertSame('already_applied', array_column($again['left_alone'], 'why', 'location')['California, United States']);
        $this->api()->googleAdsGeoBids($alias, $body + ['plan' => $again['plan']], false);
        self::assertCount(1, $this->google->writes());

        self::fixture("UPDATE 202_dataengine SET clicks = clicks + 1 WHERE user_id = 1 AND region_id = " . $this->regions['California']);
        $fresh = $this->api()->googleAdsGeoBids($alias, $body, true)['data'];
        self::assertSame(['California, United States'], array_column($fresh['changes'], 'location'));
        $this->api()->googleAdsGeoBids($alias, $body + ['plan' => $fresh['plan']], false);
        self::assertCount(2, $this->google->writes());
    }

    public function testAnUnrelatedObservationCannotReapplyEquivalentLocationRows(): void
    {
        $this->regions['California alias'] = 97204;
        $aliasRegion = $this->regions['California alias'];
        self::fixture("INSERT INTO 202_locations_region SET region_id = $aliasRegion, main_country_id = "
            . $this->countries['US'] . ", region_name = 'California'");
        $this->seedGeoRows([[$aliasRegion, 900.0, 65, 3500.0]], 700100);
        // Illinois observations can affect the report, but this campaign excludes Illinois.
        $this->google->criteria['21147'] = ['id' => '9', 'negative' => true, 'modifier' => null];

        $id = $this->destination();
        $alias = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(1, count(array_filter($preview['changes'], static fn (array $row): bool => $row['google_location']['id'] === '21137')));
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
        $claims = self::$db->query("SELECT COUNT(*) FROM 202_google_ads_geo_receipts WHERE geo_id = '21137' AND status = 'applied'")->fetch_row()[0];
        self::assertSame(2, (int) $claims);

        self::fixture('UPDATE 202_dataengine SET clicks = clicks + 1 WHERE user_id = 1 AND region_id = ' . $this->regions['Illinois']);
        $again = $this->api()->googleAdsGeoBids($alias, $body, true)['data'];
        self::assertNotSame($preview['plan'], $again['plan']);
        self::assertSame([], $again['changes']);
        $this->api()->googleAdsGeoBids($alias, $body + ['plan' => $again['plan']], false);
        self::assertCount(1, $this->google->writes());

        self::fixture("UPDATE 202_dataengine SET clicks = clicks + 1 WHERE user_id = 1 AND region_id = $aliasRegion");
        $fresh = $this->api()->googleAdsGeoBids($alias, $body, true)['data'];
        self::assertSame(['21137'], array_column(array_column($fresh['changes'], 'google_location'), 'id'));
        $this->api()->googleAdsGeoBids($alias, $body + ['plan' => $fresh['plan']], false);
        self::assertCount(2, $this->google->writes());
    }

    private function seedOlderObservations(): void
    {
        $this->seedGeoRows([
            [$this->regions['California'], 600.0, 40, 2000.0],
            [$this->regions['Texas'], 1000.0, 2, 100.0],
            [$this->regions['Illinois'], 1000.0, 30, 300.0],
        ], 700100, time() - 70 * 86400);
    }

    public function testAWindowSubsetCannotReapplyConsumedObservations(): void
    {
        $this->seedOlderObservations();
        $id = $this->destination();
        $alias = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['target' => '36'] + $this->report()];
        $first = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertContains('California, United States', array_column($first['changes'], 'location'));
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $first['plan']], false);

        $body['report']['time_from'] = (string) (time() - 65 * 86400);
        $narrow = $this->api()->googleAdsGeoBids($alias, $body, true)['data'];
        self::assertSame([], $narrow['changes']);
        self::assertSame('already_applied', array_column($narrow['left_alone'], 'why', 'location')['California, United States']);
        $this->api()->googleAdsGeoBids($alias, $body + ['plan' => $narrow['plan']], false);
        self::assertCount(1, $this->google->writes());
    }

    public function testDisjointClicksWithEqualTotalsAreFreshEvidence(): void
    {
        $this->seedOlderObservations();
        $id = $this->destination();
        $report = ['target' => '36'] + $this->report();
        $older = $report;
        $older['time_to'] = (string) (time() - 65 * 86400);
        $recent = $report;
        $recent['time_from'] = $older['time_to'];
        $campaign = ['campaign_id' => FakeGoogleAds::CAMPAIGN];
        foreach ([$older, $recent] as $period) {
            $body = $campaign + ['report' => $period];
            $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
            self::assertContains('California, United States', array_column($preview['changes'], 'location'));
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
        }
        self::assertCount(2, $this->google->writes());
    }

    /** Place the three existing synthetic rows for report-level overlap tests. */
    private function seedCities(array $locations): void
    {
        foreach ($locations as [$name, $fixtureRegion, $region, $city]) {
            $this->cities[] = $city;
            self::fixture("INSERT INTO 202_locations_city SET city_id = $city, main_country_id = "
                . $this->countries['US'] . ", city_name = '$name'");
            self::fixture("UPDATE 202_dataengine SET city_id = $city, region_id = " . $this->regions[$region]
                . ' WHERE city_id = 0 AND region_id = ' . $this->regions[$fixtureRegion]);
        }
    }

    private function seedOaklandReport(): void
    {
        $this->seedCities([
            ['Oakland', 'California', 'California', 97301],
            ['Austin', 'Texas', 'Texas', 97302],
            ['Chicago', 'Illinois', 'Illinois', 97303],
        ]);
        $this->google->places['1022762'] = ['name' => 'Oakland', 'canonical' => 'Oakland,California,United States',
            'country' => 'US', 'type' => 'City', 'status' => 'ENABLED'];
    }

    public function testCityCannotReapplyTheSameObservationsAlreadyUsedForItsRegion(): void
    {
        $this->seedOaklandReport();
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['target' => '36'] + $this->report()];
        $region = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertContains('California, United States', array_column($region['changes'], 'location'));
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $region['plan']], false);

        $body['report']['level'] = 'city';
        $city = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertNotContains('Oakland, California, United States', array_column($city['changes'], 'location'));
        self::assertSame('already_applied', array_column($city['left_alone'], 'why', 'location')['Oakland, California, United States']);
        self::assertCount(1, $this->google->writes());
    }

    public function testKnownCityRegionCannotDisappearDuringApprovalOrBypassExclusion(): void
    {
        $this->seedOaklandReport();
        $this->google->criteria['2840']['modifier'] = 1.1;
        $this->google->criteria['21137'] = ['id' => '55', 'negative' => false, 'modifier' => 1.5];
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['level' => 'city', 'target' => '36'] + $this->report()];
        $city = 'Oakland, California, United States';
        $first = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame('California,United States', array_column($first['changes'], 'via', 'location')[$city]);
        $this->google->criteria['21137']['modifier'] = 1.8;
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $first['plan']], false);
            self::fail('a changed city ancestor was accepted');
        } catch (ConflictException $e) {
            self::assertArrayNotHasKey('plan', $e->getDetails());
        }

        $this->google->places['1022762']['canonical'] = 'Oakland,United States';
        $short = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertNotContains($city, array_column($short['changes'], 'location'));
        $this->google->criteria['21137'] = ['id' => '55', 'negative' => true, 'modifier' => null];
        $excluded = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertNotContains($city, array_column($excluded['changes'], 'location'));
        $this->google->places['1022762']['canonical'] = 'Oakland,California,United States';
        $verified = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame('excluded', array_column($verified['left_alone'], 'why', 'location')[$city]);
        self::assertSame([], $this->google->writes());
    }

    public function testIncompleteCampaignHierarchyCannotValidateOrApply(): void
    {
        $this->seedOaklandReport();
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['level' => 'city', 'target' => '36'] + $this->report()];
        $city = 'Oakland, California, United States';
        $clean = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(0.5, array_column($clean['changes'], 'to', 'location')[$city]);

        $this->google->criteria['21137'] = ['id' => '55', 'negative' => false, 'modifier' => 2.0];
        $ancestor = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(2.0, array_column($ancestor['changes'], 'to', 'location')[$city]);
        self::assertNotSame($clean['plan'], $ancestor['plan']);
        $this->google->criteria['21137'] = ['id' => '55', 'negative' => true, 'modifier' => null];
        $excluded = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame('excluded', array_column($excluded['left_alone'], 'why', 'location')[$city]);

        $mutates = $this->google->mutates;
        foreach ([
            [false, 'California', 'California'],
            [true, 'California', ''],
            [false, 'Texas', 'California,United States'],
            [true, 'California', 'California,Canada'],
        ] as [$negative, $name, $canonical]) {
            $this->google->criteria['21137'] = ['id' => '55', 'negative' => $negative, 'modifier' => $negative ? null : 2.0];
            $this->google->places['21137']['name'] = $name;
            $this->google->places['21137']['canonical'] = $canonical;
            foreach ([true, false] as $dryRun) {
                try {
                    $this->api()->googleAdsGeoBids($id, $body + ['plan' => $clean['plan']], $dryRun);
                    self::fail('unreadable ancestry passed the planner');
                } catch (UpstreamUnavailableException $e) {
                    self::assertSame('unreadable_answer', $e->getDetails()['reason']);
                }
            }
        }
        self::assertSame($mutates, $this->google->mutates);
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
    }

    public function testChildScopeMustBeCompleteAndAnIndependentCoverageChangeExpiresApproval(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $clean = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertContains('Texas, United States', array_column($clean['changes'], 'location'));

        $this->google->criteria['1026339'] = ['id' => '55', 'negative' => false, 'modifier' => null];
        $protected = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame('targeted', array_column($protected['left_alone'], 'why', 'location')['Texas, United States']);
        $mutates = $this->google->mutates;
        foreach (['Austin,Texas', 'Austin,Missing Region,United States'] as $canonical) {
            $this->google->places['1026339']['canonical'] = $canonical;
            foreach ([true, false] as $dryRun) {
                try {
                    $this->api()->googleAdsGeoBids($id, $body + ['plan' => $clean['plan']], $dryRun);
                    self::fail('unverified child geography passed the planner');
                } catch (UpstreamUnavailableException $e) {
                    self::assertSame('unreadable_answer', $e->getDetails()['reason']);
                }
            }
        }
        self::assertSame($mutates, $this->google->mutates);

        unset($this->google->criteria['1026339']);
        $this->google->criteria['20121'] = ['id' => '56', 'negative' => true, 'modifier' => null];
        $covered = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame($clean['changes'], $covered['changes']);
        self::assertNotSame($clean['plan'], $covered['plan']);
        $this->google->criteria = array_reverse($this->google->criteria, true);
        $this->google->places['20121']['canonical'] = ' Ontario, Canada ';
        $reordered = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $covered['plan']], true)['data'];
        self::assertTrue($reordered['plan_matches']);
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $clean['plan']], false);
            self::fail('an approval with a changed campaign scope was accepted');
        } catch (ConflictException $e) {
            self::assertSame(['previewed' => $clean['plan']], $e->getDetails());
        }
        self::assertSame([], $this->google->writes());
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
    }

    public function testPostalCoverageRemainsUncertainWhenCountyPathsArePresent(): void
    {
        $this->seedOaklandReport();
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['level' => 'city', 'target' => '36'] + $this->report()];
        $oakland = 'Oakland, California, United States';
        $austin = 'Austin, Texas, United States';
        $this->google->criteria['2840']['modifier'] = 1.1;
        $open = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame('add_bid', array_column($open['changes'], 'action', 'location')[$oakland]);
        self::assertSame('exclude', array_column($open['changes'], 'action', 'location')[$austin]);
        $this->google->mutates = [];
        $this->google->places['900001'] = ['name' => '94607', 'canonical' => '94607,California,United States',
            'country' => 'US', 'type' => 'Postal Code', 'status' => 'ENABLED'];
        $this->google->places['900002'] = ['name' => '78701', 'canonical' => '78701,Texas,United States',
            'country' => 'US', 'type' => 'Postal Code', 'status' => 'ENABLED'];
        $this->google->places['900003'] = ['name' => 'Alameda County', 'canonical' => 'Alameda County,California,United States',
            'country' => 'US', 'type' => 'County', 'status' => 'ENABLED'];
        $this->google->places['900004'] = ['name' => 'Travis County', 'canonical' => 'Travis County,Texas,United States',
            'country' => 'US', 'type' => 'County', 'status' => 'ENABLED'];
        $this->google->criteria['900001'] = ['id' => '51', 'negative' => false, 'modifier' => 1.8];
        $this->google->criteria['900002'] = ['id' => '52', 'negative' => false, 'modifier' => 1.3];
        foreach ([false, true] as $county) {
            if ($county) {
                $this->google->places['900001']['canonical'] = '94607,Alameda County,California,United States';
                $this->google->places['900002']['canonical'] = '78701,Travis County,Texas,United States';
            }
            $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
            self::assertSame([], $preview['changes']);
            $why = array_column($preview['left_alone'], 'why', 'location');
            self::assertSame('ambiguous_basis', $why[$oakland]);
            self::assertSame('targeted', $why[$austin]);
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
        }
        self::assertSame([], $this->google->mutates, 'neither validation nor apply received uncertain locations');
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);

        // A county witness does not replace a missing witness for its state.
        $this->google->places = array_diff_key($this->google->places, [21137 => true]);
        try {
            $this->api()->googleAdsGeoBids($id, $body, true);
            self::fail('the county path was accepted without its state');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unreadable_answer', $e->getDetails()['reason']);
        }
        self::assertSame([], $this->google->mutates);
    }

    public function testProposedLocationsMustHaveVerifiedAncestryBeforeValidationOrApply(): void
    {
        $this->seedOaklandReport();
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['level' => 'city', 'target' => '36'] + $this->report()];
        $initial = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(['add_bid', 'exclude'], array_column($initial['changes'], 'action'));
        $this->google->mutates = [];
        $catalog = $this->google->places;
        $this->google->places = array_diff_key($catalog, [21137 => true, 21176 => true]);

        $incomplete = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $initial['plan']], true)['data'];
        self::assertSame([], $incomplete['changes']);
        self::assertFalse($incomplete['plan_matches']);
        $why = array_column($incomplete['left_alone'], 'reason', 'location');
        self::assertStringContainsString('did not establish this location', $why['Oakland, California, United States']);
        self::assertStringContainsString('did not establish this location', $why['Austin, Texas, United States']);
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $initial['plan']], false);
            self::fail('a stale approval was applied after ancestry disappeared');
        } catch (ConflictException $e) {
            self::assertSame(['previewed' => $initial['plan']], $e->getDetails());
        }
        self::assertSame([], $this->google->mutates);
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);

        $this->google->places = $catalog;
        $fresh = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $applied = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $fresh['plan']], false)['data'];
        self::assertSame($initial['changes'], $applied['applied']);
        self::assertCount(1, $this->google->writes());
    }

    public function testDoesNotWriteASeparateExclusionUnderAnExcludedState(): void
    {
        $this->seedOaklandReport();
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['level' => 'city', 'target' => '36'] + $this->report()];
        $this->google->criteria['21176'] = ['id' => '52', 'negative' => true, 'modifier' => null];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $why = array_column($preview['left_alone'], 'reason', 'location');
        self::assertStringContainsString('A separate exclusion would persist', $why['Austin, Texas, United States'] ?? '');
        $applied = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false)['data'];
        self::assertSame(['1022762'], array_column(array_column($applied['applied'], 'google_location'), 'id'));
        $receipts = self::$db->query('SELECT DISTINCT geo_id FROM 202_google_ads_geo_receipts')->fetch_all(MYSQLI_ASSOC);
        self::assertSame(['1022762'], array_column($receipts, 'geo_id'));
        foreach ($this->google->mutates as $mutation) {
            self::assertStringNotContainsString('geoTargetConstants/1026339', json_encode($mutation, JSON_THROW_ON_ERROR));
        }
    }

    public function testAnApprovalCannotMoveToAnAliasButReceiptsRemainShared(): void
    {
        $id = $this->destination();
        $alias = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $store = new DestinationStore(new Connection(self::$db));
        $store->update(1, $id, ['enabled' => false], time());
        $other = $this->api()->googleAdsGeoBids($alias, $body + ['plan' => $preview['plan']], true)['data'];
        self::assertSame($preview['changes'], $other['changes']);
        self::assertFalse($other['plan_matches']);
        try {
            $this->api()->googleAdsGeoBids($alias, $body + ['plan' => $preview['plan']], false);
            self::fail("the disabled destination's approval was accepted through an alias");
        } catch (ConflictException $e) {
            self::assertSame(['previewed' => $preview['plan']], $e->getDetails());
        }
        self::assertSame([], $this->google->writes());
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);

        $this->api()->googleAdsGeoBids($alias, $body + ['plan' => $other['plan']], false);
        $store->update(1, $id, ['enabled' => true], time());
        $shared = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame([], $shared['changes']);
        self::assertContains('already_applied', array_column($shared['left_alone'], 'why'));
        self::assertCount(1, $this->google->writes());
    }

    public function testTheReportRegionMustBeAUniqueSupportedAdministrativeAncestor(): void
    {
        $this->seedOaklandReport();
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['level' => 'city', 'target' => '36'] + $this->report()];
        $good = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(['add_bid', 'exclude'], array_column($good['changes'], 'action'));
        $this->google->mutates = [];
        $original = $this->google->places;
        $this->google->places['21137']['type'] = 'Neighborhood';
        $this->google->places['21176']['type'] = 'City';

        $bad = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $good['plan']], true)['data'];
        self::assertFalse($bad['plan_matches']);
        self::assertSame([], $bad['changes']);
        $why = array_column($bad['left_alone'], 'why', 'location');
        self::assertSame('ambiguous_basis', $why['Oakland, California, United States']);
        self::assertSame('ambiguous_basis', $why['Austin, Texas, United States']);
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $good['plan']], false);
            self::fail('an incompatible administrative ancestor kept the approval');
        } catch (ConflictException $e) {
            self::assertSame(['previewed' => $good['plan']], $e->getDetails());
        }
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $bad['plan']], false);
        self::assertSame([], $this->google->mutates);
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);

        $this->google->places = $original;
        $this->google->places['81137'] = $original['21137'];
        $duplicate = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(['1026339'], array_column(array_column($duplicate['changes'], 'google_location'), 'id'));
        self::assertSame('ambiguous_basis', array_column($duplicate['left_alone'], 'why', 'location')['Oakland, California, United States']);
    }

    public function testDeeperNamesakesCanBlockABidAndAnExclusion(): void
    {
        $this->seedOaklandReport();
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['level' => 'city', 'target' => '36'] + $this->report()];
        $unique = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(['add_bid', 'exclude'], array_column($unique['changes'], 'action'));
        $this->google->places['82001'] = ['name' => 'West County', 'canonical' => 'West County,Illinois,United States',
            'country' => 'US', 'type' => 'County', 'status' => 'ENABLED'];
        $this->google->places['82002'] = ['name' => 'Oakland', 'canonical' => 'Oakland,West County,Illinois,United States',
            'country' => 'US', 'type' => 'City', 'status' => 'ENABLED'];
        $outside = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $unique['plan']], true)['data'];
        self::assertTrue($outside['plan_matches'], 'a verified namesake in a different state can be ruled out');

        $this->google->places['21147']['type'] = 'Territory';
        $mixed = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame('ambiguous', array_column($mixed['left_alone'], 'why', 'location')['Oakland, California, United States']);
        $this->google->places['21147']['type'] = 'State';

        $this->google->mutates = [];
        $this->google->places['82001']['canonical'] = 'West County,California,United States';
        $this->google->places['82002']['canonical'] = 'Oakland,West County,California,United States';
        $this->google->places['82003'] = ['name' => 'Travis County', 'canonical' => 'Travis County,Texas,United States',
            'country' => 'US', 'type' => 'County', 'status' => 'ENABLED'];
        $this->google->places['82004'] = ['name' => 'Austin', 'canonical' => 'Austin,Travis County,Texas,United States',
            'country' => 'US', 'type' => 'City', 'status' => 'ENABLED'];
        foreach ([true, false] as $parentExists) {
            if (!$parentExists) {
                $this->google->places = array_diff_key($this->google->places, [82001 => true, 82003 => true]);
            }
            $ambiguous = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $unique['plan']], true)['data'];
            self::assertSame([], $ambiguous['changes']);
            self::assertFalse($ambiguous['plan_matches']);
            $why = array_column($ambiguous['left_alone'], 'why', 'location');
            self::assertSame('ambiguous', $why['Oakland, California, United States']);
            self::assertSame('ambiguous', $why['Austin, Texas, United States']);
        }
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $unique['plan']], false);
            self::fail('the older approval silently selected one of two plausible identities');
        } catch (ConflictException $e) {
            self::assertSame(['previewed' => $unique['plan']], $e->getDetails());
        }
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $ambiguous['plan']], false);
        self::assertSame([], $this->google->mutates);
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function ancestryReadBackModes(): iterable
    {
        yield 'immediate read' => [200, false];
        yield 'first read unavailable' => [200, true];
        yield 'provider refusal contradicts visible settings' => [429, false];
    }

    /** @dataProvider ancestryReadBackModes */
    public function testChangedAncestorIdentityCannotConfirmAWrite(int $responseStatus, bool $readBackFails): void
    {
        $this->seedOaklandReport();
        $id = $this->destination();
        $alias = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['level' => 'city', 'target' => '36'] + $this->report()];
        $approved = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(['add_bid', 'exclude'], array_column($approved['changes'], 'action'));
        $catalog = $this->google->places;
        $this->google->mutateAnswer = ['status' => $responseStatus, 'apply' => true, 'body' => $responseStatus === 200
            ? '{}' : '{"error":{"code":429,"message":"Provider declined the request","status":"RESOURCE_EXHAUSTED"}}'];
        $this->google->readBackFails = $readBackFails;
        $this->google->afterMutate = function () use ($catalog): void {
            $this->google->places = array_diff_key($this->google->places, [21137 => true, 21176 => true]);
            $this->google->places['81137'] = $catalog['21137'];
            $this->google->places['81176'] = $catalog['21176'];
        };
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $approved['plan']], false);
            self::fail('an unresolved ancestor change appeared confirmed');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unconfirmed', $e->getDetails()['reason']);
        }
        self::assertArrayHasKey('1022762', $this->google->criteria);
        self::assertArrayHasKey('1026339', $this->google->criteria);
        $this->google->readBackFails = false;
        $held = $this->api()->googleAdsGeoBids($alias, $body, true)['data'];
        self::assertTrue($held['verification_pending']);
        self::assertSame([], $held['changes']);
        self::assertSame(['pending'], array_column(self::$db->query('SELECT DISTINCT status FROM 202_google_ads_geo_receipts')->fetch_all(MYSQLI_ASSOC), 'status'));

        // Drop the replacement ID but keep its type changed on the same ID.
        $this->google->places = $catalog;
        $this->google->places['21176']['type'] = 'Province';
        $partial = $this->api()->googleAdsGeoBids($alias, $body, true)['data'];
        self::assertTrue($partial['verification_pending']);
        self::assertSame([], $partial['changes']);
        $receipts = self::$db->query('SELECT DISTINCT geo_id, status FROM 202_google_ads_geo_receipts ORDER BY geo_id')->fetch_all(MYSQLI_ASSOC);
        self::assertSame([1022762 => 'applied', 1026339 => 'pending'], array_column($receipts, 'status', 'geo_id'));

        $this->google->places = $catalog;
        $resolved = $this->api()->googleAdsGeoBids($alias, $body, true)['data'];
        self::assertFalse($resolved['verification_pending']);
        self::assertSame([], $resolved['changes']);
        self::assertSame(['applied'], array_column(self::$db->query('SELECT DISTINCT status FROM 202_google_ads_geo_receipts')->fetch_all(MYSQLI_ASSOC), 'status'));
        self::assertCount(1, $this->google->writes());
    }

    public function testAnotherSessionCannotClaimTheCampaignWhileWriting(): void
    {
        $id = $this->destination();
        $alias = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $aliasPreview = $this->api()->googleAdsGeoBids($alias, $body, true)['data'];
        $other = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $conflicted = false;
        $this->google->afterMutate = function () use ($other, $alias, $body, $aliasPreview, &$conflicted): void {
            $pending = $other->query("SELECT COUNT(*) FROM 202_google_ads_geo_receipts WHERE status = 'pending'")->fetch_row()[0];
            self::assertNotSame(0, (int) $pending, 'the claim was committed before Google was called');
            $api = new DestinationsController($other, 1, null, $this->google->bids());
            try {
                $api->googleAdsGeoBids($alias, $body + ['plan' => $aliasPreview['plan']], false);
            } catch (ConflictException $e) {
                self::assertStringContainsString('already running', $e->getMessage());
                $conflicted = true;
            }
        };

        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::assertTrue($conflicted);
            self::assertCount(1, $this->google->writes());
        } finally {
            $other->close();
        }
    }

    public function testATimedOutAcceptedWriteIsRecoveredByReadBackWithoutResending(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $this->google->mutateAnswer = ['status' => 0, 'error' => 'Operation timed out', 'apply' => true];
        $this->google->readBackFails = true;
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('a timed-out write without a read-back appeared confirmed');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unconfirmed', $e->getDetails()['reason']);
        }
        self::assertCount(1, $this->google->writes());
        self::assertSame('pending', self::$db->query("SELECT DISTINCT status FROM 202_google_ads_geo_receipts")->fetch_row()[0]);

        $this->google->readBackFails = false;
        $recovered = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame([], $recovered['changes']);
        self::assertContains('already_applied', array_column($recovered['left_alone'], 'why'));
        self::assertSame('applied', self::$db->query("SELECT DISTINCT status FROM 202_google_ads_geo_receipts")->fetch_row()[0]);
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $recovered['plan']], false);
        self::assertCount(1, $this->google->writes());
    }

    public function testAConfirmedRefusalLeavesTheSameApprovalRetryable(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $this->google->mutateAnswer = [
            'status' => 400,
            'body' => '{"error":{"code":400,"message":"Invalid location criterion","status":"INVALID_ARGUMENT"}}',
            'apply' => false,
        ];
        self::assertArrayHasKey('google_ads', self::refused(fn () => $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false)));
        self::assertSame('retryable', self::$db->query('SELECT DISTINCT status FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
        self::assertSame(['2840'], array_map('strval', array_keys($this->google->criteria)));

        $this->google->mutateAnswer = null;
        $result = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false)['data'];
        self::assertSame($preview['changes'], $result['applied']);
        self::assertCount(2, $this->google->writes());
        self::assertSame('applied', self::$db->query('SELECT DISTINCT status FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
    }

    public function testAnUnconfirmedAttemptWithOldBidsStillVisibleBlocksFurtherWrites(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $this->google->mutateAnswer = ['status' => 0, 'error' => 'Operation timed out', 'apply' => false];
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('a timed-out write appeared confirmed');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unconfirmed', $e->getDetails()['reason']);
        }
        self::fixture("UPDATE 202_dataengine SET clicks = clicks + 1 WHERE user_id = 1 AND region_id = " . $this->regions['California']);
        $held = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame([], $held['changes']);
        self::assertContains('pending_verification', array_column($held['left_alone'], 'why'));
        self::assertTrue($held['verification_pending']);
        $alias = $this->destination();
        try {
            $this->api()->googleAdsGeoBids($alias, $body + ['plan' => $preview['plan']], false);
            self::fail('an older alias approval hid the pending-verification hold');
        } catch (ConflictException $e) {
            self::assertSame('pending_verification', $e->getDetails()['reason']);
        }
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $held['plan']], false);
            self::fail('a pending campaign appeared eligible for apply');
        } catch (ConflictException $e) {
            self::assertSame('pending_verification', $e->getDetails()['reason']);
        }
        self::assertCount(1, $this->google->writes());
        self::assertSame('pending', self::$db->query("SELECT DISTINCT status FROM 202_google_ads_geo_receipts")->fetch_row()[0]);
    }

    public function testCoveredKeysNeedAPersonEvenWithAnAllowRuleAndMatchingPreview(): void
    {
        $this->google->criteria['21137'] = ['id' => '2', 'negative' => false, 'modifier' => 1.0];
        $id = $this->destination();
        $path = '/destinations/' . $id . '/google-ads/geo-bids';
        $request = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $policy = Policy::starting('USD');
        $policy['mode'] = 'enforce';
        $policy['tools'][RouteTool::GOOGLE_ADS_GEO_BIDS] = ['kind' => 'other', 'action' => 'allow'];
        (new GuardStore(new Connection(self::$db)))->save(1, true, 'api_keys', $policy, 'test owner', time());

        $preview = $this->api()->googleAdsGeoBids($id, $request, true)['data'];
        $byLocation = array_column($preview['changes'], null, 'location');
        self::assertGreaterThan(1, count($byLocation));
        self::assertGreaterThan(0.15, $byLocation['California, United States']['to']);
        $request['plan'] = $preview['plan'];
        self::assertSame([], $this->google->writes());

        $guarded = AgentGuardGate::forRequest(self::$db, 'test-fixture-key', 1, false);
        try {
            $guarded->check(1, 'POST', $path, 'destinations', AgentGuardGate::DIRECT, false, $request);
            self::fail('a covered key was allowed to apply location bids');
        } catch (GuardRefusedException $e) {
            self::assertSame('ask', $e->getDetails()['decision']);
            self::assertSame(RouteTool::GOOGLE_ADS_GEO_BIDS, $e->getDetails()['tool']);
            self::assertSame('geo_bids_require_approval', $e->getDetails()['reasons'][0]['code']);
        }
        self::assertSame([], $this->google->writes());

        $person = AgentGuardGate::forRequest(self::$db, '', 1, true);
        self::assertNull($person->check(1, 'POST', $path, 'destinations', AgentGuardGate::DIRECT, false, $request));
        $applied = $this->api()->googleAdsGeoBids($id, $request, false)['data'];
        self::assertSame($preview['changes'], $applied['applied']);
        self::assertCount(1, $this->google->writes());
    }

    public function testNoSourceAndConflictingTrafficSourceFiltersAreRefused(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN];
        $report = $this->report();
        unset($report['ppc_account_id']);

        foreach ([['ppc_account_id' => '0'], ['ppc_network_id' => 0], ['ppc_network_id' => 'none'],
            ['ppc_network_id' => ReportFilter::NO_TRAFFIC_SOURCE], ['ppc_network_id' => 'none,3']] as $filter) {
            $scoped = $body + ['report' => $filter + $report];
            self::assertArrayHasKey('report', self::refused(fn () => $this->api()->googleAdsGeoBids($id, $scoped, true)));
            self::assertArrayHasKey('report', self::refused(
                fn () => $this->api()->googleAdsGeoBids($id, $scoped + ['plan' => str_repeat('0', 16)], false)
            ));
        }

        $scoped = $body + ['report' => $this->report(), 'all_traffic_sources' => true];
        self::assertArrayHasKey('all_traffic_sources', self::refused(fn () => $this->api()->googleAdsGeoBids($id, $scoped, true)));
        self::assertArrayHasKey('all_traffic_sources', self::refused(
            fn () => $this->api()->googleAdsGeoBids($id, $scoped + ['plan' => str_repeat('0', 16)], false)
        ));
        self::assertSame([], $this->google->queries);
        self::assertSame([], $this->google->mutates);

        $all = $this->api()->googleAdsGeoBids($id, $body + [
            'report' => ['ppc_account_id' => '0'] + $report,
            'all_traffic_sources' => true,
        ], true)['data'];
        self::assertTrue($all['report']['all_traffic_sources']);
        self::assertContains('California, United States', array_column($all['changes'], 'location'));
        self::assertSame([], $this->google->writes());
    }

    public function testFiguresPoolingSeveralTrafficSourceAccountsAreWrittenOnlyWhenEverySourceWasChosen(): void
    {
        $id = $this->destination();
        self::fixture("REPLACE INTO 202_ppc_accounts SET ppc_account_id=71, user_id=1, ppc_network_id=1, ppc_account_name='second', ppc_account_time=1");
        try {
            self::fixture('INSERT INTO 202_dataengine SET user_id = 1, click_id = 709001, click_time = ' . (time() - 60 * 86400) . ', ppc_account_id = 71, keyword_id = 0, clicks = 10,'
                . ' country_id = ' . $this->countries['US'] . ', region_id = ' . $this->regions['Texas'] . ', city_id = 0,'
                . ' landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0, utm_source_id = 0, rotator_id = 0, rule_id = 0,'
                . ' click_out = 1, leads = 0, click_lead = 0, click_filtered = 0, click_bot = 0, payout = 0, income = 0, cost = 50');
            $report = $this->report();
            unset($report['ppc_account_id']);
            $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['ppc_account_id' => self::SOURCE . ',71'] + $report];
            $errors = self::refused(fn () => $this->api()->googleAdsGeoBids($id, $body, true));
            self::assertStringContainsString('pool the cost of 2 traffic source accounts', $errors['report'] ?? '');
            self::assertSame([], $this->google->writes());

            // Account 70 alone is not pooled; every source, chosen on purpose, is written with a warning.
            $one = $this->api()->googleAdsGeoBids($id, ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()], true)['data'];
            self::assertSame([], array_values(array_filter($one['warnings'], static fn (string $w): bool => str_contains($w, 'pool'))));
            $all = $this->api()->googleAdsGeoBids($id, ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $report, 'all_traffic_sources' => true], true)['data'];
            self::assertCount(1, array_filter($all['warnings'], static fn (string $w): bool => str_contains($w, 'pool every traffic source account')));
            self::assertSame([], $this->google->writes());
        } finally {
            self::$db->query('DELETE FROM 202_ppc_accounts WHERE ppc_account_id = 71');
        }
    }

    public function testApprovalBindsEffectiveSourcesEvenWhenThePlacedChangesAreIdentical(): void
    {
        $id = $this->destination();
        self::fixture('UPDATE 202_dataengine SET ppc_network_id = 1 WHERE user_id = 1 AND ppc_account_id = 70');
        $scoped = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $scoped['report']['ppc_network_id'] = '1,2';
        $first = $this->api()->googleAdsGeoBids($id, $scoped, true)['data'];
        self::assertNotEmpty($first['changes']);

        $equivalent = $scoped;
        $equivalent['report']['ppc_network_id'] = '2,1,2';
        $equivalent['report']['ppc_account_id'] = self::SOURCE;
        $same = $this->api()->googleAdsGeoBids($id, $equivalent + ['plan' => $first['plan']], true)['data'];
        self::assertTrue($same['plan_matches']);

        $all = $scoped + ['all_traffic_sources' => true];
        unset($all['report']['ppc_account_id'], $all['report']['ppc_network_id']);
        $allBefore = $this->api()->googleAdsGeoBids($id, $all, true)['data'];
        self::assertSame($first['changes'], $allBefore['changes']);
        self::assertSame($first['warnings'], $allBefore['warnings']);
        $otherFilter = $scoped;
        $otherFilter['report']['ppc_network_id'] = '1';
        foreach ([$all, $otherFilter] as $changedScope) {
            $changed = $this->api()->googleAdsGeoBids($id, $changedScope + ['plan' => $first['plan']], true)['data'];
            self::assertSame($first['changes'], $changed['changes']);
            self::assertFalse($changed['plan_matches']);
        }

        self::fixture("REPLACE INTO 202_ppc_accounts SET ppc_account_id=71, user_id=1, ppc_network_id=1, ppc_account_name='second', ppc_account_time=1");
        try {
            self::fixture('INSERT INTO 202_dataengine SET user_id = 1, click_id = 709001, click_time = ' . (time() - 60 * 86400) . ', ppc_account_id = 71, keyword_id = 0, clicks = 10,'
                . ' country_id = 0, region_id = 0, city_id = 0, landing_page_id = 0, ip_id = 0, click_referer_site_url_id = 0, device_id = 0, c1_id = 0, utm_source_id = 0,'
                . ' rotator_id = 0, rule_id = 0, click_out = 1, leads = 0, click_lead = 0, click_filtered = 0, click_bot = 0, payout = 0, income = 0, cost = 50');
            $pooled = $this->api()->googleAdsGeoBids($id, $all, true)['data'];
            self::assertSame($allBefore['changes'], $pooled['changes']);
            self::assertNotSame($allBefore['plan'], $pooled['plan']);
            self::assertCount(1, array_filter($pooled['warnings'], static fn (string $warning): bool => str_contains($warning, 'pool every traffic source account')));
            foreach ([[$all, $first['plan']], [$all, $allBefore['plan']], [$otherFilter, $first['plan']]] as [$request, $plan]) {
                try {
                    $this->api()->googleAdsGeoBids($id, $request + ['plan' => $plan], false);
                    self::fail('an approval survived a source scope change');
                } catch (ConflictException $e) {
                    self::assertSame(['previewed' => $plan], $e->getDetails());
                }
            }
            self::assertSame([], $this->google->writes());
            self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
        } finally {
            self::$db->query('DELETE FROM 202_ppc_accounts WHERE ppc_account_id = 71');
        }
    }

    public function testAnInterveningBidChangeInvalidatesTheOldPreview(): void
    {
        $this->google->criteria['21137'] = ['id' => '2', 'negative' => false, 'modifier' => 1.0];
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $before = array_column($preview['changes'], null, 'location')['California, United States'];
        self::assertGreaterThan($before['from'], $before['to']);

        $this->google->criteria['21137']['modifier'] = 1.0 + $before['to'] + 0.2;
        $again = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], true)['data'];
        $current = array_column($again['changes'], null, 'location')['California, United States'];
        self::assertEqualsWithDelta(round((1.0 + $before['to'] + 0.2) * (1.0 + $before['to']), 2) - 1.0, $current['to'], 1e-9);
        self::assertGreaterThan($current['from'], $current['to']);
        self::assertFalse($again['plan_matches']);

        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('the old preview was applied after the existing bid changed');
        } catch (ConflictException $e) {
            self::assertSame(['previewed' => $preview['plan']], $e->getDetails());
        }
        self::assertSame([], $this->google->writes());

        $applied = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $again['plan']], false)['data'];
        self::assertSame($again['changes'], $applied['applied']);
        self::assertCount(1, $this->google->writes());
    }

    public function testASameNamedNeighborhoodCannotAddItsCityOrKeepAnOldApproval(): void
    {
        $this->seedCities([
            ['Springfield', 'California', 'Illinois', 97301],
            ['Austin', 'Texas', 'Texas', 97302],
            ['Chicago', 'Illinois', 'Illinois', 97303],
        ]);

        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['level' => 'city'] + $this->report()];
        $this->google->criteria = ['21147' => ['id' => '2', 'negative' => false, 'modifier' => 1.1]];
        $approved = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(['1016367'], array_column(array_column($approved['changes'], 'google_location'), 'id'));
        self::assertSame('Illinois,United States', $approved['changes'][0]['via']);
        self::assertSame('geoTargetConstants/1016367', $this->google->mutates[0]['operations'][0]['create']['location']['geoTargetConstant']);

        // The neighborhood cannot stand in for the verified state.
        $this->google->criteria = ['9061234' => ['id' => '3', 'negative' => false, 'modifier' => null]];
        $before = $this->google->mutates;
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $approved['plan']], false);
            self::fail('applied a plan whose valid parent had been replaced');
        } catch (ConflictException $e) {
            self::assertArrayNotHasKey('plan', $e->getDetails());
        }
        self::assertSame($before, $this->google->mutates);

        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame([], $preview['changes']);
        self::assertContains('ambiguous_basis', array_column($preview['left_alone'], 'why'));
        self::assertSame($before, $this->google->mutates, 'validateOnly also sends no city operation');
        $applied = $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false)['data'];
        self::assertSame([], $applied['applied']);
        self::assertSame($before, $this->google->mutates);
        self::assertSame([], $this->google->writes());
        self::assertSame([9061234], array_keys($this->google->criteria));
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
    }

    public function testActivatingAPausedCampaignRequiresAnotherApproval(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $this->google->campaigns[FakeGoogleAds::CAMPAIGN]['status'] = 'PAUSED';
        $paused = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame('PAUSED', $paused['campaign']['status']);
        $this->google->campaigns[FakeGoogleAds::CAMPAIGN]['status'] = 'ENABLED';
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $paused['plan']], false);
            self::fail('applied a plan approved while the campaign was paused');
        } catch (ConflictException $e) {
            self::assertArrayNotHasKey('plan', $e->getDetails());
        }
        self::assertSame([], $this->google->writes());
        $enabled = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame($paused['changes'], $enabled['changes']);
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $enabled['plan']], false);
        self::assertCount(1, $this->google->writes());
    }

    public function testUnexpectedCampaignAndCriterionResponsesCannotWriteOrConfirm(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $validCampaign = [
            'resourceName' => 'customers/' . FakeGoogleAds::CUSTOMER . '/campaigns/' . FakeGoogleAds::CAMPAIGN,
            'id' => FakeGoogleAds::CAMPAIGN, 'name' => 'Brand US', 'status' => 'ENABLED',
            'advertisingChannelType' => 'SEARCH', 'biddingStrategyType' => 'MANUAL_CPC',
        ];
        foreach ([
            [['id' => '9002'] + $validCampaign, []],
            [['resourceName' => 'customers/3335556666/campaigns/9002', 'name' => 'Other account campaign'] + $validCampaign, []],
            [array_diff_key($validCampaign, ['resourceName' => true]), []],
            [array_diff_key($validCampaign, ['name' => true]), []],
            [$validCampaign, ['nextPageToken' => 'more']],
        ] as [$campaign, $pagination]) {
            $this->google->campaignBody = json_encode(['results' => [['campaign' => $campaign]]] + $pagination, JSON_THROW_ON_ERROR);
            try {
                $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
                self::fail('an incomplete or different campaign was accepted');
            } catch (UpstreamUnavailableException $e) {
                self::assertSame('unreadable_answer', $e->getDetails()['reason']);
            }
        }
        $this->google->campaignBody = null;
        foreach (['customers/3335556666/campaignCriteria/9001~1', 'customers/4445556666/campaignCriteria/9002~1'] as $foreignCriterion) {
            $this->google->criteriaBody = self::countryCriterion($foreignCriterion);
            try {
                $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
                self::fail('a criterion outside the campaign was accepted');
            } catch (UpstreamUnavailableException $e) {
                self::assertSame('unreadable_answer', $e->getDetails()['reason']);
            }
        }
        self::assertSame([], $this->google->writes());

        $this->google->criteriaBody = null;
        $this->google->mutateAnswer = ['status' => 0, 'error' => 'Operation timed out', 'apply' => false];
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('a timed-out write appeared confirmed');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unconfirmed', $e->getDetails()['reason']);
        }

        // An unrelated campaign shows the requested bid, which cannot settle this campaign's receipt.
        $change = array_column($preview['changes'], null, 'location')['California, United States'];
        $this->google->criteriaBody = json_encode(['results' => [['campaignCriterion' => [
            'resourceName' => 'customers/' . FakeGoogleAds::CUSTOMER . '/campaignCriteria/9002~7',
            'type' => 'LOCATION', 'negative' => false, 'location' => ['geoTargetConstant' => 'geoTargetConstants/21137'],
            'bidModifier' => 1.0 + $change['to'],
        ]]]], JSON_THROW_ON_ERROR);
        try {
            $this->api()->googleAdsGeoBids($id, $body, true);
            self::fail('a different campaign was allowed to verify the pending receipt');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unreadable_answer', $e->getDetails()['reason']);
        }
        self::assertSame('pending', self::$db->query('SELECT DISTINCT status FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
        self::assertCount(1, $this->google->writes());
    }

    public function testCampaignNameIsVisibleWithItsIdentityAndCannotDriftBeforeApply(): void
    {
        require_once dirname(__DIR__, 2) . '/tracking202/analyze/GeoGoogleAdsPanel.php';
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $original = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame('Brand US (Google Ads customer 4445556666, campaign 9001)', GeoGoogleAdsPanel::campaignLabel($original));
        $this->google->campaigns[FakeGoogleAds::CAMPAIGN]['name'] = 'Renamed';
        $renamed = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame($original['changes'], $renamed['changes']);
        self::assertSame('Renamed (Google Ads customer 4445556666, campaign 9001)', GeoGoogleAdsPanel::campaignLabel($renamed));

        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $original['plan']], false);
            self::fail('an approval for a previously displayed campaign name was accepted');
        } catch (ConflictException $e) {
            self::assertArrayNotHasKey('plan', $e->getDetails());
        }
        self::assertSame([], $this->google->writes());
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $renamed['plan']], false);
        self::assertCount(1, $this->google->writes());
    }

    public function testDuplicateCriterionResourcesCannotBeUsedForPlanningOrReadBack(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $baseline = $this->google->mutates;
        $resource = 'customers/' . FakeGoogleAds::CUSTOMER . '/campaignCriteria/' . FakeGoogleAds::CAMPAIGN . '~1';
        $country = ['resourceName' => $resource, 'type' => 'LOCATION', 'negative' => false,
            'location' => ['geoTargetConstant' => 'geoTargetConstants/2840']];
        foreach ([
            ['resourceName' => $resource, 'type' => 'LOCATION', 'negative' => false,
                'location' => ['geoTargetConstant' => 'geoTargetConstants/21147']],
            ['resourceName' => $resource, 'type' => 'PROXIMITY', 'negative' => false],
        ] as $duplicate) {
            $this->google->criteriaBody = json_encode(['results' => [
                ['campaignCriterion' => $country], ['campaignCriterion' => $duplicate],
            ]], JSON_THROW_ON_ERROR);
            try {
                $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
                self::fail('accepted a duplicate campaign criterion before applying');
            } catch (UpstreamUnavailableException $e) {
                self::assertSame('unreadable_answer', $e->getDetails()['reason']);
            }
            self::assertSame($baseline, $this->google->mutates);
        }

        $this->google->criteriaBody = null;
        $this->google->mutateAnswer = ['status' => 0, 'error' => 'Operation timed out', 'apply' => false];
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('an unresolved attempt appeared confirmed');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unconfirmed', $e->getDetails()['reason']);
        }
        self::assertCount(2, $preview['changes']);
        $fakeReadBack = array_map(static function (array $change) use ($resource): array {
            $criterion = [
                'resourceName' => $resource, 'type' => 'LOCATION', 'negative' => $change['action'] === 'exclude',
                'location' => ['geoTargetConstant' => 'geoTargetConstants/' . $change['google_location']['id']],
            ];
            if ($change['to'] !== null) {
                $criterion['bidModifier'] = 1.0 + $change['to'];
            }
            return ['campaignCriterion' => $criterion];
        }, $preview['changes']);
        $this->google->criteriaBody = json_encode(['results' => $fakeReadBack], JSON_THROW_ON_ERROR);
        try {
            $this->api()->googleAdsGeoBids($id, $body, true);
            self::fail('duplicate resource IDs confirmed two different locations');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unreadable_answer', $e->getDetails()['reason']);
        }
        self::assertSame('pending', self::$db->query('SELECT DISTINCT status FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
        $this->google->criteriaBody = null;
        $held = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertTrue($held['verification_pending']);
        self::assertSame([], $held['changes']);
        self::assertCount(1, $this->google->writes());
    }

    public function testAResponseFromAnUnexpectedPeerDoesNotPermitResending(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $this->google->mutateAnswer = ['status' => 200, 'primary_ip' => '203.0.113.11', 'apply' => true];
        $this->google->afterMutate = function (): void {
            // The test transport has applied the request, but the first read is stale.
            $this->google->criteriaBody = self::countryCriterion('customers/' . FakeGoogleAds::CUSTOMER . '/campaignCriteria/9001~1');
        };
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('the current campaign state had not been verified');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unconfirmed', $e->getDetails()['reason']);
        }
        self::assertArrayHasKey('21137', $this->google->criteria);
        self::assertSame('pending', self::$db->query('SELECT DISTINCT status FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
        $held = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertTrue($held['verification_pending']);
        self::assertSame([], $held['changes']);

        $this->google->criteriaBody = null;
        $confirmed = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertFalse($confirmed['verification_pending']);
        self::assertContains('already_applied', array_column($confirmed['left_alone'], 'why'));
        self::assertSame([], $confirmed['changes']);
        self::assertCount(1, $this->google->writes());
    }

    private static function countryCriterion(string $resource): string
    {
        return json_encode(['results' => [['campaignCriterion' => [
            'resourceName' => $resource, 'type' => 'LOCATION', 'negative' => false,
            'location' => ['geoTargetConstant' => 'geoTargetConstants/2840'],
        ]]]], JSON_THROW_ON_ERROR);
    }

    public function testContradictoryLocationIdentityCannotReachValidationOrApply(): void
    {
        $this->google->criteria['21176'] = ['id' => '55', 'negative' => false, 'modifier' => 1.0];
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $clean = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $before = $this->google->mutates;

        foreach ([false, true] as $agreeWithResource) {
            $this->google->searchAnswer = static function (string $query, string $answer) use ($agreeWithResource): string {
                if (!str_contains($query, 'geo_target_constant.name IN')) {
                    return $answer;
                }
                $decoded = json_decode($answer, true, 512, JSON_THROW_ON_ERROR);
                foreach ($decoded['results'] as &$row) {
                    if ($row['geoTargetConstant']['name'] === 'California') {
                        $row['geoTargetConstant']['resourceName'] = 'geoTargetConstants/21176';
                        if ($agreeWithResource) {
                            $row['geoTargetConstant']['id'] = '21176';
                        }
                    }
                }
                return json_encode($decoded, JSON_THROW_ON_ERROR);
            };
            foreach ([true, false] as $dryRun) {
                try {
                    $this->api()->googleAdsGeoBids($id, $body + ['plan' => $clean['plan']], $dryRun);
                    self::fail('contradictory locations passed the planner');
                } catch (UpstreamUnavailableException $e) {
                    self::assertSame('unreadable_answer', $e->getDetails()['reason']);
                }
            }
        }
        self::assertSame($before, $this->google->mutates);
        self::assertSame(1.0, $this->google->criteria['21176']['modifier']);
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
    }

    public function testUnsentWriteLeavesClaimsRetryableEvenWhenReadBackWouldFail(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $this->google->searchAnswer = function (string $query, string $answer): string {
            if (str_contains($query, 'geo_target_constant.name IN')) {
                $this->google->adsDnsUnavailable = true;
            }
            return $answer;
        };
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('an unsent request was reported as successful');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unreachable', $e->getDetails()['reason']);
        }
        self::assertSame([], $this->google->writes());
        self::assertSame('retryable', self::$db->query('SELECT DISTINCT status FROM 202_google_ads_geo_receipts')->fetch_row()[0]);
        $this->google->adsDnsUnavailable = false;
        $this->google->searchAnswer = null;
        $recovered = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertFalse($recovered['verification_pending']);
        $this->api()->googleAdsGeoBids($id, $body + ['plan' => $recovered['plan']], false);
        self::assertCount(1, $this->google->writes());
    }

    public function testAReplacementCriterionWithTheSameBidCannotConfirmAnUpdate(): void
    {
        $this->google->criteria['21137'] = ['id' => '55', 'negative' => false, 'modifier' => 1.0];
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $this->google->afterMutate = function (): void {
            $this->google->criteria['21137']['id'] = '56';
        };
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('a replacement criterion appeared to confirm the update');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unconfirmed', $e->getDetails()['reason']);
        }
        $held = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertTrue($held['verification_pending']);
        self::assertSame('pending', self::$db->query("SELECT status FROM 202_google_ads_geo_receipts WHERE geo_id = '21137'")->fetch_row()[0]);
        $this->google->criteria['21137']['id'] = '55';
        $confirmed = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertFalse($confirmed['verification_pending']);
        self::assertSame('applied', self::$db->query("SELECT status FROM 202_google_ads_geo_receipts WHERE geo_id = '21137'")->fetch_row()[0]);
        self::assertCount(1, $this->google->writes());
    }

    public function testRegionMustHaveAVerifiableAdministrativeType(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $before = $this->google->mutates;
        $this->google->places['21137']['type'] = '';
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('a missing region type matched an approval');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('unreadable_answer', $e->getDetails()['reason']);
        }
        $this->google->places['21137']['type'] = 'County';
        $county = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertNotContains('California, United States', array_column($county['changes'], 'location'));
        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $preview['plan']], false);
            self::fail('a different region category matched an approval');
        } catch (ConflictException $e) {
            self::assertArrayNotHasKey('plan', $e->getDetails());
        }
        self::assertSame([], $this->google->writes());
        self::assertSame($before, array_slice($this->google->mutates, 0, count($before)));
    }

    public function testNewReportObservationsRequireReapprovalEvenWithTheSameTarget(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $before = $this->api()->googleAdsGeoBids($id, $body, true)['data'];

        self::fixture("UPDATE 202_dataengine SET clicks = clicks + 1 WHERE user_id = 1 AND region_id = " . $this->regions['California']);
        $after = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame($before['changes'], $after['changes']);
        self::assertNotSame($before['plan'], $after['plan']);

        try {
            $this->api()->googleAdsGeoBids($id, $body + ['plan' => $before['plan']], false);
            self::fail('applied old approval to new report observations');
        } catch (ConflictException $e) {
            self::assertArrayNotHasKey('plan', $e->getDetails());
        }
        self::assertSame([], $this->google->writes());
    }

    public function testUnreadableLocationBidModifierCannotApplyAPreviewWithAnOmittedModifier(): void
    {
        $id = $this->destination();
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        $change = array_column($preview['changes'], null, 'location')['California, United States'];
        self::assertSame('add_bid', $change['action']);
        self::assertSame(0.0, $change['from']);
        self::assertSame('United States', $change['via']);
        self::assertSame([], $this->google->writes());
        $before = $this->google->mutates;
        $apply = $body + ['plan' => $preview['plan']];

        // Keep the same containing location while returning an unreadable
        // starting bid in place of the previously omitted bidModifier.
        foreach (['1.25', null, false] as $unreadable) {
            $this->google->criteriaBody = json_encode(['results' => [['campaignCriterion' => [
                'resourceName' => 'customers/' . FakeGoogleAds::CUSTOMER . '/campaignCriteria/' . FakeGoogleAds::CAMPAIGN . '~1',
                'type' => 'LOCATION',
                'negative' => false,
                'location' => ['geoTargetConstant' => 'geoTargetConstants/2840'],
                'bidModifier' => $unreadable,
            ]]]], JSON_THROW_ON_ERROR);
            try {
                $this->api()->googleAdsGeoBids($id, $apply, false);
                self::fail('applied the preview without a readable starting bid');
            } catch (UpstreamUnavailableException $e) {
                self::assertSame('unreadable_answer', $e->getDetails()['reason']);
            }
            self::assertSame($before, $this->google->mutates);
            self::assertArrayNotHasKey('21137', $this->google->criteria);
        }

        $this->google->criteriaBody = null;
        $applied = $this->api()->googleAdsGeoBids($id, $apply, false)['data'];
        self::assertSame($preview['changes'], $applied['applied']);
        self::assertCount(1, $this->google->writes());
    }

    public function testUnreadableCriteriaCannotApplyAnExclusionPreviewThatPredatesANewTarget(): void
    {
        $id = $this->destination();
        // Give Texas a clear loss and keep ordinary bid adjustments out of this preview.
        self::fixture('UPDATE 202_dataengine SET cost = 20000 WHERE user_id = 1 AND region_id = ' . $this->regions['Texas']);
        $this->google->campaigns[FakeGoogleAds::CAMPAIGN]['strategy'] = 'TARGET_ROAS';
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['target' => '50'] + $this->report()];
        $preview = $this->api()->googleAdsGeoBids($id, $body, true)['data'];
        self::assertSame(['exclude'], array_column($preview['changes'], 'action'), json_encode($preview, JSON_THROW_ON_ERROR));
        self::assertSame(['Texas, United States'], array_column($preview['changes'], 'location'));
        self::assertSame([], $this->google->writes());

        $apply = $body + ['plan' => $preview['plan']];
        $this->google->criteria['1026339'] = ['id' => '2', 'negative' => false, 'modifier' => null];
        try {
            $this->api()->googleAdsGeoBids($id, $apply, false);
            self::fail('the old exclusion was applied after Austin was targeted');
        } catch (ConflictException $e) {
            self::assertSame($preview['plan'], $e->getDetails()['previewed']);
        }
        $before = $this->google->mutates;

        foreach (['[]', '{"results":null}', '{"results":{}}', '{"results":[[]]}', '{"results":[],"nextPageToken":false}'] as $unreadable) {
            $this->google->criteriaBody = $unreadable;
            try {
                $this->api()->googleAdsGeoBids($id, $apply, false);
                self::fail('the old exclusion was applied using unreadable criteria: ' . $unreadable);
            } catch (UpstreamUnavailableException $e) {
                self::assertSame('unreadable_answer', $e->getDetails()['reason']);
            }
            self::assertSame($before, $this->google->mutates);
            self::assertArrayNotHasKey('21176', $this->google->criteria, 'Texas was not excluded');
        }
    }

    public function testTheBodyIsReadStrictlyAndTheTrafficSourceIsNamed(): void
    {
        $id = $this->destination();
        $call = fn (array $body, bool $dryRun = true) => $this->api()->googleAdsGeoBids($id, $body, $dryRun);
        $campaign = ['campaign_id' => FakeGoogleAds::CAMPAIGN];

        self::assertArrayHasKey('report', self::refused(fn () => $call($campaign + ['report' => ['level' => 'region']])));
        self::assertArrayHasKey('campaign', self::refused(fn () => $call($campaign + ['report' => $this->report(), 'campaign' => 'x'])));
        self::assertArrayHasKey('report.ppc_acount_id', self::refused(fn () => $call($campaign + ['report' => ['ppc_acount_id' => '70']])));
        self::assertArrayHasKey('report.level', self::refused(fn () => $call($campaign + ['report' => ['level' => ['region']] + $this->report()])));
        self::assertArrayHasKey('campaign_id', self::refused(fn () => $call(['campaign_id' => '12abc', 'report' => $this->report()])));
        self::assertArrayHasKey('campaign_id', self::refused(fn () => $call(['report' => $this->report()])));
        self::assertArrayHasKey('plan', self::refused(fn () => $call($campaign + ['report' => $this->report()], false)));
        self::assertArrayHasKey('plan', self::refused(fn () => $call($campaign + ['report' => $this->report(), 'plan' => 'PLAN'])));
        self::assertArrayHasKey('all_traffic_sources', self::refused(fn () => $call($campaign + ['report' => $this->report(), 'all_traffic_sources' => 'false'])));
        self::assertSame([], $this->google->queries, 'nothing is asked of Google for a body that is refused');

        // Every source's clicks only when asked for in so many words.
        $all = $call($campaign + ['report' => ['level' => 'region', 'time_from' => (string) (time() - 90 * 86400)], 'all_traffic_sources' => true])['data'];
        self::assertTrue($all['report']['all_traffic_sources']);
        // A number where the report's query string has text is read as that text.
        self::assertSame('region', $call(['campaign_id' => (int) FakeGoogleAds::CAMPAIGN, 'report' => ['ppc_account_id' => self::SOURCE] + $this->report()])['data']['report']['level']);
    }

    public function testOnlyTheAccountsConnectedGoogleAdsDestinationIsUsed(): void
    {
        $theirs = $this->destination(user: 2);
        $unconnected = $this->destination(connected: false);
        $body = ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report()];

        foreach ([fn () => $this->api()->googleAdsGeoBids($theirs, $body, true), fn () => $this->api()->googleAdsCampaigns($theirs), fn () => $this->api()->googleAdsGeoBids(999999, $body, true)] as $call) {
            try {
                $call();
                self::fail('another account\'s destination was used');
            } catch (NotFoundException) {
            }
        }
        self::assertStringContainsString('not connected yet', self::refused(fn () => $this->api()->googleAdsGeoBids($unconnected, $body, true))['status']);

        // One the operator switched off changes nothing and lists nothing, and the panel does not offer it.
        $store = new DestinationStore(new Connection(self::$db));
        $off = $this->destination();
        self::assertNotNull($store->update(1, $off, ['enabled' => false], time()));
        // A well-formed plan, so the apply reaches the destination's own check.
        foreach ([fn () => $this->api()->googleAdsGeoBids($off, $body + ['plan' => str_repeat('0', 16)], false), fn () => $this->api()->googleAdsCampaigns($off)] as $call) {
            self::assertStringContainsString('switched off', self::refused($call)['enabled']);
        }
        require_once dirname(__DIR__, 2) . '/tracking202/analyze/GeoGoogleAdsPanel.php';
        self::assertArrayNotHasKey($off, GeoGoogleAdsPanel::destinations($store, 1)[0]);
        self::assertSame([], $this->google->queries);

        $campaigns = $this->api()->googleAdsCampaigns($this->destination())['data'];
        self::assertSame(FakeGoogleAds::CUSTOMER, $campaigns['customer_id']);
        self::assertSame([FakeGoogleAds::CAMPAIGN], array_column($campaigns['campaigns'], 'id'));
    }

    /** A campaign outside the suggestions can still reach the human approval form. */
    public function testCampaignIdEntryAtTheListingLimit(): void
    {
        require_once dirname(__DIR__, 2) . '/tracking202/analyze/GeoGoogleAdsPanel.php';
        require_once dirname(__DIR__, 2) . '/202-config/functions-ui.php';
        $id = $this->destination();
        $campaign = FakeGoogleAds::CAMPAIGN;
        $seed = $this->google->campaigns[$campaign];
        $this->google->campaigns = array_fill(10000, 999, ['name' => 'Ahead'] + $seed) + [$campaign => $seed];
        $render = function (array $state) use ($id, $campaign): string {
            ob_start();
            try {
                GeoGoogleAdsPanel::render($state + [
                    'allowed' => true, 'error' => null, 'preview' => null, 'applied' => null,
                    'destination' => $id, 'campaign' => $campaign, 'report' => $this->report(), 'all_sources' => false,
                ], ['judged' => true, 'data' => [['class' => 'scale']]], '', '/geo', 'tok', []);
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };
        $list = fn (): string => $render(['campaigns' => GeoGoogleAdsPanel::campaigns($this->api(), $id)['data']]);
        $full = $list();
        self::assertStringContainsString('<option value="9001">', $full);
        self::assertStringContainsString('<select ', $full);
        $this->google->campaigns = [11000 => ['name' => 'Another'] + $seed] + $this->google->campaigns;
        $more = $list();
        self::assertStringNotContainsString('<option value="9001"', $more);
        self::assertSame(1000, substr_count($more, '<option '));
        self::assertMatchesRegularExpression('/<input [^>]*name="gads_campaign"[^>]*list="geo-gads-options"[^>]*required/', $more);
        self::assertSame(1, substr_count($more, 'name="gads_campaign"'));
        $payload = ['report' => $this->report(), 'all_traffic_sources' => false];
        $preview = fn (string $value): array => GeoGoogleAdsPanel::preview($this->api(), $id, ['campaign_id' => $value] + $payload);
        self::assertNotNull($preview('9001x')['error']);
        $plan = $preview($campaign);
        self::assertNull($plan['error']);
        $apply = $render(['preview' => $plan['data']]);
        self::assertStringContainsString('name="gads_campaign" value="9001"', $apply);
        self::assertStringContainsString('name="gads_plan" value="' . $plan['data']['plan'] . '"', $apply);
        self::assertSame([], $this->google->writes());
    }

    /**
     * Geo Confidence's panel: the preview's form carries the report, the
     * campaign and the plan, and posted back as a browser would, applies
     * exactly what was shown; posted again, nothing more is written.
     */
    public function testThePagePanelAppliesWhatItsPreviewShowed(): void
    {
        require_once dirname(__DIR__, 2) . '/tracking202/analyze/GeoGoogleAdsPanel.php';
        $id = $this->destination();
        $listed = GeoGoogleAdsPanel::campaigns($this->api(), $id);
        self::assertNull($listed['error']);
        self::assertSame([FakeGoogleAds::CAMPAIGN], array_column($listed['data']['campaigns'], 'id'));

        $preview = GeoGoogleAdsPanel::preview($this->api(), $id, ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => $this->report(), 'all_traffic_sources' => false]);
        self::assertNull($preview['error']);
        $changes = $preview['data']['changes'];
        self::assertNotSame([], $changes);
        $table = GeoGoogleAdsPanel::table($changes, 'changes');
        foreach ($changes as $change) {
            self::assertStringContainsString(htmlspecialchars($change['location'], ENT_QUOTES), $table);
        }
        self::assertSame([], $this->google->writes());

        // The apply form's fields, read back as PHP reads a post.
        $form = GeoGoogleAdsPanel::carried('tok', $id, FakeGoogleAds::CAMPAIGN, $this->report(), false)
            . '<input type="hidden" name="gads_plan" value="' . $preview['data']['plan'] . '">';
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $form, $fields, PREG_SET_ORDER);
        parse_str(implode('&', array_map(static fn (array $f): string => rawurlencode(html_entity_decode($f[1], ENT_QUOTES)) . '=' . rawurlencode(html_entity_decode($f[2], ENT_QUOTES)), $fields)), $post);
        self::assertSame([(string) $id, FakeGoogleAds::CAMPAIGN, $this->report()], [$post['gads_destination'], $post['gads_campaign'], GeoGoogleAdsPanel::report($post['gads_report'])]);
        self::assertArrayNotHasKey('gads_all_sources', $post);
        // What does not come back as an object of text is refused, never read as no filters.
        foreach ([null, ['level' => 'region'], '', '[]', '["region"]', '{"level":2}', '{"level":["region"]}', '{"level":"region"', 'null'] as $bad) {
            self::assertNull(GeoGoogleAdsPanel::report($bad), var_export($bad, true));
        }
        self::assertSame([], GeoGoogleAdsPanel::report('{}'));

        $body = ['campaign_id' => $post['gads_campaign'], 'report' => GeoGoogleAdsPanel::report($post['gads_report']), 'all_traffic_sources' => false, 'plan' => $post['gads_plan']];
        $applied = GeoGoogleAdsPanel::apply($this->api(), $id, $body);
        self::assertNull($applied['error']);
        self::assertSame($changes, $applied['data']['applied']);
        self::assertCount(1, $this->google->writes());

        require_once dirname(__DIR__, 2) . '/202-config/functions-ui.php';
        $render = static function (array $state, ?array $visible): string {
            ob_start();
            try {
                GeoGoogleAdsPanel::render($state, $visible, '', '/geo', 'tok', []);
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };
        $state = [
            'allowed' => true, 'applied' => $applied['data'], 'preview' => null, 'error' => null,
            'campaigns' => null, 'destinations' => [$id => 'Google Ads'], 'waiting' => 0,
        ];
        foreach ([null, ['judged' => false, 'data' => []], ['judged' => true, 'data' => [['class' => 'scale']]]] as $visible) {
            $html = $render($state, $visible);
            self::assertSame(1, substr_count($html, 'Applied ' . count($changes) . ' change'));
            self::assertStringContainsString('The changes applied to the campaign', $html);
            $warning = 'Write not confirmed. Check Google Ads before retrying.';
            $failed = $render(['applied' => null, 'error' => $warning] + $state, $visible);
            self::assertStringContainsString($warning, $failed);
            self::assertStringContainsString('Choose a campaign', $failed);
            self::assertSame('', $render(['allowed' => false] + $state, $visible));
        }
        self::assertSame('', $render(['applied' => null] + $state, null));

        // The same form posted twice: the plan no longer matches, and nothing more is written.
        $again = GeoGoogleAdsPanel::apply($this->api(), $id, $body);
        self::assertNull($again['data']);
        self::assertStringContainsString('Nothing was changed; preview again.', (string) $again['error']);
        self::assertCount(1, $this->google->writes());

        // A refused body names its field; a destination refusal speaks for itself.
        self::assertStringStartsWith('report.levle: ', (string) GeoGoogleAdsPanel::preview($this->api(), $id, ['campaign_id' => FakeGoogleAds::CAMPAIGN, 'report' => ['levle' => 'region']])['error']);
        self::assertStringStartsWith('Google Ads is not connected yet', (string) GeoGoogleAdsPanel::campaigns($this->api(), $this->destination(connected: false))['error']);
        self::assertSame('none', GeoGoogleAdsPanel::bid(null));
        self::assertSame(['+25%', '-10%'], [GeoGoogleAdsPanel::bid(0.25), GeoGoogleAdsPanel::bid(-0.1)]);
    }
}
