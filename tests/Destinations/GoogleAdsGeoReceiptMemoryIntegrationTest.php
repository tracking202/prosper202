<?php

declare(strict_types=1);

namespace Tests\Destinations;

use Api\V3\Apps\Android\InstallTokenKey;
use Api\V3\Controllers\DestinationsController;
use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\GoogleAdsDestination;
use Prosper202\Destinations\GoogleAdsGeoReceipts;
use Tests\Report\ScratchReportDatabase;

/** @group integration */
final class GoogleAdsGeoReceiptMemoryIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 891642;
    private const RECEIPT_COUNT = 50000;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::$db->close();
            self::$db = null;
        }
    }

    public function testReceiptRecoveryUsesOneTargetPerChangeUnder128MiB(): void
    {
        $db = self::requireScratch();
        $report = hash('sha256', 'report');
        $olderReport = hash('sha256', 'older-report');
        $signature = hash('sha256', 'California');
        $otherSignature = hash('sha256', 'a different target description');
        $user = self::USER;
        $customer = FakeGoogleAds::CUSTOMER;
        $campaign = FakeGoogleAds::CAMPAIGN;
        $previousLimit = ini_set('memory_limit', '128M');
        self::assertNotFalse($previousLimit);
        try {
            self::sequence();
            self::q("INSERT INTO 202_google_ads_geo_receipts (user_id, ads_account_id, campaign_id, geo_id,
                evidence, report_evidence, status, target_modifier, location_signature, attempted_at)
                SELECT $user,'$customer','$campaign','21137',SHA2(CONCAT('applied:',n),256),'$report',
                    'applied',1.5,'$signature',1 FROM geo_receipt_sequence");
            self::q("INSERT INTO 202_google_ads_geo_receipts (user_id, ads_account_id, campaign_id, geo_id,
                evidence, report_evidence, status, target_modifier, location_signature, attempted_at)
                SELECT $user,'$customer','$campaign','21137',SHA2(CONCAT('pending:',n),256),'$olderReport',
                    'pending',1.5,IF(n=0,'$otherSignature','$signature'),1 FROM geo_receipt_sequence");
            $evidence = [];
            for ($i = 0; $i < self::RECEIPT_COUNT; $i++) {
                $evidence[] = hash('sha256', 'applied:' . $i);
            }
            $receipts = new GoogleAdsGeoReceipts(new Connection($db), $user, $customer, $campaign);
            $lock = $receipts->locked(static function () use ($receipts, $evidence, $report, $olderReport, $signature, $otherSignature, $user): bool {
                $targets = $receipts->pendingTargets();
                self::assertCount(2, $targets);
                $bySignature = array_column($targets, null, 'signature');
                self::assertSame(['geo_id' => '21137', 'target' => 1.5, 'criterion' => null, 'signature' => $signature],
                    $bySignature[$signature]);
                $used = $receipts->forPlan($evidence, $report);
                self::assertCount(self::RECEIPT_COUNT, $used['observations']);
                self::assertSame([21137 => true], $used['report_locations']);
                self::assertArrayHasKey($evidence[0], $used['observations']);
                unset($used);

                $confirmed = [$bySignature[$signature]];
                $first = hash('sha256', 'pending:0');
                $second = hash('sha256', 'pending:1');
                self::assertSame([$second => true], $receipts->forPlan([$first, $second], $report, $confirmed)['observations']);
                self::assertSame([21137 => true], $receipts->forPlan([], $olderReport, $confirmed)['report_locations']);
                $receipts->resolveTargets($confirmed);
                $pending = self::requireScratch()->query("SELECT COUNT(*) FROM 202_google_ads_geo_receipts
                    WHERE user_id=$user AND status='pending'");
                self::assertSame(1, (int) $pending->fetch_row()[0]);
                self::assertSame([$bySignature[$otherSignature]], $receipts->pendingTargets());

                return true;
            });
            self::assertSame(['result' => true], $lock);
        } finally {
            self::q("DELETE FROM 202_google_ads_geo_receipts WHERE user_id=$user");
            self::q('DROP TEMPORARY TABLE IF EXISTS geo_receipt_sequence');
            ini_set('memory_limit', $previousLimit);
        }
    }

    public function testControllerPreviewHoldsAndRecoversTwoFullReceiptWindowsUnder128MiB(): void
    {
        $db = self::requireScratch();
        $user = self::USER;
        $now = time();
        $at = $now - 40 * 86400;
        $customer = FakeGoogleAds::CUSTOMER;
        $campaign = FakeGoogleAds::CAMPAIGN;
        $geoId = '21137';
        $firstClick = 891642001;
        $previousLimit = ini_set('memory_limit', '128M');
        self::assertNotFalse($previousLimit);
        try {
            self::sequence();
            InstallTokenKey::ensure($db);
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id=$user, user_pref_privacy='disabled',user_account_currency='USD'");
            self::q("INSERT INTO 202_ppc_accounts SET ppc_account_id=$user, user_id=$user, ppc_network_id=1,
                ppc_account_name='Geo test traffic', ppc_account_time=1");
            self::q("INSERT INTO 202_locations_country SET country_id=$user, country_code='US', country_name='United States'");
            self::q("INSERT INTO 202_locations_region SET region_id=$user,main_country_id=$user,region_name='California'");
            self::q("INSERT INTO 202_dataengine (user_id,click_id,click_time,ppc_account_id,clicks,country_id,
                region_id,landing_page_id,click_out,leads,payout,income,cost)
                SELECT $user,$firstClick+n,$at,$user,10,$user,$user,0,1,IF(n<100,40,0),0,
                    IF(n<100,2000,0),1 FROM geo_receipt_sequence");
            self::q("INSERT INTO 202_conversion_logs (user_id,click_id,campaign_id,click_payout,click_time,conv_time,
                currency,payable,time_difference,pixel_type,user_agent,dedupe_key)
                SELECT $user,$firstClick+n,1,2000,$at,$at,'USD',1,'',0,'',CONCAT('geo-memory:',n)
                FROM geo_receipt_sequence WHERE n<100");

            $report = ['level' => 'region', 'ppc_account_id' => (string) $user, 'target' => '36',
                'time_from' => (string) ($now - 60 * 86400), 'time_to' => (string) $now];
            $judged = (new ReportsController($db, $user))->geo($report, includeObservations: true);
            self::assertTrue($judged['judged'], $judged['not_judged_because'] ?? '');
            $observations = $judged['data'][0]['observations'];
            self::assertCount(self::RECEIPT_COUNT, $observations);
            self::assertSame('scale', $judged['data'][0]['class']);
            unset($judged);
            $digest = hash('sha256', 'a previous report');
            $credentials = [
                'developer_token' => 'devTOKEN_abc123XYZ',
                'oauth_client_id' => '1234-abcd.apps.googleusercontent.com',
                'oauth_client_secret' => 'GOCSPX-clientSecret99',
            ];
            $refresh = '1//0refreshTokenValue-xyz';
            $google = new FakeGoogleAds();
            $sample = $google->bids()->plan($credentials + ['refresh_token' => $refresh], $customer, null, $campaign, 'region', [[
                'location' => 'California, United States', 'name' => 'California', 'country_code' => 'US', 'region_name' => null,
                'class' => 'scale', 'bid_adjustment' => 0.5, 'evidence' => hash('sha256', 'sample'),
            ]]);
            $signature = $sample['claims'][0]['signature'];
            foreach (array_chunk($observations, 500) as $chunk) {
                $values = array_map(static fn (string $evidence): string => "($user,'$customer','$campaign',
                    '$geoId'," . self::str($evidence) . ",'$digest','applied',1.5,'$signature',1)", $chunk);
                self::q('INSERT INTO 202_google_ads_geo_receipts (user_id,ads_account_id,campaign_id,geo_id,
                    evidence,report_evidence,status,target_modifier,location_signature,attempted_at) VALUES ' . implode(',', $values));
            }
            unset($observations, $chunk, $values);
            self::q("INSERT INTO 202_google_ads_geo_receipts (user_id,ads_account_id,campaign_id,geo_id,evidence,
                report_evidence,status,target_modifier,location_signature,attempted_at)
                SELECT $user,'$customer','$campaign','$geoId',SHA2(CONCAT('disjoint receipt:',n),256),
                    '$digest','pending',1.5,'$signature',1 FROM geo_receipt_sequence");

            $store = new DestinationStore(new Connection($db));
            $destination = (int) $store->create($user, GoogleAdsDestination::TYPE, 'Search',
                ['customer_id' => $customer, 'conversion_action' => '987654'], $credentials, $now)['destination_id'];
            self::assertTrue($store->authorise($user, $destination, $refresh, $now));
            $controller = new DestinationsController($db, $user, null, $google->bids());
            $request = ['campaign_id' => $campaign, 'report' => $report];
            $held = $controller->googleAdsGeoBids($destination, $request, true)['data'];
            self::assertTrue($held['verification_pending']);
            self::assertSame([], $held['changes']);
            self::assertSame(['pending_verification'], array_column($held['left_alone'], 'why'));
            self::assertSame(self::RECEIPT_COUNT, self::countReceipts('pending'));

            $google->criteria[$geoId] = ['id' => '2', 'negative' => false, 'modifier' => 1.5];
            $recovered = $controller->googleAdsGeoBids($destination, $request, true)['data'];
            self::assertFalse($recovered['verification_pending']);
            self::assertSame([], $recovered['changes']);
            self::assertSame(['already_applied'], array_column($recovered['left_alone'], 'why'));
            self::assertSame(0, self::countReceipts('pending'));
            self::assertSame(2 * self::RECEIPT_COUNT, self::countReceipts('applied'));
            self::assertSame([], $google->mutates);
        } finally {
            foreach (['202_google_ads_geo_receipts', '202_dataengine', '202_conversion_logs', '202_destinations',
                '202_ppc_accounts', '202_users_pref', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id=$user");
            }
            self::q("DELETE FROM 202_locations_region WHERE region_id=$user");
            self::q("DELETE FROM 202_locations_country WHERE country_id=$user");
            self::q('DROP TEMPORARY TABLE IF EXISTS geo_receipt_sequence');
            ini_set('memory_limit', $previousLimit);
        }
    }

    private static function countReceipts(string $status): int
    {
        $result = self::requireScratch()->query('SELECT COUNT(*) FROM 202_google_ads_geo_receipts WHERE user_id='
            . self::USER . ' AND status=' . self::str($status));

        return (int) $result->fetch_row()[0];
    }

    private static function sequence(): void
    {
        self::q('CREATE TEMPORARY TABLE geo_receipt_sequence (n INT NOT NULL PRIMARY KEY)');
        $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
            UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        self::q("INSERT INTO geo_receipt_sequence
            SELECT a.d + 10*b.d + 100*c.d + 1000*d.d + 10000*e.d
            FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d CROSS JOIN $digits e WHERE e.d < 5");
    }
}
