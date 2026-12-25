<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

/**
 * How a connection is doing, from what its log keeps: the newest TRIES that
 * went through or did not. A try still waiting for its first attempt, one
 * withheld or cancelled, and a test are not tries.
 */
final class Health
{
    /** The newest try went through. */
    public const WORKING = 'working';
    /** The newest try failed, and most before it went through. */
    public const SOME_FAILED = 'some_failed';
    /** The newest try failed, and so did at least half of the recent ones; or nothing can get through as it is set up. */
    public const FAILING = 'failing';
    /** Set up, and nothing has come or gone yet. */
    public const WAITING = 'waiting';
    public const OFF = 'off';
    public const NOT_SET_UP = 'not_set_up';
    /** Set up, and no log is kept of it, or the log no longer holds any of it. */
    public const NO_HISTORY = 'no_history';

    public const STATUSES = [
        self::WORKING, self::SOME_FAILED, self::FAILING, self::WAITING, self::OFF, self::NOT_SET_UP, self::NO_HISTORY,
    ];

    /** The recent tries an error rate is counted over. */
    public const TRIES = 100;

    /**
     * @param string $detail one plain sentence
     * @param int|null $seen how many recent tries were read; null when none are kept
     * @param int|null $since when the oldest of them was made
     */
    public function __construct(
        public readonly string $status,
        public readonly string $detail,
        public readonly ?int $lastInAt = null,
        public readonly ?int $lastOutAt = null,
        public readonly ?int $seen = null,
        public readonly int $failed = 0,
        public readonly ?int $since = null,
    ) {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \LogicException('no connection status is named ' . $status);
        }
    }

    /**
     * The status of tries, newest first: true went through, false did not.
     *
     * @param list<bool> $tries
     */
    public static function statusOf(array $tries): string
    {
        if ($tries === []) {
            return self::WAITING;
        }
        if ($tries[0]) {
            return self::WORKING;
        }
        $failed = count(array_filter($tries, static fn (bool $ok): bool => !$ok));

        return $failed * 2 >= count($tries) ? self::FAILING : self::SOME_FAILED;
    }

    /** The same health with what its set-up says instead: switched off, or a secret that cannot be used. */
    public function but(string $status, string $detail): self
    {
        return new self($status, $detail, $this->lastInAt, $this->lastOutAt, $this->seen, $this->failed, $this->since);
    }

    /** @return array{status: string, detail: string, last_in_at: int|null, last_out_at: int|null, recent: array{tries: int, failed: int, error_rate: float, since: int}|null} */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'detail' => $this->detail,
            'last_in_at' => $this->lastInAt,
            'last_out_at' => $this->lastOutAt,
            'recent' => $this->seen === null || $this->seen === 0 ? null : [
                'tries' => $this->seen,
                'failed' => $this->failed,
                'error_rate' => round($this->failed / $this->seen, 4),
                'since' => (int) $this->since,
            ],
        ];
    }
}
