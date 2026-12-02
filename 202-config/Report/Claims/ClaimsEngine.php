<?php

declare(strict_types=1);

namespace Prosper202\Report\Claims;

/**
 * The over-claim check's arithmetic, ported line for line from the
 * standalone JavaScript calculator (tests/Report/Claims/claims-calculator.js)
 * so the page, the API and the CLI answer what it answers:
 * ClaimsEngineParityTest runs both on the same inputs.
 *
 * Each ad platform claims a number of conversions against a pool of N real
 * sales. A platform's likely share is what it would keep if every sale two
 * platforms both claim were split evenly between them; the three overlap
 * guesses (independent, nested, spread) give the share and its range. No
 * visitor-level data is used, so the share is a model, not a count:
 * PlatformClaims puts it beside Prosper202's own count per source.
 *
 * One difference from the calculator: `otherRev` of 0 is used as 0. It reads
 * a 0 as "not given" and guessed the other sources' revenue from their share
 * of sales; Prosper202 knows it, and 0 is an answer.
 */
final class ClaimsEngine
{
    /**
     * What each platform counts by default, checked against each platform's
     * own docs (Dec 2026); null where no default could be confirmed.
     * The patterns are the calculator's, matched against a traffic source's name.
     */
    public const array PLATFORMS = [
        ['id' => 'meta', 're' => '/meta|facebook|instagram|\bfb\b|\big\b/i', 'name' => 'Meta', 'window' => '7-day click, 1-day engage-through, 1-day view', 'view' => true],
        ['id' => 'google', 're' => '/google|adwords|youtube|pmax|performance max/i', 'name' => 'Google Ads', 'window' => '30-day click; 3-day engaged view and 1-day view on video and display', 'view' => true],
        ['id' => 'tiktok', 're' => '/tik ?tok/i', 'name' => 'TikTok', 'window' => '7-day click, 1-day view', 'view' => true],
        ['id' => 'linkedin', 're' => '/linked ?in/i', 'name' => 'LinkedIn', 'window' => '30-day click, 7-day view', 'view' => true],
        ['id' => 'microsoft', 're' => '/microsoft|bing/i', 'name' => 'Microsoft Ads', 'window' => null, 'view' => false],
    ];

    private function __construct()
    {
    }

    /**
     * The ad platform a traffic source's name names, or null for one the
     * calculator does not know.
     *
     * @return array{id: string, name: string, window: ?string, view: bool}|null
     */
    public static function platformOf(string $name): ?array
    {
        foreach (self::PLATFORMS as $platform) {
            $matched = preg_match($platform['re'], $name);
            if ($matched === false) {
                throw new \LogicException('Platform pattern failed: ' . $platform['id']);
            }
            if ($matched === 1) {
                return ['id' => $platform['id'], 'name' => $platform['name'], 'window' => $platform['window'], 'view' => $platform['view']];
            }
        }

        return null;
    }

    /**
     * P(K = k) for K the number of the others claiming a sale, each
     * independently with its own p.
     *
     * @param list<float> $ps
     * @return list<float>
     */
    public static function poibin(array $ps): array
    {
        $d = [1.0];
        foreach ($ps as $p) {
            $n = array_fill(0, count($d) + 1, 0.0);
            foreach ($d as $k => $v) {
                $n[$k] += $v * (1 - $p);
                $n[$k + 1] += $v * $p;
            }
            $d = $n;
        }

        return $d;
    }

    /**
     * Each claim's likely share of a pool of $pool real sales, and its range.
     *
     * @param list<float> $claims
     * @return array{p: list<float>, ind: list<float>, nest: list<float>, spread: list<float>,
     *     lo: list<float>, hi: list<float>, unclaimed: float, capped: list<bool>}
     */
    public static function shares(array $claims, float $pool): array
    {
        $m = count($claims);
        $p = array_map(static fn (float $c): float => $pool > 0 ? min(1.0, max(0.0, $c) / $pool) : 0.0, $claims);

        // Independent: whether one platform claims a sale says nothing about another.
        $ind = [];
        foreach ($p as $i => $pi) {
            $others = [];
            foreach ($p as $j => $pj) {
                if ($j !== $i) {
                    $others[] = $pj;
                }
            }
            $split = 0.0;
            foreach (self::poibin($others) as $k => $v) {
                $split += $v / ($k + 1);
            }
            $ind[] = $pool * $pi * $split;
        }

        // Nested: the smaller platforms' sales are also claimed by every bigger one (the most overlap possible).
        $ord = [];
        foreach ($p as $i => $v) {
            $ord[] = [$v, $i];
        }
        usort($ord, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $nest = array_fill(0, $m, 0.0);
        $prev = 0.0;
        foreach ($ord as $k => [$v]) {
            $layer = $pool * ($v - $prev) / ($m - $k);
            for ($r = $k; $r < $m; $r++) {
                $nest[$ord[$r][1]] += $layer;
            }
            $prev = $v;
        }

        // Spread: as little overlap as the totals allow.
        $s = array_sum($p);
        $spread = array_map(static fn (float $v): float => $pool * ($s <= 1 ? $v : $v / $s), $p);

        $lo = [];
        $hi = [];
        foreach ($ind as $i => $v) {
            $lo[] = min($v, $nest[$i], $spread[$i]);
            $hi[] = max($v, $nest[$i], $spread[$i]);
        }
        $unclaimed = $pool;
        foreach ($p as $v) {
            $unclaimed *= 1 - $v;
        }

        return [
            'p' => $p,
            'ind' => $ind,
            'nest' => $nest,
            'spread' => $spread,
            'lo' => $lo,
            'hi' => $hi,
            'unclaimed' => $unclaimed,
            'capped' => array_map(static fn (float $c): bool => $c > $pool, $claims),
        ];
    }

    /**
     * The calculator's check(): each row's counted claim (less view-through when
     * $clickOnly), its likely share of the real sales and revenue, and the
     * claimed and likely cost per conversion and ROAS.
     *
     * A row is ['conv' => ?float, 'rev' => ?float, 'spend' => ?float,
     * 'view' => ?float]; null is the calculator's "not given".
     *
     * @param list<array{conv: ?float, rev: ?float, spend: ?float, view: ?float}> $rows
     * @param array{orders?: ?float, revenue?: ?float, other?: ?float, otherRev?: ?float, clickOnly?: bool} $opts
     * @return array{rows: list<array<string, mixed>>, clickOnly: bool, conv: ?array<string, mixed>, rev: ?array<string, mixed>, spend: ?float}
     */
    public static function check(array $rows, array $opts): array
    {
        $hasView = false;
        foreach ($rows as $r) {
            $hasView = $hasView || $r['view'] !== null;
        }
        $clickOnly = ($opts['clickOnly'] ?? false) && $hasView;

        foreach ($rows as &$r) {
            $view = $clickOnly && $r['view'] !== null ? $r['view'] : 0.0;
            $r['c'] = $r['conv'] !== null ? max(0.0, $r['conv'] - $view) : null;
            $r['revC'] = $r['rev'] !== null
                ? ($clickOnly && $r['view'] !== null && $r['conv'] !== null && $r['conv'] > 0 ? $r['rev'] * (1 - $r['view'] / $r['conv']) : $r['rev'])
                : null;
            $r['sc'] = null;
            $r['sr'] = null;
        }
        unset($r);

        $orders = ($opts['orders'] ?? 0) > 0 ? (float) $opts['orders'] : null;
        $revenue = ($opts['revenue'] ?? 0) > 0 ? (float) $opts['revenue'] : null;
        $other = ($opts['other'] ?? 0) > 0 ? (float) $opts['other'] : 0.0;
        $otherRev = $opts['otherRev'] ?? null;
        if ($otherRev === null) {
            $otherRev = $revenue !== null && $orders !== null && $other > 0 ? $revenue * $other / $orders : 0.0;
        }

        $conv = self::run($rows, 'c', 'sc', $orders, $other);
        $rev = self::run($rows, 'revC', 'sr', $revenue, max(0.0, (float) $otherRev));

        $spendTotal = 0.0;
        foreach ($rows as &$r) {
            $spend = $r['spend'];
            if ($spend !== null && $spend > 0) {
                $spendTotal += $spend;
                if ($r['c'] !== null && $r['c'] > 0) {
                    $r['cpaClaim'] = $spend / $r['c'];
                }
                if ($r['sc'] !== null && $r['sc']['est'] > 0) {
                    $r['cpaReal'] = $spend / $r['sc']['est'];
                    $r['cpaRealLo'] = $r['sc']['hi'] > 0 ? $spend / $r['sc']['hi'] : null;
                    $r['cpaRealHi'] = $r['sc']['lo'] > 0 ? $spend / $r['sc']['lo'] : null;
                }
                if ($r['revC'] !== null) {
                    $r['roasClaim'] = $r['revC'] / $spend;
                }
                if ($r['sr'] !== null) {
                    $r['roasReal'] = $r['sr']['est'] / $spend;
                    $r['roasRealLo'] = $r['sr']['lo'] / $spend;
                    $r['roasRealHi'] = $r['sr']['hi'] / $spend;
                }
            }
            $r['viewShare'] = $r['view'] !== null && $r['conv'] !== null && $r['conv'] > 0 ? $r['view'] / $r['conv'] : null;
        }
        unset($r);

        return ['rows' => $rows, 'clickOnly' => $clickOnly, 'conv' => $conv, 'rev' => $rev, 'spend' => $spendTotal > 0 ? $spendTotal : null];
    }

    /**
     * One measure's shares: the rows with a value under $key, against
     * $total less $other. Writes each such row's result under $out.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{total: float, pool: float, other: float, sum: float, ratio: float, ratioPool: ?float, unclaimed: float, credited: float}|null
     */
    private static function run(array &$rows, string $key, string $out, ?float $total, float $other): ?array
    {
        $listed = [];
        foreach ($rows as $i => $r) {
            if ($r[$key] !== null) {
                $listed[] = $i;
            }
        }
        if ($total === null || $listed === []) {
            return null;
        }
        $pool = max(0.0, $total - $other);
        $claims = array_map(static fn (int $i): float => (float) $rows[$i][$key], $listed);
        $sum = array_sum($claims);
        $sh = self::shares($claims, $pool);
        foreach ($listed as $n => $i) {
            $claim = $claims[$n];
            $rows[$i][$out] = [
                'est' => $sh['ind'][$n],
                'lo' => $sh['lo'][$n],
                'hi' => $sh['hi'][$n],
                'ratio' => $sh['ind'][$n] > 0 ? $claim / $sh['ind'][$n] : null,
                'ratioLo' => $sh['hi'][$n] > 0 ? $claim / $sh['hi'][$n] : null,
                'ratioHi' => $sh['lo'][$n] > 0 ? $claim / $sh['lo'][$n] : null,
                'capped' => $sh['capped'][$n],
            ];
        }

        return [
            'total' => $total,
            'pool' => $pool,
            'other' => $other,
            'sum' => $sum,
            'ratio' => $sum / $total,
            'ratioPool' => $pool > 0 ? $sum / $pool : null,
            'unclaimed' => $sh['unclaimed'],
            'credited' => array_sum($sh['ind']),
        ];
    }
}
