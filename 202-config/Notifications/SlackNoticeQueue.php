<?php

declare(strict_types=1);

namespace Prosper202\Notifications;

use Prosper202\Database\Connection;
use Prosper202\Delivery\Outbox;

/** Slack's notices, to the account's own webhook (SlackWebhook::ofAccount()). */
final class SlackNoticeQueue extends NoticeQueue
{
    public const CHANNEL = Outbox::SLACK;
    public const SERVICE = 'Slack';
    public const NO_RECEIVER = 'the account has no Slack webhook now';

    private readonly OldSlackNotices $old;
    private readonly SlackWebhook $webhook;

    /** @param (callable(): (int|float))|null $clock */
    public function __construct(Connection $conn, ?callable $clock = null, ?SlackWebhook $webhook = null)
    {
        parent::__construct($conn, $clock);
        $this->old = new OldSlackNotices($conn);
        $this->webhook = $webhook ?? new SlackWebhook();
    }

    /** As NoticeQueue's, or 0 when it waits in the old queue for the upgrade. */
    public function queue(int $accountId, string $notice, string $body): int
    {
        try {
            return parent::queue($accountId, $notice, $body);
        } catch (\Throwable $e) {
            if (!Outbox::isMissing($e)) {
                throw $e;
            }
            $this->old->add($accountId, $notice, $body, $this->now());

            return 0;
        }
    }

    protected function beforeRun(int $now, float $until): void
    {
        do {
            $took = $this->old->takeDue($now);
        } while ($took === OldSlackNotices::ROWS && $this->time() < $until);
    }

    protected function receiver(int $accountId): ?string
    {
        return SlackWebhook::ofAccount($this->conn, $accountId);
    }

    protected function server(string $receiver): string
    {
        return PostbackSender::origin($receiver);
    }

    protected function send(string $receiver, string $body, int $timeout): PostbackResult
    {
        return $this->webhook->deliver($receiver, $body, $timeout);
    }
}
