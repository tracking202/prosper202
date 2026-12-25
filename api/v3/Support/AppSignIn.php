<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\Exception\ConflictException;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Text\VisibleText;
use Prosper202\User\ApiKeyStore;
use Prosper202\User\UserStanding;

/**
 * Signing an app in to this install with one approval in the browser.
 *
 * The app opens 202-account/connect-app.php in the browser and waits on a
 * loopback address (RFC 8252). The person, signed in, chooses what it may do;
 * the browser takes a one-time code to that address, and the app exchanges it
 * (POST /api/v3/connect/app/token) for a new API key of that person. The code
 * is bound to the redirect, the app's S256 challenge (RFC 7636) and the
 * person's session generation, and stored hashed (ServerStateStore).
 *
 * The redirect is the only thing here that decides who gets a key, so it is
 * the literal loopback address, or HOSTED_CALLBACK, the one web address known
 * to be ours: not `localhost`, which a hosts file or resolver answers, and
 * not a private scheme such as p202://, which any app on the computer can
 * register. What the link calls the app and the device are its claims.
 *
 * AiConnect is the same exchange for hosted AI apps, whose codes go to
 * Tracking202's MCP server. Neither accepts the other's codes (codeHash()).
 */
final class AppSignIn
{
    public const APPROVAL_PATH = '202-account/connect-app.php';

    /** Seconds between the approval and the exchange: the app is waiting. */
    public const CODE_TTL = 120;

    public const FAILURE_BUCKET = 'connect-app-token-failed';

    /** The access a person can give, in the order the approval page lists them; none is preselected. */
    public const ACCESSES = ['read', 'full'];

    public const ACCESS_LABELS = ['read' => 'Read only', 'full' => 'Full access'];

    /** The app's name: with " on " and the device's, a key's label holds both whole. */
    public const CLIENT_LENGTH = ApiKeyStore::LABEL_LENGTH - ApiKeyStore::DEVICE_LENGTH - 4;

    /** The host of the Prosper202 app Tracking202 hosts, as the approval page and its keys' labels name it. */
    public const HOSTED_HOST = 'app.tracking202.com';

    /** Where that app takes a code: compared whole, and replaced by no setting. */
    public const HOSTED_CALLBACK = 'https://' . self::HOSTED_HOST . '/callback';

    /** The device's name on a sign-in from there, whose label ends in " via " and the host. */
    public const HOSTED_DEVICE_LENGTH = 40;

    private const B64URL_43 = '/^[A-Za-z0-9_-]{43}$/D';

    /** This computer, at the port the app listens on. */
    public static function isLoopbackCallback(string $uri): bool
    {
        return preg_match('#^http://(?:127\.0\.0\.1|\[::1\]):([1-9][0-9]{0,4})/callback$#D', $uri, $m) === 1
            && (int) $m[1] <= 65535;
    }

    /** The app Tracking202 hosts: the approval gives its servers the key. */
    public static function isHostedCallback(string $uri): bool
    {
        return $uri === self::HOSTED_CALLBACK;
    }

    /**
     * The approval request's parameters, checked; or the sentence saying
     * which one is wrong. The page runs it on its GET and on its POST, which
     * carries them back in hidden fields.
     *
     * @param array<string, mixed> $params
     * @return array{redirect_uri: string, state: string, code_challenge: string, client_name: string,
     *     device_name: string, install: string}|string
     */
    public static function readRequest(array $params): array|string
    {
        $value = static fn (string $k): string => isset($params[$k]) && is_string($params[$k]) ? $params[$k] : '';
        $again = ' Start signing in again from the app.';
        $hosted = self::isHostedCallback($value('redirect_uri'));
        if (!$hosted && !self::isLoopbackCallback($value('redirect_uri'))) {
            return 'This link would send the sign-in somewhere other than an app on this computer or the app Tracking202'
                . ' hosts at ' . self::HOSTED_HOST . ', so it cannot be used. The redirect_uri of an app on a computer is'
                . ' http://127.0.0.1:<port>/callback or http://[::1]:<port>/callback, and the hosted app\'s is exactly '
                . self::HOSTED_CALLBACK . '.';
        }
        if (preg_match('/^[A-Za-z0-9._~-]{22,128}$/D', $value('state')) !== 1) {
            return 'The sign-in link is incomplete (state).' . $again;
        }
        if ($value('code_challenge_method') !== 'S256' || preg_match(self::B64URL_43, $value('code_challenge')) !== 1) {
            return 'The sign-in link is incomplete (code_challenge).' . $again;
        }
        $client = self::name($value('client_name'), self::CLIENT_LENGTH);
        if ($client === null) {
            return 'The sign-in link does not name the app in up to ' . self::CLIENT_LENGTH
                . ' characters (client_name).' . $again;
        }
        $deviceLength = $hosted ? self::HOSTED_DEVICE_LENGTH : ApiKeyStore::DEVICE_LENGTH;
        $device = self::name($value('device_name'), $deviceLength);
        if ($device === null) {
            return 'The sign-in link does not name the device in up to ' . $deviceLength
                . ' characters (device_name).' . $again;
        }
        // A label that reads as an AI connection's decides what a key is (ApiKeyStore::labelFrom()).
        $label = self::label($client, $device, $value('redirect_uri'));
        if (ApiKeyStore::labelFrom($label) !== $label) {
            return 'The app\'s name cannot start with "AI:" (client_name).' . $again;
        }
        $install = $value('install');
        if (preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?/([A-Za-z0-9._~-]+/)*$#D', $install) !== 1) {
            return 'The sign-in link does not name this install (install).' . $again;
        }
        // The address the hosted app was given is the one it uses. How this request looks is not
        // asked: an install behind a TLS proxy that does not say so sees itself as http.
        if ($hosted && !str_starts_with($install, 'https://')) {
            return 'This link is for ' . $install . ', and the app Tracking202 hosts at ' . self::HOSTED_HOST
                . ' can sign in only to an https address: over http, the key it is given could be read on the way.'
                . ' Start signing in again there with this Prosper202\'s https address.';
        }
        return [
            'redirect_uri' => $value('redirect_uri'),
            'state' => $value('state'),
            'code_challenge' => $value('code_challenge'),
            'client_name' => $client,
            'device_name' => $device,
            'install' => $install,
        ];
    }

    /**
     * A name the link gives, hidden characters written out, or null for one
     * that is blank, not text, or longer than $max once written out.
     */
    private static function name(string $sent, int $max): ?string
    {
        $name = VisibleText::writtenOut(trim($sent, ' '));
        return $name !== null && mb_strlen($name, 'UTF-8') <= $max && preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', $name) === 1
            ? $name
            : null;
    }

    /** The key's label in Account › API keys: the link's names, and the host when its servers hold the key. */
    public static function label(string $clientName, string $deviceName, string $redirectUri): string
    {
        return $clientName . ' on ' . $deviceName
            . (self::isHostedCallback($redirectUri) ? ' via ' . self::HOSTED_HOST : '');
    }

    /** What a code is stored under; not what AiConnect stores its own under. */
    public static function codeHash(string $code): string
    {
        return hash('sha256', 'p202 app sign-in v1:' . $code);
    }

    /**
     * Records an approval and returns its one-time code. $generation is the
     * approving session's (SessionGeneration).
     *
     * @param array{redirect_uri: string, code_challenge: string, client_name: string, device_name: string, ...} $request
     *        readRequest()'s answer
     */
    public static function approve(
        ServerStateStore $store,
        int $userId,
        int $generation,
        string $access,
        array $request
    ): string {
        if (!in_array($access, self::ACCESSES, true)) {
            throw new \InvalidArgumentException('An app sign-in\'s access is one of ' . implode(', ', self::ACCESSES));
        }
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $store->issueConnectCode(self::codeHash($code), [
            'user_id' => $userId,
            'generation' => $generation,
            'access' => $access,
            'redirect_uri' => $request['redirect_uri'],
            'code_challenge' => $request['code_challenge'],
            'client_name' => $request['client_name'],
            'device_name' => $request['device_name'],
        ], self::CODE_TTL);
        return $code;
    }

    /**
     * POST /connect/app/token, after ConnectController refused unknown keys.
     *
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: array<string, mixed>} status and body
     * @throws ConflictException while the database upgrade is pending
     * @throws QueryException when the user could not be read or the key not stored
     */
    public static function exchange(\mysqli $db, ServerStateStore $store, array $payload): array
    {
        $refuse = static fn (int $status, string $code, string $message): array
            => [$status, ['error' => true, 'code' => $code, 'message' => $message]];
        $again = ' Start signing in again from the app.';

        $code = $payload['code'] ?? null;
        $verifier = $payload['code_verifier'] ?? null;
        $redirect = $payload['redirect_uri'] ?? null;
        if (!is_string($code) || preg_match(self::B64URL_43, $code) !== 1) {
            return $refuse(400, 'invalid_request', 'code must be the code this install sent to the app\'s redirect_uri.');
        }
        if (!is_string($verifier) || preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier) !== 1) {
            return $refuse(400, 'invalid_request', 'code_verifier must be 43 to 128 characters of A-Z, a-z, 0-9 '
                . 'and -._~ (RFC 7636).');
        }
        if (!is_string($redirect) || !(self::isLoopbackCallback($redirect) || self::isHostedCallback($redirect))) {
            return $refuse(400, 'invalid_request', 'redirect_uri must be the one the approval link carried.');
        }
        // Asked before the code is used up, so what cannot make a key leaves the code good.
        self::requireSchema($db);

        // Consumed whatever happens next: a code works once.
        $grant = $store->consumeConnectCode(self::codeHash($code));
        if ($grant === null) {
            return $refuse(400, 'invalid_grant', 'This approval was used already, expired, or was never given.' . $again);
        }
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (!hash_equals((string) $grant['code_challenge'], $challenge)) {
            return $refuse(400, 'invalid_grant', 'The verifier does not match the approval.' . $again);
        }
        if (!hash_equals((string) $grant['redirect_uri'], $redirect)) {
            return $refuse(400, 'invalid_grant', 'The redirect_uri is not the one that was approved.' . $again);
        }
        // Full access is a key with no scope, as Account › API keys makes one,
        // so an access that is not one of the two must never reach the insert.
        $access = (string) $grant['access'];
        $scope = match ($access) {
            'full' => null,
            'read' => 'read',
            default => throw new \UnexpectedValueException('An app sign-in was stored with no known access'),
        };

        $userId = (int) $grant['user_id'];
        [$standing, $generation] = UserStanding::readWithGeneration($db, $userId);
        if (!$standing->canAct()) {
            return $refuse(400, 'invalid_grant', 'The user who approved can no longer sign in to this install.');
        }
        // A new password or a switch-off since the approval ended the session that gave it.
        if ($generation === null || $generation !== $grant['generation']) {
            return $refuse(400, 'invalid_grant', 'The user who approved was signed out since.' . $again);
        }
        if (!Auth::forSignedInUser($userId, $db)->hasPermission($db, 'access_to_personal_settings')) {
            return $refuse(400, 'invalid_grant', 'The role of the user who approved can no longer make an API key.');
        }
        $userName = self::userName($db, $userId);

        $apiKey = bin2hex(random_bytes(32));
        $device = self::store($db, $userId, $apiKey, $scope, (string) $grant['client_name'], (string) $grant['device_name'], $redirect);

        return [200, ['data' => [
            'api_key' => $apiKey,
            'access' => $access,
            'scope' => $scope ?? '*',
            'device_name' => $device,
            'user' => ['user_id' => $userId, 'user_name' => $userName],
            'version' => AiConnect::version(),
        ]]];
    }

    /**
     * Refuses while the install's upgrade has not added what a device's key
     * is stored with. The page asks it before it offers the approval.
     *
     * @throws ConflictException naming the upgrade
     * @throws AuthException when the table could not be read
     */
    public static function requireSchema(\mysqli $db): void
    {
        if (
            !Auth::apiKeyHashColumnExists($db) || !Auth::apiKeyScopeColumnExists($db)
            || !Auth::apiKeyLabelColumnExists($db) || !Auth::apiKeyDeviceColumnExists($db)
        ) {
            throw new ConflictException('This install cannot sign apps in until its database upgrade has run.'
                . ' Run it at /202-config/upgrade.php, then sign in again from the app.');
        }
    }

    /**
     * Stores the key and returns the device's name as stored. The connection
     * has the server's character set, and one that is not utf8mb4 cannot
     * carry every name (utf8mb3 no emoji; latin1 counts bytes): there the
     * characters that cannot be stored become `?`, as few as will do.
     *
     * @throws QueryException when the key was not stored
     */
    private static function store(
        \mysqli $db,
        int $userId,
        string $key,
        ?string $scope,
        string $client,
        string $device,
        string $redirect
    ): string {
        foreach (['/[^\x{0}-\x{FFFF}]/u', '/[^\x20-\x7E]/u', null] as $next) {
            try {
                $label = self::label($client, $device, $redirect);
                ApiKeyStore::insert($db, $userId, $key, $scope, $label, time(), deviceName: $device);
                return $device;
            } catch (QueryException $e) {
                if ($next === null || !(ApiKeyStore::isUnstorableText($e) || Connection::isMysqlError($e, 1406, 'Data too long'))) {
                    throw $e;
                }
                $client = (string) preg_replace($next, '?', $client);
                $device = (string) preg_replace($next, '?', $device);
            }
        }
        throw new \LogicException('unreachable: the last try returned or threw');
    }

    /** @throws QueryException when the user could not be read */
    private static function userName(\mysqli $db, int $userId): string
    {
        $conn = new Connection($db);
        $stmt = $conn->prepareWrite('SELECT user_name FROM 202_users WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);
        return (string) ($conn->fetchOne($stmt)['user_name'] ?? '');
    }
}
