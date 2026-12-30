<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\TrafficSourcePixels;
use Prosper202\Database\Connection;

/**
 * Puts the referral token on an outbound link: always in [[t202ref]], and in
 * [[subid]] for an account that switched it on. Nothing here fails a
 * redirect: whatever goes wrong is logged and the link keeps the bare id,
 * except a lock error inside the caller's transaction, which is the
 * transaction's owner's (CLAUDE.md #34).
 */
final class LinkTokens
{
    private const PLACEHOLDER = '[[t202ref]]';

    /** Whether the URL asks for a token whatever the account chose. */
    public static function isNamedIn(?string $url): bool
    {
        return $url !== null && stripos($url, self::PLACEHOLDER) !== false;
    }

    /**
     * For an endpoint that redirects before it writes the click: the record
     * is made from the values in hand, and store() keeps it once the click
     * is written.
     *
     * @param callable(): ClickCommitment $make
     * @return array{url: string, made: ClickCommitment|null}
     */
    public static function forNewClick(Connection $conn, string $url, int $accountId, int $clickId, callable $make): array
    {
        if (!self::asksForOne($url)) {
            return ['url' => $url, 'made' => null];
        }
        $made = null;
        $url = self::fill($conn, $url, $accountId, $clickId, static function () use ($make, &$made): string {
            $made = $make();

            return $made->commitment;
        });

        return ['url' => $url, 'made' => $made];
    }

    /** For an endpoint whose click is written: its record is read, or made from its row. */
    public static function forStoredClick(Connection $conn, string $url, int $accountId, int $clickId): string
    {
        return self::asksForOne($url)
            ? self::fill($conn, $url, $accountId, $clickId, static fn (): ?string => self::commitmentOf($conn, $accountId, $clickId))
            : $url;
    }

    /** Keep the record a sent token was made from. The token is on its way: a failure is logged. */
    public static function store(Connection $conn, int $accountId, int $clickId, ?ClickCommitment $made): void
    {
        if ($made === null) {
            return;
        }
        try {
            self::insert($conn, $accountId, $clickId, $made);
        } catch (\Throwable $e) {
            error_log('Prosper202 referral: click ' . $clickId . '\'s record was not kept, so its token earns no receipt: ' . $e->getMessage());
        }
    }

    private static function asksForOne(string $url): bool
    {
        return stripos($url, '[[subid]]') !== false || self::isNamedIn($url);
    }

    /** @param callable(): ?string $commitment */
    private static function fill(Connection $conn, string $url, int $accountId, int $clickId, callable $commitment): string
    {
        if ($clickId < 1 || $accountId < 1) {
            return $url;
        }
        $work = static function () use ($conn, $url, $accountId, $clickId, $commitment): string {
            $stmt = $conn->prepareWrite(
                'SELECT k.public_key, s.emit_token FROM 202_referral_keys k'
                . ' LEFT JOIN 202_referral_settings s ON s.user_id = ? WHERE k.key_no = 1'
            );
            $conn->bind($stmt, 'i', [$accountId]);
            $row = $conn->fetchOne($stmt);
            $emit = $row !== null && (int) $row['emit_token'] === 1;
            if ($row === null || (!$emit && !self::isNamedIn($url))) {
                return $url;
            }
            $made = $commitment();
            $token = $made === null ? null
                : ReferralToken::issue(ReferralHash::referrerId((string) $row['public_key']), $clickId, $made);

            return $token === null ? $url
                : TrafficSourcePixels::replaceTokens($url, ['t202ref' => $token] + ($emit ? ['subid' => $token] : []));
        };
        try {
            return $conn->inTransaction() ? $conn->withSavepoint($work) : $work();
        } catch (\Throwable $e) {
            if ($conn->inTransaction() && Connection::isRetryableLockError($e)) {
                throw $e;
            }
            // Files newer than the database, until the upgrade runs: no token yet, and not news on every click.
            if (!Connection::isMysqlError($e, 1146, 'doesn\'t exist')) {
                error_log('Prosper202 referral: click ' . $clickId . '\'s link carries its bare id: ' . $e->getMessage());
            }

            return $url;
        }
    }

    /** The click's commitment, made from its latest visit when it has none; null for no such click of the account. */
    private static function commitmentOf(Connection $conn, int $accountId, int $clickId): ?string
    {
        $kept = self::kept($conn, $accountId, $clickId);
        if ($kept !== null) {
            return $kept;
        }
        $stmt = $conn->prepareWrite(
            'SELECT c.click_time, c.aff_campaign_id, c.ppc_account_id, c.landing_page_id, c.click_cpc, c.click_payout,'
            . ' c.click_bot, c.click_filtered FROM ' . LatestVisit::of((string) $clickId) . ' AS c WHERE c.user_id = ?'
        );
        $conn->bind($stmt, 'i', [$accountId]);
        $click = $conn->fetchOne($stmt);
        if ($click === null) {
            return null;
        }
        $made = ClickCommitment::click(
            $clickId,
            $accountId,
            (int) $click['click_time'],
            (int) $click['aff_campaign_id'],
            (int) $click['ppc_account_id'],
            (int) $click['landing_page_id'],
            (string) $click['click_cpc'],
            (string) $click['click_payout'],
            (int) $click['click_bot'] === 1,
            (int) $click['click_filtered'] === 1
        );

        // Another request for the click may have made one meanwhile; the first is the click's.
        return self::insert($conn, $accountId, $clickId, $made) ? $made->commitment : self::kept($conn, $accountId, $clickId);
    }

    private static function kept(Connection $conn, int $accountId, int $clickId): ?string
    {
        $stmt = $conn->prepareWrite('SELECT commitment FROM 202_ledger_records WHERE click_id = ? AND conv_id = 0 AND user_id = ?');
        $conn->bind($stmt, 'ii', [$clickId, $accountId]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? null : (string) $row['commitment'];
    }

    private static function insert(Connection $conn, int $accountId, int $clickId, ClickCommitment $made): bool
    {
        $stmt = $conn->prepareWrite(
            'INSERT INTO 202_ledger_records (user_id, click_id, conv_id, nonce, record, commitment, recorded_at)'
            . ' VALUES (?, ?, 0, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE record_id = record_id'
        );
        $conn->bind($stmt, 'iisssi', [$accountId, $clickId, $made->nonce, $made->record, $made->commitment, time()]);

        return $conn->executeUpdate($stmt) === 1;
    }
}
