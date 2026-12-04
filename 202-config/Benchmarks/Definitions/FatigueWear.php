<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Definitions;

use Prosper202\Benchmarks\Definition;
use Prosper202\Benchmarks\Field;
use Prosper202\Benchmarks\Rule\Band;
use Prosper202\Benchmarks\Rule\Choice;
use Prosper202\Benchmarks\Rule\Grid;
use Prosper202\Benchmarks\Rule\Keyed;
use Prosper202\Benchmarks\Rule\Nullable;
use Prosper202\Benchmarks\Rule\Series;
use Prosper202\Benchmarks\ValueRefused;

/**
 * fatigue.wear v1: how fast ads wear out by age, how the week's days compare
 * and how often the tool's wear flags were right, for one month.
 *
 * Source figures (exact; bucketed here, never sent as they are):
 *   source_type     string, SourceType::ALL
 *   spend           the month's ad spend in the account's currency
 *   ads_with_spend  ads that had spend in the month (minimum 5)
 *   wear_by_age     {"0-6"|"7-13"|"14-27"|"28-55"|"56+": null|{median_weekly_change, iqr}}
 *   weekday_ratio   7 ratios, Monday first, averaging 1
 *   flags_graded    wear flags whose outcome is known
 *   flag_precision  share of those that were right; null below 10 graded
 */
final class FatigueWear implements Definition
{
    public const TOOL = 'fatigue.wear';
    public const MINIMUM_ADS = 5;
    public const AGES = ['0-6', '7-13', '14-27', '28-55', '56+'];

    public function tool(): string
    {
        return self::TOOL;
    }

    public function version(): int
    {
        return 1;
    }

    public function title(): string
    {
        return 'Ad fatigue';
    }

    public function explanation(): string
    {
        return 'Sends, once a month, how much your ads\' results change from week to week at each age, how each'
            . ' day of the week compares with the average day, and how often the wear warnings turned out right,'
            . ' with your spend and number of ads only as broad ranges. You get back the same figures for'
            . ' businesses like yours, which the ad fatigue tool can use as a starting point while your own'
            . ' history is short.';
    }

    public function fields(): array
    {
        $wear = new Nullable(new Keyed([
            'median_weekly_change' => new Grid(0.01, -1.0, 1.0),
            'iqr' => new Grid(0.01, 0.0, 2.0),
        ]));

        return [
            new Field('source_type', 'source_type', new Choice(SourceType::ALL), 'The kind of traffic most of the spend went to'),
            new Field('spend_band', 'spend', new Band(['<1k' => 0, '1k-5k' => 1000, '5k-25k' => 5000, '25k-100k' => 25000, '100k+' => 100000], Band::MONEY), 'The month\'s ad spend, as a range (your currency, not converted)'),
            new Field('ads_band', 'ads_with_spend', new Band(['5-9' => 5, '10-24' => 10, '25-99' => 25, '100+' => 100], Band::COUNT), 'How many ads had spend, as a range'),
            new Field('wear_by_age', 'wear_by_age', new Keyed(array_fill_keys(self::AGES, $wear), true), 'By ad age in days: the typical week-to-week change in results and its spread (empty where too few ads were that age)'),
            new Field('weekday_ratio', 'weekday_ratio', new Series(7, new Grid(0.01, 0.0, 5.0)), 'Each day of the week, Monday first, compared with the average day'),
            new Field('flags_graded_band', 'flags_graded', new Band(['0' => 0, '1-9' => 1, '10-49' => 10, '50+' => 50], Band::COUNT), 'How many wear warnings have a known outcome, as a range'),
            new Field('flag_precision', 'flag_precision', new Nullable(new Grid(0.05, 0.0, 1.0)), 'The share of those warnings that were right (empty below 10)'),
        ];
    }

    public function meetsMinimum(array $figures): bool
    {
        return is_int($figures['ads_with_spend'] ?? null) && $figures['ads_with_spend'] >= self::MINIMUM_ADS;
    }

    public function minimumSentence(): string
    {
        return 'needs at least ' . self::MINIMUM_ADS . ' ads with spend last month';
    }

    public function refuseImpossible(array $values): void
    {
        $fewFlags = in_array($values['flags_graded_band'], ['0', '1-9'], true);
        if ($fewFlags && $values['flag_precision'] !== null) {
            throw new ValueRefused('flag_precision', 'must be empty when fewer than 10 warnings are graded');
        }
        if (!$fewFlags && $values['flag_precision'] === null) {
            throw new ValueRefused('flag_precision', 'is needed when 10 or more warnings are graded');
        }
        $sum = array_sum($values['weekday_ratio']);
        if (abs($sum - 7.0) > 0.1 + 1e-9) {
            throw new ValueRefused('weekday_ratio', 'must add up to 7 (plus or minus 0.1), not ' . round($sum, 2));
        }
    }
}
