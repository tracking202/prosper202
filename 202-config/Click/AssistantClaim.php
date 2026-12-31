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
        $operators = [];
        foreach ($tokens as $token) {
            $operator = AssistantSources::operatorOf($token);
            if ($operator === null) {
                return self::UNKNOWN;
            }
            $operators[$operator] = true;
        }
        $verdict = self::VERIFIED;
        foreach (array_keys($operators) as $operator) {
            try {
                $row = $read($operator);
            } catch (\Throwable $e) {
                return self::unread($operator, $e);
            }
            $one = self::judgeRow($row, $address, $now);
            if ($one === self::REFUTED) {
                return self::REFUTED;
            }
            if ($one === self::UNKNOWN) {
                $verdict = self::UNKNOWN;
            }
        }

        return $verdict;
    }

    /** The verdict of one stored list ($list, a key of AssistantSources) on an address. */
    public static function fromList(\mysqli $db, string $list, string $address, int $now): string
    {
        try {
            if (self::$reader === null) {
                $kept = (new AssistantRangeStore(new Connection($db)))->holds($list, $address);

                return self::verdict($kept['holds'] ?? null, $kept['fetched_at'] ?? 0, $now);
            }
            $row = (self::$reader)($list);
        } catch (\Throwable $e) {
            return self::unread($list, $e);
        }

        return self::judgeRow($row, $address, $now);
    }

    /** @param ?Row $row */
    private static function judgeRow(?array $row, string $address, int $now): string
    {
        return self::verdict(($row['list'] ?? null)?->contains($address), $row['fetched_at'] ?? 0, $now);
    }

    /** @param ?bool $holds whether the list holds the address; null when there is no list */
    private static function verdict(?bool $holds, int $fetchedAt, int $now): string
    {
        if ($holds === null || $now - $fetchedAt >= AssistantRangeRefresh::STALE_SECONDS) {
            return self::UNKNOWN;
        }

        return $holds ? self::VERIFIED : self::REFUTED;
    }

    private static function unread(string $operator, \Throwable $e): string
    {
        error_log('Assistant address list: ' . $operator . ' could not be read, so a click naming its agent is'
            . ' not trusted: ' . $e->getMessage());

        return self::UNKNOWN;
    }
}
