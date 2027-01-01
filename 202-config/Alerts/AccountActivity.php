<?php

declare(strict_types=1);

namespace Prosper202\Alerts;

use Api\V3\Controllers\UsersController;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Report\AccountZone;
use Prosper202\Spend\LedgerCost;

/**
 * An account's campaigns over the last AlertSettings::LOOKBACK_DAYS, in
 * three reads bounded by time: its campaigns, its conversions by arrival
 * (202_conversion_logs' user_conv_time) and its report rows by click time
 * (202_dataengine's user_id, click_time). Only the account's own campaigns
 * are read (a row naming another account's campaign id is not counted), and
 * "today" is the account's day in its own zone. Today's cost is the reports'
 * (LedgerCost): where the spend ledger has today's clicks' ads, what the
 * platform billed rather than the CPC typed on the link.
 */
final class AccountActivity
{
    /**
     * Sources that record a batch at once, not conversions as they happen:
     * left out of the rhythm (CampaignActivity), still conversions today.
     */
    public const BATCH_SOURCES = [ConversionSource::SUBID_UPLOAD, ConversionSource::REVENUE_UPLOAD];

    /** Milliseconds a week's read may take. */
    public const READ_MS = 20000;

    /**
     * @param array<int, CampaignActivity> $campaigns by campaign id
     */
    public function __construct(
        public readonly int $userId,
        public readonly int $now,
        public readonly string $timezone,
        public readonly int $dayStart,
        public readonly string $currency,
        public readonly array $campaigns,
    ) {
    }

    public static function windowStart(int $now): int
    {
        return $now - AlertSettings::LOOKBACK_DAYS * 86400;
    }

    /** The start of the day $now falls on in $timezone. */
    public static function dayStart(int $now, string $timezone): int
    {
        return (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone($timezone))
            ->setTime(0, 0)
            ->getTimestamp();
    }

    /**
     * @param int $ledgerMs milliseconds each read of the spend ledger's part may take
     * @param int $weekMs   milliseconds the week's conversions, and its clicks, may take
     */
    public static function read(Connection $conn, int $userId, int $now, int $ledgerMs = self::READ_MS, int $weekMs = self::READ_MS): self
    {
        $timezone = AccountZone::read($conn, $userId);
        $dayStart = self::dayStart($now, $timezone);
        $from = self::windowStart($now);

        $stmt = $conn->prepareRead('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);
        $pref = $conn->fetchOne($stmt);
        $currency = UsersController::normalizeCurrency($pref['user_account_currency'] ?? null);

        $stmt = $conn->prepareRead(
            'SELECT aff_campaign_id, aff_campaign_name FROM 202_aff_campaigns'
            . ' WHERE user_id = ? AND aff_campaign_deleted = 0'
        );
        $conn->bind($stmt, 'i', [$userId]);
        $names = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $names[(int) $row['aff_campaign_id']] = (string) $row['aff_campaign_name'];
        }
        if ($names === []) {
            return new self($userId, $now, $timezone, $dayStart, $currency, []);
        }

        // A reversal is not a conversion arriving, nor is a pre-ledger
        // value's baseline row; every other row is, payable or not.
        $batch = array_map(static fn (ConversionSource $s): string => $s->value, self::BATCH_SOURCES);
        $live = 'source NOT IN (' . implode(', ', array_fill(0, count($batch), '?')) . ')';
        $stmt = $conn->prepareRead(
            'SELECT campaign_id,'
            . " SUM($live) AS conversions,"
            . " COUNT(DISTINCT CASE WHEN $live THEN conv_time DIV 3600 END) AS hours,"
            . " MIN(CASE WHEN $live THEN conv_time END) AS first_at,"
            . " MAX(CASE WHEN $live THEN conv_time END) AS last_at,"
            . ' SUM(conv_time >= ?) AS today'
            . ' FROM 202_conversion_logs'
            . ' WHERE user_id = ? AND conv_time >= ? AND conv_time <= ? AND deleted = 0 AND reverses_conv_id IS NULL'
            . ' AND source <> ?'
            . ' GROUP BY campaign_id'
        );
        $conn->bind($stmt, str_repeat('s', 4 * count($batch)) . 'iiiis', [
            ...$batch, ...$batch, ...$batch, ...$batch,
            $dayStart, $userId, $from, $now, ConversionSource::LEGACY_BASELINE->value,
        ]);
        $conversions = [];
        foreach (self::withTimeLimit($conn, $weekMs, static fn (): array => $conn->fetchAll($stmt)) as $row) {
            $conversions[(int) $row['campaign_id']] = $row;
        }

        $stmt = $conn->prepareRead(
            'SELECT aff_campaign_id,'
            . ' SUM(CASE WHEN click_filtered = 0 THEN clicks ELSE 0 END) AS real_clicks,'
            . ' MAX(CASE WHEN click_filtered = 0 AND clicks > 0 THEN click_time END) AS last_real_click,'
            . ' SUM(CASE WHEN click_time >= ? THEN clicks ELSE 0 END) AS clicks_today,'
            . ' SUM(CASE WHEN click_time >= ? THEN cost ELSE 0 END) AS cost_today'
            . ' FROM 202_dataengine'
            . ' WHERE user_id = ? AND click_time >= ? AND click_time <= ?'
            . ' GROUP BY aff_campaign_id'
        );
        $conn->bind($stmt, 'iiiii', [$dayStart, $dayStart, $userId, $from, $now]);
        $clicks = [];
        foreach (self::withTimeLimit($conn, $weekMs, static fn (): array => $conn->fetchAll($stmt)) as $row) {
            $clicks[(int) $row['aff_campaign_id']] = $row;
        }
        $billed = self::withTimeLimit(
            $conn,
            $ledgerMs,
            static fn (): array => self::ledgerCostToday($conn, $userId, $dayStart, $now, $currency)
        );

        $campaigns = [];
        foreach ($names as $id => $name) {
            $c = $conversions[$id] ?? null;
            $k = $clicks[$id] ?? null;
            if ($c === null && $k === null) {
                continue;
            }
            $campaigns[$id] = new CampaignActivity(
                $id,
                $name,
                (int) ($c['conversions'] ?? 0),
                (int) ($c['hours'] ?? 0),
                isset($c['first_at']) ? (int) $c['first_at'] : null,
                isset($c['last_at']) ? (int) $c['last_at'] : null,
                (int) ($c['today'] ?? 0),
                (int) ($k['real_clicks'] ?? 0),
                isset($k['last_real_click']) ? (int) $k['last_real_click'] : null,
                (int) ($k['clicks_today'] ?? 0),
                (float) ($billed[$id] ?? $k['cost_today'] ?? 0),
            );
        }

        return new self($userId, $now, $timezone, $dayStart, $currency, $campaigns);
    }

    /**
     * Today's cost by campaign as the reports read it, or none when the
     * spend ledger costs no click today: the CPCs summed above stand.
     *
     * @return array<int, float>
     */
    private static function ledgerCostToday(Connection $conn, int $userId, int $dayStart, int $now, string $currency): array
    {
        $ledger = LedgerCost::forReport($conn, $userId, $dayStart, $now, $currency, 'de');
        if ($ledger === null || $ledger->join === '') {
            return [];
        }
        $stmt = $conn->prepareRead(
            'SELECT de.aff_campaign_id, SUM(' . $ledger->costSql() . ') AS cost FROM 202_dataengine de ' . $ledger->join
            . ' WHERE de.user_id = ? AND de.click_time >= ? AND de.click_time <= ? GROUP BY de.aff_campaign_id'
        );
        $conn->bind($stmt, $ledger->types . 'iii', [...$ledger->binds, $userId, $dayStart, $now]);
        $cost = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $cost[(int) $row['aff_campaign_id']] = (float) $row['cost'];
        }

        return $cost;
    }

    /**
     * $read with each of its statements held to $ms milliseconds; the
     * connection's own limit is put back. MySQL counts it in milliseconds,
     * MariaDB in seconds under another name, and MariaDB ignores MySQL's hint.
     *
     * @template T
     * @param callable(): T $read
     * @return T
     */
    public static function withTimeLimit(Connection $conn, int $ms, callable $read): mixed
    {
        try {
            $own = $conn->fetchOne($conn->prepareRead('SELECT @@SESSION.max_execution_time AS own'));
            $set = static fn (float $limit): string => 'max_execution_time = ' . (int) $limit;
            $limit = (float) $ms;
        } catch (QueryException $e) {
            if (!Connection::isMysqlError($e, 1193, 'Unknown system variable')) {
                throw $e;
            }
            $own = $conn->fetchOne($conn->prepareRead('SELECT @@SESSION.max_statement_time AS own'));
            $set = static fn (float $limit): string => sprintf('max_statement_time = %.6F', $limit);
            $limit = $ms / 1000;
        }
        if ($own === null) {
            throw new \UnexpectedValueException('The connection\'s time limit answered no row');
        }
        self::setSession($conn, $set($limit));
        try {
            return $read();
        } finally {
            self::setSession($conn, $set((float) $own['own']));
        }
    }

    private static function setSession(Connection $conn, string $setting): void
    {
        $stmt = $conn->prepareRead('SET SESSION ' . $setting);
        $conn->execute($stmt);
        $stmt->close();
    }

    /** Real clicks on a campaign after $after, up to now. */
    public function realClicksAfter(Connection $conn, int $campaignId, int $after): int
    {
        $stmt = $conn->prepareRead(
            'SELECT COALESCE(SUM(clicks), 0) AS n FROM 202_dataengine'
            . ' WHERE user_id = ? AND click_time > ? AND click_time <= ? AND aff_campaign_id = ? AND click_filtered = 0'
        );
        $conn->bind($stmt, 'iiii', [$this->userId, $after, $this->now, $campaignId]);
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            throw new \UnexpectedValueException('The count of real clicks answered no row');
        }

        return (int) $row['n'];
    }
}
