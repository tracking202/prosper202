<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Prosper202\Attribution\WebhookSender;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Webhooks\StandardWebhook;

/**
 * The requests made to an extension's service while somebody waits: its
 * health path, and its migrate and uninstall hooks. All go through the
 * outbound webhooks' guard and pinned request, and a hook is signed as an
 * event is, so one verifier serves both.
 */
final class ExtensionCaller
{
    private const int TIMEOUT = 10;

    private readonly WebhookSender $sender;

    public function __construct(?WebhookSender $sender = null)
    {
        $this->sender = $sender ?? new WebhookSender();
    }

    /**
     * Send `<$hook>.v1` to $url. Null when the service answered 2xx, else why
     * it did not.
     *
     * @param array<string, mixed> $data
     */
    public function hook(string $url, #[\SensitiveParameter] string $secret, string $hook, array $data, int $now): ?string
    {
        $id = StandardWebhook::newMessageId();
        $body = json_encode(MysqlWebhookRepository::envelope($hook, $data, $now, $id), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $answer = $this->sender->post($url, $body, [
            'Content-Type: application/json',
            'User-Agent: Prosper202-Extension/1',
            ...StandardWebhook::headers([$secret], $id, $now, $body),
            'Expect:',
        ], MysqlWebhookRepository::PORTS, self::TIMEOUT);

        return self::failure($answer);
    }

    /** Null when the health path answered 2xx, else why it did not. */
    public function health(string $url): ?string
    {
        return self::failure($this->sender->read($url, null, [
            'Accept: application/json',
            'User-Agent: Prosper202-Extension/1',
        ], MysqlWebhookRepository::PORTS));
    }

    /** @param array<string, mixed> $answer a WebhookSender answer */
    private static function failure(array $answer): ?string
    {
        if ($answer['refused'] !== null) {
            return 'the request was not sent: ' . $answer['refused'];
        }
        if ($answer['strayed'] !== null) {
            return 'the connection went to ' . $answer['strayed'] . ' instead of the address that was checked';
        }
        $status = (int) $answer['status'];
        if ($status === 0) {
            return 'the service did not answer: ' . ($answer['error'] ?? 'no reason given');
        }

        return $status >= 200 && $status < 300 ? null : 'the service answered HTTP ' . $status;
    }
}
