<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

use Prosper202\DataEngine\ClickCurrencies;

/**
 * A suggested review plan: PlanBuilder's answer for a few answers, with
 * what this install does for each check, and a body ready to save.
 *
 * The answers come as query values (strings), read strictly: a value that
 * is not what its field takes is refused by name, never read as none
 * (CLAUDE.md #4). With from_data, what the person left out is read from
 * the account's own last 30 days (real clicks only): the budget from its
 * cost, the conversions a month from its leads, and in roas mode the order
 * value from income per lead. What was filled is named in the answer.
 */
final class PlanSuggestion
{
    public const PARAMS = ['type', 'mode', 'target', 'budget', 'aov', 'channels', 'other_channels', 'problems', 'currency', 'year', 'from_data'];

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: bool} answers, errors, from_data
     */
    public static function answers(array $query, int $defaultYear): array
    {
        $errors = [];
        $type = self::text($query, 'type') ?? 'ecom';
        if (!isset(PlanBuilder::TYPES[$type])) {
            $errors['type'] = 'must be one of ' . implode(', ', array_keys(PlanBuilder::TYPES));
        }
        $mode = self::text($query, 'mode') ?? 'cpa';
        if ($mode !== 'cpa' && $mode !== 'roas') {
            $errors['mode'] = 'must be cpa or roas';
        }
        // A target and a budget take the decimals their columns keep, so the
        // draft saves as it stands (PlanBody refuses finer).
        $target = self::number($query, 'target', $errors, 'a number above 0', true, 5);
        $budget = self::number($query, 'budget', $errors, 'a monthly ad budget above 0', true, 2);
        $aov = self::number($query, 'aov', $errors, 'an average order value above 0', true, 6);
        $channels = self::list($query, 'channels', array_keys(PlanBuilder::CHANNELS), $errors);
        $problems = self::list($query, 'problems', array_keys(PlanBuilder::PROBLEMS), $errors);
        $other = self::whole($query, 'other_channels', 0, 50, $errors) ?? 0;
        $year = self::whole($query, 'year', 2000, 2100, $errors) ?? $defaultYear;
        $currency = self::text($query, 'currency') ?? 'USD';
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $errors['currency'] = 'must be a three-letter code in capitals, for example USD';
        }
        $fromData = false;
        if (array_key_exists('from_data', $query)) {
            $flag = is_string($query['from_data']) ? strtolower(trim($query['from_data'])) : null;
            if (in_array($flag, ['1', 'true', 'yes'], true)) {
                $fromData = true;
            } elseif (!in_array($flag, ['0', 'false', 'no'], true)) {
                $errors['from_data'] = 'must be 1 or 0';
            }
        }

        return [[
            'type' => $type,
            'mode' => $mode,
            'target' => $target,
            'budget' => $budget,
            'aov' => $aov,
            'sales' => null,
            'channels' => $channels,
            'other_channels' => $other,
            'problems' => $problems,
            'currency' => $currency,
            'year' => $year,
        ], $errors, $fromData];
    }

    /**
     * Fill what the answers left out from the account's last 30 whole days.
     *
     * @param array<string, mixed> $answers
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} answers, what was filled
     */
    public static function fill(array $answers, ReportReader $reports, int $now, \DateTimeZone $zone): array
    {
        [$from, $to] = Cadence::window($now, 30, 0, $zone);
        $summary = $reports->summary(['time_from' => $from, 'time_to' => $to, 'show' => 'real']);
        $totals = $summary['data'] ?? null;
        if (!is_array($totals)) {
            throw new \UnexpectedValueException('The summary answered no totals.');
        }
        foreach (['total_cost', 'total_leads', 'total_income'] as $field) {
            if (!is_int($totals[$field] ?? null) && !is_float($totals[$field] ?? null)) {
                throw new \UnexpectedValueException('The summary answered no number ' . $field . '.');
            }
        }
        $cost = (float) $totals['total_cost'];
        $leads = (int) $totals['total_leads'];
        $income = (float) $totals['total_income'];
        $filled = ['time_from' => $from, 'time_to' => $to];
        if ($answers['budget'] === null && $cost > 0) {
            $answers['budget'] = round($cost, 2);
            $filled['budget'] = $answers['budget'];
        }
        // The summary was read, so its leads are the count, 0 included: left
        // null, the plan would estimate sales from budget / target and say
        // "about 120 sales a month" of an account that has none.
        $answers['sales'] = (float) $leads;
        $filled['sales_per_month'] = $leads;
        // The leads that paid in another currency are in $leads and not in
        // $income, so with any the two make no order value.
        if ($answers['mode'] === 'roas' && $answers['aov'] === null && $leads > 0 && $income > 0
            && !ClickCurrencies::hasMoney($summary['other_currencies'] ?? [])) {
            $answers['aov'] = round($income / $leads, 2);
            $filled['aov'] = $answers['aov'];
        }
        if (is_string($summary['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $summary['currency']) === 1) {
            $filled['currency'] = $summary['currency'];
        }

        return [$answers, $filled];
    }

    /**
     * The plan, each check with where this install does it, and the body
     * that saves it.
     *
     * @param array<string, mixed> $answers
     * @param list<string> $available
     * @return array<string, mixed>
     */
    public static function suggest(array $answers, array $available, string $installRoot): array
    {
        $plan = PlanBuilder::plan($answers, $available);
        $draft = [];
        foreach ($plan['checks'] as &$check) {
            $kind = PlanCatalog::KINDS[$check['key']];
            $check['title'] = $kind['title'];
            $check['tells'] = $kind['tells'];
            $check['kind'] = $kind['kind'];
            $check['where'] = PlanCatalog::where($check['key'], $installRoot);
            $cadence = $check['every'] ?? 'once';
            $draft[] = ['check' => $check['key'], 'cadence' => $check['setup'] && $check['every'] === null ? 'once' : $cadence];
        }
        unset($check);
        foreach ($plan['skipped'] as &$skip) {
            $skip['title'] = PlanCatalog::KINDS[$skip['key']]['title'];
        }
        unset($skip);
        $budget = $plan['budget'];
        $plan['draft'] = $plan['target'] === null ? null : [
            'name' => 'Review plan',
            'target_mode' => $plan['mode'],
            // A ROAS over 100 read as a percentage gains two decimals.
            'target' => round($plan['target'], 5),
            'monthly_budget' => $budget,
            'checks' => $draft,
        ];

        return $plan;
    }

    /** @param array<string, mixed> $query */
    private static function text(array $query, string $field): ?string
    {
        // Absent is the default; an empty value is read, and refused where
        // it is not a value (CLAUDE.md #4). A list reads it as none.
        $value = $query[$field] ?? null;
        if ($value === null) {
            return null;
        }

        return is_string($value) ? trim($value) : '(a list)';
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $errors
     */
    private static function number(
        array $query,
        string $field,
        array &$errors,
        string $what,
        bool $positive,
        int $places,
    ): ?float {
        $value = self::text($query, $field);
        if ($value === null) {
            return null;
        }
        $digits = preg_match('/^\d{1,12}(\.\d{1,' . $places . '})?$/', $value) === 1;
        if (!$digits || ($positive && !((float) $value > 0))) {
            $errors[$field] = 'must be ' . $what . ', written as digits with at most ' . $places
                . ' decimal places (got ' . substr($value, 0, 40) . ')';

            return null;
        }

        return (float) $value;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $errors
     */
    private static function whole(array $query, string $field, int $min, int $max, array &$errors): ?int
    {
        $value = self::text($query, $field);
        if ($value === null) {
            return null;
        }
        if (preg_match('/^\d{1,5}$/', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            $errors[$field] = "must be a whole number from $min to $max";

            return null;
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $query
     * @param list<string> $allowed
     * @param array<string, string> $errors
     * @return list<string>
     */
    private static function list(array $query, string $field, array $allowed, array &$errors): array
    {
        $value = self::text($query, $field);
        if ($value === null || $value === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $value) as $item) {
            $item = trim($item);
            if (!in_array($item, $allowed, true)) {
                $errors[$field] = 'takes a comma-separated list of ' . implode(', ', $allowed);

                return [];
            }
            $out[$item] = true;
        }

        return array_keys($out);
    }
}
