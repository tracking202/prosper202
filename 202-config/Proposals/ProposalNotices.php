<?php

declare(strict_types=1);

namespace Prosper202\Proposals;

use Prosper202\Alerts\AlertNotifier;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Database\Connection;
use Prosper202\Notifications\SlackNoticeQueue;
use Prosper202\Notifications\SlackWebhook;
use Prosper202\Notifications\TelegramBot;
use Prosper202\Notifications\TelegramNoticeQueue;

/**
 * Tells a user that changes were proposed for them (202_proposal_notices):
 * off until they turn it on, by Slack, Telegram and email as their alert settings say.
 *
 * Staging counts the proposal on the user's row; the minute's cron sends one
 * notice for everything counted in WAIT seconds, and no more than one every
 * BETWEEN. The notice holds none of the proposal's own words, which an agent
 * wrote: only how many there are and a link to read them behind the sign-in.
 */
final class ProposalNotices
{
    /** Seconds a first proposal waits for more to join its notice. */
    public const WAIT = 120;
    /** Seconds between two notices to one user. */
    public const BETWEEN = 900;
    /** Seconds before an email the server did not take is tried again. */
    public const RETRY = 1800;

    public const PAGE = '202-account/proposed-changes.php';
    public const PLACE = 'Account › Proposed changes';

    private const BATCH = 200;

    public function __construct(
        private readonly Connection $conn,
        private readonly AlertNotifier $notifier,
        private readonly ?string $installUrl,
    ) {
    }

    /** @param array<string, mixed> $server normally $_SERVER */
    public static function forInstall(\mysqli $db, array $server, string $installRoot): self
    {
        $conn = new Connection($db);

        return new self($conn, new AlertNotifier($conn), AlertNotifier::installUrl($conn, $server, $installRoot));
    }

    public static function enabled(Connection $conn, int $userId): bool
    {
        $stmt = $conn->prepareRead('SELECT enabled FROM 202_proposal_notices WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);
        $row = $conn->fetchOne($stmt);

        return $row !== null && (string) $row['enabled'] === '1';
    }

    /** Turning it off or on starts the count again: nothing proposed before is told of later. */
    public static function save(Connection $conn, int $userId, bool $enabled): void
    {
        $stmt = $conn->prepareWrite(
            'INSERT INTO 202_proposal_notices (user_id, enabled) VALUES (?, ?)'
            . " ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), waiting = 0, waiting_since = 0,"
            . " first_change_id = '', first_expires_at = 0, retry_at = 0"
        );
        $conn->bind($stmt, 'ii', [$userId, $enabled ? 1 : 0]);
        $conn->executeUpdate($stmt);
    }

    /**
     * Counts a proposal towards its user's next notice. It never fails the
     * request that proposed it: a failure is logged, and the proposal is
     * listed whatever becomes of its notice.
     */
    public static function noteStaged(\mysqli $db, int $userId, string $changeId, int $expiresAt, int $now): void
    {
        try {
            $conn = new Connection($db);
            // Assigned left to right: waiting_since still holds the old value until it is written, last.
            $stmt = $conn->prepareWrite(
                'UPDATE 202_proposal_notices SET first_change_id = IF(waiting_since = 0, ?, first_change_id),'
                . ' first_expires_at = IF(waiting_since = 0, ?, first_expires_at), waiting = waiting + 1,'
                . ' waiting_since = IF(waiting_since = 0, ?, waiting_since) WHERE user_id = ? AND enabled = 1'
            );
            $conn->bind($stmt, 'siii', [$changeId, $expiresAt, $now, $userId]);
            $conn->executeUpdate($stmt);
        } catch (\Throwable $e) {
            error_log('Proposed change ' . $changeId . ': its notice was not queued: ' . $e->getMessage());
        }
    }

    /**
     * Takes a proposal decided before its notice went out off the count, so
     * nobody is told that it waits. One staged before the count began was
     * never in it. The notice of the others then links to the page alone when
     * it was the first. Like noteStaged(), it never fails the request.
     */
    public static function noteDecided(\mysqli $db, int $userId, string $changeId, int $stagedAt): void
    {
        try {
            $conn = new Connection($db);
            // Assigned left to right: `waiting` still holds the old value until it is written, last.
            $stmt = $conn->prepareWrite(
                "UPDATE 202_proposal_notices SET first_change_id = IF(waiting = 1 OR first_change_id = ?, '', first_change_id),"
                . ' first_expires_at = IF(waiting = 1, 0, first_expires_at), waiting_since = IF(waiting = 1, 0, waiting_since),'
                . ' retry_at = IF(waiting = 1, 0, retry_at),'
                . ' waiting = waiting - 1 WHERE user_id = ? AND waiting > 0 AND waiting_since BETWEEN 1 AND ?'
            );
            $conn->bind($stmt, 'sii', [$changeId, $userId, $stagedAt]);
            $conn->executeUpdate($stmt);
        } catch (\Throwable $e) {
            error_log('Proposed change ' . $changeId . ': it was decided, and its notice was not called off: ' . $e->getMessage());
        }
    }

    /** Sends every notice that is due, and answers how many. One user's failure is logged and leaves the others'. */
    public function sendDue(int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT n.user_id, n.waiting, n.waiting_since, n.first_change_id, n.first_expires_at'
            . ' FROM 202_proposal_notices n INNER JOIN 202_users u ON u.user_id = n.user_id'
            . ' AND u.user_active = 1 AND u.user_deleted = 0'
            . ' WHERE n.waiting_since BETWEEN 1 AND ? AND n.sent_at <= ? AND n.retry_at <= ? AND n.enabled = 1'
            . ' ORDER BY n.waiting_since, n.user_id LIMIT ' . self::BATCH
        );
        $this->conn->bind($stmt, 'iii', [$now - self::WAIT, $now - self::BETWEEN, $now]);
        $sent = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            try {
                $sent += $this->send($row, $now) ? 1 : 0;
            } catch (\Throwable $e) {
                error_log('User ' . (int) $row['user_id'] . ': the notice of proposed changes was not sent: ' . $e->getMessage());
                $this->later($row, $now);
            }
        }

        return $sent;
    }

    /** @param array<string, mixed> $row */
    private function send(array $row, int $now): bool
    {
        $userId = (int) $row['user_id'];
        $settings = (new MysqlAlertStore($this->conn))->settings($userId);
        $contact = $this->notifier->contact($userId);
        $slack = $settings->notifySlack && $contact['slack'] !== '';
        $telegram = $settings->notifyTelegram && $contact['telegram'];
        $email = $settings->notifyEmail && $contact['email'] !== '';
        $any = $slack || $telegram || $email;
        // Read before the claim: a key that cannot be had leaves the notice waiting.
        [$link, $page] = $any ? $this->links($row, $userId, $now) : [null, null];
        $count = (int) $row['waiting'];

        $claimed = $this->conn->transaction(function () use (
            $row,
            $userId,
            $slack,
            $telegram,
            $contact,
            $count,
            $link,
            $page,
            $now
        ): bool {
            if (!$this->claim($row, $now)) {
                return false;
            }
            if ($slack) {
                (new SlackNoticeQueue($this->conn, static fn (): int => $now))
                    ->queue($userId, 'changes_proposed', self::slackBody($count, $link, $page, $contact['domain']));
            }
            if ($telegram) {
                (new TelegramNoticeQueue($this->conn, static fn (): int => $now))
                    ->queue($userId, 'changes_proposed', self::telegramText($count, $link, $page, $contact['domain']));
            }

            return true;
        });
        // Another run has it, one more proposal joined it, or no channel is on.
        if (!$claimed || !$any) {
            return false;
        }
        if ($email) {
            $why = $this->notifier->mail(
                $contact['email'],
                '[Prosper202] ' . self::headline($count),
                self::emailBody($count, $link, $page),
                $contact['domain']
            );
            if ($why !== null) {
                error_log('User ' . $userId . ': the email about proposed changes was not sent: ' . $why);
                if (!$slack && !$telegram) {
                    $this->restore($row, $now);

                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The proposals taken off the row, when it still counts what was read.
     *
     * @param array<string, mixed> $row
     */
    private function claim(array $row, int $now): bool
    {
        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_proposal_notices SET waiting = 0, waiting_since = 0, first_change_id = '', first_expires_at = 0,"
            . ' sent_at = ? WHERE user_id = ? AND enabled = 1 AND waiting = ? AND waiting_since = ? AND first_change_id = ?'
        );
        $this->conn->bind($stmt, 'iiiis', [
            $now, (int) $row['user_id'], (int) $row['waiting'], (int) $row['waiting_since'], (string) $row['first_change_id'],
        ]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /**
     * An email nobody took is tried again after RETRY, for as long as its
     * first proposal can still be approved. waiting_since is put back as it
     * was: noteDecided() tells by it whether a proposal is counted.
     *
     * @param array<string, mixed> $row
     */
    private function restore(array $row, int $now): void
    {
        if ((int) $row['first_expires_at'] <= $now + self::RETRY) {
            return;
        }
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_proposal_notices SET waiting = waiting + ?, waiting_since = ?, first_change_id = ?,'
            . ' first_expires_at = ?, retry_at = ? WHERE user_id = ? AND enabled = 1'
        );
        $this->conn->bind($stmt, 'iisiii', [
            (int) $row['waiting'], (int) $row['waiting_since'], (string) $row['first_change_id'], (int) $row['first_expires_at'],
            $now + self::RETRY, (int) $row['user_id'],
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * A notice that failed before it was claimed is left for RETRY, so
     * a row that always fails never fills the batch.
     *
     * @param array<string, mixed> $row
     */
    private function later(array $row, int $now): void
    {
        try {
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_proposal_notices SET retry_at = ? WHERE user_id = ? AND waiting_since = ?'
            );
            $this->conn->bind($stmt, 'iii', [$now + self::RETRY, (int) $row['user_id'], (int) $row['waiting_since']]);
            $this->conn->executeUpdate($stmt);
        } catch (\Throwable $e) {
            error_log('User ' . (int) $row['user_id'] . ': the notice of proposed changes could not be put off: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: ?string, 1: ?string} the first proposal's link while it can be approved, and the page's address
     */
    private function links(array $row, int $userId, int $now): array
    {
        if ($this->installUrl === null) {
            return [null, null];
        }
        $page = $this->installUrl . self::PAGE;
        $expires = (int) $row['first_expires_at'];
        if ($expires <= $now || (string) $row['first_change_id'] === '') {
            return [null, $page];
        }
        $token = ProposalLink::issue((string) $row['first_change_id'], $userId, $expires, ProposalLink::key($this->conn));

        return [$page . '?' . ProposalLink::PARAM . '=' . $token, $page];
    }

    private static function headline(int $count): string
    {
        return $count === 1 ? 'A change was proposed for your approval' : $count . ' changes were proposed for your approval';
    }

    private static function linkLabel(int $count): string
    {
        return $count === 1 ? 'Look at it' : 'Look at the first one';
    }

    private const NOTHING_YET = 'It was sent with one of your API keys. Nothing changes until you approve it.';
    private const NOTHING_YET_MANY = 'They were sent with your API keys. Nothing changes until you approve them.';

    public static function emailBody(int $count, ?string $link, ?string $page): string
    {
        return self::headline($count) . '. ' . ($count === 1 ? self::NOTHING_YET : self::NOTHING_YET_MANY) . "\n\n"
            . ($link === null ? '' : self::linkLabel($count) . ': ' . $link . "\n")
            . ($page === null ? 'Open ' . self::PLACE . ' in Prosper202 to look at ' . ($count === 1 ? 'it' : 'them') . '.' : 'All proposed changes: ' . $page)
            . "\n\nThe link only opens the page: you sign in to approve or discard."
            . "\nTo turn these notices off: " . self::PLACE . ".\n";
    }

    public static function telegramText(int $count, ?string $link, ?string $page, string $domain): string
    {
        $links = $page === null
            ? 'Open ' . self::PLACE . ' in Prosper202 to look at ' . ($count === 1 ? 'it' : 'them') . '.'
            : ($link === null ? '' : TelegramBot::link($link, self::linkLabel($count)) . ' · ')
                . TelegramBot::link($page, 'All proposed changes');

        return TelegramBot::text(
            '<b>' . self::headline($count) . '.</b> ' . ($count === 1 ? self::NOTHING_YET : self::NOTHING_YET_MANY)
            . "\n" . $links . "\nTo turn these notices off: " . self::PLACE . '.',
            $domain
        );
    }

    public static function slackBody(int $count, ?string $link, ?string $page, string $domain): string
    {
        $escape = SlackWebhook::escape(...);
        $links = $page === null
            ? 'Open ' . self::PLACE . ' in Prosper202 to look at ' . ($count === 1 ? 'it' : 'them') . '.'
            : ($link === null ? '' : '<' . $escape($link) . '|' . self::linkLabel($count) . '> · ') . '<' . $escape($page) . '|All proposed changes>';
        $json = json_encode([
            'text' => '*' . self::headline($count) . '.* ' . ($count === 1 ? self::NOTHING_YET : self::NOTHING_YET_MANY) . "\n" . $links
                . "\nTo turn these notices off: " . self::PLACE . '.',
            'username' => $domain !== '' ? $domain : 'Prosper202',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return 'payload=' . rawurlencode($json);
    }
}
