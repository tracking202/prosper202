<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * Refusals by the service's authentication (messaging.auth), read from the
 * answer's "code", never its words. A refused key is followed by the
 * install's next key; a refusal of the install itself keeps the row queued
 * with one of the sentences below as its error, which is how an admin finds
 * it (BenchmarkStore::waitingOnTheInstall()).
 */
final class InstallRefusal
{
    public const KEY_INVALID = 'key_invalid';
    public const INSTALL_HASH_INVALID = 'install_hash_invalid';
    public const INSTALL_BOUND_ELSEWHERE = 'install_bound_elsewhere';
    public const INSTALL_BLOCKED = 'install_blocked';
    public const AUTH_UNAVAILABLE = 'auth_unavailable';

    /** Codes after which another licence key of the install is tried. */
    public const NEXT_KEY_CODES = [self::INSTALL_BOUND_ELSEWHERE, self::KEY_INVALID];

    /** Codes about the request's body, not the key or install: a refusal like any other. */
    public const REQUEST_CODES = ['body_invalid_json', 'body_too_large'];

    public const NEEDS_INSTALL_KEY = 'The service refused every licence key held by an active account of this install.'
        . ' It is tried again on every run, and goes once an active account holds the licence key this install was registered with.';

    /**
     * A contribution goes only under its own account's key: under another it
     * would count toward that customer's vote and privacy budget.
     */
    public const NEEDS_OWN_KEY = 'The service did not accept this account\'s licence key for this install, so its contribution is not sent.'
        . ' It is waiting for this account\'s licence key to be accepted, and goes on the first run after that.';

    public const BLOCKED = 'The benchmarks service has blocked this install, so nothing can be sent or deleted for now.'
        . ' Nothing is lost: it is tried again on every run, and goes once the block is lifted.';

    public const HASH_INVALID = 'The benchmarks service did not accept this install\'s install hash.'
        . ' Nothing is lost: it is tried again on every run.';

    /** The errors a row waits on the install with, each with what an admin can do. */
    public const WAITING = [
        self::NEEDS_INSTALL_KEY => 'Put the licence key this install was registered with on an active account (Account › Personal Settings).',
        self::NEEDS_OWN_KEY => 'Put the licence key this install was registered with on the account (Account › Personal Settings).',
        self::BLOCKED => 'Contact Prosper202 support and ask them to lift the block on this install.',
        self::HASH_INVALID => 'Contact Prosper202 support about this install\'s install hash.',
    ];

    private function __construct()
    {
    }

    /**
     * $post under each identity in turn while the service refuses that key,
     * and the first other answer. With $byCodeOnly (a read), only a coded key
     * refusal moves on. With no identity, an unreachable answer.
     *
     * @param list<array{api_key: string, install_hash: string, p202_version: string}> $identities
     * @param callable(array{api_key: string, install_hash: string, p202_version: string}): ServiceAnswer $post
     */
    public static function firstAccepted(array $identities, callable $post, bool $byCodeOnly = false): ServiceAnswer
    {
        $answer = ServiceAnswer::unreachable('no active account of this install holds a licence key');
        foreach ($identities as $identity) {
            $answer = $post($identity);
            if (!($byCodeOnly ? $answer->keyRefusedByCode() : $answer->keyRefused())) {
                break;
            }
        }

        return $answer;
    }

    /**
     * The error that keeps a row queued and shown to an admin, when the
     * answer refused every key or the install itself; null otherwise.
     * $byCodeOnly as for firstAccepted().
     */
    public static function waitingError(ServiceAnswer $answer, bool $byCodeOnly = false): ?string
    {
        if ($byCodeOnly ? $answer->keyRefusedByCode() : $answer->keyRefused()) {
            return self::NEEDS_INSTALL_KEY;
        }

        return match ($answer->code()) {
            self::INSTALL_BLOCKED => self::BLOCKED,
            self::INSTALL_HASH_INVALID => self::HASH_INVALID,
            default => null,
        };
    }
}
