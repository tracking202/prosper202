<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * Signs in the account's own history that its revenue events are
 * incomplete, which no amount of history would correct: a month with next
 * to no payments between two full ones (payments not imported for it, which
 * reads as customers who stopped paying), and no refund or chargeback at
 * all over a long history with many payments (refunds not imported, which
 * reads as revenue kept). Each is a warning on every learned row
 * (PaybackLearning::inputWarnings()), not a verdict on the account.
 */
final class InputChecks
{
    /** Payments each neighbouring month needs before a month between them can look empty. */
    public const int GAP_NEIGHBOUR_PAYMENTS = 20;

    /** A month with fewer than this share of its smaller neighbour's payments looks empty. */
    public const float GAP_SHARE = 0.25;

    /** Payments and months of history after which none refunded looks like refunds not imported. */
    public const int REFUNDS_MIN_PAYMENTS = 500;
    public const int REFUNDS_MIN_MONTHS = 12;

    /**
     * @return array{data_gap: ?array{message: string, months: list<string>},
     *     refunds_missing: ?array{message: string, payments: int, months: int}}
     */
    public static function run(History $h): array
    {
        return ['data_gap' => self::gap($h), 'refunds_missing' => self::refunds($h)];
    }

    /** @return ?array{message: string, months: list<string>} */
    private static function gap(History $h): ?array
    {
        $payments = $h->paymentsByBlock;
        if ($payments === []) {
            return null;
        }
        // Complete months only: the one now is in is still filling.
        $last = History::block($h->now) - 1;
        $first = min(array_keys($payments));
        $months = [];
        for ($b = $first + 1; $b <= $last - 1; $b++) {
            $neighbours = min($payments[$b - 1] ?? 0, $payments[$b + 1] ?? 0);
            if ($neighbours >= self::GAP_NEIGHBOUR_PAYMENTS && ($payments[$b] ?? 0) < self::GAP_SHARE * $neighbours) {
                $months[] = gmdate('Y-m-d', History::blockStart($b));
            }
        }
        if ($months === []) {
            return null;
        }

        return [
            'message' => sprintf(
                'Payments all but stop in the %s from %s, between months with many: if payments were not imported'
                . ' for %s, the customers who paid then read as having left.',
                count($months) === 1 ? 'month' : 'months',
                implode(', ', $months),
                count($months) === 1 ? 'it' : 'them'
            ),
            'months' => $months,
        ];
    }

    /** @return ?array{message: string, payments: int, months: int} */
    private static function refunds(History $h): ?array
    {
        if ($h->paymentsByBlock === [] || array_sum($h->refundsByBlock) > 0) {
            return null;
        }
        $payments = array_sum($h->paymentsByBlock);
        $months = History::block($h->now) - min(array_keys($h->paymentsByBlock));
        if ($payments < self::REFUNDS_MIN_PAYMENTS || $months < self::REFUNDS_MIN_MONTHS) {
            return null;
        }

        return [
            'message' => sprintf(
                'Not one refund or chargeback is recorded against %d payments over %d months: if refunds are not'
                . ' imported, revenue reads higher than what was kept.',
                $payments,
                $months
            ),
            'payments' => $payments,
            'months' => $months,
        ];
    }
}
