<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;

/**
 * Whether a click whose user agent names an assistant (ClickBotDetector::
 * AGENTS) comes from an address its operator publishes for it
 * (AssistantSources), read from the lists the cron job keeps
 * (AssistantRangeStore), so the click asks no other host. PLATFORMS::
 * applyAddressVerdict() puts the answer in the click's device info under
 * 'assistant', per request and never in the entry cached per user agent,
 * and ClickBotDetector::isBot() trusts the name only when it is VERIFIED.
 *
 * REFUTED: a list fresh enough to judge by does not name the address.
 * UNKNOWN: there is no such list (none fetched yet, its last good fetch
 * older than AssistantRangeRefresh::STALE_SECONDS, or a read that failed,
 * which is logged), so nothing proves the name either way. Neither is
 * VERIFIED, so neither is trusted.
 *
 * @phpstan-import-type Row from AssistantRangeStore
 */
final class AssistantClaim
{
    public const VERIFIED = 'verified';
    public const REFUTED = 'refuted';
    public const UNKNOWN = 'unknown';

    /** @var (callable(string): ?Row)|null */
    private static $reader = null;

    private function __construct()
    {
    }

    /**
     * The tests' stand-in for the store PLATFORMS reads through; null for
     * the store on the click's own connection.
     *
     * @param (callable(string): ?Row)|null $reader
     */
    public static function readWith(?callable $reader): void
    {
        self::$reader = $reader;
    }

    /** The verdict on the click's claim, or null when its agent names no assistant (and nothing is read). */
    public static function forClick(\mysqli $db, string $userAgent, string $address, int $now): ?string
    {
        $tokens = ClickBotDetector::assistantsNamed($userAgent);
        if ($tokens === []) {
            return null;
        }
        $read = self::$reader ?? (new AssistantRangeStore(new Connection($db)))->read(...);

        return self::judge($tokens, $address, $read, $now);
    }

    /**
     * Every assistant the agent names must be proven by its own operator's
     * list: an agent naming two operators cannot be both.
     *
     * @param list<string> $tokens
     * @param callable(string): ?Row $read
     */
    public static function judge(array $tokens, string $address, callable $read, int $now): string
    {
        $verdict = self::VERIFIED;
        $operators = [];
        foreach ($tokens as $token) {
            $operator = AssistantSources::operatorOf($token);
            if ($operator === null) {
                return self::UNKNOWN;
            }
            $operators[$operator] = true;
        }
        foreach (array_keys($operators) as $operator) {
            try {
                $row = $read($operator);
            } catch (\Throwable $e) {
                error_log('Assistant address list: ' . $operator . ' could not be read, so a click naming its agent is'
                    . ' not trusted: ' . $e->getMessage());

                return self::UNKNOWN;
            }
            if (
                $row === null || $row['list'] === null
                || $now - $row['fetched_at'] >= AssistantRangeRefresh::STALE_SECONDS
            ) {
                $verdict = self::UNKNOWN;
                continue;
            }
            if (!$row['list']->contains($address)) {
                return self::REFUTED;
            }
        }

        return $verdict;
    }
}
