<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * Matches the sales Prosper202 tracked from a traffic source to the rows of
 * a Google Ads export, so the waste checks can judge spend on real sales.
 *
 * - A keyword takes the sales of Prosper202's keyword of the same text (any
 *   case, without match-type brackets) when the text is in one place in the
 *   export and Prosper202 saw at least MIN_CLICK_SHARE of the clicks Google
 *   counted on it. Prosper202's keyword report does not say which campaign a
 *   click came from, so a text in several places keeps Google's count; and a
 *   keyword Prosper202 saw few of the clicks of is one whose sales it could
 *   not have seen either.
 * - A campaign takes the sales of Prosper202's utm_campaign of the same
 *   name, under the same clicks test; failing that, the sum of its keywords'
 *   when every keyword in it that spent was matched. Otherwise it keeps
 *   Google's count.
 * - Search terms always keep Google's count: Prosper202 records the keyword
 *   a click came in on, not the search behind it.
 *
 * Only the checks that find spend with no sales or with costly ones
 * (TRACKED_CHECKS) read the tracked counts. The others keep Google's,
 * because they are about what Google does with its count: Smart Bidding
 * learns from it, a value rule needs its values, and "no conversions
 * recorded" is about its conversion actions. Each row keeps both counts and
 * counts() puts one in place.
 */
final class TrackedSales
{
    public const string PROSPER202 = 'prosper202';
    public const string GOOGLE = 'google';
    public const string MIXED = 'mixed';

    /** The checks judged on the tracked sales where a row was matched. */
    public const array TRACKED_CHECKS = ['kw-waste', 'camp-zero', 'cpa-outlier'];

    /** A row is matched only when Prosper202 saw at least this share of the clicks Google counted on it. */
    public const float MIN_CLICK_SHARE = 0.5;

    /** Tracked sales under this share of Google's conversions on the matched rows are far below them... */
    public const float GAP_SHARE = 0.5;

    /** ...once Google counted at least this many there, so a handful decides nothing. */
    public const int GAP_MIN_CONVERSIONS = 5;

    /** A window ending within this many days of today leaves sales still to arrive. */
    public const int LATE_DAYS = 7;

    /** The check that compares the tracked sales with Google's count. */
    public const string GAP_CHECK = 'tracked-gap';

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
     * Whose conversions a check read: null for a check that reads none.
     *
     * @param array<string, string> $levels what apply() answered under 'judged_on'
     */
    public static function judgedOn(string $check, ?array $levels): ?string
    {
        $reads = in_array($check, [...self::ACCOUNT, ...self::ACCOUNT_AND_CAMPAIGNS, ...self::CAMPAIGNS, ...self::ACCOUNT_AND_KEYWORDS, ...self::ACCOUNT_AND_TERMS, ...self::TERMS], true);
        if (!$reads) {
            return null;
        }
        if ($levels === null || !in_array($check, self::TRACKED_CHECKS, true)) {
            return self::GOOGLE;
        }
        $both = static fn (string $a, string $b): string => $a === $b ? $a : self::MIXED;

        return in_array($check, self::ACCOUNT_AND_KEYWORDS, true)
            ? $both($levels['account'], $levels['keywords'])
            : $both($levels['account'], $levels['campaigns']);
    }

    /**
     * Matches Prosper202's rows to the export's and keeps each row's tracked
     * count beside Google's. The export is left on Google's counts.
     *
     * @param list<array{name: string, clicks: int, conversions: int, revenue: float}> $keywords Prosper202's keyword breakdown
     * @param list<array{name: string, clicks: int, conversions: int, revenue: float}> $campaigns Prosper202's utm_campaign breakdown
     * @param callable(string): string $clean applied to the export's text before matching, as Prosper202's names were
     * @return array{
     *     keywords: array{matched: int, in_several_places: int, too_few_clicks: int, not_found: int, matched_spend_share: ?float, not_found_by_spend: list<string>},
     *     campaigns: array{matched_by_utm_campaign: int, matched_by_keywords: int, not_matched: int},
     *     google_conversions: ?float,
     *     conversions_used: ?float,
     *     matched: array{rows: int, level: string, google_conversions: float, tracked_conversions: float},
     *     judged_on: array{account: string, campaigns: string, keywords: string, search_terms: string}
     * }
     */
    public static function apply(AccountExport $d, array $keywords, array $campaigns, callable $clean): array
    {
        $hasValue = isset($d->has['value']);
        foreach ($d->keywords as $k) {
            $k->tracked = false;
            $k->googleConv = $k->trackedConv = $k->conv;
            $k->googleValue = $k->trackedValue = $k->value;
        }
        foreach ($d->campaigns as $c) {
            $c->tracked = false;
            $c->googleConv = $c->trackedConv = $c->conv;
            $c->googleValue = $c->trackedValue = $c->value;
        }
        $d->total();
        $googleConversions = is_finite($d->conv) ? $d->conv : null;

        $sales = self::byName($keywords, static fn (string $n): string => ExportReader::keywordText($clean($n)));
        $places = [];
        $keys = [];
        foreach ($d->keywords as $i => $k) {
            $keys[$i] = ExportReader::keywordText($clean($k->raw));
            $places[$keys[$i]] = ($places[$keys[$i]] ?? 0) + 1;
        }
        $matched = $several = $fewClicks = $notFound = 0;
        $spend = $matchedSpend = 0.0;
        $missing = [];
        foreach ($d->keywords as $i => $k) {
            $key = $keys[$i];
            $cost = is_finite($k->cost) ? $k->cost : 0.0;
            $spend += $cost;
            if ($places[$key] > 1) {
                $several++;
            } elseif (!isset($sales[$key])) {
                $notFound++;
                if ($cost > 0) {
                    $missing[] = [$k->raw, $cost];
                }
            } elseif (!self::sawTheClicks($sales[$key]['clicks'], $k->clicks)) {
                $fewClicks++;
            } else {
                $k->trackedConv = (float) $sales[$key]['conversions'];
                if ($hasValue) {
                    $k->trackedValue = $sales[$key]['revenue'];
                }
                $k->tracked = true;
                $matched++;
                $matchedSpend += $cost;
            }
        }
        unset($keys, $places, $sales);
        usort($missing, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        // Each campaign's keywords, read once: the keywords give the
        // campaign they belong to, so no campaign reads every keyword.
        $own = [];
        foreach ($d->keywords as $k) {
            if ($k->c !== null) {
                $own[spl_object_id($k->c)][] = $k;
            }
        }
        $byUtm = self::byName($campaigns, static fn (string $n): string => mb_strtolower(Numbers::trim($clean($n)), 'UTF-8'));
        $utm = $viaKeywords = $notMatched = 0;
        foreach ($d->campaigns as $c) {
            $key = mb_strtolower(Numbers::trim($clean($c->name)), 'UTF-8');
            $mine = $own[spl_object_id($c)] ?? [];
            if (isset($byUtm[$key]) && self::sawTheClicks($byUtm[$key]['clicks'], self::clicksOf($c, $mine))) {
                $c->trackedConv = (float) $byUtm[$key]['conversions'];
                if ($hasValue) {
                    $c->trackedValue = $byUtm[$key]['revenue'];
                }
                $c->tracked = true;
                $utm++;
                continue;
            }
            $spent = array_filter($mine, static fn (ExportKeyword $k): bool => $k->cost > 0);
            $allTracked = $c->keywordScopeMatches && $spent !== []
                && array_filter($spent, static fn (ExportKeyword $k): bool => !$k->tracked) === [];
            $contributors = $c->fromKw ? $mine : array_filter($mine, static fn (ExportKeyword $k): bool => is_finite($k->cost));
            if ($allTracked || $c->fromKw) {
                // The original keyword sum includes conversion-only rows. Unmatched
                // rows retain their Google count in trackedConv.
                $c->trackedConv = array_sum(array_map(static fn (ExportKeyword $k): float => is_finite($k->trackedConv) ? $k->trackedConv : 0.0, $contributors));
            }
            if ($allTracked) {
                if ($hasValue) {
                    $c->trackedValue = array_sum(array_map(static fn (ExportKeyword $k): float => is_finite($k->trackedValue) ? $k->trackedValue : 0.0, $contributors));
                }
                $c->tracked = true;
                $viaKeywords++;
            } else {
                $notMatched++;
            }
        }
        unset($own);

        self::counts($d, true);
        $levels = [
            'campaigns' => self::level(array_values(array_filter($d->campaigns, static fn (ExportCampaign $c): bool => is_finite($c->cost) && $c->cost > 0))),
            'keywords' => self::level(array_values(array_filter($d->keywords, static fn (ExportKeyword $k): bool => is_finite($k->cost) && $k->cost > 0))),
            'search_terms' => self::GOOGLE,
        ];
        $levels = ['account' => match ($d->costFrom) {
            'campaigns' => $levels['campaigns'],
            'keywords' => $levels['keywords'],
            default => self::GOOGLE,
        }] + $levels;
        $used = is_finite($d->conv) ? $d->conv : null;
        // Compared where the account's totals come from, or on the
        // keywords when none of those rows was matched.
        [$rows, $at] = $levels['account'] !== self::GOOGLE
            ? [$d->costFrom === 'campaigns' ? $d->campaigns : $d->keywords, $d->costFrom]
            : [$d->keywords, 'keywords'];
        $onMatched = ['rows' => 0, 'level' => $at, 'google_conversions' => 0.0, 'tracked_conversions' => 0.0];
        foreach ($rows as $r) {
            if ($r->tracked === true) {
                $onMatched['rows']++;
                $onMatched['google_conversions'] += is_finite($r->googleConv) ? $r->googleConv : 0.0;
                $onMatched['tracked_conversions'] += is_finite($r->trackedConv) ? $r->trackedConv : 0.0;
            }
        }
        self::counts($d, false);

        return [
            'keywords' => [
                'matched' => $matched,
                'in_several_places' => $several,
                'too_few_clicks' => $fewClicks,
                'not_found' => $notFound,
                'matched_spend_share' => $spend > 0 ? Numbers::round($matchedSpend / $spend * 10000) / 10000 : null,
                'not_found_by_spend' => array_map(static fn (array $m): string => $m[0], array_slice($missing, 0, 10)),
            ],
            'campaigns' => ['matched_by_utm_campaign' => $utm, 'matched_by_keywords' => $viaKeywords, 'not_matched' => $notMatched],
            'google_conversions' => $googleConversions,
            'conversions_used' => $used,
            'matched' => $onMatched,
            'judged_on' => $levels,
        ];
    }

    /**
     * Puts the tracked counts (true) or Google's (false) in each keyword's
     * and campaign's conversions and value, and works the totals out again.
     * Rows apply() did not see keep what they hold.
     */
    public static function counts(AccountExport $d, bool $tracked): void
    {
        foreach ([$d->keywords, $d->campaigns] as $rows) {
            foreach ($rows as $r) {
                if ($r->googleConv === null && $r->trackedConv === null) {
                    continue;
                }
                $r->conv = $tracked ? $r->trackedConv : $r->googleConv;
                $r->value = $tracked ? $r->trackedValue : $r->googleValue;
            }
        }
        $d->total();
    }

    /**
     * The check that says how the tracked sales compare with Google's count
     * on the rows matched, and whether the dates end too recently for every
     * sale to have arrived. It is scored with the others when a source is
     * named, so tracking that misses most sales lowers the score rather
     * than hiding behind a higher average cost per conversion.
     *
     * @param array<string, mixed> $matched apply()'s answer
     * @return array<string, mixed> a result as AccountAudit::audit() lists them
     */
    public static function gapCheck(array $matched, bool $salesMayStillArrive, string $source): array
    {
        $base = ['id' => self::GAP_CHECK, 'g' => 'Measurement', 'w' => 3, 't' => 'Prosper202 tracks the sales Google counts', 'leak' => '', 'rule' => true];
        $google = (float) $matched['matched']['google_conversions'];
        $tracked = (float) $matched['matched']['tracked_conversions'];
        $late = $salesMayStillArrive
            ? ' The dates end within the last ' . self::LATE_DAYS . ' days, so sales from those days may still arrive.'
            : '';
        if ($matched['matched']['rows'] === 0) {
            return $base + [
                's' => 'na',
                'need' => "Keywords or campaigns that $source's clicks in Prosper202 match (the same keyword text, or a utm_campaign of the campaign's name), with at least half of the clicks Google counted on them.",
            ];
        }
        $said = Numbers::text(Numbers::round($tracked)) . ' ' . ($tracked === 1.0 ? 'sale' : 'sales') . ' tracked against Google\'s '
            . Numbers::text(Numbers::round($google)) . ' ' . ($google === 1.0 ? 'conversion' : 'conversions') . ' on the ' . $matched['matched']['rows'] . ' ' . ($matched['matched']['level'] === 'campaigns' ? 'campaigns' : 'keywords') . ' matched.';
        if ($google >= self::GAP_MIN_CONVERSIONS && $tracked < self::GAP_SHARE * $google) {
            return $base + [
                's' => 'fail',
                'ev' => "$said Under half: the checks judged on Prosper202's sales see an average cost per conversion higher than Google's, and flag less as waste." . $late,
                'fix' => 'Find which count is right before acting on the waste checks. If sales are missing in Prosper202, check the postback or pixel that records them (Setup > Get Postback/Pixel). If Google counts conversions that are not sales, make only real sales Primary in Goals > Conversions in Google Ads.',
                'money' => null,
            ];
        }
        if ($salesMayStillArrive) {
            return $base + [
                's' => 'warn',
                'ev' => $said . $late,
                'fix' => 'Check again once those days are a week behind, or choose dates that end earlier, before pausing anything for having no sales.',
                'money' => null,
            ];
        }

        return $base + ['s' => 'pass', 'ev' => $said];
    }

    /**
     * Why Prosper202's count on the rows matched may be short of their
     * sales, each as a clause: the dates end too recently for every sale to
     * have arrived, or gapCheck() failed. The waste checks then ask for a
     * review, not a pause, of a matched row Google counted conversions on.
     *
     * @param array<string, mixed>|null $gap gapCheck()'s result
     * @return list<string>
     */
    public static function doubts(?array $gap, bool $salesMayStillArrive): array
    {
        $doubts = [];
        if ($salesMayStillArrive) {
            $doubts[] = 'the dates end within the last ' . self::LATE_DAYS . ' days, so sales from those days may still arrive';
        }
        if (($gap['s'] ?? null) === 'fail') {
            $doubts[] = 'Prosper202 tracked under half of the conversions Google counted on the rows matched';
        }

        return $doubts;
    }

    /** Did Prosper202 see enough of the clicks Google counted for its sales to stand for the row's? */
    private static function sawTheClicks(int $tracked, mixed $google): bool
    {
        return is_float($google) && is_finite($google) && $tracked >= self::MIN_CLICK_SHARE * $google;
    }

    /**
     * A campaign's clicks: its own report's, else its corroborated keyword total.
     *
     * @param list<ExportKeyword> $keywords
     */
    private static function clicksOf(ExportCampaign $c, array $keywords): float
    {
        if (is_finite($c->utmReportClicks)) {
            return $c->utmReportClicks;
        }
        if (!$c->keywordScopeMatches) {
            return NAN;
        }
        $sum = NAN;
        foreach ($keywords as $k) {
            if (is_finite($k->clicks)) {
                $sum = (is_finite($sum) ? $sum : 0.0) + $k->clicks;
            }
        }

        return $sum;
    }

    /**
     * Prosper202's rows with clicks, summed by the key the export is matched on.
     *
     * @param list<array{name: string, clicks: int, conversions: int, revenue: float}> $rows
     * @param callable(string): string $key
     * @return array<string, array{clicks: int, conversions: int, revenue: float}>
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
            $out[$k] ??= ['clicks' => 0, 'conversions' => 0, 'revenue' => 0.0];
            $out[$k]['clicks'] += $r['clicks'];
            $out[$k]['conversions'] += $r['conversions'];
            $out[$k]['revenue'] += $r['revenue'];
        }

        return $out;
    }

    /** @param list<ExportCampaign|ExportKeyword> $spent rows that spent */
    private static function level(array $spent): string
    {
        $tracked = count(array_filter($spent, static fn (\stdClass $r): bool => $r->tracked === true));

        return match (true) {
            $spent === [] || $tracked === 0 => self::GOOGLE,
            $tracked === count($spent) => self::PROSPER202,
            default => self::MIXED,
        };
    }
}
