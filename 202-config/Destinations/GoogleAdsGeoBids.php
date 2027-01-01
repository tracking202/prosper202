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
 * @phpstan-type Coverage array{ancestors: list<Found>, region: ?Found}
 * @phpstan-type ParentIndex array<string, array<string, array<string, Found>>>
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
     * @return array{campaigns: list<array{id: string, name: string, status: string, channel: string, bidding_strategy_type: string, location_bids: bool, note: ?string}>, notes: list<string>, truncated: bool}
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
        $truncated = count($read['rows']) > self::MAX_CAMPAIGNS || $read['more'];
        if ($truncated) {
            $notes[] = 'The account has more than ' . self::MAX_CAMPAIGNS . ' campaigns; the first ' . self::MAX_CAMPAIGNS . ' by name are listed. Give a campaign\'s ID to use another.';
        }
        $out = [];
        foreach (array_slice($read['rows'], 0, self::MAX_CAMPAIGNS) as $row) {
            $campaign = self::campaignOf($row);
            if ($campaign !== null) {
                $out[] = $campaign;
            }
        }

        return ['campaigns' => $out, 'notes' => $notes, 'truncated' => $truncated];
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
        $coverage = $targets['coverage'];
        $places = $this->places($credentials, $customerId, $loginCustomerId, $level, $relevant, $token, $targets['descriptions'], $targets['parents'], $coverage);
        $proposedScope = [];
        $evidenceByPlace = [];
        $actionsByPlace = [];
        $adjustmentsByPlace = [];
        foreach ($places as $index => $place) {
            if (isset($place['why'])) {
                continue;
            }
            $resource = $place['resource'];
            $proposedScope[$resource] = self::coverageIdentity($coverage[$resource]);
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

        // A report has one geographic level. Two proposed peers that
        // contain one another cannot be treated as independent changes.
        // Index canonical paths so this check scales with path depth.
        $paths = [];
        foreach ($acting as $index => $row) {
            $place = $places[$index] ?? null;
            if (isset($place['resource']) && !($row['ambiguous'] ?? false)) {
                $path = $place['country_code'] . ':' . implode(',', self::parts($place['canonical']));
                $paths[$path][$place['resource']] = true;
            }
        }
        $overlapping = [];
        foreach ($paths as $path => $resources) {
            [$country, $suffix] = explode(':', $path, 2);
            while (($comma = strpos($suffix, ',')) !== false) {
                $suffix = substr($suffix, $comma + 1);
                $outer = $paths[$country . ':' . $suffix] ?? [];
                if ($outer !== []) {
                    $overlapping += $outer + $resources;
                }
            }
            if (count($resources) > 1) {
                $overlapping += $resources;
            }
        }
        unset($paths);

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
            if (isset($overlapping[$place['resource']])) {
                $alone('ambiguous_basis', 'Google Ads returned overlapping locations at the same report level. Review their geographic coverage before changing either.');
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
            $signature = self::placeSignature($place, $coverage[$place['resource']]);
            $claim = static function (?float $start, ?float $target) use (&$claims, $place, $signature, $own, $unclaimed, $reportEvidence): void {
                foreach (array_keys($unclaimed) as $observed) {
                    $claims[] = ['geo_id' => $place['id'], 'evidence' => (string) $observed, 'report_evidence' => $reportEvidence,
                        'start' => $start, 'target' => $target, 'criterion' => $own['resource'] ?? null,
                        'signature' => $signature];
                }
            };
            if ($own !== null && $own['negative']) {
                $alone($exclude ? 'unchanged' : 'excluded', $exclude
                    ? 'It is already excluded from the campaign.'
                    : 'The campaign excludes it, so it has no bid to change.');
                continue;
            }
            $excludedBy = self::container($targets['negative'], $place, $level, $coverage);
            if ($excludedBy !== null) {
                $alone($exclude ? 'unchanged' : 'excluded', 'It lies inside ' . $excludedBy['place']['canonical'] . ', which the campaign excludes'
                    . ($exclude ? '. A separate exclusion would persist after that broader exclusion was removed.' : ', so it has no bid to change.'));
                continue;
            }
            if ($exclude) {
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
                $unplaced = self::unplaceable($targets['positive'], $place, $level, $coverage);
                if ($unplaced !== null) {
                    $alone('targeted', 'The campaign targets ' . $unplaced['place']['canonical'] . ', which Google\'s location names do not place inside or outside it, so excluding it could stop the campaign there.');
                    continue;
                }
                if (self::unplaceable($targets['negative'], $place, $level, $coverage) !== null) {
                    $alone('ambiguous_basis', 'Google Ads did not establish whether an existing exclusion already covers this location.');
                    continue;
                }
                if ($targets['positive'] !== [] && self::container($targets['positive'], $place, $level, $coverage) === null) {
                    $alone('outside', 'The campaign has no verified broader target that covers this location.');
                    continue;
                }
                $taken[$place['resource']] = $row['location'];
                $changes[] = ['location' => $row['location'], 'class' => $row['class'], 'action' => 'exclude', 'google_location' => $google, 'from' => null, 'to' => null, 'via' => null];
                $operations[] = ['create' => ['campaign' => $campaignResource, 'location' => ['geoTargetConstant' => $place['resource']], 'negative' => true]];
                $claim(null, null);
                continue;
            }
            if (self::unplaceable($targets['negative'], $place, $level, $coverage) !== null || $targets['other_negative']) {
                $alone('ambiguous_basis', 'A campaign exclusion cannot be placed against this location, so one effective starting bid cannot be verified.');
                continue;
            }
            $sameName = array_filter($targets['positive'], static fn (array $target): bool => $target['place']['resource'] !== $place['resource']
                && self::within($place, $target['place']) && self::within($target['place'], $place));
            if ($sameName !== []) {
                $alone('ambiguous_basis', 'A different Google Ads location has the same name and geography path. It does not establish a broader target for this location.');
                continue;
            }
            $container = self::container($targets['positive'], $place, $level, $coverage);
            if ($own === null && $container === null) {
                $alone('outside', $targets['positive'] === []
                    ? 'The campaign targets every location, so adding this one with a bid would narrow the campaign to it. Add the countries you show in to the campaign in Google Ads first.'
                    : 'The campaign has no verified broader target that covers it. Adding it could make the campaign show in a new location.');
                continue;
            }

            $overlap = self::unplaceable($targets['positive'], $place, $level, $coverage);
            if ($overlap !== null) {
                $alone('ambiguous_basis', 'Google Ads did not establish whether ' . $overlap['place']['canonical'] . ' overlaps this location, so one effective starting bid cannot be verified.');
                continue;
            }
            $inside = array_filter($bidTargets, static fn (array $target): bool => $target['place']['resource'] !== $place['resource']
                && self::within($place, $target['place']));
            $ancestors = array_values(array_filter($bidTargets, static fn (array $target): bool => $target['place']['resource'] !== $place['resource']
                && self::within($target['place'], $place)));
            $unknownAncestor = array_filter($ancestors, static fn (array $target): bool => !self::isBroaderTarget($target, $place, $level, $coverage[$place['resource']]));
            $inherited = self::container($ancestors, $place, $level, $coverage);
            $competing = $own === null || $own['modifier'] === null
                ? array_filter($ancestors, static fn (array $target): bool => $inherited !== null
                    && $inherited['place']['resource'] !== $target['place']['resource']
                    && (!self::within($target['place'], $inherited['place']) || self::within($inherited['place'], $target['place'])))
                : [];
            if ($targets['other'] !== [] || $inside !== [] || $unknownAncestor !== [] || $competing !== []) {
                $alone('ambiguous_basis', 'Overlapping location targets, a radius or a location group prevent verifying one effective starting bid for this location.');
                continue;
            }

            $start = $own['modifier'] ?? $inherited['modifier'] ?? 1.0;
            $adjustment = $adjustmentsByPlace[$place['id']];
            $target = $start * (1.0 + $adjustment);
            // Only whole percentage points can be sent. An increase must fit
            // below the approved relative limit, even for small starting bids.
            // Round away binary noise at exact percentage boundaries first.
            $modifier = $adjustment > 0 ? floor(round($target * 100, 10)) / 100 : round($target, 2);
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

        ksort($proposedScope, SORT_STRING);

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
                $operations, $changes, $claims, $startingCriteria, $targets['scope'], $proposedScope),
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
        $targetVisible = false;
        $expected = array_column($plan['claims'], null, 'geo_id');
        foreach ($plan['changes'] as $change) {
            $resource = 'geoTargetConstants/' . $change['google_location']['id'];
            $own = $now['by_resource'][$resource] ?? null;
            $claim = $expected[$change['google_location']['id']];
            if (self::isShown($own, $claim['target'], $claim['criterion'], $claim['signature'])) {
                $done[] = $change;
            } else {
                $missing[] = $change['location'];
                $targetVisible = $targetVisible || self::showsTarget($own, $claim['target']);
            }
        }
        if ($missing === []) {
            return $done;
        }
        // One atomic mutate that Google answered as refused (or held back by its rate limit),
        // and the campaign shows none of it: nothing was made. No answer, or Google's own
        // failure, says nothing about a write still in flight, so that stays unconfirmed (CLAUDE.md #13).
        if ($done === [] && !$targetVisible && $sent['error'] !== null && (self::refusal($sent['status']) || $sent['status'] === 429)) {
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
                . implode('; ', array_slice($missing, 0, 5)) . (count($missing) > 5 ? '; …' : '') . '). '
                . ($targetVisible ? 'A visible setting does not match the approved criterion or location hierarchy. ' : '') . $preview,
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
        return $own !== null && $signature === $own['signature'] && ($criterion === null || $criterion === $own['resource'])
            && self::showsTarget($own, $target);
    }

    /** @param array{negative: bool, modifier: ?float}|null $own */
    private static function showsTarget(?array $own, ?float $target): bool
    {
        return $own !== null && ($target === null ? $own['negative']
            : !$own['negative'] && $own['modifier'] !== null && abs($own['modifier'] - $target) < 0.0000001);
    }

    /**
     * @param list<string> $campaignState
     * @param list<array<string, mixed>> $operations
     * @param list<Change> $changes
     * @param list<Claim> $claims
     * @param list<list<string|float|null>> $startingCriteria
     * @param array<string, list<array{string, string}>> $proposedScope
     */
    private static function fingerprint(string $customerId, array $campaignState, array $operations, array $changes, array $claims, array $startingCriteria, string $scope, array $proposedScope): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
        $preview = hash_init('sha256');
        hash_update($preview, json_encode([$customerId, $campaignState, $operations, $changes, $startingCriteria, $scope, $proposedScope], $flags));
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
     * @param array<string, Coverage> $coverage
     * @return array{place: Place, modifier: ?float, type: string}|null
     */
    private static function container(array $positive, array $place, string $level, array $coverage): ?array
    {
        $best = null;
        foreach ($positive as $target) {
            if (self::isBroaderTarget($target, $place, $level, $coverage[$place['resource']])
                && ($best === null || count(self::parts($target['place']['canonical'])) > count(self::parts($best['place']['canonical'])))) {
                $best = $target;
            }
        }

        return $best;
    }

    /**
     * A broader reach is proved by the exact identity of an independently
     * read ancestor at a broader level supported by the planner.
     *
     * @param array{place: Place, type: string} $target
     * @param Place $place
     * @param Coverage $coverage
     */
    private static function isBroaderTarget(array $target, array $place, string $level, array $coverage): bool
    {
        return $target['place']['resource'] !== $place['resource']
            && (self::TYPE_RANK[$target['type']] ?? PHP_INT_MAX) < self::LEVEL_RANK[$level]
            && in_array($target['place']['resource'], array_column($coverage['ancestors'], 'resource'), true);
    }

    /**
     * Find a target that could overlap the location despite not having a
     * known ancestor/child relationship. A county label and a city label
     * do not establish different areas, even with a complete path.
     *
     * @param list<array{place: Place, modifier: ?float, type: string}> $targets
     * @param Place $place
     * @param array<string, Coverage> $coverage
     * @return array{place: Place, modifier: ?float, type: string}|null
     */
    private static function unplaceable(array $targets, array $place, string $level, array $coverage): ?array
    {
        $proposed = $coverage[$place['resource']];
        foreach ($targets as $target) {
            $existing = $target['place'];
            if ($existing['resource'] === $place['resource'] || $existing['country_code'] !== $place['country_code']
                || self::isBroaderTarget($target, $place, $level, $proposed)) {
                continue;
            }
            $scope = $coverage[$existing['resource']];
            if (in_array($place['resource'], array_column($scope['ancestors'], 'resource'), true)) {
                continue;
            }
            $ours = $proposed['region'];
            $theirs = $scope['region'];
            if ($ours !== null && $theirs !== null && $ours['type'] === $theirs['type']) {
                if ($ours['resource'] !== $theirs['resource'] && !self::within($ours, $theirs)) {
                    continue;
                }
                // Cities sharing the same verified regional parent can be
                // distinguished by name. This says nothing about counties,
                // postal codes or any other kind of target in that region.
                if ($place['type'] === 'City' && $existing['type'] === 'City'
                    && ($proposed['ancestors'][0]['resource'] ?? null) === $ours['resource']
                    && ($scope['ancestors'][0]['resource'] ?? null) === $ours['resource']
                    && trim($place['name']) !== trim($existing['name'])) {
                    continue;
                }
            }

            return $target;
        }

        return null;
    }

    /** @return list<string> */
    private static function parts(string $canonical): array
    {
        return array_map('trim', explode(',', $canonical));
    }

    /**
     * Resolve every plausible namesake before choosing a geographic identity.
     *
     * @param array<string, mixed> $credentials
     * @param array<int, Judged> $rows
     * @param array<string, Found> $descriptions
     * @param ParentIndex $parents
     * @param array<string, Coverage> $coverage
     * @return array<int, Place|Unplaced>
     */
    private function places(
        array $credentials,
        string $customerId,
        ?string $loginCustomerId,
        string $level,
        array $rows,
        string $token,
        array $descriptions,
        array $parents,
        array &$coverage,
    ): array {
        $out = [];
        $wanted = [];
        foreach ($rows as $i => $row) {
            $code = strtoupper($row['country_code'] ?? '');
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

        $matches = [];
        if ($level === 'country') {
            foreach (array_chunk(array_keys($wanted), self::LOOKUP_BATCH) as $codes) {
                $found = $this->constants($credentials, $customerId, $loginCustomerId, "geo_target_constant.target_type = 'Country' AND geo_target_constant.country_code IN ("
                    . implode(', ', array_map(static fn (string $c): string => "'" . $c . "'", $codes)) . ')', $token, $descriptions);
                foreach ($found as $place) {
                    $code = $place['country_code'];
                    if (in_array($code, $codes, true) && $place['type'] === 'Country') {
                        $matches[$code][$code][] = $place;
                    }
                }
            }
        } else {
            foreach ($wanted as $code => $names) {
                foreach (array_chunk(array_keys($names), self::LOOKUP_BATCH) as $batch) {
                    $batch = array_map('strval', $batch);
                    $found = $this->constants($credentials, $customerId, $loginCustomerId, "geo_target_constant.country_code = '" . $code . "' AND geo_target_constant.name IN ("
                        . implode(', ', array_map(static fn (string $n): string => (string) self::literal($n), $batch)) . ')', $token, $descriptions);
                    foreach ($found as $place) {
                        $name = trim($place['name']);
                        if ($place['country_code'] === $code && in_array($name, $batch, true)
                            && (self::TYPE_RANK[$place['type']] ?? null) === self::LEVEL_RANK[$level]) {
                            $matches[$code][$name][] = $place;
                        }
                    }
                }
            }
        }

        $unverified = [];
        foreach ($matches as $names) {
            foreach ($names as $candidates) {
                // A duplicate country already gives the row an ambiguous identity.
                if ($level === 'country' && count($candidates) !== 1) {
                    continue;
                }
                foreach ($candidates as $place) {
                    if (!isset($coverage[$place['resource']])) {
                        $unverified[$place['resource']] = $place;
                    }
                }
            }
        }
        $parents = $this->campaignParents($credentials, $customerId, $loginCustomerId, $token, $unverified, $descriptions, $parents);
        foreach ($unverified as $resource => $place) {
            $verified = self::coverage($place, $parents);
            if ($verified !== null) {
                $coverage[$resource] = $verified;
            }
        }

        foreach ($wanted as $code => $names) {
            foreach ($names as $name => $indexes) {
                foreach ($indexes as $i) {
                    $out[$i] = self::pick($level, $rows[$i], (string) $name, $code, $matches[$code][$name] ?? [], $coverage);
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Rule out a same-named city only when its verified regional boundary
     * puts it in a different region of the same administrative type.
     * Unresolved and deeper paths remain in
     * the candidate set until proved otherwise.
     *
     * @param Judged $row
     * @param list<Found> $found
     * @param array<string, Coverage> $coverage
     * @return Place|Unplaced
     */
    private static function pick(string $level, array $row, string $name, string $code, array $found, array $coverage): array
    {
        $region = $level === 'city' ? trim($row['region_name'] ?? '') : '';
        $matchingRegions = [];
        if ($region !== '') {
            foreach ($found as $place) {
                $witness = $coverage[$place['resource']]['region'] ?? null;
                if ($witness !== null && trim($witness['name']) === $region) {
                    $matchingRegions[$witness['resource']] = $witness;
                }
            }
        }
        $expectedRegion = count($matchingRegions) === 1 ? array_values($matchingRegions)[0] : null;
        $plausible = [];
        foreach ($found as $place) {
            $witness = $coverage[$place['resource']]['region'] ?? null;
            if ($expectedRegion !== null && $witness !== null && $witness['type'] === $expectedRegion['type']
                && trim($witness['name']) !== $region) {
                continue;
            }
            $plausible[] = $place;
        }
        if ($plausible === []) {
            return ['why' => 'not_found', 'reason' => $level === 'country'
                ? 'Google Ads has no country with the code ' . $code . '.'
                : 'Google Ads has no ' . $level . ' named ' . $name . ($region !== '' ? ' in ' . $region : '')
                    . ' in ' . $code . '. Set it by hand in Google Ads.'];
        }
        if (count($plausible) !== 1) {
            return ['why' => 'ambiguous', 'reason' => $level === 'country'
                ? 'Google Ads has more than one country with the code ' . $code . '.'
                : 'Google Ads has ' . count($plausible) . ' places that could be ' . $name . ' in ' . $code . ' ('
                    . implode('; ', array_column(array_slice($plausible, 0, 3), 'canonical')) . '). Set it by hand in Google Ads.'];
        }

        $place = $plausible[0];
        $verified = $coverage[$place['resource']] ?? null;
        if ($verified === null || ($region !== '' && ($expectedRegion === null
            || ($verified['region']['resource'] ?? null) !== $expectedRegion['resource']))) {
            return ['why' => 'ambiguous_basis',
                'reason' => 'Google Ads did not establish this location’s ancestry' . ($region !== '' ? ' in the report’s region ' . $region : '')
                    . '. No change can be made until its broader locations can be verified.'];
        }

        return $place;
    }

    /**
     * @param Place $place
     * @param Coverage $coverage
     */
    private static function placeSignature(array $place, array $coverage): string
    {
        return hash('sha256', json_encode([
            'verified-geography', $place['resource'], $place['type'], $place['country_code'],
            self::parts($place['canonical']), self::coverageIdentity($coverage),
        ], JSON_THROW_ON_ERROR));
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
     * @return array{scope: string, parents: ParentIndex, coverage: array<string, Coverage>, other_negative: bool, by_resource: array<string, array{resource: string, negative: bool, modifier: ?float, signature: string}>, descriptions: array<string, Found>, positive: list<array{place: Place, modifier: ?float, type: string}>, negative: list<array{place: Place, modifier: ?float, type: string}>, other: list<string>}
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
                    $described[$place['resource']] = ['place' => $place, 'modifier' => $byResource[$place['resource']]['modifier'], 'type' => $place['type']];
                }
            }
        }
        // What lies inside the campaign's reach is decided from every location: one unread would read as reach the campaign lacks, or none at all.
        if (count($described) !== count($wanted)) {
            throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads did not describe ' . (count($wanted) - count($described))
                . ' of the campaign\'s ' . count($wanted) . ' locations, so where it shows cannot be told.');
        }
        $parents = $this->campaignParents($credentials, $customerId, $loginCustomerId, $token, array_column($described, 'place'), $descriptions);
        $coverage = [];
        $positive = [];
        $negative = [];
        foreach ($described as $resource => $target) {
            $place = $target['place'];
            $path = self::parts($place['canonical']);
            $verified = self::coverage($place, $parents);
            if ($verified === null) {
                throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads did not establish the ancestry of an existing campaign location.');
            }
            $coverage[$resource] = $verified;
            $byResource[$resource]['signature'] = self::placeSignature($place, $verified);
            $criterionNames[$byResource[$resource]['resource']] = [
                'LOCATION', $byResource[$resource]['negative'], $place['resource'], $place['type'], $place['country_code'], $path,
                $byResource[$resource]['modifier'], self::coverageIdentity($verified),
            ];
            if ($byResource[$resource]['negative']) {
                $negative[] = $target;
            } else {
                $positive[] = $target;
            }
        }

        ksort($criterionNames, SORT_STRING);
        $scopeHash = hash('sha256', json_encode($criterionNames, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return ['by_resource' => $byResource, 'descriptions' => $descriptions, 'positive' => $positive, 'negative' => $negative,
            'other' => $other, 'other_negative' => $otherNegative, 'scope' => $scopeHash, 'parents' => $parents, 'coverage' => $coverage];
    }

    /**
     * Read every named ancestor, including the country by code, for either
     * existing campaign criteria or proposed additions and bid changes.
     *
     * @param array<string, mixed> $credentials
     * @param array<array-key, Found> $places
     * @param array<string, Found> $descriptions
     * @param ParentIndex $parents
     * @return ParentIndex
     */
    private function campaignParents(
        array $credentials,
        string $customerId,
        ?string $loginCustomerId,
        string $token,
        array $places,
        array &$descriptions,
        array $parents = [],
    ): array {
        $countryCodes = [];
        $wanted = [];
        foreach ($places as $place) {
            $code = $place['country_code'];
            if (!isset($parents[$code][''])) {
                $countryCodes[$code] = true;
            }
            $path = self::parts($place['canonical']);
            for ($i = 1, $last = count($path) - 1; $i < $last; $i++) {
                $suffix = implode(',', array_slice($path, $i));
                $name = self::literal($path[$i]);
                if ($name !== null && !isset($parents[$code][$suffix])) {
                    $wanted[$code][$name] = true;
                }
            }
        }

        foreach (array_chunk(array_keys($countryCodes), self::LOOKUP_BATCH) as $batch) {
            $condition = "geo_target_constant.target_type = 'Country' AND geo_target_constant.country_code IN ("
                . implode(', ', array_map(static fn (string $code): string => "'" . $code . "'", $batch)) . ')';
            foreach ($this->constants($credentials, $customerId, $loginCustomerId, $condition, $token, $descriptions) as $country) {
                $code = $country['country_code'];
                if ($country['type'] !== 'Country' || !in_array($code, $batch, true) || isset($parents[$code][''])) {
                    throw new AdPlatformUnavailable(AdPlatformUnavailable::UNREADABLE, 'Google Ads did not uniquely establish a country in the location hierarchy.');
                }
                $parents[$code][''][$country['resource']] = $country;
            }
        }
        foreach ($wanted as $code => $names) {
            foreach (array_chunk(array_keys($names), self::LOOKUP_BATCH) as $batch) {
                $condition = "geo_target_constant.country_code = '" . $code . "' AND geo_target_constant.name IN (" . implode(', ', $batch) . ')';
                foreach ($this->constants($credentials, $customerId, $loginCustomerId, $condition, $token, $descriptions, false) as $parent) {
                    if ($parent['country_code'] === $code && in_array(self::literal(trim($parent['name'])), $batch, true)) {
                        $suffix = implode(',', self::parts($parent['canonical']));
                        $parents[$code][$suffix][$parent['resource']] = $parent;
                    }
                }
            }
        }

        return $parents;
    }

    /**
     * @param Place $place
     * @param ParentIndex $parents
     * @return Coverage|null
     */
    private static function coverage(array $place, array $parents): ?array
    {
        $path = self::parts($place['canonical']);
        $last = count($path) - 1;
        $country = array_values($parents[$place['country_code']][''] ?? [])[0] ?? null;
        if ($country === null || trim($country['canonical']) !== $path[$last]
            || ($last === 0 && $country['resource'] !== $place['resource'])) {
            return null;
        }
        $ancestors = [];
        $region = (self::TYPE_RANK[$place['type']] ?? null) === 1 ? $place : null;
        for ($i = 1; $i < $last; $i++) {
            $suffix = implode(',', array_slice($path, $i));
            $matches = $parents[$place['country_code']][$suffix] ?? [];
            if (count($matches) !== 1) {
                return null;
            }
            $ancestor = array_values($matches)[0];
            $ancestors[] = $ancestor;
            if ((self::TYPE_RANK[$ancestor['type']] ?? null) === 1) {
                $region = $ancestor;
            }
        }
        if ($last > 0) {
            $ancestors[] = $country;
        }

        return ['ancestors' => $ancestors, 'region' => $region];
    }

    /**
     * @param Coverage $coverage
     * @return list<array{string, string}>
     */
    private static function coverageIdentity(array $coverage): array
    {
        return array_map(static fn (array $place): array => [$place['resource'], $place['type']], $coverage['ancestors']);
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
