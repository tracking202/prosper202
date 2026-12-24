<?php

declare(strict_types=1);

namespace Prosper202\DataEngine;

use Prosper202\Database\Connection;
use Prosper202\Spend\LedgerCost;

/**
 * The report pages' clicks as the REST reports read them: costed from the
 * spend ledger (LedgerCost), and with income in the account's currency alone,
 * each other currency's beside it (ClickCurrencies). This is what stands for
 * 202_dataengine in a page's FROM.
 *
 * With no ledger row of the account in the window and every counted amount
 * in its currency, forPage() answers null and table() is `202_dataengine`,
 * so every page's SQL is the text it always was (LedgerPagesIntegrationTest,
 * PageCurrenciesIntegrationTest). Otherwise table() is a derived table of the
 * account's clicks in the window with every column of 202_dataengine, `cost`
 * and `income` read as said and otherColumns() after them, so each page's
 * own sums, joins and filters run on it unchanged, pre-aggregated or not.
 */
final class LedgerClicks
{
    public const string TABLE = '202_dataengine';

    /** 202_dataengine's columns other than cost, in MiscTables::dataengine() order (LedgerClicksColumnsTest). */
    public const array COLUMNS = [
        'user_id', 'click_id', 'click_time', 'ppc_network_id', 'ppc_account_id', 'aff_network_id',
        'aff_campaign_id', 'landing_page_id', 'keyword_id', 'utm_medium_id', 'utm_source_id',
        'utm_campaign_id', 'utm_term_id', 'utm_content_id', 'text_ad_id', 'click_referer_site_url_id',
        'country_id', 'region_id', 'city_id', 'isp_id', 'browser_id', 'device_id', 'platform_id', 'ip_id',
        'c1_id', 'c2_id', 'c3_id', 'c4_id', 'variable_set_id', 'rotator_id', 'rule_id', 'rule_redirect_id',
        'click_lead', 'click_filtered', 'click_bot', 'click_alp', 'clicks', 'click_out', 'leads', 'payout',
        'income',
    ];

    private function __construct(
        private readonly ?LedgerCost $ledger,
        private readonly string $table,
        public readonly string $currency,
        public readonly ?ClickCurrencies $currencies,
    ) {
    }

    /**
     * What stands for $userId's clicks in a page over [$from, $to], or null
     * when what its `show` reads does ($shown, 202_dataengine itself by
     * default). A page reading every account's clicks ($userId null,
     * DataScope) reads it as it is: a spend ledger and a currency are an
     * account's.
     *
     * Read at the moment of the figures (Connection::atOneMoment()): a sale
     * in a currency this did not see would be added as the account's money.
     *
     * @param ?self $earlier what an earlier moment of the request read over
     *        the same window, whose costs are kept
     */
    public static function forPage(\mysqli $db, ?int $userId, int $from, int $to, ?ShowRows $shown = null, ?self $earlier = null): ?self
    {
        if ($userId === null || $userId <= 0) {
            return null;
        }
        $conn = new Connection($db);
        $stmt = $conn->prepareRead('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);
        $row = $conn->fetchOne($stmt);
        $currency = \Api\V3\Controllers\UsersController::normalizeCurrency($row['user_account_currency'] ?? null);

        $ledger = $earlier?->ledger ?? LedgerCost::forReport($conn, $userId, $from, $to, $currency, 'de');
        $currencies = ClickCurrencies::forReport($conn, $userId, $currency, $from, $to, 'de', shown: $shown);
        if ($ledger === null && $currencies === null) {
            return null;
        }
        if (($ledger === null || $ledger->join === '') && $currencies === null) {
            // No click carries a ledger ad: every cost is the CPC, and the
            // page says only how far the spend reaches and what is unallocated.
            return new self($ledger, self::table(null, $shown), $currency, null);
        }

        $columns = [];
        foreach (self::COLUMNS as $column) {
            $columns[] = $column === 'income' && $currencies !== null ? $currencies->incomeSql() . ' AS income' : 'de.' . $column;
        }
        $columns[] = $ledger === null || $ledger->join === '' ? 'de.cost' : $ledger->costSql() . ' AS cost';
        foreach ($currencies?->columnNames() ?? [] as $column) {
            $columns[] = $currencies->columnSql($column) . ' AS ' . $column;
        }
        $select = implode(', ', $columns);
        $joins = $ledger === null ? '' : self::inline($db, $ledger->join, $ledger->types, $ledger->binds);
        $joins .= $currencies === null ? '' : ' ' . self::inline($db, $currencies->join, $currencies->types, $currencies->binds);
        $table = "(SELECT $select FROM " . self::table(null, $shown) . " AS de $joins"
            . ' WHERE de.user_id = ' . $userId
            . ' AND de.click_time >= ' . $from . ' AND de.click_time <= ' . $to . ')';

        return new self($ledger, $table, $currency, $currencies);
    }

    /**
     * table()'s columns of income in other currencies, which a source that
     * sums the clicks sums too.
     *
     * @return list<string>
     */
    public static function otherColumns(?self $clicks): array
    {
        return $clicks?->currencies?->columnNames() ?? [];
    }

    /** What a page reads in place of 202_dataengine: what its `show` reads without a ledger. */
    public static function table(?self $ledger, ?ShowRows $shown = null): string
    {
        return $ledger === null ? ($shown ?? ShowRows::plain())->table() : $ledger->table;
    }

    /**
     * LedgerCost::meta() (the note, how far the spend reaches, what is
     * unallocated) and the account currency its money is in.
     *
     * @return array<string, mixed>|null null with no spend ledger in the window
     */
    public function meta(string $timezone): ?array
    {
        return $this->ledger === null ? null : $this->ledger->meta($timezone) + ['currency' => $this->currency];
    }

    /**
     * $sql with each `?` replaced by its bind: an int as digits, a string
     * quoted through $db. The pages run their SQL as text. SQL with a `?`
     * inside a literal is refused, since that one is not a placeholder.
     *
     * @param list<int|string> $binds
     */
    public static function inline(\mysqli $db, string $sql, string $types, array $binds): string
    {
        $parts = explode('?', $sql);
        if (count($parts) - 1 !== count($binds) || strlen($types) !== count($binds)) {
            throw new \LogicException('The spend ledger join has ' . (count($parts) - 1) . ' placeholders for '
                . count($binds) . ' binds of types "' . $types . '"');
        }
        // Literals here are plain words, so a double quote, a backslash or an
        // odd quote is a shape this does not read.
        $outside = preg_replace("/'[A-Za-z0-9_]*'/", '', $sql);
        if ($outside === null || strpbrk($outside, "'\"\\") !== false) {
            throw new \LogicException('The join holds a literal whose ? cannot be told from a placeholder');
        }
        $out = $parts[0];
        foreach ($binds as $i => $value) {
            $out .= match ($types[$i]) {
                'i' => (string) (int) $value,
                's' => "'" . $db->real_escape_string((string) $value) . "'",
                default => throw new \LogicException('No bind type ' . $types[$i]),
            };
            $out .= $parts[$i + 1];
        }

        return $out;
    }
}
