<?php

declare(strict_types=1);

namespace Api\V3;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\NothingToUpdateException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\IdempotentCreate;
use Api\V3\Support\PageRows;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\LibraryUsage;
use Api\V3\Support\ListQuery;
use Api\V3\Support\QueryInt;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\StatementHelpers;
use Prosper202\Database\Connection;

/**
 * Base CRUD controller with lifecycle hooks, input validation, and DI.
 *
 * Subclasses declare their schema via tableName(), primaryKey(), fields().
 * Override lifecycle hooks (beforeCreate, afterCreate, etc.) to inject
 * custom behaviour without copy-pasting the entire CRUD method.
 */
abstract class Controller
{
    use StatementHelpers;

    abstract protected function tableName(): string;
    abstract protected function primaryKey(): string;
    abstract protected function fields(): array;

    /** @var string[]|null  Computed once per instance. */
    private ?array $cachedSelectColumns = null;
    private ?array $cachedFields = null;
    private ?ServerStateStore $stateStore = null;

    /**
     * While a bulk-upsert chunk is open, recordChange() holds its records
     * here instead of writing them, and writes them once the rows they name
     * have committed: the change feed is a file no rollback reaches, and
     * DimensionSync::markDirty() swallows every failure, a deadlock included,
     * which inside the chunk would roll it back with its rows answered stored.
     */
    private bool $holdingChanges = false;

    /** @var list<array{string, array<string, mixed>, self}> operation, record and the controller whose it is */
    private array $heldChanges = [];

    /** The controller whose transaction this one's writes are part of (allOrNothing()); it holds their change records. */
    private ?self $partOf = null;

    /**
     * How many more times a bulk-upsert chunk a deadlock rolled back is run,
     * before its rows are answered not stored. A lock wait timeout is not
     * run again: each attempt would wait out innodb_lock_wait_timeout (50
     * seconds by default) once more.
     */
    private const BULK_DEADLOCK_RETRIES = 3;

    /**
     * Dictionary tables whose rows feed the Landing Page Optimizer
     * dimension snapshot (DimensionSync::buildSnapshot, plus 202_aff_networks
     * for parity with the setup-page hooks). API mutations of these must
     * flag the user's snapshot dirty exactly like the legacy setup pages do.
     */
    private const LPO_SYNCED_DICTIONARIES = [
        '202_aff_campaigns',
        '202_aff_networks',
        '202_ppc_networks',
        '202_ppc_accounts',
        '202_landing_pages',
    ];

    public function __construct(protected \mysqli $db, protected int $userId)
    {
    }

    // ─── Schema helpers ──────────────────────────────────────────────

    protected function userIdColumn(): ?string
    {
        return 'user_id';
    }

    protected function deletedColumn(): ?string
    {
        return null;
    }

    protected function listOrderBy(): string
    {
        return $this->primaryKey() . ' DESC';
    }

    /**
     * Single source of truth for the bulk-upsert row cap; /capabilities
     * advertises this value and must never drift from what is enforced.
     */
    public static function configuredMaxBulkRows(): int
    {
        $raw = getenv('P202_MAX_BULK_ROWS');
        if (is_string($raw) && trim($raw) !== '') {
            $parsed = (int)$raw;
            if ($parsed > 0) {
                return min(5000, $parsed);
            }
        }
        return 500;
    }

    protected function maxBulkRows(): int
    {
        return self::configuredMaxBulkRows();
    }

    protected function selectColumns(): array
    {
        if ($this->cachedSelectColumns !== null) {
            return $this->cachedSelectColumns;
        }
        $columns = [$this->primaryKey()];
        foreach ($this->resolveFields() as $col => $def) {
            $columns[] = $col;
        }
        if ($this->userIdColumn()) {
            $columns[] = $this->userIdColumn();
        }
        $this->cachedSelectColumns = array_values(array_unique($columns));
        return $this->cachedSelectColumns;
    }

    protected function resolveFields(): array
    {
        if ($this->cachedFields === null) {
            $this->cachedFields = $this->fields();
        }
        return $this->cachedFields;
    }

    // ─── Input Validation ────────────────────────────────────────────

    /**
     * Column ranges for fields()' 'range' (the integer types the schema
     * uses). A BIGINT UNSIGNED holds more than a PHP int, and mysqli binds
     * 'i' as a signed 64-bit integer, so its top is PHP_INT_MAX here.
     * ControllerFieldsMatchSchemaTest holds every declared range, nullable
     * flag and max_length to the installed schema.
     */
    protected const TINYINT = [-128, 127];
    protected const TINYINT_UNSIGNED = [0, 255];
    protected const SMALLINT_UNSIGNED = [0, 65535];
    protected const MEDIUMINT = [-8388608, 8388607];
    protected const MEDIUMINT_UNSIGNED = [0, 16777215];
    protected const INT = [-2147483648, 2147483647];
    protected const INT_UNSIGNED = [0, 4294967295];
    protected const BIGINT_UNSIGNED = [0, PHP_INT_MAX];

    /**
     * What the field-error messages call this resource ("campaigns").
     */
    protected function resourceLabel(): string
    {
        return $this->changeEntityName() ?? $this->tableName();
    }

    /**
     * Keys this controller's create()/update() read themselves and remove
     * before the body reaches the base (a campaign's links, an app's
     * store_link). The base never sees them; they are listed so that a
     * refused key's message names them among what is accepted.
     *
     * @return list<string>
     */
    protected function handledKeys(): array
    {
        return [];
    }

    /**
     * The keys a GET of this resource answers that no write sets: the
     * primary key, the owner, the fields() marked readonly, and the version
     * metadata withVersionMetadata() adds.
     *
     * @return list<string>
     */
    protected function readOnlyKeys(): array
    {
        $keys = [$this->primaryKey()];
        if ($this->userIdColumn() !== null) {
            $keys[] = $this->userIdColumn();
        }
        foreach ($this->resolveFields() as $col => $def) {
            if ($def['readonly'] ?? false) {
                $keys[] = $col;
            }
        }
        $keys[] = 'version';
        $keys[] = 'etag';

        return array_values(array_unique($keys));
    }

    /**
     * Validate a request body against fields() and return the values to
     * write, each as its column's type.
     *
     * Nothing is passed over in silence (CLAUDE.md #4). This used to skip any
     * key it did not write and any null, and to cast whatever is_numeric()
     * let through, so a typo'd field, a field the controller does not write
     * and an attempt to clear a field all answered success having done less
     * than asked, and "1.5", "1e3" or a 20-digit string were stored as 1,
     * 1000 and PHP_INT_MAX. Now each of these is a 422 naming the field:
     *
     *  - a key that is not a field: refused, with the writable fields listed;
     *  - a read-only key (readOnlyKeys()): accepted only on an update, and
     *    only with the value the record holds ($current), so a body read with
     *    GET can be sent back; `version`/`etag` that differ are the 409 an
     *    If-Match would give, since the body was read from an older record;
     *  - null: written as NULL where the field is 'nullable' (the column can
     *    hold it: a clear), refused otherwise;
     *  - 'i': a JSON integer, an integral JSON number, or a string of digits
     *    with an optional sign, within the field's 'range';
     *  - 'd': a finite number (a JSON number or a numeric string) within the
     *    field's 'range';
     *  - 's': a string, or a JSON integer as its digits; never a bool, a
     *    fraction, a list or an object;
     *  - 's' with 'format' => 'date' (a DATE column): a real calendar day
     *    written YYYY-MM-DD, years 1000-9999 (the column's range). '' is not
     *    a date: under strict SQL mode MySQL answered it with an error (a
     *    500), and without it stored 0000-00-00. A DATE column that can hold
     *    NULL is cleared with null, as any nullable field is.
     *  - 's' with 'format' => 'http_url': starts with http:// or https://,
     *    the rule the setup page holds the same field to (HttpUrlPrefix). A
     *    host sent without its scheme is completed with https:// first, as
     *    the page completes it, and completedUrls() names it.
     *
     * @param array<array-key, mixed> $payload the request body as decoded
     * @param array<string, mixed>|null $current the record an update changes
     *     (as get() answers it); null for a create
     * @return array<string, mixed> the writable fields the body sets
     * @throws ValidationException
     * @throws ConflictException when the body's version is not the record's
     */
    /** @var array<string, array{sent: string, stored: string}> the URL fields the last validatePayload() completed */
    private array $completedUrls = [];

    /**
     * The URL fields the last validatePayload() completed with https://:
     * field => what was sent and what is stored for it.
     *
     * @return array<string, array{sent: string, stored: string}>
     */
    protected function completedUrls(): array
    {
        return $this->completedUrls;
    }

    /**
     * $clean[$col] with https:// when it is a host sent without its scheme
     * (HttpUrlPrefix::complete()), noted for completedUrls().
     *
     * @param array<string, mixed> $clean
     */
    protected function completeUrl(string $col, array &$clean): void
    {
        $sent = (string) $clean[$col];
        $clean[$col] = \Prosper202\Http\HttpUrlPrefix::complete($sent);
        if ($clean[$col] !== $sent) {
            $this->completedUrls[$col] = ['sent' => $sent, 'stored' => $clean[$col]];
        }
    }

    protected function validatePayload(array $payload, bool $requireRequired = false, ?array $current = null): array
    {
        $this->completedUrls = [];
        $fields = $this->resolveFields();
        $errors = [];
        $clean = [];

        if ($current !== null) {
            $this->assertBodyVersionCurrent($payload, $current);
        }

        if ($requireRequired) {
            foreach ($fields as $col => $def) {
                if (($def['required'] ?? false) && !array_key_exists($col, $payload)) {
                    $errors[$col] = "Field '$col' is required";
                }
            }
        }

        $readOnly = $this->readOnlyKeys();
        $writable = array_values(array_diff(array_keys($fields), $readOnly));
        $errors += PayloadKeys::changedReadOnly($payload, $readOnly, $current);
        $errors += PayloadKeys::unknown(
            array_diff_key($payload, array_flip($readOnly)),
            $writable,
            $this->resourceLabel(),
            [],
            $this->handledKeys()
        );

        foreach ($payload as $col => $value) {
            $col = (string) $col;
            $def = $fields[$col] ?? null;
            if ($def === null || in_array($col, $readOnly, true)) {
                continue; // refused above, or a read-only value that matches
            }

            if ($value === null) {
                if ($def['nullable'] ?? false) {
                    $clean[$col] = null;
                } else {
                    $errors[$col] = "Field '$col' cannot be null: send a value, or omit it to "
                        . ($current === null ? 'take its default' : 'leave it as it is');
                }
                continue;
            }

            // A field with a range names it in every refusal, not only for
            // a value that parsed: a 20-digit string is past PHP's int range
            // before it is past the column's, and "must be a whole number"
            // left the caller to guess which numbers would do.
            $range = $def['range'] ?? null;
            $inRange = static fn (int|float $n): bool => $range === null || ($n >= $range[0] && $n <= $range[1]);
            $rangeText = $range === null ? '' : " from {$range[0]} to {$range[1]}";
            switch ($def['type']) {
                case 'i':
                    $int = self::wholeNumber($value);
                    if ($int === null || !$inRange($int)) {
                        $errors[$col] = "Field '$col' must be a whole number" . $rangeText;
                    } else {
                        $clean[$col] = $int;
                    }
                    break;
                case 'd':
                    $numeric = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));
                    $number = $numeric ? (float) $value : null;
                    if ($number === null || !is_finite($number) || !$inRange($number)) {
                        $errors[$col] = "Field '$col' must be "
                            . ($range === null ? 'a finite number' : 'a number' . $rangeText);
                    } else {
                        $clean[$col] = $number;
                    }
                    break;
                case 's':
                    if (($def['format'] ?? null) === 'date') {
                        if (is_string($value) && self::isDate($value)) {
                            $clean[$col] = $value;
                        } else {
                            $errors[$col] = self::dateFieldError($col, $def);
                        }
                        break;
                    }
                    if (!is_string($value) && !is_int($value)) {
                        $errors[$col] = "Field '$col' must be a string";
                        break;
                    }
                    $clean[$col] = (string) $value;
                    // A host sent without its scheme is stored with https://, as the page stores it (HttpUrlPrefix);
                    // completedUrls() says which, for the answer.
                    if (($def['format'] ?? null) === 'http_url') {
                        $this->completeUrl($col, $clean);
                    }
                    if (isset($def['max_length']) && mb_strlen($clean[$col]) > $def['max_length']) {
                        $errors[$col] = "Field '$col' exceeds max length of {$def['max_length']}";
                        unset($clean[$col]);
                        break;
                    }
                    // The page's rule for the same field (HttpUrlPrefix), so the two accept the same values.
                    if (($def['format'] ?? null) === 'http_url' && !\Prosper202\Http\HttpUrlPrefix::accepts($clean[$col])) {
                        $errors[$col] = "Field '$col' " . \Prosper202\Http\HttpUrlPrefix::MESSAGE;
                        unset($clean[$col]);
                    }
                    break;
                default:
                    $clean[$col] = $value;
            }

            if (
                isset($def['allowed'])
                && array_key_exists($col, $clean)
                && !in_array($clean[$col], $def['allowed'], true)
            ) {
                $errors[$col] = "Field '$col' must be one of: " . implode(', ', $def['allowed']);
            }
        }

        if ($errors) {
            throw new ValidationException('Validation failed', $errors);
        }

        return $clean;
    }

    /**
     * A calendar day as a DATE column stores it: YYYY-MM-DD, a day that
     * exists (2026-02-30 does not), in the years a DATE holds (1000-9999).
     * Nothing else: no time, no other separator, no surrounding space.
     */
    protected static function isDate(string $value): bool
    {
        return \Api\V3\Support\CalendarDate::isValid($value);
    }

    /**
     * What a date field says when it refuses a value: the form it takes,
     * and how to clear it where it can be cleared.
     *
     * @param array<string, mixed> $def
     */
    private static function dateFieldError(string $col, array $def): string
    {
        return "Field '$col' must be a date written YYYY-MM-DD, a day that exists (e.g. 2026-11-27)"
            . (($def['nullable'] ?? false) ? '; send null to clear it' : '');
    }

    /**
     * A whole number as the value states it, or null: a PHP int; a float
     * that is integral and inside PHP's int range (JSON `5.0`, `1e2`); a
     * string of digits with an optional sign that fits a PHP int. "1.5",
     * "1e3", " 7", true and a 20-digit string are none of these.
     */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            // 2^63 itself is not an int; every float below it in magnitude
            // that is integral converts exactly.
            if (!is_finite($value) || floor($value) !== $value || $value >= 9.2233720368547758E18 || $value < -9.2233720368547758E18) {
                return null;
            }

            return (int) $value;
        }
        if (!is_string($value) || preg_match('/^([+-]?)0*([0-9]+)$/D', $value, $m) !== 1) {
            return null;
        }
        $limit = $m[1] === '-' ? '9223372036854775808' : '9223372036854775807';
        if (strlen($m[2]) > strlen($limit) || (strlen($m[2]) === strlen($limit) && strcmp($m[2], $limit) > 0)) {
            return null;
        }

        return (int) $value;
    }

    /**
     * A body's `version` (or `etag`) says which record it was read from. A
     * body read from an older one is the conflict an If-Match header would
     * report: written back whole, it would undo the change made since.
     *
     * @param array<array-key, mixed> $payload
     * @param array<string, mixed> $current
     * @throws ConflictException
     */
    private function assertBodyVersionCurrent(array $payload, array $current): void
    {
        $currentVersion = $this->computeVersionHash($current);
        foreach (['version' => $currentVersion, 'etag' => '"' . $currentVersion . '"'] as $key => $expected) {
            if (!array_key_exists($key, $payload) || $payload[$key] === $expected) {
                continue;
            }
            $this->stateStore()->incrementMetric('conflicts', 1);
            throw (new ConflictException(
                'Version mismatch',
                [
                    'expected_version' => is_scalar($payload[$key]) ? trim((string) $payload[$key], '" ') : null,
                    'current_version' => $currentVersion,
                    'diff_hint' => "The body's $key is from an older read of this record. Re-fetch it (GET) and "
                        . "send your changes on that, or omit $key and send only the fields to change.",
                ]
            ))->coded(ErrorCode::VERSION_CONFLICT);
        }
    }

    // ─── Linked Records ──────────────────────────────────────────────

    /**
     * The records a Setup field links to: field => [table, id column,
     * deleted column, what it is, where its ids are listed]. The tracker
     * page's own list (generate_tracking_link.php), and the checks of the
     * other Setup pages ("not authorized to add a campaign to another
     * user's network").
     */
    private const LINKED_RECORDS = [
        'aff_network_id'  => ['202_aff_networks', 'aff_network_id', 'aff_network_deleted', 'category', 'GET /aff-networks'],
        'aff_campaign_id' => ['202_aff_campaigns', 'aff_campaign_id', 'aff_campaign_deleted', 'campaign', 'GET /campaigns'],
        'landing_page_id' => ['202_landing_pages', 'landing_page_id', 'landing_page_deleted', 'landing page', 'GET /landing-pages'],
        'text_ad_id'      => ['202_text_ads', 'text_ad_id', 'text_ad_deleted', 'text ad', 'GET /text-ads'],
        'ppc_network_id'  => ['202_ppc_networks', 'ppc_network_id', 'ppc_network_deleted', 'traffic source', 'GET /ppc-networks'],
        'ppc_account_id'  => ['202_ppc_accounts', 'ppc_account_id', 'ppc_account_deleted', 'traffic source account', 'GET /ppc-accounts'],
        'rotator_id'      => ['202_rotators', 'id', null, 'redirector', 'GET /rotators'],
    ];

    /**
     * A linked id names one of the caller's own live records, as the Setup
     * pages require. The API took every one as sent, so a key could file its
     * campaign under another account's category or build a tracker on
     * another account's campaign, account, landing page, ad or redirector.
     *
     * Only fields the payload sets are read. On an update, a value the
     * record already holds is not read either: re-sending what a record has
     * (a full PUT, a sync) must not fail because its campaign was removed
     * since. 0 is "none" for a link the record may go without, and refused
     * for one it requires -- unless requiredLinkMayBeNone() says this record
     * goes without it, as its Setup page stores it (an advanced landing
     * page's campaign, a redirector's tracker's).
     *
     * @param array<string, mixed>      $clean   validatePayload()'s output
     * @param array<string, mixed>|null $current the row an update changes
     * @throws ValidationException naming each field
     */
    protected function assertLinksOwned(array $clean, ?array $current = null): void
    {
        $fields = $this->resolveFields();
        $errors = [];
        foreach (self::LINKED_RECORDS as $field => [$table, $column, $deletedColumn, $what, $listedBy]) {
            if (!array_key_exists($field, $clean) || !isset($fields[$field]) || $field === $this->primaryKey()) {
                continue;
            }
            $id = (int)$clean[$field];
            if ($current !== null && array_key_exists($field, $current) && (int)$current[$field] === $id) {
                continue;
            }
            if ($id === 0 && (!($fields[$field]['required'] ?? false) || $this->requiredLinkMayBeNone($field, $clean, $current))) {
                continue;
            }
            if ($id <= 0) {
                $errors[$field] = "Field '$field' must be the id of a $what of yours ($listedBy lists them)";
                continue;
            }
            if (!$this->ownsLiveRecord($table, $column, $deletedColumn, $id)) {
                $errors[$field] = "$what $id is not one of yours, or it was removed ($listedBy lists them)";
            }
        }
        // An update can take away what let a required link be 0 without
        // naming the link: a redirector's tracker given rotator_id 0, an
        // advanced landing page made simple. The record then needs the link
        // it does not have, as the page that edits it would say. A record
        // that held 0 where it never could (stored before this was checked)
        // is not refused for being re-sent as it is.
        foreach (self::LINKED_RECORDS as $field => [, , , $what, $listedBy]) {
            if ($current === null || isset($errors[$field]) || !isset($fields[$field]) || !($fields[$field]['required'] ?? false)) {
                continue;
            }
            $id = (int) (array_key_exists($field, $clean) ? $clean[$field] : ($current[$field] ?? 0));
            if ($id === 0 && $this->requiredLinkMayBeNone($field, [], $current) && !$this->requiredLinkMayBeNone($field, $clean, $current)) {
                $errors[$field] = "Field '$field' must be the id of a $what of yours ($listedBy lists them): this change makes the record need one";
            }
        }
        if ($errors) {
            throw new ValidationException('Validation failed', $errors);
        }
    }

    /**
     * Whether a link the record requires may be 0 ("none") for this one, as
     * the Setup page that writes such a record stores 0 there: a required
     * link's 0 is refused unless this says otherwise. $clean is the body's
     * validated fields; $current the row an update changes (null on a
     * create), for the fields the body does not set.
     *
     * @param array<string, mixed>      $clean
     * @param array<string, mixed>|null $current
     */
    protected function requiredLinkMayBeNone(string $field, array $clean, ?array $current): bool
    {
        return false;
    }

    /**
     * Whether $id is a live row of this user's. Table and column names come
     * from LINKED_RECORDS, never from the request. A failed lookup throws:
     * "not yours" would refuse a valid id for a database failure.
     */
    private function ownsLiveRecord(string $table, string $column, ?string $deletedColumn, int $id): bool
    {
        $sql = "SELECT 1 FROM $table WHERE $column = ? AND user_id = ?"
            . ($deletedColumn !== null ? " AND COALESCE($deletedColumn, 0) = 0" : '') . ' LIMIT 1';
        $stmt = $this->prepare($sql);
        $this->bind($stmt, 'ii', $id, $this->userId);
        $this->execute($stmt, 'Ownership lookup failed');
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException('Ownership lookup failed');
        }
        $found = $result->fetch_row() !== null;
        $stmt->close();

        return $found;
    }

    // ─── Lifecycle Hooks ─────────────────────────────────────────────

    /**
     * Run the row write of a create, update or delete ($write: its INSERT,
     * UPDATE or delete statement). A controller whose write must take locks
     * first, and check under them what it checked before, overrides this and
     * runs $write in the transaction that holds them. The read-back and the
     * change record come after it returns, past the commit (CLAUDE.md #13).
     *
     * @template T
     * @param array<string, mixed>|null $current the row before (null on a create)
     * @param array<string, mixed> $clean the validated fields written (none on a delete)
     * @param callable(): T $write
     * @return T
     */
    protected function writeRow(?array $current, array $clean, callable $write): mixed
    {
        return $write();
    }

    /**
     * Called before INSERT.  Return extra columns to include in the INSERT.
     * @return array<string, array{type: string, value: mixed}>
     */
    protected function beforeCreate(array $payload): array
    {
        return [];
    }

    protected function afterCreate(int $insertId, array $payload): void
    {
    }

    /**
     * Build the WHERE condition for one list filter.
     * Returns [sql with one placeholder, bind value, bind type].
     * Override to customize matching for specific fields (default: equality).
     * @return array{string, mixed, string}
     */
    protected function filterCondition(string $field, array $fieldDef, mixed $value): array
    {
        return ["$field = ?", $value, $fieldDef['type']];
    }

    /**
     * The columns `q=` searches: the list's record contains the text in one
     * of them, in any case. [] (the default) is a list that cannot be
     * searched, and refuses a q.
     *
     * @return list<string>
     */
    protected function listSearchColumns(): array
    {
        return [];
    }

    /**
     * The condition `q=` narrows the list by, given q as a LIKE pattern
     * (ListQuery::searchPattern()), or null when the list cannot be
     * searched. Override where the name is another record's (a tracker is
     * found by its campaign's).
     *
     * @return array{string, list<mixed>, string}|null [sql, binds, types]
     */
    protected function listSearchCondition(string $pattern): ?array
    {
        $columns = $this->listSearchColumns();

        return $columns === [] ? null : ListQuery::searchCondition($columns, $pattern);
    }

    /**
     * What `sort=` may name: a field of the list's answer => its column.
     * The primary key by default.
     *
     * @return array<string, string>
     */
    protected function listSortFields(): array
    {
        return [$this->primaryKey() => $this->primaryKey()];
    }

    /**
     * Give a just-inserted row the public id the setup pages give theirs:
     * a random digit, the row id, a random digit (landing_pages.php,
     * aff_campaigns.php). Embedding the id makes it unique by construction,
     * which a random number is not: the redirects resolve a public id
     * across every account. Run from afterCreate(), where a failure is
     * reported as a committed write rather than a failed create.
     */
    protected function assignPublicId(string $column, int $insertId, int $max = 4294967295): int
    {
        // The columns are INT UNSIGNED and the ids MEDIUMINT: past ten
        // million rows a leading 5-9 no longer fits, and strict mode refuses
        // the write (the setup pages, running non-strict, are clamped to the
        // maximum — a shared id). So the leading digit is drawn from those
        // that fit.
        $lead = 9;
        while ($lead > 1 && (int) ($lead . $insertId . '9') > $max) {
            $lead--;
        }
        $publicId = (int) (random_int(1, $lead) . $insertId . random_int(1, 9));
        if ($publicId > $max) {
            throw new \Api\V3\Exception\DatabaseException("No public id fits $column for row $insertId");
        }
        $sql = sprintf('UPDATE %s SET %s = ? WHERE %s = ?', $this->tableName(), $column, $this->primaryKey());
        $stmt = $this->prepare($sql);
        $this->bind($stmt, 'ii', $publicId, $insertId);
        $this->execute($stmt, 'Public id assignment failed');
        $stmt->close();

        return $publicId;
    }

    /**
     * Called before UPDATE.  Return extra columns to include in the UPDATE SET.
     * @return array<string, array{type: string, value: mixed}>
     */
    protected function beforeUpdate(int|string $id, array $payload): array
    {
        return [];
    }

    protected function beforeDelete(int|string $id): void
    {
    }

    /**
     * Message for a duplicate-key (MySQL 1062) failure on this controller's
     * INSERT/UPDATE, or null (the default) to let the exception propagate.
     *
     * Returning a message turns the race loser's raw SQL error into the same
     * 409 a beforeCreate uniqueness pre-check produces: two concurrent
     * writes can both pass the pre-check, and only the UNIQUE key decides.
     * The message should name the colliding thing the way the pre-check
     * does, so the caller cannot tell which path rejected them.
     */
    protected function duplicateKeyConflictMessage(): ?string
    {
        return null;
    }

    /**
     * @throws ConflictException when the failure is a duplicate key and the
     *                           controller declares a conflict message
     */
    private function rethrowDuplicateKey(\mysqli_sql_exception $e, \mysqli_stmt $stmt): never
    {
        // Under mysqli's ERROR|STRICT reporting the throw comes from inside
        // $stmt->execute(), so execute()'s own close() never ran: this is
        // the only place that can release the statement before the
        // exception leaves the request. Without it every 409 from a racing
        // create leaks a prepared statement against max_prepared_stmt_count.
        $stmt->close();
        $message = $this->duplicateKeyConflictMessage();
        if ($message !== null && (int)$e->getCode() === 1062) {
            throw (new ConflictException($message))->coded(ErrorCode::ALREADY_EXISTS);
        }
        throw $e;
    }

    // ─── CRUD Operations ─────────────────────────────────────────────

    /**
     * The Library resource these records are (LibraryUsage: where each is
     * used), or null for records no Library list shows.
     */
    protected function libraryResource(): ?string
    {
        return null;
    }

    /**
     * The records a list answers, before its time filters: the caller's own
     * live ones that `filter[...]` and `q` select.
     *
     * @param array<string, mixed> $params
     * @return array{list<string>, list<mixed>, string} WHERE terms, binds, bind types
     */
    protected function listConditions(array $params): array
    {
        $where = [];
        $binds = [];
        $types = '';

        if ($this->userIdColumn()) {
            $where[] = $this->userIdColumn() . ' = ?';
            $binds[] = $this->userId;
            $types .= 'i';
        }

        if ($this->deletedColumn()) {
            $where[] = $this->deletedColumn() . ' = 0';
        }

        // The primary key filters too: `filter[aff_campaign_id]=3` on
        // campaigns is a lookup by id. A filter of several values matches
        // a record that any one of them would.
        $fields = [$this->primaryKey() => ['type' => 'i']] + $this->resolveFields();
        foreach (ListQuery::filters($params, $fields) as $field => $values) {
            $any = [];
            foreach ($values as $value) {
                [$condition, $bindValue, $bindType] = $this->filterCondition($field, $fields[$field], $value);
                $any[] = $condition;
                $binds[] = $bindValue;
                $types .= $bindType;
            }
            $where[] = count($any) === 1 ? $any[0] : '(' . implode(' OR ', $any) . ')';
        }

        $search = ListQuery::searchPattern($params);
        if ($search !== null) {
            $condition = $this->listSearchCondition($search) ?? throw ListQuery::notSearchable();
            [$searchSql, $searchBinds, $searchTypes] = $condition;
            $where[] = $searchSql;
            array_push($binds, ...$searchBinds);
            $types .= $searchTypes;
        }

        return [$where, $binds, $types];
    }

    public function list(array $params): array
    {
        $library = $this->libraryResource();
        $with = $library === null ? [] : LibraryUsage::withOf($library, $params);
        $limit = QueryInt::param($params, 'limit', 50, 1, 500, 'rows per page');
        $offset = QueryInt::param($params, 'offset', 0, 0, PHP_INT_MAX, 'rows to skip');
        // Absent and '' are no cursor; anything else is decoded or refused.
        // This was !empty(), and empty('0') is true, so cursor=0 was no
        // cursor and answered page one, where every other malformed cursor
        // is a 422 — a pager handed it would restart instead of stopping.
        $cursor = $params['cursor'] ?? '';
        if ($cursor !== '') {
            $offset = $this->decodeOffsetCursor(is_string($cursor) ? $cursor : '');
        }
        $cursorTtl = QueryInt::param($params, 'cursor_ttl', 3600, 60, 86400, 'seconds the next_cursor stays valid');
        $updatedSince = QueryInt::param($params, 'updated_since', -1, 0, PHP_INT_MAX, 'a unix time');
        $deletedSince = QueryInt::param($params, 'deleted_since', -1, 0, PHP_INT_MAX, 'a unix time');
        $selectExpr = implode(', ', $this->selectColumns());

        [$where, $binds, $types] = $this->listConditions($params);
        $orderBy = ListQuery::orderBy($params, $this->listSortFields(), $this->primaryKey()) ?? $this->listOrderBy();

        // A time filter applies where the records keep that time, or it is
        // refused naming it. These probed the table with `SHOW COLUMNS FROM
        // t LIKE ?`, which no server prepares, so every updated_since or
        // deleted_since on a list was a 500 (measured live: GET
        // /campaigns?updated_since=<now>) -- and had the probe answered, the
        // Setup tables have none of the columns it looked for, so the
        // filter would have been dropped and every row answered as though
        // filtered. Which column holds the time is declared, not probed:
        // updatedAtColumn().
        if ($updatedSince >= 0) {
            $updatedColumn = $this->updatedAtColumn();
            if ($updatedColumn === null) {
                $entity = $this->changeEntityName();
                throw new ValidationException('updated_since cannot filter this list', [
                    'updated_since' => 'This list cannot be filtered by update time: its records keep none.'
                        . ($entity === null ? '' : ' GET /changes/' . $entity . '?updated_since=… (Admin, sync:read) lists the changes made through this API since then.'),
                ]);
            }
            $where[] = "$updatedColumn >= ?";
            $binds[] = $updatedSince;
            $types .= 'i';
        }
        if ($deletedSince >= 0) {
            $entity = $this->changeEntityName();
            throw new ValidationException('deleted_since cannot filter this list', [
                'deleted_since' => 'A list answers live records only, so it cannot be filtered by when one was removed.'
                    . ($entity === null ? '' : ' GET /changes/' . $entity . '?deleted_since=… (Admin, sync:read) lists the removals made through this API since then.'),
            ]);
        }

        // Everything the request names has been read and checked; a refused
        // list has changed nothing.
        $this->beforeListRead();

        $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $countSql = "SELECT COUNT(*) as total FROM {$this->tableName()} $whereClause";
        $total = 0;
        if ($types) {
            $stmt = $this->prepare($countSql);
            $this->bind($stmt, $types, ...$binds);
            $this->execute($stmt, 'Count query failed');
            $total = (int)$this->resultOf($stmt, 'Count query failed')->fetch_assoc()['total'];
            $stmt->close();
        } else {
            $result = $this->db->query($countSql);
            if (!$result) {
                throw new DatabaseException('Count query failed');
            }
            $total = (int)$result->fetch_assoc()['total'];
        }

        $sql = "SELECT $selectExpr FROM {$this->tableName()} $whereClause ORDER BY $orderBy LIMIT ? OFFSET ?";
        $binds[] = PageRows::fetchLimit($limit);
        $types .= 'i';
        $binds[] = $offset;
        $types .= 'i';

        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'List query failed');
        $result = $this->resultOf($stmt, 'List query failed');

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $this->withVersionMetadata($row);
        }
        $stmt->close();
        [$rows, $truncated] = PageRows::cut($rows, $limit);
        if ($library !== null) {
            $rows = (new LibraryUsage($this->db, $this->userId))->addTo($library, $this->primaryKey(), $rows, $with);
        }

        $nextCursor = null;
        $cursorExpiresAt = null;
        // The row past the page says whether one follows, as `truncated`
        // does; the count is a separate read and can disagree with it.
        if ($truncated) {
            $cursorExpiresAt = time() + $cursorTtl;
            $nextCursor = $this->encodeOffsetCursor($offset + $limit, $cursorExpiresAt);
        }

        return [
            'data' => $rows,
            'truncated' => $truncated,
            'pagination' => [
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'cursor' => $nextCursor,
                'cursor_expires_at' => $cursorExpiresAt,
            ],
        ];
    }

    public function get(int|string $id): array
    {
        $selectExpr = implode(', ', $this->selectColumns());
        $where = [$this->primaryKey() . ' = ?'];
        $binds = [$id];
        $types = is_int($id) ? 'i' : 's';

        if ($this->userIdColumn()) {
            $where[] = $this->userIdColumn() . ' = ?';
            $binds[] = $this->userId;
            $types .= 'i';
        }

        if ($this->deletedColumn()) {
            $where[] = $this->deletedColumn() . ' = 0';
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);
        $sql = "SELECT $selectExpr FROM {$this->tableName()} $whereClause LIMIT 1";
        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Query failed');
        // A failed get_result() is a database error, not "no such record":
        // read as one, an update or a delete would answer 404 for a row that
        // exists, and bulk-upsert would create a second copy of it.
        $row = $this->resultOf($stmt, 'Query failed')->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new NotFoundException();
        }

        $row = $this->withVersionMetadata($row);
        if (!headers_sent()) {
            header('ETag: ' . $row['etag']);
        }

        return ['data' => $row];
    }

    /**
     * What create() ($id null) or update() would store for this body: checked
     * as they check it, each value as its column holds it, nothing written.
     * What the write itself makes (an id, a token, a time) is not in it.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function planned(array $payload, int|string|null $id = null): array
    {
        $fields = $this->resolveFields();
        $current = $id === null ? null : (array) $this->get($id)['data'];
        $clean = $this->validatePayload($payload, $id === null, $current);
        $this->assertLinksOwned($clean, $current);
        $extras = $id === null ? $this->beforeCreate($clean) : $this->beforeUpdate($id, $clean);
        if ($clean === []) {
            throw new NothingToUpdateException('No valid fields to update');
        }
        $planned = [];
        foreach ($fields as $col => $def) {
            $made = ($def['readonly'] ?? false) && !in_array($col, $this->handledKeys(), true);
            if (array_key_exists($col, $extras) && !$made) {
                $planned[$col] = $extras[$col]['value'];
            } elseif (array_key_exists($col, $clean)) {
                $planned[$col] = $clean[$col];
            } elseif ($id === null && !$made && array_key_exists('default', $def)) {
                $planned[$col] = $def['default'];
            }
            if (isset($planned[$col], $def['scale'])) {
                $planned[$col] = round((float) $planned[$col], $def['scale']);
            }
        }

        return $planned;
    }

    /**
     * Every column a create's INSERT writes but the owner's, with its bind
     * type and value, once the links are checked. create() writes it and
     * createPreview() answers it.
     *
     * @param array<string, mixed> $clean validatePayload()'s output
     * @return array<string, array{type: string, value: mixed}>
     */
    private function columnsToCreate(array $clean): array
    {
        $this->assertLinksOwned($clean);
        $extras = $this->beforeCreate($clean);

        $columns = [];
        foreach ($this->resolveFields() as $col => $def) {
            if (($def['readonly'] ?? false) || array_key_exists($col, $extras)) {
                continue;
            }
            if (array_key_exists($col, $clean)) {
                $columns[$col] = ['type' => $def['type'], 'value' => $clean[$col]];
            } elseif (array_key_exists('default', $def)) {
                // NOT-NULL columns the client omitted get their declared default so the
                // INSERT does not fail under MySQL strict mode (the V3 API connection
                // does not disable strict mode the way the connect.php UI path does).
                $columns[$col] = ['type' => $def['type'], 'value' => $def['default']];
            }
        }

        return $columns + $extras;
    }

    /**
     * The record a create of $payload would write, checked as the create
     * checks it, with nothing written. It holds the resource's own fields;
     * the ids the write would give are not known.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    protected function createPreview(array $payload): array
    {
        $clean = $this->validatePayload($payload, requireRequired: true);
        $columns = $this->columnsToCreate($clean);

        return array_map(
            static fn (array $column): mixed => $column['value'],
            array_intersect_key($columns, $this->resolveFields())
        );
    }

    public function create(array $payload): array
    {
        $clean = $this->validatePayload($payload, requireRequired: true);
        $insert = $this->columnsToCreate($clean);
        $columns = array_keys($insert);
        $placeholders = array_fill(0, count($insert), '?');
        $binds = array_column($insert, 'value');
        $types = implode('', array_column($insert, 'type'));

        if ($this->userIdColumn()) {
            $columns[] = $this->userIdColumn();
            $placeholders[] = '?';
            $binds[] = $this->userId;
            $types .= 'i';
        }

        if (empty($columns)) {
            throw new ValidationException('No valid fields provided');
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->tableName(),
            implode(', ', $columns),
            implode(', ', $placeholders)
        );

        $insertId = $this->writeRow(null, $clean, function () use ($sql, $types, $binds): int {
            $stmt = $this->prepare($sql);
            $this->bind($stmt, $types, ...$binds);

            try {
                $this->execute($stmt, 'Insert failed');
            } catch (\mysqli_sql_exception $e) {
                $this->rethrowDuplicateKey($e, $stmt);
            }

            $insertId = $stmt->insert_id;
            $stmt->close();

            return $insertId;
        });

        // The row exists from here on. A failure past this point is not a
        // failed create, and must not be reported as one: the caller would
        // retry and make a second row. See WriteCommittedException.
        try {
            $this->afterCreate($insertId, $clean);
            $created = $this->get($insertId);
            $this->recordChange('create', (array)$created['data']);
        } catch (\Throwable $e) {
            throw new WriteCommittedException($this->changeEntityName() ?? 'record', $e);
        }

        return $created;
    }

    public function update(int|string $id, array $payload): array
    {
        $current = $this->get($id);
        $currentData = (array)$current['data'];
        $this->assertIfMatchSatisfied($currentData);
        $clean = $this->validatePayload($payload, current: $currentData);
        $this->assertLinksOwned($clean, $currentData);
        $extras = $this->beforeUpdate($id, $clean);

        $sets = [];
        $binds = [];
        $types = '';
        $fields = $this->resolveFields();

        foreach ($fields as $col => $def) {
            if ($def['readonly'] ?? false) {
                continue;
            }
            if (array_key_exists($col, $clean)) {
                $sets[] = "$col = ?";
                $binds[] = $clean[$col];
                $types .= $def['type'];
            }
        }

        // Reject before merging extras: a payload with no writable fields must
        // fail validation rather than silently bump hook columns like updated_at.
        if (empty($sets)) {
            throw new NothingToUpdateException('No valid fields to update');
        }

        foreach ($extras as $col => $info) {
            $sets[] = "$col = ?";
            $binds[] = $info['value'];
            $types .= $info['type'];
        }

        $binds[] = $id;
        $types .= is_int($id) ? 'i' : 's';

        $where = [$this->primaryKey() . ' = ?'];
        if ($this->userIdColumn()) {
            $where[] = $this->userIdColumn() . ' = ?';
            $binds[] = $this->userId;
            $types .= 'i';
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s',
            $this->tableName(),
            implode(', ', $sets),
            implode(' AND ', $where)
        );

        $this->writeRow($currentData, $clean, function () use ($sql, $types, $binds): void {
            $stmt = $this->prepare($sql);
            $this->bind($stmt, $types, ...$binds);

            try {
                $this->execute($stmt, 'Update failed');
            } catch (\mysqli_sql_exception $e) {
                $this->rethrowDuplicateKey($e, $stmt);
            }
            $stmt->close();
        });

        // As in create(): the write has landed, so a later failure must not
        // read as "the update did not happen".
        try {
            $updated = $this->get($id);
            $this->recordChange('update', (array)$updated['data']);
        } catch (\Throwable $e) {
            throw new WriteCommittedException($this->changeEntityName() ?? 'record', $e);
        }
        return $updated;
    }

    public function delete(int|string $id): void
    {
        $this->recordDeleted($this->deleteRecord($id));
    }

    /**
     * The delete itself: beforeDelete() and the row write, without the
     * change record. Returns the row as it was.
     *
     * Split from recordDeleted() so a controller that runs the delete inside
     * a transaction can record the change after the commit: recordChange()
     * inside the transaction would have its failure roll the delete back and
     * still be reported as WriteCommittedException — "the write landed,
     * never retry" — about a write that did not land (CLAUDE.md #13).
     *
     * @return array<string, mixed>
     */
    protected function deleteRecord(int|string $id): array
    {
        $existing = $this->get($id);
        $this->beforeDelete($id);

        $binds = [$id];
        $types = is_int($id) ? 'i' : 's';
        $where = [$this->primaryKey() . ' = ?'];

        if ($this->userIdColumn()) {
            $where[] = $this->userIdColumn() . ' = ?';
            $binds[] = $this->userId;
            $types .= 'i';
        }

        if ($this->deletedColumn()) {
            $sql = sprintf(
                'UPDATE %s SET %s = 1 WHERE %s',
                $this->tableName(),
                $this->deletedColumn(),
                implode(' AND ', $where)
            );
        } else {
            $sql = sprintf(
                'DELETE FROM %s WHERE %s',
                $this->tableName(),
                implode(' AND ', $where)
            );
        }

        $this->writeRow((array)$existing['data'], [], function () use ($sql, $types, $binds): void {
            $stmt = $this->prepare($sql);
            $this->bind($stmt, $types, ...$binds);

            $this->execute($stmt, 'Delete failed');
            $stmt->close();
        });

        return (array)$existing['data'];
    }

    /**
     * Record a delete that has landed. Call it only once the delete is
     * committed: a failure here is reported as WriteCommittedException, which
     * tells every retry seam the row is already gone.
     *
     * @param array<string, mixed> $deleted The row deleteRecord() returned.
     */
    protected function recordDeleted(array $deleted): void
    {
        try {
            $this->recordChange('delete', $deleted);
        } catch (\Throwable $e) {
            throw new WriteCommittedException($this->changeEntityName() ?? 'record', $e);
        }
    }

    /**
     * Run $write, which opens and commits a transaction of its own, with the
     * change records it makes held until it has returned. recordChange()
     * inside the transaction would have its failure roll the write back and
     * still be answered WriteCommittedException, "the write landed, never
     * retry", about a write that did not land (CLAUDE.md #13). Inside a
     * bulk-upsert chunk, which holds the records itself until its own
     * commit, $write just runs.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     * @throws WriteCommittedException when the write committed and a change record failed
     */
    protected function recordingChangesAfter(callable $write): mixed
    {
        if ($this->holdingChanges) {
            return $write();
        }
        $this->holdingChanges = true;
        $this->heldChanges = [];
        try {
            $result = $write();
            $held = $this->heldChanges;
        } finally {
            $this->holdingChanges = false;
            $this->heldChanges = [];
        }
        try {
            foreach ($held as [$operation, $record, $writer]) {
                $writer->writeChanges([[$operation, $record]]);
            }
        } catch (\Throwable $e) {
            throw new WriteCommittedException($this->changeEntityName() ?? 'record', $e);
        }

        return $result;
    }

    /**
     * Run $write in one transaction of its own: all of it is stored, or none
     * is. Change records are written after the commit. A step that failed
     * after its row was written says "the write landed"
     * (WriteCommittedException); here the row was rolled back with it, so
     * the failure is answered as itself. When the rollback failed too, what
     * is stored is not known, and that is the answer (CLAUDE.md #13, #34).
     * $parts are the other controllers $write writes through: their change
     * records wait for the same commit, in the order the writes were made.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    protected function allOrNothing(callable $write, self ...$parts): mixed
    {
        $conn = new Connection($this->db);

        return $this->recordingChangesAfter(function () use ($conn, $write, $parts): mixed {
            foreach ($parts as $part) {
                $part->partOf = $this;
            }
            try {
                return $conn->transaction($write);
            } catch (\Throwable $e) {
                if ($conn->rollbackFailed()) {
                    throw new WriteCommittedException($this->changeEntityName() ?? 'record', $e, 'The database did not confirm '
                        . 'whether this write was stored. Look the record up before sending it again: if it was stored, a retry '
                        . 'will create a second one.');
                }
                throw $e instanceof WriteCommittedException ? ($e->getPrevious() ?? $e) : $e;
            } finally {
                foreach ($parts as $part) {
                    $part->partOf = null;
                }
            }
        });
    }

    /** Whether another controller's transaction is open around this one's writes (allOrNothing()). */
    protected function isPartOfAnotherWrite(): bool
    {
        return $this->partOf !== null;
    }

    /**
     * Read-only preview of delete(): the record that would be removed,
     * without removing it. Backs `?dry_run=1` on DELETE routes. Controllers
     * whose deletes cascade override this to report the cascade too.
     */
    public function deletePreview(int|string $id): array
    {
        $existing = $this->get($id);
        return ['data' => [
            'dry_run' => true,
            'action' => 'delete',
            'resource' => $this->changeEntityName() ?? $this->tableName(),
            'mode' => $this->deletedColumn() !== null ? 'soft' : 'hard',
            'record' => $existing['data'],
            'cascade' => [],
        ] + $this->inUseBy((int) $id)];
    }

    /**
     * Where one of the account's Library records is used: GET
     * /<resource>/{id}/uses. A record that is not the account's is a 404,
     * as its GET is.
     */
    public function uses(int $id): array
    {
        $library = $this->libraryResource() ?? throw new \LogicException(static::class . ' is no Library resource');
        $this->get($id);
        $uses = (new LibraryUsage($this->db, $this->userId))->named($library, $id);
        $total = 0;
        foreach ($uses as $kind) {
            $total += $kind['count'];
        }

        return ['data' => ['resource' => $library, 'id' => $id, 'total' => $total, 'uses' => $uses]];
    }

    /**
     * A Library record's delete preview names what still points at it: a
     * soft delete takes it out of the Library and leaves those pointing.
     *
     * @return array{}|array{in_use_by: array<string, mixed>}
     */
    private function inUseBy(int $id): array
    {
        $library = $this->libraryResource();
        if ($library === null) {
            return [];
        }

        return ['in_use_by' => (new LibraryUsage($this->db, $this->userId))->named($library, $id)];
    }

    public function bulkUpsert(array $payload): array
    {
        $idempotencyKey = trim((string)(\Api\V3\RequestContext::header('idempotency-key') ?? ''));
        if ($idempotencyKey === '') {
            throw new ValidationException('Idempotency-Key header is required', ['idempotency_key' => 'Missing Idempotency-Key header']);
        }

        // The body is a list of rows, or {"rows": [...]}: an object with any
        // other key is not a bulk body (a typo'd `rows` used to be read as a
        // batch of one row per key).
        if (!array_is_list($payload)) {
            PayloadKeys::refuseUnknown($payload, ['rows'], 'a bulk-upsert body ({"rows": [...]}, or the list of rows itself)');
        }
        $rows = $payload['rows'] ?? $payload;
        if (!is_array($rows)) {
            throw new ValidationException('rows must be an array', ['rows' => 'Expected array']);
        }
        $maxRows = $this->maxBulkRows();
        if (count($rows) > $maxRows) {
            throw new ValidationException('rows exceeds max size', ['rows' => "Maximum {$maxRows} rows per request"]);
        }

        // The target table and the rows are a fingerprint recorded beside
        // the response, not part of the scope: with them in the scope a key
        // reused for a changed batch (or a different table) reads a
        // different file, finds nothing, and re-applies the whole batch —
        // the duplicate the key was sent to prevent.
        $requestHash = ServerStateStore::idempotencyFingerprint('bulk-upsert:' . $this->tableName(), ['rows' => $rows]);
        $scope = ServerStateStore::idempotencyScopeForUser($this->userId);
        $store = $this->stateStore();
        $replay = IdempotentCreate::claimOrReplay(
            $store,
            $scope,
            $idempotencyKey,
            $requestHash,
            'This Idempotency-Key was already used for a different request. Resend the original '
            . 'rows to this same endpoint to replay the recorded response, or send a new '
            . 'Idempotency-Key for a different batch.',
            'A previous bulk-upsert with this Idempotency-Key did not finish, so which of its rows are '
            . 'stored is unknown and this key can be neither replayed nor reused. Read the records, then '
            . 'send the rows that are missing under a new Idempotency-Key.'
        );
        if ($replay !== null) {
            return $replay;
        }

        $mayStand = false;
        try {
            $response = $this->upsertRows($rows, max(1, min(100, $maxRows)), $mayStand);
            $store->putIdempotent($scope, $idempotencyKey, $response, $requestHash);
        } catch (\Throwable $e) {
            if (!$mayStand) {
                $store->releaseIdempotent($scope, $idempotencyKey);
                throw $e;
            }
            try {
                $store->markIdempotentIndeterminate($scope, $idempotencyKey);
            } catch (\Throwable $unmarked) {
                // The claim stands unmarked, and reads as unfinished once it ages out.
                self::logBulkFailure('key not marked spent', $unmarked);
            }
            throw new WriteCommittedException(
                $this->changeEntityName() ?? 'record',
                $e,
                'Rows of this bulk-upsert were stored, but its answer could not be recorded under its '
                . 'Idempotency-Key. Read the records, then send the rows that are missing under a new '
                . 'Idempotency-Key.'
            );
        }
        foreach (['created' => 'created', 'updated' => 'updated', 'skipped' => 'skipped', 'errors' => 'error'] as $metric => $status) {
            $store->incrementMetric('bulk_upsert_' . $metric, $response['summary'][$status]);
        }

        return $response;
    }

    /**
     * bulkUpsert()'s rows, written a chunk at a time: its answer, or a throw
     * when nothing was stored.
     *
     * @param array<int|string, mixed> $rows
     * @param int<1, max> $chunkSize
     * @param bool $mayStand set once a chunk has stored a row, or may have
     * @return array{data: list<array<string, mixed>>, summary: array<string, int>, idempotent_replay: false}
     */
    private function upsertRows(array $rows, int $chunkSize, bool &$mayStand): array
    {
        $results = [];
        $summary = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'error' => 0, 'retryable' => 0, 'unconfirmed' => 0];
        // Once a chunk has stored a row, every row is answered and the answer
        // recorded under the key, whatever fails after: a 500 would not say
        // which rows are stored.
        $stoppedBecause = null;
        foreach (array_chunk($rows, $chunkSize, true) as $chunk) {
            if ($stoppedBecause !== null) {
                $answers = self::notStoredResults($chunk, 'It was not attempted, because ' . $stoppedBecause . '.');
            } else {
                try {
                    [$answers, $outcome] = $this->upsertChunk($chunk);
                } catch (\Throwable $e) {
                    if (!$mayStand) {
                        throw $e;
                    }
                    self::logBulkFailure('chunk rolled back', $e);
                    $answers = self::notStoredResults(
                        $chunk,
                        'The database failed while the rows written with it were stored, and they were rolled back.'
                    );
                    $outcome = 'failed';
                }
                // A chunk that stored nothing (deadlocked, or every row
                // skipped or refused) leaves nothing to stand, and every other
                // outcome stops the chunks after it.
                $mayStand = $mayStand || $outcome === 'stored' || $outcome === 'unconfirmed';
                $stoppedBecause = match ($outcome) {
                    'lock_wait' => 'rows before it waited out the server\'s lock wait timeout',
                    'unconfirmed' => 'the database did not confirm that rows before it were stored',
                    'failed' => 'the database failed while rows before it were stored',
                    default => null,
                };
            }
            foreach ($answers as $result) {
                $summary[$result['status']]++;
                if ($result['retryable'] ?? false) {
                    $summary['retryable']++;
                }
                if ($result['unconfirmed'] ?? false) {
                    $summary['unconfirmed']++;
                }
                $results[] = $result;
            }
        }

        return [
            'data' => $results,
            'summary' => $summary,
            'idempotent_replay' => false,
        ];
    }

    /**
     * One chunk of a bulk-upsert, in a transaction of its own: each of its
     * rows' answers, and how the chunk ended.
     *
     * - `stored`: the rows' own answers, at least one of them a row written.
     * - `nothing_stored`: the same, every row skipped or refused.
     * - `deadlocked`: a deadlock is the transaction's, not the row's (it
     *   rolls the whole of it back on the server), so the chunk was run
     *   again from nothing, up to BULK_DEADLOCK_RETRIES more times, and then
     *   every row of it is answered not stored, `retryable`.
     * - `lock_wait`: a lock wait timeout, answered the same way at once.
     * - `unconfirmed`: the rows ran, and then the commit, or a savepoint or
     *   rollback the server should have kept, failed. What the transaction
     *   holds is not known, so every row it wrote, or every row when which
     *   is not known, is answered `unconfirmed`, never `retryable`: sent
     *   again, a create stored already would be stored twice. A row skipped
     *   or refused keeps its answer, since its savepoint undid it whatever
     *   the commit did.
     *
     * Anything else (the transaction could not begin) is thrown, with
     * nothing of the chunk written.
     *
     * @param array<int|string, mixed> $chunk
     * @return array{list<array<string, mixed>>, 'stored'|'nothing_stored'|'deadlocked'|'lock_wait'|'unconfirmed'}
     */
    private function upsertChunk(array $chunk): array
    {
        $conn = new Connection($this->db);
        for ($attempt = 1;; $attempt++) {
            $this->holdingChanges = true;
            $ran = false;
            $answered = null;
            try {
                [$results, $changes] = $conn->transaction(function () use ($chunk, &$ran, &$answered): array {
                    $ran = true;
                    $rows = $this->upsertChunkRows($chunk);
                    $answered = $rows[0];

                    return $rows;
                });
            } catch (\Throwable $e) {
                if ($conn->rollbackFailed()) {
                    self::logBulkFailure('chunk unconfirmed', $e);

                    return [self::unconfirmedResults($chunk, $answered), 'unconfirmed'];
                }
                if (Connection::isRunAgainError($e)) {
                    if ($attempt <= self::BULK_DEADLOCK_RETRIES) {
                        continue;
                    }

                    return [self::notStoredResults($chunk, sprintf(
                        'A deadlock with another write, or a change to a table, rolled back the rows written with it,'
                            . ' on each of %d attempts.',
                        $attempt
                    )), 'deadlocked'];
                }
                if (Connection::isMysqlError($e, 1205, 'Lock wait timeout')) {
                    return [self::notStoredResults(
                        $chunk,
                        'Another write held a lock it waited for until the server\'s lock wait timeout, and the rows'
                            . ' written with it were rolled back.'
                    ), 'lock_wait'];
                }
                if (!$ran) {
                    throw $e;
                }
                self::logBulkFailure('chunk unconfirmed', $e);

                return [self::unconfirmedResults($chunk, $answered), 'unconfirmed'];
            } finally {
                $this->holdingChanges = false;
                $this->heldChanges = [];
            }

            $outcome = array_filter($results, self::wroteItsRow(...)) !== [] ? 'stored' : 'nothing_stored';

            return [$this->recordChunkChanges($results, $changes), $outcome];
        }
    }

    /**
     * One attempt at a chunk's rows, inside its transaction: each row's
     * answer, and the change records of the rows written, by answer position.
     *
     * @param array<int|string, mixed> $chunk
     * @return array{list<array<string, mixed>>, list<array{int, string, array<string, mixed>}>}
     */
    private function upsertChunkRows(array $chunk): array
    {
        $conn = new Connection($this->db);
        $results = [];
        $changes = [];
        foreach ($chunk as $index => $row) {
            if (!is_array($row)) {
                $results[] = ['index' => $index, 'status' => 'error', 'message' => 'Row must be an object'];
                continue;
            }
            if ($row === []) {
                $results[] = ['index' => $index, 'status' => 'skipped', 'message' => 'Row is empty'];
                continue;
            }

            $this->heldChanges = [];
            try {
                // A row that throws is undone alone: an insert whose
                // afterCreate() or read-back failed would otherwise commit
                // with the chunk while the row was answered an error.
                $results[] = $conn->withSavepoint(fn (): array => $this->upsertRow($index, $row));
            } catch (\Throwable $e) {
                if (Connection::isRetryableLockError($e) || $conn->isRollbackOnly()) {
                    throw $e;
                }
                // Undone to its savepoint, and the change records it held with it.
                $results[] = self::failedRow($index, $e);
                continue;
            }
            foreach ($this->heldChanges as [$operation, $record]) {
                $changes[] = [array_key_last($results), $operation, $record];
            }
        }
        $this->heldChanges = [];

        return [$results, $changes];
    }

    /**
     * One bulk-upsert row, written: its answer, or a throw.
     *
     * @param array<mixed> $row
     * @return array<string, mixed>
     */
    private function upsertRow(int|string $index, array $row): array
    {
        $primaryKey = $this->primaryKey();
        $named = static fn (string $key): bool => isset($row[$key]) && $row[$key] !== '';
        if ($named($primaryKey) && $named('id') && !PayloadKeys::same($row[$primaryKey], $row['id'])) {
            $message = "$primaryKey and id name different records: send one";

            return ['index' => $index, 'status' => 'error', 'message' => $message];
        }
        $id = $named($primaryKey) ? $row[$primaryKey] : ($named('id') ? $row['id'] : null);
        // `id` is this endpoint's lookup key, not a field of the record: it
        // is read here and goes no further. An empty primary key is "no id",
        // as it always was.
        $fields = $row;
        unset($fields['id']);
        if (!$named($primaryKey)) {
            unset($fields[$primaryKey]);
        }
        if ($id !== null) {
            // Strictly validate the ID instead of passing it through as a
            // string: binding "12abc" as 's' against an integer PK would let
            // MySQL coerce it to 12 and silently overwrite the wrong row.
            if (is_int($id)) {
                // Already an integer.
            } elseif (is_string($id) && ctype_digit(trim($id))) {
                $id = (int)trim($id);
            } elseif (is_float($id) && $id === (float)(int)$id) {
                $id = (int)$id;
            } else {
                return ['index' => $index, 'status' => 'error', 'message' => 'Invalid primary key value'];
            }
            if ($named($primaryKey)) {
                // The key as it was read (" 12 " is row 12), so update()
                // compares the record's own id.
                $fields[$primaryKey] = $id;
            }
            $exists = true;
            try {
                $this->get($id);
            } catch (NotFoundException) {
                $exists = false;
            }
            if ($exists) {
                // The row goes through update() whole, so a field it does
                // not write is refused here as on a PUT; a row with nothing
                // to change (only its id, or read-only values the record
                // holds) is skipped.
                try {
                    $updated = $this->update($id, $fields);
                } catch (NothingToUpdateException) {
                    return ['index' => $index, 'status' => 'skipped', 'message' => 'No mutable fields provided'];
                }

                return ['index' => $index, 'status' => 'updated', 'data' => $updated['data']];
            }
            // An id that names none of this account's records is the lookup
            // key of a create, not a field of it: the row is created with an
            // id of its own, which the result carries.
            unset($fields[$primaryKey]);
        }

        $created = $this->create($fields);

        return ['index' => $index, 'status' => 'created', 'data' => $created['data']];
    }

    /**
     * The answer for a row that threw, which its savepoint undid. Nothing in
     * the chunk has committed, so a WriteCommittedException ("the write
     * landed") is answered as the failure that caused it: in its own words
     * when they are the client's to read (a 4xx), and otherwise in the log,
     * since the message reaches the client verbatim.
     *
     * @return array<string, mixed>
     */
    private static function failedRow(int|string $index, \Throwable $e): array
    {
        $message = $e->getMessage();
        if ($e instanceof WriteCommittedException) {
            $cause = $e->getPrevious();
            $told = $cause instanceof HttpException && $cause->getHttpStatus() < 500;
            if (!$told && $cause !== null) {
                self::logBulkFailure('row ' . $index . ' undone', $cause);
            }
            $message = 'Not stored: a step after the write failed'
                . ($told ? ' (' . $cause->getMessage() . ')' : ' (the server log has the cause)')
                . ', so the write was undone';
            $e = $cause ?? $e;
        }
        $failed = ['index' => $index, 'status' => 'error', 'message' => $message];
        // "Validation failed" alone does not say which field.
        if ($e instanceof ValidationException && $e->getFieldErrors() !== []) {
            $failed['field_errors'] = $e->getFieldErrors();
        }

        return $failed;
    }

    /**
     * Every row of a chunk nothing of which was stored, for a reason that is
     * not the row's own: each may be sent again as it is.
     *
     * @param array<int|string, mixed> $chunk
     * @return list<array<string, mixed>>
     */
    private static function notStoredResults(array $chunk, string $why): array
    {
        $message = 'Not stored: ' . $why . ' Send it again under a new Idempotency-Key: this one replays this answer.';
        $results = [];
        foreach (array_keys($chunk) as $index) {
            $results[] = ['index' => $index, 'status' => 'error', 'message' => $message, 'retryable' => true];
        }

        return $results;
    }

    /** @param array<string, mixed> $answer */
    private static function wroteItsRow(array $answer): bool
    {
        return $answer['status'] === 'created' || $answer['status'] === 'updated';
    }

    /**
     * The rows of a chunk whose transaction may or may not have committed:
     * each row it wrote, by its answer, or every row when the rows' answers
     * are not known (they did not all run), is unconfirmed.
     *
     * @param array<int|string, mixed> $chunk
     * @param list<array<string, mixed>>|null $answered
     * @return list<array<string, mixed>>
     */
    private static function unconfirmedResults(array $chunk, ?array $answered): array
    {
        $message = 'Unconfirmed: the database did not confirm whether this row, and the rows written with it, were'
            . ' stored. Look it up before sending it again: if it was stored, sending it again would store it twice.';
        $unconfirmed = static fn (int|string $index): array
            => ['index' => $index, 'status' => 'error', 'message' => $message, 'unconfirmed' => true];
        if ($answered === null) {
            return array_map($unconfirmed, array_keys($chunk));
        }

        return array_map(
            static fn (array $answer): array => self::wroteItsRow($answer) ? $unconfirmed($answer['index']) : $answer,
            $answered
        );
    }

    /** The server's record of a bulk-upsert failure, its values taken out where the logger can. */
    private static function logBulkFailure(string $what, \Throwable $e): void
    {
        error_log(\function_exists('p202UncaughtLogLine') && \function_exists('p202FailedQueryMessage')
            ? p202UncaughtLogLine('bulk-upsert ' . $what, $e)
            : 'p202: bulk-upsert ' . $what . ': ' . $e::class);
    }

    /**
     * Write the change records of a chunk that has committed. One that
     * cannot be written leaves its row stored and the change feed without
     * it: the row is answered as create() and update() answer that, an
     * error saying the record exists (WriteCommittedException).
     *
     * @param list<array<string, mixed>> $results
     * @param list<array{int, string, array<string, mixed>}> $changes
     * @return list<array<string, mixed>>
     */
    private function recordChunkChanges(array $results, array $changes): array
    {
        try {
            $this->writeChanges(array_map(static fn (array $change): array => [$change[1], $change[2]], $changes));

            return $results;
        } catch (\Throwable) {
            // None of them was written. One at a time instead, so that a
            // record the feed cannot hold is its own row's error alone.
        }
        foreach ($changes as [$position, $operation, $record]) {
            try {
                $this->writeChanges([[$operation, $record]]);
            } catch (\Throwable $e) {
                $index = $results[$position]['index'];
                error_log('p202: bulk-upsert row ' . $index . ' was stored, but its change record was not: '
                    . $e->getMessage());
                $results[$position] = [
                    'index' => $index,
                    'status' => 'error',
                    'message' => (new WriteCommittedException($this->changeEntityName() ?? 'record', $e))->getMessage(),
                ];
            }
        }

        return $results;
    }

    // ─── Helpers ─────────────────────────────────────────────────────

    protected function stateStore(): ServerStateStore
    {
        if ($this->stateStore === null) {
            $this->stateStore = ServerStateStore::forInstall($this->db);
        }
        return $this->stateStore;
    }

    protected function withVersionMetadata(array $row): array
    {
        $row = $this->numericDecimals($row);
        $version = $this->computeVersionHash($row);
        $row['version'] = $version;
        $row['etag'] = '"' . $version . '"';
        return $row;
    }

    /**
     * A record's DECIMAL fields as numbers. mysqli hands DECIMAL back as a
     * string, so a campaign's payout read "1.50" and a tracker's CPC
     * "0.00000" beside integer ids that were numbers. The version is hashed
     * over this form, the one every caller sees and sends back.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function numericDecimals(array $row): array
    {
        foreach ($this->resolveFields() as $col => $def) {
            if (($def['type'] ?? '') === 'd' && isset($row[$col]) && is_string($row[$col]) && is_numeric($row[$col])) {
                $row[$col] = (float) $row[$col];
            }
        }

        return $row;
    }

    protected function computeVersionHash(array $row): string
    {
        unset($row['version'], $row['etag']);
        ksort($row);
        // A stored string that is not UTF-8 is substituted, so the hash is the
        // same on every read: a failed encode used to hash the clock, a new
        // version per read, and every If-Match on that record was a 409.
        $json = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new \RuntimeException('Could not compute the record version: ' . json_last_error_msg());
        }
        return sha1($json);
    }

    protected function assertIfMatchSatisfied(array $currentRow): void
    {
        $ifMatch = trim((string)(\Api\V3\RequestContext::header('if-match') ?? ''));
        if ($ifMatch === '' || $ifMatch === '*') {
            return;
        }

        $expected = trim($ifMatch);
        if (str_starts_with($expected, 'W/')) {
            $expected = substr($expected, 2);
        }
        $expected = trim($expected, '" ');

        $currentVersion = $this->computeVersionHash($currentRow);
        if ($expected !== $currentVersion) {
            $this->stateStore()->incrementMetric('conflicts', 1);
            throw (new ConflictException(
                'Version mismatch',
                [
                    'expected_version' => $expected,
                    'current_version' => $currentVersion,
                    'diff_hint' => 'Re-fetch resource and retry update with latest ETag.',
                ]
            ))->coded(ErrorCode::VERSION_CONFLICT);
        }
    }

    protected function encodeOffsetCursor(int $offset, int $expiresAt): string
    {
        $json = json_encode(['offset' => $offset, 'expires_at' => $expiresAt], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new ValidationException('Failed to encode cursor');
        }
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * Runs after list() has read and checked every parameter and before its
     * first query: the place for work a read needs done first (a repair)
     * that a refused request must not do.
     */
    protected function beforeListRead(): void
    {
    }

    protected function decodeOffsetCursor(string $cursor): int
    {
        $payload = strtr($cursor, '-_', '+/');
        $padLen = strlen($payload) % 4;
        if ($padLen !== 0) {
            $payload .= str_repeat('=', 4 - $padLen);
        }

        $raw = base64_decode($payload, true);
        if ($raw === false) {
            throw new ValidationException('Invalid cursor', ['cursor' => 'Malformed cursor']);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new ValidationException('Invalid cursor', ['cursor' => 'Malformed cursor']);
        }
        if (!empty($decoded['expires_at']) && (int)$decoded['expires_at'] < time()) {
            throw new ValidationException('Cursor expired', ['cursor' => 'Cursor has expired']);
        }

        return max(0, (int)($decoded['offset'] ?? 0));
    }

    /**
     * The column holding the unix time a record was last written, which a
     * list's `updated_since` filters on; null when the records keep none,
     * and the filter is then refused. Declared by the resource (the schema
     * names it), never probed: none of the Setup tables has one, and
     * forecast events keep `updated_at`.
     */
    protected function updatedAtColumn(): ?string
    {
        return null;
    }

    protected function recordChange(string $operation, array $record): void
    {
        $holder = $this->partOf ?? $this;
        if ($holder->holdingChanges) {
            $holder->heldChanges[] = [$operation, $record, $this];
            return;
        }
        $this->writeChanges([[$operation, $record]]);
    }

    /** @param list<array{string, array<string, mixed>}> $changes each an operation and its record */
    private function writeChanges(array $changes): void
    {
        if ($changes === []) {
            return;
        }
        // Landing Page Optimizer (segments-v2 G10): create/update/delete of
        // a synced dictionary through the v3 API changes the dimension
        // snapshot exactly like the setup-page save/delete paths, so flag
        // the user's snapshot dirty for the hourly push. This is the shared
        // post-mutation choke point (create(), update(), delete(), and
        // bulkUpsert() via create/update all land here). markDirty is
        // DB-only and never fatal, so API responses cannot break on pairing
        // problems or pre-upgrade schemas.
        if (in_array($this->tableName(), self::LPO_SYNCED_DICTIONARIES, true)) {
            \Prosper202\Lpo\DimensionSync::markDirty($this->db, $this->userId);
        }

        $entity = $this->changeEntityName();
        if ($entity === null) {
            return;
        }
        $this->stateStore()->recordChanges($entity, $changes, $this->userId);
    }

    protected function changeEntityName(): ?string
    {
        $map = [
            '202_aff_networks' => 'aff-networks',
            '202_ppc_networks' => 'ppc-networks',
            '202_ppc_accounts' => 'ppc-accounts',
            '202_aff_campaigns' => 'campaigns',
            '202_landing_pages' => 'landing-pages',
            '202_text_ads' => 'text-ads',
            '202_trackers' => 'trackers',
        ];
        return $map[$this->tableName()] ?? null;
    }

}
