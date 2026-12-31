<?php

declare(strict_types=1);

namespace Prosper202\InboundLog;

/**
 * One inbound request as the log keeps it: where it came in, what it was
 * answered and why. $fields is already redacted (Redactor).
 */
final class Entry
{
    /**
     * @param int $userId the account it was for; 0 when none could be found
     * @param array<string, mixed> $fields the request's fields, redacted
     * @param string $auth what a postback or pixel presented (PostbackAuthGate::PRESENTED); '' when not known
     * @param string|null $matchMethod how the endpoint found $clickId (a MatchMethod value), where it said
     * @param int|null $postbackId the saved postback the URL named: null for none, 0 for one not the account's
     */
    public function __construct(
        public readonly string $endpoint,
        public readonly string $method,
        public readonly int $httpStatus,
        public readonly string $outcome,
        public readonly string $reason,
        public readonly int $userId = 0,
        public readonly ?int $clickId = null,
        public readonly ?int $conversionId = null,
        public readonly ?string $transactionId = null,
        public readonly array $fields = [],
        public readonly string $auth = '',
        public readonly ?string $matchMethod = null,
        public readonly ?int $postbackId = null,
    ) {
    }
}
