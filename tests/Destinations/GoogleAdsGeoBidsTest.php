<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\AdPlatforms\AdPlatformUnavailable;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\GoogleAdsGeoBids;

/**
 * Geo Confidence's calls planned and written against FakeGoogleAds, which
 * keeps a campaign's location criteria and answers this class's searches
 * and mutates through the guarded sender (no network).
 */
final class GoogleAdsGeoBidsTest extends TestCase
{
    private const CUSTOMER = FakeGoogleAds::CUSTOMER;
    private const CAMPAIGN = FakeGoogleAds::CAMPAIGN;

    private FakeGoogleAds $g;

    protected function setUp(): void
    {
        $this->g = new FakeGoogleAds();
    }

    public function testConflictingCityAncestryDoesNotReserveEitherObservation(): void
    {
        $this->g->places[1016367]['name'] = 'Oakville';
        $this->g->places[1016367]['canonical'] = 'Oakville,Texas,United States';
        $rows = [
            self::row('Oakville', 'Oakville', 'US', 'exclude', 0, 'Texas'),
            self::row('Austin', 'Austin', 'US', 'scale', 0.15, 'Texas'),
        ];
        $siblings = $this->plan('city', $rows);
        self::assertCount(2, $siblings['operations']);
        self::assertCount(2, $siblings['claims']);

        $this->g->places[1026339]['canonical'] = 'Austin,Oakville,Texas,United States';
        foreach ([$rows, array_reverse($rows)] as $ordered) {
            $conflict = $this->plan('city', $ordered);
            self::assertSame([], $conflict['changes']);
            self::assertSame([], $conflict['operations']);
            self::assertSame([], $conflict['claims']);
            self::assertSame(['ambiguous_basis', 'ambiguous_basis'], array_column($conflict['left_alone'], 'why'));
        }
        self::assertSame([], $this->g->writes());
    }

    private function bids(): GoogleAdsGeoBids
    {
        return $this->g->bids();
    }

    private static function credentials(): array
    {
        return ['developer_token' => 'devTOKEN_abc123XYZ', 'oauth_client_id' => 'client.apps.googleusercontent.com', 'oauth_client_secret' => 'GOCSPX-secret', 'refresh_token' => '1//0refresh'];
    }

    private static function row(string $location, string $name, ?string $country, string $class, float $bid, ?string $region = null): array
    {
        return ['location' => $location, 'name' => $name, 'country_code' => $country, 'region_name' => $region, 'class' => $class, 'bid_adjustment' => $bid];
    }

    private function plan(string $level, array $rows): array
    {
        return $this->bids()->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, $level, $rows);
    }

    /** @return array<string, string> left alone by location => why */
    private static function why(array $plan): array
    {
        return array_column($plan['left_alone'], 'why', 'location');
    }

    public function testALocationTheReportCannotPlaceAsOneIsLeftAlone(): void
    {
        $plan = $this->plan('region', [
            ['ambiguous' => true] + self::row('California, US', 'California', 'US', 'scale', 0.25),
            ['ambiguous' => false] + self::row('Texas, US', 'Texas', 'US', 'pull', -0.3),
        ]);

        $this->assertSame(['California, US' => 'ambiguous'], self::why($plan));
        $this->assertSame(['Texas, US'], array_column($plan['changes'], 'location'));
        $this->assertCount(1, $plan['operations']);
    }

    public function testABidIsSetInsideATargetedCountryAndChangedWhereTheCampaignAlreadyHasOne(): void
    {
        $this->g->criteria['21176'] = ['id' => '7', 'negative' => false, 'modifier' => 1.1];
        $plan = $this->plan('region', [
            self::row('California, US', 'California', 'US', 'scale', 0.25),
            self::row('Texas, US', 'Texas', 'US', 'pull', -0.3),
            self::row('Ontario, CA', 'Ontario', 'CA', 'scale', 0.4),
            self::row('Illinois, US', 'Illinois', 'US', 'keep', 0.0),
        ]);

        $this->assertSame([
            ['location' => 'California, US', 'class' => 'scale', 'action' => 'add_bid', 'google_location' => ['id' => '21137', 'name' => 'California,United States'], 'from' => 0.0, 'to' => 0.25, 'via' => 'United States'],
            ['location' => 'Texas, US', 'class' => 'pull', 'action' => 'set_bid', 'google_location' => ['id' => '21176', 'name' => 'Texas,United States'], 'from' => 0.1, 'to' => -0.23, 'via' => null],
        ], $plan['changes']);
        // Adding Ontario would make a US campaign show in Canada; keep is not written at all.
        $this->assertSame(['Ontario, CA' => 'outside'], self::why($plan));
        $this->assertSame([
            ['create' => ['campaign' => 'customers/' . self::CUSTOMER . '/campaigns/' . self::CAMPAIGN, 'location' => ['geoTargetConstant' => 'geoTargetConstants/21137'], 'bidModifier' => 1.25]],
            ['update' => ['resourceName' => 'customers/' . self::CUSTOMER . '/campaignCriteria/' . self::CAMPAIGN . '~7', 'bidModifier' => 0.77], 'updateMask' => 'bidModifier'],
        ], $plan['operations']);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $plan['plan']);
        $this->assertSame([], $plan['warnings']);
        $this->assertSame([], $this->g->mutates, 'planning writes nothing');
    }

    public function testACampaignThatTargetsEverywhereGetsNoBidsButTakesExclusions(): void
    {
        $this->g->criteria = [];
        $plan = $this->plan('region', [
            self::row('California, US', 'California', 'US', 'scale', 0.25),
            self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9),
        ]);

        $this->assertSame(['California, US' => 'outside'], self::why($plan));
        $this->assertStringContainsString('targets every location', $plan['left_alone'][0]['reason']);
        $this->assertSame([['create' => ['campaign' => 'customers/' . self::CUSTOMER . '/campaigns/' . self::CAMPAIGN,
            'location' => ['geoTargetConstant' => 'geoTargetConstants/21176'], 'negative' => true]]], $plan['operations']);
        $this->assertSame('exclude', $plan['changes'][0]['action']);
    }

    public function testAnExclusionNeverStopsTheCampaignWhereItTargetsOrReachesOutsideIt(): void
    {
        $this->g->criteria = [
            '2840' => ['id' => '1', 'negative' => false, 'modifier' => null],
            '1026339' => ['id' => '2', 'negative' => false, 'modifier' => 1.2],
            '21147' => ['id' => '3', 'negative' => true, 'modifier' => null],
        ];
        $plan = $this->plan('region', [
            self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9),
            self::row('Illinois, US', 'Illinois', 'US', 'exclude', -0.9),
            self::row('Ontario, CA', 'Ontario', 'CA', 'exclude', -0.9),
            self::row('California, US', 'California', 'US', 'exclude', -0.9),
        ]);

        $this->assertSame(['Texas, US' => 'targeted', 'Illinois, US' => 'unchanged', 'Ontario, CA' => 'outside'], self::why($plan));
        $this->assertStringContainsString('Austin,Texas,United States', $plan['left_alone'][0]['reason']);
        $this->assertSame(['California, US'], array_column($plan['changes'], 'location'));

        // The country holding a targeted city is not excluded either, nor one the campaign names itself.
        $countries = $this->plan('country', [self::row('United States', 'United States', 'US', 'exclude', -0.9)]);
        $this->assertSame(['United States' => 'targeted'], self::why($countries));
        $this->assertSame([], $countries['operations']);
    }

    public function testARadiusOrLocationGroupLeavesExclusionsAlone(): void
    {
        foreach (['PROXIMITY' => 'a radius', 'LOCATION_GROUP' => 'a location group'] as $type => $words) {
            $this->setUp();
            $this->g->criteria = [];
            $this->g->otherCriteria = [['id' => '7', 'type' => $type, 'negative' => false]];
            $plan = $this->plan('region', [self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9)]);
            $this->assertSame(['Texas, US' => 'other_targeting'], self::why($plan));
            $this->assertStringContainsString('also targets ' . $words, $plan['left_alone'][0]['reason']);
            $this->assertSame([], $plan['operations']);
        }

        // One marked negative narrows the campaign and reaches nothing.
        $this->setUp();
        $this->g->otherCriteria = [['id' => '7', 'type' => 'PROXIMITY', 'negative' => true]];
        $this->assertSame([], self::why($this->plan('region', [self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9)])));
        $this->assertStringContainsString("campaign_criterion.type IN ('LOCATION', 'PROXIMITY', 'LOCATION_GROUP')", implode("\n", $this->g->queries));
    }

    public function testATargetWhoseNameDoesNotPlaceItKeepsAnExclusionThatCouldHoldItAway(): void
    {
        $this->g->places['1026481'] = ['name' => 'Dallas', 'canonical' => 'Dallas,Texas,United States', 'country' => 'US', 'type' => 'City', 'status' => 'ENABLED'];
        $this->g->places['9031900'] = ['name' => '75201', 'canonical' => '75201,Texas,United States', 'country' => 'US', 'type' => 'Postal Code', 'status' => 'ENABLED'];
        $this->g->places['9061000'] = ['name' => '62701', 'canonical' => '62701,Illinois,United States', 'country' => 'US', 'type' => 'Postal Code', 'status' => 'ENABLED'];
        $this->g->criteria = [
            '21176' => ['id' => '1', 'negative' => false, 'modifier' => null],
            '9031900' => ['id' => '2', 'negative' => false, 'modifier' => null],
        ];
        $dallas = [self::row('Dallas, Texas, US', 'Dallas', 'US', 'exclude', -0.9, 'Texas')];
        $plan = $this->plan('city', $dallas);
        $this->assertSame(['Dallas, Texas, US' => 'targeted'], self::why($plan));
        $this->assertStringContainsString('75201,Texas,United States', $plan['left_alone'][0]['reason']);

        // A postal code its name places in another state, or another city, is no reason to hold back.
        $this->setUp();
        $this->g->places = (new FakeGoogleAds())->places + ['1026481' => ['name' => 'Dallas', 'canonical' => 'Dallas,Texas,United States', 'country' => 'US', 'type' => 'City', 'status' => 'ENABLED'],
            '9061000' => ['name' => '62701', 'canonical' => '62701,Illinois,United States', 'country' => 'US', 'type' => 'Postal Code', 'status' => 'ENABLED']];
        $this->g->criteria = [
            '21176' => ['id' => '1', 'negative' => false, 'modifier' => null],
            '9061000' => ['id' => '2', 'negative' => false, 'modifier' => null],
            '1026339' => ['id' => '3', 'negative' => false, 'modifier' => null],
        ];
        $this->assertSame(['exclude'], array_column($this->plan('city', $dallas)['changes'], 'action'));
    }

    public function testABidInsideAnExcludedLocationIsLeftAlone(): void
    {
        $this->g->criteria['21176'] = ['id' => '2', 'negative' => true, 'modifier' => null];
        foreach ([false, true] as $hasNewCriterion) {
            if ($hasNewCriterion) {
                $this->g->criteria['1026339'] = ['id' => '3', 'negative' => false, 'modifier' => 1.0];
            }
            $plan = $this->plan('city', [self::row('Austin, Texas, US', 'Austin', 'US', 'scale', 0.25, 'Texas')]);
            $this->assertSame(['Austin, Texas, US' => 'excluded'], self::why($plan));
            $this->assertStringContainsString('inside Texas,United States, which the campaign excludes', $plan['left_alone'][0]['reason']);
            $this->assertSame([], $plan['operations']);
        }
    }

    public function testABidStrategyGoogleDidNotNameTakesOnlyExclusions(): void
    {
        $this->g->campaigns[self::CAMPAIGN]['strategy'] = 'UNKNOWN';
        $plan = $this->plan('region', [self::row('California, US', 'California', 'US', 'scale', 0.25)]);
        $this->assertSame(['California, US' => 'smart_bidding'], self::why($plan));
        $this->assertSame([], $plan['operations']);
        $this->assertSame(['Google Ads did not say how the campaign is bid, so no bid adjustment is written; only exclusions are.'], $plan['warnings']);
    }

    public function testCriteriaThatAreNotAListOfRowsAreUnreadableNotFewerLocations(): void
    {
        foreach ([
            '[]' => 'not its JSON',
            '[{}]' => 'not its JSON',
            '{"results":null}' => 'not a list of rows',
            '{"results":{}}' => 'not a list of rows',
            '{"results":{"a":{"campaignCriterion":{}}}}' => 'not a list of rows',
            '{"results":{"0":{"campaignCriterion":{}}}}' => 'not a list of rows',
            '{"results":"none"}' => 'not a list of rows',
            '{"results":[1]}' => 'not a list of rows',
            '{"results":[null]}' => 'not a list of rows',
            '{"results":[[]]}' => 'not a list of rows',
            '{"results":[[{"campaignCriterion":{}}]]}' => 'not a list of rows',
        ] as $body => $message) {
            $this->g->criteriaBody = $body;
            try {
                $this->plan('region', [self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9)]);
                $this->fail('planned on unreadable criteria: ' . $body);
            } catch (AdPlatformUnavailable $e) {
                $this->assertSame(AdPlatformUnavailable::UNREADABLE, $e->reason);
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->assertSame([], $this->g->mutates);
    }

    public function testOmittedAndEmptyResultsBothDescribeAValidEmptySearch(): void
    {
        foreach (['{}', '{"fieldMask":"campaignCriterion.resourceName"}', '{"results":[]}', '{"results":[],"nextPageToken":""}'] as $body) {
            $this->g->criteriaBody = $body;
            $plan = $this->plan('region', [self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9)]);
            $this->assertSame(['exclude'], array_column($plan['changes'], 'action'), $body);
        }
        $this->assertSame([], $this->g->mutates);
    }

    public function testNonStringPaginationTokensMakeCriteriaUnreadable(): void
    {
        foreach (['null', 'false', '12', '[]', '{}'] as $token) {
            $this->g->criteriaBody = '{"results":[],"nextPageToken":' . $token . '}';
            try {
                $this->plan('region', [self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9)]);
                $this->fail('planned on criteria with invalid pagination metadata: ' . $token);
            } catch (AdPlatformUnavailable $e) {
                $this->assertSame(AdPlatformUnavailable::UNREADABLE, $e->reason);
                $this->assertStringContainsString('pagination token', $e->getMessage());
            }
        }
        $this->assertSame([], $this->g->mutates);
    }

    public function testNonemptyStringPaginationTokenMeansCriteriaAreIncomplete(): void
    {
        foreach (['"next-page"', '"0"'] as $token) {
            $this->g->criteriaBody = '{"results":[],"nextPageToken":' . $token . '}';
            try {
                $this->plan('region', [self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9)]);
                $this->fail('planned on partial criteria with next page: ' . $token);
            } catch (DestinationInputException $e) {
                $this->assertStringContainsString('more locations', $e->getMessage());
            }
        }
        $this->assertSame([], $this->g->mutates);
    }

    public function testSmartBiddingTakesOnlyExclusionsAndSaysSo(): void
    {
        $this->g->campaigns[self::CAMPAIGN]['strategy'] = 'TARGET_ROAS';
        $plan = $this->plan('region', [
            self::row('California, US', 'California', 'US', 'scale', 0.25),
            self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9),
        ]);

        $this->assertSame(['California, US' => 'smart_bidding'], self::why($plan));
        $this->assertSame(['exclude'], array_column($plan['changes'], 'action'));
        $this->assertSame(['The campaign is bid by target roas, so no bid adjustment is written; only exclusions are.'], $plan['warnings']);
    }

    public function testOnlySearchDisplayAndShoppingCampaignsAreChanged(): void
    {
        $this->g->campaigns[self::CAMPAIGN]['channel'] = 'PERFORMANCE_MAX';
        try {
            $this->plan('region', [self::row('California, US', 'California', 'US', 'scale', 0.25)]);
            $this->fail('a Performance Max campaign was planned');
        } catch (DestinationInputException $e) {
            $this->assertSame('campaign_id', $e->field);
            $this->assertStringContainsString('performance max campaign', $e->getMessage());
        }
        $this->g->campaigns[self::CAMPAIGN] = ['name' => 'Old', 'status' => 'REMOVED', 'channel' => 'SEARCH', 'strategy' => 'MANUAL_CPC'];
        $this->expectException(DestinationInputException::class);
        $this->expectExceptionMessage('is removed in Google Ads');
        $this->plan('region', [self::row('California, US', 'California', 'US', 'scale', 0.25)]);
    }

    public function testACityIsPickedOnlyWhenItsRegionNamesOnePlace(): void
    {
        $plan = $this->plan('city', [
            self::row('Springfield, Illinois, US', 'Springfield', 'US', 'scale', 0.2, 'Illinois'),
            self::row('Springfield, US', 'Springfield', 'US', 'scale', 0.2),
            self::row('Austin, Texas, US', 'Austin', 'US', 'pull', -0.2, 'Texas'),
            self::row('Austin, Texas, US (again)', 'Austin', 'US', 'pull', -0.25, 'Texas'),
            self::row('Gotham, US', 'Gotham', 'US', 'scale', 0.3),
            self::row('Nowhere', 'Nowhere', null, 'scale', 0.3),
            self::row('Quote "this" \'one\'', 'Quote "this" \'one\'', 'US', 'scale', 0.3),
        ]);

        $this->assertSame(['1016367', '1026339'], array_column(array_column($plan['changes'], 'google_location'), 'id'));
        $this->assertSame([
            'Springfield, US' => 'ambiguous',
            'Austin, Texas, US (again)' => 'duplicate',
            'Gotham, US' => 'not_found',
            'Nowhere' => 'not_found',
            'Quote "this" \'one\'' => 'not_found',
        ], self::why($plan));
        $this->assertStringContainsString('Springfield,Illinois,United States; Springfield,Missouri,United States', self::reason($plan, 'Springfield, US'));
        $this->assertSame('It has no country code Google Ads knows.', self::reason($plan, 'Nowhere'));
        $this->assertSame('Its name cannot be looked up in Google Ads.', self::reason($plan, 'Quote "this" \'one\''));
    }

    public function testASecondReportNameCannotApplyAgainToTheSameGoogleLocation(): void
    {
        $rows = [
            ['evidence' => str_repeat('a', 64)] + self::row('Austin, Texas, US', 'Austin', 'US', 'pull', -0.2, 'Texas'),
            ['evidence' => str_repeat('b', 64)] + self::row('Austin, US', 'Austin', 'US', 'keep', 0.0, 'Texas'),
        ];
        $bids = $this->bids();
        $reportEvidence = str_repeat('c', 64);
        $plan = $bids->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, 'city', $rows, [], $reportEvidence);
        self::assertCount(1, $plan['changes']);
        self::assertSame(array_column($rows, 'evidence'), array_column($plan['claims'], 'evidence'));
        $bids->apply(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, $plan);
        $receipts = array_map(static fn (array $claim): array => $claim + ['status' => 'applied'], $plan['claims']);

        // New observations elsewhere can reclassify a row without changing its own evidence.
        $rows[1]['class'] = 'pull';
        $rows[1]['bid_adjustment'] = -0.25;
        $changedReport = str_repeat('d', 64);
        $again = $bids->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, 'city', array_reverse($rows), $receipts, $changedReport);
        self::assertSame([], $again['operations']);
        self::assertSame(['Austin, US' => 'already_applied', 'Austin, Texas, US' => 'already_applied'], self::why($again));
        self::assertCount(1, $this->g->writes());

        $rows[1]['evidence'] = str_repeat('e', 64);
        $fresh = $bids->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, 'city', $rows, $receipts, str_repeat('f', 64));
        self::assertCount(1, $fresh['operations']);
        self::assertSame([$rows[1]['evidence']], array_column($fresh['claims'], 'evidence'));
    }

    public function testConflictingAliasesCannotClaimTheLocation(): void
    {
        $plan = $this->plan('region', [
            self::row('California, US', 'California', 'US', 'pull', -0.3),
            self::row('California (alternate)', 'California', 'US', 'exclude', -0.9),
        ]);
        self::assertSame([], $plan['operations']);
        self::assertSame([], $plan['claims']);
        self::assertSame(['California, US' => 'ambiguous', 'California (alternate)' => 'ambiguous'], self::why($plan));
    }

    private static function reason(array $plan, string $location): string
    {
        return (string) array_column($plan['left_alone'], 'reason', 'location')[$location];
    }

    public function testRelativeIncreaseNeverRoundsPastTheApprovedAdjustment(): void
    {
        foreach ([[0.15, 0.10, 0.16], [0.20, 0.10, 0.22], [0.11, 0.50, 0.16], [0.29, 0.10, 0.31]] as [$start, $adjustment, $expected]) {
            $this->g->criteria['21176'] = ['id' => '7', 'negative' => false, 'modifier' => $start];
            $plan = $this->plan('region', [self::row('Texas, US', 'Texas', 'US', 'scale', $adjustment)]);
            self::assertSame($expected, $plan['operations'][0]['update']['bidModifier']);
            self::assertEqualsWithDelta($expected, 1.0 + $plan['changes'][0]['to'], 1e-9);
            $bids = $this->bids();
            $check = $bids->check(self::credentials(), self::CUSTOMER, null, $plan['operations']);
            self::assertTrue($check['accepted']);
            self::assertSame($plan['changes'], $bids->apply(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, $plan));
            self::assertSame($expected, $this->g->criteria['21176']['modifier']);
        }
    }

    public function testInheritedModifiersAndGooglesRange(): void
    {
        $this->g->criteria['2840']['modifier'] = 1.1;
        $this->g->criteria['21137'] = ['id' => '8', 'negative' => true, 'modifier' => null];
        $plan = $this->plan('region', [
            self::row('Texas, US', 'Texas', 'US', 'pull', -0.3),
            self::row('California, US', 'California', 'US', 'scale', 0.25),
            self::row('Illinois, US', 'Illinois', 'US', 'scale', 9.5),
        ]);

        $this->assertSame(['California, US' => 'excluded', 'Illinois, US' => 'out_of_range'], self::why($plan));
        $this->assertSame('add_bid', $plan['changes'][0]['action']);
        $this->assertSame(0.1, $plan['changes'][0]['from']);
        $this->assertSame(0.77, $plan['operations'][0]['create']['bidModifier']);

        // An existing location with no explicit modifier inherits too.
        $this->g->criteria['21176'] = ['id' => '7', 'negative' => false, 'modifier' => null];
        $row = self::row('Texas, US', 'Texas', 'US', 'pull', -0.3);
        $plan = $this->plan('region', [$row]);
        $this->assertSame('set_bid', $plan['changes'][0]['action']);
        $this->assertSame('United States', $plan['changes'][0]['via']);
        $this->assertSame(0.77, $plan['operations'][0]['update']['bidModifier']);

        $this->g->criteria['21176']['modifier'] = 0.1;
        $plan = $this->plan('region', [$row]);
        $this->assertSame(['Texas, US' => 'out_of_range'], self::why($plan));
        $this->assertSame([], $plan['operations']);

        $this->g->criteria['21176']['modifier'] = 11.0;
        $plan = $this->plan('region', [$row]);
        $this->assertSame(['Texas, US' => 'out_of_range'], self::why($plan));
        $this->assertSame([], $plan['operations']);

        $this->g->criteria['21176']['modifier'] = 1.0;
        $plan = $this->plan('region', [self::row('Texas, US', 'Texas', 'US', 'pull', -0.001)]);
        $this->assertSame(['Texas, US' => 'unchanged'], self::why($plan));
    }

    public function testABidWithAnAmbiguousEffectiveBasisIsLeftAlone(): void
    {
        $this->g->criteria['21176'] = ['id' => '7', 'negative' => false, 'modifier' => 1.1];
        $this->g->criteria['1026339'] = ['id' => '8', 'negative' => false, 'modifier' => 1.2];
        $row = self::row('Texas, US', 'Texas', 'US', 'pull', -0.3);
        $plan = $this->plan('region', [$row]);
        $this->assertSame(['Texas, US' => 'ambiguous_basis'], self::why($plan));
        $this->assertSame([], $plan['operations']);

        unset($this->g->criteria['1026339']);
        $this->g->otherCriteria = [['id' => '9', 'type' => 'PROXIMITY', 'negative' => false]];
        $plan = $this->plan('region', [$row]);
        $this->assertSame(['Texas, US' => 'ambiguous_basis'], self::why($plan));
        $this->assertSame([], $plan['operations']);
    }

    public function testAParentMustBeBroaderInBothNameAndTargetType(): void
    {
        $row = self::row('Springfield, Illinois, US', 'Springfield', 'US', 'scale', 0.2, 'Illinois');
        $this->g->criteria = ['9061234' => ['id' => '7', 'negative' => false, 'modifier' => null]];
        $plan = $this->plan('city', [$row]);
        self::assertSame(['Springfield, Illinois, US' => 'ambiguous_basis'], self::why($plan));
        self::assertSame([], $plan['operations']);
        self::assertSame([], $plan['claims']);

        // The path alone does not make a neighborhood a city’s ancestor.
        $this->g->places['9061234']['name'] = 'Illinois';
        $this->g->places['9061234']['canonical'] = 'Illinois,United States';
        $plan = $this->plan('city', [$row]);
        self::assertSame(['Springfield, Illinois, US' => 'ambiguous'], self::why($plan));
        self::assertSame([], $plan['operations']);

        $this->g->places['9061234']['name'] = 'Springfield';
        $this->g->places['9061234']['canonical'] = 'Springfield,Illinois,United States';
        $this->g->criteria = ['21147' => ['id' => '8', 'negative' => false, 'modifier' => 1.1]];
        $plan = $this->plan('city', [$row]);
        self::assertSame('add_bid', $plan['changes'][0]['action']);
        self::assertSame(1.32, $plan['operations'][0]['create']['bidModifier']);

        $this->g->criteria = ['21155' => ['id' => '9', 'negative' => false, 'modifier' => 1.1]];
        $plan = $this->plan('city', [$row]);
        self::assertSame(['Springfield, Illinois, US' => 'outside'], self::why($plan));

        $this->g->criteria = ['1016367' => ['id' => '10', 'negative' => false, 'modifier' => 1.1]];
        $plan = $this->plan('city', [$row]);
        self::assertSame('set_bid', $plan['changes'][0]['action']);
        self::assertSame(1.32, $plan['operations'][0]['update']['bidModifier']);

        // A shorter name of an incompatible type cannot supply the implicit starting bid either.
        $this->g->criteria['1016367']['modifier'] = null;
        $this->g->criteria['9061234'] = ['id' => '11', 'negative' => false, 'modifier' => 1.1];
        $plan = $this->plan('city', [$row]);
        self::assertSame(['Springfield, Illinois, US' => 'ambiguous_basis'], self::why($plan));
        self::assertSame([], $plan['operations']);
    }

    public function testTheCampaignsReachIsReadFromEveryTargetOrNotAtAll(): void
    {
        $this->g->criteria['424242'] = ['id' => '5', 'negative' => false, 'modifier' => null];
        try {
            $this->plan('region', [self::row('California, US', 'California', 'US', 'scale', 0.25)]);
            $this->fail('planned without knowing one targeted location');
        } catch (AdPlatformUnavailable $e) {
            $this->assertSame(AdPlatformUnavailable::UNREADABLE, $e->reason);
        }

        // A target Google is retiring still counts as reach.
        $this->g->places['424242'] = ['name' => 'Old County', 'canonical' => 'Old County,California,United States', 'country' => 'US', 'type' => 'County', 'status' => 'REMOVAL_PLANNED'];
        $this->g->criteria = ['424242' => ['id' => '5', 'negative' => false, 'modifier' => null]];
        $plan = $this->plan('region', [self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9)]);
        $this->assertSame(['Texas, US' => 'outside'], self::why($plan));
    }

    public function testApplyWritesOneAtomicMutateAndAnswersWhatTheCampaignShows(): void
    {
        $this->g->criteria['21176'] = ['id' => '7', 'negative' => false, 'modifier' => 1.1];
        $bids = $this->bids();
        $plan = $bids->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, 'region', [
            self::row('California, US', 'California', 'US', 'scale', 0.25),
            self::row('Texas, US', 'Texas', 'US', 'pull', -0.3),
        ]);
        $this->assertSame(['accepted' => true, 'message' => null], $bids->check(self::credentials(), self::CUSTOMER, null, $plan['operations']));
        $this->assertTrue($this->g->mutates[0]['validateOnly']);
        $this->assertSame(1.1, $this->g->criteria['21176']['modifier'], 'the check wrote nothing');
        $this->assertArrayNotHasKey('21137', $this->g->criteria);

        $applied = $bids->apply(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, $plan);

        $this->assertSame($plan['changes'], $applied);
        $this->assertCount(2, $this->g->mutates);
        $this->assertFalse($this->g->mutates[1]['partialFailure']);
        $this->assertFalse($this->g->mutates[1]['validateOnly']);
        $this->assertSame($plan['operations'], $this->g->mutates[1]['operations']);
        $this->assertSame(1.25, $this->g->criteria['21137']['modifier']);
        $this->assertSame(0.77, $this->g->criteria['21176']['modifier']);

        // The receipts consume the underlying evidence even though applying it again would produce new targets.
        $again = $bids->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, 'region', [
            self::row('California, US', 'California', 'US', 'scale', 0.25),
            self::row('Texas, US', 'Texas', 'US', 'pull', -0.3),
        ], array_map(static fn (array $claim): array => [
            'geo_id' => $claim['geo_id'], 'evidence' => $claim['evidence'], 'report_evidence' => $claim['report_evidence'], 'target' => $claim['target'], 'status' => 'applied',
        ], $plan['claims']));
        $this->assertSame([], $again['operations']);
        $this->assertNotSame($plan['plan'], $again['plan']);
    }

    public function testAWriteGoogleRefusedIsAnInputErrorAndNothingWasMade(): void
    {
        $this->g->mutateAnswer = ['status' => 400, 'body' => (string) json_encode(['error' => ['code' => 400, 'message' => 'Request contains an invalid argument.', 'status' => 'INVALID_ARGUMENT',
            'details' => [['@type' => 'type.googleapis.com/google.ads.googleads.v26.errors.GoogleAdsFailure', 'errors' => [['errorCode' => ['criterionError' => 'CANNOT_TARGET_AND_EXCLUDE'], 'message' => 'Cannot both target and exclude.']]]]]])];
        $bids = $this->bids();
        $plan = $bids->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, 'region', [self::row('California, US', 'California', 'US', 'scale', 0.25)]);

        try {
            $bids->apply(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, $plan);
            $this->fail('a refused write was answered');
        } catch (DestinationInputException $e) {
            $this->assertSame('google_ads', $e->field);
            $this->assertStringContainsString('none was made', $e->getMessage());
            $this->assertStringContainsString('Cannot both target and exclude', $e->getMessage());
        }
        $this->assertArrayNotHasKey('21137', $this->g->criteria);

        $this->g->checkAnswer = $this->g->mutateAnswer;
        $this->assertFalse($bids->check(self::credentials(), self::CUSTOMER, null, $plan['operations'])['accepted']);
    }

    public function testAWriteWithNoAnswerIsDoneWhenTheCampaignShowsItAndUnconfirmedWhenItDoesNot(): void
    {
        $rows = [self::row('California, US', 'California', 'US', 'scale', 0.25), self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9)];
        $this->g->mutateAnswer = ['status' => 0, 'error' => 'Operation timed out after 15000 milliseconds', 'apply' => true];
        $bids = $this->bids();
        $plan = $bids->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, 'region', $rows);
        $this->assertSame($plan['changes'], $bids->apply(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, $plan));

        // No answer and nothing shows: the write may still land, so it is never answered as not made.
        $this->setUp();
        $this->g->mutateAnswer = ['status' => 0, 'error' => 'Operation timed out after 15000 milliseconds', 'apply' => false];
        $this->assertUnconfirmed($rows, 'does not show 2 of the 2', 'Google Ads did not confirm the changes');

        // Google's own failure says nothing about the write either.
        $this->setUp();
        $this->g->mutateAnswer = ['status' => 503, 'body' => '{"error":{"code":503,"message":"The service is currently unavailable.","status":"UNAVAILABLE"}}', 'apply' => false];
        $this->assertUnconfirmed($rows, 'does not show 2 of the 2', 'Google Ads did not confirm the changes');

        // A timeout from whatever stood between does not show the write was refused.
        $this->setUp();
        $this->g->mutateAnswer = ['status' => 408, 'body' => '{"error":{"code":408,"message":"Request timed out."}}', 'apply' => false];
        $this->assertUnconfirmed($rows, 'does not show 2 of the 2', 'Google Ads did not confirm the changes');

        // The rate limit held it back: nothing was made, and asking again is safe.
        $this->setUp();
        $this->g->mutateAnswer = ['status' => 429, 'body' => '{"error":{"code":429,"message":"Resource has been exhausted","status":"RESOURCE_EXHAUSTED"}}', 'apply' => false];
        $bids = $this->bids();
        $plan = $bids->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, 'region', $rows);
        try {
            $bids->apply(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, $plan);
            $this->fail('a rate-limited write was answered');
        } catch (AdPlatformUnavailable $e) {
            $this->assertSame(AdPlatformUnavailable::RATE_LIMITED, $e->reason);
            $this->assertStringContainsString('applying again is safe', $e->getMessage());
        }
    }

    public function testAWriteTheCampaignShowsOnlyPartOfIsUnconfirmedWithWhatIsMissing(): void
    {
        $rows = [self::row('California, US', 'California', 'US', 'scale', 0.25), self::row('Texas, US', 'Texas', 'US', 'exclude', -0.9)];
        $this->g->afterMutate = function (): void {
            $this->g->criteria = array_diff_key($this->g->criteria, ['21176' => true]);
        };
        $e = $this->assertUnconfirmed($rows, 'does not show 1 of the 2 as made (Texas, US)', 'Google Ads took the changes');
        $this->assertSame(['made' => 1, 'not_shown' => 1], $e->context);
    }

    public function testAWriteWhoseReadBackFailsIsUnconfirmed(): void
    {
        $this->g->readBackFails = true;
        $this->assertUnconfirmed([self::row('California, US', 'California', 'US', 'scale', 0.25)], 'reading the campaign back failed', 'Google Ads took the changes');
    }

    private function assertUnconfirmed(array $rows, string $says, string $opens): AdPlatformUnavailable
    {
        $bids = $this->bids();
        $plan = $bids->plan(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, 'region', $rows);
        try {
            $bids->apply(self::credentials(), self::CUSTOMER, null, self::CAMPAIGN, $plan);
        } catch (AdPlatformUnavailable $e) {
            $this->assertSame(AdPlatformUnavailable::UNCONFIRMED, $e->reason, $e->getMessage());
            $this->assertStringContainsString($says, $e->getMessage());
            $this->assertStringStartsWith($opens, $e->getMessage());
            $this->assertStringContainsString('Preview again', $e->getMessage());

            return $e;
        }
        $this->fail('an unconfirmed write was answered as done');
    }

    public function testATokenGoogleCouldNotMintIsRetryableAndARevokedGrantIsTheOperators(): void
    {
        $this->g->tokenAnswer = ['status' => 0, 'body' => '', 'error' => 'Could not resolve host'];
        try {
            $this->plan('region', [self::row('California, US', 'California', 'US', 'scale', 0.25)]);
            $this->fail('planned without a token');
        } catch (AdPlatformUnavailable $e) {
            $this->assertSame(AdPlatformUnavailable::UNREACHABLE, $e->reason);
        }

        $this->g->tokenAnswer = ['status' => 400, 'body' => '{"error":"invalid_grant","error_description":"Token has been expired or revoked."}'];
        $this->expectException(DestinationInputException::class);
        $this->expectExceptionMessage('connect Google Ads again');
        $this->plan('region', [self::row('California, US', 'California', 'US', 'scale', 0.25)]);
    }

    public function testTheCampaignsListSaysWhereLocationBidsAreNotWritten(): void
    {
        $this->g->campaigns += [
            '9002' => ['name' => 'Shopping ROAS', 'status' => 'PAUSED', 'channel' => 'SHOPPING', 'strategy' => 'TARGET_ROAS'],
            '9003' => ['name' => 'Video', 'status' => 'ENABLED', 'channel' => 'VIDEO', 'strategy' => 'TARGET_CPM'],
        ];
        $listed = $this->bids()->campaigns(self::credentials(), self::CUSTOMER, null);

        $this->assertSame([true, false, false], array_column($listed['campaigns'], 'location_bids'));
        $this->assertSame([null, 'Bid by target roas, which does not use location bid adjustments: only exclusions are written.',
            'A video campaign: location bids and exclusions are written only to Search, Display and Shopping campaigns.'], array_column($listed['campaigns'], 'note'));
        $this->assertStringContainsString("campaign.status IN ('ENABLED', 'PAUSED')", $this->g->queries[0]);
    }

    public function testLiteralsQuoteWhatGaqlCanCarryAndRefuseTheRest(): void
    {
        $this->assertSame('"Saint John\'s"', GoogleAdsGeoBids::literal('Saint John\'s'));
        $this->assertSame('\'The "Hub"\'', GoogleAdsGeoBids::literal('The "Hub"'));
        $this->assertNull(GoogleAdsGeoBids::literal('Both "quotes" \'here\''));
        $this->assertNull(GoogleAdsGeoBids::literal('back\\slash'));
        $this->assertNull(GoogleAdsGeoBids::literal("new\nline"));
        $this->assertNull(GoogleAdsGeoBids::literal(''));
    }

    public function testWithinComparesWholeNamePartsInOneCountry(): void
    {
        $place = static fn (string $canonical, string $country): array => ['resource' => 'r', 'id' => '1', 'name' => '', 'canonical' => $canonical, 'country_code' => $country];

        $this->assertTrue(GoogleAdsGeoBids::within($place('Texas,United States', 'US'), $place('Austin,Texas,United States', 'US')));
        $this->assertTrue(GoogleAdsGeoBids::within($place('United States', 'US'), $place('United States', 'US')));
        $this->assertFalse(GoogleAdsGeoBids::within($place('Austin,Texas,United States', 'US'), $place('Texas,United States', 'US')));
        $this->assertFalse(GoogleAdsGeoBids::within($place('Kansas,United States', 'US'), $place('Arkansas,United States', 'US')));
        $this->assertFalse(GoogleAdsGeoBids::within($place('Georgia', 'GE'), $place('Atlanta,Georgia', 'US')));
        $this->assertSame('+25%', GoogleAdsGeoBids::percent(0.25));
        $this->assertSame('-30%', GoogleAdsGeoBids::percent(-0.3));
    }
}
