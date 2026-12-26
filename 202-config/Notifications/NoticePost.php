<?php

declare(strict_types=1);

namespace Prosper202\Notifications;

use Prosper202\Attribution\WebhookSender;

/**
 * What a notice's request came to before the service answered it, and the
 * reason without the address's path, which is the credential.
 *
 * @phpstan-import-type Posted from WebhookSender
 */
final class NoticePost
{
    /**
     * Why the service gave no answer that counts, or null when it did: not
     * sent, or gone somewhere else, which a later try would meet the same
     * way; or no answer, worth another try.
     *
     * @param Posted $sent
     */
    public static function unanswered(array $sent, #[\SensitiveParameter] string $url): ?PostbackResult
    {
        if ($sent['refused'] !== null) {
            $why = self::withoutPath('refused: ' . $sent['refused'], $url);

            return $sent['retryable'] ? PostbackResult::failed($why) : PostbackResult::refused($why);
        }
        if ($sent['strayed'] !== null) {
            return PostbackResult::refused(self::withoutPath('not delivered: the connection went to ' . $sent['strayed']
                . ' instead of the checked address ' . $sent['pinned'], $url));
        }

        return $sent['status'] !== 0 ? null : PostbackResult::failed(
            self::withoutPath('no answer: ' . ($sent['error'] ?? 'the connection failed'), $url)
        );
    }

    /**
     * The reason on one line, with the URL's path and query, should any text
     * repeat them, cut to "/…".
     */
    public static function withoutPath(string $reason, #[\SensitiveParameter] string $url): string
    {
        $reason = (string) preg_replace('/\s+/', ' ', $reason);
        if (preg_match('~^[^:/?#]+://[^/?#]*([/?#].+)$~sD', $url, $m) !== 1 || strlen($m[1]) < 8) {
            return $reason;
        }

        return str_replace($m[1], '/…', $reason);
    }
}
