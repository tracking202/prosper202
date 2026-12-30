<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Attribution\WebhookSender;

/** JSON from a URL someone else chose, through the guarded sender: https on 443, pinned, no redirects. */
final class RemoteJson
{
    public const PORTS = [443];
    private const MAX_BYTES = 262144;

    public function __construct(private readonly WebhookSender $sender = new WebhookSender())
    {
    }

    /**
     * GET, or POST of $body.
     *
     * @return array{status: int, body: mixed} the decoded answer, null when it is not JSON
     * @throws KeysUnavailable when nothing was sent or nothing came back
     */
    public function ask(string $url, ?string $body = null): array
    {
        $headers = $body === null ? ['Accept: application/json'] : ['Accept: application/json', 'Content-Type: application/json'];
        $answer = $this->sender->read($url, $body, $headers, self::PORTS);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $why = $answer['refused'] ?? $answer['error']
            ?? ($answer['strayed'] !== null ? 'the connection went to another address' : null)
            ?? (strlen($answer['body']) > self::MAX_BYTES ? 'the answer is over ' . self::MAX_BYTES . ' bytes' : null);
        if ($why !== null) {
            throw new KeysUnavailable($host . ' could not be asked: ' . $why);
        }

        return ['status' => $answer['status'], 'body' => json_decode($answer['body'], true, 16)];
    }

    /**
     * The key document a domain publishes, with its text.
     *
     * @return array{document: KeyDocument, text: string}
     * @throws KeysUnavailable
     */
    public function keysOf(string $domain): array
    {
        $answer = $this->ask(MerchantDomain::keysUrl($domain));
        if ($answer['status'] !== 200) {
            throw new KeysUnavailable($domain . ' answered HTTP ' . $answer['status'] . ' for its key document');
        }
        try {
            $document = KeyDocument::parse($answer['body']);
        } catch (InvalidDocument $e) {
            throw new KeysUnavailable($domain . '\'s key document is not valid: ' . $e->getMessage(), 0, $e);
        }

        return ['document' => $document, 'text' => json_encode($answer['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
    }
}
