<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * Puts the sales Prosper202 tracked from a traffic source in place of the
 * conversions a Google Ads export counted, where the two can be matched, so
 * the waste checks judge spend on real sales.
 *
 * - A keyword takes the sales of Prosper202's keyword of the same text (any
 *   case, without match-type brackets) when Prosper202 saw clicks on it and
 *   the text is in one place in the export. Prosper202's keyword report does
 *   not say which campaign a click came from, so a text in several places
 *   keeps Google's count.
 * - A campaign takes the sales of Prosper202's utm_campaign of the same
 *   name; failing that, the sum of its keywords' when every keyword in it
 *   that spent was matched. Otherwise it keeps Google's count.
 * - Search terms always keep Google's count: Prosper202 records the keyword
 *   a click came in on, not the search behind it.
 *
 * The account's totals are worked out again from the rows afterwards.
 */
final class TrackedSales
{
    public const string PROSPER202 = 'prosper202';
    public const string GOOGLE = 'google';
    public const string MIXED = 'mixed';

    /** Checks that read the account's conversions or cost per conversion only. */
    private const array ACCOUNT = ['conv-any'];

    /** Checks that read the account's cost per conversion and each campaign's conversions. */
    private const array ACCOUNT_AND_CAMPAIGNS = ['camp-zero', 'cpa-outlier', 'budget-good', 'budget-bad'];

    /** Checks that read each campaign's conversions (or value) only. */
    private const array CAMPAIGNS = ['value', 'smart-volume', 'manual-volume', 'tcpa-tight'];

    /** Checks that read the account's cost per conversion and each keyword's conversions. */
    private const array ACCOUNT_AND_KEYWORDS = ['kw-waste'];

    /** Checks that read the account's cost per conversion and each search term's conversions. */
    private const array ACCOUNT_AND_TERMS = ['st-waste'];

    /** Checks that read the search terms' conversions only. */
    private const array TERMS = ['st-words', 'st-share', 'st-winners'];

    /**
     * @param array<string, string> $levels what apply() answered under 'judged_on'
     */
    public static function judgedOn(string $check, ?array $levels): ?string
    {
        $levels ??= ['account' => self::GOOGLE, 'campaigns' => self::GOOGLE, 'keywords' => self::GOOGLE, 'search_terms' => self::GOOGLE];
        $both = static fn (string $a, string $b): string => $a === $b ? $a : self::MIXED;

        return match (true) {
            in_array($check, self::ACCOUNT, true) => $levels['account'],
            in_array($check, self::ACCOUNT_AND_CAMPAIGNS, true) => $both($levels['account'], $levels['campaigns']),
            in_array($check, self::CAMPAIGNS, true) => $levels['campaigns'],
            in_array($check, self::ACCOUNT_AND_KEYWORDS, true) => $both($levels['account'], $levels['keywords']),
            in_array($check, self::ACCOUNT_AND_TERMS, true) => $both($levels['account'], $levels['search_terms']),
            in_array($check, self::TERMS, true) => $levels['search_terms'],
            default => null,
        };
    }

    /**
     * Matches Prosper202's rows to the export's and swaps in its sales.
     *
     * @param list<array{name: string, clicks: int, conversions: int, revenue: float}> $keywords Prosper202's keyword breakdown
     * @param list<array{name: string, clicks: int, conversions: int, revenue: float}> $campaigns Prosper202's utm_campaign breakdown
     * @param callable(string): string $clean applied to the export's text before matching, as Prosper202's names were
     * @return array{
     *     keywords: array{matched: int, in_several_places: int, not_found: int, matched_spend_share: ?float, not_found_by_spend: list<string>},
     *     campaigns: array{matched_by_utm_campaign: int, matched_by_keywords: int, not_matched: int},
     *     google_conversions: ?float,
     *     conversions_used: ?float,
     *     judged_on: array{account: string, campaigns: string, keywords: string, search_terms: string}
     * }
     */
    public static function apply(AccountExport $d, array $keywords, array $campaigns, callable $clean): array
    {
        $googleConversions = is_finite($d->conv) ? $d->conv : null;
        $hasValue = isset($d->has['value']);

        $sales = self::byName($keywords, static fn (string $n): string => ExportReader::keywordText($clean($n)));
        $places = [];
        foreach ($d->keywords as $k) {
            $k->tracked = false;
            $key = ExportReader::keywordText($clean($k->raw));
            $places[$key] = ($places[$key] ?? 0) + 1;
        }
        $matched = $several = $notFound = 0;
        $spend = $matchedSpend = 0.0;
        $missing = [];
        foreach ($d->keywords as $k) {
            $key = ExportReader::keywordText($clean($k->raw));
            $cost = is_finite($k->cost) ? $k->cost : 0.0;
            $spend += $cost;
            if ($places[$key] > 1) {
                $several++;
            } elseif (isset($sales[$key])) {
                $k->conv = (float) $sales[$key]['conversions'];
                if ($hasValue) {
                    $k->value = $sales[$key]['revenue'];
                }
                $k->tracked = true;
                $matched++;
                $matchedSpend += $cost;
            } else {
                $notFound++;
                if ($cost > 0) {
                    $missing[] = [$k->raw, $cost];
                }
            }
        }
        usort($missing, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        $byUtm = self::byName($campaigns, static fn (string $n): string => mb_strtolower(Numbers::trim($clean($n)), 'UTF-8'));
        $utm = $viaKeywords = $notMatched = 0;
        foreach ($d->campaigns as $c) {
            $c->tracked = false;
            $key = mb_strtolower(Numbers::trim($clean($c->name)), 'UTF-8');
            $own = array_values(array_filter($d->keywords, static fn (\stdClass $k): bool => $k->c === $c && is_finite($k->cost)));
            $spent = array_filter($own, static fn (\stdClass $k): bool => $k->cost > 0);
            if (isset($byUtm[$key])) {
                $c->conv = (float) $byUtm[$key]['conversions'];
                if ($hasValue) {
                    $c->value = $byUtm[$key]['revenue'];
                }
                $c->tracked = true;
                $utm++;
                continue;
            }
            $allTracked = $spent !== [] && array_filter($spent, static fn (\stdClass $k): bool => !$k->tracked) === [];
            if ($allTracked || $c->fromKw) {
                // As ExportReader sums a campaign from its keywords.
                $c->conv = array_sum(array_map(static fn (\stdClass $k): float => is_finite($k->conv) ? $k->conv : 0.0, $own));
            }
            if ($allTracked) {
                if ($hasValue) {
                    $c->value = array_sum(array_map(static fn (\stdClass $k): float => $k->tracked ? $k->value : (is_finite($k->value) ? $k->value : 0.0), $own));
                }
                $c->tracked = true;
                $viaKeywords++;
            } else {
                $notMatched++;
            }
        }

        $d->total();
        $levels = [
            'campaigns' => self::level(array_values(array_filter($d->campaigns, static fn (\stdClass $c): bool => is_finite($c->cost) && $c->cost > 0))),
            'keywords' => self::level(array_values(array_filter($d->keywords, static fn (\stdClass $k): bool => is_finite($k->cost) && $k->cost > 0))),
            'search_terms' => self::GOOGLE,
        ];
        $levels = ['account' => match ($d->costFrom) {
            'campaigns' => $levels['campaigns'],
            'keywords' => $levels['keywords'],
            default => self::GOOGLE,
        }] + $levels;

        return [
            'keywords' => [
                'matched' => $matched,
                'in_several_places' => $several,
                'not_found' => $notFound,
                'matched_spend_share' => $spend > 0 ? Numbers::round($matchedSpend / $spend * 10000) / 10000 : null,
                'not_found_by_spend' => array_map(static fn (array $m): string => $m[0], array_slice($missing, 0, 10)),
            ],
            'campaigns' => ['matched_by_utm_campaign' => $utm, 'matched_by_keywords' => $viaKeywords, 'not_matched' => $notMatched],
            'google_conversions' => $googleConversions,
            'conversions_used' => is_finite($d->conv) ? $d->conv : null,
            'judged_on' => $levels,
        ];
    }

    /**
     * Prosper202's rows with clicks, summed by the key the export is matched on.
     *
     * @param list<array{name: string, clicks: int, conversions: int, revenue: float}> $rows
     * @param callable(string): string $key
     * @return array<string, array{conversions: int, revenue: float}>
     */
    private static function byName(array $rows, callable $key): array
    {
        $out = [];
        foreach ($rows as $r) {
            if ($r['clicks'] < 1) {
                continue;
            }
            $k = $key($r['name']);
            if ($k === '') {
                continue;
            }
            $out[$k] ??= ['conversions' => 0, 'revenue' => 0.0];
            $out[$k]['conversions'] += $r['conversions'];
            $out[$k]['revenue'] += $r['revenue'];
        }

        return $out;
    }

    /** @param list<\stdClass> $spent rows that spent */
    private static function level(array $spent): string
    {
        $tracked = count(array_filter($spent, static fn (\stdClass $r): bool => $r->tracked));

        return match (true) {
            $spent === [] || $tracked === 0 => self::GOOGLE,
            $tracked === count($spent) => self::PROSPER202,
            default => self::MIXED,
        };
    }
}
