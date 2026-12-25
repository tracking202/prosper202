<?php

declare(strict_types=1);

namespace Prosper202\Conversion;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Goals\GoalEngine;
use Prosper202\Goals\WebEvents;
use Prosper202\Report\AccountZone;

/**
 * The sales of visitors who refused tracking, counted without the visitor:
 * a conversion pixel whose request refuses and names no click is matched to
 * none (no cookie, no address), and adds one to its campaign's and day's
 * count here, with its amount. Nothing of the visitor or of the one sale is
 * kept, so a repeat cannot be told from a new sale: a reloaded thank-you
 * page counts again.
 *
 * Apart from every report's conversions and revenue: whether an ad brought
 * the visitor is not known.
 */
final class RefusedSales
{
    /** The campaign of a pixel that names none. */
    public const NO_CAMPAIGN = 0;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * What a pixel's request reports: the units and currency of each sale in
     * it, units null for one whose amount nobody named. None for a refund, or
     * for an event that reaches no goal the campaign pays for by itself.
     *
     * @param array<string, mixed> $get the pixel's query
     * @param string|null $amount its amount (SentAmount), null when it sent none or takes none
     * @return list<array{units: int|null, currency: string}>
     * @throws \Prosper202\Goals\InvalidGoalDefinition for an event that does not read
     * @throws \Prosper202\Conversion\Ledger\AmountOutOfRange for more than a conversion holds
     */
    public function reported(int $userId, int $campaignId, array $get, ?string $amount, string $transactionId, ConversionSource $source, int $at): array
    {
        $currency = RowCurrency::ofAccount($this->conn, $userId);
        if (WebEvents::requested($get) && $campaignId !== self::NO_CAMPAIGN) {
            $events = new WebEvents($this->conn);
            if ($events->campaignEvaluatesEvent($userId, $campaignId, $at, $get)) {
                $reached = (new GoalEngine($this->conn))
                    ->paidByItself($userId, $campaignId, WebEvents::fromQuery($get, $transactionId, $at, true));
                // As for a click (takenEventLeftNoOutcome()): an event no goal answered is the plain sale.
                if ($reached['outcomes'] > 0 || $events->campaignChoseGoals($userId, $campaignId, $at)) {
                    return array_map(static fn (int $units): array => [
                        'units' => Amount::checkedForColumn($units, 'payout'), 'currency' => $currency,
                    ], $reached['paid']);
                }
            }
        }
        if ($campaignId === self::NO_CAMPAIGN) {
            $sale = ['units' => $amount === null ? null : Amount::toUnits($amount), 'currency' => $currency];
        } else {
            $terms = (new MysqlConversionLedger($this->conn))->campaignTerms($campaignId, $userId);
            $sale = $amount === null
                ? ['units' => Amount::toUnits($terms['default_payout']), 'currency' => $currency]
                : (new MysqlConversionRepository($this->conn))->statedMoney(
                    Amount::toUnits($amount),
                    null,
                    $source,
                    $terms['paid_in'],
                    $currency,
                    'of campaign ' . $campaignId
                );
        }
        if ($sale['units'] !== null) {
            if ($sale['units'] < 0) {
                return [];
            }
            Amount::checkedForColumn($sale['units'], 'payout');
        }

        return [['units' => $sale['units'], 'currency' => $sale['currency']]];
    }

    /** One more sale in the day, campaign and currency it belongs to. */
    public function add(int $userId, int $campaignId, ?int $units, string $currency, int $at): void
    {
        $day = (new \DateTimeImmutable('@' . $at))
            ->setTimezone(new \DateTimeZone(AccountZone::read($this->conn, $userId)))->format('Y-m-d');
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO `' . TableRegistry::REFUSED_SALES . '`'
            . ' (user_id, sale_day, aff_campaign_id, currency, sales, without_amount, amount) VALUES (?, ?, ?, ?, 1, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE sales = sales + 1, without_amount = without_amount + VALUES(without_amount),'
            . ' amount = amount + VALUES(amount)'
        );
        $this->conn->bind($stmt, 'isisis', [
            $userId, $day, $campaignId, $currency, $units === null ? 1 : 0, Amount::fromUnits($units ?? 0),
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * The account's counts from one of its days to another, both included,
     * newest first.
     *
     * @param list<int> $campaigns only these; none for every one and the sales that name none
     * @return list<array{day: string, aff_campaign_id: int|null, aff_campaign_name: string|null, currency: string|null, sales: int, without_amount: int, amount: float}>
     */
    public function rows(int $userId, string $fromDay, string $toDay, array $campaigns, int $limit): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT r.sale_day, r.aff_campaign_id, ac.aff_campaign_name, r.currency, r.sales, r.without_amount, r.amount'
            . ' FROM 202_refused_sales AS r'
            . ' LEFT JOIN 202_aff_campaigns AS ac ON (ac.aff_campaign_id = r.aff_campaign_id AND ac.user_id = r.user_id)'
            . ' WHERE r.user_id = ? AND r.sale_day >= ? AND r.sale_day <= ?' . self::oneOf('r.aff_campaign_id', $campaigns)
            . ' ORDER BY r.sale_day DESC, r.sales DESC, r.aff_campaign_id, r.currency LIMIT ?'
        );
        $this->conn->bind($stmt, 'iss' . str_repeat('i', count($campaigns)) . 'i', [$userId, $fromDay, $toDay, ...$campaigns, $limit]);

        return array_map(static fn (array $row): array => [
            'day' => (string) $row['sale_day'],
            'aff_campaign_id' => (int) $row['aff_campaign_id'] === self::NO_CAMPAIGN ? null : (int) $row['aff_campaign_id'],
            'aff_campaign_name' => $row['aff_campaign_name'] === null ? null : (string) $row['aff_campaign_name'],
            'currency' => RowCurrency::forAnswer($row['currency']),
            'sales' => (int) $row['sales'],
            'without_amount' => (int) $row['without_amount'],
            'amount' => (float) $row['amount'],
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * The same days' totals, one per currency.
     *
     * @param list<int> $campaigns
     * @return list<array{currency: string|null, sales: int, without_amount: int, amount: float}>
     */
    public function totals(int $userId, string $fromDay, string $toDay, array $campaigns): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT currency, SUM(sales) AS sales, SUM(without_amount) AS without_amount, SUM(amount) AS amount'
            . ' FROM 202_refused_sales WHERE user_id = ? AND sale_day >= ? AND sale_day <= ?'
            . self::oneOf('aff_campaign_id', $campaigns)
            . ' GROUP BY currency ORDER BY SUM(sales) DESC, currency'
        );
        $this->conn->bind($stmt, 'iss' . str_repeat('i', count($campaigns)), [$userId, $fromDay, $toDay, ...$campaigns]);

        return array_map(static fn (array $row): array => [
            'currency' => RowCurrency::forAnswer($row['currency']),
            'sales' => (int) $row['sales'],
            'without_amount' => (int) $row['without_amount'],
            'amount' => (float) $row['amount'],
        ], $this->conn->fetchAll($stmt));
    }

    /** @param list<int> $campaigns */
    private static function oneOf(string $column, array $campaigns): string
    {
        return $campaigns === [] ? '' : " AND $column IN (" . implode(', ', array_fill(0, count($campaigns), '?')) . ')';
    }
}
