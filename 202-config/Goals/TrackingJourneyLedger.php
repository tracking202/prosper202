<?php

declare(strict_types=1);

namespace Prosper202\Goals;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\AmountOutOfRange;
use Prosper202\Conversion\Ledger\ClickValue;
use Prosper202\Conversion\Ledger\ClickValueCalculator;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\LedgerRow;
use Prosper202\Conversion\Ledger\PayoutMode;

/** A fresh click's simulated goal rows. No database writes or delivery callbacks. */
final class TrackingJourneyLedger
{
    private array $slots = [];
    private array $ids = [];
    private array $rows = [];
    private array $live = [];

    public function __construct(private readonly PayoutMode $mode)
    {
    }

    /**
     * Like GoalEngine::execute, write replacements before retiring old rows.
     * Each write recomputes the click and must fit the ledger column. An
     * unmatched outcome survives replay and a revived row keeps its original ID.
     */
    public function reconcile(array $outcomes, array $goals, array $events): void
    {
        $retire = [];
        foreach ($outcomes as $outcome) {
            $slot = $outcome->goalId . ':' . $outcome->version . ':' . $outcome->n;
            $key = $slot . ':' . $outcome->eventId;
            $previous = $this->slots[$slot] ?? null;
            if ($previous !== null && $previous === ($this->ids[$key] ?? null)) {
                continue;
            }
            if ($previous !== null) {
                $retire[] = $previous;
            }
            $id = $this->ids[$key] ??= count($this->ids) + 1;
            $goal = $goals[$outcome->goalId];
            $term = $goal['term'] ?? ($goal['conversion'] ? ['payout' => null] : null);
            [$payable, $units] = GoalEngine::payability($outcome, $term, $events[$outcome->eventId]);
            $this->rows[$id] = new LedgerRow(
                $id, Amount::checkedForColumn($units ?? 0, 'payout'), $payable, false,
                null, ConversionSource::GOAL, null, null, null
            );
            $this->slots[$slot] = $id;
            $this->live[$id] = $outcome;
            if (count($this->slots) > 250) {
                throw new EvaluationTooLarge(250);
            }
            $this->value();
        }
        foreach ($retire as $id) {
            unset($this->rows[$id], $this->live[$id]);
            $this->value();
        }
    }

    /** Return the ledger's counted rows and the exact stored click amount. */
    public function value(): ClickValue
    {
        $value = ClickValueCalculator::calculate(array_values($this->rows), $this->mode);
        if ($value->valueUnits !== null) {
            self::checkClickValue($value->valueUnits);
        }
        return $value;
    }

    public static function checkClickValue(int $units): void
    {
        Amount::checkedForColumn($units, 'click value');
        // The same update writes 202_clicks_spy DECIMAL(8,2). Rounding
        // either sign to a million fails even when the five-place row fits.
        $max = Amount::toUnits('999999.99499');
        if (abs($units) > $max) {
            throw new AmountOutOfRange('click value after rounding to cents', Amount::fromUnits($units), $max);
        }
    }

    /** @return iterable<array{Outcome, LedgerRow}> */
    public function outcomes(): iterable
    {
        foreach ($this->live as $id => $outcome) {
            yield [$outcome, $this->rows[$id]];
        }
    }
}
