<?php

declare(strict_types=1);

namespace Api\V3\Edge;

use Api\V3\Apps\PublicIntake;
use Api\V3\Bootstrap;
use Api\V3\ErrorCode;
use Api\V3\Exception\ValidationException;
use Api\V3\HttpException;
use Api\V3\RequestContext;
use Api\V3\Support\AiConnect;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\RequestLog;
use Prosper202\Database\Connection;
use Prosper202\Database\InstallId;
use Prosper202\Edge\EdgeConfig;
use Prosper202\Edge\EdgeIngest;
use Prosper202\Edge\EdgeKeys;
use Prosper202\Edge\EdgeLedger;

/**
 * The endpoints an edge in front of this install calls, /edge/..., signed in
 * by the edge key and by nothing else.
 *
 * index.php asks claims() before the API's own sign-in. A request that
 * carries no edge key goes on to that sign-in, so on an install with no edge
 * these paths answer what any unknown path answers.
 */
final class EdgeEndpoints
{
    /** A batch as sent, and unpacked. */
    public const MAX_BODY_BYTES = 4_194_304;
    public const MAX_UNPACKED_BYTES = 12_582_912;

    /** Bytes unpacked at a time: a crafted body grows at most a thousandfold, so 8 MB. */
    private const INFLATE_STEP = 8192;

    private const RETRY_AFTER = 5;

    /** The longest span GET /edge/held counts, in seconds. */
    private const MOST_HELD = 31 * 86400;

    public function __construct(private readonly \mysqli $db, private readonly Connection $conn)
    {
    }

    /** The edge key the request carries, or null when it is not the edge's to answer. */
    public static function claims(string $path, ?string $authorization): ?string
    {
        if (
            !str_starts_with($path, '/edge/')
            || preg_match('/\ABearer\s+(\S+)\s*\z/i', (string) $authorization, $m) !== 1
            || !str_starts_with($m[1], EdgeKeys::PREFIX)
        ) {
            return null;
        }

        return $m[1];
    }

    /**
     * Answers the request.
     *
     * @param array<string, mixed> $params the request's query
     */
    public static function serve(\mysqli $db, string $method, string $path, string $key, array $params, RequestLog $requestLog): void
    {
        try {
            $endpoints = new self($db, new Connection($db));
            [$status, $body] = $endpoints->answer($method, $path, $key, $params);
            if ($body instanceof EdgeSnapshotAnswer) {
                $body->send();

                return;
            }
            if ($status === 503) {
                header('Retry-After: ' . self::RETRY_AFTER);
            }
            Bootstrap::jsonResponse($body, $status);
        } catch (HttpException $e) {
            Bootstrap::errorResponse($e->getMessage(), $e->getCode(), ['code' => $e->errorCode()] + ($e instanceof ValidationException
                ? ['field_errors' => $e->getFieldErrors()]
                : []));
        } catch (\Throwable $e) {
            error_log(p202UncaughtLogLine($requestLog->failed('API v3 ' . $method . ' ' . $path), $e));
            $pending = Bootstrap::pendingUpgrade($db);
            if ($pending !== null) {
                header('Retry-After: 300');
            }
            Bootstrap::errorResponse(
                $pending ?? 'Internal server error',
                $pending !== null ? 503 : 500,
                $pending !== null ? ['code' => ErrorCode::UPGRADE_PENDING] : []
            );
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array{int, array<string, mixed>|EdgeSnapshotAnswer}
     */
    private function answer(string $method, string $path, string $key, array $params): array
    {
        $now = time();
        $held = (new EdgeKeys($this->conn))->authenticate($key, $now);
        if ($held === null) {
            PublicIntake::rateLimit('edge-key-refused', 30, 60);
            throw new HttpException('The edge key is not one of this install\'s, or was revoked', 401);
        }

        return match ([$method, $path]) {
            ['GET', '/edge/handshake'] => $this->handshake($held, $now),
            ['GET', '/edge/held'] => $this->held($params),
            ['POST', '/edge/clicks'] => $this->clicks($now),
            ['GET', '/edge/config/version'] => [200, ['data' => (new EdgeConfig($this->conn))->version($now)]],
            ['GET', '/edge/config'] => $this->config($now),
            default => throw new HttpException('Not found', 404),
        };
    }

    /**
     * Which install this is, and what it has stored. A database restored from
     * a backup answers what it had then; held() is what finds the gap.
     *
     * @param array{status: string, key_prefix: string, created_at: int, last_used_at: ?int, expires_at: ?int} $key
     * @return array{int, array<string, mixed>}
     */
    private function handshake(array $key, int $now): array
    {
        $totals = (new EdgeLedger($this->conn))->totals();

        return [200, ['data' => [
            'install_id' => $this->installId(),
            'key' => ['status' => $key['status'], 'expires_at' => $key['expires_at']],
            'clicks_stored' => $totals['clicks_stored'],
            'highest_click_id' => $totals['highest_click_id'],
            'highest_fallback_click_id' => $totals['highest_fallback_click_id'],
            'last_stored_at' => $totals['updated_at'],
            'clicks_deleted_before' => $totals['clicks_deleted_before'],
            'time' => $now,
        ]]];
    }

    /** The id itself keys signatures here (OfferTestsController), so its hash names the install. */
    private function installId(): string
    {
        return hash('sha256', 'p202-edge-install|' . InstallId::of($this->db));
    }

    /** @return array{int, EdgeSnapshotAnswer} */
    private function config(int $now): array
    {
        $config = new EdgeConfig($this->conn);
        $held = trim((string) RequestContext::header('if-none-match', ''));
        if ($held !== '') {
            $version = $config->version($now)['version'];
            // A proxy that packs the answer again marks its ETag weak.
            if (preg_match('/\A(?:W\/)?"([^"]*)"\z/', $held, $m) === 1 && $m[1] === $version) {
                return [304, new EdgeSnapshotAnswer($version, null, 0)];
            }
        }
        $snapshot = $config->snapshot($this->installId(), $now);

        return [200, new EdgeSnapshotAnswer($snapshot['version'], $snapshot['stream'], $snapshot['bytes'])];
    }

    /**
     * What is held of the edge's clicks, by the hour, for it to compare with
     * its own count. Whole hours only: part of one reads as an hour with
     * clicks missing.
     *
     * @param array<string, mixed> $params
     * @return array{int, array<string, mixed>}
     */
    private function held(array $params): array
    {
        PayloadKeys::refuseUnknown($params, ['from', 'to'], 'a count of the clicks held');
        $span = [];
        foreach (['from', 'to'] as $name) {
            $span[$name] = QueryInt::required($params, $name, 0, 4294967295, 'the unix time an hour (UTC) starts');
            if ($span[$name] % 3600 !== 0) {
                throw new ValidationException("Invalid $name", [$name => 'The unix time an hour (UTC) starts: a multiple of 3600']);
            }
        }
        ['from' => $from, 'to' => $to] = $span;
        if ($to <= $from || $to - $from > self::MOST_HELD) {
            throw new ValidationException('Invalid to', ['to' => 'After from, by 31 days at most']);
        }
        $ledger = new EdgeLedger($this->conn);
        $hours = $ledger->heldByHour($from, $to);

        // Read after the counts: a deletion is noted before it deletes, so one the counts miss clicks for is in it.
        return [200, ['data' => [
            'from' => $from,
            'to' => $to,
            'clicks_deleted_before' => $ledger->totals()['clicks_deleted_before'],
            'hours' => $hours,
        ]]];
    }

    /** @return array{int, array<string, mixed>} */
    private function clicks(int $now): array
    {
        // A batch is stored or it is not: neither flag may pass unread (CLAUDE.md #14).
        $withheld = AiConnect::withheldFlag($_GET);
        if ($withheld !== null) {
            throw (new HttpException($withheld . ' is not supported on /edge/clicks; it stores the clicks or does nothing', 422))
                ->coded(ErrorCode::DRY_RUN_UNSUPPORTED);
        }
        $sent = $this->body();
        PayloadKeys::refuseUnknown($sent, ['clicks'], 'a batch of edge clicks');
        $clicks = $sent['clicks'] ?? null;
        if (!is_array($clicks) || $clicks === [] || !array_is_list($clicks) || count($clicks) > EdgeIngest::MOST_CLICKS) {
            throw new ValidationException('clicks is a list of clicks', [
                'clicks' => 'is a list of 1 to ' . EdgeIngest::MOST_CLICKS . ' clicks',
            ]);
        }
        unset($sent);
        if ($this->db->query(p202ClickSqlMode()) === false) {
            throw new \RuntimeException('The database refused the click path\'s sql_mode: ' . $this->db->error);
        }
        $ledger = new EdgeLedger($this->conn);
        $results = (new EdgeIngest($this->db, $this->conn))->store($clicks, $now);
        $counts = [
            EdgeIngest::STORED => 0, EdgeIngest::ALREADY => 0, EdgeIngest::REFUSED => 0, EdgeIngest::RETRY => 0,
        ];
        foreach ($results as $result) {
            $counts[$result['status']]++;
        }
        if ($counts[EdgeIngest::REFUSED] > 0) {
            try {
                $ledger->pruneRefusals();
            } catch (\Throwable $e) {
                error_log('Prosper202 edge clicks: old refusals were not removed: ' . $e->getMessage());
            }
        }

        // 503 while any click is still to be sent, with the same body: a
        // sender that reads only the status sends the whole batch again,
        // which stores nothing twice.
        return [$counts[EdgeIngest::RETRY] > 0 ? 503 : 200, ['data' => [...$counts, 'clicks' => $results]]];
    }

    /** @return array<array-key, mixed> */
    private function body(): array
    {
        PublicIntake::preflight(self::MAX_BODY_BYTES, ['POST']);
        $raw = PublicIntake::readBody(self::MAX_BODY_BYTES);
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            throw new HttpException('Request body too large', 413);
        }
        $encoding = strtolower(trim((string) RequestContext::header('content-encoding', '')));
        if ($encoding === 'gzip') {
            $raw = self::unpack($raw, self::MAX_UNPACKED_BYTES);
        } elseif ($encoding !== '' && $encoding !== 'identity') {
            throw new HttpException('Content-Encoding is gzip, or none', 415);
        } elseif (strlen($raw) > self::MAX_UNPACKED_BYTES) {
            throw new HttpException('Request body too large', 413);
        }
        $body = json_decode($raw, true, 8);
        if (!is_array($body)) {
            throw new HttpException('Invalid JSON body', 400);
        }

        return $body;
    }

    /** A gzip body, refused before it fills more than $most bytes. */
    public static function unpack(string $packed, int $most): string
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            throw new \RuntimeException('zlib could not start unpacking a body');
        }
        $body = '';
        for ($at = 0, $length = strlen($packed); $at < $length; $at += self::INFLATE_STEP) {
            $piece = @inflate_add($context, substr($packed, $at, self::INFLATE_STEP));
            if ($piece === false) {
                throw new HttpException('The body is not gzip, as its Content-Encoding says', 400);
            }
            $body .= $piece;
            if (strlen($body) > $most) {
                throw new HttpException('Request body too large once unpacked', 413);
            }
        }
        if (inflate_get_status($context) !== ZLIB_STREAM_END) {
            throw new HttpException('The gzip body ends early', 400);
        }

        return $body;
    }
}
