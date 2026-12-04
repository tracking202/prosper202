<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * What one request to the benchmarks service came to. $status is null when
 * the service could not be reached or its answer could not be read; then
 * nothing is known to have landed, and the caller keeps its row queued.
 */
final class ServiceAnswer
{
    /** @param array<string, mixed>|null $json */
    private function __construct(
        public readonly ?int $status,
        public readonly ?array $json,
        public readonly string $error
    ) {
    }

    public static function unreachable(string $error): self
    {
        return new self(null, null, $error);
    }

    /** @param array<string, mixed> $json */
    public static function answered(int $status, array $json): self
    {
        $error = '';
        if ($status !== 200) {
            $words = is_string($json['error'] ?? null) ? $json['error'] : 'no reason given';
            $field = is_string($json['field'] ?? null) ? ' (' . $json['field'] . ')' : '';
            $error = 'HTTP ' . $status . ': ' . $words . $field;
        }

        return new self($status, $json, $error);
    }

    /** 200 with ok:true. */
    public function ok(): bool
    {
        return $this->status === 200;
    }

    /**
     * The service answered no about this request itself (4xx other than an
     * authentication or rate problem): sending it again unchanged would get
     * the same answer.
     */
    public function refused(): bool
    {
        return $this->status !== null && $this->status >= 400 && $this->status < 500
            && !in_array($this->status, [401, 408, 429], true);
    }

    /**
     * A 403 with no field: the service's authentication refused this
     * licence key for this install (messaging.auth: the install is bound to
     * another account's key, or blocked). Read from the status and the
     * missing field, never from the words: a refusal of the request itself
     * names its field. Another key of the same install may be accepted.
     */
    public function keyRefused(): bool
    {
        return $this->status === 403 && is_array($this->json) && ($this->json['field'] ?? null) === null;
    }

    /** Not reached, a server error, or an answer about the install's key or rate: try again later. */
    public function retryLater(): bool
    {
        return !$this->ok() && !$this->refused();
    }
}
