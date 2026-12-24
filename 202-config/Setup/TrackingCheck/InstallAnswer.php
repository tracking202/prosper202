<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

/** What one of the install's own endpoints answered, and how it was reached. */
final class InstallAnswer
{
    public const BY_DOMAIN = 'tracking_domain';
    public const BY_LISTENER = 'this_server';

    /**
     * @param int $status the HTTP status, 0 when nothing answered
     * @param string|null $location where a redirect went; never followed
     * @param string|null $error why nothing answered
     * @param string|null $domainProblem why the tracking domain was not used, when the request went to this server instead
     */
    public function __construct(
        public readonly int $status,
        public readonly ?string $location,
        public readonly string $body,
        public readonly ?string $error,
        public readonly string $reachedBy,
        public readonly ?string $domainProblem = null,
    ) {
    }
}
