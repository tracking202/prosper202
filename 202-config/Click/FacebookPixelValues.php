<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Conversion\FacebookPixelId;
use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Setup\FacebookPixelAssistantSettings;

/**
 * What a Facebook Pixel Assistant's outbound click is worth, worked out by
 * the cron job for each traffic source that may need it: the source's income
 * over its outbound clicks since the start of the hour seven days ago. The
 * landing page's request reads the one row
 * (FacebookPixelAssistantScript::storedValue()) and sums nothing.
 *
 * A row holds no value (`epv` NULL) when there is nothing to divide, when
 * the account's currency is not a currency code, or when some of that income
 * is in another currency: nothing converts it, and the value is one amount
 * in one currency.
 */
final class FacebookPixelValues
{
    /** The days the value looks back over, as in paid 1.9.56. */
    public const DAYS = 7;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Works out each source due at $now: one with no row, one whose row is
     * of an earlier hour (or of a time to come, after a clock was set back),
     * one whose account changed its currency. Asked every minute, so a page
     * switched on, or a pixel added, has its value within one or two. An
     * account that fails is logged, keeps its rows, and is due again.
     *
     * @return array{sources: int, failed: int} the sources written, the accounts that failed
     */
    public function workOutDue(int $now): array
    {
        $hour = intdiv($now, 3600) * 3600;
        $due = [];
        foreach ($this->wanted() as $row) {
            $at = is_numeric($row['worked_out_at'] ?? null) ? (int) $row['worked_out_at'] : null;
            $currency = self::currencyCode($row['user_account_currency'] ?? null);
            if ($at === null || $at < $hour || $at > $now || (string) $row['currency'] !== $currency) {
                $due[(int) $row['user_id']][] = (int) $row['ppc_account_id'];
            }
        }
        $done = ['sources' => 0, 'failed' => 0];
        foreach ($due as $userId => $sources) {
            try {
                [$currency, $values] = $this->values($userId, $sources, $now);
                foreach ($values as $source => $value) {
                    $this->store($source, $userId, $value, $currency, $now);
                    $done['sources']++;
                }
            } catch (\Throwable $e) {
                $done['failed']++;
                error_log('Facebook Pixel Assistant: the values of account ' . $userId
                    . ' were not worked out, the next minute tries again: ' . $e->getMessage());
            }
        }
        $this->removeOld($now - FacebookPixelAssistantScript::VALUE_KEPT);

        return $done;
    }

    /** Rows too old to send: of a source no page asks about any more, or of an account that fails. */
    private function removeOld(int $before): void
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT DISTINCT user_id FROM 202_bot202_facebook_pixel_values WHERE worked_out_at < ?'
        );
        $this->conn->bind($stmt, 'i', [$before]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $stmt = $this->conn->prepareWrite(
                'DELETE FROM 202_bot202_facebook_pixel_values WHERE user_id = ? AND worked_out_at < ?'
            );
            $this->conn->bind($stmt, 'ii', [(int) $row['user_id'], $before]);
            $this->conn->executeUpdate($stmt);
        }
    }

    /**
     * Every source a page may ask the value of, with the row it has: the
     * sources with an assistant's pixel, of each account with a simple page
     * whose assistant sends it.
     *
     * @return list<array<string, mixed>>
     */
    private function wanted(): array
    {
        $events = implode(', ', array_keys(FacebookPixelAssistantSettings::CLICK_EVENTS));
        $stmt = $this->conn->prepareWrite(
            'SELECT a.ppc_account_id, a.user_id, up.user_account_currency, v.currency, v.worked_out_at
               FROM 202_users AS u
               JOIN 202_ppc_accounts AS a ON a.user_id = u.user_id
               LEFT JOIN 202_users_pref AS up ON up.user_id = a.user_id
               LEFT JOIN 202_bot202_facebook_pixel_values AS v
                      ON v.ppc_account_id = a.ppc_account_id AND v.user_id = a.user_id
              WHERE u.user_deleted = 0
                AND EXISTS (SELECT 1
                              FROM 202_landing_pages AS lp
                              JOIN 202_bot202_facebook_pixel_assistant AS fb ON fb.landing_page_id = lp.landing_page_id
                             WHERE lp.user_id = u.user_id AND lp.landing_page_type = 0
                               AND fb.b202_fbpa_status = 1 AND fb.b202_fbpa_dynamic_epv = 1
                               AND fb.b202_fbpa_outbound_clicks IN (' . $events . '))
                AND EXISTS (SELECT 1
                              FROM 202_ppc_account_pixels AS p
                             WHERE p.ppc_account_id = a.ppc_account_id AND p.pixel_type_id = ?)
              ORDER BY a.user_id, a.ppc_account_id'
        );
        $this->conn->bind($stmt, 'i', [FacebookPixelId::PIXEL_TYPE]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * The account's currency ('' for none known) and each source's value in
     * it, null for none, all read at one moment.
     *
     * @param non-empty-list<int> $sources
     * @return array{0: string, 1: array<int, string|null>}
     */
    public function values(int $userId, array $sources, int $now): array
    {
        $since = (intdiv($now, 3600) - self::DAYS * 24) * 3600;

        return $this->conn->atOneMoment(function () use ($userId, $sources, $since): array {
            $values = array_fill_keys($sources, null);
            $stmt = $this->conn->prepareRead('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ?');
            $this->conn->bind($stmt, 'i', [$userId]);
            // No preferences row is no known currency: no value, rather than a guessed USD.
            $currency = self::currencyCode($this->conn->fetchOne($stmt)['user_account_currency'] ?? null);
            if ($currency === '') {
                error_log('Facebook Pixel Assistant: user ' . $userId
                    . '\'s currency is unknown or not a currency code; its pages send no value');

                return ['', $values];
            }
            [$elsewhere, $types, $binds] = self::earnedInAnother($this->conn, $userId, $currency, $since);
            $in = implode(', ', array_fill(0, count($sources), '?'));
            $stmt = $this->conn->prepareRead(
                "SELECT de.ppc_account_id, SUM(de.income) AS income, SUM(de.click_out) AS click_out,
                        SUM($elsewhere) AS elsewhere
                   FROM 202_dataengine de
                  WHERE de.user_id = ? AND de.click_time >= ? AND de.ppc_account_id IN ($in)
                  GROUP BY de.ppc_account_id"
            );
            $types .= 'ii' . str_repeat('i', count($sources));
            $this->conn->bind($stmt, $types, [...$binds, $userId, $since, ...$sources]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $out = is_numeric($row['click_out'] ?? null) ? (float) $row['click_out'] : 0.0;
                $income = is_numeric($row['income'] ?? null) ? (float) $row['income'] : 0.0;
                $divides = $out > 0 && (int) ($row['elsewhere'] ?? 0) === 0;
                $value = $divides ? number_format($income / $out, 2, '.', '') : '0.00';
                $values[(int) $row['ppc_account_id']] = (float) $value > 0 ? $value : null;
            }

            return [$currency, $values];
        });
    }

    private function store(int $source, int $userId, ?string $value, string $currency, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_bot202_facebook_pixel_values (ppc_account_id, user_id, epv, currency, worked_out_at)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), epv = VALUES(epv), currency = VALUES(currency),
                    worked_out_at = VALUES(worked_out_at)'
        );
        $this->conn->bind($stmt, 'iissi', [$source, $userId, $value, $currency, $now]);
        $this->conn->executeUpdate($stmt);
    }

    /** A stored currency when it is a currency code, else ''. */
    private static function currencyCode(mixed $stored): string
    {
        return is_string($stored) && preg_match('/^[A-Z]{3}$/D', $stored) === 1 ? $stored : '';
    }

    /**
     * SQL that is 1 for a click (`de`) with money in another currency than
     * $currency, by the rules a report splits its income by (ClickCurrencies,
     * CarriedValues), with its bind types and values. It asks, inside the
     * week's one sum, for the ledger rows of each click that has income, and
     * reads no sale of before the week.
     *
     * @return array{0: string, 1: string, 2: list<int|string>}
     */
    private static function earnedInAnother(Connection $conn, int $userId, string $currency, int $since): array
    {
        // Before the upgrade adds the column every amount is the account's.
        if (!RowCurrency::columnsPresent($conn)) {
            return ['0', '', []];
        }
        $recorded = RowCurrency::recorded($conn, $userId);
        $others = array_values(array_filter(
            $recorded,
            static fn (string $stored): bool => RowCurrency::read($stored) !== $currency
        ));
        $any = [];
        $types = '';
        $values = [];
        if ($others !== []) {
            $in = implode(', ', array_fill(0, count($others), '?'));
            $any[] = 'EXISTS (SELECT 1 FROM 202_conversion_logs cl'
                . " WHERE cl.click_id = de.click_id AND cl.user_id = de.user_id AND cl.currency IN ($in)"
                . ' AND ' . LedgerReportSql::countedPredicate('cl')
                . ' GROUP BY cl.currency HAVING SUM(cl.click_payout) <> 0)';
            // A value from before the ledger is in its newest pre_ledger row's.
            $any[] = 'de.income <> 0 AND EXISTS (SELECT 1 FROM 202_conversion_logs p LEFT JOIN 202_conversion_logs n'
                . ' ON n.click_id = p.click_id AND n.user_id = p.user_id'
                . " AND (n.superseded_reason IS NULL OR n.superseded_reason <> 'pre_ledger' OR n.conv_id > p.conv_id)"
                . ' WHERE p.click_id = de.click_id AND p.user_id = de.user_id'
                . " AND p.superseded_reason = 'pre_ledger' AND p.currency IN ($in) AND n.conv_id IS NULL)";
            $types = str_repeat('s', 2 * count($others));
            $values = [...$others, ...$others];
        }
        // With no ledger row at all it is in the currency of the click's time, or in none known.
        $times = [];
        $spans = in_array(RowCurrency::UNKNOWN, $recorded, true)
            ? [['from' => null, 'to' => null, 'currency' => RowCurrency::UNKNOWN]]
            : RowCurrency::inForceDuring($conn, $userId, $since, null);
        foreach ($spans as $span) {
            if ($span['currency'] === $currency) {
                continue;
            }
            $at = [];
            foreach (['>=' => $span['from'], '<=' => $span['to']] as $sign => $time) {
                if ($time !== null) {
                    $at[] = "de.click_time $sign ?";
                    $types .= 'i';
                    $values[] = $time;
                }
            }
            $times[] = $at === [] ? '1 = 1' : '(' . implode(' AND ', $at) . ')';
        }
        if ($times !== []) {
            $any[] = 'de.income <> 0 AND (' . implode(' OR ', $times) . ')'
                . ' AND NOT EXISTS (SELECT 1 FROM 202_conversion_logs m'
                . ' WHERE m.click_id = de.click_id AND m.user_id = de.user_id)';
        }
        if ($any === []) {
            return ['0', '', []];
        }

        return ['IF(de.leads = 0 AND de.income = 0, 0, ' . implode(' OR ', $any) . ')', $types, $values];
    }
}
