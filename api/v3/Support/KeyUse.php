<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\AuthException;
use Api\V3\HttpException;
use Prosper202\Database\Connection;
use Prosper202\User\ApiKeyActivity;

/**
 * What one request's key did, for Account › Key activity (ApiKeyActivity).
 *
 * Noted as PHP ends the request, so a client that hung up, or a fatal error,
 * does not keep a write off the page: PHP stops at the first output it cannot
 * deliver, and runs its shutdown functions then too. A write counts from the
 * moment its handler starts, unless the handler refused it.
 */
final class KeyUse
{
    private bool $happened = false;
    private bool $running = false;
    private ?string $area = null;
    private string $kind = ApiKeyActivity::READ;

    /** @param string $key '' for a request signed in by a session, of which nothing is noted */
    private function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        #[\SensitiveParameter] private readonly string $key,
    ) {
    }

    public static function of(\mysqli $db, int $userId, #[\SensitiveParameter] string $key): self
    {
        $use = new self($db, $userId, $key);
        register_shutdown_function($use->note(...));

        return $use;
    }

    /** The request reads, writes or proposes in $area; null for one outside every area, of which nothing is noted. */
    public function is(?string $area, string $kind): void
    {
        $this->area = $area;
        $this->kind = $kind;
    }

    /**
     * Runs the request's handler and keeps what it came to.
     *
     * @template T
     * @param callable(): T $handler
     * @return T
     */
    public function run(callable $handler): mixed
    {
        $this->running = true;
        $this->happened = $this->kind === ApiKeyActivity::WRITE;
        try {
            $answer = $handler();
        } catch (\Throwable $e) {
            $this->happened = $this->happened && self::mayHaveWritten($e);
            throw $e;
        } finally {
            $this->running = false;
        }
        $this->happened = !self::isReplay($answer);

        return $answer;
    }

    /** An approval changes the proposed change's area, not the proposals'. */
    public function movedTo(?string $area): void
    {
        $this->area = $area;
    }

    /** Whether an answer only repeats what an earlier request wrote. */
    public static function isReplay(mixed $answer): bool
    {
        return is_array($answer) && (($answer['idempotent_replay'] ?? false) === true || ($answer['duplicate'] ?? false) === true);
    }

    /** A 4xx is a refusal. After anything else the write may stand (CLAUDE.md #13). */
    private static function mayHaveWritten(\Throwable $e): bool
    {
        return match (true) {
            $e instanceof HttpException => $e->getHttpStatus(),
            $e instanceof AuthException => $e->getCode() ?: 401,
            default => 500,
        } >= 500;
    }

    private function note(): void
    {
        if (!$this->happened || $this->area === null) {
            return;
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            while (ob_get_level() > 0 && @ob_end_flush()) {
                continue;
            }
            flush();
        }
        try {
            if ($this->running) {
                // The handler died: its open transaction must not take the note with it.
                Connection::endLeftOpen($this->db);
            }
        } catch (\mysqli_sql_exception $e) {
            error_log('Prosper202: a request that died left a transaction that could not be ended: ' . $e->getMessage());
        }
        ApiKeyActivity::note($this->db, $this->userId, $this->key, $this->area, $this->kind, time());
    }
}
