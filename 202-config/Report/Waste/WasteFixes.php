<?php

declare(strict_types=1);

namespace Prosper202\Report\Waste;

use Prosper202\Report\TsvCell;

/**
 * The waste rows of a breakdown as lists to paste into each ad platform:
 * Google Ads, Meta, TikTok and Microsoft Advertising. What a list is depends
 * on what the breakdown's rows are (kindOf()): search terms become negative
 * keywords, placements an exclusion list, locations and devices targeting
 * changes, IPs an IP exclusion list, and the rest rows to pause or bid down.
 * Only the rows called waste are listed: those chosen so that, by the
 * model, at most one in ten of them is within its target after all
 * (WasteScorer), and only a row none of whose clicks converted is put on a
 * list that stops its traffic (WasteScorer's cut): a row that converted is
 * bid down.
 *
 * A row's name is the visitor's or the platform's text: every line is one
 * line, with no tab or control character in it, so a pasted list cannot run
 * one row into the next.
 */
final class WasteFixes
{
    public const array PLATFORMS = ['google', 'meta', 'tiktok', 'microsoft'];

    public const array PLATFORM_NAMES = [
        'google' => 'Google Ads',
        'meta' => 'Meta Ads',
        'tiktok' => 'TikTok Ads',
        'microsoft' => 'Microsoft Advertising',
    ];

    /** Breakdown dimension => what its rows are; a dimension not listed is `other`. */
    private const array KINDS = [
        'keyword' => 'search', 'utm_term' => 'search',
        'c1' => 'placement', 'c2' => 'placement', 'c3' => 'placement', 'c4' => 'placement',
        'referer' => 'placement', 'referer_url' => 'placement',
        'country' => 'geo', 'region' => 'geo', 'city' => 'geo',
        'device_type' => 'device', 'device' => 'device', 'platform' => 'device', 'browser' => 'device',
        'text_ad' => 'ad', 'utm_content' => 'ad',
        'utm_campaign' => 'ad_campaign',
        'ip' => 'ip',
        'ppc_account' => 'source', 'ppc_network' => 'source', 'utm_source' => 'source', 'utm_medium' => 'source',
        'publisher' => 'source', 'publisher_link' => 'source',
    ];

    private const array TARGETING_LABELS = [
        'country' => 'Country', 'region' => 'Region', 'city' => 'City',
        'device_type' => 'Device', 'device' => 'Device model', 'platform' => 'Operating system', 'browser' => 'Browser',
    ];

    private const string NOTHING_SURE = 'Nothing here is sure enough yet to be called wasting money.';
    private const string NO_NAME = 'The rows wasting money have no name to paste: '
        . 'their clicks recorded none for this breakdown.';

    private function __construct()
    {
    }

    public static function kindOf(string $dimension): string
    {
        return self::KINDS[$dimension] ?? 'other';
    }

    /**
     * Each platform's lists, in PLATFORMS order (or only $only's): a list is
     * a title, where to paste it, its text (one row a line), how many rows,
     * and the overspend they account for. `overlaps` marks a list whose
     * rows other lists also cover (phrase negatives), so its saving is not
     * added to theirs. A platform that takes nothing from this breakdown
     * has no lists and a note saying why.
     *
     * An exact negative is left out when it would also match a row that is
     * not cut (a row that is not waste, one bid down, or one never judged):
     * "[free shoes]" and "free shoes" are separate rows, and one negative.
     * A breakdown cut at its costliest rows has rows nobody judged: the
     * caller passes the exactKeyOf() of those that are in exactKeys() as
     * $keptKeys, or $unchecked when it could not read them all, and then
     * no exact negative is listed; $keptKeys also holds those of the rows
     * that converted among the clicks the report leaves out. Keys, not
     * rows: up to 100,000 rows' names at their column's width do not fit in
     * a request's memory. $cutsUnchecked says the clicks the report leaves
     * out could not all be read for conversions, so any cut row may have
     * converted: no cut is listed at all.
     *
     * @param list<array<string, mixed>> $scored WasteScorer::score()'s rows
     * @param list<array<string, mixed>> $drains WasteScorer::wordDrains()'s phrases
     * @param list<string>|null $only
     * @param list<array<string, mixed>> $unjudged the breakdown's rows score() left out (no spend and no
     *     conversions)
     * @param bool $unchecked rows past the cut were not all read
     * @param bool $cutsUnchecked the left-out clicks were not all read for conversions
     * @param array<string, true> $keptKeys exactKeyOf()s of rows not read that no exact negative may match
     * @return array<string, array{name: string, lists: list<array<string, mixed>>, note: ?string}>
     */
    public static function forPlatforms(
        string $dimension,
        array $scored,
        array $drains,
        ?array $only = null,
        array $unjudged = [],
        bool $unchecked = false,
        bool $cutsUnchecked = false,
        array $keptKeys = []
    ): array {
        $waste = array_values(array_filter(
            $scored,
            static fn (array $r): bool => $r['verdict'] === WasteScorer::VERDICT_WASTE
                && !($cutsUnchecked && $r['action'] === WasteScorer::ACTION_CUT)
        ));
        $cuts = array_values(array_filter($waste, static fn (array $r): bool => $r['action'] === WasteScorer::ACTION_CUT));
        if ($cutsUnchecked) {
            $drains = [];
        }
        // Only an exact negative reads these.
        $kept = [];
        if (self::kindOf($dimension) === 'search') {
            $kept = $keptKeys;
            foreach ($scored as $r) {
                if ($r['verdict'] !== WasteScorer::VERDICT_WASTE || $r['action'] !== WasteScorer::ACTION_CUT) {
                    $kept[self::exactKey($r)] = true;
                }
            }
            foreach ($unjudged as $r) {
                $kept[self::exactKey($r)] = true;
            }
        }
        $out = [];
        foreach ($only ?? self::PLATFORMS as $platform) {
            [$lists, $note] = self::listsFor($platform, $dimension, $waste, $cuts, $drains, $kept, $unchecked);
            $generic = $note === null || str_starts_with($note, self::NOTHING_SURE) || str_starts_with($note, self::NO_NAME);
            if ($cutsUnchecked && $generic) {
                // A platform's own refusal (no keyword targeting, no IP exclusions) still stands.
                $note = 'No row is listed to cut: the clicks this report leaves out were too many to check '
                    . 'for conversions. Narrow the window or the filters.';
            }
            $out[$platform] = ['name' => self::PLATFORM_NAMES[$platform], 'lists' => $lists, 'note' => $note];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $waste
     * @param list<array<string, mixed>> $cuts
     * @param list<array<string, mixed>> $drains
     * @param array<string, true> $kept exactKey()s of the rows no exact negative may match
     * @param bool $unchecked no exact negative: rows past the cut were not all read
     * @return array{0: list<array<string, mixed>>, 1: ?string}
     */
    private static function listsFor(
        string $platform,
        string $dimension,
        array $waste,
        array $cuts,
        array $drains,
        array $kept,
        bool $unchecked
    ): array {
        $searchPlatform = $platform === 'google' || $platform === 'microsoft';
        $google = $platform === 'google';
        $lists = [];
        $note = null;

        switch (self::kindOf($dimension)) {
            case 'search':
                if (!$searchPlatform) {
                    return [[], self::PLATFORM_NAMES[$platform] . ' has no keyword targeting to paste these into: they are for Google Ads and Microsoft Advertising.'];
                }
                $pasteTerms = [];
                $coveredSpend = [];
                foreach ($unchecked ? [] : $cuts as $row) {
                    $key = self::exactKey($row);
                    if ($key === '' || isset($kept[$key])) {
                        continue;
                    }
                    $coveredSpend[$key] = ($coveredSpend[$key] ?? 0.0) + (float) $row['overspend'];
                    $term = self::exactTerm($row);
                    if (!$google || self::canPasteGoogleNegative($term)) {
                        $pasteTerms[$key] ??= $term;
                    }
                }
                $exact = [];
                foreach ($pasteTerms as $key => $term) {
                    $exact[] = ['[' . $term . ']', $coveredSpend[$key]];
                }
                $lists[] = self::listOf(
                    'Negative keywords, exact match',
                    $google
                        ? 'Google Ads: Keywords › Negative keywords › + › Add to a negative keyword list, then paste'
                        : 'Microsoft Advertising: Keywords › Negative keywords › Add, then paste',
                    $exact
                );
                if ($drains !== []) {
                    $phrases = [];
                    foreach ($drains as $d) {
                        $p = self::oneLine(str_replace('"', '', (string) $d['phrase']));
                        if ($p !== '' && (!$google || self::canPasteGoogleNegative($p))) {
                            $phrases[] = ['"' . $p . '"', (float) $d['overspend']];
                        }
                    }
                    $lists[] = [
                        'title' => 'Negative keywords, phrase match (words that drain spend)',
                        'where' => 'Add to the same negative keyword list. Each blocks every search containing it.',
                        'text' => implode("\n", array_column($phrases, 0)),
                        'count' => count($phrases),
                        'saves' => round(array_sum(array_column($phrases, 1)), 2),
                        'overlaps' => true,
                    ];
                }
                $lists[] = self::listOf(
                    'Keywords to pause or bid down',
                    $google
                        ? 'Google Ads: Keywords view. If this column holds your keywords (not search terms), pause the cuts and lower the bids on the rest.'
                        : 'Microsoft Advertising: Keywords view. If this column holds your keywords (not search terms), pause the cuts and lower the bids on the rest.',
                    self::lines($waste, null, static fn (array $r): string => self::actionText($r, 'Pause'))
                );
                break;

            case 'placement':
                if ($searchPlatform) {
                    $lists[] = self::listOf(
                        'Placement exclusion list',
                        $google
                            ? 'Google Ads: Tools › Shared library › Exclusion lists › + › Placements, then paste'
                            : 'Microsoft Advertising: Tools › Exclusion lists, then paste',
                        self::lines($cuts)
                    );
                } else {
                    $lists[] = self::listOf(
                        'Placements to turn off',
                        $platform === 'meta'
                            ? 'Ads Manager: Ad set › Placements › Manual placements, then untick these'
                            : 'TikTok Ads Manager: Ad group › Placements › Select placement, then untick these',
                        self::lines($cuts)
                    );
                }
                $bids = array_values(array_filter($waste, static fn (array $r): bool => $r['action'] === WasteScorer::ACTION_BID_DOWN));
                if ($bids !== []) {
                    $lists[] = self::listOf(
                        'Placements to bid down',
                        $searchPlatform ? 'Placements view: set the bid adjustment shown' : 'Move these to an ad set or ad group of their own with a lower bid or budget',
                        self::lines($bids, null, static fn (array $r): string => self::actionText($r, 'Exclude'))
                    );
                }
                break;

            case 'geo':
            case 'device':
                $label = self::TARGETING_LABELS[$dimension] ?? 'Target';
                $exclude = $dimension === 'device_type' ? '-100%' : 'Exclude';
                $lists[] = self::listOf(
                    'Targeting and bid adjustments',
                    match (true) {
                        $google => 'Google Ads: set them in Locations, Devices and Ad schedule. -100% means exclude.',
                        $platform === 'microsoft' => 'Microsoft Advertising: set them in Locations and Devices. -100% means exclude.',
                        $platform === 'meta' => 'Ads Manager: edit the targeting in each ad set. Meta takes no bid adjustment: exclude the cuts and move the rest to a lower budget.',
                        default => 'TikTok Ads Manager: edit the targeting in each ad group. TikTok takes no bid adjustment: exclude the cuts and move the rest to a lower budget.',
                    },
                    self::lines(
                        $waste,
                        static fn (string $n): string => $label . ': ' . $n,
                        static fn (array $r): string => self::actionText($r, $exclude)
                    )
                );
                break;

            case 'ip':
                if (!$searchPlatform) {
                    return [[], self::PLATFORM_NAMES[$platform] . ' takes no IP exclusions: these are for Google Ads and Microsoft Advertising.'];
                }
                $lists[] = self::listOf(
                    'IP exclusions',
                    $google
                        ? 'Google Ads: Campaign › Settings › Additional settings › IP exclusions, then paste (500 a campaign at most)'
                        : 'Microsoft Advertising: Campaign › Settings › Advanced settings › IP exclusions, then paste',
                    self::lines($cuts)
                );
                break;

            case 'ad':
            case 'ad_campaign':
                $isCampaign = self::kindOf($dimension) === 'ad_campaign';
                $lists[] = self::listOf(
                    $isCampaign ? 'Campaigns to pause or cut back' : 'Ads to pause or cut back',
                    match ($platform) {
                        'meta' => $isCampaign ? 'Ads Manager: Campaigns tab' : 'Ads Manager: Ads tab',
                        'tiktok' => $isCampaign ? 'TikTok Ads Manager: Campaign tab' : 'TikTok Ads Manager: Ad tab',
                        'microsoft' => $isCampaign ? 'Microsoft Advertising: Campaigns view' : 'Microsoft Advertising: Ads view',
                        default => $isCampaign ? 'Google Ads: Campaigns view' : 'Google Ads: Ads view',
                    },
                    self::lines($waste, null, static fn (array $r): string => self::budgetText($r))
                );
                break;

            case 'source':
                $lists[] = self::listOf(
                    'Sources to pause or cut back',
                    'These are traffic sources, not one platform\'s settings: pause the cuts and lower the budget of the rest where you buy them.',
                    self::lines($waste, null, static fn (array $r): string => self::budgetText($r))
                );
                break;

            default:
                $lists[] = self::listOf(
                    'Rows to cut or bid down',
                    'Where the traffic to these is bought: pause the cuts and lower the bids or budget of the rest.',
                    self::lines($waste, null, static fn (array $r): string => self::budgetText($r))
                );
        }

        $lists = array_values(array_filter($lists, static fn (array $l): bool => $l['count'] > 0));
        if ($lists === [] && $note === null) {
            $note = $waste === [] ? self::NOTHING_SURE : self::NO_NAME;
        }

        return [$lists, $note];
    }

    /**
     * @param list<array{0: string, 1: float}> $lines
     * @return array<string, mixed>
     */
    private static function listOf(string $title, string $where, array $lines): array
    {
        return [
            'title' => $title,
            'where' => $where,
            'text' => implode("\n", array_column($lines, 0)),
            'count' => count($lines),
            'saves' => round(array_sum(array_column($lines, 1)), 2),
            'overlaps' => false,
        ];
    }

    /**
     * One pasted line per row with a usable name, with the overspend it
     * accounts for.
     *
     * @param list<array<string, mixed>> $rows
     * @param (callable(string): string)|null $name the line's text from the row's name
     * @param (callable(array<string, mixed>): string)|null $action a second cell after the name (TsvCell)
     * @return list<array{0: string, 1: float}>
     */
    private static function lines(array $rows, ?callable $name = null, ?callable $action = null): array
    {
        $out = [];
        foreach ($rows as $row) {
            $text = self::oneLine(is_scalar($row['name'] ?? null) ? (string) $row['name'] : '');
            if ($text === '') {
                continue;
            }
            $line = $name === null ? $text : self::oneLine($name($text));
            if ($line === '') {
                continue;
            }
            if ($action !== null) {
                // Two cells a spreadsheet may read: a visitor's =HYPERLINK(...) is written as text.
                $line = TsvCell::line([$line, $action($row)]);
            }
            $out[] = [$line, (float) $row['overspend']];
        }

        return $out;
    }

    /** A row's name as an exact negative's text: one line, without match-type brackets or quotes. */
    private static function exactTerm(array $row): string
    {
        $name = is_scalar($row['name'] ?? null) ? (string) $row['name'] : '';

        return self::oneLine(str_replace(['[', ']', '"'], ' ', self::oneLine($name)));
    }

    /** Google shared negatives allow at most 80 characters and 10 words and reject or rewrite some symbols. */
    private static function canPasteGoogleNegative(string $term): bool
    {
        return mb_strlen($term, 'UTF-8') <= 80
            && preg_match('/(?:\S+\s+){10}\S/u', $term) === 0
            && strpbrk($term, ',!@%^()={};~`<>?\\|') === false
            && preg_match(WasteScorer::SITE_OPERATOR_PATTERN, $term) === 0
            && preg_match('/(?:^|\s)(?:-|OR(?:\s|$))|\+/iu', $term) === 0;
    }

    /** Match terms conservatively across platforms, including periods Google Ads ignores. */
    private static function exactKey(array $row): string
    {
        return mb_strtolower(self::oneLine(str_replace('.', '', self::exactTerm($row))), 'UTF-8');
    }

    /** exactKey() of a row named $name. */
    public static function exactKeyOf(string $name): string
    {
        return self::exactKey(['name' => $name]);
    }

    /**
     * What the exact list's negatives match: a row past the cut with one of
     * these keys must reach forPlatforms() as never judged.
     *
     * @param list<array<string, mixed>> $scored WasteScorer::score()'s rows
     * @return array<string, true>
     */
    public static function exactKeys(array $scored): array
    {
        $keys = [];
        foreach ($scored as $r) {
            if ($r['verdict'] === WasteScorer::VERDICT_WASTE && $r['action'] === WasteScorer::ACTION_CUT) {
                $key = self::exactKey($r);
                if ($key !== '') {
                    $keys[$key] = true;
                }
            }
        }

        return $keys;
    }

    /** A row's bid change for a list that also cuts: $cut for a cut, else the adjustment. */
    private static function actionText(array $row, string $cut): string
    {
        return $row['action'] === WasteScorer::ACTION_CUT ? $cut : 'Bid ' . (int) $row['bid_adjust'] . '%';
    }

    private static function budgetText(array $row): string
    {
        return $row['action'] === WasteScorer::ACTION_CUT ? 'Pause' : 'Cut budget ' . abs((int) $row['bid_adjust']) . '%';
    }

    /** Text as one pasted line: no tab, newline or other control character, spaces collapsed. */
    public static function oneLine(string $text): string
    {
        $clean = preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $text);
        if ($clean === null) {
            // Not valid UTF-8: keep the printable ASCII.
            $clean = (string) preg_replace('/[^\x20-\x7E]+/', ' ', $text);
        }

        return trim((string) preg_replace('/ {2,}/', ' ', $clean));
    }
}
