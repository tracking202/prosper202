<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Definitions;

use Prosper202\Benchmarks\Definition;
use Prosper202\Benchmarks\Field;
use Prosper202\Benchmarks\Rule\Choice;
use Prosper202\Benchmarks\Rule\Grid;
use Prosper202\Benchmarks\Rule\Keyed;
use Prosper202\Benchmarks\Rule\Nullable;

/**
 * fatigue.wear v1: how fast an ad's own conversion rate changes from week to
 * week at each age, over the trailing 12 months.
 *
 * Source figures (exact; bucketed here, never sent as they are):
 *   source_type     string, SourceType::ALL: the account's largest by spend
 *   wear_by_age     {"0-13"|"14-41"|"42+": null (fewer than 3 ads observed at that age)
 *                    | the median weekly change in the ad's own conversion rate}
 *   ads_with_spend  gate, never sent: ads with spend in the window (minimum 5)
 *   days_of_data    gate, never sent (ContributionSource::MINIMUM_DAYS)
 */
final class FatigueWear implements Definition
{
    public const TOOL = 'fatigue.wear';
    public const MINIMUM_ADS = 5;
    public const AGES = ['0-13', '14-41', '42+'];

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
        return 'Sends, once each half-year, how much an ad\'s own conversion rate typically changes from one week'
            . ' to the next when the ad is up to 2 weeks old, 2 to 6 weeks old, and older, over your last 12'
            . ' months, rounded to steps of 2 points, with the kind of traffic most of your spend went to. Your'
            . ' spend, your ads and their names are not sent. You get back the same figures for businesses like'
            . ' yours, which the ad fatigue tool can use as a starting point while your own history is short.';
    }

    public function groupFields(): array
    {
        return [
            new Field('source_type', 'source_type', new Choice(SourceType::ALL), 'The kind of traffic most of your spend went to'),
        ];
    }

    public function fields(): array
    {
        $change = new Nullable(new Grid(0.02, -0.40, 0.20));

        return [
            new Field('wear_by_age', 'wear_by_age', new Keyed(array_fill_keys(self::AGES, $change), true),
                'By ad age in days: the typical change in an ad\'s conversion rate from one week to the next (-0.10 is 10% lower; empty where fewer than 3 ads were that age)'),
        ];
    }

    public function gates(): array
    {
        return ['ads_with_spend'];
    }

    public function meetsMinimum(array $figures): bool
    {
        return is_int($figures['ads_with_spend'] ?? null) && $figures['ads_with_spend'] >= self::MINIMUM_ADS;
    }

    public function minimumSentence(): string
    {
        return 'needs at least ' . self::MINIMUM_ADS . ' ads with spend in the last 12 months';
    }

    public function refuseImpossible(array $values): void
    {
        // Keyed refuses every age empty; nothing else is impossible.
    }
}
