<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Controllers\UsersController;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Spend\LedgerCost;

/**
 * What a split test's visitors cost: the cost the reports show for a click,
 * its ad's spend that hour where the spend ledger has it (LedgerCost), else
 * its own CPC.
 *
 * A cost of 0 is a cost only when something recorded it: the ledger, or a
 * tracker that pays per action and whose click did not convert. Any other 0
 * is a click nobody gave a cost to, and is counted as missing.
 *
 * A click's cost is in the currency the account counted in when it came, and
 * is stored without it. So the costs have one currency only when the account
 * kept one from the test's first click on, that is known for all of the time
 * since (RowCurrency: what an upgraded install counted in before its currency
 * history begins is a guess until the owner says it), and the ledger holds no
 * spend in another in the window (currency()).
 */
final class SplitTestCost
{
    private const NO_CURRENCY = 'Profit per visitor is not known: this account has no currency recorded.';

    private function __construct(
        private readonly Connection $conn,
        private readonly int $userId,
        private readonly string $currency,
        private readonly ?LedgerCost $ledger
    ) {
    }

    /** The cost of the account's clicks in [$from, $to], inclusive, null for no bound. */
    public static function over(Connection $conn, int $userId, ?int $from, ?int $to): self
    {
        $currency = RowCurrency::ofAccount($conn, $userId);

        return new self($conn, $userId, $currency, $currency === RowCurrency::UNKNOWN
            ? null
            : LedgerCost::forReport($conn, $userId, $from, $to, $currency, 'de'));
    }

    /** The join costSql() and recordedSql() need, after 202_dataengine `de`; its binds come before the statement's own. */
    public function join(): string
    {
        return $this->ledger === null ? '' : ' ' . $this->ledger->join;
    }

    /** @return list<int|string> */
    public function binds(): array
    {
        return $this->ledger->binds ?? [];
    }

    public function types(): string
    {
        return $this->ledger->types ?? '';
    }

    /** One click's cost. */
    public function costSql(): string
    {
        return 'COALESCE(' . ($this->ledger?->costSql() ?? 'de.cost') . ', 0)';
    }

    /** 1 where something recorded the click's cost, 0 where nothing did. */
    public function recordedSql(): string
    {
        return '(COALESCE(de.cost, 0) <> 0 OR ' . ($this->ledger?->fromLedgerSql() ?? '0')
            . ' OR (COALESCE(de.leads, 0) = 0 AND EXISTS (SELECT 1 FROM 202_cpa_trackers cpa WHERE cpa.click_id = de.click_id)))';
    }

    /**
     * The one currency the costs since $first are in, or null and why there
     * is not one.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function currency(?int $first): array
    {
        if ($this->currency === RowCurrency::UNKNOWN) {
            return [null, self::NO_CURRENCY];
        }
        if (($this->ledger->otherCurrencyRows ?? 0) > 0) {
            return [null, 'Profit per visitor is not known: some ad spend in this time is recorded in another currency than '
                . $this->currency . '.'];
        }
        if ($first !== null) {
            // Each entry says the currency up to it, the first one at a time as RowCurrency::inForceAt() ranks them.
            $stmt = $this->conn->prepareRead(
                'SELECT changed_at, from_currency, kind FROM 202_currency_changes WHERE user_id = ? AND changed_at > ?'
                . " ORDER BY changed_at, CASE kind WHEN 'change' THEN 0 WHEN 'owner' THEN 1 ELSE 2 END, change_id"
            );
            $this->conn->bind($stmt, 'ii', [$this->userId, $first]);
            $at = null;
            foreach ($this->conn->fetchAll($stmt) as $row) {
                if ($at === (int) $row['changed_at']) {
                    continue;
                }
                $at = (int) $row['changed_at'];
                if ($row['kind'] === 'upgrade') {
                    return [null, 'Profit per visitor is not known: this account\'s currency was not recorded when this test\'s'
                        . ' first visitors came, so what they cost is not known to be in ' . $this->currency . '.'];
                }
                if (UsersController::normalizeCurrency($row['from_currency'] ?? null) !== $this->currency) {
                    return [null, 'Profit per visitor is not known: the account\'s currency changed while this test ran,'
                        . ' so its costs are not in one currency.'];
                }
            }
        }

        return [$this->currency, null];
    }
}
