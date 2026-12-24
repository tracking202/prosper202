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
     * @param Closure(Connection, int): Health $health of an account that has stored its secret
     * @param Closure(Connection, string, WebhookSender|null): TestReport $test with the account's stored secret
     */
    public function __construct(
        public readonly string $testSends,
        private readonly Closure $health,
        private readonly Closure $test,
    ) {
    }

    public function health(Connection $conn, int $userId): Health
    {
        return ($this->health)($conn, $userId);
    }

    /** @param WebhookSender|null $sender a test's own */
    public function test(Connection $conn, #[\SensitiveParameter] string $secret, ?WebhookSender $sender = null): TestReport
    {
        return ($this->test)($conn, $secret, $sender);
    }
}
