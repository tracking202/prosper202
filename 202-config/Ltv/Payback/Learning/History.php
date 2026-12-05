<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * An account's customer history as the lifetime models read it, held as
 * columns of plain numbers so a book of a hundred thousand subscriptions
 * fits a request's memory: every subscription billed monthly or yearly in
 * the account's currency, its sources, when it began to bill and ended, its
 * first payment and the signals of its first week; every repeat buyer
 * (a customer with no subscription), their purchases packed as days and
 * values; and the subscriptions' revenue by month of tenure.
 *
 * A month here is MONTH_SECONDS, counted from the Unix epoch ("blocks"):
 * the models need tenure and order, not calendar months, so no zone is
 * involved except in `seasonMonth`, the calendar month of the account's
 * zone a subscription began in.
 *
 * PaybackHistory reads one from the database; the simulator in tests builds
 * the same from a simulated book, and a test holds the two to agree.
 */
final class History
{
    public const float MONTH_SECONDS = 365.25 / 12 * 86400;
    public const int WEEK_SECONDS = 7 * 86400;

    /** A trial has paid or ended unpaid by this many days after it began, and only then counts toward conversion. */
    public const int TRIAL_RESOLVED_DAYS = 45;

    /** The source dimensions, the order of the columns in `subSource` and `buyerSource`. */
    public const array DIMENSIONS = ['ppc_network', 'ppc_account', 'campaign'];

    /** @var list<int> when each subscription began to bill */
    public array $subStart = [];
    /**
     * @var list<int> from when it is observed: its first recorded payment, later
     *     than when it began to bill for one imported with only its recent
     *     payments (left truncation: it is known to have lasted until then)
     */
    public array $subFrom = [];
    /** @var list<int> when it was canceled, 0 while it bills */
    public array $subEnd = [];
    /** @var list<int> when the customer signed up for it: its trial's start, or $subStart without one */
    public array $subSigned = [];
    /** @var list<bool> billed yearly */
    public array $subAnnual = [];
    /** @var list<float> its first payment, in the account's currency */
    public array $subFirst = [];
    /** @var list<bool> it began with a trial */
    public array $subTrial = [];
    /** @var list<int> the customer's other payments in the week after it began to bill */
    public array $subOrders7 = [];
    /** @var list<bool> the customer had a refund or chargeback in that week */
    public array $subRefund7 = [];
    /** @var list<int> seconds after it began to bill of that week's first refund or chargeback, -1 for none */
    public array $subRefundAt = [];
    /** @var list<list<int>> the days (1-6) of that week the customer made other payments on */
    public array $subOrderDays = [];
    /** @var list<int> the customer, which keeps their subscriptions in one fold */
    public array $subCustomer = [];
    /** @var list<int> the calendar month (1-12) it began in, in the account's zone */
    public array $subSeason = [];
    /** @var array<string, list<int>> dimension => each subscription's source id there, 0 for none */
    public array $subSource = ['ppc_network' => [], 'ppc_account' => [], 'campaign' => []];

    /**
     * Revenue by the block a subscription began to bill in and its month of
     * tenure: [annual 0|1][start block][tenure month] => net amount (refunds
     * taken off where they land).
     *
     * @var array<int, array<int, array<int, float>>>
     */
    public array $revenue = [0 => [], 1 => []];

    /** @var list<int> each repeat buyer's first purchase */
    public array $buyerFirst = [];
    /** @var list<string> the days after the first of each later purchase day, pack('N*') */
    public array $buyerDays = [];
    /** @var list<string> each purchase day's value, the first included, pack('e*') */
    public array $buyerValues = [];
    /** @var list<float> refunds and chargebacks of the buyer, a positive sum */
    public array $buyerRefunded = [];
    /** @var list<int> the buyer's customer id */
    public array $buyerCustomer = [];
    /** @var array<string, list<int>> */
    public array $buyerSource = ['ppc_network' => [], 'ppc_account' => [], 'campaign' => []];

    /**
     * Subscriptions still in a trial (begun, nothing paid yet), which are
     * not in the columns above until they pay.
     *
     * @var list<array{start: int, annual: bool, sources: array{ppc_network: int, ppc_account: int, campaign: int}}>
     */
    public array $pendingTrials = [];

    /** Trials that ended without a payment and began TRIAL_RESOLVED_DAYS or more ago. */
    public int $trialsUnpaid = 0;

    /**
     * Every trial that ended without a payment.
     *
     * @var list<array{start: int, end: int, annual: bool,
     *     sources: array{ppc_network: int, ppc_account: int, campaign: int}}>
     */
    public array $unpaidTrials = [];

    /** Subscriptions billed in another interval (weekly, every three months) and left out. */
    public int $otherIntervals = 0;

    /** Subscriptions in another currency, left out. */
    public int $otherCurrency = 0;

    /** The share of the account's customers read (PaybackHistory::MAX_CUSTOMERS): 1.0 is every one. */
    public float $sampled = 1.0;

    /** @var array<int, int> block => payments (events of a positive amount) in the currency, every customer's */
    public array $paymentsByBlock = [];

    /** @var array<int, int> block => refunds and chargebacks in the currency, every customer's */
    public array $refundsByBlock = [];

    public function __construct(public readonly int $now, public readonly string $currency)
    {
    }

    public static function block(int $time): int
    {
        return (int) floor($time / self::MONTH_SECONDS);
    }

    public static function blockStart(int $block): int
    {
        return (int) ceil($block * self::MONTH_SECONDS);
    }

    public function subscriptions(): int
    {
        return count($this->subStart);
    }

    public function buyers(): int
    {
        return count($this->buyerFirst);
    }

    /**
     * Add one subscription; every column is appended together.
     *
     * @param array{ppc_network: int, ppc_account: int, campaign: int} $sources
     */
    public function addSubscription(
        int $start,
        int $from,
        int $end,
        bool $annual,
        float $first,
        bool $trial,
        int $orders7,
        bool $refund7,
        int $customer,
        int $season,
        array $sources,
        ?int $refundAt = null,
        ?array $orderDays = null,
        ?int $signed = null
    ): void {
        if ($end !== 0 && $end < $start) {
            $end = $start;
        }
        // Without the week's times its signals are taken as seen at once.
        $refundAt ??= $refund7 ? 0 : -1;
        $orderDays ??= $orders7 > 0 ? range(1, min(6, $orders7)) : [];
        $from = max($start, $from);
        $this->subStart[] = $start;
        $this->subFrom[] = $from;
        $this->subEnd[] = $end;
        $this->subAnnual[] = $annual;
        $this->subFirst[] = $first;
        $this->subTrial[] = $trial;
        $this->subOrders7[] = $orders7;
        $this->subRefund7[] = $refund7;
        $this->subRefundAt[] = $refund7 ? max(0, $refundAt) : -1;
        $this->subOrderDays[] = array_values($orderDays);
        $this->subCustomer[] = $customer;
        $this->subSeason[] = $season;
        $this->subSigned[] = min($start, $signed ?? $start);
        foreach (self::DIMENSIONS as $dim) {
            $this->subSource[$dim][] = $sources[$dim];
        }
    }

    /** @param array{ppc_network: int, ppc_account: int, campaign: int} $sources */
    public function addPendingTrial(int $start, bool $annual, array $sources): void
    {
        $this->pendingTrials[] = ['start' => $start, 'annual' => $annual, 'sources' => $sources];
    }

    /**
     * A trial that ended without a payment ($end, its cancellation). It
     * counts toward conversion once it began TRIAL_RESOLVED_DAYS ago.
     *
     * @param array{ppc_network: int, ppc_account: int, campaign: int} $sources
     */
    public function addUnpaidTrial(int $start, int $end, bool $annual, array $sources): void
    {
        $this->unpaidTrials[] = ['start' => $start, 'end' => max($start, $end), 'annual' => $annual, 'sources' => $sources];
        if ($start <= $this->now - self::TRIAL_RESOLVED_DAYS * 86400) {
            $this->trialsUnpaid++;
        }
    }

    /**
     * The share of trials that went on to pay: trials begun
     * TRIAL_RESOLVED_DAYS or more ago that paid, over those and the ones
     * that ended unpaid, with one of each added so a history with neither
     * answers a half. A trial begun since has not had the time to end
     * either way, so neither outcome of one counts.
     */
    public function trialConversion(): float
    {
        $paid = 0;
        foreach ($this->trialOutcomes('ppc_network') as $outcomes) {
            foreach ($outcomes as [$x]) {
                $paid += $x > 0 ? 1 : 0;
            }
        }

        return ($paid + 1) / ($paid + $this->trialsUnpaid + 2);
    }

    /**
     * How long the trials begun TRIAL_RESOLVED_DAYS or more ago ran, in
     * seconds: to the first payment of those that paid, to the end of
     * those that did not.
     *
     * @return array{paid: list<int>, unpaid: list<int>}
     */
    public function trialDurations(): array
    {
        $resolved = $this->now - self::TRIAL_RESOLVED_DAYS * 86400;
        $out = ['paid' => [], 'unpaid' => []];
        foreach ($this->subTrial as $i => $trial) {
            if ($trial && $this->subSigned[$i] <= $resolved) {
                $out['paid'][] = $this->subStart[$i] - $this->subSigned[$i];
            }
        }
        foreach ($this->unpaidTrials as $t) {
            if ($t['start'] <= $resolved) {
                $out['unpaid'][] = $t['end'] - $t['start'];
            }
        }

        return $out;
    }

    /**
     * Each source's trials begun TRIAL_RESOLVED_DAYS or more ago in $dim:
     * [1, 1] for one that paid, [0, 1] for one that ended unpaid. Unpaid
     * trials counted in trialsUnpaid without a record of their source are
     * left out.
     *
     * @return array<int, list<array{0: float, 1: float}>>
     */
    public function trialOutcomes(string $dim): array
    {
        $resolved = $this->now - self::TRIAL_RESOLVED_DAYS * 86400;
        $out = [];
        foreach ($this->subTrial as $i => $trial) {
            if ($trial && $this->subSigned[$i] <= $resolved) {
                $out[$this->subSource[$dim][$i]][] = [1.0, 1.0];
            }
        }
        foreach ($this->unpaidTrials as $t) {
            if ($t['start'] <= $resolved) {
                $out[$t['sources'][$dim]][] = [0.0, 1.0];
            }
        }

        return $out;
    }

    public function addRevenue(bool $annual, int $startBlock, int $tenure, float $amount): void
    {
        $a = $annual ? 1 : 0;
        $this->revenue[$a][$startBlock][$tenure] = ($this->revenue[$a][$startBlock][$tenure] ?? 0.0) + $amount;
    }

    /**
     * @param list<int> $days days after the first purchase of each later purchase day, ascending
     * @param list<float> $values each purchase day's value, the first purchase's first
     * @param array{ppc_network: int, ppc_account: int, campaign: int} $sources
     */
    public function addBuyer(int $first, array $days, array $values, float $refunded, int $customer, array $sources): void
    {
        if (count($values) !== count($days) + 1) {
            throw new \InvalidArgumentException('A buyer has one value per purchase day, the first included');
        }
        $this->buyerFirst[] = $first;
        $this->buyerDays[] = pack('N*', ...$days);
        $this->buyerValues[] = pack('e*', ...$values);
        $this->buyerRefunded[] = $refunded;
        $this->buyerCustomer[] = $customer;
        foreach (self::DIMENSIONS as $dim) {
            $this->buyerSource[$dim][] = $sources[$dim];
        }
    }

    /** @return list<int> */
    public function buyerDays(int $i): array
    {
        $s = $this->buyerDays[$i];

        return $s === '' ? [] : array_values(unpack('N*', $s));
    }

    /** @return list<float> */
    public function buyerValues(int $i): array
    {
        return array_values(unpack('e*', $this->buyerValues[$i]));
    }

    /**
     * The history as it stood at $asOf: subscriptions and buyers that had
     * begun, cancellations and purchases before it, and revenue of tenure
     * months that had ended by it (a month of tenure of a subscription that
     * began in block c ends by the start of block c + t + 2).
     */
    public function asOf(int $asOf): self
    {
        if ($asOf >= $this->now) {
            return $this;
        }
        $h = new self($asOf, $this->currency);
        foreach ($this->subStart as $i => $start) {
            if ($this->subFrom[$i] >= $asOf) {
                // On a trial then, not yet paid: what a pending trial is now.
                if ($this->subTrial[$i] && $this->subSigned[$i] < $asOf && $this->subFrom[$i] === $start) {
                    $h->pendingTrials[] = ['start' => $this->subSigned[$i], 'annual' => $this->subAnnual[$i],
                        'sources' => [
                            'ppc_network' => $this->subSource['ppc_network'][$i],
                            'ppc_account' => $this->subSource['ppc_account'][$i],
                            'campaign' => $this->subSource['campaign'][$i],
                        ]];
                }
                continue;
            }
            $end = $this->subEnd[$i];
            // The first week as far as it had gone by $asOf.
            $refundAt = $this->subRefundAt[$i] >= 0 && $start + $this->subRefundAt[$i] < $asOf
                ? $this->subRefundAt[$i] : -1;
            $orderDays = array_values(array_filter(
                $this->subOrderDays[$i],
                static fn (int $d): bool => $start + ($d + 1) * 86400 <= $asOf
            ));
            $h->addSubscription(
                $start,
                $this->subFrom[$i],
                $end !== 0 && $end < $asOf ? $end : 0,
                $this->subAnnual[$i],
                $this->subFirst[$i],
                $this->subTrial[$i],
                $start + self::WEEK_SECONDS <= $asOf ? $this->subOrders7[$i] : count($orderDays),
                $refundAt >= 0,
                $this->subCustomer[$i],
                $this->subSeason[$i],
                [
                    'ppc_network' => $this->subSource['ppc_network'][$i],
                    'ppc_account' => $this->subSource['ppc_account'][$i],
                    'campaign' => $this->subSource['campaign'][$i],
                ],
                $refundAt,
                $orderDays,
                $this->subSigned[$i]
            );
        }
        $asOfBlock = self::block($asOf);
        foreach ($this->revenue as $annual => $byStart) {
            foreach ($byStart as $c => $byTenure) {
                foreach ($byTenure as $t => $amount) {
                    if ($c + $t + 2 <= $asOfBlock) {
                        $h->revenue[$annual][$c][$t] = $amount;
                    }
                }
            }
        }
        foreach ($this->pendingTrials as $p) {
            if ($p['start'] < $asOf) {
                $h->pendingTrials[] = $p;
            }
        }
        foreach ($this->unpaidTrials as $t) {
            if ($t['end'] < $asOf) {
                $h->addUnpaidTrial($t['start'], $t['end'], $t['annual'], $t['sources']);
            } elseif ($t['start'] < $asOf) {
                // Still in its trial then: what a pending trial is now.
                $h->pendingTrials[] = ['start' => $t['start'], 'annual' => $t['annual'], 'sources' => $t['sources']];
            }
        }
        $h->otherIntervals = $this->otherIntervals;
        $h->otherCurrency = $this->otherCurrency;
        $h->sampled = $this->sampled;
        $h->paymentsByBlock = array_filter($this->paymentsByBlock, static fn (int $b): bool => $b < $asOfBlock,
            ARRAY_FILTER_USE_KEY);
        $h->refundsByBlock = array_filter($this->refundsByBlock, static fn (int $b): bool => $b < $asOfBlock,
            ARRAY_FILTER_USE_KEY);
        foreach ($this->buyerFirst as $i => $first) {
            if ($first >= $asOf) {
                continue;
            }
            $limit = intdiv($asOf - $first, 86400);
            $days = [];
            $values = $this->buyerValues($i);
            $kept = [$values[0]];
            foreach ($this->buyerDays($i) as $j => $day) {
                if ($day < $limit) {
                    $days[] = $day;
                    $kept[] = $values[$j + 1];
                }
            }
            $h->addBuyer($first, $days, $kept, $this->buyerRefunded[$i], $this->buyerCustomer[$i], [
                'ppc_network' => $this->buyerSource['ppc_network'][$i],
                'ppc_account' => $this->buyerSource['ppc_account'][$i],
                'campaign' => $this->buyerSource['campaign'][$i],
            ]);
        }

        return $h;
    }
}
