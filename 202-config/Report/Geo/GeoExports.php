<?php

declare(strict_types=1);

namespace Prosper202\Report\Geo;

use Prosper202\Report\TsvCell;

/**
 * The judged locations as text to paste into an ad platform, as the
 * model GeoConfidence ports writes them: Google Ads' location bid adjustments
 * (Location, a signed percent), Microsoft Advertising's (a whole number),
 * the locations to exclude one a line, and the budget moves for platforms
 * without location bids (Meta, TikTok). Every cell goes through TsvCell, so
 * a visitor-derived name stays in its column and is never a formula.
 *
 * Only placed locations are written: an ad platform cannot target "Unknown
 * city". A list with nothing in it is null.
 */
final class GeoExports
{
    private function __construct()
    {
    }

    /**
     * @param list<array{location: string, class: string, bid_adjustment: float}> $rows judged and placed, in sort order
     * @return array{google_ads: ?string, microsoft_ads: ?string, exclusions: ?string, budget_moves: ?string}
     */
    public static function all(array $rows): array
    {
        $bids = array_values(array_filter(
            $rows,
            static fn (array $r): bool => ($r['class'] === 'scale' || $r['class'] === 'pull') && $r['bid_adjustment'] != 0.0
        ));
        $named = static fn (string $class): array => array_values(array_map(
            static fn (array $r): string => TsvCell::text($r['location']),
            array_filter($rows, static fn (array $r): bool => $r['class'] === $class)
        ));

        $google = array_map(static fn (array $r): string => TsvCell::line([$r['location'], self::percent($r['bid_adjustment'])]), $bids);
        $microsoft = array_map(
            static fn (array $r): string => TsvCell::line([$r['location'], (string) (int) round($r['bid_adjustment'] * 100)]),
            $bids
        );
        $moves = [];
        foreach ([
            'scale' => 'Give more budget (own ad set or ad group):',
            'exclude' => 'Exclude:',
            'pull' => 'Cut budget or move to a lower-budget ad set:',
        ] as $class => $heading) {
            $names = $named($class);
            if ($names !== []) {
                $moves[] = $heading . "\n" . implode("\n", $names);
            }
        }
        $excluded = $named('exclude');

        return [
            'google_ads' => $google === [] ? null : implode("\n", ["Location\tBid adjustment", ...$google]),
            'microsoft_ads' => $microsoft === [] ? null : implode("\n", ["Location\tBid Adjustment", ...$microsoft]),
            'exclusions' => $excluded === [] ? null : implode("\n", $excluded),
            'budget_moves' => $moves === [] ? null : implode("\n\n", $moves),
        ];
    }

    /** +25%, -30%: a bid change as Google Ads takes it. */
    public static function percent(float $adjustment): string
    {
        $whole = (int) round(abs($adjustment) * 100);

        return ($adjustment > 0 ? '+' : ($adjustment < 0 ? '-' : '')) . $whole . '%';
    }
}
