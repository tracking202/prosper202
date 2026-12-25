<?php

declare(strict_types=1);

namespace Prosper202\Spend;

use Api\V3\Controllers\UsersController;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ShowRows;

/**
 * The cost of 202_clicks rows as the reports cost them (LedgerCost), for a
 * read that sums the clicks themselves rather than 202_dataengine: the
 * rotator page, the attribution breakdown and LTV's spend. Each click is
 * tied to its report row, which carries what the ledger is matched by; a
 * click with no report row yet, or no billed ad, keeps its click_cpc.
 *
 * With no ledger row of the account in the window, join() is '' and
 * costSql() the click's CPC: the read is what it was before the ledger.
 */
final class ClickRowCost
{
    /** The report row's alias, outside the aliases the reads use; join() spells it. */
    private const string ROW = 'slde';

    private function __construct(
        private readonly ?LedgerCost $ledger,
        private readonly string $clicks,
        private readonly string $currency,
    ) {
    }

    /**
     * The cost of $userId's clicks in [$from, $to] (inclusive, null for no
     * bound), in a read that calls 202_clicks $clicks.
     */
    public static function forWindow(Connection $conn, int $userId, ?int $from, ?int $to, string $clicks = 'c'): self
    {
        $stmt = $conn->prepareRead('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);
        $currency = UsersController::normalizeCurrency($conn->fetchOne($stmt)['user_account_currency'] ?? null);

        return new self(LedgerCost::forReport($conn, $userId, $from, $to, $currency, self::ROW), $clicks, $currency);
    }

    /** Whether any click of the window may be costed from the ledger; false when every cost is the CPC. */
    public function readsLedger(): bool
    {
        return $this->ledger !== null && $this->ledger->join !== '';
    }

    /** What the read joins after its 202_clicks, with binds() before its own; '' when every cost is the CPC. */
    public function join(): string
    {
        if (!$this->readsLedger()) {
            return '';
        }
        $c = $this->clicks;

        return " LEFT JOIN 202_dataengine slde ON slde.user_id = $c.user_id AND slde.click_id = $c.click_id"
            . " AND slde.click_time = $c.click_time " . $this->ledger?->join . ' ';
    }

    /** @return list<int|string> join()'s, in its order */
    public function binds(): array
    {
        return $this->readsLedger() ? $this->ledger->binds : [];
    }

    public function types(): string
    {
        return $this->readsLedger() ? $this->ledger->types : '';
    }

    /**
     * One row's cost, for the read to sum. With $shown (joined by its
     * columnJoin()), as the reports cost that row: a repeat visit that counts
     * no click takes no share of its ad's spend.
     */
    public function costSql(?ShowRows $shown = null): string
    {
        $shown ??= ShowRows::plain();
        $cpc = $shown->column('cost', $this->clicks . '.click_cpc', $this->clicks);
        if (!$this->readsLedger()) {
            return $cpc;
        }
        $share = $this->ledger->costSql()
            . ($shown->isPlain() ? '' : ' * ' . $shown->column('clicks', '1', $this->clicks));

        return 'CASE WHEN ' . $this->ledger->fromLedgerSql() . ' THEN ' . $share . " ELSE $cpc END";
    }

    /**
     * What the read says beside its figures (LedgerCost::meta(), and the
     * currency its money is in), or null when the ledger holds nothing in
     * the window.
     *
     * @return array<string, mixed>|null
     */
    public function meta(string $timezone): ?array
    {
        return $this->ledger === null ? null : $this->ledger->meta($timezone) + ['currency' => $this->currency];
    }
}
