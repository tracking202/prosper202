<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\ValidationException;
use Prosper202\Stats\TestSizing;

/**
 * A test plan's parameters (Prosper202\Stats\TestSizing), read strictly and
 * named in every refusal. Rates and lifts are percents, as the split test's
 * mde and confidence are; dates are days, YYYY-MM-DD, in the account's zone.
 *
 * The calculator (GET /reports/test-plan) takes every figure from the
 * request; a test's plan (a landing page's or rotator rule's split test, a
 * Maxx experiment) measures the baseline, the traffic, the versions and
 * their weights itself, and takes the rest, or an override, from here.
 *
 * A split test's plan and the calculator's are sized for the rule the split
 * test results call with (TestSizing's `sequential`), which is two-sided and
 * splits the confidence over the challengers: one_sided and correction=none
 * are refused there. A Maxx experiment's is sized for a fixed-sample test
 * (`fixed`), Maxx calling with its own rule.
 */
final class TestPlanParams
{
    /** What every plan takes. */
    public const PARAMS = [
        'baseline', 'mde', 'confidence', 'power', 'one_sided', 'correction',
        'visitors_per_day', 'cost_per_visitor', 'upstream', 'start', 'end',
    ];

    /** The days start and end may name. */
    public const FIRST_DAY = '2000-01-01';
    public const LAST_DAY = '2100-12-31';

    /** What only the calculator takes: the test's shape, which a test's own plan reads from the test. */
    public const CALCULATOR_ONLY = ['variants', 'weights', 'per_variant'];

    public const CORRECTIONS = ['bonferroni', 'none'];

    /** The most visitors a day a plan accepts: past this, a test is sized in hours. */
    public const MAX_DAILY = 100_000_000;

    /**
     * The settings every plan shares, as TestSizing::plan() takes them.
     * Absent figures are left out: baseline and visitors_per_day, which a
     * test's plan measures, and cost, upstream, start and end, which are
     * optional.
     *
     * @param array<string, mixed> $params
     * @param 'sequential'|'fixed' $rule
     * @return array<string, mixed>
     */
    public static function read(array $params, string $rule = 'sequential'): array
    {
        $in = ['rule' => $rule];
        $baseline = self::rate($params, 'baseline', 'the conversion rate the test starts from, such as 3.2');
        if ($baseline !== null) {
            $in['base'] = $baseline;
        }
        $mde = self::number($params, 'mde', '/^[0-9]{1,4}(\.[0-9]{1,2})?$/D')
            ?? 10.0;
        if (!($mde > 0 && $mde <= 1000)) {
            throw new ValidationException('Invalid mde', ['mde' => 'The smallest lift worth finding, a percent above 0 and at most 1000, such as 10']);
        }
        $in['mde'] = $mde / 100;

        $confidence = self::number($params, 'confidence', '/^[0-9]{1,2}(\.[0-9]{1,2})?$/D') ?? 95.0;
        if (!($confidence > 50 && $confidence < 100)) {
            throw new ValidationException('Invalid confidence', ['confidence' => 'A percent above 50 and below 100, such as 90, 95 or 99']);
        }
        $in['alpha'] = round(1 - $confidence / 100, 6);

        $power = self::number($params, 'power', '/^[0-9]{1,2}(\.[0-9])?$/D') ?? 80.0;
        if (!($power >= 50 && $power < 100)) {
            throw new ValidationException('Invalid power', ['power' => 'The chance of catching the lift if it is real: a percent from 50 to 99.9, such as 80 or 90']);
        }
        $in['power'] = $power / 100;
        $in['sides'] = RequestFlag::param($params, 'one_sided', false) ? 1 : 2;
        if ($rule === 'sequential' && $in['sides'] === 1) {
            throw new ValidationException('Invalid one_sided', ['one_sided' => 'The split test results test both directions, so their plan is two-sided: leave one_sided out']);
        }

        $correction = $params['correction'] ?? '';
        if ($correction === '' || $correction === null) {
            $correction = 'bonferroni';
        }
        if (!is_string($correction) || !in_array($correction, self::CORRECTIONS, true)) {
            throw new ValidationException('Invalid correction', ['correction' => 'Valid values: ' . implode(', ', self::CORRECTIONS)]);
        }
        if ($rule === 'sequential' && $correction === 'none') {
            throw new ValidationException('Invalid correction', ['correction' => 'The split test results split the confidence over the challengers (bonferroni), so their plan does too']);
        }
        $in['correction'] = $correction;

        if (array_key_exists('visitors_per_day', $params) && $params['visitors_per_day'] !== '' && $params['visitors_per_day'] !== null) {
            $in['daily'] = QueryInt::param($params, 'visitors_per_day', 0, 1, self::MAX_DAILY, 'the visitors a day the test gets');
        }
        $cost = self::number($params, 'cost_per_visitor', '/^[0-9]{1,7}(\.[0-9]{1,4})?$/D');
        if ($cost !== null) {
            $in['cost'] = $cost;
        }
        $upstream = self::rate($params, 'upstream', 'the rate of an earlier step (a click to the offer, an add to cart), such as 18');
        if ($upstream !== null) {
            $in['upstream'] = $upstream;
        }
        foreach (['start', 'end'] as $name) {
            $day = $params[$name] ?? null;
            if ($day === null || $day === '') {
                continue;
            }
            $parsed = is_string($day) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC')) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $day) {
                throw new ValidationException("Invalid $name", [$name => 'A day, written YYYY-MM-DD']);
            }
            // A plan runs up to ten years past its start, so its days stay four-digit years.
            if ($day < self::FIRST_DAY || $day > self::LAST_DAY) {
                throw new ValidationException("Invalid $name", [$name => 'A day from ' . self::FIRST_DAY . ' to ' . self::LAST_DAY]);
            }
            $in[$name] = $day;
        }
        if (isset($in['start'], $in['end']) && $in['end'] <= $in['start']) {
            throw new ValidationException('Invalid end', ['end' => 'A day after the start (' . $in['start'] . ')']);
        }

        return $in;
    }

    /**
     * The calculator's shape: variants (2 to 10, default 2), or weights (one
     * per variant, comma-separated), and per_variant (visitors_per_day counts
     * one variant's visitors).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function shape(array $params): array
    {
        $shape = [];
        $weights = $params['weights'] ?? '';
        if ($weights !== '' && $weights !== null) {
            if (!is_string($weights) || preg_match('/^[0-9]{1,6}(,[0-9]{1,6}){1,9}$/D', $weights) !== 1) {
                throw new ValidationException('Invalid weights', ['weights' => 'One whole-number weight per variant, control first, comma-separated: 50,50 or 70,30']);
            }
            $shape['weights'] = array_map('intval', explode(',', $weights));
            if (in_array(0, $shape['weights'], true)) {
                throw new ValidationException('Invalid weights', ['weights' => 'A variant with weight 0 gets no visitors, so the test never finishes; give it a weight or leave it out']);
            }
        }
        $variants = QueryInt::param($params, 'variants', isset($shape['weights']) ? count($shape['weights']) : 2, 2, 10, 'the variants, counting the control');
        if (isset($shape['weights']) && count($shape['weights']) !== $variants) {
            throw new ValidationException('Invalid weights', ['weights' => "One weight per variant: $variants variants, " . count($shape['weights']) . ' weights']);
        }
        $shape['variants'] = $variants;
        $shape['per_variant'] = RequestFlag::param($params, 'per_variant', false);
        if ($shape['per_variant'] && isset($shape['weights'])) {
            throw new ValidationException('Invalid per_variant', ['per_variant' => 'With weights, visitors_per_day is the whole test\'s; leave per_variant out']);
        }

        return $shape;
    }

    /**
     * The plan, or a 422 naming what the numbers cannot do. Every figure
     * TestSizing would refuse is checked above but one: a lift that takes
     * the rate past 100%, which depends on two of them.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public static function plan(array $in): array
    {
        if (isset($in['base'], $in['mde']) && $in['base'] * (1 + $in['mde']) >= 1) {
            throw new ValidationException('Invalid mde', ['mde' => sprintf(
                'A %s%% lift on a %s%% baseline passes 100%%; ask for a smaller lift',
                rtrim(rtrim(number_format($in['mde'] * 100, 2, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($in['base'] * 100, 4, '.', ''), '0'), '.')
            )]);
        }
        $plan = TestSizing::plan($in);
        if (isset($plan['problems'])) {
            throw new ValidationException('Cannot plan this test', ['plan' => implode(' ', $plan['problems'])]);
        }

        return $plan;
    }

    /** @param array<string, mixed> $params */
    private static function rate(array $params, string $name, string $what): ?float
    {
        $value = self::number($params, $name, '/^[0-9]{1,2}(\.[0-9]{1,4})?$/D', $what);
        if ($value === null) {
            return null;
        }
        if (!($value > 0 && $value < 100)) {
            throw new ValidationException("Invalid $name", [$name => "A percent above 0 and below 100: $what"]);
        }

        return $value / 100;
    }

    /** @param array<string, mixed> $params */
    private static function number(array $params, string $name, string $pattern, string $what = ''): ?float
    {
        if (!array_key_exists($name, $params) || $params[$name] === '' || $params[$name] === null) {
            return null;
        }
        $value = $params[$name];
        $text = is_int($value) || is_float($value) ? (string) $value : (is_string($value) ? $value : '');
        if (preg_match($pattern, $text) !== 1) {
            $shape = match ($name) {
                'cost_per_visitor' => 'An amount in the account\'s currency, with at most 4 decimals, such as 0.42',
                'power' => 'A percent from 50 to 99.9, such as 80 or 90',
                'confidence' => 'A percent above 50 and below 100, such as 90, 95 or 99',
                'mde' => 'A percent above 0 and at most 1000, with at most 2 decimals, such as 10',
                default => "A percent with at most 4 decimals: $what",
            };
            throw new ValidationException("Invalid $name", [$name => $shape]);
        }

        return (float) $text;
    }
}
