<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Auth;
use Api\V3\RequestContext;

/**
 * The id one API request goes by, and the line it leaves in the server's
 * error log.
 *
 * The caller may send the id (X-P202-Request-Id), so that a tool call and
 * the requests it made here can be found by one string; without a usable one
 * the server makes it. It is the caller's word: a label to search by, never
 * read for a decision. Every answer carries it in the same header. A request
 * that sent the header is logged when it ends, however it ends.
 */
final class RequestLog
{
    public const HEADER = 'X-P202-Request-Id';

    // Nothing here can end a log line or look like another of its fields.
    private const ID = '/\A[A-Za-z0-9][A-Za-z0-9._-]{7,63}\z/';

    /** First path segments that are routes without a scope area of their own. */
    private const OTHER_ROUTES = ['audit', 'capabilities', 'changes', 'connect', 'edge', 'me', 'offline-conversions', 'versions'];

    private string $route = '-';

    private function __construct(
        public readonly string $id,
        private readonly string $method,
        private readonly float $startedAt
    ) {
    }

    /** @param array<string, mixed> $server $_SERVER */
    public static function begin(array $server): self
    {
        $sent = $server['HTTP_X_P202_REQUEST_ID'] ?? null;
        $log = self::of($sent, (string) ($server['REQUEST_METHOD'] ?? ''), microtime(true));
        header('X-P202-Request-Id: ' . $log->id);
        if ($sent !== null) {
            // At shutdown, since the dispatcher answers and exits in many places.
            register_shutdown_function(static function () use ($log): void {
                error_log($log->line((int) http_response_code(), microtime(true)));
            });
        }

        return $log;
    }

    public static function of(mixed $sentId, string $method, float $startedAt): self
    {
        $method = strtoupper($method);

        return new self(
            is_string($sentId) && preg_match(self::ID, $sentId) === 1 ? $sentId : bin2hex(random_bytes(16)),
            preg_match('/\A[A-Z]{1,10}\z/', $method) === 1 ? $method : '-',
            $startedAt
        );
    }

    /** The request's path, until a route matches it: its first segment, when that is one of the API's. */
    public function asked(string $path): void
    {
        $segments = explode('/', ltrim($path, '/'));
        $known = in_array($segments[0], Auth::KNOWN_SCOPE_AREAS, true) || in_array($segments[0], self::OTHER_ROUTES, true);
        $this->route = $known ? '/' . $segments[0] . (isset($segments[1]) ? '/...' : '') : '-';
    }

    /**
     * The route that matched, with its numeric parameters filled in. Any other
     * parameter is left as its name: some are credentials (an API key's own
     * route), and the rest are the caller's text.
     *
     * @param array{pattern: string, pathParams: array<string, string>} $match Router::match()
     */
    public function matched(array $match): void
    {
        $this->route = (string) preg_replace_callback(
            '/\{(\w+)\}/',
            static function (array $m) use ($match): string {
                $value = $match['pathParams'][$m[1]] ?? '';

                return preg_match('/\A[0-9]{1,20}\z/', $value) === 1 ? $value : $m[0];
            },
            $match['pattern']
        );
    }

    /** What failed, naming the request, for the log line that says why. */
    public function failed(string $what): string
    {
        return $what . ' (request ' . $this->id . ')';
    }

    public function line(int $status, float $endedAt): string
    {
        return sprintf(
            'p202 api request id=%s method=%s route=%s status=%d user=%d key=%s ms=%d',
            $this->id,
            $this->method,
            $this->route,
            $status,
            RequestContext::actorUserId(),
            RequestContext::apiKeyRef() !== '' ? RequestContext::apiKeyRef() : '-',
            max(0, (int) round(($endedAt - $this->startedAt) * 1000))
        );
    }
}
