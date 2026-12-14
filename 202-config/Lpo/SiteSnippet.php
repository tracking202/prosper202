<?php

declare(strict_types=1);

namespace Prosper202\Lpo;

use Prosper202\Ltv\MysqlWebhookRepository;

/**
 * The loader tag a paired account puts on its landing pages:
 * `<script async src="<worker>/b.js" data-site="<site key>"></script>`, as the
 * optimizer's own Sites page writes it. The install is never told the
 * worker's address, only the pairing webhook's (`<worker>/v1/hooks/p202?site=<key>`),
 * so the worker is read from that webhook, as the optimizer builds both from one base.
 */
final class SiteSnippet
{
    public const HOOK_PATH = '/v1/hooks/p202?site=';

    private function __construct()
    {
    }

    /**
     * The tag, or null when the pairing names no webhook of this account or
     * its address is not `https://<worker>/v1/hooks/p202?site=<this key>`.
     *
     * @throws \RuntimeException when the webhook cannot be read
     */
    public static function forPairing(
        MysqlWebhookRepository $webhooks,
        int $userId,
        string $bridgeConfig,
        string $siteKey
    ): ?string {
        $state = json_decode($bridgeConfig, true);
        $id = is_array($state) ? ($state['webhook_id'] ?? null) : null;
        if (!is_int($id) || $id <= 0) {
            return null;
        }
        $webhook = $webhooks->get($userId, $id);

        return $webhook === null ? null : self::fromHookUrl((string) ($webhook['webhook_url'] ?? ''), $siteKey);
    }

    /** The tag for a pairing webhook's address, or null when it is not one for this key. */
    public static function fromHookUrl(string $hookUrl, string $siteKey): ?string
    {
        $siteKey = trim($siteKey);
        $suffix = self::HOOK_PATH . $siteKey;
        if ($siteKey === '' || !str_ends_with($hookUrl, $suffix)) {
            return null;
        }
        $base = substr($hookUrl, 0, -strlen($suffix));
        $parts = parse_url($base);
        if (
            !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])
            || array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path']) !== []
            || filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || str_contains($base, '"') || str_contains($base, '#')
        ) {
            return null;
        }
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<script async src="' . $h($base . '/b.js') . '" data-site="' . $h($siteKey) . '"></script>';
    }
}
