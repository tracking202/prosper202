<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\HttpException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\NothingToUpdateException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ListQuery;
use Api\V3\Support\StatementHelpers;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Http\PrivacySetting;
use Prosper202\Http\PrivacyRules;
use Prosper202\Integrations\AccountSecret;
use Prosper202\Integrations\Registry;
use Prosper202\Integrations\SecretStorage;
use Prosper202\Report\AccountZone;
use Prosper202\User\ApiKeyStore;
use Prosper202\User\CurrencyChange;
use Prosper202\User\ExchangeRates;
use Prosper202\User\PreferenceRules;
use Prosper202\User\RevokedKeys;
use Prosper202\User\ServedPreferences;
use Prosper202\Security\IntegrationSecretStore;

class UsersController
{
    use StatementHelpers;

    /**
     * The currency column's own default, and the fallback for anything
     * unusable. See normalizeCurrency() below.
     */
    public const DEFAULT_CURRENCY = 'USD';

    /**
     * Every currency an account may be set to — the list
     * 202-account/account.php offers, which is the only thing that makes a
     * stored value legitimate.
     *
     * Kept apart from CURRENCY_SYMBOLS below, because "is this a currency this
     * install supports" and "do we have a glyph for it" are different
     * questions. Collapsing them into one broke six real currencies: AUD, CAD,
     * HKD, MXN, NZD and SGD are all selectable on the settings page and none
     * has a symbol here, so validating against the symbol table rewrote a
     * legitimate stored preference to USD, tagged conversion-ledger writes
     * USD, and made the v3 preferences endpoint reject a currency its own
     * settings page offers.
     *
     * tests/User/AccountCurrencyTest.php holds this against the options in
     * account.php, so the two cannot drift.
     *
     * @var list<string>
     */
    public const SUPPORTED_CURRENCIES = [
        'AUD', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD',
        'HUF', 'ILS', 'INR', 'JPY', 'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN',
        'RUB', 'SEK', 'SGD', 'THB', 'TRY', 'TWD', 'USD',
    ];

    /**
     * The subset of those that render as a symbol, and which symbol.
     *
     * dollar_format() in 202-config/functions-tracking202.php reads this and
     * falls back to printing the CODE for a currency that is not here —
     * "AUD10.00" rather than a glyph, which is a fine rendering for a real
     * currency and the behaviour those six have always had. What that fallback
     * must never be reached with is a value that is not a currency at all,
     * which is what normalizeCurrency() and the preferences endpoint are for.
     *
     * A leading empty string means the symbol follows the amount instead.
     *
     * @var array<string, array{0: string, 1: string}> code => [before, after]
     */
    public const CURRENCY_SYMBOLS = [
        'USD' => ['$', ''],
        'BRL' => ['R$', ''],
        'CZK' => ['', 'Kč'],
        'DKK' => ['kr.', ''],
        'EUR' => ['€', ''],
        'HUF' => ['', 'Ft'],
        'ILS' => ['₪', ''],
        'JPY' => ['¥', ''],
        'MYR' => ['RM', ''],
        'NOK' => ['kr', ''],
        'PHP' => ['₱', ''],
        'PLN' => ['zł', ''],
        'GBP' => ['£', ''],
        'SEK' => ['kr', ''],
        'CHF' => ['SFr.', ''],
        'TWD' => ['NT$', ''],
        'THB' => ['฿', ''],
        'TRY' => ['', '₺'],
        'CNY' => ['¥', ''],
        'INR' => ['₹', ''],
        'RUB' => ['₽', ''],
    ];

    public function __construct(private readonly \mysqli $db)
    {
    }

    /** What the user list may be filtered by, as Controller::list() reads filters. */
    private const array LIST_FIELDS = [
        'user_id'       => ['type' => 'i'],
        'user_name'     => ['type' => 's'],
        'user_email'    => ['type' => 's'],
        'user_timezone' => ['type' => 's'],
        'user_active'   => ['type' => 'i'],
    ];

    /** What `sort=` may name, each its own column. */
    private const array LIST_SORTS = [
        'user_id' => 'user_id', 'user_name' => 'user_name', 'user_fname' => 'user_fname',
        'user_lname' => 'user_lname', 'user_email' => 'user_email', 'user_time_register' => 'user_time_register',
    ];

    /**
     * Every user, or those the request narrows to: `filter[...]`, `q`
     * (the user name, first or last name or email contains it), and
     * `sort` / `sort_dir`.
     *
     * @param array<string, mixed> $params
     */
    public function list(array $params = []): array
    {
        $where = ['user_deleted = 0'];
        $binds = [];
        $types = '';
        foreach (ListQuery::filters($params, self::LIST_FIELDS) as $field => $values) {
            [$sql, $filterBinds, $filterTypes] = ListQuery::anyOf($field, $values, self::LIST_FIELDS[$field]['type']);
            $where[] = $sql;
            array_push($binds, ...$filterBinds);
            $types .= $filterTypes;
        }
        $search = ListQuery::searchPattern($params);
        if ($search !== null) {
            [$sql, $searchBinds, $searchTypes] = ListQuery::searchCondition(
                ['user_name', 'user_fname', 'user_lname', 'user_email'],
                $search
            );
            $where[] = $sql;
            array_push($binds, ...$searchBinds);
            $types .= $searchTypes;
        }
        $orderBy = ListQuery::orderBy($params, self::LIST_SORTS, 'user_id') ?? 'user_id ASC';

        $stmt = $this->prepare(
            'SELECT user_id, user_fname, user_lname, user_name, user_email, user_timezone, user_active, user_deleted, user_time_register,
                user_public_publisher_id
            FROM 202_users WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderBy
        );
        if ($types !== '') {
            $this->bind($stmt, $types, ...$binds);
        }
        $this->execute($stmt, 'List query failed');
        $result = $this->resultOf($stmt, 'List query failed');
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return ['data' => $rows];
    }

    public function get(int $id): array
    {
        $stmt = $this->prepare(
            'SELECT user_id, user_fname, user_lname, user_name, user_email, user_timezone, user_active, user_deleted, user_time_register,
                user_public_publisher_id
            FROM 202_users WHERE user_id = ? AND user_deleted = 0 LIMIT 1'
        );
        $this->bind($stmt, 'i', $id);
        $this->execute($stmt, 'Query failed');
        $row = $this->resultOf($stmt, 'Query failed')->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new NotFoundException('User not found');
        }

        $stmt = $this->prepare('SELECT r.role_id, r.role_name FROM 202_user_role ur INNER JOIN 202_roles r ON ur.role_id = r.role_id WHERE ur.user_id = ?');
        $this->bind($stmt, 'i', $id);
        $this->execute($stmt, 'Roles query failed');
        $roles = [];
        $result = $this->resultOf($stmt, 'Roles query failed');
        while ($r = $result->fetch_assoc()) {
            $roles[] = $r;
        }
        $stmt->close();

        $row['roles'] = $roles;
        return ['data' => $row];
    }

    /** The profile fields a create or an update writes (profileFields()). */
    private const PROFILE_FIELDS = ['user_name', 'user_email', 'user_fname', 'user_lname', 'user_timezone', 'user_active'];

    /** What GET /users/{id} answers that no write here sets. */
    private const READ_ONLY = ['user_id', 'user_deleted', 'user_time_register', 'user_public_publisher_id', 'roles'];

    public function create(array $payload): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, [...self::PROFILE_FIELDS, 'user_pass'], 'a user');
        $password = $payload['user_pass'] ?? '';

        $errors = [];
        foreach (['user_name', 'user_email'] as $required) {
            if (!isset($payload[$required]) || (is_string($payload[$required]) && trim($payload[$required]) === '')) {
                $errors[$required] = 'Required';
            }
        }
        if (!is_string($password) || $password === '') {
            $errors['user_pass'] = 'Required';
        } elseif (strlen($password) < self::PASSWORD_MIN || strlen($password) > self::PASSWORD_MAX) {
            $errors['user_pass'] = 'Must be between ' . self::PASSWORD_MIN . ' and ' . self::PASSWORD_MAX . ' characters';
        }
        if ($errors) {
            throw new ValidationException('Validation failed', $errors);
        }
        // The same rules as an update; the name and email are no account's yet.
        $fields = $this->profileFields(array_intersect_key($payload, array_flip(self::PROFILE_FIELDS)), null);

        $hashedPass = \hash_user_pass($password);

        $username = (string) $fields['user_name'][1];
        $email = (string) $fields['user_email'][1];
        $fname = (string) ($fields['user_fname'][1] ?? '');
        $lname = (string) ($fields['user_lname'][1] ?? '');
        $tz = (string) ($fields['user_timezone'][1] ?? 'UTC');
        $now = time();
        $active = (int) ($fields['user_active'][1] ?? 1);

        // user_dash_email, install_hash and user_hash are NOT NULL with no default; the
        // V3 connection runs under MySQL strict mode, so they must be supplied explicitly.
        // install_hash is an install-wide value (mirrors the UI, which copies it from user 1).
        $installHash = '';
        $hashStmt = $this->prepare('SELECT install_hash FROM 202_users WHERE user_id = 1 LIMIT 1');
        $this->execute($hashStmt, 'Lookup failed');
        $hashRow = $this->resultOf($hashStmt, 'Lookup failed')->fetch_assoc();
        $hashStmt->close();
        if ($hashRow && isset($hashRow['install_hash'])) {
            $installHash = (string) $hashRow['install_hash'];
        }

        // The id a publisher link carries as t202pubid, as User management
        // gives every user it adds: without one a Publisher cannot be put on a link.
        $publisherId = bin2hex(random_bytes(5));

        $newId = $this->transaction(function () use ($fname, $lname, $username, $hashedPass, $email, $tz, $now, $active, $installHash, $publisherId): int {
            $stmt = $this->prepare(
                'INSERT INTO 202_users (user_fname, user_lname, user_name, user_pass, user_email, user_dash_email, user_timezone, user_time_register, user_active, install_hash, user_hash, user_deleted, user_public_publisher_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)'
            );
            $this->bind($stmt, 'sssssssiisss', $fname, $lname, $username, $hashedPass, $email, $email, $tz, $now, $active, $installHash, '', $publisherId);
            $this->execute($stmt, 'Create failed');
            $newId = $stmt->insert_id;
            $stmt->close();

            $stmt = $this->prepare('INSERT INTO 202_users_pref (user_id) VALUES (?)');
            $this->bind($stmt, 'i', $newId);
            $this->execute($stmt, 'Failed to create user preferences');
            $stmt->close();

            // Every account starts with its default attribution model, in the
            // same transaction as the account (plan §6.4).
            \Prosper202\Attribution\DefaultModel::ensureFor(new \Prosper202\Database\Connection($this->db), (int) $newId);

            return $newId;
        });

        // Committed: both the user row and its preferences row exist. Only
        // the read-back remains, and its failure is not a failed create.
        try {
            return $this->get($newId);
        } catch (\Throwable $e) {
            throw new WriteCommittedException('user', $e);
        }
    }

    /** bcrypt reads only the first 72 bytes; a longer password would accept any tail. */
    private const PASSWORD_MIN = 8;
    private const PASSWORD_MAX = 72;

    /**
     * $actorUserId is who is asking. Changing your own password, or your own
     * email to another address, needs `current_password`, as Personal
     * settings asks for both (202-account/account.php): an API key, or a
     * session, that is not the password must not be enough to take over the
     * sign-in, and the lost-password page mails a reset to the stored email.
     * The email as stored, sent back in a GET body, needs none. Setting
     * another user's password or email is the admin's (user-management.php),
     * which the route has already authorized, and asks for no current
     * password.
     */
    public function update(int $id, array $payload, ?int $actorUserId = null): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, [...self::PROFILE_FIELDS, 'user_pass', 'current_password', ...self::READ_ONLY], 'a user');
        // A GET body sent back carries these; with the account's own values
        // they change nothing, with any other they were ignored as though
        // written.
        $stored = $this->get($id)['data'];
        $readOnly = \Api\V3\Support\PayloadKeys::changedReadOnly($payload, self::READ_ONLY, $stored);
        if ($readOnly !== []) {
            throw new ValidationException('Read-only field', $readOnly);
        }

        $sets = [];
        $binds = [];
        $types = '';

        $switchesOff = false;
        $changesOwnEmail = false;
        foreach ($this->profileFields($payload, $id) as $f => [$t, $value]) {
            $sets[] = "$f = ?";
            $binds[] = $value;
            $types .= $t;
            $switchesOff = $switchesOff || ($f === 'user_active' && !\Prosper202\User\UserStanding::isActive($value));
            $changesOwnEmail = $changesOwnEmail
                || ($f === 'user_email' && $actorUserId === $id && $value !== (string) ($stored['user_email'] ?? ''));
        }
        if ($changesOwnEmail) {
            $alsoPassword = array_key_exists('user_pass', $payload) && $payload['user_pass'] !== '';
            $what = $alsoPassword ? 'email and password' : 'email';
            $this->requireCurrentPassword($id, $payload['current_password'] ?? null, $what);
        }

        $changesPassword = false;
        if (array_key_exists('user_pass', $payload) && $payload['user_pass'] !== '') {
            $password = $payload['user_pass'];
            if (!is_string($password)) {
                throw new ValidationException('Invalid password', ['user_pass' => 'Must be a string']);
            }
            self::checkPasswordLength($password);
            if ($actorUserId === $id && !$changesOwnEmail) {
                $this->requireCurrentPassword($id, $payload['current_password'] ?? null, 'password');
            }
            $sets[] = 'user_pass = ?';
            $binds[] = \hash_user_pass($password);
            $types .= 's';
            $changesPassword = true;
        }

        if (empty($sets)) {
            throw new ValidationException('No fields to update');
        }

        $binds[] = $id;
        $types .= 'i';

        // Switched off, or given a new password, the user's remember-me keys
        // and open sessions end in the same transaction: a browser kept
        // signed in must not sign back in when the user is switched on again,
        // nor a stolen cookie or session outlive the password (RememberMeKeys,
        // SessionGeneration).
        $revokes = $switchesOff || $changesPassword;
        $this->transaction(function () use ($sets, $types, $binds, $id, $revokes): void {
            $stmt = $this->prepare('UPDATE 202_users SET ' . implode(', ', $sets) . ' WHERE user_id = ?');
            $this->bind($stmt, $types, ...$binds);
            $this->execute($stmt, 'Update failed');
            $stmt->close();
            if ($revokes) {
                \Prosper202\User\RememberMeKeys::revokeAll(new Connection($this->db), $id);
                \Prosper202\User\SessionGeneration::bump(new Connection($this->db), $id);
            }
        });

        // Committed: only the read-back remains, and its failure is not a
        // failed update.
        try {
            return $this->get($id);
        } catch (\Throwable $e) {
            throw new WriteCommittedException('user', $e);
        }
    }

    /**
     * The profile fields a create or an update carries, held to the rules of
     * the pages that write them (user-management.php, account.php), read
     * from the request as sent:
     *
     * - user_name: 1-50 characters, no other account's (the UNIQUE key would
     *   otherwise answer a rename with a database error);
     * - user_email: a valid address of at most 100 characters, no other
     *   account's;
     * - user_fname, user_lname: text of at most 50 characters;
     * - user_timezone: a zone the reports read as one (AccountZone::isZone():
     *   PHP's list with its backward-compatible names, as Personal settings
     *   takes them; any other string was stored, and every report then fell
     *   back to UTC without a word). A renamed zone an account already holds
     *   (Europe/Kiev, Europe/Kyiv since 2022) is one, so a GET body sent back
     *   is not refused for it;
     * - user_active: 0 or 1 ("abc" was bound as an integer, 0, and
     *   deactivated the account).
     *
     * Only the fields present are returned. $selfId is the account being
     * updated, whose own name and email are not "another account's".
     *
     * @param array<string, mixed> $payload
     * @return array<string, array{0: string, 1: string|int}>
     */
    private function profileFields(array $payload, ?int $selfId): array
    {
        $out = [];
        $errors = [];
        $text = static function (string $field, int $max) use ($payload, &$errors): ?string {
            $value = $payload[$field];
            if (!is_string($value)) {
                $errors[$field] = 'Must be text';
                return null;
            }
            $value = trim($value);
            if (mb_strlen($value) > $max) {
                $errors[$field] = "At most $max characters";
                return null;
            }

            return $value;
        };
        foreach (['user_fname' => 50, 'user_lname' => 50] as $field => $max) {
            if (array_key_exists($field, $payload) && ($v = $text($field, $max)) !== null) {
                $out[$field] = ['s', $v];
            }
        }
        if (array_key_exists('user_name', $payload) && ($v = $text('user_name', 50)) !== null) {
            if ($v === '') {
                $errors['user_name'] = 'Required';
            } elseif ($this->takenByAnother('user_name', $v, $selfId)) {
                throw (new ConflictException('Username already exists'))->coded(ErrorCode::NAME_TAKEN);
            } else {
                $out['user_name'] = ['s', $v];
            }
        }
        if (array_key_exists('user_email', $payload) && ($v = $text('user_email', 100)) !== null) {
            if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
                $errors['user_email'] = 'Invalid email format';
            } elseif ($this->takenByAnother('user_email', $v, $selfId)) {
                $errors['user_email'] = 'Another account has this email';
            } else {
                $out['user_email'] = ['s', $v];
            }
        }
        if (array_key_exists('user_timezone', $payload)) {
            $tz = $payload['user_timezone'];
            if (!is_string($tz) || !AccountZone::isZone($tz)) {
                $errors['user_timezone'] = 'A time zone such as America/New_York (PHP\'s list, as Personal settings offers it)';
            } else {
                $out['user_timezone'] = ['s', $tz];
            }
        }
        if (array_key_exists('user_active', $payload)) {
            $active = $payload['user_active'];
            if (!in_array($active, [0, 1, '0', '1'], true)) {
                $errors['user_active'] = 'Must be 1 (can sign in) or 0 (cannot)';
            } else {
                $out['user_active'] = ['i', (int) $active];
            }
        }
        if ($errors !== []) {
            throw new ValidationException('Validation failed', $errors);
        }

        return $out;
    }

    /**
     * Whether an account other than $selfId holds $value in $column (user_name or
     * user_email). A removed user's email is free again; their name is not
     * (`user_name` is a UNIQUE key).
     */
    private function takenByAnother(string $column, string $value, ?int $selfId): bool
    {
        $stmt = $this->prepare($column === 'user_email'
            ? 'SELECT user_id FROM 202_users WHERE user_email = ? AND user_id <> ? AND user_deleted <> 1 LIMIT 1'
            : 'SELECT user_id FROM 202_users WHERE user_name = ? AND user_id <> ? LIMIT 1');
        $self = $selfId ?? 0;
        $this->bind($stmt, 'si', $value, $self);
        $this->execute($stmt, 'Lookup failed');
        $result = $stmt->get_result();
        if ($result === false) {
            // "Free" would let the write reach the UNIQUE key, or a second
            // account take the email.
            $stmt->close();
            throw new DatabaseException('Lookup failed');
        }
        $taken = $result->fetch_row() !== null;
        $stmt->close();

        return $taken;
    }

    private static function checkPasswordLength(string $password): void
    {
        $length = strlen($password);
        if ($length < self::PASSWORD_MIN || $length > self::PASSWORD_MAX) {
            throw new ValidationException(
                'Invalid password',
                ['user_pass' => 'Must be between ' . self::PASSWORD_MIN . ' and ' . self::PASSWORD_MAX . ' characters']
            );
        }
    }

    /**
     * The password check Personal settings makes before a change of the
     * password or the email: a 422 naming current_password when it is
     * missing or wrong. A stored hash that cannot be read is a 500, never
     * "wrong password" (error pattern #11). $what names the change.
     */
    private function requireCurrentPassword(int $userId, mixed $current, string $what): void
    {
        if (!is_string($current) || $current === '') {
            throw new ValidationException(
                "Changing your own $what needs your current password",
                ['current_password' => "Required when you change your own $what"]
            );
        }
        $stmt = $this->prepare('SELECT user_pass FROM 202_users WHERE user_id = ? LIMIT 1');
        $this->bind($stmt, 'i', $userId);
        $this->execute($stmt, 'Password check failed');
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException('Password check failed');
        }
        $row = $result->fetch_assoc();
        $stmt->close();
        if (!$row || !\verify_user_pass($current, (string) ($row['user_pass'] ?? ''))['valid']) {
            throw new ValidationException('Current password is incorrect', ['current_password' => 'Does not match']);
        }
    }

    /**
     * Read-only preview of delete() for `?dry_run=1`.
     */
    public function deletePreview(int $id): array
    {
        $existing = $this->get($id);
        return ['data' => [
            'dry_run' => true,
            'action' => 'delete',
            'resource' => 'users',
            'mode' => 'soft',
            'record' => $existing['data'],
            'cascade' => \Prosper202\User\UserDataPurge::cascade($id),
        ]];
    }

    public function delete(int $id): void
    {
        $this->get($id);
        // The soft delete and the purge of what must not outlive the user
        // (API keys, app registrations, the identity graph, MTA state) commit
        // together; the account page deletes through the same class.
        try {
            (new \Prosper202\User\UserDataPurge($this->db))->deleteUser($id);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            // InvalidArgumentException: deleteUser()'s own check of the id,
            // which changes nothing either.
            error_log('p202 users: ' . $e->getMessage());
            throw new DatabaseException('Delete failed; the user and their data are unchanged');
        }
    }

    // --- Roles ---

    public function listRoles(): array
    {
        $result = $this->db->query('SELECT role_id, role_name FROM 202_roles ORDER BY role_id');
        if (!$result) {
            throw new DatabaseException('Roles query failed');
        }
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        return ['data' => $rows];
    }

    /**
     * The role a POST /users/{id}/roles grants, read one way for both the
     * authorization check (Auth::requireMayChangeRoles) and the write. A
     * lenient cast here would let the two disagree: (int) reads "1.0",
     * "1abc" and true all as 1, the Super user role the check refuses.
     */
    public static function roleIdFrom(array $payload): int
    {
        $raw = $payload['role_id'] ?? null;
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^[1-9][0-9]{0,9}$/', $raw) === 1) {
            return (int) $raw;
        }
        throw new ValidationException('role_id is required', ['role_id' => 'Must be a positive whole number']);
    }

    /** @param int|null $actorUserId the account assigning it, granted the user when the role is Publisher */
    public function assignRole(int $userId, array $payload, ?int $actorUserId = null): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, ['role_id'], 'a role assignment');
        $roleId = self::roleIdFrom($payload);

        // Validate BEFORE mutating: 202_user_role has no foreign keys, so an
        // insert for a nonexistent user/role would persist an orphan grant
        // that silently becomes live if that user ID is ever created.
        $this->get($userId);
        $stmt = $this->prepare('SELECT role_id FROM 202_roles WHERE role_id = ? LIMIT 1');
        $this->bind($stmt, 'i', $roleId);
        $this->execute($stmt, 'Role lookup failed');
        $role = $this->resultOf($stmt, 'Role lookup failed')->fetch_assoc();
        $stmt->close();
        if (!$role) {
            throw new ValidationException('Unknown role_id', ['role_id' => 'Role does not exist']);
        }

        $this->transaction(function () use ($userId, $roleId, $actorUserId): void {
            $stmt = $this->prepare('INSERT IGNORE INTO 202_user_role (user_id, role_id) VALUES (?, ?)');
            $this->bind($stmt, 'ii', $userId, $roleId);
            $this->execute($stmt, 'Failed to assign role');
            $inserted = $stmt->affected_rows > 0;
            $stmt->close();
            // Only a role newly given grants: a revoked grant stays gone when the role is assigned again.
            if ($actorUserId !== null && $inserted) {
                (new \Prosper202\Click\PublisherCredit(new Connection($this->db)))
                    ->grantWithRole($actorUserId, $userId, $roleId, time());
            }
        });

        return $this->get($userId);
    }

    public function removeRole(int $userId, int $roleId): void
    {
        $stmt = $this->prepare('DELETE FROM 202_user_role WHERE user_id = ? AND role_id = ?');
        $this->bind($stmt, 'ii', $userId, $roleId);
        $this->execute($stmt, 'Failed to remove role');
        $affected = $stmt->affected_rows;
        $stmt->close();
        if ($affected === 0) {
            // A revocation that matched nothing must not report success.
            throw new NotFoundException('Role assignment not found');
        }
    }

    // --- API Keys ---

    public function listApiKeys(int $userId): array
    {
        $hasScopeColumn = \Api\V3\Auth::apiKeyScopeColumnExists($this->db);
        // label came with 1.9.78; the files can land before its upgrade runs.
        $hasLabelColumn = \Api\V3\Auth::apiKeyLabelColumnExists($this->db);
        $columns = 'user_id, ' . ApiKeyStore::columns($this->db) . ($hasScopeColumn ? ', scope' : '')
            . ($hasLabelColumn ? ', label' : '') . ', created_at' . ApiKeyStore::useColumns($this->db)
            . ApiKeyStore::deviceColumn($this->db);
        $stmt = $this->prepare("SELECT $columns FROM 202_api_keys WHERE user_id = ?"
            . ApiKeyStore::listedCondition($this->db, time()));
        $this->bind($stmt, 'i', $userId);
        $this->execute($stmt, 'Query failed');
        $result = $this->resultOf($stmt, 'Query failed');
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = self::keyView($row);
        }
        $stmt->close();
        return ['data' => $rows];
    }

    /**
     * A key row as the API shows it: its prefix and a mask in api_key, its
     * ref, which names it where the key itself is not known, and no watcher
     * token.
     *
     * @param array<string, mixed> $row read with ApiKeyStore::columns()
     * @return array<string, mixed>
     */
    private static function keyView(array $row, bool $withScope = true): array
    {
        $prefix = ApiKeyStore::prefixOf($row);
        $view = $row;
        $view['ref'] = $prefix === '' ? null : ApiKeyStore::ref($row);
        unset($view['key_hash'], $view['key_prefix'], $view['watcher_token']);
        $view['api_key'] = $prefix === '' ? '' : ApiKeyStore::masked($prefix);
        if ($withScope) {
            // Rows without a scope are full-access.
            $view['scope'] = implode(',', \Api\V3\Auth::parseScopes((string)($row['scope'] ?? '')));
        }
        return $view;
    }

    /**
     * The account's customer-id linking key (plan §6.2): what the operator's
     * own server signs customer ids with, so a `cust` on a public pixel links
     * journeys only when it carries `cust_sig`. Minted on first read. It is a
     * signing secret, so it is shown in full only here, to the account itself
     * or an admin, and never in a list.
     */
    public function identityKey(int $userId): array
    {
        $this->requireUser($userId);
        $keys = new \Prosper202\Identity\IdentityKeys(new \Prosper202\Database\Connection($this->db));

        return ['data' => self::identityKeyView($keys->forUser($userId)['link'])];
    }

    /**
     * Replace the linking key. Every signature computed with the old key
     * stops linking at once; ids already linked stay linked.
     */
    public function rotateIdentityKey(int $userId): array
    {
        $this->requireUser($userId);
        $keys = new \Prosper202\Identity\IdentityKeys(new \Prosper202\Database\Connection($this->db));

        return ['data' => self::identityKeyView($keys->rotateLinkKey($userId))];
    }

    /** @return array<string, string> */
    private static function identityKeyView(string $linkKey): array
    {
        return [
            'linking_key' => $linkKey,
            'key_encoding' => 'hex: decode the 64 characters to 32 bytes and sign with those',
            'algorithm' => 'HMAC-SHA256',
            'signs' => '<cust_type>:<cust>, e.g. custom:12345 or email_sha256:<lower-case hex digest>; cust_type defaults to custom',
            'parameter' => 'cust_sig (lower-case hex)',
        ];
    }

    /** A user who is there: not removed (GET /users/{id}'s 404 for the rest). */
    public function requireUser(int $userId): void
    {
        $stmt = $this->prepare('SELECT user_id FROM 202_users WHERE user_id = ? AND user_deleted = 0 LIMIT 1');
        $this->bind($stmt, 'i', $userId);
        $this->execute($stmt, 'Query failed');
        if (!$stmt->store_result()) {
            $stmt->close();
            throw new DatabaseException('Failed to read user ' . $userId);
        }
        $found = $stmt->num_rows > 0;
        $stmt->close();
        if (!$found) {
            throw new NotFoundException('User not found');
        }
    }

    public function createApiKey(int $userId, array $payload = [], ?\Api\V3\Auth $auth = null): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, ['scope', 'label'], 'an API key');
        $scopeTokens = $this->normalizeRequestedScope($payload['scope'] ?? null);
        // The page's rule for a name (ApiKeyStore::labelFrom()); null or '' is no name.
        $keyLabel = isset($payload['label']) ? ApiKeyStore::labelFrom($payload['label']) : null;
        if ($keyLabel === false) {
            throw new ValidationException('Invalid label', [
                'label' => 'A key\'s name is text of up to ' . ApiKeyStore::LABEL_LENGTH
                    . ' characters on one line, and does not start with "AI:".',
            ]);
        }
        if ($keyLabel !== null && !\Api\V3\Auth::apiKeyLabelColumnExists($this->db)) {
            throw new ConflictException(
                'This install cannot name API keys yet (no label column on 202_api_keys). '
                . 'Run the upgrade at /202-config/upgrade.php, or create the key without a label.'
            );
        }

        foreach ($scopeTokens ?? [] as $token) {
            if (!\Api\V3\Auth::isValidScopeToken($token)) {
                throw new ValidationException('Invalid scope', [
                    'scope' => sprintf(
                        "Unknown scope token '%s'. Valid: *, read, write, stage, or <area>:read / <area>:write / <area>:stage with area one of: %s",
                        $token,
                        implode(', ', \Api\V3\Auth::KNOWN_SCOPE_AREAS)
                    ),
                ]);
            }
        }

        // A key can never mint broader access than it holds itself. A scoped
        // key must say what scope the new key gets — defaulting to full
        // access would be a silent escalation.
        if ($auth !== null && !$auth->hasFullScope()) {
            if ($scopeTokens === null) {
                throw new ValidationException('Invalid scope', [
                    'scope' => 'Your key is scoped (' . implode(',', $auth->scopes())
                        . '), so the new key needs an explicit scope no broader than that.',
                ]);
            }
            foreach ($scopeTokens as $token) {
                if (!$auth->coversScopeToken($token)) {
                    throw new \Api\V3\AuthException(
                        sprintf(
                            "Cannot create a key with scope '%s': your key only has %s.",
                            $token,
                            implode(',', $auth->scopes())
                        ),
                        403
                    );
                }
            }
        }

        $hasScopeColumn = \Api\V3\Auth::apiKeyScopeColumnExists($this->db);
        if ($scopeTokens !== null && !$hasScopeColumn) {
            throw new ConflictException(
                'This install predates API key scopes (no scope column on 202_api_keys). '
                . 'Run the upgrade at /202-config/upgrade.php, or create the key without a scope.'
            );
        }

        $key = bin2hex(random_bytes(32));
        $now = time();
        $storedScope = $scopeTokens === null ? null : implode(',', $scopeTokens);

        try {
            ApiKeyStore::insert($this->db, $userId, $key, $storedScope, $keyLabel, $now);
        } catch (QueryException $e) {
            if ($keyLabel !== null && ApiKeyStore::isUnstorableText($e)) {
                throw new ValidationException('Invalid label', ['label' => ApiKeyStore::UNSTORABLE_NAME]);
            }
            throw new DatabaseException('Failed to create API key', $e);
        }

        // Return the full key only on creation — it cannot be retrieved later.
        return ['data' => [
            'user_id' => $userId,
            'api_key' => $key,
            'scope' => $storedScope ?? '*',
            'label' => $keyLabel,
            'created_at' => $now,
        ]];
    }

    /**
     * Normalize the requested scope into lower-cased unique tokens, or null
     * when no scope was requested (a full-access key, the pre-scope default).
     * Malformed input is an explicit error, never silently discarded.
     *
     * @return string[]|null
     */
    private function normalizeRequestedScope(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            throw new ValidationException('Invalid scope', [
                'scope' => 'Must be a comma-separated string or an array of scope tokens.',
            ]);
        }
        $tokens = [];
        foreach ($raw as $token) {
            if (!is_string($token)) {
                throw new ValidationException('Invalid scope', [
                    'scope' => 'Scope tokens must be strings.',
                ]);
            }
            $value = strtolower(trim($token));
            if ($value !== '') {
                $tokens[] = $value;
            }
        }
        $tokens = array_values(array_unique($tokens));
        if ($tokens === []) {
            // An explicitly supplied but empty scope is malformed input, not
            // a request for full access: silently minting a `*` key here
            // would hand out more privilege than the caller asked for.
            throw new ValidationException('Invalid scope', [
                'scope' => 'Scope was supplied but contained no tokens. Pass at least one token '
                    . '(for example `read`, `read,stage`, or `campaigns:write`), or omit scope '
                    . 'entirely for a full-access key.',
            ]);
        }
        return $tokens;
    }

    /**
     * Replaces the key the body names as My Account's Replace does
     * (ApiKeyStore::replace()): a new key with its scope and label, returned
     * once, and the old key ending after the grace. A scoped caller cannot
     * replace a key broader than its own, as it cannot create one.
     */
    public function replaceApiKey(int $userId, array $payload, ?\Api\V3\Auth $auth = null): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, ['api_key'], 'an API key replacement');
        $apiKey = $payload['api_key'] ?? null;
        if (!is_string($apiKey) || $apiKey === '') {
            throw new ValidationException('Invalid API key', [
                'api_key' => 'Required: the full key to replace, as a string.',
            ]);
        }
        [$keyMatch, $keyTypes, $keyValues] = ApiKeyStore::matchKey($this->db, $apiKey);
        $stmt = $this->prepare('SELECT ' . ApiKeyStore::columns($this->db)
            . (\Api\V3\Auth::apiKeyScopeColumnExists($this->db) ? ', scope' : '')
            . ' FROM 202_api_keys WHERE user_id = ? AND ' . $keyMatch . ' LIMIT 1');
        $this->bind($stmt, 'i' . $keyTypes, $userId, ...$keyValues);
        $this->execute($stmt, 'Query failed');
        $old = $this->resultOf($stmt, 'Query failed')->fetch_assoc();
        $stmt->close();
        if (!$old) {
            throw new NotFoundException('API key not found');
        }
        if ($auth !== null && !$auth->hasFullScope()) {
            foreach (\Api\V3\Auth::parseScopes((string) ($old['scope'] ?? '')) as $token) {
                if (!$auth->coversScopeToken($token)) {
                    throw new \Api\V3\AuthException(
                        sprintf(
                            "Cannot replace a key with scope '%s': your key only has %s.",
                            $token,
                            implode(',', $auth->scopes())
                        ),
                        403
                    );
                }
            }
        }

        $key = bin2hex(random_bytes(32));
        $now = time();
        try {
            $replaced = ApiKeyStore::replace($this->db, $userId, ApiKeyStore::ref($old), $key, $now);
        } catch (\DomainException $refused) {
            throw new ConflictException($refused->getMessage());
        } catch (QueryException $e) {
            throw new DatabaseException('Failed to replace API key', $e);
        }
        if ($replaced === null) {
            throw new NotFoundException('API key not found');
        }

        return ['data' => [
            'user_id' => $userId,
            'api_key' => $key,
            'scope' => implode(',', \Api\V3\Auth::parseScopes((string) ($replaced['scope'] ?? ''))),
            'label' => $replaced['label'],
            'created_at' => $now,
            'replaced' => [
                'api_key' => ApiKeyStore::masked(ApiKeyStore::prefixOf($old)),
                'ends_at' => $replaced['ends_at'],
            ],
        ]];
    }

    /**
     * What finds the key to delete: the key itself, or its ref. Both can be
     * 64 hex characters, so the route says which it was given.
     *
     * @return array{0: string, 1: string, 2: list<string>}
     */
    private function matchToDelete(string $keyOrRef, bool $byRef): array
    {
        if (!$byRef) {
            return ApiKeyStore::matchKey($this->db, $keyOrRef);
        }
        if (!ApiKeyStore::isRef($keyOrRef)) {
            throw new ValidationException('Invalid API key ref', [
                'ref' => 'Must be the ref GET /users/{id}/api-keys answers for the key: 64 lower-case hex characters.',
            ]);
        }
        return ApiKeyStore::matchRef($this->db, $keyOrRef);
    }

    /**
     * @param string $keyOrRef the key itself, or its ref when $byRef
     * @param int $revokedBy the user who asked
     */
    public function deleteApiKey(int $userId, string $keyOrRef, int $revokedBy, bool $byRef = false): void
    {
        $match = $this->matchToDelete($keyOrRef, $byRef);
        // An AI connection's watchers end first; best effort, the key goes either way.
        $watchersStopped = (new \Api\V3\Support\AiWatchers())->stopBeforeDelete(
            $this->db,
            $userId,
            $byRef ? null : $keyOrRef,
            $byRef ? $keyOrRef : null
        );
        if (!$watchersStopped) {
            error_log('p202: API key delete: the MCP server did not confirm that the key\'s watchers stopped');
        }
        try {
            $revoked = RevokedKeys::revoke($this->db, $userId, $match, $revokedBy, time());
        } catch (\Prosper202\Database\Exceptions\QueryException $e) {
            throw new DatabaseException('Failed to delete API key', $e);
        }
        if ($revoked === null) {
            // Callers only ever see masked keys after creation; a mismatched
            // value deleting zero rows must surface as an error — reporting
            // 204 here would tell the caller a live credential was revoked.
            throw new NotFoundException('API key not found');
        }
    }

    /**
     * Read-only preview of deleteApiKey() for `?dry_run=1`. The key in the
     * preview is masked like listApiKeys() — the full value never leaves
     * creation.
     */
    public function deleteApiKeyPreview(int $userId, string $keyOrRef, bool $byRef = false): array
    {
        [$keyMatch, $keyTypes, $keyValues] = $this->matchToDelete($keyOrRef, $byRef);
        $stmt = $this->prepare('SELECT user_id, ' . ApiKeyStore::columns($this->db)
            . (\Api\V3\Auth::apiKeyLabelColumnExists($this->db) ? ', label' : '')
            . ', created_at FROM 202_api_keys WHERE user_id = ? AND ' . $keyMatch . ' LIMIT 1');
        $this->bind($stmt, 'i' . $keyTypes, $userId, ...$keyValues);
        $this->execute($stmt, 'Query failed');
        $row = $this->resultOf($stmt, 'Query failed')->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new NotFoundException('API key not found for user');
        }
        $row = self::keyView($row, false);

        return ['data' => [
            'dry_run' => true,
            'action' => 'delete',
            'resource' => 'api-keys',
            'mode' => 'hard',
            'record' => $row,
            'cascade' => [],
        ]];
    }

    /**
     * Read-only preview of removeRole() for `?dry_run=1`.
     */
    public function removeRolePreview(int $userId, int $roleId): array
    {
        $stmt = $this->prepare(
            'SELECT ur.user_id, ur.role_id, r.role_name FROM 202_user_role ur '
            . 'INNER JOIN 202_roles r ON ur.role_id = r.role_id '
            . 'WHERE ur.user_id = ? AND ur.role_id = ? LIMIT 1'
        );
        $this->bind($stmt, 'ii', $userId, $roleId);
        $this->execute($stmt, 'Query failed');
        $row = $this->resultOf($stmt, 'Query failed')->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new NotFoundException('Role assignment not found for user');
        }

        return ['data' => [
            'dry_run' => true,
            'action' => 'delete',
            'resource' => 'user-roles',
            'mode' => 'hard',
            'record' => $row,
            'cascade' => [],
        ]];
    }

    // --- Preferences ---

    /** The row as it is served: a secret only as whether one is stored (ServedPreferences). */
    public function getPreferences(int $userId): array
    {
        return ['data' => $this->servedPreferences($this->preferencesRow($userId), $userId)];
    }

    /**
     * ServedPreferences::serve(), with the secrets kept in the sealed store
     * answered as the row's columns are: only
     * whether one is stored, read without opening it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function servedPreferences(array $row, int $userId): array
    {
        $served = ServedPreferences::serve(PrivacyRules::effective($row));
        $store = new IntegrationSecretStore(new Connection($this->db));
        foreach (ServedPreferences::sealed() as $name) {
            $served[$name] = ['stored' => $store->marker($userId, $name, time()) !== null];
        }

        return $served;
    }

    /** @return array<string, mixed> the row as stored, secrets included: never served */
    private function preferencesRow(int $userId): array
    {
        $stmt = $this->prepare('SELECT * FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $this->bind($stmt, 'i', $userId);
        $this->execute($stmt, 'Query failed');
        // Checked: get_result() returns false on failure, and false read as
        // "no row" is indistinguishable from a user who has no preferences —
        // the silent shape CLAUDE.md error pattern #1 names get_result() for.
        // Unchecked, the ->fetch_assoc() below raises \Error, which is not an
        // \Exception and escapes every catch on the page path.
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new DatabaseException('Query failed');
        }
        $row = $result->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new NotFoundException('User preferences not found');
        }

        // chart_time_range is the Overview chart's, read from 202_charts
        // where the chart reads it; the 202_users_pref column of that name
        // is read by nothing (see updatePreferences()).
        $stmt = $this->prepare('SELECT chart_time_range FROM 202_charts WHERE user_id = ? LIMIT 1');
        $this->bind($stmt, 'i', $userId);
        $this->execute($stmt, 'Query failed');
        $chart = $stmt->get_result();
        if ($chart === false) {
            $stmt->close();
            throw new DatabaseException('Query failed');
        }
        $chartRow = $chart->fetch_assoc();
        $stmt->close();
        if ($chartRow) {
            $row['chart_time_range'] = $chartRow['chart_time_range'];
        }

        return $row;
    }

    /**
     * The currency this account's money is denominated in.
     *
     * Every page that prints an amount needs this, and each one reaching for
     * the raw column would be a second place to get the fallback wrong. Lives
     * here because preferences do: 202_users_pref.user_account_currency is one
     * of the twenty-one codes dollar_format() knows, USD when unset.
     *
     * A failed read answers USD rather than propagating: an amount rendered
     * in the wrong symbol is a cosmetic error, and a report that 500s because
     * a preferences row could not be read is not. \Throwable, not
     * HttpException: the promise is "this never takes the page down", and
     * narrowing it to the exception type the happy path throws would have
     * been a promise the code did not keep — a driver-level \Error is exactly
     * the case worth surviving.
     */
    public function accountCurrency(int $userId): string
    {
        try {
            $preferences = $this->preferencesRow($userId);
        } catch (\Throwable) {
            return self::DEFAULT_CURRENCY;
        }

        return self::normalizeCurrency($preferences['user_account_currency'] ?? null);
    }

    /**
     * A stored currency as a code dollar_format() can actually render.
     *
     * Membership of SUPPORTED_CURRENCIES, not a three-letter shape: the shape
     * test let any three letters through to dollar_format(), whose last
     * resort is to print the code as the symbol, so a stored "XYZ" put
     * "XYZ10.00" on every page looking exactly like a real currency. Not
     * membership of CURRENCY_SYMBOLS either — that rejected the six supported
     * currencies which have no glyph and legitimately render as their code.
     */
    public static function normalizeCurrency(mixed $raw): string
    {
        $currency = is_scalar($raw) ? strtoupper(trim((string)$raw)) : '';

        return in_array($currency, self::SUPPORTED_CURRENCIES, true) ? $currency : self::DEFAULT_CURRENCY;
    }

    /**
     * What update() would store, nothing written, for a body without a password.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function planned(int $id, array $payload, ?int $actorUserId): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, [...self::PROFILE_FIELDS, 'user_pass', 'current_password', ...self::READ_ONLY], 'a user');
        $stored = $this->get($id)['data'];
        \Api\V3\Support\PayloadKeys::refuse(\Api\V3\Support\PayloadKeys::changedReadOnly($payload, self::READ_ONLY, $stored));
        $planned = array_map(static fn (array $field): mixed => $field[1], $this->profileFields($payload, $id));
        if ($planned === []) {
            throw new ValidationException('No fields to update');
        }
        if ($actorUserId === $id && isset($planned['user_email']) && $planned['user_email'] !== (string) ($stored['user_email'] ?? '')) {
            $this->requireCurrentPassword($id, $payload['current_password'] ?? null, 'email');
        }

        return $planned;
    }

    /**
     * What updatePreferences() would store, nothing written.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function plannedPreferences(int $userId, array $payload, callable $ltvSettingsGate): array
    {
        self::refuseUnknownPreferences($payload);

        return $this->preferenceWrites($payload, $this->servedPreferences($this->preferencesRow($userId), $userId), $ltvSettingsGate);
    }

    /**
     * PreferenceRules::validate() refuses them too; refused here first,
     * before anything is read, like every other body.
     *
     * @param array<string, mixed> $payload
     */
    private static function refuseUnknownPreferences(array $payload): void
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown(
            $payload,
            array_values(array_unique([...PreferenceRules::columns(), ...ServedPreferences::columns()])),
            'the preferences this endpoint writes or GET answers'
        );
    }

    /**
     * The preferences a body changes, each as its column stores it.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $served
     * @return array<string, mixed>
     */
    private function preferenceWrites(array $payload, array $served, ?callable $ltvSettingsGate): array
    {
        [$writes, $echoErrors] = ServedPreferences::withoutEchoes($payload, $served);
        // Asked of a value that would change, so a GET body sent back whole
        // still passes for a role LTV › Settings refuses.
        foreach (\Api\V3\Support\LtvAccess::PREFERENCES as $key) {
            if (
                array_key_exists($key, $writes)
                && !\Api\V3\Support\PayloadKeys::same($writes[$key], $served[$key] ?? null)
            ) {
                if ($ltvSettingsGate === null) {
                    throw new \LogicException('A change to the LTV › Settings preferences needs its permission check');
                }
                $ltvSettingsGate();
                break;
            }
        }
        [$clean, $errors] = PreferenceRules::validate($writes, self::SUPPORTED_CURRENCIES);
        $errors += $echoErrors;
        if ($errors !== []) {
            throw new ValidationException('Validation failed', $errors);
        }
        if ($clean === []) {
            throw new NothingToUpdateException('No valid fields to update: every key holds what GET answers for it');
        }

        return $clean;
    }

    /**
     * Write preferences, each held to the rule of the page that owns it
     * (Prosper202\User\PreferenceRules). A key that is not a preference this
     * endpoint writes is refused by name rather than dropped, unless GET
     * answers it: a GET body comes back whole, its other keys accepted with
     * the value GET gave them and a secret's `{"stored": …}` keeping the
     * secret (ServedPreferences::withoutEchoes()).
     *
     * Side effects the pages have, kept here:
     * - `user_account_currency` re-prices the account's campaigns into the
     *   new currency (Personal settings does; the API used to relabel them);
     *   the rates are fetched first, and the currency, the payouts and every
     *   other preference in the request land in one transaction;
     * - changing a secret its integration's test verifies (`cb_key`) resets
     *   the flag (`cb_verified`), as Integrations does;
     * - `chart_time_range` is the Overview chart's resolution, which lives in
     *   202_charts — the column of that name in 202_users_pref is read by
     *   nothing, so writing it changed nothing.
     *
     * Not repeated: account.php also writes several of these to memcache
     * keys under the user id, which no request reads back (connect2.php
     * reads the privacy setting from its row, which this writes).
     *
     * @param (callable(string, string, string): mixed)|null $rate
     *   (from currency, to currency, amount) => the exchange service's
     *   answer, the amount in the new account currency; null asks the live
     *   service
     * @param (callable(): void)|null $ltvSettingsGate refuses a caller who may
     *   not change LTV › Settings (LtvAccess's settings_write); a change to one
     *   of its values without a gate is refused, never let through
     */
    public function updatePreferences(
        int $userId,
        array $payload,
        ?callable $rate = null,
        ?callable $ltvSettingsGate = null,
        ?int $actorUserId = null
    ): array
    {
        self::refuseUnknownPreferences($payload);
        $current = $this->preferencesRow($userId);
        if ($payload === []) {
            throw new ValidationException('No valid fields to update');
        }
        $served = $this->servedPreferences($current, $userId);
        $clean = $this->preferenceWrites($payload, $served, $ltvSettingsGate);

        $conn = new Connection($this->db);
        $chartRange = $clean['chart_time_range'] ?? null;
        unset($clean['chart_time_range']);
        // Not columns: the sealed store's, written in the same transaction ("" removes one).
        $sealed = array_intersect_key($clean, Registry::secrets(SecretStorage::SEALED));
        $clean = array_diff_key($clean, $sealed);

        $currencyUpdates = [];
        // The live service, unless a caller passed its own: the rate refresh
        // after the write then waits 10 s a pair, not the service's 60.
        $liveRates = $rate === null;
        if (isset($clean['user_account_currency'])) {
            $currency = (string) $clean['user_account_currency'];
            $rate ??= ExchangeRates::foreignPayout(...);
            try {
                $currencyUpdates = CurrencyChange::plan(
                    $conn,
                    $userId,
                    $currency,
                    (string) ($current['user_account_currency'] ?? ''),
                    static fn (string $campaignCurrency, string $payout): mixed => $rate($campaignCurrency, $currency, $payout)
                );
            } catch (\RuntimeException $e) {
                throw new HttpException(
                    'The currency was not changed: re-pricing the campaigns needs the exchange rate service, and ' . $e->getMessage(),
                    502,
                    $e
                );
            }
        }
        foreach (array_intersect_key(Registry::secrets(SecretStorage::COLUMN), $clean) as $name => $secret) {
            if ($secret->verifiedColumn !== null && $clean[$name] !== (string) ($current[$name] ?? '')) {
                $clean[$secret->verifiedColumn] = 0;
            }
        }

        $storedCurrency = (string) ($current['user_account_currency'] ?? '');
        $conn->transaction(function () use ($conn, $userId, $clean, $chartRange, $currencyUpdates, $storedCurrency, $sealed, $actorUserId): void {
            foreach ($sealed as $name => $value) {
                (new AccountSecret($conn, $userId, Registry::secrets()[$name]))->save((string) $value, $actorUserId, 'api');
            }
            try {
                $clean = PrivacySetting::withChangedColumns($conn, $userId, $clean);
            } catch (\InvalidArgumentException $e) {
                throw new ValidationException('Validation failed', ['user_pref_privacy' => $e->getMessage()]);
            }
            if ($clean !== []) {
                $sets = [];
                $types = '';
                foreach ($clean as $column => $value) {
                    $sets[] = '`' . $column . '` = ?';
                    $types .= is_int($value) ? 'i' : 's';
                }
                $stmt = $conn->prepareWrite('UPDATE `202_users_pref` SET ' . implode(', ', $sets) . ' WHERE `user_id` = ?');
                $conn->bind($stmt, $types . 'i', [...array_values($clean), $userId]);
                $conn->executeUpdate($stmt);
            }
            CurrencyChange::apply($conn, $currencyUpdates);
            if (isset($clean['user_account_currency'])) {
                CurrencyChange::record($conn, $userId, $storedCurrency, (string) $clean['user_account_currency'], time());
            }
            if ($chartRange !== null) {
                $this->saveChartRange($conn, $userId, (string) $chartRange);
            }
        });

        if ($currencyUpdates !== [] && $rate !== null) {
            // The campaigns are now paid in another currency than the
            // account's: keep the rates their postbacks' amounts are
            // converted with (ExchangeRateCache), from the same service.
            \Prosper202\Conversion\Ledger\ExchangeRateCache::refreshQuietly(
                $conn,
                static function (string $from, string $to, string $amount) use ($rate, $liveRates): ?string {
                    if ($liveRates) {
                        return ExchangeRates::convert($from, $to, $amount, 10);
                    }
                    $answer = $rate($from, $to, $amount);
                    $value = is_array($answer) ? ($answer['exchange_payout'] ?? null) : null;

                    return is_numeric($value) ? (string) $value : null;
                },
                $userId
            );
        }

        try {
            $answer = $this->getPreferences($userId);
        } catch (\Throwable $e) {
            throw new WriteCommittedException('preferences', $e);
        }
        $previous = self::normalizeCurrency($current['user_account_currency'] ?? null);
        if (isset($clean['user_account_currency']) && $clean['user_account_currency'] !== $previous) {
            // What the change does to what is already recorded, said with the answer.
            $answer['currency_change'] = [
                'from' => $previous,
                'to' => (string) $clean['user_account_currency'],
                'earlier_conversions' => 'Conversions already recorded keep the currency each was recorded in (' . $previous
                    . ' until now), unconverted; new ones are recorded in '
                    . $clean['user_account_currency'] . '. Report answers list a period\'s revenue in other currencies under other_currencies.',
                'saved_bid_amounts' => 'Saved Target Bids order values and per-customer costs were cleared. Enter those amounts in the new currency if needed.',
            ];
        }

        return $answer;
    }

    /**
     * The Overview chart's resolution, where the chart reads it. An account
     * without a chart row (one the API created) gets the installer's
     * default chart with it, so the setting is not a write to nothing
     * (OverviewChart, which the Overview's own chart writes go through).
     */
    private function saveChartRange(Connection $conn, int $userId, string $range): void
    {
        \Prosper202\Report\OverviewChart::saveRange($conn, $userId, $range);
    }
}
