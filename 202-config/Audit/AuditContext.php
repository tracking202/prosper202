<?php

declare(strict_types=1);

namespace Prosper202\Audit;

/** Who is writing, and from where. Asked when a write is recorded, since a request signs in part way through. */
final class AuditContext
{
    public const USER = 'user';
    public const API_KEY = 'api_key';
    /** A worker, the cron job or a command on the server. */
    public const SYSTEM = 'system';
    /** A request nobody is signed in to: a password reset, a sign-in, an app's report. */
    public const PUBLIC = 'public';

    public const KINDS = [self::USER, self::API_KEY, self::SYSTEM, self::PUBLIC];
    public const SIGNED_IN = [self::USER, self::API_KEY];

    public const SURFACES = ['ui', 'api_v3', 'api_v1', 'api_v2', 'cron', 'cli'];

    /**
     * @param string $kind one of KINDS
     * @param int $userId the person or key's user, 0 for none
     * @param int $accountId whose records it works on, 0 for the install's
     * @param string $ref the key's digest (SourceRef::apiKey()) or the session's; never either itself
     * @param string $surface one of SURFACES
     * @param string $operation the route's pattern or the page's path, never a value from the request
     */
    public function __construct(
        public readonly string $kind,
        public readonly int $userId,
        public readonly int $accountId,
        public readonly string $ref,
        public readonly string $surface,
        public readonly string $operation
    ) {
        if (!in_array($kind, self::KINDS, true) || !in_array($surface, self::SURFACES, true)) {
            throw new \InvalidArgumentException('An audit context has a known actor and surface');
        }
    }

    public static function system(string $operation = '', string $surface = 'cron'): self
    {
        return new self(self::SYSTEM, 0, 0, '', $surface, $operation);
    }

    /** A session as the log names it: enough to tell two apart, nothing to sign in with. */
    public static function sessionRef(string $sessionId): string
    {
        return $sessionId === '' ? '' : 'session:' . substr(hash('sha256', $sessionId), 0, 16);
    }
}
