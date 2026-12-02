<?php

declare(strict_types=1);

namespace Prosper202\Report\Daypart;

/**
 * What an hour is judged on. Each is a count or a value over an exposure:
 * conversions per unit of cost (cpa) or per click-through (conv_rate), and
 * revenue per unit of cost (roas) or per click (epc). The click metrics let
 * an install that records no cost still read its hours.
 */
enum HourByDayMetric: string
{
    case Cpa = 'cpa';
    case Roas = 'roas';
    case ConvRate = 'conv_rate';
    case Epc = 'epc';

    /** The report column each cell's exposure is read from. */
    public function exposureField(): string
    {
        return match ($this) {
            self::Cpa, self::Roas => 'total_cost',
            self::ConvRate => 'total_click_throughs',
            self::Epc => 'total_clicks',
        };
    }

    /** The exposure's name as the answer states it. */
    public function exposureName(): string
    {
        return match ($this) {
            self::Cpa, self::Roas => 'cost',
            self::ConvRate => 'click_throughs',
            self::Epc => 'clicks',
        };
    }

    /** Judged on revenue rather than on the count of conversions. */
    public function onValue(): bool
    {
        return $this === self::Roas || $this === self::Epc;
    }

    /** Cost is the exposure, so an hour's shortfall is money. */
    public function onCost(): bool
    {
        return $this === self::Cpa || $this === self::Roas;
    }

    /** A lower figure is the better one (a cost per conversion). */
    public function lowerIsBetter(): bool
    {
        return $this === self::Cpa;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_map(static fn (self $m): string => $m->value, self::cases());
    }
}
