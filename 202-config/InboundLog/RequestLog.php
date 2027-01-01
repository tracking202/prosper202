<?php

declare(strict_types=1);

namespace Prosper202\InboundLog;

use Prosper202\Conversion\PostbackAuth\PostbackAuthGate;
use Prosper202\Conversion\PostbackAuth\PostbackReference;
use Prosper202\Database\Connection;

/**
 * The classic postback and pixel endpoints' log line: watch() at the top of
 * the endpoint, the shared helpers note what they learn (account, click,
 * conversion, refusal), and one row is written when the request ends,
 * whichever exit it took. Nothing here can stop or change the answer.
 */
final class RequestLog
{
    private static ?self $current = null;

    private int $userId = 0;
    private ?int $clickId = null;
    private ?int $conversionId = null;
    private ?string $transactionId = null;
    private ?string $outcome = null;
    private string $reason = '';
    private ?int $status = null;
    private bool $written = false;
    private ?string $matchMethod = null;
    /** @var array<array-key, mixed>|null the request as the endpoint read it, when that is more than its query */
    private ?array $request = null;
    private string $clickFoundBy = '';
    private bool $withoutVisitor = false;

    /**
     * @param array<array-key, mixed> $fields
     * @param (\Closure(int, int, array<array-key, mixed>): array{auth: string, postback: int|null})|null $presented
     *        what the request, as the endpoint read it, presented for an account at a time, and the saved postback it came in on
     */
    private function __construct(
        private readonly InboundLog $log,
        private readonly string $endpoint,
        private readonly string $method,
        private readonly array $fields,
        private readonly ?\Closure $presented = null,
        private readonly string $query = '',
    ) {
    }

    /** @param array<array-key, mixed> $fields the request's query or form, redacted before it is kept */
    public static function watch(\mysqli $db, string $endpoint, string $method, array $fields): self
    {
        // The raw query, as the gate reads it: PHP's parse renames and drops some of it.
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
        $presented = static fn (int $userId, int $now, array $read): array => PostbackAuthGate::forConnection(new Connection($db))
            ->seen($userId, $endpoint, $query, $now, $read);
        $log = new self(new InboundLog($db), $endpoint, strtoupper($method), $fields, $presented, $query);
        self::$current = $log;
        register_shutdown_function([$log, 'write']);

        return $log;
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    /** For tests: forget the request being watched, unwritten. */
    public static function reset(): void
    {
        if (self::$current !== null) {
            self::$current->written = true;
        }
        self::$current = null;
    }

    public function account(mixed $userId): void
    {
        $id = is_int($userId) ? $userId : (is_string($userId) && ctype_digit($userId) ? (int) $userId : 0);
        if ($id > 0) {
            $this->userId = $id;
        }
    }

    /**
     * The click the request names and how the endpoint found it, said before
     * anything can refuse the request, so a refused one can be recorded
     * later from its row (InboundReplay). Not for a signed PurLink SubID,
     * which its own recorder verifies.
     */
    public function matched(?int $clickId, \Prosper202\Conversion\Ledger\MatchMethod $by): void
    {
        if ($clickId !== null && $clickId > 0) {
            $this->clickId = $clickId;
            $this->matchMethod = $by->value;
        }
    }

    /**
     * The request as the endpoint reads it (gpb.php: its query with a form
     * post's body), kept in place of the query alone; redacted as that is.
     *
     * @param array<array-key, mixed> $fields
     */
    public function request(array $fields): void
    {
        $this->request = $fields;
    }

    public function click(?int $clickId): void
    {
        if ($clickId !== null && $clickId > 0) {
            $this->clickId = $clickId;
        }
    }

    /** What a line of a visitor who refused keeps the value of: whose sale, how much, and the refusal. */
    private const WITHOUT_VISITOR = ['cid', 'acip', 'amount', 'event', 'p202_consent'];

    /**
     * The request is a refused visitor's and credited to no click
     * (RefusedSales): its line keeps no click, no order number and no other
     * value that could tell which visitor or sale it was.
     */
    public function withoutVisitor(): void
    {
        $this->clickId = null;
        $this->matchMethod = null;
        $this->withoutVisitor = true;
    }

    /** How the click was found, or why none was, when no SubID named it: a sentence added to the reason. */
    public function clickFoundBy(string $how): void
    {
        $this->clickFoundBy = $how;
    }

    /** What the conversion writer did: recorded, duplicate, or why it recorded nothing. */
    public function converted(string $outcome, ?int $conversionId = null, ?string $transactionId = null, string $reason = ''): void
    {
        $this->outcome = $outcome;
        if ($conversionId !== null && $conversionId > 0) {
            $this->conversionId = $conversionId;
        }
        if ($transactionId !== null && $transactionId !== '') {
            $this->transactionId = $transactionId;
        }
        if ($reason !== '') {
            $this->reason = $reason;
        }
    }

    public const RECORDED = 'A conversion was recorded.';

    /** Why p202RecordLegacyConversion() recorded nothing, in the operator's words. */
    public const LEGACY_REASONS = [
        'unknown_click' => 'No click has this id.',
        'foreign_click' => 'The click belongs to another account than the campaign\'s.',
        'campaign_mismatch' => 'The click never visited the campaign the request names.',
        'already_lead' => 'The click had converted already, and the request names no transaction id to tell a new sale from a retry.',
        'duplicate' => 'A conversion with this transaction id is on file already.',
    ];

    public function legacyResult(string $reason): void
    {
        $this->converted($reason, null, null, self::LEGACY_REASONS[$reason] ?? $reason);
    }

    /**
     * What the conversion writer answered (p202RecordConversion()). $clickFound
     * false: the click is not on file; true with no row: something else stopped it.
     */
    public function conversionWritten(int $clickId, int $conversionId, bool $duplicate, string $transactionId, bool $clickFound = true): void
    {
        $this->click($clickId);
        if ($conversionId > 0 && !$duplicate) {
            $this->converted('recorded', $conversionId, $transactionId, self::RECORDED);
        } elseif ($duplicate) {
            $this->converted($conversionId > 0 ? 'duplicate' : 'already_lead', $conversionId, $transactionId,
                self::LEGACY_REASONS[$conversionId > 0 ? 'duplicate' : 'already_lead']);
        } elseif (!$clickFound) {
            $this->legacyResult('unknown_click');
        } else {
            $this->converted('not_recorded', null, $transactionId, 'The click is on file, and no conversion was recorded.');
        }
    }

    /** The postback is accepted and kept (PostbackQueue); its worker settles this line. */
    public function queued(int $clickId, string $transactionId): void
    {
        $this->click($clickId);
        $this->converted('queued', null, $transactionId, 'Accepted; its conversion is recorded next.');
    }

    /**
     * Run $work with no request watched: what it records is another request's.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function aside(callable $work): mixed
    {
        $current = self::$current;
        self::$current = null;
        try {
            return $work();
        } finally {
            self::$current = $current;
        }
    }

    /** A refusal: the outcome a helper already named is kept unless one is given. */
    public function refuse(?string $outcome, string $reason, ?int $status = null): void
    {
        if ($outcome !== null || $this->outcome === null || in_array($this->outcome, ['recorded', 'duplicate'], true)) {
            $this->outcome = $outcome ?? ($status !== null && $status >= 500 ? 'failed' : 'refused');
        }
        $this->reason = $reason;
        if ($status !== null) {
            $this->status = $status;
        }
    }

    public function entry(int $status, string $auth = '', ?int $postbackId = null): Entry
    {
        $outcome = $this->outcome;
        $reason = $this->reason;
        if ($outcome === null) {
            $outcome = $status >= 200 && $status < 300 ? 'no_conversion' : ($status >= 500 ? 'failed' : 'refused');
            if ($reason === '') {
                $reason = 'Answered without recording a conversion.';
            }
        }

        $fields = Redactor::fields($this->request ?? $this->fields, $this->endpoint);
        if ($this->withoutVisitor) {
            $fields = array_replace(
                array_fill_keys(array_keys($fields), Redactor::REDACTED),
                array_intersect_key($fields, array_flip(self::WITHOUT_VISITOR))
            );
        }

        return new Entry(
            $this->endpoint,
            $this->method,
            $status,
            $outcome,
            trim($reason . ' ' . $this->clickFoundBy),
            $this->userId,
            $this->clickId,
            $this->conversionId,
            $this->transactionId,
            $fields,
            $auth,
            $this->matchMethod,
            $postbackId,
        );
    }

    /**
     * What the request presented to authenticate itself ('' when no account
     * was found or it could not be read) and the saved postback it came in on
     * (0 for one named that is not the account's or could not be read).
     *
     * @return array{auth: string, postback: int|null}
     */
    private function presentedAuth(): array
    {
        $read = $this->request ?? [];
        $unread = ['auth' => '', 'postback' => PostbackReference::fromRequest($this->query, $read)->isNamed() ? 0 : null];
        if ($this->presented === null || $this->userId <= 0 || !in_array($this->endpoint, InboundLog::POSTBACK_ENDPOINTS, true)) {
            return $unread;
        }
        try {
            return ($this->presented)($this->userId, time(), $read);
        } catch (\Throwable $e) {
            error_log('Inbound log: what the ' . $this->endpoint . ' request presented could not be read: ' . $e->getMessage());

            return $unread;
        }
    }

    /** The line's id, or null when it was not written now. */
    public function write(): ?int
    {
        if ($this->written) {
            return null;
        }
        $this->written = true;
        $id = null;
        try {
            $code = http_response_code();
            $status = is_int($code) && $code > 0 ? $code : ($this->status ?? 200);
            $seen = $this->presentedAuth();
            $id = $this->log->insert($this->entry($status, $seen['auth'], $seen['postback']));
        } catch (\Throwable $e) {
            error_log('Inbound log: the ' . $this->endpoint . ' request could not be logged: ' . $e->getMessage());
        }
        if (self::$current === $this) {
            self::$current = null;
        }

        return $id;
    }
}
