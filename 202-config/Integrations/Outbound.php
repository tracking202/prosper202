<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

use Closure;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;

/** What this install sends to a provider: how it is doing, and how to try it. */
final class Outbound
{
    /**
     * @param string $testSends what its test sends, to read after "Test sends " ("one message to your channel")
     * @param Closure(Connection, string, WebhookSender|null): TestReport $test with the account's stored secret
     * @param (Closure(Connection, int): Health)|string $health how it is doing for an account that has stored its secret, or
     *        the delivery log's channel (Delivery\DeliveryLog) that says so
     */
    public function __construct(
        public readonly string $testSends,
        private readonly Closure $test,
        private readonly Closure|string $health,
    ) {
    }

    /** The delivery log's channel of what is sent to it, or null when it is not in that log. */
    public function channel(): ?string
    {
        return is_string($this->health) ? $this->health : null;
    }

    public function health(Connection $conn, int $userId): Health
    {
        return $this->health instanceof Closure ? ($this->health)($conn, $userId)
            : throw new \LogicException('its health is read from the delivery log');
    }

    /** @param WebhookSender|null $sender a test's own */
    public function test(Connection $conn, #[\SensitiveParameter] string $secret, ?WebhookSender $sender = null): TestReport
    {
        return ($this->test)($conn, $secret, $sender);
    }
}
