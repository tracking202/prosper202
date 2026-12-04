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
            $code = is_string($json['code'] ?? null) ? ' [' . $json['code'] . ']' : '';
            $error = 'HTTP ' . $status . ': ' . $words . $field . $code;
        }

        return new self($status, $json, $error);
    }

    /** 200 with ok:true. */
    public function ok(): bool
    {
        return $this->status === 200;
    }

    /**
     * The service's authentication's reason for refusing (InstallRefusal's
     * codes), or null when the answer carries none: a refusal of the request
     * itself, or a service from before the codes.
     */
    public function code(): ?string
    {
        $code = $this->json['code'] ?? null;

        return is_string($code) ? $code : null;
    }

    /**
     * The service answered no about this request itself (4xx other than an
     * authentication or rate problem): sending it again unchanged would get
     * the same answer. A refusal by the service's authentication is about the
     * key or the install, never this request, so it is never one, and neither
     * is a code this install does not know.
     */
    public function refused(): bool
    {
        $code = $this->code();
        if ($code !== null && !in_array($code, InstallRefusal::REQUEST_CODES, true)) {
            return false;
        }

        return $this->status !== null && $this->status >= 400 && $this->status < 500
            && !in_array($this->status, [401, 408, 429], true) && !$this->keyRefused();
    }

    /**
     * The service's authentication refused this licence key for this
     * install, so another key of the install may be accepted: the code
     * install_bound_elsewhere or key_invalid. For a write (/contribute,
     * /delete), a service from before the codes said so with a 403 with no
     * code and no field; /read answers such a 403 of its own (contribute to
     * read), so a read asks keyRefusedByCode(). Never read from the words.
     */
    public function keyRefused(): bool
    {
        if ($this->keyRefusedByCode()) {
            return true;
        }

        return is_array($this->json) && !array_key_exists('code', $this->json)
            && $this->status === 403 && ($this->json['field'] ?? null) === null;
    }

    /** The code install_bound_elsewhere or key_invalid. */
    public function keyRefusedByCode(): bool
    {
        return in_array($this->code(), InstallRefusal::NEXT_KEY_CODES, true);
    }

    /** Not reached, a server error, or an answer about the install's key or rate: try again later. */
    public function retryLater(): bool
    {
        return !$this->ok() && !$this->refused();
    }
}
