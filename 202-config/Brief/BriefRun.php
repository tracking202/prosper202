<?php

declare(strict_types=1);

namespace Prosper202\Brief;

use Api\V3\Auth;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Database\Connection;
use Prosper202\Notifications\SlackNoticeQueue;
use Prosper202\Notifications\TelegramNoticeQueue;
use Prosper202\Proposals\ProposalLink;
use Prosper202\Report\AccountZone;

/**
 * Sends each account's weekly brief when it is due, by the channels its
 * alert settings name (Slack, Telegram, email). A brief that cannot be read
 * or that no channel took is tried again RETRY later, MAX_TRIES times in all,
 * and then waits for the next Monday with the reason on the page. Nothing is
 * sent for a week and a week before it with nothing recorded.
 *
 * @phpstan-import-type Due from BriefSchedule
 */
final class BriefRun
{
    public const MAX_TRIES = 3;
    /** Under the hour between two runs, so the next one takes it. */
    public const RETRY = 3000;

    public const NO_CHANNEL = 'It was not sent: Slack, Telegram and email are all off, or not set up.';
    public const NO_ROLE = 'It was not sent: your role may not see campaign figures.';
    public const NOTHING = 'It was not sent: nothing was recorded that week or the week before.';
    private const UNREAD = 'It could not be put together. The server\'s error log says why.';
    private const EMAIL_REFUSED = 'This server\'s mail program did not accept the email.';

    private const BATCH = 50;

    private readonly BriefSchedule $schedule;

    /** @param (\Closure(int, int): array<string, mixed>)|null $read a user's brief at a moment; WeeklyBrief's own when null */
    public function __construct(
        private readonly \mysqli $db,
        private readonly Connection $conn,
        private readonly AlertNotifier $notifier,
        private readonly ?string $installUrl,
        private readonly ?\Closure $read = null,
    ) {
        $this->schedule = new BriefSchedule($conn);
    }

    /** @param array<string, mixed> $server normally $_SERVER */
    public static function forInstall(\mysqli $db, array $server, string $installRoot): self
    {
        $conn = new Connection($db);

        return new self($db, $conn, new AlertNotifier($conn), AlertNotifier::installUrl($conn, $server, $installRoot));
    }

    /**
     * The briefs due by $now, until $deadline. Every one taken leaves the
     * selection, sent or not (CLAUDE.md #37).
     *
     * @return array{sent: int, failed: int}
     */
    public function run(int $now, int $deadline): array
    {
        $tally = ['sent' => 0, 'failed' => 0];
        $seen = [];
        do {
            $due = array_filter(
                $this->schedule->due($now, self::BATCH + count($seen)),
                static fn (array $row): bool => !isset($seen[$row['user_id']])
            );
            foreach ($due as $row) {
                if (time() >= $deadline) {
                    return $tally;
                }
                // One whose row could not be written is still due: it is not taken twice in a run.
                $seen[$row['user_id']] = true;
                try {
                    $tally['sent'] += $this->send($row, $now) ? 1 : 0;
                } catch (\Throwable $e) {
                    $tally['failed']++;
                    error_log('Weekly brief of account ' . $row['user_id'] . ' was not sent: '
                        . $e::class . ': ' . $e->getMessage());
                    $this->failed($row, $row['next_at'], $now, self::UNREAD);
                }
            }
        } while ($due !== []);

        return $tally;
    }

    /** @param Due $due */
    private function send(array $due, int $now): bool
    {
        $userId = $due['user_id'];
        $next = BriefSchedule::nextAfter($now, new \DateTimeZone(AccountZone::read($this->conn, $userId)));
        $auth = Auth::forSignedInUser($userId, $this->db);
        if (!WeeklyBrief::mayRead($auth, $this->db)) {
            return $this->unsent($due, $next, $now, self::NO_ROLE);
        }
        $settings = (new MysqlAlertStore($this->conn))->settings($userId);
        $contact = $this->notifier->contact($userId);
        $slack = $settings->notifySlack && $contact['slack'] !== '';
        $telegram = $settings->notifyTelegram && $contact['telegram'];
        $email = $settings->notifyEmail && $contact['email'] !== '';
        if (!$slack && !$telegram && !$email) {
            return $this->unsent($due, $next, $now, self::NO_CHANNEL);
        }
        $brief = $this->read === null
            ? (new WeeklyBrief($this->db, $userId, $auth))->read($now)
            : ($this->read)($userId, $now);
        if ($brief['quiet']) {
            return $this->unsent($due, $next, $now, self::NOTHING);
        }
        $text = new BriefText($brief, $this->installUrl, $this->approveLinks($brief, $userId));

        $slackBody = $slack ? $text->slackBody($contact['domain']) : null;
        $telegramText = $telegram ? $text->telegramText($contact['domain']) : null;

        $taken = $this->conn->transaction(function () use ($due, $next, $now, $userId, $slackBody, $telegramText): bool {
            if (!$this->schedule->take($due, $next, $now)) {
                return false;
            }
            if ($slackBody !== null) {
                (new SlackNoticeQueue($this->conn, static fn (): int => $now))
                    ->queue($userId, 'weekly_brief', $slackBody);
            }
            if ($telegramText !== null) {
                (new TelegramNoticeQueue($this->conn, static fn (): int => $now))
                    ->queue($userId, 'weekly_brief', $telegramText);
            }

            return true;
        });
        if (!$taken) {
            return false;
        }
        if ($email) {
            $why = $this->notifier->mail(
                $contact['email'],
                '[Prosper202] ' . $text->title(),
                $text->email(),
                $contact['domain']
            );
            if ($why !== null) {
                error_log('Weekly brief of account ' . $userId . ': the email was not sent: ' . $why);
                if (!$slack && !$telegram) {
                    $this->failed($due, $next, $now, self::EMAIL_REFUSED);

                    return false;
                }
            }
        }

        return true;
    }

    /** @param Due $due */
    private function unsent(array $due, int $next, int $now, string $why): bool
    {
        $this->schedule->take($due, $next, $now, $why);

        return false;
    }

    /**
     * Has a brief that did not go out tried again, or leaves it for the next
     * Monday after MAX_TRIES.
     *
     * @param Due $due
     * @param int $standsAt where its row stands (BriefSchedule::putBack())
     */
    private function failed(array $due, int $standsAt, int $now, string $why): void
    {
        try {
            $tries = $due['tries'] + 1;
            if ($tries < self::MAX_TRIES) {
                $why .= ' It is tried again within the hour.';
                $this->schedule->putBack($due, $standsAt, $now + self::RETRY, $tries, $why);

                return;
            }
            $zone = new \DateTimeZone(AccountZone::read($this->conn, $due['user_id']));
            $this->schedule->putBack($due, $standsAt, BriefSchedule::nextAfter($now, $zone), 0, $why);
        } catch (\Throwable $e) {
            error_log('Weekly brief of account ' . $due['user_id'] . ': its next try could not be set: '
                . $e->getMessage());
        }
    }

    /**
     * The address that opens one proposed change for this user, while it can be approved.
     *
     * @param array<string, mixed> $brief
     * @return ?\Closure(array<string, mixed>): ?string
     */
    private function approveLinks(array $brief, int $userId): ?\Closure
    {
        $proposed = array_filter($brief['changes'], static fn (array $change): bool => $change['change_id'] !== null);
        if ($this->installUrl === null || $proposed === []) {
            return null;
        }
        $key = ProposalLink::key($this->conn);

        return fn (array $change): string => $this->installUrl . $change['page'] . '?' . ProposalLink::PARAM . '='
            . ProposalLink::issue($change['change_id'], $userId, $change['expires_at'], $key);
    }
}
