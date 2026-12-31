<?php

declare(strict_types=1);

namespace Prosper202\Cron;

use Prosper202\Security\MalformedSecretKey;

/**
 * Asks the AutoCron service to switch AutoCron on (register) or off
 * (deregister) for this install's address.
 *
 * The service guards a switch-off with a deregister token it issues at
 * register, only to an install that proves it is the server at the address:
 * every call carries a fresh one-time nonce (X-AutoCron-Nonce), and the
 * service asks 202-cronjobs/autocron-proof.php for HMAC-SHA256(nonce,
 * challenge) before it issues a token, or switches a token site off without
 * its token. The token is sent in X-AutoCron-Token, never in the URL, and is
 * never logged or shown. A service that issues no token (before it did) gets
 * the same requests and answers as before, and nothing is stored.
 *
 * A stored token that is damaged or cannot be read stops a deregister before
 * anything is sent (AutoCronKeyUnreadable). On register it is not sent: the
 * service then asks for the proof, and a token it issues replaces it.
 */
final class AutoCronClient
{
    public const KEY_MALFORMED = 'The AutoCron switch-off key stored on this install is damaged, so AutoCron was not'
        . ' switched off and the setting is unchanged. Switch AutoCron On again to get a new key, then switch it Off.';

    public const KEY_UNREADABLE = 'The AutoCron switch-off key could not be read from the database just now, so'
        . ' AutoCron was not switched off and the setting is unchanged. Try again in a few minutes.';

    public const TOKEN_NOT_KEPT = 'AutoCron is on, but the switch-off key the AutoCron service sent could not be'
        . ' saved here. Switching AutoCron off will need the service to reach this install\'s'
        . ' 202-cronjobs/autocron-proof.php; switching AutoCron On again gets a new key.';

    public const TOKEN_UNREADABLE = 'AutoCron is on, but the switch-off key in the AutoCron service\'s answer could'
        . ' not be read, so none was saved. Switching AutoCron off will need the service to reach this install\'s'
        . ' 202-cronjobs/autocron-proof.php; switching AutoCron On again gets a new key.';

    /**
     * @param ?AutoCronKeyStore $keys null when this install's database cannot hold them (a register still goes)
     * @param \Closure(string, list<string>): (string|false) $transport GET url with headers: the body, or false
     */
    public function __construct(
        private readonly ?AutoCronKeyStore $keys,
        private readonly \Closure $transport,
    ) {
    }

    /** @throws AutoCronKeyUnreadable on a deregister whose stored token cannot be read or is damaged */
    public function call(string $endpoint, string $url, int $now): AutoCronCall
    {
        if ($endpoint !== 'register' && $endpoint !== 'deregister') {
            throw new \InvalidArgumentException('AutoCron is asked to register or deregister, not ' . $endpoint);
        }
        $deregister = $endpoint === 'deregister';

        $token = null;
        if ($this->keys === null) {
            if ($deregister) {
                throw new AutoCronKeyUnreadable(self::KEY_UNREADABLE);
            }
        } else {
            try {
                $token = $this->keys->token();
            } catch (MalformedSecretKey $e) {
                if ($deregister) {
                    error_log('AutoCron deregister not sent: ' . $e->getMessage());
                    throw new AutoCronKeyUnreadable(self::KEY_MALFORMED, 0, $e);
                }
                error_log('AutoCron register: ' . $e->getMessage() . '; not sent, a new one is asked for');
            } catch (\RuntimeException $e) {
                if ($deregister) {
                    error_log('AutoCron deregister not sent: ' . $e->getMessage());
                    throw new AutoCronKeyUnreadable(self::KEY_UNREADABLE, 0, $e);
                }
                error_log('AutoCron register: ' . $e->getMessage() . '; registering without it');
            }
        }

        $nonce = null;
        if ($this->keys !== null) {
            try {
                $nonce = $this->keys->mintNonce($now);
            } catch (\RuntimeException $e) {
                error_log('AutoCron ' . $endpoint . ': ' . $e->getMessage() . '; asking without a proof');
            }
        }

        $headers = [];
        if ($token !== null) {
            $headers[] = 'X-AutoCron-Token: ' . $token;
        }
        if ($nonce !== null) {
            $headers[] = 'X-AutoCron-Nonce: ' . $nonce;
        }

        try {
            $raw = ($this->transport)($url, $headers);
        } finally {
            if ($nonce !== null) {
                try {
                    $this->keys?->spendNonce($nonce);
                } catch (\RuntimeException $e) {
                    error_log('AutoCron ' . $endpoint . ': ' . $e->getMessage() . '; it expires in a minute');
                }
            }
        }
        $answer = is_string($raw) ? json_decode($raw, true) : null;

        if ($deregister || !is_array($answer) || ($answer['status'] ?? null) !== 'success'
            || !array_key_exists('deregister_token', $answer)) {
            return new AutoCronCall($answer);
        }
        $issued = $answer['deregister_token'];
        unset($answer['deregister_token']);
        if (!MysqlAutoCronKeyStore::isHex64($issued)) {
            error_log('AutoCron register: the answer\'s deregister_token is not 64 lower-case hex characters; not stored');

            return new AutoCronCall($answer, self::TOKEN_UNREADABLE);
        }
        if ($this->keys === null) {
            error_log('AutoCron register: a deregister token was issued but this install has no store for it');

            return new AutoCronCall($answer, self::TOKEN_NOT_KEPT);
        }
        try {
            $this->keys->storeToken((string) $issued);
        } catch (\RuntimeException $e) {
            error_log('AutoCron register: ' . $e->getMessage());

            return new AutoCronCall($answer, self::TOKEN_NOT_KEPT);
        }

        return new AutoCronCall($answer);
    }
}
