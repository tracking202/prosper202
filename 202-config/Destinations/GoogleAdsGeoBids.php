<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\AdPlatforms\AdPlatformUnavailable;

/**
 * Geo Confidence's calls, written to one Google Ads campaign: a location
 * bid adjustment for each location judged scale or pull, and an excluded
 * location for each judged exclude. Locations judged keep or too early are
 * not touched.
 *
 * plan() reads the campaign and its locations from Google, finds each
 * judged location's Google location (geo_target_constant) by its name and
 * country, and decides each one's change. It never widens where the
 * campaign shows:
 *
 *  - a bid is changed on a location the campaign targets, or set on one
 *    inside a location it targets (a state of a targeted country). One the
 *    campaign does not reach is left alone: adding it would make the
 *    campaign show there, and on a campaign that targets everywhere it
 *    would narrow it to that one place;
 *  - an exclusion is added only where it removes part of the campaign's
 *    reach, never a location the campaign targets itself or one that holds,
 *    or could hold, a targeted location, which would stop the campaign
 *    there; a campaign that also targets a radius or a location group takes
 *    no exclusion;
 *  - no bid is set inside a location the campaign excludes;
 *  - on a campaign bid by Smart Bidding (target CPA or ROAS, maximise
 *    conversions or conversion value), or by a strategy Google does not
 *    name, location bid adjustments are not written; exclusions still are;
 *  - only Search, Display and Shopping campaigns are changed.
 *
 * A location whose Google location cannot be named with certainty (no
 * match, or several) is left alone with the reason. The plan carries a
 * fingerprint of its operations and before-and-after changes. The caller
 * compares that fingerprint before applying the preview.
 *
 * apply() sends every operation as one atomic mutate (all or none), then
 * reads the campaign back: what is reported done is what Google shows.
 *
 * @phpstan-import-type Claim from GoogleAdsGeoReceipts
 * @phpstan-import-type Receipt from GoogleAdsGeoReceipts
 * @phpstan-import-type PendingTarget from GoogleAdsGeoReceipts
 * @phpstan-import-type EvidenceSet from GoogleAdsGeoReceipts
 * @phpstan-type Judged array{location: string, name: string, country_code: ?string, region_name: ?string, class: string, bid_adjustment: float, ambiguous?: bool, evidence?: string, observations?: list<string>}
 * @phpstan-type Place Found
 * @phpstan-type Found array{resource: string, id: string, name: string, canonical: string, country_code: string, type: string}
 * @phpstan-type Change array{location: string, class: string, action: string, google_location: array{id: string, name: string}, from: ?float, to: ?float, via: ?string}
 * @phpstan-type LeftAlone array{location: string, class: string, reason: string, why: string}
 * @phpstan-type Unplaced array{why: string, reason: string}
 */
final class GoogleAdsGeoBids
{
    /** Campaigns whose location bids and exclusions are changed. */
    public const CHANNELS = ['SEARCH', 'DISPLAY', 'SHOPPING'];
    /** Bid strategies under which Google does not use location bid adjustments. */
    public const SMART_BIDDING = ['TARGET_CPA', 'TARGET_ROAS', 'MAXIMIZE_CONVERSIONS', 'MAXIMIZE_CONVERSION_VALUE'];
    /** Google's range for a location's bid modifier (-90% to +900%). */
    public const MIN_MODIFIER = 0.1;
    public const MAX_MODIFIER = 10.0;
    /** Locations to change in one apply; more is refused, never cut. */
    public const MAX_CHANGES = 1000;
    /** Campaigns listed; more is said. */
    public const MAX_CAMPAIGNS = 1000;
    /** Names looked up in one search. */
    private const LOOKUP_BATCH = 100;
    public const LEVELS = ['country', 'region', 'city'];
    private const LEVEL_RANK = ['country' => 0, 'region' => 1, 'city' => 3];
    /**
     * How broad a Google location type is, for telling which targets cannot
     * lie inside a place of a level (0 country, 1 region, 3 city); a type
     * not listed may lie inside anything.
     */
    private const TYPE_RANK = ['Country' => 0, 'State' => 1, 'Province' => 1, 'Region' => 1, 'Territory' => 1, 'Prefecture' => 1,
        'Autonomous Community' => 1, 'Governorate' => 1, 'Union Territory' => 1, 'Canton' => 1, 'Emirate' => 1, 'Oblast' => 1, 'City' => 3];

    public function __construct(private readonly GoogleAdsApi $api)
    {
    }

    /**
     * The account's campaigns that are not removed, by name, with whether
     * location bids would be written to each.
     *
     * @param array<string, mixed> $credentials
     * @return array{campaigns: list<array{id: string, name: string, status: string, channel: string, bidding_strategy_type: string, location_bids: bool, note: ?string}>, notes: list<string>}
     * @throws DestinationInputException when Google refused
     * @throws AdPlatformUnavailable when Google could not be asked
     */
    public function campaigns(#[\SensitiveParameter] array $credentials, string $customerId, ?string $loginCustomerId): array
    {
        $token = $this->token($credentials);
        $read = $this->search($customerId, $loginCustomerId, 'SELECT campaign.id, campaign.name, campaign.status,'
            . ' campaign.advertising_channel_type, campaign.bidding_strategy_type FROM campaign'
            . " WHERE campaign.status IN ('ENABLED', 'PAUSED') ORDER BY campaign.name LIMIT " . (self::MAX_CAMPAIGNS + 1), $credentials, $token, 'list the campaigns of ' . GoogleAdsAccounts::dashed($customerId));
        $notes = [];
        if (count($read['rows']) > self::MAX_CAMPAIGNS || $read['more']) {
            $notes[] = 'The account has more than ' . self::MAX_CAMPAIGNS . ' campaigns; the first ' . self::MAX_CAMPAIGNS . ' by name are listed. Give a campaign\'s ID to use another.';
        }
        $out = [];
        foreach (array_slice($read['rows'], 0, self::MAX_CAMPAIGNS) as $row) {
            $campaign = self::campaignOf($row);
            if ($campaign !== null) {
                $out[] = $campaign;
            }
        }

        return ['campaigns' => $out, 'notes' => $notes];
    }

    /**
     * What applying the judged locations to the campaign would change.
     * `operations` go to Google. `plan` fingerprints them and the changes shown.
     *
     * @param array<string, mixed> $credentials
     * @param list<Judged> $rows the judged, placed locations of one level
     * @param list<Receipt|PendingTarget> $receipts
     * @param (callable(list<PendingTarget>): EvidenceSet)|null $readEvidence
     * @return array{claims: list<Claim>, confirmed: list<PendingTarget>, verification_pending: bool, campaign: array<string, mixed>, changes: list<Change>, left_alone: list<LeftAlone>, warnings: list<string>, operations: list<array<string, mixed>>, plan: string}
     * @throws DestinationInputException when the campaign cannot take the changes, or Google refused
     * @throws AdPlatformUnavailable when Google could not be asked
     */
    public function plan(
        #[\SensitiveParameter] array $credentials,
        string $customerId,
        ?string $loginCustomerId,
        string $campaignId,
        string $level,
        array $rows,
        array $receipts = [],
        string $reportEvidence = '',
        ?callable $readEvidence = null,
    ): array {
        if (!in_array($level, self::LEVELS, true)) {
            throw new \InvalidArgumentException('level is country, region or city');
        }
        $campaignId = self::campaignId($campaignId);
        $token = $this->token($credentials);
        $campaign = $this->campaign($credentials, $customerId, $loginCustomerId, $campaignId, $token);
        if (!in_array($campaign['channel'], self::CHANNELS, true)) {
            throw new DestinationInputException('campaign_id', 'Campaign ' . $campaign['name'] . ' is a ' . self::words($campaign['channel'])
                . ' campaign: location bids and exclusions are written only to Search, Display and Shopping campaigns. Nothing was changed.');
        }
        $targets = $this->targets($credentials, $customerId, $loginCustomerId, $campaignId, $token);

        $consumed = [];
        $consumedObservations = [];
        $consumedFromReport = [];
        $confirmed = [];
        $pending = false;
        foreach ($receipts as $receipt) {
            if (($receipt['status'] ?? 'pending') === 'pending') {
                $own = $targets['by_resource']['geoTargetConstants/' . $receipt['geo_id']] ?? null;
                if (!self::isShown($own, $receipt['target'], $receipt['criterion'], $receipt['signature'])) {
                    $pending = true;
                    continue;
                }
                $confirmed[] = [
                    'geo_id' => $receipt['geo_id'],
                    'target' => $receipt['target'],
                    'criterion' => $receipt['criterion'],
                    'signature' => $receipt['signature'],
                ];
            }
            if (isset($receipt['evidence'], $receipt['report_evidence'])) {
                $consumed[$receipt['geo_id']][$receipt['evidence']] = true;
                $consumedObservations[$receipt['evidence']] = true;
                if ($receipt['report_evidence'] === $reportEvidence) {
                    $consumedFromReport[$receipt['geo_id']] = true;
                }
            }
        }
        if ($readEvidence !== null) {
            $evidence = $readEvidence($confirmed);
            $consumedObservations = $evidence['observations'];
            $consumedFromReport = $evidence['report_locations'];
        }

        $acting = array_filter($rows, static fn (array $r): bool => $r['class'] === 'exclude'
            || (($r['class'] === 'scale' || $r['class'] === 'pull') && $r['bid_adjustment'] != 0.0));
        if (count($acting) > self::MAX_CHANGES) {
            throw new DestinationInputException('report', count($acting) . ' locations are judged scale, pull back or exclude; at most '
                . self::MAX_CHANGES . ' are written at once. Narrow the report (a coarser level or a filter).');
        }
        $smart = !self::adjustsBids($campaign['bidding_strategy_type']);
        // Names with the same lookup key can resolve to the same Google location.
        // Include their observations even if the current report calls one of them Keep.
        $key = static fn (array $row): string => strtoupper($row['country_code'] ?? '') . "\0"
            . ($level === 'country' ? '' : trim($row['name']));
        $wanted = array_fill_keys(array_map($key, $acting), true);
        $relevant = array_filter($rows, static fn (array $row): bool => isset($wanted[$key($row)]));
        $places = $this->places($credentials, $customerId, $loginCustomerId, $level, $relevant, $token, $targets['descriptions']);
        $evidenceByPlace = [];
        $actionsByPlace = [];
        $adjustmentsByPlace = [];
        foreach ($places as $index => $place) {
            if (isset($place['why'])) {
                continue;
            }
            foreach ($rows[$index]['observations'] ?? [$rows[$index]['evidence'] ?? ''] as $observed) {
                $evidenceByPlace[$place['id']][$observed] = true;
            }
            if (isset($acting[$index]) && !($rows[$index]['ambiguous'] ?? false)) {
                $actionsByPlace[$place['id']][$rows[$index]['class']] = true;
                $adjustment = $rows[$index]['bid_adjustment'];
                if (!isset($adjustmentsByPlace[$place['id']]) || abs($adjustment) < abs($adjustmentsByPlace[$place['id']])) {
                    $adjustmentsByPlace[$place['id']] = $adjustment;
                }
            }
        }

        $changes = [];
        $leftAlone = [];
        $operations = [];
        $claims = [];
        $startingCriteria = [];
        $taken = [];
        $bidTargets = array_values(array_filter($targets['positive'], static fn (array $target): bool => $target['modifier'] !== null));
        $campaignResource = 'customers/' . $customerId . '/campaigns/' . $campaignId;
        foreach ($acting as $i => $row) {
            $alone = static function (string $why, string $reason) use (&$leftAlone, $row): void {
                $leftAlone[] = ['location' => $row['location'], 'class' => $row['class'], 'reason' => $reason, 'why' => $why];
            };
            $exclude = $row['class'] === 'exclude';
            if (!$exclude && $smart) {
                $alone('smart_bidding', self::strategyKnown($campaign['bidding_strategy_type'])
                    ? 'The campaign is bid by ' . self::words($campaign['bidding_strategy_type']) . ', which sets its own bid in each location and does not use location bid adjustments.'
                    : 'Google Ads did not say how the campaign is bid, so no location bid adjustment is written to it.');
                continue;
            }
            if (($row['ambiguous'] ?? false) === true) {
                $alone('ambiguous', 'Its clicks name a city with no region in a country that has regions, so they may be from several places of that name.');
                continue;
            }
            $place = $places[$i];
            if (isset($place['why'])) {
                $alone($place['why'], $place['reason']);
                continue;
            }
            if (isset($taken[$place['resource']])) {
                $alone('duplicate', 'It is the same Google Ads location as ' . $taken[$place['resource']] . ', changed above.');
                continue;
            }
            $google = ['id' => $place['id'], 'name' => $place['canonical']];
            $own = $targets['by_resource'][$place['resource']] ?? null;
            if ($pending) {
                $alone('pending_verification', 'Google Ads did not confirm an earlier attempt in this campaign. Preview again to check it before sending any more changes.');
                continue;
            }
            if (count($actionsByPlace[$place['id']] ?? []) > 1) {
                $alone('ambiguous', 'Report rows for this Google Ads location call for conflicting actions.');
                continue;
            }
            $observations = $row['observations'] ?? [$row['evidence'] ?? ''];
            $used = isset($row['observations']) ? $consumedObservations : ($consumed[$place['id']] ?? []);
            if (isset($consumedFromReport[$place['id']]) || array_diff_key(array_fill_keys($observations, true), $used) === []) {
                $alone('already_applied', 'Google Ads has already received and confirmed the recommendation from these report observations.');
                continue;
            }
            $unclaimed = array_diff_key($evidenceByPlace[$place['id']], $used);
            ksort($unclaimed, SORT_STRING);
            $claim = static function (?float $start, ?float $target) use (&$claims, $place, $own, $unclaimed, $reportEvidence): void {
                $signature = self::placeSignature($place);
                foreach (array_keys($unclaimed) as $observed) {
                    $claims[] = ['geo_id' => $place['id'], 'evidence' => (string) $observed, 'report_evidence' => $reportEvidence,
                        'start' => $start, 'target' => $target, 'criterion' => $own['resource'] ?? null,
                        'signature' => $signature];
                }
            };
            if ($exclude) {
                if ($own !== null && $own['negative']) {
                    $alone('unchanged', 'It is already excluded from the campaign.');
                    continue;
                }
                if ($own !== null) {
                    $alone('targeted', 'The campaign targets it by name, so excluding it would stop the campaign there: remove it from the campaign\'s locations in Google Ads if that is what you want.');
                    continue;
                }
                if ($targets['other'] !== []) {
                    $alone('other_targeting', 'The campaign also targets ' . ($targets['other'][0] === 'PROXIMITY' ? 'a radius' : 'a location group')
                        . ', which cannot be placed against this location, so excluding it could stop the campaign there. Exclude it in Google Ads if that is what you want.');
                    continue;
                }
                $inside = array_values(array_filter($targets['positive'], static fn (array $t): bool => self::within($place, $t['place'])));
                if ($inside !== []) {
                    $alone('targeted', 'The campaign targets ' . $inside[0]['place']['canonical'] . ' inside it, so excluding it would stop the campaign there.');
                    continue;
                }
                $unplaced = self::unplaceable($targets['positive'], $place, $level);
                if ($unplaced !== null) {
                    $alone('targeted', 'The campaign targets ' . $unplaced['place']['canonical'] . ', which Google\'s location names do not place inside or outside it, so excluding it could stop the campaign there.');
                    continue;
                }
                if ($targets['positive'] !== [] && self::container($targets['positive'], $place, $level) === null) {
                    $alone('outside', 'The campaign has no verified broader target that covers this location.');
                    continue;
                }
                $taken[$place['resource']] = $row['location'];
                $changes[] = ['location' => $row['location'], 'class' => $row['class'], 'action' => 'exclude', 'google_location' => $google, 'from' => null, 'to' => null, 'via' => null];
                $operations[] = ['create' => ['campaign' => $campaignResource, 'location' => ['geoTargetConstant' => $place['resource']], 'negative' => true]];
                $claim(null, null);
                continue;
            }
            if ($own !== null && $own['negative']) {
                $alone('excluded', 'The campaign excludes it, so it has no bid to change.');
                continue;
            }
            $excludedBy = array_values(array_filter($targets['negative'], static fn (array $t): bool => self::within($t['place'], $place)));
            if ($excludedBy !== []) {
                $alone('excluded', 'It lies inside ' . $excludedBy[0]['place']['canonical'] . ', which the campaign excludes, so it has no bid to change.');
                continue;
            }
            if (self::unplaceable($targets['negative'], $place, $level) !== null || $targets['other_negative']) {
                $alone('ambiguous_basis', 'A campaign exclusion cannot be placed against this location, so one effective starting bid cannot be verified.');
                continue;
            }
            $sameName = array_filter($targets['positive'], static fn (array $target): bool => $target['place']['resource'] !== $place['resource']
                && self::within($place, $target['place']) && self::within($target['place'], $place));
            if ($sameName !== []) {
                $alone('ambiguous_basis', 'A different Google Ads location has the same name and geography path. It does not establish a broader target for this location.');
                continue;
            }
            $container = self::container($targets['positive'], $place, $level);
            if ($own === null && $container === null) {
                $alone('outside', $targets['positive'] === []
                    ? 'The campaign targets every location, so adding this one with a bid would narrow the campaign to it. Add the countries you show in to the campaign in Google Ads first.'
                    : 'The campaign has no verified broader target that covers it. Adding it could make the campaign show in a new location.');
                continue;
            }

            $overlap = self::unplaceable($bidTargets, $place, $level);
            $inside = array_filter($bidTargets, static fn (array $target): bool => $target['place']['resource'] !== $place['resource']
                && self::within($place, $target['place']));
            $ancestors = array_values(array_filter($bidTargets, static fn (array $target): bool => $target['place']['resource'] !== $place['resource']
                && self::within($target['place'], $place)));
            $unknownAncestor = array_filter($ancestors, static fn (array $target): bool => !self::isBroaderTarget($target, $place, $level));
            $inherited = self::container($ancestors, $place, $level);
            $competing = $own === null || $own['modifier'] === null
                ? array_filter($ancestors, static fn (array $target): bool => $inherited !== null
                    && $inherited['place']['resource'] !== $target['place']['resource']
                    && (!self::within($target['place'], $inherited['place']) || self::within($inherited['place'], $target['place'])))
                : [];
            if ($targets['other'] !== [] || $overlap !== null || $inside !== [] || $unknownAncestor !== [] || $competing !== []) {
                $alone('ambiguous_basis', 'Overlapping location targets, a radius or a location group prevent verifying one effective starting bid for this location.');
                continue;
            }

            $start = $own['modifier'] ?? $inherited['modifier'] ?? 1.0;
            $modifier = round($start * (1.0 + $adjustmentsByPlace[$place['id']]), 2);
            if (!self::validModifier($start) || !self::validModifier($modifier)) {
                $alone('out_of_range', 'The effective starting bid and the resulting bid must both be in Google Ads’s range of -90% to +900%.');
                continue;
            }
            if (abs($start - $modifier) < 0.0000001) {
                $alone('unchanged', 'After rounding, its effective bid adjustment is already ' . self::percent($modifier - 1.0) . '.');
                continue;
            }

            $taken[$place['resource']] = $row['location'];
            $claim($start, $modifier);
            $startingCriteria[] = [$own['resource'] ?? null, $own['modifier'] ?? null, $inherited['place']['resource'] ?? null, $container['place']['resource'] ?? null];
            $changes[] = ['location' => $row['location'], 'class' => $row['class'], 'action' => $own === null ? 'add_bid' : 'set_bid',
                'google_location' => $google, 'from' => round($start - 1.0, 4), 'to' => round($modifier - 1.0, 4),
                'via' => ($own['modifier'] ?? null) === null ? ($inherited['place']['canonical'] ?? ($own === null ? $container['place']['canonical'] ?? null : null)) : null];
            $operations[] = $own === null
                ? ['create' => ['campaign' => $campaignResource, 'location' => ['geoTargetConstant' => $place['resource']], 'bidModifier' => $modifier]]
                : ['update' => ['resourceName' => $own['resource'], 'bidModifier' => $modifier], 'updateMask' => 'bidModifier'];
        }

        $warnings = $pending ? ['A prior write in this campaign is awaiting Google Ads verification. No new changes will be sent until its result can be read back.'] : [];
        if ($campaign['status'] !== 'ENABLED') {
            $warnings[] = 'The campaign is ' . strtolower($campaign['status']) . ': the changes take effect when it runs.';
        }
        if ($smart && array_filter($acting, static fn (array $r): bool => $r['class'] !== 'exclude') !== []) {
            $warnings[] = (self::strategyKnown($campaign['bidding_strategy_type']) ? 'The campaign is bid by ' . self::words($campaign['bidding_strategy_type'])
                : 'Google Ads did not say how the campaign is bid') . ', so no bid adjustment is written; only exclusions are.';
        }

        return [
            'campaign' => $campaign,
            'changes' => $changes,
            'left_alone' => $leftAlone,
            'warnings' => $warnings,
            'operations' => $operations,
            'claims' => $claims,
            'confirmed' => $confirmed,
            'verification_pending' => $pending,
            'plan' => self::fingerprint($customerId, [$campaignId, $campaign['name'], $campaign['status'], $campaign['channel'], $campaign['bidding_strategy_type']],
                $operations, $changes, $claims, $startingCriteria, $targets['scope']),
        ];
    }

    /**
     * Google's own check of the operations, writing nothing (validateOnly).
     * `accepted` is null when Google could not be asked.
     *
     * @param array<string, mixed> $credentials
     * @param list<array<string, mixed>> $operations
     * @return array{accepted: ?bool, message: ?string}
     */
    public function check(#[\SensitiveParameter] array $credentials, string $customerId, ?string $loginCustomerId, array $operations): array
    {
        if ($operations === []) {
            return ['accepted' => true, 'message' => null];
        }
        $token = $this->api->accessToken($credentials);
        if ($token['error'] !== null) {
            return ['accepted' => null, 'message' => $token['error']];
        }
        $sent = $this->mutate($credentials, $customerId, $loginCustomerId, $operations, $token['token'], true);
        if ($sent['error'] === null) {
            return ['accepted' => true, 'message' => null];
        }

        return ['accepted' => self::refusal($sent['status']) ? false : null, 'message' => $sent['error']];
    }

    /**
     * Write the plan's operations, then read the campaign back. Answers the
     * changes Google shows done; throws when it shows none or only some.
     *
     * @param array<string, mixed> $credentials
     * @param array{changes: list<Change>, operations: list<array<string, mixed>>, claims: list<Claim>} $plan as plan() made it
     * @return list<Change>
     * @throws DestinationInputException when Google refused the changes and none was made
     * @throws AdPlatformUnavailable when Google could not be asked, or what it did cannot be shown
     */
    public function apply(#[\SensitiveParameter] array $credentials, string $customerId, ?string $loginCustomerId, string $campaignId, array $plan): array
    {
        $campaignId = self::campaignId($campaignId);
        if ($plan['operations'] === []) {
            return [];
        }
        $token = $this->token($credentials);
        $sent = $this->mutate($credentials, $customerId, $loginCustomerId, $plan['operations'], $token, false);
        if (!$sent['sent']) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREACHABLE,
                'The request was not sent to Google Ads. ' . ($sent['error'] ?? 'Preview again after the connection recovers.'));
        }

        $preview = 'Preview again to read back the attempt. Further writes are held until Google confirms it.';
        try {
            $now = $this->targets($credentials, $customerId, $loginCustomerId, $campaignId, $token);
        } catch (DestinationInputException | AdPlatformUnavailable $e) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNCONFIRMED, ($sent['error'] === null
                ? 'Google Ads took the changes'
                : 'Google Ads did not confirm the changes (' . $sent['error'] . ')')
                . ', and reading the campaign back failed (' . $e->getMessage() . '): they may have been made. ' . $preview);
        }
        $done = [];
        $missing = [];
        $expected = array_column($plan['claims'], null, 'geo_id');
        foreach ($plan['changes'] as $change) {
            $resource = 'geoTargetConstants/' . $change['google_location']['id'];
            $own = $now['by_resource'][$resource] ?? null;
            $claim = $expected[$change['google_location']['id']];
            if (self::isShown($own, $claim['target'], $claim['criterion'], $claim['signature'])) {
                $done[] = $change;
            } else {
                $missing[] = $change['location'];
            }
        }
        if ($missing === []) {
            return $done;
        }
        // One atomic mutate that Google answered as refused (or held back by its rate limit),
        // and the campaign shows none of it: nothing was made. No answer, or Google's own
        // failure, says nothing about a write still in flight, so that stays unconfirmed (CLAUDE.md #13).
        if ($done === [] && $sent['error'] !== null && (self::refusal($sent['status']) || $sent['status'] === 429)) {
            if (self::refusal($sent['status'])) {
                throw new DestinationInputException('google_ads', 'Google Ads refused the changes, and none was made: ' . $sent['error']);
            }

            throw new AdPlatformUnavailable($sent['status'] === 429 ? AdPlatformUnavailable::RATE_LIMITED : AdPlatformUnavailable::UNREACHABLE,
                'The changes were not made: ' . $sent['error'] . '. Nothing in the campaign changed, so applying again is safe.');
        }

        throw new AdPlatformUnavailable(
            AdPlatformUnavailable::UNCONFIRMED,
            ($sent['error'] === null ? 'Google Ads took the changes' : 'Google Ads did not confirm the changes (' . $sent['error'] . ')')
                . ', but the campaign does not show ' . count($missing) . ' of the ' . count($plan['changes']) . ' as made ('
                . implode('; ', array_slice($missing, 0, 5)) . (count($missing) > 5 ? '; …' : '') . '). ' . $preview,
            ['made' => count($done), 'not_shown' => count($missing)]
        );
    }

    private static function validModifier(float $modifier): bool
    {
        return is_finite($modifier) && $modifier >= self::MIN_MODIFIER && $modifier <= self::MAX_MODIFIER;
    }

    /** @param array{resource: string, negative: bool, modifier: ?float, signature: string}|null $own */
    private static function isShown(?array $own, ?float $target, ?string $criterion, ?string $signature): bool
    {
        return $own !== null && $signature === $own['signature'] && ($criterion === null || $criterion === $own['resource']) && ($target === null
            ? $own['negative']
            : !$own['negative'] && $own['modifier'] !== null && abs($own['modifier'] - $target) < 0.0000001);
    }

    /**
     * @param list<string> $campaignState
     * @param list<array<string, mixed>> $operations
     * @param list<Change> $changes
     * @param list<Claim> $claims
     * @param list<list<string|float|null>> $startingCriteria
     */
    private static function fingerprint(string $customerId, array $campaignState, array $operations, array $changes, array $claims, array $startingCriteria, string $scope): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
        $preview = hash_init('sha256');
        hash_update($preview, json_encode([$customerId, $campaignState, $operations, $changes, $startingCriteria, $scope], $flags));
        foreach ($claims as $claim) {
            hash_update($preview, json_encode($claim, $flags));
        }

        return substr(hash_final($preview), 0, 16);
    }

    /** +25%, -30%. */
    public static function percent(float $adjustment): string
    {
        $whole = (int) round(abs($adjustment) * 100);

        return ($adjustment > 0 ? '+' : ($adjustment < 0 ? '-' : '')) . $whole . '%';
    }

    /**
     * A string as a GAQL literal; null for one no quoting can carry (both
     * quotes, a backslash or a control character), which is then not looked up.
     */
    public static function literal(string $text): ?string
    {
        if ($text === '' || str_contains($text, '\\') || preg_match('/[\x00-\x1f\x7f]/', $text) === 1) {
            return null;
        }
        if (!str_contains($text, '"')) {
            return '"' . $text . '"';
        }

        return str_contains($text, "'") ? null : "'" . $text . "'";
    }

    /**
     * Whether $inner lies inside $outer (or is it): Google's canonical name
     * lists a location and each place it is part of, so $outer's whole name
     * ends $inner's, part for part, in the same country.
     *
     * @param Place $outer
     * @param Place $inner
     */
    public static function within(array $outer, array $inner): bool
    {
        if ($outer['country_code'] !== $inner['country_code']) {
            return false;
        }
        $o = self::parts($outer['canonical']);
        $in = self::parts($inner['canonical']);

        return count($o) <= count($in) && array_slice($in, count($in) - count($o)) === $o;
    }

    /**
     * The campaign's targeted location $place lies strictly inside, the
     * nearest one when several hold it.
     *
     * @param list<array{place: Place, modifier: ?float, type: string}> $positive
     * @param Place $place
     * @return array{place: Place, modifier: ?float, type: string}|null
     */
    private static function container(array $positive, array $place, string $level): ?array
    {
        $best = null;
        foreach ($positive as $target) {
            if (self::isBroaderTarget($target, $place, $level)
                && ($best === null || count(self::parts($target['place']['canonical'])) > count(self::parts($best['place']['canonical'])))) {
                $best = $target;
            }
        }

        return $best;
    }

    /**
     * Canonical names can be shared by different Google locations. A target
     * proves reach only when its type and strictly shorter path both place
     * the proposed location inside it.
     *
     * @param array{place: Place, type: string} $target
     * @param Place $place
     */
    private static function isBroaderTarget(array $target, array $place, string $level): bool
    {
        return $target['place']['resource'] !== $place['resource']
            && (self::TYPE_RANK[$target['type']] ?? PHP_INT_MAX) < self::LEVEL_RANK[$level]
            && count(self::parts($target['place']['canonical'])) < count(self::parts($place['canonical']))
            && self::within($target['place'], $place);
    }

    /**
     * A targeted location that could lie inside $place although its name
     * does not say so (a postal code names no city, a county is not named
     * by the city that holds it), so an exclusion of $place could cut it.
     * A target of a level no narrower than $place's cannot lie inside it,
     * nor can one whose name places it under a different parent.
     *
     * @param list<array{place: Place, modifier: ?float, type: string}> $positive
     * @param Place $place
     * @return array{place: Place, modifier: ?float, type: string}|null
     */
    private static function unplaceable(array $positive, array $place, string $level): ?array
    {
        $rank = self::LEVEL_RANK[$level];
        // A target inside $place names, above itself, the chain $place's own name gives, as far as its name goes.
        $chain = array_reverse(self::parts($place['canonical']));
        foreach ($positive as $target) {
            $existing = $target['place'];
            if ($existing['country_code'] !== $place['country_code'] || self::within($existing, $place) || self::within($place, $existing)) {
                continue;
            }
            $path = self::parts($existing['canonical']);
            $targetRank = self::TYPE_RANK[$target['type']] ?? PHP_INT_MAX;
            // A country-level city path may be legitimate, but it does not prove a regional mismatch.
            if (($targetRank === 3 && count($path) === 2 && ($rank === 1 || ($rank === 3 && $path[0] === $place['name'])))
                || ($rank === 3 && count($chain) === 2 && ($targetRank === 1 || ($targetRank === 3 && $path[0] === $place['name'])))) {
                return $target;
            }
            if ($targetRank <= $rank) {
                continue;
            }
            $theirs = array_reverse(array_slice($path, 1));
            $n = min(count($chain), count($theirs));
            if (array_slice($chain, 0, $n) === array_slice($theirs, 0, $n)) {
                return $target;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function parts(string $canonical): array
    {
        return array_map('trim', explode(',', $canonical));
    }

    /**
     * Each judged location's Google location, or why it has none, by the
     * row's index.
     *
     * @param array<int, Judged> $rows
     * @param array<string, Found> $descriptions
     * @return array<int, Place|Unplaced>
     */
    private function places(array $credentials, string $customerId, ?string $loginCustomerId, string $level, array $rows, string $token, array $descriptions): array
    {
        $out = [];
        $wanted = [];
        foreach ($rows as $i => $row) {
            $code = is_string($row['country_code']) ? strtoupper($row['country_code']) : '';
            if (preg_match('/\A[A-Z]{2}\z/D', $code) !== 1) {
                $out[$i] = ['why' => 'not_found', 'reason' => 'It has no country code Google Ads knows.'];
                continue;
            }
            $name = trim($row['name']);
            if ($level !== 'country' && self::literal($name) === null) {
                $out[$i] = ['why' => 'not_found', 'reason' => 'Its name cannot be looked up in Google Ads.'];
                continue;
            }
            $wanted[$code][$level === 'country' ? $code : $name][] = $i;
        }
        if ($level === 'country') {
            foreach (array_chunk(array_keys($wanted), self::LOOKUP_BATCH) as $codes) {
                $found = $this->constants($credentials, $customerId, $loginCustomerId, "geo_target_constant.target_type = 'Country' AND geo_target_constant.country_code IN ("
                    . implode(', ', array_map(static fn (string $c): string => "'" . $c . "'", $codes)) . ')', $token, $descriptions);
                foreach ($codes as $code) {
                    $matches = array_values(array_filter($found, static fn (array $p): bool => $p['country_code'] === $code && count(self::parts($p['canonical'])) === 1));
                    foreach ($wanted[$code][$code] as $i) {
                        $out[$i] = match (count($matches)) {
                            1 => $matches[0],
                            0 => ['why' => 'not_found', 'reason' => 'Google Ads has no country with the code ' . $code . '.'],
                            default => ['why' => 'ambiguous', 'reason' => 'Google Ads has more than one country with the code ' . $code . '.'],
                        };
                    }
                }
            }
            ksort($out);

            return $out;
        }
        foreach ($wanted as $code => $names) {
            foreach (array_chunk(array_keys($names), self::LOOKUP_BATCH) as $batch) {
                $batch = array_map('strval', $batch);
                $found = $this->constants($credentials, $customerId, $loginCustomerId, "geo_target_constant.country_code = '" . $code . "' AND geo_target_constant.name IN ("
                    . implode(', ', array_map(static fn (string $n): string => (string) self::literal($n), $batch)) . ')', $token, $descriptions);
                foreach ($batch as $name) {
                    foreach ($names[$name] as $i) {
                        $out[$i] = self::pick($level, $rows[$i], $name, $code, $found);
                    }
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The one Google location a region or city names, or why there is none.
     *
     * @param Judged $row
     * @param list<Found> $found
     * @return Place|Unplaced
     */
    private static function pick(string $level, array $row, string $name, string $code, array $found): array
    {
        $region = is_string($row['region_name']) && trim($row['region_name']) !== '' ? trim($row['region_name']) : null;
        $matches = [];
        foreach ($found as $place) {
            $parts = self::parts($place['canonical']);
            if ($place['country_code'] !== $code || $parts[0] !== $name) {
                continue;
            }
            if ($level === 'region' && count($parts) === 2 && (self::TYPE_RANK[$place['type']] ?? null) === self::LEVEL_RANK['region']) {
                $matches[] = $place;
            }
            if ($level === 'city' && $place['type'] === 'City' && (($region === null && count($parts) === 2) || (count($parts) === 3 && ($region === null || $parts[1] === $region)))) {
                $matches[] = $place;
            }
        }
        if (count($matches) === 1) {
            return $matches[0];
        }
        $what = $level === 'region' ? 'region' : 'city';
        if ($matches === []) {
            return ['why' => 'not_found', 'reason' => 'Google Ads has no ' . $what . ' named ' . $name . ($level === 'city' && $region !== null ? ' in ' . $region : '')
                . ' in ' . $code . '; set it by hand in Google Ads.'];
        }

        return ['why' => 'ambiguous', 'reason' => 'Google Ads has ' . count($matches) . ' places that could be ' . $name . ' in ' . $code . ' ('
            . implode('; ', array_map(static fn (array $p): string => $p['canonical'], array_slice($matches, 0, 3)))
            . '), so none was picked; set it by hand in Google Ads.'];
    }

    /** @param Place $place */
    private static function placeSignature(array $place): string
    {
        return hash('sha256', json_encode($place, JSON_THROW_ON_ERROR));
    }

    /**
     * Google locations a GAQL condition names; with $enabledOnly, only those
     * Google still offers (a new target is never one being retired).
     *
     * @param array<string, Found> $descriptions
     * @return list<Found>
     */
    private function constants(array $credentials, string $customerId, ?string $loginCustomerId, string $where, string $token, array &$descriptions, bool $enabledOnly = true): array
    {
        $read = $this->search($customerId, $loginCustomerId, 'SELECT geo_target_constant.resource_name, geo_target_constant.id, geo_target_constant.name,'
            . ' geo_target_constant.canonical_name, geo_target_constant.country_code, geo_target_constant.target_type FROM geo_target_constant'
            . ' WHERE ' . ($enabledOnly ? "geo_target_constant.status = 'ENABLED' AND " : '') . $where, $credentials, $token, 'look up locations');
        if ($read['more']) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered a location lookup in more than one page, which is not read in part. Narrow the report.');
        }
        $out = [];
        foreach ($read['rows'] as $row) {
            $place = self::placeOf($row['geoTargetConstant'] ?? null);
            if ($place === null) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads returned an incomplete or contradictory location identity.');
            }
            $resource = $place['resource'];
            if (isset($descriptions[$resource]) && $descriptions[$resource] !== $place) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads returned conflicting descriptions of the same location.');
            }
            $descriptions[$resource] = $place;
            $out[$resource] = $place;
        }

        return array_values($out);
    }

    /**
     * @return Found|null
     */
    private static function placeOf(mixed $c): ?array
    {
        if (!is_array($c)) {
            return null;
        }
        $resource = $c['resourceName'] ?? null;
        $canonical = $c['canonicalName'] ?? null;
        $id = $c['id'] ?? null;
        $name = $c['name'] ?? null;
        $type = $c['targetType'] ?? null;
        $code = $c['countryCode'] ?? null;
        if (!is_string($resource) || preg_match('/\AgeoTargetConstants\/([1-9][0-9]{0,18})\z/D', $resource, $m) !== 1
            || (!(is_string($id) || is_int($id)) || (string) $id !== $m[1])
            || !is_string($canonical) || !is_string($name) || trim($name) === '' || !is_string($type) || trim($type) === ''
            || !is_string($code) || preg_match('/\A[A-Z]{2}\z/D', $code) !== 1) {
            return null;
        }

        $parts = self::parts($canonical);
        $depth = count($parts);
        $rank = self::TYPE_RANK[$type] ?? null;
        if (in_array('', $parts, true) || $parts[0] !== trim($name)
            || ($rank === 0 && $depth !== 1) || ($rank === 1 && $depth !== 2) || ($rank === 3 && $depth < 2)
            || ($rank === null && $depth < 2)) {
            return null;
        }

        return [
            'resource' => $resource,
            'id' => $m[1],
            'name' => $name,
            'canonical' => $canonical,
            'country_code' => $code,
            'type' => $type,
        ];
    }

    /**
     * The campaign's location criteria: each by its Google location, and
     * the targeted (not excluded) ones with their place.
     *
     * `other` lists the types of targeted radii and location groups.
     *
     * @return array{scope: string, other_negative: bool, by_resource: array<string, array{resource: string, negative: bool, modifier: ?float, signature: string}>, descriptions: array<string, Found>, positive: list<array{place: Place, modifier: ?float, type: string}>, negative: list<array{place: Place, modifier: ?float, type: string}>, other: list<string>}
     */
    private function targets(array $credentials, string $customerId, ?string $loginCustomerId, string $campaignId, string $token): array
    {
        $read = $this->search($customerId, $loginCustomerId, 'SELECT campaign_criterion.resource_name, campaign_criterion.type, campaign_criterion.negative,'
            . ' campaign_criterion.bid_modifier, campaign_criterion.location.geo_target_constant FROM campaign_criterion'
            . " WHERE campaign.id = " . $campaignId . " AND campaign_criterion.type IN ('LOCATION', 'PROXIMITY', 'LOCATION_GROUP') AND campaign_criterion.status != 'REMOVED'", $credentials, $token, 'read the campaign\'s locations');
        if ($read['more']) {
            throw new DestinationInputException('campaign_id', 'The campaign has more locations than Google Ads answers in one page; change it in Google Ads.');
        }
        $byResource = [];
        $criterionNames = [];
        $other = [];
        $otherNegative = false;
        $scope = 'customers/' . $customerId . '/campaignCriteria/' . $campaignId . '~';
        foreach ($read['rows'] as $row) {
            $criterion = is_array($row['campaignCriterion'] ?? null) ? $row['campaignCriterion'] : [];
            $resource = $criterion['resourceName'] ?? null;
            $type = $criterion['type'] ?? null;
            if (!is_string($resource) || !str_starts_with($resource, $scope)
                || preg_match('/\A[1-9][0-9]{0,18}\z/D', substr($resource, strlen($scope))) !== 1) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered a criterion outside the requested customer and campaign, or without a valid criterion ID.');
            }
            if (isset($criterionNames[$resource])) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads returned the same campaign criterion more than once.');
            }
            $criterionNames[$resource] = [$type, ($criterion['negative'] ?? false) === true];
            if (array_key_exists('negative', $criterion) && !is_bool($criterion['negative'])) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered a campaign criterion with an unreadable exclusion setting.');
            }
            if ($type !== 'LOCATION') {
                if (!in_array($type, ['PROXIMITY', 'LOCATION_GROUP'], true)) {
                    throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered a campaign criterion that is not a location, radius or location group, which is not what was asked.');
                }
                // A radius or location group reaches places no location name can be compared with: only one marked negative is known not to.
                if (($criterion['negative'] ?? false) !== true) {
                    $other[] = $type;
                } else {
                    $otherNegative = true;
                }
                continue;
            }
            $geo = $criterion['location']['geoTargetConstant'] ?? null;
            if (!is_string($geo) || preg_match('/\AgeoTargetConstants\/[1-9][0-9]{0,18}\z/D', $geo) !== 1) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered a campaign location without its location, which is not what its API documents.');
            }
            $modifier = null;
            if (array_key_exists('bidModifier', $criterion)) {
                $value = $criterion['bidModifier'];
                if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
                    throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered a campaign location with an unreadable bid modifier.');
                }
                $modifier = (float) $value;
            }
            if (isset($byResource[$geo])) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered more than one criterion for a campaign location.');
            }
            $byResource[$geo] = [
                'resource' => $resource,
                'negative' => ($criterion['negative'] ?? false) === true,
                'modifier' => $modifier,
            ];
        }
        $described = [];
        $descriptions = [];
        $wanted = array_keys($byResource);
        foreach (array_chunk($wanted, self::LOOKUP_BATCH) as $batch) {
            foreach ($this->constants($credentials, $customerId, $loginCustomerId, 'geo_target_constant.resource_name IN ('
                . implode(', ', array_map(static fn (string $r): string => "'" . $r . "'", $batch)) . ')', $token, $descriptions, false) as $place) {
                if (isset($byResource[$place['resource']])) {
                    $byResource[$place['resource']]['signature'] = self::placeSignature($place);
                    $described[$place['resource']] = ['place' => $place, 'modifier' => $byResource[$place['resource']]['modifier'], 'type' => $place['type']];
                }
            }
        }
        // What lies inside the campaign's reach is decided from every location: one unread would read as reach the campaign lacks, or none at all.
        if (count($described) !== count($wanted)) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads did not describe ' . (count($wanted) - count($described))
                . ' of the campaign\'s ' . count($wanted) . ' locations, so where it shows cannot be told.');
        }
        $parents = $this->campaignParents($credentials, $customerId, $loginCustomerId, $token, $descriptions);
        $positive = [];
        $negative = [];
        foreach ($described as $resource => $target) {
            $place = $target['place'];
            $path = self::parts($place['canonical']);
            $ancestors = count($path) === 1 ? $path : array_slice($path, 1);
            if (!isset($parents[$place['country_code']][implode(',', $ancestors)])) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads did not establish the ancestry of an existing campaign location.');
            }
            $criterionNames[$byResource[$resource]['resource']] = [
                'LOCATION', $byResource[$resource]['negative'], $place['resource'], $place['type'], $place['country_code'], $path,
                $byResource[$resource]['modifier'],
            ];
            if ($byResource[$resource]['negative']) {
                $negative[] = $target;
            } else {
                $positive[] = $target;
            }
        }

        ksort($criterionNames, SORT_STRING);
        $coverage = hash('sha256', json_encode($criterionNames, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return ['by_resource' => $byResource, 'descriptions' => $descriptions, 'positive' => $positive, 'negative' => $negative,
            'other' => $other, 'other_negative' => $otherNegative, 'scope' => $coverage];
    }

    /**
     * Independently corroborate the parent named by each existing criterion.
     * The country is looked up by code, never inferred from a path component.
     *
     * @param array<string, mixed> $credentials
     * @param array<string, Found> $descriptions
     * @return array<string, array<string, true>>
     */
    private function campaignParents(array $credentials, string $customerId, ?string $loginCustomerId, string $token, array &$descriptions): array
    {
        $countryCodes = [];
        $wanted = [];
        foreach ($descriptions as $place) {
            $code = $place['country_code'];
            $countryCodes[$code] = true;
            $path = self::parts($place['canonical']);
            if (count($path) > 2) {
                $name = self::literal($path[1]);
                if ($name === null) {
                    throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads returned an unreadable campaign location parent name.');
                }
                $wanted[$code][$name] = true;
            }
        }

        $roots = [];
        foreach (array_chunk(array_keys($countryCodes), self::LOOKUP_BATCH) as $batch) {
            $condition = "geo_target_constant.target_type = 'Country' AND geo_target_constant.country_code IN ("
                . implode(', ', array_map(static fn (string $code): string => "'" . $code . "'", $batch)) . ')';
            foreach ($this->constants($credentials, $customerId, $loginCustomerId, $condition, $token, $descriptions) as $country) {
                $code = $country['country_code'];
                if ($country['type'] !== 'Country' || !in_array($code, $batch, true) || isset($roots[$code])) {
                    throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads did not uniquely establish the country of an existing campaign location.');
                }
                $roots[$code] = trim($country['canonical']);
            }
        }
        $parents = [];
        foreach ($roots as $code => $root) {
            $parents[$code][$root] = true;
            foreach (array_chunk(array_keys($wanted[$code] ?? []), self::LOOKUP_BATCH) as $batch) {
                $condition = "geo_target_constant.country_code = '" . $code . "' AND geo_target_constant.name IN (" . implode(', ', $batch) . ')';
                foreach ($this->constants($credentials, $customerId, $loginCustomerId, $condition, $token, $descriptions, false) as $parent) {
                    $path = self::parts($parent['canonical']);
                    if ($parent['country_code'] === $code && $path[count($path) - 1] === $root) {
                        $parents[$code][implode(',', $path)] = true;
                    }
                }
            }
        }

        return $parents;
    }

    /** @return array{id: string, name: string, status: string, channel: string, bidding_strategy_type: string, location_bids: bool, note: ?string} */
    private function campaign(array $credentials, string $customerId, ?string $loginCustomerId, string $campaignId, string $token): array
    {
        $read = $this->search($customerId, $loginCustomerId, 'SELECT campaign.resource_name, campaign.id, campaign.name, campaign.status,'
            . ' campaign.advertising_channel_type, campaign.bidding_strategy_type FROM campaign WHERE campaign.id = ' . $campaignId, $credentials, $token, 'read campaign ' . $campaignId);
        if ($read['more'] || count($read['rows']) > 1) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads did not return exactly one complete answer for the requested campaign.');
        }
        if ($read['rows'] === []) {
            throw new DestinationInputException('campaign_id', 'Google Ads account ' . GoogleAdsAccounts::dashed($customerId) . ' has no campaign ' . $campaignId
                . '. List its campaigns with GET /destinations/{id}/google-ads/campaigns.');
        }
        $raw = $read['rows'][0]['campaign'] ?? null;
        $campaign = self::campaignOf($read['rows'][0]);
        if (!is_array($raw) || $campaign === null) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered without a readable campaign identity.');
        }
        if ($campaign['id'] !== $campaignId || ($raw['resourceName'] ?? null) !== 'customers/' . $customerId . '/campaigns/' . $campaignId) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered a different customer or campaign from the one requested.');
        }
        foreach (['name', 'status', 'advertisingChannelType', 'biddingStrategyType'] as $field) {
            if (!is_string($raw[$field] ?? null) || trim($raw[$field]) === '') {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads answered with incomplete campaign details.');
            }
        }
        if ($campaign['status'] === 'REMOVED') {
            throw new DestinationInputException('campaign_id', 'Campaign ' . $campaign['name'] . ' is removed in Google Ads. Nothing was changed.');
        }
        if (!in_array($campaign['status'], ['ENABLED', 'PAUSED'], true)) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads did not report whether the campaign was enabled or paused.');
        }

        return $campaign;
    }

    /** @return array{id: string, name: string, status: string, channel: string, bidding_strategy_type: string, location_bids: bool, note: ?string}|null */
    private static function campaignOf(array $row): ?array
    {
        $c = is_array($row['campaign'] ?? null) ? $row['campaign'] : [];
        $id = is_int($c['id'] ?? null) ? (string) $c['id'] : ($c['id'] ?? null);
        if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,18}\z/D', $id) !== 1) {
            return null;
        }
        $channel = is_string($c['advertisingChannelType'] ?? null) ? $c['advertisingChannelType'] : 'UNKNOWN';
        $strategy = is_string($c['biddingStrategyType'] ?? null) ? $c['biddingStrategyType'] : 'UNKNOWN';
        $note = null;
        if (!in_array($channel, self::CHANNELS, true)) {
            $note = 'A ' . self::words($channel) . ' campaign: location bids and exclusions are written only to Search, Display and Shopping campaigns.';
        } elseif (!self::adjustsBids($strategy)) {
            $note = self::strategyKnown($strategy)
                ? 'Bid by ' . self::words($strategy) . ', which does not use location bid adjustments: only exclusions are written.'
                : 'Google Ads did not say how it is bid: only exclusions are written.';
        }

        return [
            'id' => $id,
            'name' => is_string($c['name'] ?? null) ? trim($c['name']) : '',
            'status' => is_string($c['status'] ?? null) ? $c['status'] : 'UNKNOWN',
            'channel' => $channel,
            'bidding_strategy_type' => $strategy,
            'location_bids' => $note === null,
            'note' => $note,
        ];
    }

    /**
     * @param list<array<string, mixed>> $operations
     * @return array{error: ?string, status: int, sent: bool}
     */
    private function mutate(array $credentials, string $customerId, ?string $loginCustomerId, array $operations, string $token, bool $validateOnly): array
    {
        $sent = $this->api->call('POST', 'customers/' . $customerId . '/campaignCriteria:mutate', json_encode([
            'operations' => $operations,
            'partialFailure' => false,
            'validateOnly' => $validateOnly,
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $credentials, $token, $loginCustomerId);

        return ['error' => $sent['error'], 'status' => $sent['status'], 'sent' => $sent['sent']];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, more: bool}
     * @throws DestinationInputException|AdPlatformUnavailable
     */
    private function search(string $customerId, ?string $loginCustomerId, string $query, array $credentials, string $token, string $what): array
    {
        $read = $this->api->search($customerId, $loginCustomerId, $query, $credentials, $token);
        if ($read['error'] !== null) {
            if (self::refusal($read['status'])) {
                throw new DestinationInputException('google_ads', 'Google Ads did not ' . $what . ': ' . $read['error']);
            }

            $reason = match (true) {
                $read['status'] === 429 => AdPlatformUnavailable::RATE_LIMITED,
                $read['status'] >= 200 && $read['status'] < 300 => AdPlatformUnavailable::UNREADABLE,
                default => AdPlatformUnavailable::UNREACHABLE,
            };
            throw new AdPlatformUnavailable($reason, 'Google Ads did not ' . $what . ': ' . $read['error']);
        }

        return ['rows' => $read['rows'], 'more' => $read['more']];
    }

    private function token(array $credentials): string
    {
        $token = $this->api->accessToken($credentials);
        if ($token['error'] === null) {
            return $token['token'];
        }
        // Not connected, or the grant refused: the operator's to mend. No answer, or Google's own failure: try again.
        if (!$token['retry']) {
            throw new DestinationInputException('google_ads', $token['error']);
        }

        throw new AdPlatformUnavailable($token['status'] === 429 ? AdPlatformUnavailable::RATE_LIMITED : AdPlatformUnavailable::UNREACHABLE, $token['error']);
    }

    /** A 4xx other than the rate limit or a timeout: Google refused the request itself, so asking again changes nothing. */
    private static function refusal(int $status): bool
    {
        return $status >= 400 && $status < 500 && $status !== 429 && $status !== 408;
    }

    /** Whether location bid adjustments are written under $strategy: not under smart bidding, nor a strategy Google did not name. */
    private static function adjustsBids(string $strategy): bool
    {
        return self::strategyKnown($strategy) && !in_array($strategy, self::SMART_BIDDING, true);
    }

    private static function strategyKnown(string $strategy): bool
    {
        return $strategy !== 'UNKNOWN' && $strategy !== 'UNSPECIFIED';
    }

    private static function campaignId(string $id): string
    {
        $id = trim($id);
        if (preg_match('/\A[1-9][0-9]{0,18}\z/D', $id) !== 1) {
            throw new DestinationInputException('campaign_id', 'campaign_id is a Google Ads campaign ID, its digits (GET /destinations/{id}/google-ads/campaigns lists them).');
        }

        return $id;
    }

    /** MAXIMIZE_CONVERSIONS as "maximize conversions". */
    private static function words(string $enum): string
    {
        return strtolower(str_replace('_', ' ', $enum));
    }
}
