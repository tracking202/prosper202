<?php

declare(strict_types=1);

namespace Prosper202\AgentGuard;

/**
 * The spend guard's decision: one call an agent wants to make, checked
 * against the account's policy and the live state (spend so far, hourly
 * results, the changes the agent already made). Pure: it reads nothing and
 * writes nothing. GuardEngineParityTest holds it to the reference engine
 * (tests/AgentGuard/guard-engine.js), reasons' words included, so numbers in
 * the text print as JavaScript prints them.
 *
 * A decision is allow, ask (a person says yes first) or deny. Deny wins,
 * then ask. Pausing stays allowed while the kill switch is on, and the kill
 * switch trips on results only when they are too poor to be chance
 * (killStatus()) and the window's spend reaches min_spend.
 */
final class GuardEngine
{
    public const KINDS = ['read', 'budget', 'bid', 'pause', 'enable', 'create', 'delete', 'other'];
    public const ACTIONS = ['allow', 'check', 'ask', 'deny'];
    public const AUDIT_FIELDS = ['ts', 'agent', 'tool', 'kind', 'campaign', 'from', 'to', 'change_pct', 'decision', 'executed', 'mode', 'reasons', 'args', 'policy_version'];
    public const POLICY_GROUPS = ['caps', 'steps', 'approval', 'kill_switch', 'anomaly'];
    /** The policy's limits that are true or false; absent is true, the one that asks. */
    public const SWITCHES = ['any_increase', 'new_spend'];
    /**
     * The kill switch trips on sales fewer than chance gives this often at
     * the policy's line. A trip stays until a person resets it, and the
     * window is checked again every hour, so the 1% is spread over a day's
     * 24 windows: an on-target campaign trips on fewer than 1% of days
     * (KillSwitchCalibrationTest).
     */
    public const KILL_ALPHA = 0.01 / 24;
    /** The sales the window must be expected to bring at the line before the switch may judge it. */
    public const KILL_MIN_EXPECTED = 5.0;

    private function __construct()
    {
    }

    /**
     * The kill switch's figures: the switch trips on them only when the
     * window's sales are too few to be chance at the policy's line.
     *
     * `kill_hours` are the hours of clicks old enough to judge (GuardState
     * leaves out the hours too young for half their sales to be in), each
     * with its spend, the sales and sales value its clicks have brought so
     * far, and `arrived`, the share of their sales the measured delay says
     * is in by now. At a cost per sale of target_cpa × cpa_multiple the
     * window would bring spend × arrived / (target × multiple) sales; the
     * switch trips when fewer came than a Poisson count at that mean gives
     * by chance less than KILL_ALPHA of the time (once in 2,400), and only
     * once that mean is KILL_MIN_EXPECTED or more (and min_spend is spent;
     * at this KILL_ALPHA no sales at all trip it below a mean of 7.8). The return
     * floor is the same test on the sales value, a compound Poisson scaled
     * by `sale_value_dispersion` (a sale's mean squared value over its mean
     * value): with every sale worth the same it is the count test.
     *
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $state
     * @return array{tripped: bool, code?: string, text?: string}
     */
    public static function killStatus(array $policy, array $state): array
    {
        $k = self::group($policy, 'kill_switch');
        if (self::truthy($state['killed'] ?? null)) {
            return ['tripped' => true, 'code' => 'kill_manual', 'text' => 'The kill switch is on.'];
        }
        $hours = self::lastN(self::list($state['kill_hours'] ?? null), self::orDefault($k['hours'] ?? null, 6.0));
        $spend = 0.0;
        $arrived = 0.0;
        $sales = 0.0;
        $value = 0.0;
        foreach ($hours as $h) {
            $h = is_array($h) ? $h : [];
            $s = self::numOr0($h['spend'] ?? null);
            $spend += $s;
            $arrived += $s * min(1.0, max(0.0, self::numOr0($h['arrived'] ?? null)));
            $sales += self::numOr0($h['sales'] ?? null);
            $value += self::numOr0($h['value'] ?? null);
        }
        if ($hours === [] || $spend < self::orDefault($k['min_spend'] ?? null, 0.0)) {
            return ['tripped' => false];
        }
        $n = count($hours);
        $over = ' over ' . $n . ' hours of clicks old enough to judge';
        if (self::gt0($k['target_cpa'] ?? null) && self::gt0($k['cpa_multiple'] ?? null)) {
            $line = self::num($k['target_cpa']) * self::num($k['cpa_multiple']);
            $expected = $arrived / $line;
            $seen = floor(max(0.0, $sales));
            if ($expected >= self::KILL_MIN_EXPECTED && self::poissonCdf($seen, $expected) < self::KILL_ALPHA) {
                $at = self::num($k['cpa_multiple']) == 1.0 ? 'the ' . self::js($k['target_cpa']) . ' target'
                    : self::js($k['cpa_multiple']) . 'x the ' . self::js($k['target_cpa']) . ' target';

                return ['tripped' => true, 'code' => 'kill_cpa', 'text' => self::js($seen) . ($seen == 1.0 ? ' sale where ' : ' sales where ') . self::js(self::r1($expected))
                    . ' were expected at a cost per sale of ' . $at . ', on ' . self::js(self::r1($spend)) . ' of spend' . $over
                    . ': at that cost per sale so few comes by chance less than once in 2,400 checks.'];
            }
        }
        $dispersion = self::num($state['sale_value_dispersion'] ?? null);
        if (self::gt0($k['roas_floor'] ?? null) && $dispersion > 0 && is_finite($dispersion)) {
            $expectedValue = self::num($k['roas_floor']) * $arrived;
            if ($expectedValue / $dispersion >= self::KILL_MIN_EXPECTED
                && self::poissonCdf(max(0.0, $value) / $dispersion, $expectedValue / $dispersion) < self::KILL_ALPHA) {
                return ['tripped' => true, 'code' => 'kill_roas', 'text' => 'Sales worth ' . self::js(self::r1($value)) . ' where '
                    . self::js(self::r1($expectedValue)) . ' were expected at the ' . self::js($k['roas_floor']) . 'x return floor, on '
                    . self::js(self::r1($spend)) . ' of spend' . $over . ': at that return so little comes by chance less than once in 2,400 checks.'];
            }
        }

        return ['tripped' => false];
    }

    /**
     * P(X <= x) for X Poisson with mean $mean, for x read continuously
     * (the regularized upper incomplete gamma Q(x + 1, mean)), as the
     * scaled count of the return test needs.
     */
    public static function poissonCdf(float $x, float $mean): float
    {
        if ($mean <= 0) {
            return 1.0;
        }

        return self::gammaQ($x + 1.0, $mean);
    }

    /** The regularized upper incomplete gamma function Q(a, x), a > 0. */
    private static function gammaQ(float $a, float $x): float
    {
        if ($x <= 0) {
            return 1.0;
        }
        $front = exp(-$x + $a * log($x) - self::lnGamma($a));
        if ($x < $a + 1) {
            $ap = $a;
            $del = 1.0 / $a;
            $sum = $del;
            for ($i = 0; $i < 1000; $i++) {
                $ap += 1.0;
                $del *= $x / $ap;
                $sum += $del;
                if (abs($del) < abs($sum) * 1e-15) {
                    break;
                }
            }

            return max(0.0, 1.0 - $sum * $front);
        }
        $tiny = 1e-300;
        $b = $x + 1.0 - $a;
        $c = 1.0 / $tiny;
        $d = 1.0 / $b;
        $h = $d;
        for ($i = 1; $i < 1000; $i++) {
            $an = -$i * ($i - $a);
            $b += 2.0;
            $d = $an * $d + $b;
            if (abs($d) < $tiny) {
                $d = $tiny;
            }
            $c = $b + $an / $c;
            if (abs($c) < $tiny) {
                $c = $tiny;
            }
            $d = 1.0 / $d;
            $del = $d * $c;
            $h *= $del;
            if (abs($del - 1.0) < 1e-15) {
                break;
            }
        }

        return $front * $h;
    }

    /** ln Γ(x) for x >= 0.5, Lanczos (g = 7, n = 9). */
    private static function lnGamma(float $x): float
    {
        $p = [0.99999999999980993, 676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059,
            12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7];
        $x -= 1.0;
        $sum = $p[0];
        for ($i = 1; $i < 9; $i++) {
            $sum += $p[$i] / ($x + $i);
        }
        $t = $x + 7.5;

        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($sum);
    }

    /**
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $state
     * @return array{code: string, text: string}|null
     */
    public static function anomaly(array $policy, array $state): ?array
    {
        $a = self::group($policy, 'anomaly');
        $h = self::list($state['hours'] ?? null);
        $b = self::orDefault($a['baseline_hours'] ?? null, 24.0);
        if (!self::gt0($a['spend_multiple'] ?? null) || count($h) < $b + 1) {
            return null;
        }
        $lastRow = $h[count($h) - 1];
        $last = self::numOr0(is_array($lastRow) ? ($lastRow['spend'] ?? null) : null);
        $window = array_slice($h, -(int) ($b + 1), -1);
        $med = self::median(array_map(static fn (mixed $x): float => self::numOr0(is_array($x) ? ($x['spend'] ?? null) : null), $window));
        $multiple = self::num($a['spend_multiple']);

        return $med > 0 && $last > $multiple * $med
            ? ['code' => 'anomaly', 'text' => 'Spend in the last full hour (' . self::js(self::r1($last)) . ') is over ' . self::js($a['spend_multiple'])
                . 'x the usual hour (' . self::js(self::r1($med)) . ').']
            : null;
    }

    /**
     * @param array<string, mixed> $policy
     * @param array{tool?: mixed, args?: mixed} $call
     * @param array<string, mixed> $state
     * @return array{decision: string, tool: string, kind: string, mode: string, reasons: list<array{code: string, text: string}>, campaign?: ?string, from?: ?float, to?: ?float, change_pct?: ?float}
     */
    public static function evaluate(array $policy, array $call, array $state = []): array
    {
        $deny = [];
        $ask = [];
        $tool = self::str($call['tool'] ?? '');
        $args = is_array($call['args'] ?? null) ? $call['args'] : [];
        $tools = is_array($policy['tools'] ?? null) ? $policy['tools'] : [];
        $t = array_key_exists($tool, $tools) && is_array($tools[$tool]) ? $tools[$tool] : null;
        $mode = ($policy['mode'] ?? null) === 'enforce' ? 'enforce' : 'dry_run';
        $out = static function (string $decision, array $extra = []) use (&$deny, &$ask, $tool, $t, $mode): array {
            return ['decision' => $decision, 'tool' => $tool, 'kind' => $t !== null && is_string($t['kind'] ?? null) ? $t['kind'] : 'other', 'mode' => $mode,
                'reasons' => array_merge($deny, $ask)] + $extra;
        };
        if ($t === null) {
            $default = $policy['default_action'] ?? null;
            $d = in_array($default, self::ACTIONS, true) && $default !== 'check' ? $default : 'ask';
            $reason = ['code' => 'unknown_tool', 'text' => $tool . ' isn’t in the policy.'];
            if ($d === 'deny') {
                $deny[] = $reason;
            } else {
                $ask[] = $reason;
            }

            return $out($d);
        }
        $action = $t['action'] ?? null;
        if ($action === 'deny') {
            $deny[] = ['code' => 'tool_denied', 'text' => 'The policy never allows ' . $tool . '.'];

            return $out('deny');
        }
        if ($action === 'allow') {
            return $out('allow');
        }
        $kind = $t['kind'] ?? null;
        $now = array_key_exists('now', $state) && $state['now'] !== null ? self::toMs($state['now']) : floor(microtime(true) * 1000);
        if ($kind === 'read') {
            return $out($action === 'ask' ? 'ask' : 'allow');
        }
        $campaignArg = self::truthy($t['campaign_arg'] ?? null) ? self::str($t['campaign_arg']) : null;
        $id = $campaignArg !== null && array_key_exists($campaignArg, $args) ? $args[$campaignArg] : null;
        $key = $id === null ? '' : self::str($id);
        $scale = self::num($t['scale'] ?? null) > 0 ? self::num($t['scale']) : 1.0;
        $valueArg = self::truthy($t['value_arg'] ?? null) ? self::str($t['value_arg']) : null;
        $raw = $valueArg !== null ? self::num($args[$valueArg] ?? null) : NAN;
        $to = $raw / $scale;
        $okTo = $to >= 0 && is_finite($to);
        $from = NAN;
        $pct = null;
        $kill = self::killStatus($policy, $state);
        $grows = $kind === 'enable' || $kind === 'create';
        if ($kill['tripped'] && $kind !== 'pause') {
            $deny[] = ['code' => (string) $kill['code'], 'text' => $kill['text'] . ' Only pausing is allowed until a person resets it.'];
        }
        $changes = self::list($state['changes'] ?? null);
        $recent = array_values(array_filter($changes, static fn (mixed $c): bool => $now - self::toMs(is_array($c) ? ($c['ts'] ?? null) : null) < 86400000));
        $S = self::group($policy, 'steps');
        $C = self::group($policy, 'caps');
        $A = self::group($policy, 'approval');
        if ($kind !== 'pause' && self::gt0($S['max_changes_per_24h'] ?? null) && count($recent) >= self::num($S['max_changes_per_24h'])) {
            $deny[] = ['code' => 'too_many_changes', 'text' => count($recent) . ' changes in the last 24 hours; the limit is ' . self::js($S['max_changes_per_24h']) . '.'];
        }
        $up = false;
        if ($kind === 'budget' || $kind === 'bid') {
            $cur = $kind === 'budget' ? ($state['budgets'] ?? null) : ($state['bids'] ?? null);
            $from = is_array($cur) && array_key_exists($key, $cur) ? self::num($cur[$key]) : NAN;
            if (!$okTo) {
                $deny[] = ['code' => 'bad_value', 'text' => 'Can’t read the new value from ' . ($valueArg ?? 'the arguments') . '.'];
            } elseif (is_nan($from) || $from < 0) {
                // Not `!($from >= 0)`: with opcache on, that answered false for NAN (PHP 8.3 and 8.5).
                $ask[] = ['code' => 'unknown_current', 'text' => 'The current ' . $kind . ' for ' . ($key !== '' ? $key : 'this item') . ' isn’t known, so the size of the change can’t be checked.'];
            } elseif ($to > $from) {
                $up = true;
                $pct = $from > 0 ? ($to - $from) / $from * 100 : INF;
                if (($A['any_increase'] ?? null) !== false) {
                    $ask[] = ['code' => 'any_increase', 'text' => 'Raises the ' . $kind . ' from ' . self::js(self::r1($from)) . ' to ' . self::js(self::r1($to)) . '; every raise needs a person’s yes.'];
                }
                $maxRaw = $kind === 'budget' ? ($S['max_budget_change_pct'] ?? null) : ($S['max_bid_change_pct'] ?? null);
                if (self::gt0($maxRaw) && $pct > self::num($maxRaw) + 1e-9) {
                    $max = self::num($maxRaw);
                    $ask[] = ['code' => 'step_too_big', 'text' => 'Raises the ' . $kind . ' by ' . (is_finite($pct) ? self::js(self::r1($pct)) . '%' : 'more than 100%')
                        . '; the most per step is ' . self::js($maxRaw) . '% (up to ' . self::js(self::r1($from * (1 + $max / 100))) . ').'];
                }
            }
            if ($kind === 'budget' && $okTo && $to < $from && self::gt0($S['max_budget_cut_pct'] ?? null)) {
                // Against the most it had in the last 24 hours, so several small cuts are one.
                $had = $from;
                foreach ($recent as $c) {
                    if (is_array($c) && isset($c['budget_from'], $c['campaign']) && self::str($c['campaign']) === $key) {
                        $had = max($had, self::numOr0($c['budget_from']));
                    }
                }
                $cut = ($had - $to) / $had * 100;
                if ($cut > self::num($S['max_budget_cut_pct']) + 1e-9) {
                    $ask[] = ['code' => 'cut_too_big', 'text' => 'Lowers the budget to ' . self::js(self::r1($to)) . ', ' . self::js(self::r1($cut)) . '% under the most it had in the last 24 hours ('
                        . self::js(self::r1($had)) . '); cuts over ' . self::js($S['max_budget_cut_pct']) . '% a day need a person’s yes.'];
                }
            }
            if ($kind === 'budget' && $up) {
                if (self::gt0($C['campaign_daily_budget'] ?? null) && $to > self::num($C['campaign_daily_budget'])) {
                    $deny[] = ['code' => 'campaign_cap', 'text' => 'A daily budget of ' . self::js(self::r1($to)) . ' is over the ' . self::js($C['campaign_daily_budget']) . ' cap per campaign.'];
                }
                if (self::gt0($A['budget_increase_over'] ?? null) && $to - $from > self::num($A['budget_increase_over'])) {
                    $ask[] = ['code' => 'big_increase', 'text' => 'Adds ' . self::js(self::r1($to - $from)) . ' a day; increases over ' . self::js($A['budget_increase_over']) . ' need a person’s yes.'];
                }
            }
        }
        if ($grows) {
            $up = true;
            if (($A['new_spend'] ?? null) !== false) {
                $ask[] = ['code' => 'new_spend', 'text' => ($kind === 'create' ? 'Creating' : 'Turning on') . ' something that spends needs a person’s yes.'];
            }
            if ($kind === 'create' && $valueArg !== null && !$okTo) {
                $ask[] = ['code' => 'bad_value', 'text' => 'No daily budget found in ' . $valueArg . '.'];
            }
            if ($kind === 'create' && $okTo && $to > 0 && self::gt0($C['campaign_daily_budget'] ?? null) && $to > self::num($C['campaign_daily_budget'])) {
                $deny[] = ['code' => 'campaign_cap', 'text' => 'A daily budget of ' . self::js(self::r1($to)) . ' is over the ' . self::js($C['campaign_daily_budget']) . ' cap per campaign.'];
            }
            $pausedList = is_array($state['paused_budgets'] ?? null) ? $state['paused_budgets'] : [];
            $pausedAt = $kind === 'enable' && array_key_exists($key, $pausedList) ? self::numOr0($pausedList[$key]) : 0.0;
            if ($pausedAt > 0 && self::gt0($C['campaign_daily_budget'] ?? null) && $pausedAt > self::num($C['campaign_daily_budget'])) {
                $deny[] = ['code' => 'campaign_cap', 'text' => 'A daily budget of ' . self::js(self::r1($pausedAt)) . ' is over the ' . self::js($C['campaign_daily_budget']) . ' cap per campaign.'];
            }
        }
        if ($up) {
            // counted_budgets: the running budgets with the changes logged
            // as run in the last 24 hours laid over them (GuardState), what
            // the caps add up; budgets are what the call read, for the step.
            $counted = is_array($state['counted_budgets'] ?? null) ? $state['counted_budgets'] : (is_array($state['budgets'] ?? null) ? $state['budgets'] : []);
            // Normalize each amount before addition. Rounding only the
            // final sum lets binary errors accumulate across campaigns.
            $micros = static fn (float $value): float => round($value * 1_000_000);
            $total = 0.0;
            foreach ($counted as $b) {
                $total += $micros(self::numOr0($b));
            }
            $paused = is_array($state['paused_budgets'] ?? null) ? $state['paused_budgets'] : [];
            if ($kind === 'budget' && $from >= 0) {
                $total += max(0.0, $micros($to) - $micros(array_key_exists($key, $counted) ? self::numOr0($counted[$key]) : $from));
            } elseif ($kind === 'create' && $okTo && $to > 0) {
                $total += $micros($to);
            } elseif ($kind === 'enable' && array_key_exists($key, $paused) && !array_key_exists($key, $counted)) {
                $total += $micros(self::numOr0($paused[$key]));
            }
            $today = self::numOr0($state['spend_today'] ?? null);
            $month = self::numOr0($state['spend_month'] ?? null);
            $daily = $C['daily_spend'] ?? null;
            if (self::gt0($daily) && $micros($today) >= $micros(self::num($daily))) {
                $deny[] = ['code' => 'daily_cap_spent', 'text' => 'Today’s spend (' . self::js(self::r1($today)) . ') has reached the ' . self::js($daily) . ' daily cap.'];
            } elseif (self::gt0($daily) && $kind !== 'bid' && $total > $micros(self::num($daily))) {
                $deny[] = ['code' => 'daily_cap', 'text' => 'Daily budgets would add up to ' . self::js(self::r1($total / 1_000_000)) . ', over the ' . self::js($daily) . ' daily cap.'];
            }
            $monthly = $C['monthly_spend'] ?? null;
            if (self::gt0($monthly)) {
                // The days after today in the account's month (GuardState); UTC's when not given.
                $sec = (int) floor($now / 1000);
                $left = is_int($state['month_days_left'] ?? null) ? $state['month_days_left'] : (int) gmdate('t', $sec) - (int) gmdate('j', $sec);
                $proj = $micros($month) + max(0.0, $total - $micros($today)) + $total * $left;
                if ($kind !== 'bid' && $proj > $micros(self::num($monthly))) {
                    $deny[] = ['code' => 'monthly_cap', 'text' => 'At these budgets the month would end near ' . self::js(self::r1($proj / 1_000_000)) . ', over the ' . self::js($monthly) . ' monthly cap.'];
                }
            }
            $an = self::anomaly($policy, $state);
            if ($an !== null) {
                $ask[] = $an;
            }
            $cooldown = $S['cooldown_hours'] ?? null;
            if (self::gt0($cooldown) && $key !== '') {
                $times = [];
                foreach ($changes as $c) {
                    $c = is_array($c) ? $c : [];
                    if ((array_key_exists('campaign', $c) ? self::str($c['campaign']) : 'undefined') === $key) {
                        $times[] = self::toMs($c['ts'] ?? null);
                    }
                }
                $last = $times === [] ? null : max($times);
                if ($last !== null && $now - $last < self::num($cooldown) * 3600000) {
                    $ask[] = ['code' => 'cooldown', 'text' => $key . ' was changed ' . self::js(self::r1(($now - $last) / 3600000)) . ' hours ago; the cooldown is ' . self::js($cooldown) . ' hours.'];
                }
            }
        }
        if ($kind === 'delete') {
            $ask[] = ['code' => 'delete', 'text' => 'Deleting can’t be undone.'];
        }
        if ($kind === 'other') {
            $ask[] = ['code' => 'other', 'text' => 'The policy has no rule for what ' . $tool . ' does.'];
        }
        if ($action === 'ask') {
            $ask[] = ['code' => 'tool_ask', 'text' => 'The policy asks a person before ' . $tool . '.'];
        }
        $extra = [
            'campaign' => $key !== '' ? $key : null,
            'from' => $from >= 0 ? $from : null,
            'to' => $okTo ? $to : null,
            'change_pct' => $pct === null ? null : (is_finite($pct) ? self::r1($pct) : null),
        ];

        return $out($deny !== [] ? 'deny' : ($ask !== [] ? 'ask' : 'allow'), $extra);
    }

    /**
     * The audit record of one decision, holding the fields the policy's
     * `audit` list keeps (every field when the list is absent or empty).
     *
     * @param array<string, mixed> $policy
     * @param array{tool?: mixed, args?: mixed} $call
     * @param array<string, mixed> $res
     * @return array<string, mixed>
     */
    /**
     * The log fields the policy keeps: its audit list, or every field when
     * the list is empty or absent.
     *
     * @param array<string, mixed> $policy
     * @return list<string>
     */
    public static function auditKept(array $policy): array
    {
        return is_array($policy['audit'] ?? null) && $policy['audit'] !== [] ? array_values($policy['audit']) : self::AUDIT_FIELDS;
    }

    public static function logEntry(array $policy, array $call, array $res, bool $executed, string $agent, int|float|string $now): array
    {
        $ms = self::toMs($now);
        $sec = (int) floor($ms / 1000);
        $all = [
            'ts' => gmdate('Y-m-d\TH:i:s', $sec) . '.' . sprintf('%03d', (int) ($ms - $sec * 1000)) . 'Z',
            'agent' => $agent,
            'tool' => $res['tool'],
            'kind' => $res['kind'],
            'campaign' => $res['campaign'] ?? null,
            'from' => $res['from'] ?? null,
            'to' => $res['to'] ?? null,
            'change_pct' => $res['change_pct'] ?? null,
            'decision' => $res['decision'],
            'executed' => $executed,
            'mode' => $res['mode'],
            'reasons' => array_map(static fn (array $r): string => $r['code'] . ': ' . $r['text'], $res['reasons']),
            'args' => is_array($call['args'] ?? null) ? $call['args'] : [],
            'policy_version' => self::truthy($policy['version'] ?? null) ? $policy['version'] : 1,
        ];
        $keep = self::auditKept($policy);
        $e = [];
        foreach (self::AUDIT_FIELDS as $f) {
            if (in_array($f, $keep, true)) {
                $e[$f] = $all[$f];
            }
        }

        return $e;
    }

    /**
     * The reference engine's own checks of a policy's values. The API's
     * shape checks (unknown keys, types of the text fields) are Policy's.
     *
     * @return list<string>
     */
    public static function validatePolicy(mixed $p): array
    {
        if (!is_array($p)) {
            return ['The policy must be a JSON object.'];
        }
        $e = [];
        if (!in_array($p['mode'] ?? null, ['enforce', 'dry_run'], true)) {
            $e[] = 'mode must be enforce or dry_run.';
        }
        foreach (self::POLICY_GROUPS as $g) {
            $group = is_array($p[$g] ?? null) ? $p[$g] : [];
            foreach ($group as $k => $v) {
                if (in_array($k, self::SWITCHES, true)) {
                    continue;
                }
                if ($v !== null && !((is_int($v) || is_float($v)) && $v >= 0 && is_finite((float) $v))) {
                    $e[] = $g . '.' . $k . ' must be a number of 0 or more.';
                }
            }
        }
        $tools = is_array($p['tools'] ?? null) ? $p['tools'] : [];
        foreach ($tools as $n => $t) {
            $t = is_array($t) ? $t : [];
            $kind = $t['kind'] ?? null;
            $action = $t['action'] ?? null;
            if (!in_array($kind, self::KINDS, true)) {
                $e[] = $n . ': kind must be one of ' . implode(', ', self::KINDS) . '.';
            }
            if (!in_array($action, self::ACTIONS, true)) {
                $e[] = $n . ': action must be allow, check, ask or deny.';
            }
            if (($kind === 'budget' || $kind === 'bid') && $action === 'check' && !self::truthy($t['value_arg'] ?? null)) {
                $e[] = $n . ': a ' . $kind . ' tool needs value_arg, the argument that holds the new value.';
            }
            if (($kind === 'budget' || $kind === 'bid') && $action === 'check' && !self::truthy($t['campaign_arg'] ?? null)) {
                $e[] = $n . ': a ' . $kind . ' tool needs campaign_arg, the argument that names what changes.';
            }
        }

        return $e;
    }

    /** A number as JavaScript writes it into text. */
    public static function js(mixed $n): string
    {
        if (is_int($n)) {
            return (string) $n;
        }
        if (!is_float($n)) {
            return self::str($n);
        }
        if (is_nan($n)) {
            return 'NaN';
        }
        if (is_infinite($n)) {
            return $n > 0 ? 'Infinity' : '-Infinity';
        }
        if ($n == 0.0) {
            return '0';
        }
        if ($n == floor($n) && abs($n) < 1e21) {
            return number_format($n, 0, '.', '');
        }
        $s = json_encode($n);
        if (!is_string($s)) {
            throw new \RuntimeException('A finite number could not be written as text.');
        }

        return str_replace('.0e', 'e', $s);
    }

    /** JavaScript's Number() of a value read from JSON; NaN where it reads none. */
    public static function num(mixed $v): float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (is_string($v) && trim($v) !== '') {
            $t = trim($v);

            return is_numeric($t) ? (float) $t : NAN;
        }

        return NAN;
    }

    private static function numOr0(mixed $v): float
    {
        $n = self::num($v);

        return is_nan($n) ? 0.0 : $n;
    }

    /** `v || d` for a policy number: absent, 0 or unreadable takes the default. */
    private static function orDefault(mixed $v, float $d): float
    {
        $n = self::num($v);

        return is_nan($n) || $n == 0 ? $d : $n;
    }

    /** `v > 0` as JavaScript compares a value read from JSON. */
    private static function gt0(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        $n = self::num($v);

        return !is_nan($n) && $n > 0;
    }

    private static function truthy(mixed $v): bool
    {
        if (is_float($v) && is_nan($v)) {
            return false;
        }

        return $v !== null && $v !== false && $v !== '' && $v !== 0 && $v !== 0.0;
    }

    /** JavaScript's String() of an id or a name. */
    private static function str(mixed $v): string
    {
        return match (true) {
            is_string($v) => $v,
            is_bool($v) => $v ? 'true' : 'false',
            is_int($v), is_float($v) => self::js($v),
            $v === null => 'null',
            default => '[object Object]',
        };
    }

    public static function r1(float $x): float
    {
        return floor($x * 10 + 0.5) / 10;
    }

    /** @param list<float> $a */
    private static function median(array $a): float
    {
        sort($a, SORT_NUMERIC);
        $n = count($a);
        if ($n === 0) {
            return 0.0;
        }

        return $n % 2 === 1 ? $a[intdiv($n - 1, 2)] : ($a[intdiv($n, 2) - 1] + $a[intdiv($n, 2)]) / 2;
    }

    public static function toMs(mixed $v): float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (!is_string($v) || trim($v) === '') {
            return NAN;
        }
        try {
            $d = new \DateTimeImmutable($v, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return NAN;
        }

        return (float) $d->format('U') * 1000 + (float) $d->format('v');
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, mixed>
     */
    private static function group(array $policy, string $name): array
    {
        return is_array($policy[$name] ?? null) ? $policy[$name] : [];
    }

    /** @return list<mixed> */
    private static function list(mixed $v): array
    {
        return is_array($v) ? array_values($v) : [];
    }

    /**
     * `list.slice(-n)`: the last n, all of them when n is the length or more.
     *
     * @param list<mixed> $list
     * @return list<mixed>
     */
    private static function lastN(array $list, float $n): array
    {
        $k = (int) $n;

        return $k <= 0 ? $list : array_slice($list, -$k);
    }
}
