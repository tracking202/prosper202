<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\ShowRows;
use Prosper202\Database\Connection;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteScorer;
use Prosper202\Spend\LedgerCost;
use Prosper202\Statistics\RatePrior;

/**
 * ChatGPT Ads results by ad group, for an account that keeps one theme of
 * context hints to an ad group (or one hint to an ad group): OpenAI shows
 * no hint an ad matched, so the ad group is the finest place a hint's
 * results can be read. Spend and OpenAI's clicks come from the spend ledger,
 * OpenAI's goal conversions from its daily insights, and Prosper202's clicks
 * and leads from the clicks whose ad_id names the ad (LedgerCost::sets()).
 *
 * Each ad group's cost per goal event is shown pooled toward its campaign,
 * and the campaign's toward the account: one prior goal event at the
 * parent's cost, so an ad group with little spend reads near its campaign
 * rather than at 0 or at one lucky sale. Verdicts against breakeven read
 * each ad group as the Waste report reads its rows (WasteScorer): by a
 * RatePrior fitted to the other ad groups' goal events per unit of spend,
 * leaving out the ad group's own fold, so no ad group vouches for itself.
 * Losing at 90% sure, at the prior's envelope, that its cost per goal event
 * is above breakeven; making money at 90% sure it is under breakeven by
 * WasteModel::WINNER_MARGIN with at least two goal events; a warning once
 * it has spent WARN_TIMES breakeven with no goal event. No early winners.
 */
final class AdGroupThemes
{
    public const string INCOMPLETE = 'Conversion data is incomplete for some ads. Check the sync and whether an ad changed campaigns, groups or currencies during this window.';
    public const string UNALIGNED = 'The reporting time zone is missing, mixed or splits a UTC hour. Spend uses whole hourly buckets and may include or omit part of a day. Cost per goal, verdicts and delivery-gap warnings are unavailable.';
    public const string PLATFORM = 'openai_ads';
    public const int LIMIT = 50;
    public const float SURE = 0.9;
    public const int WARN_TIMES = 3;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @param string|null $breakeven cost per goal event at which an ad group breaks even, in the account currency
     *        (GoalValue's), or null for figures without verdicts
     * @return array<string, mixed>
     */
    public function read(int $userId, int $from, int $to, ?string $campaignRef, ?string $breakeven, bool $aligned = true): array
    {
        $currency = RowCurrency::knownOf($this->conn, $userId);
        $ads = $this->ledger($userId, $from, $to, $currency, $campaignRef);
        $other = $this->otherCurrencyRows($userId, $from, $to, $currency, $campaignRef);
        // Local clicks have only an ad ID. Platform observations also
        // identify the account, but cannot distinguish a move between groups.
        $clickRefs = $goalRefs = [];
        foreach ($ads as $ad) {
            if ($ad['unique_click']) {
                $clickRefs[] = $ad['ad_ref'];
            }
            if ($ad['unique_goal']) {
                $goalRefs[self::adKey($ad)] = $ad['ad_ref'];
            }
        }
        [$goals, $days] = $this->goals($userId, $from, $to, $goalRefs);
        $missing = $this->missingDays($userId, $from, $to, $currency, $campaignRef, $days);
        $ours = $this->ours($userId, $from, $to, $currency, $clickRefs);
        $groups = [];
        $campaigns = [];
        $account = ['spend' => 0.0, 'goal' => 0];
        foreach ($ads as $ad) {
            $ref = self::adKey($ad);
            $key = serialize([$ad['account_ref'], $ad['campaign_ref'], $ad['ad_group_ref']]);
            $groups[$key] ??= [
                'account_ref' => $ad['account_ref'],
                'campaign_ref' => $ad['campaign_ref'], 'ad_group_ref' => $ad['ad_group_ref'], 'ads' => 0, 'spend' => 0.0,
                'impressions' => 0, 'platform_clicks' => 0, 'clicks' => 0, 'leads' => 0, 'income' => 0.0, 'other_income' => [], 'goal' => 0,
            ];
            $g = &$groups[$key];
            $g['ads']++;
            if (isset($missing[$ref])) {
                $g['incomplete'] = true;
            }
            $g['spend'] += $ad['spend'];
            $g['impressions'] += $ad['impressions'];
            $g['platform_clicks'] += $ad['platform_clicks'];
            $g['goal'] += $goals[$ref] ?? 0;
            $g['clicks'] += $ours[$ad['ad_ref']]['clicks'] ?? 0;
            $g['leads'] += $ours[$ad['ad_ref']]['leads'] ?? 0;
            $g['income'] += $ours[$ad['ad_ref']]['income'] ?? 0.0;
            $g['other_income'] = ClickCurrencies::add($g['other_income'], $ours[$ad['ad_ref']]['other_income'] ?? []);
            unset($g);
            $account['spend'] += $ad['spend'];
            $account['goal'] += $goals[$ref] ?? 0;
        }
        // A partially synced group contributes neither spend nor goals to
        // another group's baseline. Its actual spend remains in the totals.
        $complete = array_filter($groups, static fn (array $g): bool => empty($g['incomplete']));
        $sample = ['spend' => 0.0, 'goal' => 0];
        foreach ($complete as $g) {
            $campaign = serialize([$g['account_ref'], $g['campaign_ref']]);
            $campaigns[$campaign] ??= ['spend' => 0.0, 'goal' => 0];
            $campaigns[$campaign]['spend'] += $g['spend'];
            $campaigns[$campaign]['goal'] += $g['goal'];
            $sample['spend'] += $g['spend'];
            $sample['goal'] += $g['goal'];
        }
        $accountCost = $sample['goal'] > 0 ? $sample['spend'] / $sample['goal'] : null;
        $campaignCost = [];
        foreach ($campaigns as $ref => $c) {
            $campaignCost[$ref] = self::pooled($c['goal'], $c['spend'], $accountCost);
        }
        $b = $breakeven === null ? null : (float) $breakeven;
        $priors = $aligned && $b !== null && $b > 0 ? self::priors($complete, $sample, $b) : null;
        $rows = [];
        foreach ($groups as $g) {
            $prior = $priors === null || !empty($g['incomplete']) ? null : $priors[self::fold($g)];
            $row = $this->judged($g, $campaignCost[serialize([$g['account_ref'], $g['campaign_ref']])] ?? $accountCost, $b, $prior);
            if (!empty($g['incomplete'])) {
                $row['goal_events'] = null;
            }
            if (!$aligned || !empty($g['incomplete'])) {
                $row['cost_per_goal'] = $row['cost_per_goal_range'] = $row['pooled_cost_per_goal'] = null;
            }
            $rows[] = $row;
        }
        usort($rows, static fn (array $x, array $y): int => [$y['spend'], $x['ad_group_ref'], $x['account_ref'], $x['campaign_ref']]
            <=> [$x['spend'], $y['ad_group_ref'], $y['account_ref'], $y['campaign_ref']]);
        $shown = array_slice($rows, 0, self::LIMIT);
        foreach ($shown as $index => $row) {
            $shown[$index]['spend'] = self::ledgerAmount($row['spend']);
        }
        $notes = self::notes($rows, $groups, $b, $other, $currency);
        if (count($clickRefs) < count($ads)) {
            $notes[] = 'Local clicks, leads and income exclude ambiguous ad IDs shared by multiple accounts or groups.';
        }
        if (count($goalRefs) < count($ads)) {
            $notes[] = 'An ad has multiple campaigns, groups or currencies in this account. Daily conversions cannot be split between them. Choose a narrower date range.';
        }
        if ($missing !== []) {
            $notes[] = self::INCOMPLETE;
        }
        if (!$aligned) {
            $notes[] = self::UNALIGNED;
        }

        return [
            'currency' => $currency,
            'from' => $from,
            'to' => $to,
            'breakeven' => $breakeven,
            'ad_groups' => $shown,
            'more' => count($rows) - count($shown),
            'totals' => $this->totals($groups, $account, $ads !== [] && $missing === []),
            'other_currency_rows' => $other,
            'notes' => $notes,
        ];
    }

    /** @param array<string, mixed> $row */
    private static function adKey(array $row): string
    {
        return serialize([(string) $row['account_ref'], (string) $row['ad_ref']]);
    }

    /**
     * Detect ambiguous assignments across the window before filtering.
     * Narrowing to a campaign cannot make a shared ad ID unique.
     *
     * @return list<array{ad_ref: string, account_ref: string, campaign_ref: string, ad_group_ref: string, spend: float, impressions: int, platform_clicks: int, unique_click: bool, unique_goal: bool}>
     */
    private function ledger(int $userId, int $from, int $to, string $currency, ?string $campaignRef): array
    {
        $stmt = $this->conn->prepareRead('SELECT * FROM (
                SELECT account_ref, ad_ref, campaign_ref, ad_group_ref, currency,
                    COUNT(*) OVER (PARTITION BY LOWER(RTRIM(ad_ref))) AS click_targets,
                    COUNT(*) OVER (PARTITION BY account_ref, ad_ref) AS goal_targets,
                    SUM(spend) AS spend, SUM(impressions) AS impressions, SUM(platform_clicks) AS platform_clicks
                FROM 202_spend_ledger WHERE user_id = ? AND platform = ? AND hour_start >= ? AND hour_start <= ?
                GROUP BY account_ref, ad_ref, campaign_ref, ad_group_ref, currency
            ) targets WHERE currency = ?' . ($campaignRef === null ? '' : ' AND campaign_ref = ?'));
        $params = [$userId, self::PLATFORM, $from, $to, $currency];
        if ($campaignRef !== null) {
            $params[] = $campaignRef;
        }
        $this->conn->bind($stmt, 'isiis' . ($campaignRef === null ? '' : 's'), $params);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $out[] = [
                'unique_click' => (int) $r['click_targets'] === 1,
                'unique_goal' => (int) $r['goal_targets'] === 1,
                'ad_ref' => (string) $r['ad_ref'],
                'account_ref' => (string) $r['account_ref'],
                'campaign_ref' => (string) $r['campaign_ref'],
                'ad_group_ref' => (string) $r['ad_group_ref'],
                'spend' => (float) $r['spend'],
                'impressions' => (int) $r['impressions'],
                'platform_clicks' => (int) $r['platform_clicks'],
            ];
        }

        return $out;
    }

    private function otherCurrencyRows(int $userId, int $from, int $to, string $currency, ?string $campaignRef): int
    {
        $stmt = $this->conn->prepareRead('SELECT COUNT(*) AS n FROM 202_spend_ledger WHERE user_id = ? AND platform = ? AND currency <> ?'
            . ' AND hour_start >= ? AND hour_start <= ?' . ($campaignRef === null ? '' : ' AND campaign_ref = ?'));
        $params = [$userId, self::PLATFORM, $currency, $from, $to];
        if ($campaignRef !== null) {
            $params[] = $campaignRef;
        }
        $this->conn->bind($stmt, 'issii' . ($campaignRef === null ? '' : 's'), $params);

        return (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
    }

    /**
     * OpenAI's goal conversions by ad, on the days the window covers in the
     * zone each day was reported in.
     *
     * @param array<string, string> $goalRefs
     * @return array{array<string, int>, array<string, array<string, int>>}
     */
    private function goals(int $userId, int $from, int $to, array $goalRefs): array
    {
        $out = [];
        $days = [];
        $adRefs = array_values(array_unique($goalRefs));
        foreach (array_chunk($adRefs, 500) as $chunk) {
            $stmt = $this->conn->prepareRead('SELECT account_ref, ad_ref, day, timezone, conversions FROM 202_ad_platform_conversions'
                . ' WHERE user_id = ? AND platform = ? AND ad_ref IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')'
                . ' AND day >= ? AND day <= ?');
            $lo = gmdate('Y-m-d', $from - 86400);
            $hi = gmdate('Y-m-d', $to + 86400);
            $this->conn->bind($stmt, 'is' . str_repeat('s', count($chunk)) . 'ss', [$userId, self::PLATFORM, ...$chunk, $lo, $hi]);
            foreach ($this->conn->fetchAll($stmt) as $r) {
                $start = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $r['day'], new \DateTimeZone((string) $r['timezone']));
                if ($start === false) {
                    throw new \UnexpectedValueException('an OpenAI insights row has a day that does not read: ' . (string) $r['day']);
                }
                // Resolve the next midnight independently, even if this day began at 01:00.
                $tomorrow = $start->setTime(12, 0)->modify('+1 day')->format('Y-m-d');
                $end = (new \DateTimeImmutable($tomorrow, $start->getTimezone()))->getTimestamp();
                if ($start->getTimestamp() < $from || $end - 1 > $to) {
                    continue;
                }
                $ref = self::adKey($r);
                if (!isset($goalRefs[$ref])) {
                    continue;
                }
                $out[$ref] = ($out[$ref] ?? 0) + (int) $r['conversions'];
                $days[$ref][$start->getTimestamp()] = $end;
            }
        }

        return [$out, $days];
    }

    /**
     * Each spend hour needs an observation for its ad and reporting day.
     * An explicit zero counts. A missing row or a pending refresh does not.
     * Stream the hours so memory stays proportional to the daily observations.
     *
     * @param array<string, array<string, int>> $days
     * @return array<string, true>
     */
    private function missingDays(int $userId, int $from, int $to, string $currency, ?string $campaignRef, array $days): array
    {
        $stmt = $this->conn->prepareRead('SELECT c.account_ref, MIN(s.conversions_from) AS owed
            FROM 202_ad_connections c INNER JOIN 202_ad_spend_sync s
              ON s.user_id = c.user_id AND s.connection_id = c.connection_id
            WHERE c.user_id = ? AND c.platform = ? AND c.deleted_at IS NULL AND s.conversions_from IS NOT NULL
            GROUP BY c.account_ref');
        $this->conn->bind($stmt, 'is', [$userId, self::PLATFORM]);
        $owed = array_column($this->conn->fetchAll($stmt), 'owed', 'account_ref');
        $stmt = $this->conn->prepareRead('SELECT account_ref, ad_ref, hour_start FROM 202_spend_ledger
            WHERE user_id = ? AND platform = ? AND currency = ? AND hour_start >= ? AND hour_start <= ?'
            . ($campaignRef === null ? '' : ' AND campaign_ref = ?'));
        $params = [$userId, self::PLATFORM, $currency, $from, $to];
        if ($campaignRef !== null) {
            $params[] = $campaignRef;
        }
        $this->conn->bind($stmt, 'issii' . ($campaignRef === null ? '' : 's'), $params);
        // Coverage follows the reporting day containing each ledger hour's
        // start. Different zones may place the same hour on different days.
        $starts = [];
        $indexed = [];
        foreach ($days as $observations) {
            foreach ($observations as $start => $end) {
                if (isset($indexed[$start][$end])) {
                    continue;
                }
                $indexed[$start][$end] = true;
                $first = intdiv($start + 3599, 3600) * 3600;
                for ($hour = $first; $hour < $end; $hour += 3600) {
                    $starts[$hour][$start] = true;
                }
            }
        }
        $missing = [];
        $this->conn->eachRow($stmt, static function (array $row) use ($days, $starts, $owed, &$missing): void {
            $ref = self::adKey($row);
            if (isset($missing[$ref])) {
                return;
            }
            $hour = (int) $row['hour_start'];
            $pending = (int) ($owed[$row['account_ref']] ?? PHP_INT_MAX);
            foreach ($starts[$hour] ?? [] as $start => $_) {
                $end = $days[$ref][$start] ?? null;
                if ($end !== null && $hour < $end && $pending >= $end) {
                    return;
                }
            }
            $missing[$ref] = true;
        });

        return $missing;
    }

    /**
     * Prosper202's clicks, leads and income on the clicks that carry each ad:
     * the income in $currency, and beside it each other currency's columns
     * (ClickCurrencies), which nothing converts.
     *
     * @param list<string> $adRefs
     * @return array<string, array{clicks: int, leads: int, income: float, other_income: array<string, string|int>}>
     */
    private function ours(int $userId, int $from, int $to, string $currency, array $adRefs): array
    {
        if ($adRefs === []) {
            return [];
        }
        $sets = LedgerCost::sets($this->conn, $userId, null, 0, 0, $adRefs, self::PLATFORM);
        $byKey = [];
        foreach ($adRefs as $ref) {
            $byKey[LedgerCost::tieKey($ref)] = $ref;
        }
        $currencies = $sets === [] ? null
            : ClickCurrencies::forReport($this->conn, $userId, $currency, $from, $to, ShowRows::plain(), 'd');
        $income = 'SUM(' . ($currencies?->incomeSql() ?? 'd.income') . ') AS income' . ($currencies?->columns() ?? '');
        $out = [];
        foreach (array_chunk($sets, 500) as $chunk) {
            $setRows = [];
            $refOf = [];
            foreach ($chunk as $set) {
                $setRows[] = 'SELECT ' . (int) $set['set_no'] . ' AS set_no, ' . (int) $set['network_id'] . ' AS network_id';
                $refOf[$set['set_no'] . ':' . $set['network_id']] = $byKey[LedgerCost::tieKey($set['ad_ref'])] ?? null;
            }
            $stmt = $this->conn->prepareRead('SELECT m.set_no, m.network_id, SUM(d.clicks) AS clicks, SUM(d.leads) AS leads, ' . $income
                . ' FROM 202_dataengine d JOIN (' . implode(' UNION ALL ', $setRows) . ') m'
                . ' ON m.set_no = CAST(d.variable_set_id AS UNSIGNED) AND m.network_id = d.ppc_network_id ' . ($currencies->join ?? '')
                . ' WHERE d.user_id = ? AND d.click_time >= ? AND d.click_time <= ? GROUP BY m.set_no, m.network_id');
            $this->conn->bind($stmt, ($currencies->types ?? '') . 'iii', [...($currencies->binds ?? []), $userId, $from, $to]);
            foreach ($this->conn->fetchAll($stmt) as $hit) {
                $ref = $refOf[(int) $hit['set_no'] . ':' . (int) $hit['network_id']] ?? null;
                if ($ref === null) {
                    continue;
                }
                $out[$ref]['clicks'] = ($out[$ref]['clicks'] ?? 0) + (int) $hit['clicks'];
                $out[$ref]['leads'] = ($out[$ref]['leads'] ?? 0) + (int) $hit['leads'];
                $out[$ref]['income'] = ($out[$ref]['income'] ?? 0.0) + (float) $hit['income'];
                $out[$ref]['other_income'] = ClickCurrencies::add($out[$ref]['other_income'] ?? [], $hit);
            }
        }

        return $out;
    }

    /**
     * Cost per goal event with one prior goal event at $parentCost; the plain
     * cost when there is no parent, or credits outweigh its spend. Null when
     * they outweigh this spend: one ad group's credit must not fail the read.
     */
    private static function pooled(int $goal, float $spend, ?float $parentCost): ?float
    {
        if (!is_finite($spend) || ($parentCost !== null && !is_finite($parentCost))) {
            throw new \InvalidArgumentException(
                "Spend and the parent's cost must be finite. Got $spend, " . var_export($parentCost, true)
            );
        }
        if ($spend < 0.0) {
            return null;
        }
        if ($parentCost === null || $parentCost < 0.0) {
            return $goal > 0 ? $spend / $goal : null;
        }

        return ($parentCost + $spend) / (1.0 + $goal);
    }

    /**
     * How goal events per unit of spend vary across the ad groups, one fit
     * for each fold that leaves that fold's ad groups out (WasteScorer's
     * folds), centred as WasteModel::fallbackRate() centres the Waste
     * report's: the account's rate with half a goal event, or breakeven's
     * before any spend.
     *
     * @param array<string, array<string, mixed>> $groups
     * @param array{spend: float, goal: int} $account
     * @return list<RatePrior> indexed by fold
     */
    private static function priors(array $groups, array $account, float $breakeven): array
    {
        $byFold = array_fill(0, WasteScorer::FOLDS, []);
        foreach ($groups as $g) {
            if ($g['spend'] > 0.0) {
                $byFold[self::fold($g)][] = [(float) $g['goal'], (float) $g['spend']];
            }
        }
        $centre = $account['spend'] > 0.0 ? ($account['goal'] + 0.5) / $account['spend'] : 1.0 / $breakeven;
        $priors = [];
        for ($k = 0; $k < WasteScorer::FOLDS; $k++) {
            $others = [];
            foreach ($byFold as $j => $pairs) {
                if ($j !== $k) {
                    array_push($others, ...$pairs);
                }
            }
            $priors[] = RatePrior::fit($others, $centre);
        }

        return $priors;
    }

    /** @param array<string, mixed> $g */
    private static function fold(array $g): int
    {
        return crc32(serialize([$g['campaign_ref'], $g['ad_group_ref']])) % WasteScorer::FOLDS;
    }

    /**
     * @param array<string, mixed> $g
     * @return array<string, mixed>
     */
    private function judged(array $g, ?float $parentCost, ?float $breakeven, ?RatePrior $prior): array
    {
        $spend = $g['spend'];
        $goal = $g['goal'];
        [$lo, $hi] = Ranges::poisson($goal);
        $row = [
            'account_ref' => $g['account_ref'],
            'campaign_ref' => $g['campaign_ref'],
            'ad_group_ref' => $g['ad_group_ref'],
            'ads' => $g['ads'],
            'spend' => $spend,
            'impressions' => $g['impressions'],
            'platform_clicks' => $g['platform_clicks'],
            'clicks' => $g['clicks'],
            'leads' => $g['leads'],
            'income' => self::money($g['income']),
            ...(($others = ClickCurrencies::others($g['other_income'])) === [] ? [] : ['other_currencies' => $others]),
            'goal_events' => $goal,
            'cost_per_goal' => $goal > 0 ? GoalValue::money($spend / $goal) : null,
            // From the exact 80% range of the goal count: cheapest at the high count, dearest at the low.
            'cost_per_goal_range' => $spend > 0 ? ['low' => GoalValue::money($spend / $hi), 'high' => $lo > 0 ? GoalValue::money($spend / $lo) : null] : null,
            'pooled_cost_per_goal' => ($p = self::pooled($goal, $spend, $parentCost)) === null ? null : GoalValue::money($p),
            'verdict' => null,
            'sure_pct' => null,
            'spend_to_know' => null,
        ];
        if ($breakeven === null || !($breakeven > 0) || $prior === null) {
            return $row;
        }
        $over = $spend > 0.0 ? $prior->overTarget((float) $goal, $spend, $breakeven)[2] : 0.0;
        $under = $spend > 0.0 ? 1.0 - $prior->chanceRateBelow((float) $goal, $spend, WasteModel::WINNER_MARGIN / $breakeven) : 0.0;
        if ($over >= self::SURE) {
            $row['verdict'] = 'losing';
            $row['sure_pct'] = (int) min(99, floor($over * 100));
        } elseif ($goal >= 2 && $under >= self::SURE) {
            $row['verdict'] = 'making_money';
            $row['sure_pct'] = (int) min(99, floor($under * 100));
        } elseif ($goal === 0 && $spend >= self::WARN_TIMES * $breakeven) {
            $row['verdict'] = 'warning';
        } else {
            $row['verdict'] = 'not_sure_yet';
            $row['spend_to_know'] = self::money(max(0.0, ceil($prior->exposureToBeSure((float) $goal, $breakeven, self::SURE) * 100.0) / 100.0 - $spend));
        }

        return $row;
    }

    /**
     * Spend and clicks as OpenAI counted them beside what Prosper202 saw.
     *
     * @param array<string, array<string, mixed>> $groups
     * @param array{spend: float, goal: int} $account
     * @return array<string, mixed>
     */
    private function totals(array $groups, array $account, bool $complete): array
    {
        $platformClicks = array_sum(array_column($groups, 'platform_clicks'));
        $clicks = array_sum(array_column($groups, 'clicks'));

        return [
            'spend' => self::ledgerAmount($account['spend']),
            'platform_clicks' => $platformClicks,
            'clicks' => $clicks,
            'clicks_seen_pct' => $platformClicks > 0 ? round($clicks * 100 / $platformClicks, 1) : null,
            'goal_events' => $complete ? $account['goal'] : null,
            'leads' => array_sum(array_column($groups, 'leads')),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, array<string, mixed>> $groups
     * @return list<string>
     */
    private static function notes(array $rows, array $groups, ?float $breakeven, int $other, string $currency): array
    {
        if ($rows === []) {
            if ($other > 0) {
                return ['All spend in this selection uses a currency other than ' . $currency . ' and was excluded.'];
            }
            return ['No ChatGPT Ads spend in this window. Spend arrives once an ad connection syncs it.'];
        }
        $notes = [];
        $noGroup = array_filter($groups, static fn (array $g): bool => $g['ad_group_ref'] === '');
        if ($noGroup !== []) {
            $notes[] = 'Some spend has no ad group recorded, so it shows as one row with no ad group.';
        }
        $platformClicks = array_sum(array_column($groups, 'platform_clicks'));
        $clicks = array_sum(array_column($groups, 'clicks'));
        if ($platformClicks > 0 && $clicks < $platformClicks * 0.8) {
            $notes[] = 'Prosper202 saw ' . $clicks . ' of the ' . $platformClicks . ' clicks OpenAI counted. Check that each ad\'s tracking template carries {ad_id}'
                . ' and that the landing page records the click; some gap is normal, since OpenAI counts clicks a page never loaded.';
        }
        if ($breakeven === null) {
            $notes[] = 'No breakeven cost per goal event is known yet, so no ad group is judged. Set a margin, or give a breakeven to judge by.';
        }
        $unsure = count(array_filter($rows, static fn (array $r): bool => $r['verdict'] === 'not_sure_yet'));
        if ($unsure > 0) {
            $notes[] = $unsure . ' ad groups have too little data to call either way. Their pooled cost reads them near their campaign; give them the spend shown before deciding.';
        }
        if ($other > 0) {
            $notes[] = $other . ' spend rows in a currency other than the account\'s (' . $currency . ') are left out.';
        }
        $notes[] = 'OpenAI does not say which hint an ad matched, so results are by ad group: keep one theme of hints, or one hint, to an ad group.';

        return $notes;
    }

    /** Keep the ledger's six decimals when needed and at least two for whole amounts. */
    private static function ledgerAmount(float $amount): string
    {
        $text = number_format($amount, 6, '.', '');

        return substr($text, 0, -4) . rtrim(substr($text, -4), '0');
    }

    private static function money(float $v): string
    {
        return number_format($v, 2, '.', '');
    }
}
