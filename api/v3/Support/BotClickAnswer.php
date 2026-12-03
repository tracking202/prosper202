<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\ValidationException;
use Prosper202\Report\Bots\BotClickModel;
use Prosper202\Report\Bots\BotClickRequest;

/**
 * GET /reports/bot-clicks' own parameters and its answer, around the clicks
 * ReportsController::botClicks() reads: BotClickModel's scores, the review
 * request for one ad platform and what to exclude there.
 *
 * @phpstan-type BotClickOptions array{
 *     targets: list<string>,
 *     cpc: ?float,
 *     place_by: string,
 *     platform: string,
 *     account: ?string,
 *     limit: int
 * }
 */
final class BotClickAnswer
{
    public const array PARAMS = ['targets', 'cpc', 'place_by', 'platform', 'account', 'limit'];

    /** What a placement is read from: the referring domain, or a tracking variable. */
    public const array PLACE_BY = [
        'referer', 'c1', 'c2', 'c3', 'c4', 'utm_source', 'utm_medium', 'utm_content', 'utm_term',
    ];

    public const int DEFAULT_LIMIT = 50;
    public const int MAX_LIMIT = 500;
    /** Countries --targets names, at most. */
    public const int MAX_TARGETS = 100;
    /**
     * Excluded addresses, placements and /24 wildcards the answer lists, at
     * most, each; ip_list_total, placements_total and wildcards_total count
     * them all.
     */
    public const int MAX_IP_LIST = 5000;

    /**
     * @param array<string, mixed> $params
     * @return BotClickOptions
     */
    public static function options(array $params): array
    {
        $targets = [];
        if (array_key_exists('targets', $params) && $params['targets'] !== '' && $params['targets'] !== null) {
            if (!is_string($params['targets'])) {
                throw new ValidationException('Invalid targets', [
                    'targets' => 'Two-letter country codes separated by commas, like US,CA,GB',
                ]);
            }
            foreach (explode(',', $params['targets']) as $entry) {
                $code = trim($entry);
                if ($code === '') {
                    throw new ValidationException('Invalid targets', [
                        'targets' => 'An empty entry between commas; give codes like US,CA,GB',
                    ]);
                }
                $upper = strtoupper($code);
                if (preg_match('/^[A-Z]{2}$/D', $upper) !== 1) {
                    throw new ValidationException('Invalid targets', [
                        'targets' => "\"$code\" is not a two-letter country code; give codes like US,CA,GB",
                    ]);
                }
                $targets[$upper] = true;
            }
            if (count($targets) > self::MAX_TARGETS) {
                throw new ValidationException('Invalid targets', [
                    'targets' => 'At most ' . self::MAX_TARGETS . ' countries',
                ]);
            }
        }

        $cpc = null;
        if (array_key_exists('cpc', $params) && $params['cpc'] !== '' && $params['cpc'] !== null) {
            $value = $params['cpc'];
            $text = is_string($value) ? trim($value) : (is_int($value) || is_float($value) ? (string) $value : '');
            if (preg_match('/^[0-9]{1,9}(\.[0-9]{1,6})?$/D', $text) !== 1 || (float) $text <= 0.0) {
                throw new ValidationException('Invalid cpc', [
                    'cpc' => 'A cost per click above 0, like 1.25, in the account\'s currency',
                ]);
            }
            $cpc = (float) $text;
        }

        $placeBy = self::enum($params, 'place_by', self::PLACE_BY, 'referer');
        $platform = self::enum($params, 'platform', BotClickRequest::platforms(), 'google');

        $account = null;
        if (array_key_exists('account', $params) && $params['account'] !== '' && $params['account'] !== null) {
            $text = is_string($params['account']) ? trim($params['account']) : '';
            if ($text === '' || mb_strlen($text) > 64 || preg_match('/[\x00-\x1F\x7F]/', $text) === 1) {
                throw new ValidationException('Invalid account', [
                    'account' => 'The ad account\'s ID or name as the request should give it,'
                        . ' one line of up to 64 characters',
                ]);
            }
            $account = $text;
        }

        return [
            'targets' => array_keys($targets),
            'cpc' => $cpc,
            'place_by' => $placeBy,
            'platform' => $platform,
            'account' => $account,
            'limit' => QueryInt::param(
                $params,
                'limit',
                self::DEFAULT_LIMIT,
                1,
                self::MAX_LIMIT,
                'the addresses and placements listed'
            ),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $allowed
     */
    private static function enum(array $params, string $name, array $allowed, string $default): string
    {
        if (!array_key_exists($name, $params) || $params[$name] === '' || $params[$name] === null) {
            return $default;
        }
        $value = $params[$name];
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new ValidationException("Invalid $name", [$name => 'One of ' . implode(', ', $allowed)]);
        }

        return $value;
    }

    /**
     * Whether the report's filters narrow the clicks to a traffic source:
     * a traffic source account, or traffic sources that leave out "none"
     * (whose clicks are no platform's). The review request calls the clicks
     * the platform's, which only such a filter can make true.
     *
     * @param array<string, mixed> $params the report's parameters
     */
    public static function trafficSourceScoped(array $params): bool
    {
        $scoped = false;
        foreach (['ppc_account_id', 'ppc_network_id'] as $name) {
            $value = $params[$name] ?? null;
            if (!is_string($value) && !is_int($value)) {
                continue;
            }
            $items = [];
            foreach (explode(',', (string) $value) as $item) {
                $item = trim($item);
                if ($item !== '' && $item !== '0') {
                    $items[] = $item;
                }
            }
            if ($items === []) {
                continue;
            }
            if (
                $name === 'ppc_network_id'
                && (in_array('none', $items, true) || in_array(ReportFilter::NO_TRAFFIC_SOURCE, $items, true))
            ) {
                // the clicks with no traffic source are in, so the figures are not one platform's
                return false;
            }
            $scoped = true;
        }

        return $scoped;
    }

    /**
     * @param array<string, mixed> $result BotClickModel::result()
     * @param BotClickOptions $options
     * @param bool $scoped trafficSourceScoped() of the report's parameters
     * @return array<string, mixed>
     */
    public static function answer(array $result, array $options, string $currency, bool $scoped = false): array
    {
        $limit = $options['limit'];
        $platform = $options['platform'];
        $data = [];
        foreach (array_slice($result['flagged'], 0, $limit) as $g) {
            $data[] = [
                'address' => ResponseSanitizer::cleanVisitorString($g['address']),
                'masked' => $g['masked'],
                'clicks' => $g['n'],
                'likely' => $g['likely'],
                'suspect' => $g['suspect'],
                'cost' => self::money($g['cost']),
                'likely_cost' => self::money($g['bad']),
                'conversions' => $g['conv'],
                'isp' => ResponseSanitizer::cleanVisitorString((string) (array_key_first($g['isp']) ?? '')) ?: null,
                'countries' => array_map('strval', array_keys($g['country'])),
                'signals' => $g['sig'],
                'exclude' => $g['exclude'],
            ];
        }
        $flaggedPlaces = array_values(array_filter(
            $result['places'],
            static fn (array $p): bool => $p['likely'] + $p['suspect'] > 0
        ));
        $placements = [];
        foreach (array_slice($flaggedPlaces, 0, $limit) as $p) {
            $placements[] = [
                'placement' => ResponseSanitizer::cleanVisitorString($p['place']),
                'clicks' => $p['n'],
                'likely' => $p['likely'],
                'suspect' => $p['suspect'],
                'cost' => self::money($p['cost']),
                'likely_cost' => self::money($p['bad']),
                'conversions' => $p['conv'],
                'exclude' => $p['exclude'],
            ];
        }
        $exclusions = BotClickRequest::exclusions($result, $platform, $scoped);
        $ipTotal = count($exclusions['ips']);
        $placeTotal = count($exclusions['placements']);
        $exclusions['ips'] = array_map(
            static fn (string $ip): string => (string) ResponseSanitizer::cleanVisitorString($ip),
            array_slice($exclusions['ips'], 0, self::MAX_IP_LIST)
        );
        $exclusions['placements'] = array_map(
            static fn (string $p): string => (string) ResponseSanitizer::cleanVisitorString($p),
            array_slice($exclusions['placements'], 0, self::MAX_IP_LIST)
        );
        $draftResult = $result;
        $clean = static fn (string $text): string => (string) ResponseSanitizer::cleanVisitorString($text);
        $draftResult['campaigns'] = array_map($clean, $result['campaigns']);
        $draftResult['keywords'] = array_map($clean, $result['keywords']);
        $draftResult['flagged'] = array_map(static function (array $g) use ($clean): array {
            $g['address'] = (string) ResponseSanitizer::cleanVisitorString($g['address']);
            $g['isp'] = array_flip(array_map($clean, array_map('strval', array_keys($g['isp']))));

            return $g;
        }, array_slice($result['flagged'], 0, 200));
        $p = BotClickRequest::PLATFORMS[$platform];

        return [
            'data' => $data,
            'placements' => $placements,
            'summary' => [
                'clicks' => $result['clicks'],
                'likely' => $result['likely'],
                'suspect' => $result['suspect'],
                'likely_cost' => self::money($result['likely_cost']),
                'suspect_cost' => self::money($result['suspect_cost']),
                'total_cost' => self::money($result['total_cost']),
                'cost_known' => $result['cost_known'],
                'conversions' => $result['conversions'],
                'likely_conversions' => $result['likely_conversions'],
                'likely_already_filtered' => $result['likely_filtered'],
                'likely_with_click_id' => $result['likely_with_click_id'],
                'addresses' => $result['addresses'],
                'flagged_addresses' => $result['flagged_total'],
                'flagged_placements' => count($flaggedPlaces),
                'masked_clicks' => $result['masked_clicks'],
            ],
            'signals' => $result['signals'],
            'not_checked' => $result['not_checked'],
            'exclusions' => [
                'platform' => $platform,
                'ip_list_total' => $ipTotal,
                'placements_total' => $placeTotal,
                'wildcards_total' => $result['wildcards_total'],
                'wildcards' => array_map(
                    static fn (array $w): array => [
                        'block' => (string) ResponseSanitizer::cleanVisitorString($w['block']),
                        'addresses' => $w['addresses'],
                    ],
                    array_slice($result['wildcards'], 0, self::MAX_IP_LIST)
                ),
            ] + $exclusions,
            'request' => [
                'platform' => $platform,
                'platform_name' => $p['name'],
                'where' => $p['where'],
                'what' => $p['what'],
                'all_traffic_sources' => !$scoped,
                'text' => BotClickRequest::draft($draftResult, $platform, $currency, $options['account'], $scoped),
            ],
            'window' => ['first_click_day' => $result['from'], 'last_click_day' => $result['to']],
            'targets' => $result['targets'],
            'cpc' => $options['cpc'],
            'place_by' => $options['place_by'],
            'limit' => $limit,
            'truncated' => $result['flagged_total'] > $limit || count($flaggedPlaces) > $limit,
        ];
    }

    private static function money(float $x): float
    {
        return round($x, 2);
    }
}
