<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Http\FixedHostRoute;

/**
 * The hourly cron job's refresh of the operators' address lists
 * (AssistantSources) into AssistantRangeStore, so a click is checked against
 * a list already on this server and never waits on another host. A list is
 * fetched a day after its last good fetch, and an hour after a failed one;
 * a failure keeps the list there was, and AssistantClaim stops trusting a
 * list STALE_SECONDS after its last good fetch.
 *
 * A fetch is a GET over verified TLS through FixedHostRoute, each request
 * given REQUEST_SECONDS and at most MAX_BYTES, a redirect followed by hand
 * only over https and only within the operator's own domain.
 *
 * @phpstan-import-type Row from AssistantRangeStore
 */
final class AssistantRangeRefresh
{
    public const REFRESH_SECONDS = 86400;
    public const RETRY_SECONDS = 3600;
    public const STALE_SECONDS = 7 * 86400;
    public const REQUEST_SECONDS = 10;
    public const CONNECT_SECONDS = 5;
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_REDIRECTS = 2;
    /** No fetch starts this long after the run did: hosts that do not answer must not hold up the hour's other jobs. */
    public const RUN_SECONDS = 60;
    public const ORIGIN_ENV = 'P202_ASSISTANT_RANGES_ORIGIN';

    /** @var callable(string, string): string */
    private $fetch;

    /** @var callable(): float seconds, only ever forwards */
    private $clock;

    /**
     * @param (callable(string, string): string)|null $fetch (URL, domain) => the list's body, throwing
     *        \RuntimeException when there is none; self::fetch() when null
     * @param (callable(): float)|null $clock
     */
    public function __construct(
        private readonly AssistantRangeStore $store,
        ?callable $fetch = null,
        ?callable $clock = null
    ) {
        $this->fetch = $fetch ?? self::fetch(...);
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * Each operator whose list is due, fetched and kept. A failure is
     * recorded on the operator's row and logged, and the next operator goes
     * on; a database error throws. The list asked for longest ago goes first,
     * so one a run had no time for (RUN_SECONDS) is not passed over again.
     *
     * @return array{fetched: list<string>, failed: array<string, string>}
     */
    public function runIfDue(int $now): array
    {
        $fetched = [];
        $failed = [];
        $due = [];
        foreach (AssistantSources::operators() as $operator) {
            try {
                $row = $this->store->read($operator);
            } catch (\UnexpectedValueException $e) {
                // A row that does not read is fetched again and written over.
                error_log('Assistant address list: ' . $operator . ': ' . $e->getMessage() . '; fetching it again.');
                $row = null;
            }
            if ($row === null || self::due($row, $now)) {
                $due[$operator] = $row;
            }
        }
        uasort($due, static fn (?array $a, ?array $b): int
            => ($a['attempted_at'] ?? 0) <=> ($b['attempted_at'] ?? 0));
        $started = ($this->clock)();
        foreach ($due as $operator => $row) {
            if (($this->clock)() - $started >= self::RUN_SECONDS) {
                break;
            }
            [$url, $domain] = AssistantSources::listOf($operator);
            try {
                $list = AssistantRangeList::parse(
                    ($this->fetch)($url, $domain),
                    in_array($operator, AssistantSources::BARE_ADDRESS_LISTS, true)
                );
            } catch (\RuntimeException $e) {
                // \UnexpectedValueException (a list that does not read) is one.
                $failed[$operator] = $e->getMessage();
                $this->store->recordFailure($operator, $now, $e->getMessage());
                error_log('Assistant address list: ' . $operator . ' (' . $url . ') not refreshed: ' . $e->getMessage()
                    . '; ' . ($row !== null && $row['list'] !== null
                        ? 'the list fetched before is kept'
                        : 'there is no list yet')
                    . ', and it is asked for again in an hour.');
                continue;
            }
            $this->store->recordSuccess($operator, $list, $now);
            $fetched[] = $operator;
        }

        return ['fetched' => $fetched, 'failed' => $failed];
    }

    /** @param Row $row */
    public static function due(array $row, int $now): bool
    {
        if ($row['list'] === null || $row['failure'] !== null) {
            return $now - $row['attempted_at'] >= self::RETRY_SECONDS;
        }

        return $now - $row['fetched_at'] >= self::REFRESH_SECONDS;
    }

    /**
     * The body of the list at $url, after at most MAX_REDIRECTS redirects
     * that stay on https within $domain (the host itself or one under it).
     * The origin P202_ASSISTANT_RANGES_ORIGIN names stands in for the
     * operator's when it is a loopback one (the tests'); any other is
     * ignored, so the setting cannot send the request off this machine.
     *
     * @throws \RuntimeException naming why there is no list
     */
    public static function fetch(string $url, string $domain): string
    {
        $standIn = self::standInOrigin();
        if ($standIn !== null) {
            $url = $standIn . (string) parse_url($url, PHP_URL_PATH);
        }
        for ($redirects = 0;; $redirects++) {
            $ch = curl_init();
            if ($ch === false) {
                throw new \RuntimeException('curl could not start');
            }
            $body = FixedHostRoute::exec($ch, [
                CURLOPT_URL => $url,
                CURLOPT_HTTPGET => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => false,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_USERAGENT => 'Prosper202',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => $standIn !== null ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS,
                CURLOPT_TIMEOUT => self::REQUEST_SECONDS,
                CURLOPT_NOSIGNAL => true,
            ], self::MAX_BYTES);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $error = curl_error($ch);
            if (!is_string($body)) {
                throw new \RuntimeException('no answer' . ($error !== '' ? ': ' . $error : ''));
            }
            if ($status >= 300 && $status < 400) {
                if ($redirects >= self::MAX_REDIRECTS) {
                    throw new \RuntimeException('more than ' . self::MAX_REDIRECTS . ' redirects');
                }
                if (!is_string($location) || !self::mayFollow($location, $standIn, $domain)) {
                    throw new \RuntimeException('a redirect off https://' . $domain . ' was not followed');
                }
                $url = $location;
                continue;
            }
            if ($status !== 200) {
                throw new \RuntimeException('HTTP ' . $status);
            }

            return $body;
        }
    }

    /** Whether a redirect to $location stays on https within $domain, or on the stand-in's origin. */
    public static function mayFollow(string $location, ?string $standIn, string $domain): bool
    {
        if ($standIn !== null) {
            return str_starts_with($location, $standIn . '/');
        }
        $parts = parse_url($location);
        if (
            !is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user'])
            || isset($parts['port'])
        ) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));

        return $host === $domain || str_ends_with($host, '.' . $domain);
    }

    /** The loopback origin P202_ASSISTANT_RANGES_ORIGIN names, or null. */
    private static function standInOrigin(): ?string
    {
        $origin = getenv(self::ORIGIN_ENV);
        if (!is_string($origin) || $origin === '') {
            return null;
        }
        $parts = parse_url($origin);
        $loopback = is_array($parts) && in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost', '[::1]'], true)
            && ($parts['scheme'] ?? '') === 'http'
            && !isset($parts['path']) && !isset($parts['query']) && !isset($parts['user']);
        if (!$loopback) {
            error_log(
                'Assistant address lists: ignoring ' . self::ORIGIN_ENV . '; only a loopback http origin is accepted'
            );

            return null;
        }

        return rtrim($origin, '/');
    }
}
