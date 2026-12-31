<?php

declare(strict_types=1);

namespace Prosper202\Spend;

use Prosper202\Database\Connection;
use Prosper202\Report\LocalTime;

/**
 * A report's cost read from the spend ledger where it has the click's ad
 * and hour, and from the click's own CPC everywhere else.
 *
 * A click is matched to the ledger by the ad id its tracking link carried:
 * the value of its traffic source variable whose parameter is `ad_id` (the
 * ChatGPT Ads tracking template sets `ad_id={ad_id}`), and by the UTC hour
 * it arrived in. A platform that has a traffic source mark (SOURCE_PLATFORMS)
 * has its spend matched only to clicks of a source carrying that mark, on an
 * account that has such a source, so a click of another source with the same
 * ad id keeps its own CPC. On an account with no marked source (one set up by
 * hand) the ad id alone matches, as for every other platform. An hour's spend for an ad is shared equally by the
 * account's clicks that carry that ad in that hour; the share replaces each
 * click's CPC. Spend in an hour no click carries the ad in is unallocated:
 * reported beside the figures, never spread onto other hours or clicks.
 *
 * forReport() answers null when the account's ledger has nothing in the
 * window: the report then runs exactly as it did before the ledger
 * existed, so an install that never writes a ledger row reads the same
 * figures to the byte (LedgerCostIntegrationTest).
 *
 * How it stays fast: the variable sets that carry a ledger ad are read
 * first, from the ledger's ads (a few rows, sets()), and handed to the
 * report as a table of whole numbers, so each click reaches its ad and hour
 * by a key on numbers rather than through its variables, and every GROUP BY
 * is on numbers (one on text took seconds per 100,000 clicks; measured on
 * MariaDB 10.11).
 */
final class LedgerCost
{
    /** The traffic source variable parameter that names the click's ad. */
    public const string AD_PARAMETER = 'ad_id';

    /**
     * Ledger platform => the 202_ppc_networks.ppc_network_platform its
     * clicks come from. On an account with a traffic source of that mark
     * (removed or not), a platform listed here is matched only to clicks of
     * such a source. One not listed, or an account with no such source (a
     * source set up by hand, never marked by Add ChatGPT Ads), is matched by
     * the ad id alone.
     */
    public const array SOURCE_PLATFORMS = ['openai_ads' => \Prosper202\Setup\ChatGptAdsSource::PLATFORM];

    /** What a report says when the tie decided which clicks share ChatGPT Ads spend. */
    public const string TIE_NOTE = 'ChatGPT Ads spend goes only to clicks of the account\'s ChatGPT Ads traffic sources'
        . ' (those Add ChatGPT Ads marked); a click of another source with the same ad id keeps its CPC.';

    /** The derived tables' alias prefix in a report, outside ReportsController's join aliases. */
    public const string ALIAS = 'sl';

    /**
     * At most this many ad-hours are read into memory at once (stage());
     * LedgerCostIntegrationTest sets it to 1 to read each hour alone.
     */
    private static int $slicePairs = 50000;

    /** @var \WeakMap<\mysqli, true>|null the connections that refused stage()'s tables */
    private static ?\WeakMap $unstageable = null;

    /**
     * @param list<int|string> $binds the join's, which come before the report's own
     * @param array<string, int> $reachesByPlatform
     * @param int $staged the number of this report's rows in stage()'s tables on $staging's connection, 0 for none;
     *        they are there for as long as this object is, whatever is rolled back
     */
    private function __construct(
        public readonly string $join,
        public readonly array $binds,
        public readonly string $types,
        public readonly int $reaches,
        public readonly array $reachesByPlatform,
        public readonly string $unallocated,
        public readonly int $otherCurrencyRows,
        private readonly string $row = 'de',
        private readonly ?Connection $staging = null,
        private readonly int $staged = 0,
        private readonly bool $tied = false,
    ) {
    }

    /**
     * The ledger's part in a report over [$from, $to] (inclusive, null for
     * no bound) of $userId's clicks, or null when the ledger holds no row
     * of the account in that window. $row is the alias the report gives
     * 202_dataengine (`de` in the REST reports, `2st` on the pages).
     */
    public static function forReport(Connection $conn, int $userId, ?int $from, ?int $to, string $currency, string $row = 'de'): ?self
    {
        [$lo, $hi] = self::hours($from, $to);
        $stmt = $conn->prepareRead(
            'SELECT COUNT(*) AS n, COALESCE(SUM(currency <> ?), 0) AS other,'
            . ' COALESCE(SUM(CASE WHEN currency = ? THEN spend END), 0) AS spend,'
            . ' MIN(CASE WHEN currency = ? THEN hour_start END) AS first_hour,'
            . ' MAX(CASE WHEN currency = ? THEN hour_start END) AS last_hour FROM 202_spend_ledger'
            . ' WHERE user_id = ? AND hour_start >= ? AND hour_start <= ?'
        );
        $conn->bind($stmt, 'ssssiii', [$currency, $currency, $currency, $currency, $userId, $lo, $hi]);
        $held = $conn->fetchOne($stmt);
        if ($held === null) {
            throw new \RuntimeException('Counting the spend ledger rows of a report answered no row');
        }
        if ((int) $held['n'] === 0) {
            return null;
        }
        $byPlatform = (new SpendLedger($conn))->reachesByPlatform($userId);
        if ($byPlatform === []) {
            throw new \RuntimeException('The spend ledger held rows for a report and then none');
        }
        $other = (int) $held['other'];
        if ($held['first_hour'] === null) {
            // Only rows in another currency: nothing is costed from them.
            return new self('', [], '', min($byPlatform), $byPlatform, '0', $other, $row);
        }
        // Only the hours the ledger holds in the account's currency are
        // read, so a report with no window does not scan every click.
        $lo = max($lo, (int) $held['first_hour']);
        $hi = min($hi, (int) $held['last_hour']);

        // The window's own ads decide the tie and the note that says so.
        $platformOf = self::ledgerAds($conn, $userId, $currency, $lo, $hi);
        $marks = self::marks($conn, $userId);
        $tied = self::tied($platformOf, $marks);
        $sets = self::setsFor($conn, $userId, $platformOf, $marks);
        $ledgerRefs = array_map('strval', array_keys($platformOf));
        if ($sets === []) {
            // No click can carry a ledger ad: all of it is unallocated.
            return new self('', [], '', min($byPlatform), $byPlatform, (string) $held['spend'], $other, $row, tied: $tied);
        }
        $alias = self::ALIAS;
        if (preg_match('/^[a-z0-9_]+$/D', $row) !== 1) {
            throw new \InvalidArgumentException("Not a table alias: $row");
        }

        $staged = self::stage($conn, $userId, $currency, $lo, $hi, $sets, $ledgerRefs);
        if ($staged !== null) {
            $join = "LEFT JOIN p202_ledger_sets {$alias}m ON {$alias}m.k = $staged"
                . " AND {$alias}m.set_no = CAST($row.variable_set_id AS UNSIGNED) AND {$alias}m.network_id = $row.ppc_network_id"
                . " LEFT JOIN p202_ledger_hours $alias ON $alias.k = $staged AND $alias.ad_no = {$alias}m.ad_no"
                . " AND $alias.h = $row.click_time DIV 3600";
            $statsSql = "SELECT spend FROM p202_ledger_hours WHERE k = $staged";
            $statsBinds = [];
            $statsTypes = '';
        } else {
            $plan = self::planOf($userId, $currency, $lo, $hi, $sets, $ledgerRefs)
                ?? throw new \LogicException('The spend ledger plan answered nothing for variable sets that carry its ads');
            [$stats, $statsBinds, $statsTypes] = $plan['stats'];
            $join = 'LEFT JOIN (' . $plan['sets'] . ") {$alias}m ON {$alias}m.set_no = CAST($row.variable_set_id AS UNSIGNED)"
                . " AND {$alias}m.network_id = $row.ppc_network_id"
                . " LEFT JOIN ($stats) $alias ON $alias.ad_no = {$alias}m.ad_no AND $alias.h = $row.click_time DIV 3600"
                . " AND $alias.clicks > 0 AND $alias.ledger_rows > 0";
            $statsSql = "SELECT g.spend FROM ($stats) g WHERE g.clicks > 0 AND g.ledger_rows > 0";
        }

        try {
            // Unallocated is what the window holds less what clicks carry, in
            // DECIMAL so no cent is lost to a float.
            $stmt = $conn->prepareRead(
                'SELECT CAST(? AS DECIMAL(40,24)) - COALESCE(SUM(u.spend), 0) AS spend FROM (' . $statsSql . ') u'
            );
            $conn->bind($stmt, 's' . $statsTypes, [(string) $held['spend'], ...$statsBinds]);
            $left = $conn->fetchOne($stmt);
            if ($left === null) {
                throw new \RuntimeException('Summing the unallocated spend of a report answered no row');
            }
        } catch (\Throwable $e) {
            if ($staged !== null) {
                self::unstage($conn, $staged);
            }
            throw $e;
        }

        return new self(
            $join,
            $statsBinds,
            $statsTypes,
            min($byPlatform),
            $byPlatform,
            (string) $left['spend'],
            $other,
            $row,
            $staged === null ? null : $conn,
            $staged ?? 0,
            $tied,
        );
    }

    /**
     * The spend of [$from, $to] (inclusive) that no click carries, per day
     * of $timezone (Y-m-d => spend, days with none left out): the hours of
     * each ledger ad in $currency that no click of the account carried the
     * ad in, matched as forReport() matches them. An unallocated bucket is
     * attributed to the local day its hour starts, once across adjacent
     * windows. A partial bucket starting before $from belongs to the prior
     * window. Pacing adds unallocated spend to an unfiltered account's days.
     *
     * @return array<string, float>
     */
    public static function unallocatedByDay(Connection $conn, int $userId, int $from, int $to, string $currency, string $timezone): array
    {
        [$lo, $hi] = self::hours($from, $to);
        if ($lo < $from) {
            $lo += 3600;
        }
        if ($lo > $hi) {
            return [];
        }
        $local = "DATE_FORMAT(" . LocalTime::datetimeSql('hour_start', $timezone) . ", '%Y-%m-%d')";
        $stmt = $conn->prepareRead("SELECT $local AS day, CAST(SUM(spend) AS DECIMAL(40,24)) AS spend FROM 202_spend_ledger"
            . ' WHERE user_id = ? AND currency = ? AND hour_start >= ? AND hour_start <= ? GROUP BY day');
        $conn->bind($stmt, 'isii', [$userId, $currency, $lo, $hi]);
        $out = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $out[(string) $row['day']] = (float) $row['spend'];
        }
        if ($out === []) {
            return [];
        }
        $platformOf = self::ledgerAds($conn, $userId, $currency, $lo, $hi);
        $sets = self::setsFor($conn, $userId, $platformOf, self::marks($conn, $userId));
        $plan = self::planOf($userId, $currency, $lo, $hi, $sets, array_map('strval', array_keys($platformOf)));
        if ($plan !== null) {
            [$stats, $binds, $types] = $plan['stats'];
            $carried = "DATE_FORMAT(" . LocalTime::datetimeSql('g.h * 3600', $timezone) . ", '%Y-%m-%d')";
            $stmt = $conn->prepareRead("SELECT $carried AS day, CAST(SUM(g.spend) AS DECIMAL(40,24)) AS spend"
                . " FROM ($stats) g WHERE g.clicks > 0 AND g.ledger_rows > 0 GROUP BY day");
            $conn->bind($stmt, $types, $binds);
            foreach ($conn->fetchAll($stmt) as $row) {
                $day = (string) $row['day'];
                if (!isset($out[$day])) {
                    throw new \RuntimeException("Spend carried by clicks on $day, a day the ledger holds none of");
                }
                $out[$day] -= (float) $row['spend'];
            }
        }
        foreach ($out as $day => $spend) {
            if ($spend < 0.005) {
                unset($out[$day]);
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The per-ad, per-hour figures a report joins, written once into
     * temporary tables of this connection keyed as the report reads them:
     * the variable sets carrying a ledger ad (set_no, network_id -> ad_no),
     * the ledger's ads (ad_ref -> ad_no) and, per ad and UTC hour that both
     * the ledger and a click have, the hour's spend and the account's clicks
     * carrying the ad (ad_no, h). A join of the report's clicks with derived
     * tables of the same was read row by row, and each report computed it
     * twice.
     *
     * The rows are read with plain reads and written by this process: an
     * INSERT ... SELECT from 202_dataengine share-locks every click it reads
     * (CLAUDE.md #36). They are read in slices of hours so no slice holds
     * more than $slicePairs ad-hours in memory. Each report's rows carry a
     * random number of its own (`k`, the answer), are deleted with this
     * object (or go with the connection), and are exactly what plan()'s
     * `stats` answers, rows with no click or no ledger row left out.
     *
     * The two a report joins are MyISAM, so that a rollback leaves the rows: a report's
     * object outlives the transaction it was made in (Connection::atOneMoment(),
     * a caller's own, a savepoint), and rows taken back with it would leave
     * every click at its CPC under a note that says the spend is counted. The
     * ads are read here alone, and are too wide for a MyISAM key.
     *
     * Null when this connection cannot make such a table or write to it (the
     * privilege is missing, the engine is off, a server with GTIDs on and
     * binlog_format=STATEMENT refuses both in a transaction): forReport()
     * then joins plan()'s derived tables, which answer the same, slower.
     *
     * @param list<array{set_no: int, network_id: int, ad_ref: string}> $sets
     * @param list<string> $ledgerRefs the ledger's ad ids in those hours
     */
    private static function stage(Connection $conn, int $userId, string $currency, int $lo, int $hi, array $sets, array $ledgerRefs): ?int
    {
        if (isset(self::$unstageable[$conn->readConnection()])) {
            return null;
        }
        try {
            foreach (
                [
                    'p202_ledger_sets' => 'CREATE TEMPORARY TABLE IF NOT EXISTS p202_ledger_sets (k BIGINT UNSIGNED NOT NULL,'
                    . ' set_no BIGINT UNSIGNED NOT NULL, network_id BIGINT UNSIGNED NOT NULL, ad_no INT UNSIGNED NOT NULL,'
                    . ' PRIMARY KEY (k, set_no, network_id)) ENGINE=MyISAM',
                    'p202_ledger_hours' => 'CREATE TEMPORARY TABLE IF NOT EXISTS p202_ledger_hours (k BIGINT UNSIGNED NOT NULL,'
                    . ' ad_no INT UNSIGNED NOT NULL, h INT UNSIGNED NOT NULL, spend DECIMAL(40,24) NOT NULL,'
                    . ' clicks BIGINT NOT NULL, ledger_rows BIGINT NOT NULL, PRIMARY KEY (k, ad_no, h)) ENGINE=MyISAM',
                    'p202_ledger_ads' => 'CREATE TEMPORARY TABLE IF NOT EXISTS p202_ledger_ads (k BIGINT UNSIGNED NOT NULL,'
                    . ' ad_ref VARCHAR(350) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,'
                    . ' ad_no INT UNSIGNED NOT NULL, PRIMARY KEY (k, ad_ref)) ENGINE=InnoDB',
                ] as $table => $ddl
            ) {
                $stmt = $conn->prepareRead($ddl);
                $conn->execute($stmt);
                $stmt->close();
                // A server may put another engine in place of one it does not have, with a warning alone.
                $made = $conn->fetchOne($conn->prepareRead('SHOW CREATE TABLE ' . $table))['Create Table'] ?? '';
                if (str_contains($ddl, 'ENGINE=MyISAM') && !str_contains((string) $made, 'ENGINE=MyISAM')) {
                    throw new \RuntimeException("the server made $table in an engine whose rows a rollback removes");
                }
            }
        } catch (\Throwable $e) {
            self::refused($conn, $e);

            return null;
        }

        $k = random_int(1, PHP_INT_MAX);
        try {
            $adNo = self::adNumbers($sets);
            $rows = [];
            foreach ($sets as $set) {
                $rows[] = "($k, " . $set['set_no'] . ', ' . $set['network_id'] . ', ' . $adNo[self::tieKey($set['ad_ref'])] . ')';
            }
            $staged = self::insertRows($conn, 'INSERT INTO p202_ledger_sets (k, set_no, network_id, ad_no) VALUES ', $rows);

            // The ads by bound value: an ad id is the platform's text.
            $binds = [];
            foreach (self::ledgerNumbers($ledgerRefs, $adNo) as [$ref, $no]) {
                $binds[] = [$ref, $no];
            }
            $staged = $staged && self::insertRows(
                $conn,
                'INSERT INTO p202_ledger_ads (k, ad_ref, ad_no) VALUES ',
                array_fill(0, count($binds), "($k, ?, ?)"),
                $binds,
                'si'
            );
            $ledgerSql = 'SELECT a.ad_no, l.hour_start DIV 3600 AS h,'
                . ' CAST(SUM(l.spend) AS DECIMAL(40,24)) AS spend, COUNT(*) AS ledger_rows FROM 202_spend_ledger l'
                . " JOIN p202_ledger_ads a ON a.k = $k AND a.ad_ref = l.ad_ref"
                . ' WHERE l.user_id = ? AND l.currency = ? AND l.hour_start >= ? AND l.hour_start <= ?'
                . ' GROUP BY a.ad_no, h';
            $clickSql = 'SELECT m.ad_no, d.click_time DIV 3600 AS h, COUNT(*) AS clicks FROM 202_dataengine d'
                . " JOIN p202_ledger_sets m ON m.k = $k"
                . ' AND m.set_no = CAST(d.variable_set_id AS UNSIGNED) AND m.network_id = d.ppc_network_id'
                . ' WHERE d.user_id = ? AND d.click_time >= ? AND d.click_time <= ?'
                . ' GROUP BY m.ad_no, h';

            // Slices of whole UTC hours; each reads the ledger rows and the
            // clicks of its hours that the whole read would have.
            $span = max(1, intdiv(self::$slicePairs, count($adNo)));
            for ($first = intdiv($lo, 3600); $staged && $first <= intdiv($hi, 3600); $first += $span) {
                $last = $first + $span - 1;
                $stmt = $conn->prepareRead($ledgerSql);
                $conn->bind($stmt, 'isii', [$userId, $currency, max($lo, $first * 3600), min($hi, $last * 3600 + 3599)]);
                $spent = [];
                foreach ($conn->fetchAll($stmt) as $l) {
                    $spent[$l['ad_no'] . ':' . $l['h']] = $l;
                }
                if ($spent === []) {
                    continue;
                }
                $stmt = $conn->prepareRead($clickSql);
                $conn->bind($stmt, 'iii', [$userId, max($lo, $first * 3600), min($hi + 3599, $last * 3600 + 3599)]);
                $rows = [];
                foreach ($conn->fetchAll($stmt) as $c) {
                    $l = $spent[$c['ad_no'] . ':' . $c['h']] ?? null;
                    if ($l === null || (int) $c['clicks'] <= 0) {
                        continue;
                    }
                    $spend = (string) $l['spend'];
                    if (preg_match('/^-?\d+(\.\d+)?$/D', $spend) !== 1) {
                        throw new \RuntimeException('The spend ledger summed an hour to a value that is not a number');
                    }
                    $rows[] = "($k, " . (int) $c['ad_no'] . ', ' . (int) $c['h'] . ', ' . $spend . ', '
                        . (int) $c['clicks'] . ', ' . (int) $l['ledger_rows'] . ')';
                }
                $staged = self::insertRows($conn, 'INSERT INTO p202_ledger_hours (k, ad_no, h, spend, clicks, ledger_rows) VALUES ', $rows);
            }
        } catch (\Throwable $e) {
            self::unstage($conn, $k);
            throw $e;
        }

        // Rows of a refused write stay until the connection ends: nothing joins them, and the DELETE would be refused too.
        return $staged ? $k : null;
    }

    /** This connection's reports join derived tables from here on: said once a request, not once a report. */
    private static function refused(Connection $conn, \Throwable $e): void
    {
        self::$unstageable ??= new \WeakMap();
        self::$unstageable[$conn->readConnection()] = true;
        error_log('Spend ledger temporary tables unavailable, the report joins derived tables: ' . $e->getMessage());
    }

    /**
     * Each ad of $sets numbered from 1 in the order first seen, by tieKey():
     * a click may carry `AD_a` or `ad_A ` where another carries `ad_A`, and
     * they are the ledger's one ad.
     *
     * @param list<array{set_no: int, network_id: int, ad_ref: string}> $sets
     * @return array<string, int>
     */
    private static function adNumbers(array $sets): array
    {
        $adNo = [];
        foreach ($sets as $set) {
            $adNo[self::tieKey($set['ad_ref'])] ??= count($adNo) + 1;
        }

        return $adNo;
    }

    /**
     * Each of the ledger's ad ids that a set carries, as the ledger spells
     * it, with adNumbers()'s number: a ledger row is matched to its number by
     * its own spelling, as its case-sensitive column and the indexes on it
     * compare it, and two spellings of one ad have one number.
     *
     * @param list<string> $ledgerRefs
     * @param array<string, int> $adNo
     * @return list<array{0: string, 1: int}>
     */
    private static function ledgerNumbers(array $ledgerRefs, array $adNo): array
    {
        $out = [];
        foreach ($ledgerRefs as $ref) {
            $no = $adNo[self::tieKey($ref)] ?? null;
            if ($no !== null) {
                $out[] = [$ref, $no];
            }
        }

        return $out;
    }

    /**
     * An ad id as sets() matches a click's to the ledger's or a platform's
     * (cc.variable = ad_ref in utf8mb4_general_ci): case and trailing
     * spaces do not count. Exact for ASCII only (é, ß and ı fold otherwise
     * in that collation), so the ledger holds only ASCII ad ids: SpendRow
     * refuses any other by name. A caller that keys either side of that
     * match keys both by this.
     */
    public static function tieKey(string $ref): string
    {
        return mb_strtolower(rtrim($ref, ' '));
    }

    /**
     * The SOURCE_PLATFORMS marks the account's traffic sources carry, removed
     * ones included (their clicks still carry the mark), as mark => true.
     *
     * @return array<string, true>
     */
    private static function marks(Connection $conn, int $userId): array
    {
        $marks = array_values(self::SOURCE_PLATFORMS);
        $stmt = $conn->prepareRead('SELECT DISTINCT ppc_network_platform FROM 202_ppc_networks WHERE user_id = ?'
            . ' AND ppc_network_platform IN (' . implode(', ', array_fill(0, count($marks), '?')) . ')');
        $conn->bind($stmt, 'i' . str_repeat('s', count($marks)), [$userId, ...$marks]);
        $out = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $out[(string) $row['ppc_network_platform']] = true;
        }

        return $out;
    }

    /**
     * Rows after $insert (`INSERT INTO <one of stage()'s tables> (...) VALUES `),
     * a thousand a statement. False when the server refused one: reads that
     * fail are the report's failure, a write is not (refused()).
     *
     * @param list<string> $rows each a VALUES tuple of numbers, or of numbers and placeholders
     * @param list<list<int|string>> $binds each row's values for its placeholders, typed $types
     */
    private static function insertRows(Connection $conn, string $insert, array $rows, array $binds = [], string $types = ''): bool
    {
        try {
            foreach (array_chunk($rows, 1000, true) as $chunk) {
                $stmt = $conn->prepareRead($insert . implode(', ', $chunk));
                if ($binds !== []) {
                    $values = [];
                    foreach (array_keys($chunk) as $i) {
                        array_push($values, ...$binds[$i]);
                    }
                    $conn->bind($stmt, str_repeat($types, count($chunk)), $values);
                }
                $conn->execute($stmt);
                $stmt->close();
            }
        } catch (\Throwable $e) {
            self::refused($conn, $e);

            return false;
        }

        return true;
    }

    /** Removes report $k's rows from stage()'s tables. */
    private static function unstage(Connection $conn, int $k): void
    {
        foreach (
            [
                'DELETE FROM p202_ledger_sets WHERE k = ?',
                'DELETE FROM p202_ledger_hours WHERE k = ?',
                'DELETE FROM p202_ledger_ads WHERE k = ?',
            ] as $delete
        ) {
            try {
                $stmt = $conn->prepareRead($delete);
                $conn->bind($stmt, 'i', [$k]);
                $conn->execute($stmt);
                $stmt->close();
            } catch (\Throwable $e) {
                // The connection's end drops the table.
                error_log('Clearing a spend ledger temporary table failed: ' . $e->getMessage());
            }
        }
    }

    /** A report's staged rows go with the report that joined them. */
    public function __destruct()
    {
        if ($this->staging !== null && $this->staged !== 0) {
            self::unstage($this->staging, $this->staged);
        }
    }

    /**
     * The cost of one row of 202_dataengine (the report's alias for it), for
     * SUM(). A row that counts no click (ShowRows) costs nothing where the
     * ad's spend is known: its click carries that share where it is counted.
     */
    public function costSql(): string
    {
        return $this->join === '' ? $this->row . '.cost'
            : 'COALESCE(' . self::ALIAS . '.spend / ' . self::ALIAS . '.clicks * (' . $this->row . '.clicks > 0), '
                . $this->row . '.cost)';
    }

    /** 1 where costSql() reads a click's cost from the ledger, 0 where from its own CPC. */
    public function fromLedgerSql(): string
    {
        return $this->join === '' ? '0' : '((' . self::ALIAS . '.spend / ' . self::ALIAS . '.clicks) IS NOT NULL)';
    }

    /**
     * What a report says beside figures that use the ledger: how far the
     * spend data reaches (the platform that reaches least; later clicks are
     * costed at their CPC) and the spend that no click carries.
     * unallocated.total_cost is masked with the report's other money
     * (CampaignFigures::REPORT).
     *
     * @return array<string, mixed>
     */
    public function meta(string $timezone): array
    {
        $local = (new \DateTimeImmutable('@' . $this->reaches))->setTimezone(new \DateTimeZone($timezone));
        $meta = [
            'reaches' => $this->reaches,
            'reaches_at' => gmdate('Y-m-d\TH:i:s\Z', $this->reaches),
            'reaches_by_platform' => $this->reachesByPlatform,
            'note' => 'Spend data reaches ' . $local->format('Y-m-d H:i') . " ($timezone)"
                . (count($this->reachesByPlatform) > 1 ? ' for every platform' : '')
                . '. Clicks after that are costed at their CPC.',
            'unallocated' => [
                'total_cost' => (float) $this->unallocated,
                'note' => 'Spend in this window that no click here carries the ad of, for the whole account; in no row or total.'
                    . ($this->tied ? ' ' . self::TIE_NOTE : ''),
            ],
        ];
        if ($this->tied) {
            $meta['tie_note'] = self::TIE_NOTE;
        }
        if ($this->otherCurrencyRows > 0) {
            $meta['other_currency_rows'] = $this->otherCurrencyRows;
            $meta['other_currency_note'] = 'Ledger rows in a currency other than the account\'s are not counted.';
        }

        return $meta;
    }

    /**
     * The whole UTC hours a window touches: the first hour's start and the
     * last hour's start, both inclusive (0 and the largest stored second
     * when unbounded).
     *
     * @return array{0: int, 1: int}
     */
    public static function hours(?int $from, ?int $to): array
    {
        $lo = $from === null ? 0 : max(0, $from - $from % 3600);
        $hi = $to === null ? 4294963200 : max(0, $to - $to % 3600);

        return [$lo, $hi];
    }

    /**
     * What a read of the ledger's hours [$lo, $hi] (in $currency, or every
     * currency when null) joins clicks with, or null when no variable set of
     * the account carries one of its ads:
     *
     *  - `sets`: set_no, network_id, ad_no: the variable sets carrying a
     *    ledger ad, as SQL of whole numbers (no binds);
     *  - `ads`: ad_ref (as the ledger spells it), ad_no, with its binds;
     *  - `stats`: ad_no, h (the UTC hour's number), spend (the ledger's, at
     *    24 decimals), clicks (the account's clicks carrying the ad in that
     *    hour) and ledger_rows, one row per ledger ad and hour, with its
     *    binds;
     *  - `clicks`: ad_no, h, clicks, with its binds.
     *
     * $sets, when given, is sets()'s answer for the same arguments.
     *
     * @param list<array{set_no: int, network_id: int, ad_ref: string}>|null $sets
     * @return array{sets: string, ads: array{0: string, 1: list<int|string>, 2: string},
     *     stats: array{0: string, 1: list<int|string>, 2: string},
     *     clicks: array{0: string, 1: list<int|string>, 2: string}}|null
     */
    public static function plan(Connection $conn, int $userId, ?string $currency, int $lo, int $hi, ?array $sets = null): ?array
    {
        $platformOf = self::ledgerAds($conn, $userId, $currency, $lo, $hi);
        $sets ??= self::setsFor($conn, $userId, $platformOf, self::marks($conn, $userId));

        return self::planOf($userId, $currency, $lo, $hi, $sets, array_map('strval', array_keys($platformOf)));
    }

    /**
     * plan() for sets already read, given the ledger's ad ids in those hours.
     *
     * @param list<array{set_no: int, network_id: int, ad_ref: string}> $sets
     * @param list<string> $ledgerRefs
     * @return array{sets: string, ads: array{0: string, 1: list<int|string>, 2: string},
     *     stats: array{0: string, 1: list<int|string>, 2: string},
     *     clicks: array{0: string, 1: list<int|string>, 2: string}}|null
     */
    private static function planOf(int $userId, ?string $currency, int $lo, int $hi, array $sets, array $ledgerRefs): ?array
    {
        $adNo = self::adNumbers($sets);
        $numbered = self::ledgerNumbers($ledgerRefs, $adNo);
        if ($numbered === []) {
            return null;
        }
        $setRows = [];
        foreach ($sets as $set) {
            $setRows[] = 'SELECT ' . $set['set_no'] . ' AS set_no, ' . $set['network_id'] . ' AS network_id, '
                . $adNo[self::tieKey($set['ad_ref'])] . ' AS ad_no';
        }
        $setsSql = implode(' UNION ALL ', $setRows);
        $adRows = [];
        $adBinds = [];
        $caseBinds = [];
        foreach ($numbered as [$ref, $no]) {
            $adRows[] = 'SELECT ? AS ad_ref, ' . $no . ' AS ad_no';
            $adBinds[] = $ref;
            array_push($caseBinds, $ref, $no);
        }
        $adsSql = implode(' UNION ALL ', $adRows);
        $adTypes = str_repeat('s', count($adBinds));

        $clickRows = 'SELECT m.ad_no, d.click_time DIV 3600 AS h FROM 202_dataengine d'
            . " JOIN ($setsSql) m ON m.set_no = CAST(d.variable_set_id AS UNSIGNED) AND m.network_id = d.ppc_network_id"
            . ' WHERE d.user_id = ? AND d.click_time >= ? AND d.click_time <= ?';
        $clickBinds = [$userId, $lo, $hi + 3599];
        $clicks = "SELECT c.ad_no, c.h, COUNT(*) AS clicks FROM ($clickRows) c GROUP BY c.ad_no, c.h";

        // The ad's number by a CASE: a join with a derived table of the ads
        // was read row by row (0.5 s over 36,000 rows).
        $adCase = 'CASE l.ad_ref' . str_repeat(' WHEN ? THEN ?', count($adBinds)) . ' END';
        $ledgerRows = "SELECT $adCase AS ad_no, l.hour_start DIV 3600 AS h, l.spend FROM 202_spend_ledger l"
            . ' WHERE l.user_id = ?' . ($currency === null ? '' : ' AND l.currency = ?') . ' AND l.hour_start >= ? AND l.hour_start <= ?'
            . ' AND l.ad_ref IN (' . implode(', ', array_fill(0, count($adBinds), '?')) . ')';
        $ledgerBinds = [...$caseBinds, $userId, ...($currency === null ? [] : [$currency]), $lo, $hi, ...$adBinds];
        $ledgerTypes = str_repeat('si', count($adBinds)) . 'i' . ($currency === null ? '' : 's') . 'ii' . $adTypes;
        $stats = 'SELECT g.ad_no, g.h, CAST(g.spend AS DECIMAL(40,24)) AS spend, COALESCE(k.clicks, 0) AS clicks, g.ledger_rows'
            . ' FROM (SELECT z.ad_no, z.h, SUM(z.spend) AS spend, COUNT(*) AS ledger_rows'
            . " FROM ($ledgerRows) z GROUP BY z.ad_no, z.h) g"
            . " LEFT JOIN ($clicks) k ON k.ad_no = g.ad_no AND k.h = g.h";

        return [
            'sets' => $setsSql,
            'ads' => [$adsSql, $adBinds, $adTypes],
            'stats' => [$stats, [...$ledgerBinds, ...$clickBinds], $ledgerTypes . 'iii'],
            'clicks' => [$clicks, $clickBinds, 'iii'],
        ];
    }

    /**
     * The account's variable sets that carry one ad of the ledger's hours
     * [$lo, $hi] (in $currency, or any when null).
     *
     * The ad id is the set's value of the variable whose parameter is
     * `ad_id`, compared as written (not `AD_ID`), joined as the variables
     * report joins it (the variable or the one a split copied it from)
     * within the account's own traffic sources (CLAUDE.md #27). A set that
     * carries two different values for it is ambiguous and matches nothing.
     * $adRefs, when given, names the ads instead of the ledger's ($currency,
     * $lo and $hi are then not read), all of $platform's, which is then
     * required: an ad of unknown platform would escape the tie below.
     *
     * An ad of a platform in SOURCE_PLATFORMS is carried only by the sets of
     * a traffic source with that platform's mark, when the account has one
     * (marks()); the ledger holds one platform per ad id
     * (SpendLedger::ownerErrors()).
     *
     * @param list<string>|null $adRefs
     * @return list<array{set_no: int, network_id: int, ad_ref: string}>
     */
    public static function sets(
        Connection $conn,
        int $userId,
        ?string $currency,
        int $lo,
        int $hi,
        ?array $adRefs = null,
        ?string $platform = null
    ): array {
        if ($adRefs !== null) {
            if ($platform === null || $platform === '') {
                throw new \InvalidArgumentException('Named ads need their platform, so the traffic source tie applies to them');
            }
            $platformOf = [];
            foreach ($adRefs as $ref) {
                $platformOf[(string) $ref] = $platform;
            }
        } else {
            $platformOf = self::ledgerAds($conn, $userId, $currency, $lo, $hi);
        }

        return self::setsFor($conn, $userId, $platformOf, self::marks($conn, $userId));
    }

    /**
     * The ledger's ads in [$lo, $hi] (in $currency, or any when null), as
     * ad_ref => its platform: the one read of the ledger sets() makes.
     *
     * @return array<string, string>
     */
    private static function ledgerAds(Connection $conn, int $userId, ?string $currency, int $lo, int $hi): array
    {
        $stmt = $conn->prepareRead('SELECT DISTINCT ad_ref, platform FROM 202_spend_ledger WHERE user_id = ?'
            . ($currency === null ? '' : ' AND currency = ?') . ' AND hour_start >= ? AND hour_start <= ?');
        if ($currency === null) {
            $conn->bind($stmt, 'iii', [$userId, $lo, $hi]);
        } else {
            $conn->bind($stmt, 'isii', [$userId, $currency, $lo, $hi]);
        }
        $out = [];
        foreach ($conn->fetchAll($stmt) as $held) {
            $out[(string) $held['ad_ref']] = (string) $held['platform'];
        }

        return $out;
    }

    /**
     * Whether the tie decided anything for these ads: one of them is of a
     * platform in SOURCE_PLATFORMS whose mark the account has.
     *
     * @param array<string, string> $platformOf
     * @param array<string, true> $marks
     */
    private static function tied(array $platformOf, array $marks): bool
    {
        foreach (array_unique($platformOf) as $platform) {
            if (isset(self::SOURCE_PLATFORMS[$platform], $marks[self::SOURCE_PLATFORMS[$platform]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * sets() for ads already read, as ad_ref => platform, given the
     * account's marks().
     *
     * @param array<string, string> $platformOf
     * @param array<string, true> $marks
     * @return list<array{set_no: int, network_id: int, ad_ref: string}>
     */
    private static function setsFor(Connection $conn, int $userId, array $platformOf, array $marks): array
    {
        $byKey = [];
        foreach ($platformOf as $ref => $platform) {
            $byKey[self::tieKey((string) $ref)] = $platform;
        }
        $param = "pv.parameter COLLATE utf8mb4_bin = '" . self::AD_PARAMETER . "'";
        $out = [];
        // Bound in chunks, as SpendLedger::ownerErrors() binds its ads.
        foreach (array_chunk(array_map('strval', array_keys($platformOf)), 500) as $chunk) {
            // CONVERT: a bound value has the connection's character set, and on
            // one that is not utf8mb4 the COLLATE below is refused.
            $ads = implode(' UNION ALL ', array_fill(0, count($chunk), 'SELECT CONVERT(? USING utf8mb4) AS ad_ref'));
            $candidates = 'SELECT DISTINCT vc.variable_set_id FROM (' . $ads . ') ads'
                // A bound value is in the connection's character set, the server's
                // default: latin1 or utf8mb3 refuses a utf8mb4 collation (errno 1253).
                . ' JOIN 202_custom_variables cc'
                . ' ON cc.variable = CONVERT(ads.ad_ref USING utf8mb4) COLLATE utf8mb4_general_ci'
                // The column's own collation: CAST AS CHAR takes the connection's
                // (utf8mb4_0900_ai_ci on MySQL 8.0), and = between the two is refused.
                . ' JOIN 202_variable_sets2 vc ON vc.variables = CONVERT(CAST(cc.custom_variable_id AS CHAR) USING utf8mb4) COLLATE utf8mb4_general_ci';
            $sql = 'SELECT vs.variable_set_id AS set_no, pv.ppc_network_id AS network_id,'
                . ' MIN(CONVERT(cv.variable USING utf8mb4) COLLATE utf8mb4_bin) AS ad_ref,'
                . ' MIN(pn.ppc_network_platform) AS source_platform'
                . ' FROM 202_variable_sets2 vs'
                . ' JOIN 202_custom_variables cv ON cv.custom_variable_id = CAST(vs.variables AS UNSIGNED)'
                . ' JOIN 202_ppc_network_variables pv ON (cv.ppc_variable_id = pv.ppc_variable_id'
                . ' OR cv.ppc_variable_id = pv.copied_from_ppc_variable_id) AND ' . $param
                . ' JOIN 202_ppc_networks pn ON pn.ppc_network_id = pv.ppc_network_id AND pn.user_id = ?'
                . ' WHERE vs.variable_set_id IN (' . $candidates . ") AND cv.variable <> ''"
                . ' GROUP BY vs.variable_set_id, pv.ppc_network_id'
                . ' HAVING COUNT(DISTINCT CONVERT(cv.variable USING utf8mb4) COLLATE utf8mb4_bin) = 1';
            $stmt = $conn->prepareRead($sql);
            $conn->bind($stmt, 'i' . str_repeat('s', count($chunk)), [$userId, ...$chunk]);
            foreach ($conn->fetchAll($stmt) as $row) {
                // The ad as the candidates' match above compares it (tieKey()); a click id
                // the collation folds onto an ad only past ASCII (é7 to e7) is not the ad.
                $platform = $byKey[self::tieKey((string) $row['ad_ref'])] ?? null;
                if ($platform === null) {
                    continue;
                }
                $mark = self::SOURCE_PLATFORMS[$platform] ?? null;
                if ($mark !== null && isset($marks[$mark]) && (string) ($row['source_platform'] ?? '') !== $mark) {
                    continue;
                }
                // Keyed, so a set is one entry however the chunks fall.
                $out[$row['set_no'] . ':' . $row['network_id']] = [
                    'set_no' => (int) $row['set_no'], 'network_id' => (int) $row['network_id'], 'ad_ref' => (string) $row['ad_ref'],
                ];
            }
        }

        return array_values($out);
    }
}
