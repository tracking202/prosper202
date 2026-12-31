<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
// For p202UncaughtLogLine(): a failure answered as a 500 is logged as the pages log theirs.
require_once dirname(__DIR__, 2) . '/202-config/mysql-error-args.php';
require_once dirname(__DIR__, 2) . '/202-config/functions-shared.php';

// Every write the API makes is kept in the audit log, by the connection itself.
if (!defined('P202_DB_CLASS')) {
    define('P202_DB_CLASS', \Prosper202\Audit\AuditedMysqli::class);
}

// Load config at file scope so DB globals ($dbhost, $dbuser, etc.) are
// available via the 'global' keyword in the DB class constructor.
// Including inside Bootstrap::init() scopes them locally and breaks DB.
require_once dirname(__DIR__, 2) . '/202-config.php';

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\Bootstrap;
use Api\V3\ErrorCode;
use Api\V3\HttpException;
use Api\V3\InsufficientScopeException;
use Api\V3\RequestContext;
use Api\V3\Router;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\GuardRefusedException;
use Api\V3\Exception\TooManyRequestsException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\AgentGuardGate;
use Api\V3\Support\AgentRemovals;
use Api\V3\Support\KeyUse;
use Api\V3\Support\PathId;
use Api\V3\Support\RequestLog;
use Api\V3\Support\ScopeRefusal;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\StagedChangePeople;
use Api\V3\Support\StagedChangeRecord;
use Prosper202\User\ApiKeyActivity;

// ─── Security headers ────────────────────────────────────────────────
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

// Before anything can answer: every answer carries the request's id.
$requestLog = RequestLog::begin($_SERVER);

// ─── Bootstrap ───────────────────────────────────────────────────────
try {
    Bootstrap::init();
    \Prosper202\Audit\AuditTrail::watch(\DB::getInstance(), RequestContext::audit(...));
    $db = Bootstrap::db();
} catch (\Throwable $e) {
    error_log(p202UncaughtLogLine($requestLog->failed('API v3 could not start, answered 503'), $e));
    Bootstrap::errorResponse('Service unavailable', 503);
    exit;
}

// ─── CORS (after init so config constants are available) ─────────────
$allowedOrigin = defined('API_CORS_ORIGIN') ? API_CORS_ORIGIN : '';
if ($allowedOrigin !== '') {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Cache-Control, Content-Type, X-P202-API-Version, '
        . 'Idempotency-Key, If-Match, If-None-Match, X-P202-App-Token, X-P202-Task-Target, ' . RequestLog::HEADER);
    header('Access-Control-Expose-Headers: ' . RequestLog::HEADER);
}

// Upper-cased once, here: Apache hands PHP a method as the client spelled it,
// and every test of $method below (the guard's, dry_run's, staged's) is
// written in upper case, as the router matches it.
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ─── Parse request ───────────────────────────────────────────────────
// From the install's root, whether a proxy passed the base path through or stripped it.
$path = parse_url(\Prosper202\Click\TrackingBaseUrl::pathInInstall($_SERVER, dirname(__DIR__, 2)), PHP_URL_PATH) ?: '/';
if (str_starts_with($path, '/api/v3')) {
    $path = substr($path, strlen('/api/v3'));
} elseif (str_starts_with($path, '/api/')) {
    $path = substr($path, strlen('/api'));
}
$path = rtrim($path, '/');
if ($path === '') {
    $path = '/';
}
$path = \Api\V3\Support\CategoryAliases::path($path);
$requestLog->asked($path);

$queryParams = $_GET;
$headers     = getallheaders() ?: [];
RequestContext::setHeaders($headers);

// ─── The Android intake (pre-auth) ────────────────────────────────────
// POST /apps/installs and POST /apps/installs/{install_uuid}/events are
// what the Android SDK calls: an app binary holds no API key, so the
// registration is selected by the X-P202-App-Token header (plan §5.2,
// §5.5). They are routed before the general body read because they read
// their own, bounded one, and through PublicIntake's shared plumbing: the
// method check and a declared body over the cap refused first, then the
// soft rate limit keyed on the TCP peer, never on a header the sender
// chooses (CLAUDE.md #16). The per-registration install cap and the
// per-install event cap run inside the intakes, once the token has named
// the registration (InstallIntake::admit()). GET /apps/installs is the
// reachability probe.
if ($path === '/apps/installs' || preg_match('#^/apps/installs/([^/]+)/events$#D', $path, $androidEventsMatch) === 1) {
    $androidEvents = isset($androidEventsMatch[1]);
    $androidCap = $androidEvents ? \Api\V3\Apps\Android\InstallEventsIntake::MAX_BODY_BYTES : \Api\V3\Apps\Android\InstallIntake::MAX_BODY_BYTES;
    $androidMethod = \Api\V3\Apps\PublicIntake::preflight($androidCap, $androidEvents ? ['POST'] : ['GET', 'POST']);
    \Api\V3\Apps\PublicIntake::rateLimit($androidEvents ? 'app-install-events' : 'app-installs', $androidEvents ? 600 : 120, 60);
    try {
        if ($androidMethod === 'GET' || $androidMethod === 'HEAD') {
            // The reachability probe the SDK and the Setup page call.
            $androidResult = ['status' => 200, 'body' => ['data' => ['status' => 'ready']]];
        } else {
            $androidBody = \Api\V3\Apps\PublicIntake::readBody($androidCap);
            $androidToken = RequestContext::header(\Api\V3\Apps\AppToken::HEADER_LOOKUP);
            // An install stores the device's address as every row stores a
            // visitor's — VisitorIp's, masked under privacy inside the intake
            // (StoredVisitorIp::forAccount()) — as the Apple receiver does.
            // The rate limit above keyed on the same address (VisitorIp).
            $androidResult = $androidEvents
                ? (new \Api\V3\Apps\Android\InstallEventsIntake($db))->receive($androidToken, $androidEventsMatch[1], $androidBody)
                : (new \Api\V3\Apps\Android\InstallIntake($db))->receive($androidToken, $androidBody, \AUTH::client_ip());
        }
    } catch (\Throwable $androidError) {
        // Nothing was committed (every write is one transaction that rolled
        // back), so a 5xx is the truthful answer and the SDK's retry is safe.
        error_log($requestLog->failed('p202 android intake') . ': ' . $androidError->getMessage());
        $pending = Bootstrap::pendingUpgrade($db);
        if ($pending !== null) {
            header('Retry-After: 300');
        }
        Bootstrap::errorResponse(
            $pending ?? 'The install could not be recorded; retry later',
            $pending !== null ? 503 : 500,
            $pending !== null ? ['code' => ErrorCode::UPGRADE_PENDING] : []
        );
        exit;
    }
    foreach ($androidResult['headers'] ?? [] as $androidHeader => $androidValue) {
        header($androidHeader . ': ' . $androidValue);
    }
    Bootstrap::jsonResponse($androidResult['body'], $androidResult['status']);
    exit;
}

// ─── An offline conversion file's fetch URL (pre-auth) ───────────────
// GET /offline-conversions/{key}, which Google Ads or Microsoft
// Advertising fetch on a schedule: the key in the path is the credential
// (Prosper202\OfflineConversion\FeedStore). Every refusal is the same 404
// (OfflineConversionsController::serveFeed()), and the soft rate limit keys
// on the TCP peer, never on a header the sender chooses (CLAUDE.md #16).
if ($path === '/offline-conversions' || str_starts_with($path, '/offline-conversions/')) {
    $feedMethod = \Api\V3\Apps\PublicIntake::preflight(0, ['GET']);
    \Api\V3\Apps\PublicIntake::rateLimit('offline-conversions', 60, 60);
    \Api\V3\Controllers\OfflineConversionsController::serveFeed($db, substr($path, strlen('/offline-conversions/')), $queryParams, $feedMethod);
    exit;
}

// ─── The key registry (pre-auth) ──────────────────────────────────────
// Free to ask and to be listed in, when this install serves one.
if ($path === '/referral/registry' || str_starts_with($path, '/referral/registry/')) {
    \Api\V3\Support\PublicReferral::registry($path);
    exit;
}

// ─── The edge's own calls (pre-auth: signed in by the edge key) ──────
// /edge/... with a key of an edge set up for this install, which opens these
// and nothing else. A request without one goes on to the API's sign-in and
// is answered as any unknown path (EdgeEndpoints::claims()).
$edgeKey = \Api\V3\Edge\EdgeEndpoints::claims($path, RequestContext::header('authorization'));
if ($edgeKey !== null) {
    \Api\V3\Edge\EdgeEndpoints::serve($db, $method, $path, $edgeKey, $queryParams, $requestLog);
    exit;
}

$payload = [];
if (in_array($method, ['POST', 'PUT', 'PATCH'])) {
    // 1 MB, except for a revenue report upload and an account health
    // check, whose bodies carry the report or the ad account export itself.
    $maxBody = match (true) {
        $method === 'POST' && $path === '/conversions/uploads' => \Api\V3\Controllers\UpdateController::UPLOAD_MAX_BYTES,
        $method === 'POST' && $path === '/reports/account-health' => \Api\V3\Controllers\AccountHealthController::MAX_BODY_BYTES,
        default => 1_048_576,
    };
    $raw = file_get_contents('php://input', false, null, 0, $maxBody + 1);
    if ($raw !== false && strlen($raw) > $maxBody) {
        Bootstrap::errorResponse('Request body too large', 413, ['max_bytes' => $maxBody]);
        exit;
    }
    if ($raw !== '' && $raw !== false) {
        $payload = json_decode($raw, true);
        if ($payload === null && json_last_error() !== JSON_ERROR_NONE) {
            Bootstrap::errorResponse('Invalid JSON body', 400, ['code' => ErrorCode::INVALID_JSON]);
            exit;
        }
        // A body of literal `null` decodes without a JSON error, so it slips
        // past the check above. Coercing it to [] would run the handler with
        // no fields — and stage() would record that empty payload as though
        // it were the reviewed body. Error pattern #4: a malformed body is
        // rejected, never silently emptied.
        if (!is_array($payload)) {
            Bootstrap::errorResponse('Invalid JSON body', 400, ['code' => ErrorCode::INVALID_JSON]);
            exit;
        }
    }
}

$requestedVersion = strtolower((string)RequestContext::header('x-p202-api-version', ''));
if ($requestedVersion !== '' && !in_array($requestedVersion, ['v3', '3'], true)) {
    Bootstrap::errorResponse(
        'Unsupported API version',
        400,
        [
            'code' => ErrorCode::UNSUPPORTED_API_VERSION,
            'supported_versions' => ['v3'],
            'requested_version' => $requestedVersion,
        ]
    );
    exit;
}
RequestContext::setResolvedApiVersion('v3');
header('X-P202-API-Version-Resolved: v3');

$adoptionPct = (int)(getenv('P202_CAPABILITY_ADOPTION_PCT') ?: 0);
$deprecationThresholdPct = (int)(getenv('P202_DEPRECATION_THRESHOLD_PCT') ?: 95);
if ($adoptionPct >= $deprecationThresholdPct && shouldEmitDeprecationNotice($path, $requestedVersion)) {
    $sunset = (string)(getenv('P202_DEPRECATION_SUNSET') ?: gmdate('D, d M Y H:i:s \\G\\M\\T', strtotime('+180 days')));
    header('Deprecation: true');
    header('Sunset: ' . $sunset);
    header('Warning: 299 - "Legacy unversioned API requests are deprecated; use X-P202-API-Version: v3."');
}

// ─── Route definitions ───────────────────────────────────────────────
try {
    $queryParams = \Api\V3\Support\CategoryAliases::query($queryParams);
    $payload = \Api\V3\Support\CategoryAliases::body($path, $payload);

    // Associative decoding loses the distinction between a JSON list
    // and an object with consecutive numeric keys. Check the wire shape
    // before staging, approval, or a resume with a supplied export.
    if ($method === 'POST' && isset($payload['export'])
        && in_array($path, ['/ltv/revenue/reconcile/preview', '/ltv/revenue/reconcile/apply'], true)) {
        \Api\V3\Controllers\LtvController::validateReconciliationLists(json_decode((string) $raw)->export ?? null);
    }

    // Unauthenticated API version discovery
    if ($path === '/versions' && $method === 'GET') {
        $versions = new \Api\V3\Controllers\CapabilitiesController($db);
        Bootstrap::jsonResponse($versions->versions());
        exit;
    }

    // Unauthenticated health probe. A stale, missing or unreadable GeoIP
    // database is a warning, never a status other than healthy: liveness
    // checks restart a container on that, and a new container has the same
    // file. Only its state and date are said here, not its path.
    if ($path === '/system/health' && $method === 'GET') {
        $geoip = \Prosper202\GeoIp\CityDatabase::status();
        $geoipWarning = $geoip->warning();
        // Clicks the click path redirected without saving, counted in a file
        // because the database was out of reach when it happened. A warning,
        // never a status: a monitor restarting the container would not bring
        // the clicks back. Only whether there is one is said here; the count
        // and its times are GET /system/info's.
        $unsaved = \Prosper202\Click\UnsavedClickRedirects::read(dirname(__DIR__, 2));
        $unsavedWarning = \Prosper202\Click\UnsavedClickRedirects::publicWarning($unsaved);
        Bootstrap::jsonResponse([
            'data' => [
                'status' => 'healthy',
                'timestamp' => time(),
                'api_version' => 'v3',
                'geoip_database' => $geoip->healthFields(),
                'unsaved_click_redirects' => \Prosper202\Click\UnsavedClickRedirects::publicFields($unsaved),
                'warnings' => array_values(array_filter(
                    [$geoipWarning, $unsavedWarning],
                    static fn (?string $warning): bool => $warning !== null
                )),
            ],
        ]);
        exit;
    }

    // AI connections (Api\V3\Support\AiConnect, 202-account/connect-ai.php).
    // GET /connect tells Tracking202's MCP server the install offers them,
    // before anyone has signed in. POST /connect/token is that server
    // exchanging a one-time approval for the connection's key, so it has no
    // key to present yet: the code and its verifier are the credential.
    // POST /connect/revoke (after authentication, below) is a connection's
    // key removing itself, and POST /connect/licence-proof (there too) this
    // install confirming its ClickServer API key for a connection. None
    // previews or proposes, so ?dry_run and ?staged are refused rather than
    // ignored (CLAUDE.md #14).
    if ($path === '/connect' && $method === 'GET') {
        Bootstrap::jsonResponse(['data' => ['connect' => 1]]);
        exit;
    }
    if (in_array($path, ['/connect/token', '/connect/app/token', '/connect/revoke', '/connect/licence-proof'], true)) {
        $withheld = \Api\V3\Support\AiConnect::withheldFlag($queryParams);
        if ($withheld !== null) {
            Bootstrap::errorResponse(
                $withheld . ' is not supported on ' . $path . '; it writes or does nothing',
                422,
                ['code' => ErrorCode::DRY_RUN_UNSUPPORTED]
            );
            exit;
        }
    }
    if ($path === '/connect/token' && $method === 'POST') {
        // Only failed exchanges are counted, per address: every MCP server
        // call can arrive from one shared address (a proxy, Cloudflare's
        // Worker egress), so counting every exchange let junk requests turn
        // real ones away. A good exchange is a 256-bit one-time code plus its
        // verifier, so it is never refused; a failure past the limit is
        // answered 429 (AiConnect::tokenWithFailureBudget: a source past its
        // budget is refused before the work unless its code is a live one).
        // The budget check reads only the presented code; the body goes
        // whole to ConnectController::token, which refuses unknown keys.
        $connectStore = ServerStateStore::forInstall($db);
        $presentedCode = is_array($payload) ? ($payload['code'] ?? null) : null;
        [$connectStatus, $connectBody] = \Api\V3\Support\AiConnect::tokenWithFailureBudget(
            $connectStore,
            $presentedCode,
            fn (): array => (new \Api\V3\Controllers\ConnectController($db, $connectStore))->token($payload)
        );
        if (($connectBody['rate_limited'] ?? false) === true) {
            header('Retry-After: ' . (int) $connectBody['retry_after_seconds']);
            Bootstrap::errorResponse('Rate limit exceeded', 429, ['retry_after_seconds' => $connectBody['retry_after_seconds']]);
            exit;
        }
        Bootstrap::jsonResponse($connectBody, $connectStatus);
        exit;
    }
    // An app a person signs in from their own computer (AppSignIn,
    // 202-account/connect-app.php): GET /connect/app tells it the install
    // offers that and where the approval page is, and POST /connect/app/token
    // exchanges the approval for the device's key, under a failure budget of
    // its own, so junk sent here never counts against the MCP server's.
    // The app signs out with POST /connect/revoke, below.
    if ($path === '/connect/app' && $method === 'GET') {
        Bootstrap::jsonResponse(['data' => ['app_sign_in' => 1, 'approval_path' => \Api\V3\Support\AppSignIn::APPROVAL_PATH]]);
        exit;
    }
    if ($path === '/connect/app/token' && $method === 'POST') {
        $connectStore = ServerStateStore::forInstall($db);
        [$connectStatus, $connectBody] = \Api\V3\Support\AiConnect::tokenWithFailureBudget(
            $connectStore,
            is_array($payload) ? ($payload['code'] ?? null) : null,
            fn (): array => (new \Api\V3\Controllers\ConnectController($db, $connectStore))->appToken($payload),
            null,
            \Api\V3\Support\AppSignIn::FAILURE_BUCKET,
            \Api\V3\Support\AppSignIn::codeHash(...)
        );
        if (($connectBody['rate_limited'] ?? false) === true) {
            header('Retry-After: ' . (int) $connectBody['retry_after_seconds']);
            Bootstrap::errorResponse('Rate limit exceeded', 429, ['retry_after_seconds' => $connectBody['retry_after_seconds']]);
            exit;
        }
        Bootstrap::jsonResponse($connectBody, $connectStatus);
        exit;
    }
    // Unauthenticated app schema, fetched by an app build at runtime so a
    // change on the server needs no store resubmission. An app binary cannot
    // hold an API key; the registration is selected by the app token in the
    // X-P202-App-Token header instead (AppSchemaController). The shared
    // pre-auth plumbing — method check, peer-keyed soft rate limit — is
    // PublicIntake's, the same the /.well-known/ postback endpoints use.
    if ($path === '/apps/schema') {
        \Api\V3\Apps\PublicIntake::preflight(0, ['GET']);
        \Api\V3\Apps\PublicIntake::rateLimit('app-schema', 300, 60);

        // Header-only token transport: a token in a GET query string would
        // be captured by ordinary request logging (the p13n endpoints'
        // rule), and the SDKs and CLI all send the header.
        $schemaResult = (new \Api\V3\Controllers\AppSchemaController($db))
            ->publicSchema(RequestContext::header(\Api\V3\Apps\AppToken::HEADER_LOOKUP), RequestContext::header('if-none-match'));
        // The document is selected by the token header, not by the URL, so
        // every cache between here and the device must key on it too —
        // without Vary a shared cache can serve one app's schema to another
        // app's token, and a rotated token would keep working from cache.
        header('Vary: ' . \Api\V3\Apps\AppToken::HEADER);
        $schemaCacheControl = 'no-store';
        if ($schemaResult['etag'] !== null) {
            header('ETag: ' . $schemaResult['etag']);
            $schemaCacheControl = 'private, max-age=300';
            header('Cache-Control: ' . $schemaCacheControl);
        }
        if ($schemaResult['status'] === 304) {
            http_response_code(304);
            exit;
        }
        // Passed in, not left to the header() above: jsonResponse sets
        // Cache-Control itself and would otherwise replace it with
        // no-store, leaving the 200 uncacheable while the 304 above
        // advertised five minutes.
        Bootstrap::jsonResponse($schemaResult['body'] ?? [], $schemaResult['status'], $schemaCacheControl);
        exit;
    }

    // Authenticate: the key in the Authorization header, or, for a request
    // that bears none, the pages' signed-in session (SessionSignIn: the
    // user's standing and session generation read now, and every write
    // carries the session's token in X-P202-CSRF).
    if (\Prosper202\Install\HostPause::isOn(dirname(__DIR__, 2))) {
        Bootstrap::errorResponse(\Prosper202\Install\HostPause::MESSAGE, 403, ['code' => ErrorCode::INSTALL_PAUSED]);
        exit;
    }
    // A conversion signed with the account's postback signing secret, by a sender that holds no API key.
    if ($path === \Api\V3\Support\SignedConversion::PATH) {
        \Api\V3\Apps\PublicIntake::preflight(1_048_576, ['POST']);
        \Api\V3\Apps\PublicIntake::rateLimit('conversions-signed', \Api\V3\Support\SignedConversion::PER_MINUTE, 60);
        $withheld = \Api\V3\Support\AiConnect::withheldFlag($queryParams);
        if ($withheld !== null) {
            Bootstrap::errorResponse(
                $withheld . ' is not supported on ' . $path . '; it writes or does nothing',
                422,
                ['code' => ErrorCode::DRY_RUN_UNSUPPORTED]
            );
            exit;
        }
        Bootstrap::jsonResponse(\Api\V3\Support\SignedConversion::record(
            $db,
            (string) ($raw ?? ''),
            $payload,
            RequestContext::header(\Api\V3\Support\SignedConversion::TIMESTAMP),
            RequestContext::header(\Api\V3\Support\SignedConversion::SIGNATURE),
            time()
        ), 201);
        exit;
    }
    $signedInBySession = \Api\V3\SessionSignIn::applies($headers, $_COOKIE);
    $auth = $signedInBySession
        ? \Api\V3\SessionSignIn::authenticate($method, $headers, $db)
        : Auth::fromRequest($headers, $db);
    $userId = $auth->userId();
    RequestContext::setActorUserId($userId);
    RequestContext::setApiKeyRef($auth->apiKeyRef());

    // Enforce the precondition on the authenticated request itself, before
    // proposals, idempotent replays, batch dispatch or an immediate write.
    if (!\Api\V3\Support\TaskTarget::accepts($db, $userId, RequestContext::headers())) {
        Bootstrap::errorResponse(
            'Task target changed. Restore the intended installation and account, then verify with whoami.',
            409,
            ['code' => \Api\V3\ErrorCode::TASK_TARGET_MISMATCH]
        );
        exit;
    }

    // The key that authenticated removes itself, and only itself, whatever
    // its scope: so before the limits, the CLI licence gate and the scopes.
    if ($path === '/connect/revoke' && $method === 'POST') {
        if ($signedInBySession) {
            // It removes the key a request bears; a session bears none.
            Bootstrap::errorResponse('This request is signed in by its session and bears no key to revoke. Send the key in the Authorization header.', 400);
            exit;
        }
        // Its watchers end first, best effort, as on every key delete. The MCP
        // server's own give-back finds none, at the cost of one short call.
        if (!(new \Api\V3\Support\AiWatchers())->stopBeforeDelete($db, $userId, Auth::bearerKey($headers))) {
            error_log('p202: AI connect: revoke: the MCP server did not confirm that the key\'s watchers stopped');
        }
        [$connectStatus, $connectBody] = \Api\V3\Support\AiConnect::revoke($db, Auth::bearerKey($headers));
        Bootstrap::jsonResponse($connectBody, $connectStatus);
        exit;
    }

    // Any connection's key asks, whatever its scope: LicenceProof answers
    // for what that key may do.
    if ($path === '/connect/licence-proof' && $method === 'POST') {
        if ($signedInBySession) {
            Bootstrap::errorResponse('This request is signed in by its session. Send the connection\'s key in the Authorization header.', 400);
            exit;
        }
        [$connectStatus, $connectBody] = (new \Api\V3\Controllers\ConnectController($db, ServerStateStore::forInstall($db)))->licenceProof(
            $auth,
            Auth::bearerKey($headers),
            $_SERVER,
            $payload
        );
        Bootstrap::jsonResponse($connectBody, $connectStatus);
        exit;
    }
    // Built by the first route that uses it: building it reads the install's
    // id from the database, which a route that keeps no API state need not.
    $stateStoreBuilt = null;
    $stateStore = static function () use ($db, &$stateStoreBuilt): ServerStateStore {
        return $stateStoreBuilt ??= ServerStateStore::forInstall($db);
    };

    // Lightweight fixed-window rate limits for high-impact operations.
    $bucketKey = 'user:' . $userId;
    $limit = null;
    $windowSeconds = 60;
    if (str_starts_with($path, '/sync')) {
        $limit = 30;
        $bucketKey .= ':sync';
    } elseif (str_contains($path, '/bulk-upsert')) {
        $limit = 60;
        $bucketKey .= ':bulk-upsert';
    } elseif (str_contains($path, '/google-ads/')) {
        // Each of these reads Google with the account's own grant and quota.
        $limit = 10;
        $bucketKey .= ':google-ads';
    }
    $limits = $limit === null ? [] : [$bucketKey => $limit];
    if ($auth->extension() !== null) {
        // The budget its manifest declared, whatever it calls.
        $limits['extension:' . $auth->extension()->installationId] = $auth->extension()->requestsPerMinute;
    }
    foreach ($limits as $bucketKey => $limit) {
        $rate = $stateStore()->consumeRateLimit($bucketKey, $limit, $windowSeconds);
        if (!$rate['allowed']) {
            $retryAfter = max(1, (int)$rate['reset_at'] - time());
            header('Retry-After: ' . $retryAfter);
            Bootstrap::errorResponse(
                'Rate limit exceeded',
                429,
                [
                    'rate_limit' => ['limit' => $limit, 'window_seconds' => $windowSeconds],
                    'retry_after_seconds' => $retryAfter,
                ]
            );
            exit;
        }
    }

    // The Go CLI is free, but it needs an active free ClickServer licence:
    // this install's ClickServer key must be one my.prosper202.com answers as
    // valid (no paid subscription; the web sign-in asks the same question).
    // /capabilities, the API root and three diagnostic reads stay open, so the
    // CLI can explain the refusal (isCliGateExempt). When my.prosper202.com
    // can't be reached, a valid answer within the grace period still counts
    // (see CapabilitiesController::cliAccess). The PHP bin/p202 CLI is not
    // gated.
    // The check keys on the User-Agent the Go CLI sends — a licensing prompt,
    // not an access control (see isGoCliUserAgent) — and runs after the rate
    // limiter above, so a burst that is refused there never reaches
    // my.prosper202.com on a cold cache.
    $licenceGate = new \Api\V3\Controllers\CapabilitiesController($db, $userId);
    if (\Api\V3\Controllers\CapabilitiesController::isGoCliUserAgent((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))
        && !\Api\V3\Controllers\CapabilitiesController::isCliGateExempt($method, $path)
        && !$licenceGate->cliAccess()) {
        Bootstrap::errorResponse(
            $licenceGate->cliRefusal(
                \Api\V3\Controllers\CapabilitiesController::notLicensedMessage('The Prosper202 CLI is free')
            ),
            402,
            ['category' => 'licence', 'code' => ErrorCode::LICENCE]
        );
        exit;
    }

    // ── CRUD resources ───────────────────────────────────────────────
    $crudMap = [
        'campaigns'     => \Api\V3\Controllers\CampaignsController::class,
        'aff-networks'  => \Api\V3\Controllers\AffNetworksController::class,
        'ppc-networks'  => \Api\V3\Controllers\PpcNetworksController::class,
        'ppc-accounts'  => \Api\V3\Controllers\PpcAccountsController::class,
        'trackers'      => \Api\V3\Controllers\TrackersController::class,
        'landing-pages' => \Api\V3\Controllers\LandingPagesController::class,
        'text-ads'          => \Api\V3\Controllers\TextAdsController::class,
        'forecast-events'   => \Api\V3\Controllers\ForecastEventsController::class,
    ];

    // The audit log's line for a write kept in a file, which no statement shows it.
    $auditLine = static fn(\Prosper202\Audit\AuditRecord $line) => (new \Prosper202\Audit\AuditLog(new \Prosper202\Database\Connection($db)))
        ->append(RequestContext::audit(), $line);

    // The account's AI agent limits check held writes, including staged
    // applies. A signed-in person is never held.
    $agentGuard = AgentGuardGate::forRequest($db, $signedInBySession ? '' : Auth::bearerKey($headers), $userId, $signedInBySession);
    // An AI agent's delete, merge or undo waits for a person: refused where a
    // write runs, where a rule set drops a rule, and where a change is applied.
    $agentRemovals = AgentRemovals::forRequest(
        $db,
        $signedInBySession ? '' : Auth::bearerKey($headers),
        $userId,
        $signedInBySession,
        RequestContext::header(AgentRemovals::HEADER)
    );

    // ── Route definitions ────────────────────────────────────────────
    // Routes are built as a pure function of the request context: the
    // payload, the query string, and the user the write is performed as.
    // Applying a staged change rebuilds them around the recorded payload
    // and the proposer's id, so the applied write is exactly the reviewed
    // one. Nothing is swapped by reference: a handler written as an arrow
    // function captures by value at definition time and would otherwise
    // never see a later swap.
    //
    // Every {id} in a path is read with PathId::of($ctx[, 'name']): digits
    // the int cast leaves unchanged, or a 404. Read as (int) $ctx['id'],
    // DELETE /campaigns/2e0 deleted campaign 2 (PathIdsAreReadStrictlyTest).
    $buildRouters = function (array $payload, array $queryParams, int $actorUserId, ?array $approval = null)
        use ($db, $auth, $stateStore, $crudMap, $signedInBySession, $auditLine, $headers, $path, $agentGuard, $agentRemovals): array {
        // Controller factories — instantiated lazily by the router handlers.
        $crud = fn(string $class) => new $class($db, $actorUserId);

        // Single-create idempotency (Idempotency-Key): see IdempotentCreate.
        // A handler's failure spends the key only when it says its write
        // committed (WriteCommittedException); any other failure frees it.
        $idempotent = new \Api\V3\Support\IdempotentCreate($stateStore, $actorUserId);

        $router = new Router();


        // The Setup pages' role permissions (CLAUDE.md #5): every Setup page
        // asks for access_to_setup_section, and each removal for its own
        // remove_* permission as well (delete_tracker.php, aff_campaigns.php,
        // …); a delete asks for both, the remove_* first so a refusal names
        // the narrower one. The API asked for neither, so a key of a Campaign
        // viewer — a role that "changes nothing" — could create and delete
        // campaigns, while the
        // Update and attribution routes already held to their pages' rules.
        // Group middleware runs from the main match, so a dry-run preview and
        // a staged write are refused exactly as the write is (and a staged
        // change is applied with the applier's permissions). Forecast events
        // have no Setup page and stay ungated.
        $setupSection = static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_setup_section');
        };
        // A write to an app's goal (scope registration) or the account's
        // (every app's) is Setup › Mobile Apps', whose writes ask for
        // manage_attribution_models on top of Setup (MobileAppsController::
        // requireManage()); a campaign's goal is Setup › Campaigns', which
        // asks for Setup alone. $scope is the goal's, or null when there is
        // no such goal (the controller then answers 404 or 422); a scope that
        // is not 'campaign' is held to the stricter rule, so one that reads
        // as nothing known is never the laxer (CLAUDE.md #11).
        $appGoalWrite = static function (?string $scope) use ($auth, $db): void {
            if ($scope !== null && $scope !== 'campaign') {
                $auth->requirePermission($db, 'manage_attribution_models');
            }
        };
        // Each with its permission as a literal, so PreviewAuthParityTest
        // can read what a delete (and so its preview) asks for.
        $setupRemove = [
            'campaigns'     => static function () use ($auth, $db): void { $auth->requirePermission($db, 'remove_campaign'); },
            'aff-networks'  => static function () use ($auth, $db): void { $auth->requirePermission($db, 'remove_campaign_category'); },
            'ppc-networks'  => static function () use ($auth, $db): void { $auth->requirePermission($db, 'remove_traffic_source'); },
            'ppc-accounts'  => static function () use ($auth, $db): void { $auth->requirePermission($db, 'remove_traffic_source_account'); },
            'trackers'      => static function () use ($auth, $db): void { $auth->requirePermission($db, 'remove_tracker'); },
            'landing-pages' => static function () use ($auth, $db): void { $auth->requirePermission($db, 'remove_landing_page'); },
            'text-ads'      => static function () use ($auth, $db): void { $auth->requirePermission($db, 'remove_text_ad'); },
        ];
        // ── Campaign figures ─────────────────────────────────────────────
        // A role without access_to_campaign_data reads the reports, the clicks
        // and the conversions with the absolute clicks, leads and money null
        // and `masked: true` (CampaignFigures), as every report page prints
        // them as '?' (CampaignDataMask); ratios stay. RolePermissionTest
        // holds which routes pass through this.
        $campaignFigures = static function (mixed $response, array $keys) use ($auth, $db): mixed {
            if (!is_array($response) || $auth->hasPermission($db, 'access_to_campaign_data')) {
                return $response;
            }
            return \Api\V3\Support\CampaignFigures::mask($response, $keys);
        };

        $recordMoney = \Api\V3\Support\CampaignFigures::RECORD;
        $otherCurrencies = \Api\V3\Support\CampaignFigures::OTHER_CURRENCIES;
        $reportFigures = [...\Api\V3\Support\CampaignFigures::REPORT, ...$otherCurrencies];
        $splitTestFigures = \Api\V3\Support\CampaignFigures::SPLIT_TEST;
        $priceTestFigures = [...\Api\V3\Support\CampaignFigures::PRICE_TEST, ...$otherCurrencies];
        $matchFigures = [...\Api\V3\Support\CampaignFigures::MATCH_METHODS, ...$otherCurrencies];
        // The summary's own counts (people, refunds, unmatched conversions) are campaign figures too.
        $summaryFigures = [...$reportFigures, ...\Api\V3\Support\CampaignFigures::SUMMARY];

        // Every campaign with its figures for a window, the ones with no clicks
        // too. Ahead of /campaigns/{id}, which would take `overview` for an id.
        // It answers what the list and the campaign breakdown do, so a key
        // needs read scope on both.
        $router->get('/campaigns/overview', function () use ($crud, $queryParams, $auth, $setupSection, $campaignFigures, $reportFigures) {
            $setupSection();
            $auth->requireScope('reports:read');

            return $campaignFigures($crud(\Api\V3\Controllers\CampaignsController::class)->overview($queryParams), $reportFigures);
        });

        // Reads too: the Setup pages are the only place these records are
        // shown, and every one of them asks for access_to_setup_section first
        // (SetupController). The reports name a campaign or a source to any
        // role; the record itself -- its URL, payout, cost -- only Setup does
        // (the payout alone is also GET /reports/payout's, masked as the
        // reports' money, for the rankings a Campaign optimizer runs).
        // A Campaign viewer's key listed every campaign the page hid from it.
        foreach ($crudMap as $resource => $class) {
            $router->group("/$resource", function (Router $r) use ($class, $crud, $queryParams) {
                $r->get('',       fn() => $crud($class)->list($queryParams));
                $r->get('/{id}',  fn($ctx) => $crud($class)->get(PathId::of($ctx)));
            }, isset($setupRemove[$resource]) ? [$setupSection] : []);
            $router->group("/$resource", function (Router $r) use ($resource, $class, $crud, $idempotent, $payload) {
                $r->post('/bulk-upsert', fn() => $crud($class)->bulkUpsert($payload));
                $r->post('',      fn() => ['_status' => 201] + $idempotent($resource, $payload, fn() => $crud($class)->create($payload)));
                $r->put('/{id}',  fn($ctx) => $crud($class)->update(PathId::of($ctx), $payload));
            }, isset($setupRemove[$resource]) ? [$setupSection] : []);
            $router->group("/$resource", function (Router $r) use ($class, $crud) {
                $r->delete('/{id}', fn($ctx) => tap($crud($class), fn($c) => $c->delete(PathId::of($ctx))));
            }, isset($setupRemove[$resource]) ? [$setupRemove[$resource], $setupSection] : []);
        }

        // Where a Library record is used (LibraryUsage): reads, held to Setup as the records are.
        $router->group('', function (Router $r) use ($crud) {
            $r->get(
                '/campaigns/{id}/uses',
                fn($ctx) => $crud(\Api\V3\Controllers\CampaignsController::class)->uses(PathId::of($ctx))
            );
            $r->get(
                '/aff-networks/{id}/uses',
                fn($ctx) => $crud(\Api\V3\Controllers\AffNetworksController::class)->uses(PathId::of($ctx))
            );
            $r->get(
                '/ppc-networks/{id}/uses',
                fn($ctx) => $crud(\Api\V3\Controllers\PpcNetworksController::class)->uses(PathId::of($ctx))
            );
            $r->get(
                '/ppc-accounts/{id}/uses',
                fn($ctx) => $crud(\Api\V3\Controllers\PpcAccountsController::class)->uses(PathId::of($ctx))
            );
            $r->get(
                '/landing-pages/{id}/uses',
                fn($ctx) => $crud(\Api\V3\Controllers\LandingPagesController::class)->uses(PathId::of($ctx))
            );
            $r->get(
                '/text-ads/{id}/uses',
                fn($ctx) => $crud(\Api\V3\Controllers\TextAdsController::class)->uses(PathId::of($ctx))
            );
        }, [$setupSection]);

        // A campaign's unit economics, which its target bids are worked out
        // from (GET /reports/bids): Setup › Campaigns' record, held to its
        // permission. PATCH changes the figures it names; null clears one.
        $router->group('/campaigns', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\BidsController::class;
            $r->get('/{id}/economics', fn($ctx) => $crud($cls)->economics(PathId::of($ctx)));
            $r->patch('/{id}/economics', fn($ctx) => $crud($cls)->updateEconomics(PathId::of($ctx), $payload));
        }, [$setupSection]);

        // A new campaign's parts and its link, in one transaction. Scope and
        // the AI agent limits are asked for each kind of record it creates
        // (writtenAreas()). ?dry_run=1 answers what would be created and
        // spends no Idempotency-Key. The network's postback URL is added
        // after the answer is recorded, its token only for the caller who
        // sent this request itself and may write conversions.
        $router->group('/campaigns', function (Router $r) use ($crud, $idempotent, $payload, $queryParams, $auth, $path): void {
            $r->post('/setup', function () use ($crud, $idempotent, $payload, $queryParams, $auth, $path): array {
                $setup = fn(bool $dryRun): array => $crud(\Api\V3\Controllers\CampaignsController::class)->setup($payload, $dryRun);

                $templates = \Api\V3\Controllers\SetupTemplatesController::class;
                $preview = writeDryRunRequested($queryParams);

                return $crud($templates)->withPostback(
                    $preview ? $setup(true) : ['_status' => 201] + $idempotent('campaigns/setup', $payload, fn() => $setup(false)),
                    match (true) {
                        $preview => $templates::PREVIEW,
                        // Applying a proposal runs this route under the apply route's path.
                        $path !== '/campaigns/setup' => $templates::PROPOSED,
                        !$auth->hasScope('conversions:write') => $templates::TOKEN_WITHHELD,
                        default => null,
                    }
                );
            });
        }, [$setupSection]);

        // The setup templates, with the account's postback URL for each network.
        $router->group('/setup', function (Router $r) use ($crud, $queryParams, $auth): void {
            $templates = \Api\V3\Controllers\SetupTemplatesController::class;
            $r->get('/templates', fn() => $crud($templates)->list($queryParams, $auth->hasScope('conversions:write')));
        }, [$setupSection]);

        // A copy of a campaign, read and written in one transaction. ?dry_run=1
        // answers the copy as it would be stored; it spends no Idempotency-Key.
        $router->group('/campaigns', function (Router $r) use ($crud, $idempotent, $payload, $queryParams) {
            $r->post('/{id}/clone', function ($ctx) use ($crud, $idempotent, $payload, $queryParams): array {
                $id = PathId::of($ctx);
                $clone = fn(bool $dryRun): array => $crud(\Api\V3\Controllers\CampaignsController::class)->cloneCampaign($id, $payload, $dryRun);

                return writeDryRunRequested($queryParams)
                    ? $clone(true)
                    : ['_status' => 201] + $idempotent("campaigns/$id/clone", $payload, fn() => $clone(false));
            });
        }, [$setupSection]);

        // Setup › Check Ad Copy: pasted copy or saved text ads checked against
        // the platforms' limits and rules. Stores nothing (a read scope suffices,
        // below), no preview and nothing to stage.
        $router->group('/text-ads', function (Router $r) use ($crud, $payload) {
            $r->post('/check-copy', fn() => $crud(\Api\V3\Controllers\TextAdsController::class)->checkCopy($payload));
        }, [$setupSection]);

        // Tracker sub-resource: Setup › Get Links' link.
        $router->group('/trackers', function (Router $r) use ($crud, $queryParams, $payload) {
            $r->get('/{id}/url', fn($ctx) => $crud(\Api\V3\Controllers\TrackersController::class)->getTrackingUrl(PathId::of($ctx), $queryParams));
            // Setup › Check Links: links as an ad platform is handed them,
            // held to this account's trackers. Reads only: no preview, not stageable.
            $r->post(
                '/check-links',
                fn() => $crud(\Api\V3\Controllers\TrackersController::class)->checkLinks($payload)
            );
        }, [$setupSection]);

        // ── Setup: its code, a traffic source's variables, an account's pixels
        // Get LP Code, Postback / Pixel, and Traffic Sources' custom
        // variables and account pixels: what those pages hand out and edit,
        // built by the classes the pages build theirs with
        // (Prosper202\Setup\LandingPageCode, PostbackCode) and held to the
        // pages' rules. Every route asks for access_to_setup_section
        // ($setupSection, above), reads included: these pages are the only
        // place the code, the variables and the pixels are shown. Removing
        // a traffic source's variable asks for remove_traffic_source as well,
        // the narrower first, as the deletes above do: the variables dialog
        // refuses a save that leaves one out without it. Registered before the
        // /conversions routes, whose GET /conversions/{id} would otherwise
        // answer GET /conversions/postback-code. SetupRoutesPermissionTest
        // holds all of this.
        $router->group('', function (Router $r) use ($crud, $queryParams, $payload, $auth, $stateStore, $signedInBySession) {
            $code = \Api\V3\Controllers\SetupCodeController::class;
            $r->get('/landing-pages/{id}/code', fn($ctx) => $crud($code)->landingPageCode(PathId::of($ctx), $queryParams));
            // "Check my page": fetches the page and keeps the answer. Not stageable (it changes no setup), and no preview.
            // Counted by the key that authenticated (LandingPageCheckLimit): a read-only key is no fetch loop.
            $r->post('/landing-pages/{id}/check', fn($ctx) => $crud($code)->landingPageCheck(
                PathId::of($ctx),
                $queryParams,
                $payload,
                // A session is counted by its user: a key's ref is a hex digest, so the two never share a count.
                new \Api\V3\Support\LandingPageCheckLimit($stateStore(), $signedInBySession ? 'session:' . $auth->userId() : $auth->apiKeyRef())
            ));
            // The postback token rides in the URLs only for a key that may write conversions.
            $r->get('/conversions/postback-code', fn() => $crud($code)->postbackCode($queryParams, null, $auth->hasScope('conversions:write')));
        }, [$setupSection]);
        // "Is my tracking working?": what the account's records say, and a test
        // click, postback and conversion through this install's own endpoints.
        // The read shows clicks and conversions, so it needs read scope on both;
        // the kinds of record a check writes are writtenAreas()'. Not stageable, and
        // no preview: a check changes no setup and no report.
        $router->group('/setup', function (Router $r) use ($crud, $queryParams, $payload, $auth, $stateStore, $actorUserId) {
            $cls = \Api\V3\Controllers\TrackingCheckController::class;
            $r->get('/tracking-check', function () use ($crud, $cls, $auth, $queryParams): array {
                $auth->requireScope('clicks:read');
                $auth->requireScope('conversions:read');

                return $crud($cls)->show($queryParams);
            });
            // How far the account is from its first conversion. It names one record of each kind.
            $r->get('/progress', function () use ($crud, $auth, $queryParams): array {
                foreach (['ppc-accounts', 'campaigns', 'trackers', 'clicks', 'conversions'] as $area) {
                    $auth->requireScope($area . ':read');
                }

                return $crud(\Api\V3\Controllers\SetupProgressController::class)->show($queryParams);
            });
            $r->post('/tracking-check', fn() => $crud($cls)->run(
                $payload,
                new \Api\V3\Support\TrackingCheckLimit($stateStore(), $actorUserId),
                $queryParams
            ));
        }, [$setupSection]);
        // Postback authentication: what Account › API Integrations asks for,
        // as the page does. The read too needs conversions:write: it hands out
        // the token and the signing secret, which record and reverse conversions
        // under the modes that require them.
        $router->group('/conversions/postback-auth', function (Router $r) use ($crud, $idempotent, $payload) {
            $cls = \Api\V3\Controllers\PostbackAuthController::class;
            $r->get('', fn() => $crud($cls)->show());
            // Who a stricter mode would refuse, from the inbound log.
            $r->get('/readiness', fn() => $crud($cls)->readiness());
            $r->put('', fn() => $crud($cls)->update($payload));
            $r->post('/rotate', fn() => $crud($cls)->withCredentials($idempotent('conversions/postback-auth/rotate', $payload,
                fn() => $cls::withoutCredentials($crud($cls)->rotate($payload)))));
        }, [static function () use ($auth, $db): void {
            $auth->requireScope('conversions:write');
            $auth->requirePermission($db, 'access_to_api_integrations');
        }]);
        // Saved postbacks: the same access, reads included, for the same reason.
        // apply-mode previews with ?dry_run=1; none is stageable (a create and a
        // rotation answer with credentials, which no stored change may hold).
        $router->group('/conversions/postbacks', function (Router $r) use ($crud, $idempotent, $payload, $queryParams) {
            $cls = \Api\V3\Controllers\SavedPostbacksController::class;
            $r->get('', fn() => $crud($cls)->list());
            $r->post('', fn() => ['_status' => 201] + $crud($cls)->withCredentials($idempotent('conversions/postbacks', $payload,
                fn() => $cls::withoutCredentials($crud($cls)->create($payload)))));
            $r->post('/apply-mode', fn() => $crud($cls)->applyMode($payload, writeDryRunRequested($queryParams)));
            $r->get('/{id}', fn($ctx) => $crud($cls)->get(PathId::of($ctx)));
            $r->put('/{id}', fn($ctx) => $crud($cls)->update(PathId::of($ctx), $payload));
            $r->delete('/{id}', fn($ctx) => tap($crud($cls), fn($c) => $c->delete(PathId::of($ctx))));
            $r->get('/{id}/readiness', fn($ctx) => $crud($cls)->readiness(PathId::of($ctx)));
            $r->post('/{id}/rotate', fn($ctx) => $crud($cls)->withCredentials($idempotent('conversions/postbacks/' . PathId::of($ctx) . '/rotate', $payload,
                fn() => $cls::withoutCredentials($crud($cls)->rotate(PathId::of($ctx), $payload)))));
        }, [static function () use ($auth, $db): void {
            $auth->requireScope('conversions:write');
            $auth->requirePermission($db, 'access_to_api_integrations');
        }]);
        // Setup › Traffic Sources' "Add ChatGPT Ads": the source, an account
        // and its two variables, or what an existing ChatGPT Ads source lacks
        // (Prosper202\Setup\ChatGptAdsSource). Idempotent by itself: 201 when
        // the source was made, 200 when it was already there. The page asks
        // for Setup alone, as adding a source does. It also makes a traffic
        // source account, so a scoped key needs ppc-accounts:write as well as
        // the ppc-networks:write its path asks for (CLAUDE.md #5).
        $router->group('/ppc-networks', function (Router $r) use ($crud, $payload) {
            $r->post('/chatgpt-ads', function () use ($crud, $payload): array {
                $answer = $crud(\Api\V3\Controllers\PpcNetworksController::class)->addChatGptAds($payload);

                return ['_status' => $answer['data']['source_created'] ? 201 : 200] + $answer;
            });
        }, [$setupSection, static function () use ($auth): void { $auth->requireScope('ppc-accounts:write'); }]);
        $router->group('/ppc-networks/{id}/variables', function (Router $r) use ($crud, $idempotent, $payload) {
            $vars = \Api\V3\Controllers\PpcNetworkVariablesController::class;
            $r->get('', fn($ctx) => $crud($vars)->list(PathId::of($ctx)));
            $r->post('', fn($ctx) => ['_status' => 201] + $idempotent('ppc-networks/' . PathId::of($ctx) . '/variables', $payload, fn() => $crud($vars)->create(PathId::of($ctx), $payload)));
            $r->put('/{variableId}', fn($ctx) => $crud($vars)->update(PathId::of($ctx), PathId::of($ctx, 'variableId'), $payload));
        }, [$setupSection]);
        $router->group('/ppc-networks/{id}/variables', function (Router $r) use ($crud) {
            $vars = \Api\V3\Controllers\PpcNetworkVariablesController::class;
            $r->delete('/{variableId}', fn($ctx) => tap($crud($vars), fn($c) => $c->delete(PathId::of($ctx), PathId::of($ctx, 'variableId'))));
        }, [$setupRemove['ppc-networks'], $setupSection]);
        $router->group('/ppc-accounts/{id}/pixels', function (Router $r) use ($crud, $idempotent, $payload) {
            $pixels = \Api\V3\Controllers\PpcAccountPixelsController::class;
            $r->get('', fn($ctx) => $crud($pixels)->list(PathId::of($ctx)));
            $r->post('', fn($ctx) => ['_status' => 201] + $idempotent('ppc-accounts/' . PathId::of($ctx) . '/pixels', $payload, fn() => $crud($pixels)->create(PathId::of($ctx), $payload)));
            $r->put('/{pixelId}', fn($ctx) => $crud($pixels)->update(PathId::of($ctx), PathId::of($ctx, 'pixelId'), $payload));
            $r->delete('/{pixelId}', fn($ctx) => tap($crud($pixels), fn($c) => $c->delete(PathId::of($ctx), PathId::of($ctx, 'pixelId'))));
        }, [$setupSection]);

        // ── Clicks (read-only) ───────────────────────────────────────────
        $router->get('/clicks', fn() => $campaignFigures($crud(\Api\V3\Controllers\ClicksController::class)->list($queryParams), $recordMoney));
        $router->get('/clicks/{id}', fn($ctx) => $campaignFigures($crud(\Api\V3\Controllers\ClicksController::class)->get(PathId::of($ctx)), $recordMoney));
        // A click's conversions, each with whether it counts toward the
        // click's value. It is the clicks area by path and shows conversion
        // rows, so a key needs read scope on both.
        $router->get('/clicks/{id}/conversions', function ($ctx) use ($crud, $auth, $campaignFigures, $recordMoney) {
            $auth->requireScope('conversions:read');
            return $campaignFigures($crud(\Api\V3\Controllers\ClicksController::class)->conversions(PathId::of($ctx)), $recordMoney);
        });

        // "Not fraud" on a click IPQualityScore filtered (Visitors' button):
        // the click and the account's other clicks from its address count
        // again, and the address goes on the click filter list as always
        // count. It writes that list, so it asks what Personal Settings'
        // Click filter card asks. Not stageable, and no preview.
        $router->post('/clicks/{id}/not-fraud', function ($ctx) use ($crud, $auth, $db, $payload) {
            $auth->requirePermission($db, 'access_to_personal_settings');
            return $crud(\Api\V3\Controllers\ClicksController::class)->notFraud(PathId::of($ctx), $payload);
        });

        // ── Conversions ──────────────────────────────────────────────────
        // Reading is the click's conversions panel's (no permission; money
        // masked). Recording one is what Update › Subids does, and removing
        // one what Update › Delete Subids does, so they ask what those pages
        // ask ($updateSection, below; delete_individual_subids first for a
        // removal). They asked for nothing: any role's key recorded and
        // deleted conversions.
        $updateSection = static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_update_section');
        };
        // The offline conversion import files (Setup › Offline Conversions):
        // every conversion's value, which a role without campaign data is
        // not shown, and a CSV that cannot be masked as the JSON reads are,
        // so the role is refused. Before /{id}, which would read the segment
        // as an id.
        $router->group('/conversions', function (Router $r) use ($crud, $queryParams) {
            $cls = \Api\V3\Controllers\OfflineConversionsController::class;
            $r->get('/offline-export', fn() => $crud($cls)->export($queryParams));
            $r->get('/offline-export/summary', fn() => $crud($cls)->summary($queryParams));
        }, [static function () use ($auth, $db): void { $auth->requirePermission($db, 'access_to_campaign_data'); }]);
        // Setup › Inbound Log: asked as the page asks; an admin also sees the requests no account was found for.
        $router->group('/conversions', function (Router $r) use ($db, $auth, $actorUserId, $queryParams) {
            $r->get('/inbound-log', fn() => (new \Api\V3\Controllers\InboundLogController(
                $db,
                $actorUserId,
                $auth->hasPermission($db, 'add_users'),
                \Prosper202\PaymentNotification\Shopify\ShopifyWebhookSecret::accountStores(
                    new \Prosper202\Database\Connection($db),
                    $actorUserId
                )
            ))->list($queryParams));
            // Of those, what an edge accepted from the network and nothing recorded.
            $r->get('/undelivered', fn() => (new \Api\V3\Controllers\InboundLogController(
                $db,
                $actorUserId,
                $auth->hasPermission($db, 'add_users')
            ))->undelivered($queryParams));
        }, [static function () use ($auth, $db): void { $auth->requirePermission($db, 'access_to_setup_section'); }]);
        // "Record it now": a refused postback's conversion, recorded from the log. It writes a
        // conversion, so it asks what POST /conversions asks beside the log's own permission.
        $router->group('/conversions', function (Router $r) use ($db, $actorUserId) {
            $r->post('/inbound-log/{id}/record', fn($ctx) => (new \Api\V3\Controllers\InboundLogController($db, $actorUserId, false))
                ->recordNow(PathId::of($ctx)));
        }, [static function () use ($auth, $db): void { $auth->requirePermission($db, 'access_to_setup_section'); }, $updateSection]);
        // The postbacks answered before they were recorded: seen and tried again as the log's are.
        $router->group('/conversions', function (Router $r) use ($db, $actorUserId, $queryParams) {
            $r->get('/postback-queue', fn() => (new \Api\V3\Controllers\PostbackQueueController($db, $actorUserId))->show($queryParams));
        }, [static function () use ($auth, $db): void { $auth->requirePermission($db, 'access_to_setup_section'); }]);
        $router->group('/conversions', function (Router $r) use ($db, $actorUserId, $payload) {
            $r->post('/postback-queue/retry', fn() => (new \Api\V3\Controllers\PostbackQueueController($db, $actorUserId))->retry($payload));
        }, [static function () use ($auth, $db): void { $auth->requirePermission($db, 'access_to_setup_section'); }, $updateSection]);
        // The Shopify refunds Setup › Inbound Log lists above the log, asked
        // as the page asks (RefundAccess): seen by a Setup role or the role
        // that runs the Shopify connection on Account › API Integrations;
        // recorded or closed, which writes the sale's ledger, by Setup with
        // Update, or by that role. Before /{id}.
        $refundAccess = static fn (string $permission): bool => $auth->hasPermission($db, $permission);
        $shopifyRefundsSeen = static function () use ($refundAccess): void {
            if (!\Prosper202\PaymentNotification\Shopify\RefundAccess::maySee($refundAccess)) {
                throw new AuthException(\Prosper202\PaymentNotification\Shopify\RefundAccess::SEE_REFUSED, 403);
            }
        };
        $shopifyRefundsSettled = static function () use ($refundAccess): void {
            if (!\Prosper202\PaymentNotification\Shopify\RefundAccess::maySettle($refundAccess)) {
                throw new AuthException(\Prosper202\PaymentNotification\Shopify\RefundAccess::SETTLE_REFUSED, 403);
            }
        };
        $router->group('/conversions', function (Router $r) use ($db, $actorUserId, $queryParams) {
            $cls = \Api\V3\Controllers\ShopifyRefundsController::class;
            $r->get('/shopify-refunds', fn() => (new $cls($db, $actorUserId))->list($queryParams));
        }, [$shopifyRefundsSeen]);
        $router->group('/conversions', function (Router $r) use ($db, $actorUserId, $payload) {
            $cls = \Api\V3\Controllers\ShopifyRefundsController::class;
            $r->post('/shopify-refunds/{id}/record', fn($ctx) => (new $cls($db, $actorUserId))
                ->takeBack(PathId::of($ctx), $payload));
            $r->post('/shopify-refunds/{id}/close', fn($ctx) => (new $cls($db, $actorUserId))
                ->close(PathId::of($ctx), $payload));
        }, [$shopifyRefundsSettled]);
        // The revenue uploads, a page of the Update section like the upload
        // itself (below); before /{id}, which would read the segment as an id.
        $router->group('/conversions', function (Router $r) use ($crud, $queryParams) {
            $cls = \Api\V3\Controllers\UpdateController::class;
            $r->get('/uploads', fn() => $crud($cls)->listUploads($queryParams));
        }, [$updateSection]);
        $router->group('/conversions', function (Router $r) use ($crud, $queryParams, $campaignFigures, $recordMoney, $matchFigures) {
            $cls = \Api\V3\Controllers\ConversionsController::class;
            $r->get('',        fn() => $campaignFigures($crud($cls)->list($queryParams), $recordMoney));
            // Before /{id}, which would read the segment as an id.
            $r->get('/match-methods', fn() => $campaignFigures($crud($cls)->matchMethods($queryParams), $matchFigures));
            $r->get('/{id}',   fn($ctx) => $campaignFigures($crud($cls)->get(PathId::of($ctx)), $recordMoney));
        });
        $router->group('/conversions', function (Router $r) use ($crud, $idempotent, $payload) {
            $cls = \Api\V3\Controllers\ConversionsController::class;
            $r->post('',       fn() => ['_status' => 201] + $idempotent('conversions', $payload, fn() => $crud($cls)->create($payload)));
        }, [$updateSection]);
        $router->group('/conversions', function (Router $r) use ($crud) {
            $cls = \Api\V3\Controllers\ConversionsController::class;
            $r->delete('/{id}', fn($ctx) => tap($crud($cls), fn($c) => $c->delete(PathId::of($ctx))));
        }, [static function () use ($auth, $db): void { $auth->requirePermission($db, 'delete_individual_subids'); }, $updateSection]);

        // ── Update (the UI's Update section, tracking202/update/) ────────
        // Update CPC, Update Subids, Delete Subids, Reset Campaign Subids and
        // Upload Revenue Reports, through the pages' own domain code
        // (Prosper202\Update, RevenueUploadImporter). Gated by the pages' role
        // permissions (one permission check per operation on every surface,
        // CLAUDE.md #5): access_to_update_section on every route, and
        // delete_individual_subids as well to delete subids by list, as
        // delete-subids.php asks. `?dry_run=1` previews through the same
        // handler, after the same checks, and writes nothing. None is
        // stageable: a report travels in the body (up to 8 MB), and a CPC
        // write confirms a count taken moments before.
        // UpdateRoutesPermissionTest holds all of this. ($updateSection is
        // defined above, with the conversions it also gates.)
        $router->group('/clicks', function (Router $r) use ($crud, $payload, $queryParams, $auth, $db) {
            $r->post('/cpc', fn() => $crud(\Api\V3\Controllers\UpdateController::class)->cpc($payload, writeDryRunRequested($queryParams)));
            // Deleting clicks with their conversions and goal outcomes is
            // Delete Subids' act on whole clicks, so it asks what that asks,
            // and conversions:write besides clicks:write. `?dry_run=1`
            // previews. Not stageable.
            $r->post('/delete', function () use ($crud, $payload, $queryParams, $auth, $db) {
                $auth->requirePermission($db, 'delete_individual_subids');
                $auth->requireScope('conversions:write');
                return $crud(\Api\V3\Controllers\ClicksController::class)->delete($payload, writeDryRunRequested($queryParams));
            });
        }, [$updateSection]);
        // ── Privacy: one person's data, exported or deleted ──────────────
        // It answers names, addresses and amounts, so it asks what the LTV
        // customer reads ask; deleting asks what a click deletion asks too.
        $router->group('/privacy', function (Router $r) use ($db, $auth, $actorUserId, $payload, $queryParams, $updateSection, $signedInBySession, $headers) {
            $make = static fn() => new \Api\V3\Controllers\PrivacyController($db, $actorUserId, $signedInBySession
                ? 'signed in as user ' . $auth->userId()
                : 'API key of user ' . $auth->userId() . ': '
                    . AgentGuardGate::forRequest($db, Auth::bearerKey($headers), $actorUserId, false)->callerLabel());
            $r->get('/requests', fn() => $make()->requests($queryParams));
            $r->post('/requests/dismiss', function () use ($make, $payload, $updateSection) {
                $updateSection();
                return $make()->dismiss($payload);
            });
            $r->post('/export', fn() => $make()->export($payload));
            $r->post('/delete', function () use ($make, $auth, $db, $payload, $queryParams, $updateSection) {
                $updateSection();
                $auth->requirePermission($db, 'delete_individual_subids');
                return $make()->delete($payload, writeDryRunRequested($queryParams));
            });
        }, [static function () use ($auth, $db): void { $auth->requirePermission($db, 'access_to_campaign_data'); }]);
        // ── Spend ledger: what each ad platform billed per ad per hour ───
        // It replaces click CPCs in the reports, so writing it asks for the
        // Update section as POST /clicks/cpc does; `?dry_run=1` previews.
        // Reading it shows money and clicks, masked as the reports' are.
        $spendFigures = \Api\V3\Support\CampaignFigures::SPEND;
        $platformConversionFigures = \Api\V3\Support\CampaignFigures::PLATFORM_CONVERSIONS;
        $router->group('/spend-ledger', function (Router $r) use ($crud, $payload, $queryParams) {
            $r->post('', fn() => $crud(\Api\V3\Controllers\SpendLedgerController::class)->write($payload, writeDryRunRequested($queryParams)));
        }, [$updateSection]);
        $router->get('/spend-ledger', fn() => $campaignFigures($crud(\Api\V3\Controllers\SpendLedgerController::class)->read($queryParams), $spendFigures));
        $router->get('/spend-ledger/conversions', fn() => $campaignFigures($crud(\Api\V3\Controllers\PlatformConversionsController::class)->list($queryParams), $platformConversionFigures));
        // Each ChatGPT Ads connection's hourly spend pull (off until turned
        // on): Setup's, like the connections themselves.
        $router->group('/spend-ledger/sync', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\SpendSyncController::class;
            $r->get('',                    fn() => $crud($cls)->list());
            $r->put('/{id}',               fn($ctx) => $crud($cls)->update(PathId::of($ctx), $payload));
            $r->post('/{id}/run',          fn($ctx) => $crud($cls)->run(PathId::of($ctx), $payload));
        }, [$setupSection]);
        $router->group('/conversions', function (Router $r) use ($crud, $payload, $queryParams, $auth, $db) {
            $cls = \Api\V3\Controllers\UpdateController::class;
            $r->post('/subids',        fn() => $crud($cls)->markSubids($payload, writeDryRunRequested($queryParams)));
            $r->post('/subids/delete', function () use ($crud, $cls, $payload, $queryParams, $auth, $db) {
                $auth->requirePermission($db, 'delete_individual_subids');
                return $crud($cls)->deleteSubids($payload, writeDryRunRequested($queryParams));
            });
            $r->post('/subids/reset',  fn() => $crud($cls)->resetSubids($payload, writeDryRunRequested($queryParams)));
            $r->post('/uploads',       fn() => $crud($cls)->uploadRevenue($payload, writeDryRunRequested($queryParams)));
            // The upload's inverse, asked as the upload is.
            $r->post('/uploads/{id}/undo', fn($ctx) => $crud($cls)->undoUpload(PathId::of($ctx), $payload, writeDryRunRequested($queryParams)));
        }, [$updateSection]);

        // ── Reports ──────────────────────────────────────────────────────
        // Overview and Analyze ask for no permission; a role without
        // access_to_campaign_data gets them masked ($campaignFigures).
        $payoutFigures = \Api\V3\Support\CampaignFigures::PAYOUT;
        $lateSalesFigures = [...$reportFigures, ...\Api\V3\Support\CampaignFigures::LATE_SALES];
        // A breakdown's goal funnel (`goals`) names the account's goals and
        // counts their outcomes, which GET /goals/{id}/outcomes answers: it
        // asks what that route asks (goals:read, Setup), and its counts are
        // masked with the clicks and leads.
        $breakdownFigures = [...$reportFigures, ...\Api\V3\Support\CampaignFigures::GOAL_FUNNEL];
        $router->group('/reports', function (Router $r) use (
            $actorUserId,
            $crud,
            $queryParams,
            $campaignFigures,
            $reportFigures,
            $summaryFigures,
            $payoutFigures,
            $lateSalesFigures,
            $breakdownFigures,
            $auth,
            $db,
            $payload,
            $setupSection
        ) {
            $cls = \Api\V3\Controllers\ReportsController::class;
            $r->get('/summary',    fn() => $campaignFigures($crud($cls)->summary($queryParams), $summaryFigures));
            $r->get('/breakdown', function () use (
                $crud,
                $cls,
                $queryParams,
                $campaignFigures,
                $breakdownFigures,
                $auth,
                $setupSection
            ) {
                if (($queryParams['goals'] ?? '') !== '') {
                    $auth->requireScope('goals:read');
                    $setupSection();
                }
                // Its rows name conversions, as GET /conversions does.
                if ($cls::readsConversions($queryParams)) {
                    $auth->requireScope('conversions:read');
                }
                return $campaignFigures($crud($cls)->breakdown($queryParams), $breakdownFigures);
            });
            $r->get('/timeseries', fn() => $campaignFigures($crud($cls)->timeseries($queryParams), $reportFigures));
            $r->get('/daypart',    fn() => $campaignFigures($crud($cls)->daypart($queryParams), $reportFigures));
            $r->get('/weekpart',   fn() => $campaignFigures($crud($cls)->weekpart($queryParams), $reportFigures));
            $r->get('/groups', function () use ($crud, $cls, $queryParams, $campaignFigures, $reportFigures, $auth) {
                if ($cls::readsConversions($queryParams)) {
                    $auth->requireScope('conversions:read');
                }
                return $campaignFigures($crud($cls)->groups($queryParams), $reportFigures);
            });
            $r->get('/late-sales', fn() => $campaignFigures($crud($cls)->lateSales($queryParams), $lateSalesFigures));
            // A campaign's payout, which the rankings price clicks with: the
            // reports' to read, since GET /campaigns/{id} is Setup's.
            $r->get('/payout',     fn() => $campaignFigures($crud($cls)->payout($queryParams), $payoutFigures));
            // Each location's chance of beating the target and the bid change
            // it earns name every location's results: asked for, not masked,
            // as Analyze › Geo Confidence is.
            $r->get('/geo', function () use ($crud, $cls, $queryParams, $auth, $db) {
                $auth->requirePermission($db, 'access_to_campaign_data');
                return $crud($cls)->geo($queryParams);
            });
            // A report to hand a client is the campaign data itself (a masked
            // copy would still say which campaigns lose): asked for, not
            // masked, as Analyze › Client Report is.
            $r->get('/client', function () use ($crud, $cls, $queryParams, $auth, $db) {
                $auth->requirePermission($db, 'access_to_campaign_data');
                return $crud($cls)->clientReport($queryParams);
            });
            // The Monday brief, as Account › Weekly brief shows it: campaign
            // data in every line, so asked for as the client report is.
            $r->get('/weekly-brief', function () use ($queryParams, $auth, $db, $actorUserId) {
                $auth->requirePermission($db, 'access_to_campaign_data');
                return (new \Api\V3\Controllers\WeeklyBriefController($db))->brief($actorUserId, $auth, $queryParams);
            });
            // The wasted money and the rows to cut are campaign data through
            // and through (a masked answer would still name every loser and
            // its odds): asked for, not masked, as Analyze › Wasted Spend is.
            $r->get('/waste', function () use ($crud, $cls, $queryParams, $auth, $db) {
                $auth->requirePermission($db, 'access_to_campaign_data');
                return $crud($cls)->waste($queryParams);
            });
            // A campaign's target bids (BidReport): priced from its payout,
            // income and customers, so a role that does not see the
            // campaign's figures is refused rather than shown them masked.
            $r->get('/bids', function () use ($crud, $queryParams, $auth, $db) {
                $auth->requirePermission($db, 'access_to_campaign_data');
                return $crud(\Api\V3\Controllers\BidsController::class)->bids($queryParams);
            });
            // How big a split test has to be, from the figures given
            // (TestPlansController): a calculator, reading no account data
            // but the account's zone for today's date.
            $r->get('/test-plan',  fn() => $crud(\Api\V3\Controllers\TestPlansController::class)->calculator($queryParams));
            // Which ads are wearing out and when to have the next one live:
            // spend and cost per sale throughout, so campaign data.
            $r->get('/fatigue', function () use ($crud, $queryParams, $auth, $db) {
                $auth->requirePermission($db, 'access_to_campaign_data');
                return $crud(\Api\V3\Controllers\FatigueController::class)->fatigue($queryParams);
            });
            // Learn the account's fatigue settings from its ledger now (the
            // hourly cron does so weekly). It rewrites what the report reads
            // with, as POST /spend-ledger and /clicks/cpc rewrite its figures,
            // so it needs their permission ($updateSection's), and reads
            // campaign data to learn.
            $r->post('/fatigue/learn', function () use ($crud, $payload, $auth, $db) {
                $auth->requirePermission($db, 'access_to_update_section');
                $auth->requirePermission($db, 'access_to_campaign_data');
                return $crud(\Api\V3\Controllers\FatigueController::class)->learn($payload);
            });
            // Budget moves are drawn from spend and revenue, so there is no
            // masked version: the answer is the money (RolePermissionTest).
            $r->get('/budget-curves', function () use ($auth, $db, $crud, $queryParams) {
                $auth->requirePermission($db, 'access_to_campaign_data');
                return $crud(\Api\V3\Controllers\BudgetCurvesController::class)->curves($queryParams);
            });
            // Each flagged address with its clicks and what they cost, the
            // review request and the exclusion lists: the visitors' addresses
            // and the money would still say what masked figures hide, so it
            // is asked for, as Analyze › Bot Clicks is.
            $r->get('/bot-clicks', function () use ($crud, $cls, $queryParams, $auth, $db) {
                $auth->requirePermission($db, 'access_to_campaign_data');
                return $crud($cls)->botClicks($queryParams);
            });
            // Each hour's odds against the target and the schedule to paste
            // are campaign data through and through (masked figures would
            // still say which hours lose): asked for, not masked, as
            // Analyze › Hour by Day is.
            $r->get('/hour-by-day', function () use ($crud, $cls, $queryParams, $auth, $db) {
                $auth->requirePermission($db, 'access_to_campaign_data');
                return $crud($cls)->hourByDay($queryParams);
            });
        });
        // What each ad platform claims beside each source's own conversions,
        // revenue and cost: campaign data through and through, so asked for,
        // not masked, as Analyze › Platform Claims is.
        $router->get('/reports/claims', function () use ($crud, $queryParams, $auth, $db) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            return $crud(\Api\V3\Controllers\PlatformClaimsController::class)->claims($queryParams);
        });
        // This month's spend pace against a budget and a target, from the
        // account's own days: campaign data, so asked for and not masked, as
        // Overview › Pacing is.
        $router->get('/reports/pacing', function () use ($crud, $queryParams, $auth, $db) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            return $crud(\Api\V3\Controllers\PacingController::class)->pacing($queryParams);
        });

        // Analyze › Account Health: a Google Ads export checked against the
        // health rules, its waste judged on a traffic source's tracked sales
        // when one is named. Campaign data, so asked for, not masked. Stores
        // nothing (a read scope suffices, below); no preview, nothing to stage.
        $router->post('/reports/account-health', function () use ($crud, $payload, $auth, $db) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            return $crud(\Api\V3\Controllers\AccountHealthController::class)->check($payload);
        });
        // What each traffic source's spend adds to total sales, from the
        // account's own weeks: campaign data, so asked for and not masked, as
        // Overview › Channel mix is.
        $router->get('/reports/channel-mix', function () use ($crud, $queryParams, $auth, $db) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            return $crud(\Api\V3\Controllers\ChannelMixController::class)->channelMix($queryParams);
        });
        // Sales of visitors who refused tracking, counted by day and campaign
        // with no visitor kept: counts and money throughout, so asked for and
        // not masked, as Overview › Untracked Sales is.
        $router->get('/reports/refused-sales', function () use ($crud, $queryParams, $auth, $db) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            return $crud(\Api\V3\Controllers\RefusedSalesController::class)->refusedSales($queryParams);
        });
        // Retention and lifetime value by first-payment month, per cohort or
        // traffic source: counts and money, no customer's details, so it is
        // the reports'. Revenue a role without access_to_campaign_data would
        // see masked is refused, not masked.
        $router->get('/reports/cohort-curves', function () use ($crud, $queryParams, $auth, $db) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            return $crud(\Api\V3\Controllers\CohortCurvesController::class)->curves($queryParams);
        });

        // Payback months and LTV:CAC per traffic source: the reports' cost
        // beside per-source revenue, churn and expansion, and no customer's
        // details, so it is the reports' (an AI connection reads it without
        // Customer LTV's customer records). Money that a role without
        // access_to_campaign_data would see masked is refused, not masked.
        $router->get('/reports/payback', function () use ($crud, $queryParams, $auth, $db) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            return $crud(\Api\V3\Controllers\PaybackController::class)->payback($queryParams);
        });
        // Fit the account's payback model from its own data now, as the
        // hourly maintenance does once a day. It stores a model and changes
        // no record, so it is a reports write.
        $router->post('/reports/payback/learning', function () use ($crud, $queryParams, $payload, $auth, $db) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            return $crud(\Api\V3\Controllers\PaybackController::class)->refreshLearning($payload, $queryParams);
        });

        // The media buyer skills: instructions for an AI assistant, written
        // for the settings sent and the account's currency. They hold no
        // figure from the account's data (the assistant reads that through
        // its own connection), so they ask for no permission and mask nothing.
        $router->group('/reports/skills', function (Router $r) use ($crud, $queryParams, $payload) {
            $cls = \Api\V3\Controllers\SkillsController::class;
            $r->get('', fn() => $crud($cls)->list($queryParams));
            $r->post('/check', fn() => $crud($cls)->check($payload));
            $r->get('/{id}', fn($ctx) => $crud($cls)->show((string) $ctx['id'], $queryParams));
        });

        // Preview accepts a draft in the body but never records an impression.
        $router->group('/ltv', function (Router $r) use ($crud, $queryParams, $payload, $auth) {
            $cls = \Api\V3\Controllers\LtvController::class;
            $tests = static function (bool $held = false) use ($auth, $crud) {
                $auth->requireScope('goals:read');
                $auth->requireScope('maxx:read');
                if ($held) {
                    \Api\V3\Controllers\OfferTestsController::requireOpen();
                }
                return $crud(\Api\V3\Controllers\OfferTestsController::class);
            };
            $r->get('/offer-tests', fn() => $tests(true)->discover($queryParams));
            $r->get('/offer-tests/report', fn() => $tests()->report($queryParams));
            $r->post('/offer-tests/preview', fn() => $tests(true)->preview($payload));
            $r->get('/offer-pools', fn() => $crud($cls)->offerPools($queryParams));
            $r->post('/offer-pools/compare', fn() => $crud($cls)->compareOfferPools($payload));
            $r->post('/offer-pools/preview', fn() => $crud($cls)->previewOfferPools($payload));
        }, [
            static function () use ($auth): void {
                $auth->requireScope('ltv:read');
            },
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_campaign_data');
            },
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_setup_section');
            },
        ]);
        // A key that may only propose reaches these routes to stage them.
        $requireLtvWrite = static function () use ($auth, $queryParams): void {
            $auth->requireScope(stagedWriteRequested('POST', $queryParams) ? 'ltv:stage' : 'ltv:write');
        };
        $router->group('/ltv', function (Router $r) use ($crud, $payload, $auth, $agentRemovals) {
            $cls = \Api\V3\Controllers\LtvController::class;
            $tests = static function (bool $held = false) use ($auth, $crud) {
                $auth->requireScope('ltv:read');
                $auth->requireScope('goals:read');
                $auth->requireScope('maxx:read');
                if ($held) {
                    \Api\V3\Controllers\OfferTestsController::requireOpen();
                }
                return $crud(\Api\V3\Controllers\OfferTestsController::class);
            };
            $r->post('/offer-tests/publish', fn() => $tests(true)->publish($payload));
            $r->post('/offer-tests/shown', fn() => $tests(true)->shown($payload));
            $r->post('/offer-tests/pause', fn() => $tests()->pause($payload));
            // A save that leaves out a pool or an offer rule removes it. The
            // revision it names already holds a person's apply to what was
            // proposed, so only an agent's is compared.
            $r->put('/offer-pools', fn() => $crud($cls)->saveOfferPools(
                $payload,
                $agentRemovals->byAgent()
                    ? static fn (array $leftOut) => $agentRemovals->refuseLeftOut('an offer pool or rule the account has', $leftOut)
                    : null
            ));
        }, [
            $requireLtvWrite,
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_campaign_data');
            },
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_setup_section');
            },
        ]);

        // ── LTV: reads (ltv:read) ───────────────────────────────────────
        $router->group('/ltv', function (Router $r) use ($crud, $queryParams, $payload) {
            $cls = \Api\V3\Controllers\LtvController::class;
            $r->get('/customers/{id}/ledger', fn($ctx) => $crud($cls)->ledger(PathId::of($ctx), $queryParams));
            $r->get('/revenue/missing-references', fn() => $crud($cls)->missingReferences($queryParams));
            $r->get('/revenue/{id}/references', fn($ctx) => $crud($cls)->revenueReferences(PathId::of($ctx), $queryParams));
            $r->get('/revenue/receipts/{batch}', fn($ctx) => $crud($cls)->reconciliationReceipt((string) $ctx['batch']));
            $r->post('/revenue/reconcile/preview', fn() => $crud($cls)->previewReconciliation($payload));
            $r->get('/summary',        fn() => $crud($cls)->summary($queryParams));
            $r->get('/customers',      fn() => $crud($cls)->customers($queryParams));
            $r->get('/customers/{id}', fn($ctx) => $crud($cls)->customerDetail(PathId::of($ctx), $queryParams));
            $r->get('/customers/{id}/engagement', fn($ctx) => $crud($cls)->customerEngagement(PathId::of($ctx), $queryParams));
            $r->get('/customers/{id}/next-offer', fn($ctx) => $crud($cls)->customerNextOffer(PathId::of($ctx), $queryParams));
            $r->get('/abm',            fn() => $crud($cls)->abm($queryParams));
            $r->get('/abm/company',    fn() => $crud($cls)->abmCompany($queryParams));
            $r->get('/breakdown',      fn() => $crud($cls)->breakdown($queryParams));
            $r->get('/cohorts',        fn() => $crud($cls)->cohorts($queryParams));
            $r->get('/mrr',            fn() => $crud($cls)->mrr($queryParams));
            $r->get('/predict',        fn() => $crud($cls)->predict($queryParams));
            $r->get('/products',       fn() => $crud($cls)->products($queryParams));
            $r->get('/companies',      fn() => $crud($cls)->listCompanies($queryParams));
            $r->get('/subscriptions',  fn() => $crud($cls)->listSubscriptions($queryParams));
            $r->get('/fields',         fn() => $crud($cls)->fieldsList($queryParams));
        }, [
            static function () use ($auth): void {
                $auth->requireScope('ltv:read');
            },
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_campaign_data');
            },
        ]);

        // ── LTV Settings reads (ltv:read): webhook URLs, delivery logs and
        // integrations' stored config are Account › API Integrations' to read,
        // as they are to change.
        $router->group('/ltv', function (Router $r) use ($crud, $queryParams) {
            $cls = \Api\V3\Controllers\LtvController::class;
            $r->get('/webhooks',       fn() => $crud($cls)->listWebhooks($queryParams));
            $r->get('/webhooks/{id}/deliveries', fn($ctx) => $crud($cls)->webhookDeliveries(PathId::of($ctx), $queryParams));
            $r->get('/integrations',   fn() => $crud($cls)->listIntegrations($queryParams));
        }, [
            static function () use ($auth): void {
                $auth->requireScope('ltv:read');
            },
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_campaign_data');
            },
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_api_integrations');
            },
        ]);

        // ── LTV: CRM writes (ltv:write) ──────────
        $router->group('/ltv', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\LtvController::class;
            $r->post('/customers',                fn() => ['_status' => 201] + $crud($cls)->upsertCustomer($payload));
            $r->patch('/customers/{id}',          fn($ctx) => $crud($cls)->patchCustomer(PathId::of($ctx), $payload));
            $r->post('/customers/{id}/merge',     fn($ctx) => $crud($cls)->mergeCustomer(PathId::of($ctx), $payload));
            $r->delete('/customers/{id}',         fn($ctx) => tap($crud($cls), fn($c) => $c->deleteCustomer(PathId::of($ctx))));
            $r->post('/customers/{id}/aliases',   fn($ctx) => ['_status' => 201] + $crud($cls)->addAlias(PathId::of($ctx), $payload));
            $r->delete('/customers/{id}/aliases/{aliasId}', fn($ctx) => tap($crud($cls), fn($c) => $c->deleteCustomerAlias(PathId::of($ctx), PathId::of($ctx, 'aliasId'))));
            $r->post('/companies',                fn() => ['_status' => 201] + $crud($cls)->createCompany($payload));
            $r->patch('/companies/{id}',          fn($ctx) => $crud($cls)->patchCompany(PathId::of($ctx), $payload));
            $r->post('/companies/{id}/merge',     fn($ctx) => $crud($cls)->mergeCompany(PathId::of($ctx), $payload));
            $r->delete('/companies/{id}',         fn($ctx) => tap($crud($cls), fn($c) => $c->deleteCompany(PathId::of($ctx))));
            $r->post('/products',                 fn() => ['_status' => 201] + $crud($cls)->upsertProduct($payload));
            $r->patch('/products/{id}',           fn($ctx) => $crud($cls)->updateProduct(PathId::of($ctx), $payload));
            $r->delete('/products/{id}',          fn($ctx) => tap($crud($cls), fn($c) => $c->deleteProduct(PathId::of($ctx))));
        }, [
            $requireLtvWrite,
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_setup_section');
            },
        ]);

        // ── LTV: incoming data (ltv:write): revenue, events, subscriptions
        // an integration sends; it asks the read permission, not Setup's.
        $router->group('/ltv', function (Router $r) use ($crud, $payload, $queryParams) {
            $cls = \Api\V3\Controllers\LtvController::class;
            $r->post('/customers/{id}/next-offer/impression', fn($ctx) => $crud($cls)->recordNextOfferImpression(PathId::of($ctx), $payload));
            // ?dry_run=1 runs every check under the same locks and writes nothing.
            $r->post('/revenue/{id}/references', fn($ctx) => $crud($cls)->fillReferences(PathId::of($ctx), $payload, writeDryRunRequested($queryParams)));
            $r->post('/revenue/reconcile/apply', fn() => $crud($cls)->applyReconciliation($payload));
            $r->post('/revenue',                  fn() => $crud($cls)->recordRevenue($payload));
            $r->post('/events',                   fn() => $crud($cls)->recordEngagementEvent($payload));
            $r->post('/subscriptions',            fn() => ['_status' => 201] + $crud($cls)->upsertSubscription($payload));
            // The external id is the caller's own string, so it arrives
            // percent-encoded when it has a character a path escapes (a
            // space, '/', '?'): decode it, or such a subscription could
            // never be found here.
            $r->post('/subscriptions/{ref}/events', fn($ctx) => $crud($cls)->subscriptionEvent(rawurldecode((string)$ctx['ref']), $payload));
        }, [
            static function () use ($auth): void {
                $auth->requireScope('ltv:write');
            },
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_campaign_data');
            },
        ]);

        // ── LTV Settings writes (ltv:write): fields, webhooks, integrations
        // hold secrets, so they ask what Account › API Integrations asks.
        $router->group('/ltv', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\LtvController::class;
            $r->post('/fields',                   fn() => ['_status' => 201] + $crud($cls)->createField($payload));
            $r->patch('/fields/{id}',             fn($ctx) => $crud($cls)->updateField(PathId::of($ctx), $payload));
            $r->delete('/fields/{id}',            fn($ctx) => tap($crud($cls), fn($c) => $c->deleteField(PathId::of($ctx))));
            $r->post('/webhooks',                 fn() => ['_status' => 201] + $crud($cls)->createWebhook($payload));
            $r->put('/webhooks/{id}', fn($ctx) => $crud($cls)->updateWebhook(PathId::of($ctx), $payload));
            $r->post('/webhooks/{id}/rotate-secret', fn($ctx) => $crud($cls)->rotateWebhookSecret(PathId::of($ctx), $payload));
            $r->delete('/webhooks/{id}',          fn($ctx) => tap($crud($cls), fn($c) => $c->deleteWebhook(PathId::of($ctx))));
            $r->post('/integrations',             fn() => ['_status' => 201] + $crud($cls)->createIntegration($payload));
            $r->delete('/integrations/{id}',      fn($ctx) => tap($crud($cls), fn($c) => $c->deleteIntegration(PathId::of($ctx))));
        }, [
            static function () use ($auth): void {
                $auth->requireScope('ltv:write');
            },
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_api_integrations');
            },
        ]);

        // ── Deliveries: what was sent out, on every channel (Setup › Outbound Log) ──
        // A role is answered the channels whose pages it may open, and
        // refused one it may not (DeliveriesController).
        $router->group('/deliveries', function (Router $r) use ($db, $auth, $actorUserId, $queryParams, $payload) {
            $log = static fn (): \Api\V3\Controllers\DeliveriesController => new \Api\V3\Controllers\DeliveriesController(
                $db,
                $actorUserId,
                \Api\V3\Controllers\DeliveriesController::channelsFor(static fn (string $p): bool => $auth->hasPermission($db, $p))
            );
            $r->get('', fn() => $log()->list($queryParams));
            $r->post('/{channel}/{id}/replay', fn($ctx) => $log()->replay((string) $ctx['channel'], PathId::of($ctx), $payload));
        }, [static function () use ($auth, $db): void {
            if (\Api\V3\Controllers\DeliveriesController::channelsFor(static fn (string $p): bool => $auth->hasPermission($db, $p)) === []) {
                $auth->requirePermission($db, 'access_to_api_integrations');
            }
        }]);

        // ── Integrations: everything the account is connected to ───────────
        // A role is answered the connections whose own pages it may open
        // (Connections). A test that is another endpoint's asks what that
        // endpoint asks (IntegrationsController::test()).
        $router->group('/integrations', function (Router $r) use ($db, $auth, $actorUserId, $payload) {
            $cls = static fn (): \Api\V3\Controllers\IntegrationsController => new \Api\V3\Controllers\IntegrationsController(
                $db,
                $actorUserId,
                static fn (string $p): bool => $auth->hasPermission($db, $p),
                $auth->requireScope(...)
            );
            $r->get('', fn() => $cls()->list());
            $r->get('/{key}', fn($ctx) => $cls()->get((string) $ctx['key'], $_SERVER));
            $r->post('/{key}/test', fn($ctx) => $cls()->test((string) $ctx['key'], $payload));
        }, [static function () use ($auth, $db): void {
            if (!$auth->hasPermission($db, 'access_to_setup_section')) {
                $auth->requirePermission($db, 'access_to_api_integrations');
            }
        }]);

        // ── Destinations: the ad platforms conversions are sent to ───────
        // Setup's, like the traffic sources; the delivery log carries
        // conversion values, so it asks for campaign data too.
        // A payload someone sends a platform themselves, checked, and which
        // clean-up made a hash: computed over the body, nothing stored or
        // sent, so a read (scope below) that arrives as POST.
        $router->group('/destinations', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\DestinationsController::class;
            $r->post('/payload-check', fn() => $crud($cls)->payloadCheck($payload, time()));
            $r->post('/hash-match',    fn() => $crud($cls)->hashMatch($payload));
        }, [$setupSection]);
        $router->group('/destinations', function (Router $r) use ($crud) {
            $cls = \Api\V3\Controllers\DestinationsController::class;
            $r->get('',      fn() => $crud($cls)->list());
            $r->get('/{id}', fn($ctx) => $crud($cls)->get(PathId::of($ctx)));
        }, [$setupSection]);
        $router->group('/destinations', function (Router $r) use ($crud, $queryParams) {
            $cls = \Api\V3\Controllers\DestinationsController::class;
            $r->get('/{id}/google-ads/accounts', fn($ctx) => $crud($cls)->googleAdsAccounts(PathId::of($ctx)));
            $r->get('/{id}/google-ads/conversion-actions', fn($ctx) => $crud($cls)->googleAdsConversionActions(PathId::of($ctx), $queryParams));
            $r->get('/{id}/google-ads/campaigns', fn($ctx) => $crud($cls)->googleAdsCampaigns(PathId::of($ctx)));
        }, [$setupSection]);
        // Geo Confidence's calls written to a Google Ads campaign: Setup's
        // destination, judged on the account's campaign data. Previews with
        // ?dry_run=1; applying takes back the plan the preview answered.
        $router->group('/destinations', function (Router $r) use ($crud, $payload, $queryParams) {
            $cls = \Api\V3\Controllers\DestinationsController::class;
            $r->post('/{id}/google-ads/geo-bids', fn($ctx) => $crud($cls)->googleAdsGeoBids(PathId::of($ctx), $payload, writeDryRunRequested($queryParams)));
        }, [$setupSection, static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_campaign_data');
        }]);
        $router->group('/destinations', function (Router $r) use ($crud, $queryParams) {
            $cls = \Api\V3\Controllers\DestinationsController::class;
            $r->get('/{id}/deliveries', fn($ctx) => $crud($cls)->deliveries(PathId::of($ctx), $queryParams));
            // The ChatGPT Ads optimization strategy: its reads carry sales and revenue, as the delivery log does.
            $r->get('/{id}/strategy', fn($ctx) => $crud($cls)->strategy(PathId::of($ctx), $queryParams));
        }, [$setupSection, static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_campaign_data');
        }]);
        $router->group('/destinations', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\DestinationsController::class;
            $r->post('',            fn() => ['_status' => 201] + $crud($cls)->create($payload));
            $r->patch('/{id}',      fn($ctx) => $crud($cls)->update(PathId::of($ctx), $payload));
            $r->delete('/{id}',     fn($ctx) => tap($crud($cls), fn($c) => $c->delete(PathId::of($ctx))));
            $r->post('/{id}/test',  fn($ctx) => $crud($cls)->test(PathId::of($ctx), $payload));
            $r->post('/{id}/oauth/start', fn($ctx) => $crud($cls)->oauthStart(PathId::of($ctx), $_SERVER));
            $r->post('/{id}/google-ads/pick', fn($ctx) => $crud($cls)->googleAdsPick(PathId::of($ctx), $payload));
            $r->post('/{id}/deliveries/resend', fn($ctx) => $crud($cls)->resend(PathId::of($ctx), $payload));
            $r->post('/{id}/backfill', fn($ctx) => $crud($cls)->backfill(PathId::of($ctx), $payload));
        }, [$setupSection]);
        // The strategy alone, apart from the settings PATCH so it can be staged: a preview shows what the
        // rules would have done with recent sales, so it asks for campaign data like the strategy read.
        $router->group('/destinations', function (Router $r) use ($crud, $payload, $queryParams) {
            $cls = \Api\V3\Controllers\DestinationsController::class;
            $r->post('/{id}/strategy', fn($ctx) => $crud($cls)->setStrategy(PathId::of($ctx), $payload, writeDryRunRequested($queryParams)));
        }, [$setupSection, static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_campaign_data');
        }]);

        // ── Review plans: saved checks with action points ────────────────
        // Under /reports for the reports scope. A run carries cost and
        // income, so unlike the reports these ask access_to_campaign_data
        // rather than masking.
        $router->group('/reports/review-plans', function (Router $r) use ($crud, $payload, $queryParams, $idempotent) {
            $cls = \Api\V3\Controllers\ReviewPlansController::class;
            $r->get('/suggest', fn() => $crud($cls)->suggest($queryParams));
            $r->get('', fn() => $crud($cls)->list($queryParams));
            $r->post('', fn() => ['_status' => 201] + $idempotent('reports/review-plans', $payload, fn() => $crud($cls)->create($payload)));
            $r->get('/{id}', fn($ctx) => $crud($cls)->get(PathId::of($ctx)));
            $r->put('/{id}', fn($ctx) => $crud($cls)->update(PathId::of($ctx), $payload));
            $r->delete('/{id}', fn($ctx) => tap($crud($cls), fn($c) => $c->delete(PathId::of($ctx))));
            $r->post('/{id}/run', fn($ctx) => $crud($cls)->run(PathId::of($ctx), $payload));
            $r->get('/{id}/runs', fn($ctx) => $crud($cls)->runs(PathId::of($ctx), $queryParams));
        }, [static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_campaign_data');
        }]);

        // ── Agent journal: what agents proposed, changed and tried ────────
        // Under /reports for the reports scope; an entry can carry revenue.
        $router->group('/reports/journal', function (Router $r) use ($crud, $payload, $queryParams, $idempotent) {
            $cls = \Api\V3\Controllers\JournalController::class;
            $r->get('/export', fn() => $crud($cls)->export($queryParams));
            $r->get('', fn() => $crud($cls)->list($queryParams));
            $r->post('', fn() => ['_status' => 201] + $idempotent('reports/journal', $payload, fn() => $crud($cls)->create($payload)));
            $r->get('/{id}', fn($ctx) => $crud($cls)->get(PathId::of($ctx)));
            $r->put('/{id}', fn($ctx) => $crud($cls)->update(PathId::of($ctx), $payload));
            $r->delete('/{id}', fn($ctx) => tap($crud($cls), fn($c) => $c->delete(PathId::of($ctx))));
        }, [static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_campaign_data');
        }]);

        // ── Referral tokens, claims, receipts and the event ledger ────────
        // A ledger record holds a click's cost and payout. What the whole
        // install shares (keys, ledger, witness, registry) asks for an admin.
        $referralInstall = static function () use ($auth, $db): void {
            $auth->requireAdmin();
            $auth->requirePermission($db, 'access_to_settings');
        };
        $router->group('/referral', function (Router $r) use ($crud, $payload, $queryParams, $idempotent, $setupSection, $referralInstall) {
            $cls = \Api\V3\Controllers\ReferralController::class;
            $r->get('/settings', fn() => $crud($cls)->settings());
            $r->put('/settings', fn() => $crud($cls)->updateSettings($payload, $setupSection, $referralInstall));
            $r->get('/key', fn() => $crud($cls)->key());
            $r->get('/ledger', fn() => $crud($cls)->ledger());
            $r->get('/clicks/{click}', fn($ctx) => $crud($cls)->click((string) $ctx['click']));
            $r->get('/claims', fn() => $crud($cls)->claims($queryParams));
            $r->post('/claims', fn() => ['_status' => 201] + $idempotent('referral/claims', $payload, fn() => $crud($cls)->createClaim($payload)));
            $r->get('/claims/{id}', fn($ctx) => $crud($cls)->claim(PathId::of($ctx)));
            $r->get('/receipts', fn() => $crud($cls)->receipts($queryParams));
            $r->get('/resolve/{referrer}', fn($ctx) => $crud($cls)->resolve((string) $ctx['referrer']));
            $r->group('', function (Router $r) use ($crud, $cls, $payload) {
                $r->post('/key/rotate', fn() => $crud($cls)->rotateKey($payload));
                $r->get('/ledger/verify', fn() => $crud($cls)->verifyLedger());
                $r->post('/register', fn() => $crud($cls)->register($payload));
            }, [$referralInstall]);
        }, [static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_campaign_data');
        }]);

        // ── Learning: values learned from the account's own data ──────────
        // (Prosper202\Learning) in place of expert defaults. Learned values
        // and their evidence come from cost and income, so every route asks
        // access_to_campaign_data. A refresh runs learners within a time
        // budget and has no preview (dry_run is refused with 422).
        $router->group('/learning', function (Router $r) use ($crud, $payload, $queryParams) {
            $cls = \Api\V3\Controllers\LearningController::class;
            $r->get('', fn() => $crud($cls)->list($queryParams));
            $r->post('/refresh', fn() => $crud($cls)->refresh($payload));
            $r->post('/hold', fn() => $crud($cls)->hold($payload));
            $r->post('/release', fn() => $crud($cls)->release($payload));
        }, [static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_campaign_data');
        }]);

        // ── Extensions (Prosper202\Extension): services an account installs ─
        // An admin with the API integrations permission. /self is the
        // extension's own read, with its own key.
        $extensions = fn() => new \Api\V3\Controllers\ExtensionsController($db, $actorUserId, $auth);
        $router->get('/extensions/self', fn() => $extensions()->self());
        $router->group('/extensions', function (Router $r) use ($extensions, $payload) {
            $r->get('', fn() => $extensions()->list());
            $r->post('', fn() => ['_status' => 201] + $extensions()->install($payload));
            $r->post('/validate', fn() => $extensions()->validate($payload));
            $r->get('/{key}', fn($ctx) => $extensions()->get((string) $ctx['key']));
            $r->delete('/{key}', fn($ctx) => $extensions()->uninstall((string) $ctx['key'], $payload));
            $r->post('/{key}/activate', fn($ctx) => $extensions()->activate((string) $ctx['key'], $payload));
            $r->post('/{key}/deactivate', fn($ctx) => $extensions()->deactivate((string) $ctx['key'], $payload));
            $r->post('/{key}/upgrade', fn($ctx) => $extensions()->upgrade((string) $ctx['key'], $payload));
            $r->post('/{key}/rollback', fn($ctx) => $extensions()->returnToPrevious((string) $ctx['key'], $payload));
            $r->post('/{key}/rotate-credentials', fn($ctx) => $extensions()->rotateCredentials((string) $ctx['key'], $payload));
            $r->post('/{key}/health-check', fn($ctx) => $extensions()->healthCheck((string) $ctx['key'], $payload));
            $r->put('/{key}/settings', fn($ctx) => $extensions()->configure((string) $ctx['key'], $payload));
        }, [static function () use ($auth, $db): void {
            $auth->requireAdmin();
            $auth->requirePermission($db, 'access_to_api_integrations');
        }]);

        // ── Ad connections: ad platform accounts reached through their API ─
        // Setup's, like the destinations they set up. Not stageable: a body
        // carries a key, and a check or setup is a call to the platform.
        // Reading them needs the area's read scope and a check (it records
        // OpenAI's answer on the connection) its write scope, both of which an
        // AI connection's key can hold. What handles
        // the key itself -- connecting, replacing it, deleting the
        // connection, and setup, which makes resources with it -- needs a
        // key with full access or global write (AdConnectionKeyAccess): an
        // area scope, all an AI connection's key ever has, is not enough.
        $router->group('/ad-connections', function (Router $r) use ($crud) {
            $cls = \Api\V3\Controllers\AdConnectionsController::class;
            $r->get('', fn() => $crud($cls)->list());
            $r->get('/{id}', fn($ctx) => $crud($cls)->get(PathId::of($ctx)));
            $r->post('/{id}/check', fn($ctx) => $crud($cls)->check(PathId::of($ctx)));
        }, [$setupSection]);
        $router->group('/ad-connections', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\AdConnectionsController::class;
            $r->post('', fn() => ['_status' => 201] + $crud($cls)->create($payload));
            $r->patch('/{id}', fn($ctx) => $crud($cls)->update(PathId::of($ctx), $payload));
            $r->delete('/{id}', fn($ctx) => tap($crud($cls), fn($c) => $c->delete(PathId::of($ctx))));
            $r->post('/{id}/setup', fn($ctx) => $crud($cls)->setup(PathId::of($ctx), $payload));
        }, [$setupSection, static function () use ($auth): void {
            \Api\V3\Support\AdConnectionKeyAccess::require($auth);
        }]);

        // A ChatGPT Ads connection's campaigns, ad groups and ads, read from
        // and changed at OpenAI (AdCampaignsController). {objectId} is
        // OpenAI's own id, checked against its shape before it goes into a
        // request path. Every write previews with ?dry_run=1.
        $router->group('/ad-connections', function (Router $r) use ($crud, $payload, $queryParams, $approval, $agentGuard, $actorUserId) {
            $cls = \Api\V3\Controllers\AdCampaignsController::class;
            $r->get('/{id}/spend', fn($ctx) => $crud($cls)->spend(PathId::of($ctx), $queryParams));
            $r->get('/{id}/campaigns', fn($ctx) => $crud($cls)->list(PathId::of($ctx), 'campaigns', $queryParams));
            $r->get('/{id}/ad-groups', fn($ctx) => $crud($cls)->list(PathId::of($ctx), 'ad-groups', $queryParams));
            $r->get('/{id}/ads', fn($ctx) => $crud($cls)->list(PathId::of($ctx), 'ads', $queryParams));
            $r->get('/{id}/campaigns/{objectId}', fn($ctx) => $crud($cls)->get(PathId::of($ctx), 'campaigns', (string) $ctx['objectId']));
            $r->get('/{id}/ad-groups/{objectId}', fn($ctx) => $crud($cls)->get(PathId::of($ctx), 'ad-groups', (string) $ctx['objectId']));
            $r->get('/{id}/ads/{objectId}', fn($ctx) => $crud($cls)->get(PathId::of($ctx), 'ads', (string) $ctx['objectId']));
            $r->post('/{id}/campaigns/{objectId}/pause', fn($ctx) => $crud($cls)->setStatus(PathId::of($ctx), 'campaigns', (string) $ctx['objectId'], 'pause', $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/campaigns/{objectId}/activate', fn($ctx) => $crud($cls)->setStatus(PathId::of($ctx), 'campaigns', (string) $ctx['objectId'], 'activate', $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/ad-groups/{objectId}/pause', fn($ctx) => $crud($cls)->setStatus(PathId::of($ctx), 'ad-groups', (string) $ctx['objectId'], 'pause', $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/ad-groups/{objectId}/activate', fn($ctx) => $crud($cls)->setStatus(PathId::of($ctx), 'ad-groups', (string) $ctx['objectId'], 'activate', $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/ads/{objectId}/pause', fn($ctx) => $crud($cls)->setStatus(PathId::of($ctx), 'ads', (string) $ctx['objectId'], 'pause', $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/ads/{objectId}/activate', fn($ctx) => $crud($cls)->setStatus(PathId::of($ctx), 'ads', (string) $ctx['objectId'], 'activate', $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/campaigns/{objectId}/template', fn($ctx) => $crud($cls)->setTemplate(PathId::of($ctx), 'campaigns', (string) $ctx['objectId'], $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/ad-groups/{objectId}/template', fn($ctx) => $crud($cls)->setTemplate(PathId::of($ctx), 'ad-groups', (string) $ctx['objectId'], $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/ads/{objectId}/template', fn($ctx) => $crud($cls)->setTemplate(PathId::of($ctx), 'ads', (string) $ctx['objectId'], $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/ad-groups/{objectId}/hints', fn($ctx) => $crud($cls)->setHints(PathId::of($ctx), (string) $ctx['objectId'], $payload, writeDryRunRequested($queryParams)));
            $r->post('/{id}/ad-groups/{objectId}/target', function ($ctx) use ($crud, $cls, $payload, $queryParams, $agentGuard, $actorUserId) {
                $connectionId = PathId::of($ctx);
                $groupId = (string) $ctx['objectId'];

                return $crud($cls)->setTarget(
                    $connectionId, $groupId, $payload, writeDryRunRequested($queryParams),
                    $agentGuard->checkedTargetBid($actorUserId, $connectionId, $groupId)
                );
            });
            $r->post('/{id}/campaigns/{objectId}/ad-groups', fn($ctx) => $approval === null
                ? $crud($cls)->createAdGroup(PathId::of($ctx), (string) $ctx['objectId'], $payload, writeDryRunRequested($queryParams))
                : $crud($cls)->applyAdGroupPreview(PathId::of($ctx), (string) $ctx['objectId'], $approval));
            $r->post('/{id}/campaigns/{objectId}/event-settings', fn($ctx) => $crud($cls)->attachEventSettings(PathId::of($ctx), (string) $ctx['objectId'], $payload, writeDryRunRequested($queryParams)));
        }, [$setupSection]);

        // ── Maxx: the landing page optimizer, run from this install ──────
        // Sites and experiments live on Maxx (Tracking202's control plane);
        // MaxxController forwards each call to Maxx's agent API with the
        // install's Prosper202 customer API key, so Maxx decides what the
        // key's plan may do. Setup's, like the landing pages Maxx tests.
        // {siteKey} and {key} are Maxx's own keys, checked against their
        // shape before they go into a request path. Every write previews
        // with ?dry_run=1 and stages with ?staged=1.
        $router->group('/maxx', function (Router $r) use ($crud, $payload, $queryParams, $auth, $db, $campaignFigures, $splitTestFigures) {
            $cls = \Api\V3\Controllers\MaxxController::class;
            $r->get('/sites', fn() => $crud($cls)->listSites($queryParams));
            $r->post('/sites', fn() => ['_status' => writeDryRunRequested($queryParams) ? 200 : 201] + $crud($cls)->createSite($payload, writeDryRunRequested($queryParams)));
            $r->get('/sites/{siteKey}/seen', fn($ctx) => $crud($cls)->siteSeen((string) $ctx['siteKey']));
            $r->post('/sites/{siteKey}/rotate-ingest', fn($ctx) => $crud($cls)->siteAction((string) $ctx['siteKey'], 'rotate-ingest', $payload, writeDryRunRequested($queryParams)));
            $r->post('/sites/{siteKey}/revoke', fn($ctx) => $crud($cls)->siteAction((string) $ctx['siteKey'], 'revoke', $payload, writeDryRunRequested($queryParams)));
            $r->post('/sites/{siteKey}/connect', fn($ctx) => $crud($cls)->siteAction((string) $ctx['siteKey'], 'connect', $payload, writeDryRunRequested($queryParams)));
            $r->get('/experiments', fn() => $crud($cls)->listExperiments($queryParams));
            $r->post('/experiments', fn() => ['_status' => writeDryRunRequested($queryParams) ? 200 : 201] + $crud($cls)->createExperiment($payload, writeDryRunRequested($queryParams)));
            $r->get('/experiments/{key}', fn($ctx) => $crud($cls)->getExperiment((string) $ctx['key']));
            $r->patch('/experiments/{key}', fn($ctx) => $crud($cls)->updateExperiment((string) $ctx['key'], $payload, writeDryRunRequested($queryParams)));
            $r->delete('/experiments/{key}', fn($ctx) => tap($crud($cls), fn($c) => $c->deleteExperiment((string) $ctx['key'], $payload, false)));
            $r->put('/experiments/{key}/sections', fn($ctx) => $crud($cls)->replacePart((string) $ctx['key'], 'sections', $payload, writeDryRunRequested($queryParams)));
            $r->put('/experiments/{key}/goal', fn($ctx) => $crud($cls)->replacePart((string) $ctx['key'], 'goal', $payload, writeDryRunRequested($queryParams)));
            $r->post('/experiments/{key}/publish', fn($ctx) => $crud($cls)->setStatus((string) $ctx['key'], 'publish', $payload, writeDryRunRequested($queryParams)));
            $r->post('/experiments/{key}/pause', fn($ctx) => $crud($cls)->setStatus((string) $ctx['key'], 'pause', $payload, writeDryRunRequested($queryParams)));
            $r->post('/experiments/{key}/archive', fn($ctx) => $crud($cls)->setStatus((string) $ctx['key'], 'archive', $payload, writeDryRunRequested($queryParams)));
            $r->get('/experiments/{key}/changes', fn($ctx) => $crud($cls)->changes((string) $ctx['key'], $queryParams));
            $r->get('/experiments/{key}/stats', fn($ctx) => $crud($cls)->stats((string) $ctx['key'], $queryParams));
            $r->get('/experiments/{key}/sources', fn($ctx) => $crud($cls)->sources((string) $ctx['key'], $queryParams));
            $r->get('/experiments/{key}/test-plan', fn($ctx) => $crud($cls)->testPlan((string) $ctx['key'], $queryParams));
            // The split test results, masked for a role without campaign data as the landing pages' split tests are.
            $r->get('/experiments/{key}/results', fn($ctx) => $campaignFigures($cls::resultsAsSeenBy($crud($cls)->results((string) $ctx['key'], $queryParams), $auth->hasPermission($db, 'access_to_campaign_data')), $splitTestFigures));
            $r->get('/experiments/{key}/insights', fn($ctx) => $crud($cls)->readPart((string) $ctx['key'], 'insights'));
            $r->get('/experiments/{key}/live', fn($ctx) => $crud($cls)->readPart((string) $ctx['key'], 'live'));
            $r->post('/experiments/{key}/edit-link', fn($ctx) => $crud($cls)->editLink((string) $ctx['key'], $payload));
        }, [$setupSection]);

        // ── API capabilities ────────────────────────────────────────────
        // The principal is who the key acts as and what it may do: the probe
        // an agent makes first, and the only way a key holder learns its own
        // user id and scopes without already knowing them. The key's own
        // facts only, so it needs no scope (Auth::isScopeExemptPath()).
        $router->get('/capabilities', function () use ($db, $actorUserId, $auth) {
            $answer = (new \Api\V3\Controllers\CapabilitiesController($db, $actorUserId))->capabilities();
            $answer['data']['principal'] = [
                'target_id' => \Api\V3\Support\TaskTarget::forAccount($db, $auth->userId()),
                'user_id' => $auth->userId(),
                'roles' => $auth->roles(),
                'scopes' => $auth->scopes(),
                // Customer LTV, part by part: whether this key's scope and its
                // user's role let it use each (LtvAccess::PARTS), so a client
                // does not offer what the role would be refused.
                'ltv' => \Api\V3\Support\LtvAccess::of($auth, $db),
            ];

            return $answer;
        });

        // ── Who is signed in ────────────────────────────────────────────
        // The user, the account's zone and currency, the roles, the
        // permissions and the flags the pages and routes gate on, the
        // licence and ad switches, the install version (which GET
        // /system/version answers to admins only) and the feature list:
        // what a dashboard decides its screens by. The caller's own facts,
        // so no scope and no role (Auth::isScopeExemptPath()).
        $router->get('/me', fn() => (new \Api\V3\Controllers\MeController($db, $auth))->me(
            $signedInBySession ? 'session' : 'api_key',
            $signedInBySession ? \Api\V3\SessionSignIn::csrfToken() : null
        ));

        // ── Server-side sync planning (admin + read scope) ─────────────
        $router->group('/sync', function (Router $r) use ($crud, $queryParams, $payload) {
            $cls = \Api\V3\Controllers\SyncController::class;
            $r->post('/plan', fn() => $crud($cls)->plan($payload));
            $r->get('/status', fn() => $crud($cls)->status($queryParams));
            $r->get('/history', fn() => $crud($cls)->history($queryParams));
        }, [
            static function () use ($auth): void {
                $auth->requireAdmin();
                $auth->requireScope('sync:read');
            },
        ]);

        // ── Server-side sync orchestration (admin + write scope) ───────
        $router->group('/sync', function (Router $r) use ($db, $actorUserId, $auditLine, $payload) {
            $sync = fn() => (new \Api\V3\Controllers\SyncController($db, $actorUserId))->auditedBy($auditLine);
            $r->post('/jobs', fn() => ['_status' => 202] + $sync()->createJob($payload));
            $r->post('/worker/run', fn() => $sync()->runWorker($payload));
            $r->post('/jobs/{id}/run', fn($ctx) => $sync()->runJob((string)$ctx['id']));
            $r->post('/jobs/{id}/cancel', fn($ctx) => $sync()->cancelJob((string)$ctx['id']));
            $r->post('/re-sync', fn() => ['_status' => 202] + $sync()->reSync($payload));
        }, [
            static function () use ($auth): void {
                $auth->requireAdmin();
                $auth->requireScope('sync:write');
            },
        ]);

        $router->group('/sync', function (Router $r) use ($crud, $queryParams) {
            $cls = \Api\V3\Controllers\SyncController::class;
            $r->get('/jobs/{id}', fn($ctx) => $crud($cls)->getJob((string)$ctx['id']));
            $r->get('/jobs/{id}/events', fn($ctx) => $crud($cls)->events((string)$ctx['id'], $queryParams));
        }, [
            static function () use ($auth): void {
                $auth->requireAdmin();
                $auth->requireScope('sync:read');
            },
        ]);

        // ── Incremental changes feed (admin only) ──────────────────────
        $router->group('/changes', function (Router $r) use ($crud, $queryParams) {
            $cls = \Api\V3\Controllers\SyncController::class;
            $r->get('/{entity}', fn($ctx) => $crud($cls)->listChanges((string)$ctx['entity'], $queryParams));
        }, [
            static function () use ($auth): void {
                $auth->requireAdmin();
                $auth->requireScope('sync:read');
            },
        ]);

        // ── The audit log ────────────────────────────────────────────────
        // An account reads its own entries; the controller asks for Admin
        // where another account's are named.
        $router->group('/audit', function (Router $r) use ($db, $actorUserId, $auth, $queryParams) {
            $r->get('', fn() => (new \Api\V3\Controllers\AuditController($db, $actorUserId, $auth->isAdmin(), RequestContext::audit()))->list($queryParams));
        }, [static fn() => $auth->requireScope('audit:read')]);
        $router->group('/audit', function (Router $r) use ($db, $actorUserId, $auth, $queryParams, $payload) {
            $make = fn() => new \Api\V3\Controllers\AuditController($db, $actorUserId, $auth->isAdmin(), RequestContext::audit());
            $r->get('/verify', fn() => $make()->verify($queryParams));
            $r->get('/settings', fn() => $make()->settings());
            $r->put('/settings', fn() => $make()->setSettings($payload));
        }, [$auth->requireAdmin(...)]);

        // ── Audit & provenance (admin only) ────────────────────────────
        $router->group('/audit', function (Router $r) use ($crud, $queryParams) {
            $cls = \Api\V3\Controllers\SyncController::class;
            $r->get('/sync-jobs', fn() => $crud($cls)->auditList($queryParams));
            $r->get('/sync-jobs/{id}', fn($ctx) => $crud($cls)->auditGet((string)$ctx['id'], $queryParams));
        }, [
            static function () use ($auth): void {
                $auth->requireAdmin();
                $auth->requireScope('sync:read');
            },
        ]);

        // ── Rotators ─────────────────────────────────────────────────────
        // Setup > Redirectors' permissions, as for the CRUD resources above.
        $rotators = \Api\V3\Controllers\RotatorsController::class;
        $router->group('/rotators', function (Router $r) use ($crud, $queryParams, $rotators) {
            $r->get('',                        fn() => $crud($rotators)->list($queryParams));
            $r->get('/{id}',                   fn($ctx) => $crud($rotators)->read(PathId::of($ctx)));
            $r->get('/{id}/rules',             fn($ctx) => $crud($rotators)->listRules(PathId::of($ctx)));
        }, [$setupSection]);
        // A rule set that leaves out a rule removes it: the page's save asks
        // for remove_rotator_rule then (ajax/rotator.php), and so does this.
        // An AI agent's set that does so waits for a person; its preview runs.
        $mayRemoveRules = static function (array $ids = []) use ($auth, $db, $agentRemovals, $queryParams): void {
            $auth->requirePermission($db, 'remove_rotator_rule');
            if (!writeDryRunRequested($queryParams)) {
                $agentRemovals->refuseLeftOut('a rule the redirector has', $ids);
            }
        };
        $router->group('/rotators', function (Router $r) use ($crud, $idempotent, $payload, $queryParams, $rotators, $mayRemoveRules) {
            $r->post('',                       fn() => ['_status' => 201] + $idempotent('rotators', $payload, fn() => $crud($rotators)->create($payload)));
            $r->put('/{id}',                   fn($ctx) => $crud($rotators)->update(PathId::of($ctx), $payload));
            $r->post('/{id}/rules',            fn($ctx) => $idempotent('rotators/' . PathId::of($ctx) . '/rules', $payload, fn() => $crud($rotators)->createRule(PathId::of($ctx), $payload)));
            $r->put('/{id}/rules',             fn($ctx) => $crud($rotators)->setRules(PathId::of($ctx), $payload, writeDryRunRequested($queryParams), $mayRemoveRules));
            $r->put('/{id}/rules/{ruleId}',    fn($ctx) => $crud($rotators)->updateRule(PathId::of($ctx), PathId::of($ctx, 'ruleId'), $payload));
        }, [$setupSection]);
        $router->group('/rotators', function (Router $r) use ($crud, $rotators) {
            $r->delete('/{id}', fn($ctx) => tap($crud($rotators), fn($c) => $c->delete(PathId::of($ctx))));
        }, [static function () use ($auth, $db): void { $auth->requirePermission($db, 'remove_rotator'); }, $setupSection]);
        $router->group('/rotators', function (Router $r) use ($crud, $rotators) {
            $r->delete('/{id}/rules/{ruleId}', fn($ctx) => tap($crud($rotators), fn($c) => $c->deleteRule(PathId::of($ctx), PathId::of($ctx, 'ruleId'))));
        }, [static function () use ($auth, $db): void { $auth->requirePermission($db, 'remove_rotator_rule'); }, $setupSection]);
        // A rotator's report — its totals, each rule and its default — as the
        // Overview's Rotator Breakdown shows it (ReportsController::
        // rotatorStats). The path is the rotators area; the figures are
        // report data, so a key needs read scope on both, as
        // /clicks/{id}/conversions needs it on clicks and conversions. A report
        // asks for no role permission, and is masked as the others are.
        $router->get('/rotators/{id}/stats', function ($ctx) use ($crud, $auth, $queryParams, $campaignFigures, $reportFigures) {
            $auth->requireScope('reports:read');
            return $campaignFigures($crud(\Api\V3\Controllers\ReportsController::class)->rotatorStats(PathId::of($ctx), $queryParams), $reportFigures);
        });
        // A split test read from its clicks (SplitTestsController): which
        // version is ahead and how sure that is, whether traffic split as its
        // weights say, and how much longer it needs. Report data under the
        // landing pages' and the rotators' paths, asked and masked as
        // /rotators/{id}/stats is.
        // asSeenBy() leaves out of the analysis what the counts can be read back from.
        $router->get('/landing-pages/{id}/split-test', function ($ctx) use ($crud, $auth, $db, $queryParams, $campaignFigures, $splitTestFigures) {
            $auth->requireScope('reports:read');
            $split = \Api\V3\Controllers\SplitTestsController::class;
            return $campaignFigures($split::asSeenBy($crud($split)->landingPage(PathId::of($ctx), $queryParams), $auth->hasPermission($db, 'access_to_campaign_data')), $splitTestFigures);
        });
        $router->get('/rotators/{id}/rules/{ruleId}/split-test', function ($ctx) use ($crud, $auth, $db, $queryParams, $campaignFigures, $splitTestFigures) {
            $auth->requireScope('reports:read');
            $split = \Api\V3\Controllers\SplitTestsController::class;
            return $campaignFigures($split::asSeenBy($crud($split)->rotatorRule(PathId::of($ctx), PathId::of($ctx, 'ruleId'), $queryParams), $auth->hasPermission($db, 'access_to_campaign_data')), $splitTestFigures);
        });
        // Send everyone to the version that won (SplitTestWinnerController):
        // a write of the setup, decided on report data, so it asks for both.
        $router->group('', function (Router $r) use ($crud, $auth, $db, $payload, $queryParams) {
            $winner = \Api\V3\Controllers\SplitTestWinnerController::class;
            $r->post('/landing-pages/{id}/split-test/winner', function ($ctx) use ($crud, $winner, $auth, $db, $payload, $queryParams) {
                $auth->requireScope('reports:read');
                return $crud($winner)->landingPage(PathId::of($ctx), $payload, writeDryRunRequested($queryParams), $auth->hasPermission($db, 'access_to_campaign_data'));
            });
            $r->post('/rotators/{id}/rules/{ruleId}/split-test/winner', function ($ctx) use ($crud, $winner, $auth, $db, $payload, $queryParams) {
                $auth->requireScope('reports:read');
                return $crud($winner)->rotatorRule(PathId::of($ctx), PathId::of($ctx, 'ruleId'), $payload, writeDryRunRequested($queryParams), $auth->hasPermission($db, 'access_to_campaign_data'));
            });
        }, [$setupSection]);
        // The same test read as a price test (PriceTestsController): which
        // price earns the most per visitor once refunds and the cost of a
        // sale are taken off, how sure that is, and by segment.
        // asSeenBy() leaves out of the analysis what the counts can be read back from.
        $router->get('/landing-pages/{id}/price-test', function ($ctx) use ($crud, $auth, $db, $queryParams, $campaignFigures, $priceTestFigures) {
            $auth->requireScope('reports:read');
            $price = \Api\V3\Controllers\PriceTestsController::class;
            return $campaignFigures($price::asSeenBy($crud($price)->landingPage(PathId::of($ctx), $queryParams), $auth->hasPermission($db, 'access_to_campaign_data')), $priceTestFigures);
        });
        $router->get('/rotators/{id}/rules/{ruleId}/price-test', function ($ctx) use ($crud, $auth, $db, $queryParams, $campaignFigures, $priceTestFigures) {
            $auth->requireScope('reports:read');
            $price = \Api\V3\Controllers\PriceTestsController::class;
            return $campaignFigures($price::asSeenBy($crud($price)->rotatorRule(PathId::of($ctx), PathId::of($ctx, 'ruleId'), $queryParams), $auth->hasPermission($db, 'access_to_campaign_data')), $priceTestFigures);
        });
        // How big that split test has to be, sized from its own clicks
        // (TestPlansController). A plan is the test's traffic put through
        // settings the caller chooses (the lift, the window, the filters), so
        // no masked form of it keeps the traffic hidden: it is asked for, as
        // Analyze › Test Planner is. GET /reports/test-plan plans from the
        // figures a caller sends, for any role.
        $router->get('/landing-pages/{id}/test-plan', function ($ctx) use ($crud, $auth, $db, $queryParams) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            $auth->requireScope('reports:read');
            return $crud(\Api\V3\Controllers\TestPlansController::class)->landingPage(PathId::of($ctx), $queryParams);
        });
        $router->get('/rotators/{id}/rules/{ruleId}/test-plan', function ($ctx) use ($crud, $auth, $db, $queryParams) {
            $auth->requirePermission($db, 'access_to_campaign_data');
            $auth->requireScope('reports:read');
            return $crud(\Api\V3\Controllers\TestPlansController::class)->rotatorRule(PathId::of($ctx), PathId::of($ctx, 'ruleId'), $queryParams);
        });

        // ── Multi-touch attribution ──────────────────────────────────────
        // Gated by the same role permissions as the session pages (plan
        // §6.3: one permission check per operation on every surface):
        // view_attribution_reports to read, manage_attribution_models to
        // change a model. Scope enforcement (attribution:read/write) runs as
        // well, centrally below.
        $router->group('/attribution/models', function (Router $r) use ($crud, $idempotent, $queryParams, $payload, $auth, $db) {
            $cls = \Api\V3\Controllers\AttributionController::class;
            $manage = static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'manage_attribution_models');
            };
            $r->get('',        fn() => $crud($cls)->listModels($queryParams));
            $r->get('/{id}',   fn($ctx) => $crud($cls)->getModel(PathId::of($ctx)));
            $r->post('',       function () use ($manage, $crud, $cls, $idempotent, $payload) {
                $manage();
                return ['_status' => 201] + $idempotent('attribution/models', $payload, fn() => $crud($cls)->createModel($payload));
            });
            $r->put('/{id}',   function ($ctx) use ($manage, $crud, $cls, $payload) {
                $manage();
                return $crud($cls)->updateModel(PathId::of($ctx), $payload);
            });
            $r->delete('/{id}', function ($ctx) use ($manage, $crud, $cls) {
                $manage();
                $crud($cls)->deleteModel(PathId::of($ctx));
                return null; // 204
            });
        }, [
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'view_attribution_reports');
            },
        ]);
        $router->group('/attribution', function (Router $r) use ($crud, $queryParams) {
            $cls = \Api\V3\Controllers\AttributionController::class;
            $r->get('/reports/breakdown',          fn() => $crud($cls)->breakdown($queryParams));
            $r->get('/reports/journeys',           fn() => $crud($cls)->journeyMetrics($queryParams));
            $r->get('/journeys', fn() => $crud($cls)->listJourneys($queryParams));
            $r->get('/conversions/{id}/journey',   fn($ctx) => $crud($cls)->journey(PathId::of($ctx)));
            $r->get('/queue',                      fn() => $crud($cls)->queue($queryParams));
            $r->post('/queue/retry', fn() => $crud($cls)->retryQueue());
        }, [
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'view_attribution_reports');
            },
        ]);
        // Exports (plan §6.3): a breakdown written to CSV by the export
        // runner, downloadable and optionally sent to an SSRF-checked
        // webhook. Reading the account's reports is what an export does, so
        // view_attribution_reports gates every route, the same permission
        // the dashboard's Exports tab asks for.
        $router->group('/attribution/exports', function (Router $r) use ($crud, $idempotent, $queryParams, $payload) {
            $cls = \Api\V3\Controllers\AttributionController::class;
            $r->get('',                fn() => $crud($cls)->listExports($queryParams));
            $r->get('/{id}',           fn($ctx) => $crud($cls)->getExport(PathId::of($ctx)));
            $r->get('/{id}/download',  fn($ctx) => $crud($cls)->downloadExport(PathId::of($ctx)));
            $r->post('',               fn() => ['_status' => 201] + $idempotent('attribution/exports', $payload, fn() => $crud($cls)->createExport($payload)));
            $r->post('/{id}/retry',    fn($ctx) => $crud($cls)->retryExport(PathId::of($ctx)));
            $r->delete('/{id}',        fn($ctx) => tap($crud($cls), fn($c) => $c->deleteExport(PathId::of($ctx))));
        }, [
            static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'view_attribution_reports');
            },
        ]);

        // ── App measurement ──────────────────────────────────────────────
        // The registry (both platforms), the Apple source's SKAN encodings,
        // and its postbacks — read-only here: they arrive through the public
        // receivers under /.well-known/. The literal paths are registered
        // before /apps/{id}, which would otherwise match them (first match
        // wins).
        // Role permissions mirror the Mobile Apps pages (plan §7.1, one
        // permission check per operation on every surface): reading the
        // registry, its encodings and its integrity status needs no more
        // than the Setup pages do, as MobileAppsController reads them;
        // changing anything needs manage_attribution_models, as that page's
        // writes do; the report and the rows behind it (postbacks, installs)
        // need view_attribution_reports, as MobileAppsReportController does.
        // The checks sit inside the handlers because one path carries both a
        // read and a write; the DELETE previews repeat them below.
        $router->group('/apps', function (Router $r) use ($crud, $idempotent, $queryParams, $payload, $auth, $db) {
            $apps = \Api\V3\Controllers\AppRegistrationsController::class;
            $encodings = \Api\V3\Controllers\AppSkanEncodingsController::class;
            $postbacks = \Api\V3\Controllers\AppPostbacksController::class;
            $manage = static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'manage_attribution_models');
            };
            $view = static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'view_attribution_reports');
            };
            // What Setup › Mobile Apps shows: its base class asks for
            // access_to_setup_section before anything ("Reading the list
            // needs Setup"), and these reads asked for nothing.
            $setup = static function () use ($auth, $db): void {
                $auth->requirePermission($db, 'access_to_setup_section');
            };

            $r->get('/skan-encodings',         function () use ($setup, $crud, $encodings, $queryParams) {
                $setup();
                return $crud($encodings)->list($queryParams);
            });
            $r->get('/skan-encodings/{id}',    function ($ctx) use ($setup, $crud, $encodings) {
                $setup();
                return $crud($encodings)->get(PathId::of($ctx));
            });
            $r->post('/skan-encodings',        function () use ($manage, $crud, $encodings, $idempotent, $payload) {
                $manage();
                return ['_status' => 201] + $idempotent('apps/skan-encodings', $payload, fn() => $crud($encodings)->create($payload));
            });
            $r->put('/skan-encodings/{id}',    function ($ctx) use ($manage, $crud, $encodings, $payload) {
                $manage();
                return $crud($encodings)->update(PathId::of($ctx), $payload);
            });
            $r->delete('/skan-encodings/{id}', function ($ctx) use ($manage, $crud, $encodings) {
                $manage();
                $crud($encodings)->delete(PathId::of($ctx));
                return null; // 204
            });

            $r->get('/postbacks',      function () use ($view, $crud, $postbacks, $queryParams) {
                $view();
                return $crud($postbacks)->list($queryParams);
            });
            $r->get('/postbacks/{id}', function ($ctx) use ($view, $crud, $postbacks) {
                $view();
                return $crud($postbacks)->get(PathId::of($ctx));
            });
            // Both platforms: Apple's postbacks and Android's installs
            // (AppReportController picks, and refuses a one-platform
            // grouping or filter without that platform).
            $r->get('/report',         function () use ($view, $crud, $queryParams) {
                $view();
                return $crud(\Api\V3\Controllers\AppReportController::class)->report($queryParams);
            });
            $r->post('/verify',        function () use ($view, $crud, $postbacks, $payload) {
                $view();
                return $crud($postbacks)->verify($payload);
            });

            // The traffic-source postbacks app installs' goals queued, with
            // where each stands (sent, failed, pending, …): a read, and a tab
            // of the report page, so it asks for what the report does.
            $r->get('/notifications', function () use ($view, $crud, $queryParams) {
                $view();
                return $crud(\Api\V3\Controllers\AppNotificationsController::class)->list($queryParams);
            });

            // An Android registration's installs, written only by the
            // public intake (POST /apps/installs, routed before auth), and
            // the install token for one of the caller's clicks: all reads.
            // The token is tracking plumbing (the landing page's server asks
            // for it, as it posts conversions), so it takes no role check.
            $installs = \Api\V3\Controllers\AppInstallsController::class;
            $r->get('/{id}/installs',        function ($ctx) use ($view, $crud, $installs, $queryParams) {
                $view();
                return $crud($installs)->list(PathId::of($ctx), $queryParams);
            });
            $r->get('/{id}/installs/{uuid}', function ($ctx) use ($view, $crud, $installs) {
                $view();
                return $crud($installs)->get(PathId::of($ctx), (string)$ctx['uuid']);
            });
            $r->get('/{id}/install-token',   fn($ctx) => $crud($installs)->installToken(PathId::of($ctx), $queryParams));

            // The link builder's read: the store link a campaign should send
            // its clicks to, and whether campaign_id already does (a read;
            // applying it is PUT /campaigns/{id}).
            $r->get('/{id}/store-link', function ($ctx) use ($setup, $crud, $queryParams) {
                $setup();
                return $crud(\Api\V3\Controllers\AppLinksController::class)->storeLink(PathId::of($ctx), $queryParams);
            });

            // Play Integrity (plan §5.6, §5.11): the status read, and the
            // service-account credential — set/rotate and clear. Neither
            // write is stageable: its body is a private key, which a staged
            // change would store and show to reviewers.
            $integrity = \Api\V3\Controllers\AppIntegrityController::class;
            $r->get('/{id}/integrity',               function ($ctx) use ($setup, $crud, $integrity) {
                $setup();
                return $crud($integrity)->status(PathId::of($ctx));
            });
            $r->put('/{id}/integrity-credential',    function ($ctx) use ($manage, $crud, $integrity, $payload) {
                $manage();
                return $crud($integrity)->setCredential(PathId::of($ctx), $payload);
            });
            $r->delete('/{id}/integrity-credential', function ($ctx) use ($manage, $crud, $integrity) {
                $manage();
                return $crud($integrity)->clearCredential(PathId::of($ctx));
            });

            $r->get('',            function () use ($setup, $crud, $apps, $queryParams) {
                $setup();
                return $crud($apps)->list($queryParams);
            });
            // Deliberately NOT wrapped in $idempotent, for the same reason
            // API-key creation is not: the response carries the app token,
            // which must not persist in the server-state store as a
            // replayable record. Retry safety comes from the global UNIQUE
            // (platform, app_key) instead — a duplicate create answers 409.
            $r->post('',           function () use ($manage, $crud, $apps, $payload) {
                $manage();
                return ['_status' => 201] + $crud($apps)->create($payload);
            });
            $r->get('/{id}',       function ($ctx) use ($setup, $crud, $apps) {
                $setup();
                return $crud($apps)->get(PathId::of($ctx));
            });
            $r->put('/{id}',       function ($ctx) use ($manage, $crud, $apps, $payload) {
                $manage();
                return $crud($apps)->update(PathId::of($ctx), $payload);
            });
            $r->delete('/{id}',    function ($ctx) use ($manage, $crud, $apps) {
                $manage();
                $crud($apps)->delete(PathId::of($ctx));
                return null; // 204
            });
            $r->post('/{id}/app-token/rotate', function ($ctx) use ($manage, $crud, $apps) {
                $manage();
                return $crud($apps)->rotateAppToken(PathId::of($ctx));
            });
        });

        // ── Goals (plan §2.2, §5.5) ─────────────────────────────────────
        // Definitions and versions, the campaigns that pay for them, their
        // outcomes, and the two computations (validate, evaluate) that write
        // nothing. The literal paths come before /goals/{id}.
        //
        // Goals are Setup's: a campaign's are edited on Setup › Campaigns
        // (aff_campaigns.php asks for access_to_setup_section before it
        // includes the goal editor, which saves through GoalsController) and
        // an app's on Setup › Mobile Apps (its base class asks the same, and
        // every write manage_attribution_models as well). These routes asked
        // for nothing: measured live, a Campaign viewer's key created a paid
        // goal, set its campaign's payout for it to 99.99, ran a
        // re-evaluation (which re-scores past clicks and announces new
        // outcomes to the traffic source) and read every payout back. Every
        // route now asks for access_to_setup_section ($setupSection), reads
        // and the two computations included; a write to an app's or the
        // account's goal asks for manage_attribution_models too
        // ($appGoalWrite, repeated on the DELETE preview); and the money --
        // a campaign's payout for a goal, a goal's fixed value, an outcome's
        // value -- is masked for a role without access_to_campaign_data
        // ($campaignFigures), as the reports mask theirs.
        $goalFigures = \Api\V3\Support\CampaignFigures::GOAL;
        $outcomeFigures = \Api\V3\Support\CampaignFigures::GOAL_OUTCOME;
        $router->group('/goals/plan', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\TrackingPlanController::class;
            $r->post('/preview', fn() => $crud($cls)->run($payload, false));
            $r->post('/apply', fn() => $crud($cls)->run($payload, true));
        }, [static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_setup_section');
            $auth->requirePermission($db, 'access_to_campaign_data');
            $auth->requireScope('goals:read');
        }]);

        $router->group('/goals', function (Router $r) use ($crud, $idempotent, $queryParams, $payload, $campaignFigures, $goalFigures, $outcomeFigures, $appGoalWrite) {
            $cls = \Api\V3\Controllers\GoalsController::class;

            $r->get('',               fn() => $campaignFigures($crud($cls)->list($queryParams), $goalFigures));
            $r->post('',              function () use ($crud, $cls, $idempotent, $payload, $campaignFigures, $goalFigures, $appGoalWrite) {
                $appGoalWrite(is_string($payload['scope'] ?? null) ? $payload['scope'] : null);
                return $campaignFigures(['_status' => 201] + $idempotent('goals', $payload, fn() => $crud($cls)->create($payload)), $goalFigures);
            });
            $r->post('/validate',     fn() => $crud($cls)->validate($payload));
            $r->post('/evaluate',     fn() => $crud($cls)->evaluate($payload));
            $r->get('/{id}',          fn($ctx) => $campaignFigures($crud($cls)->get(PathId::of($ctx)), $goalFigures));
            $r->put('/{id}',          function ($ctx) use ($crud, $cls, $payload, $campaignFigures, $goalFigures, $appGoalWrite) {
                $appGoalWrite($crud($cls)->scopeOf(PathId::of($ctx)));
                return $campaignFigures($crud($cls)->update(PathId::of($ctx), $payload), $goalFigures);
            });
            $r->delete('/{id}',       function ($ctx) use ($crud, $cls, $appGoalWrite) {
                $appGoalWrite($crud($cls)->scopeOf(PathId::of($ctx)));
                $crud($cls)->delete(PathId::of($ctx));
                return null; // 204
            });
            $r->get('/{id}/versions', fn($ctx) => $campaignFigures($crud($cls)->versions(PathId::of($ctx)), $goalFigures));
            $r->get('/{id}/versions/{version}', fn($ctx) => $campaignFigures($crud($cls)->version(PathId::of($ctx), PathId::of($ctx, 'version')), $goalFigures));
            $r->get('/{id}/outcomes', fn($ctx) => $campaignFigures($crud($cls)->outcomes(PathId::of($ctx), $queryParams), $outcomeFigures));
            $r->get('/{id}/campaigns', fn($ctx) => $campaignFigures($crud($cls)->campaigns(PathId::of($ctx)), $goalFigures));
            // What a campaign pays for a goal is the campaign's, set on its
            // Setup page whatever owns the goal: Setup's permission alone.
            $r->put('/{id}/campaigns/{campaignId}', fn($ctx) => $campaignFigures($crud($cls)->attachCampaign(PathId::of($ctx), PathId::of($ctx, 'campaignId'), $payload), $goalFigures));
            $r->delete('/{id}/campaigns/{campaignId}', fn($ctx) => tap($crud($cls), fn($c) => $c->detachCampaign(PathId::of($ctx), PathId::of($ctx, 'campaignId'))));
            // An account goal counting on every campaign: the account's
            // goal, so an account-goal write ($appGoalWrite) like its edits.
            $r->put('/{id}/every-campaign', function ($ctx) use ($crud, $cls, $payload, $campaignFigures, $goalFigures, $appGoalWrite) {
                $appGoalWrite($crud($cls)->scopeOf(PathId::of($ctx)));
                return $campaignFigures($crud($cls)->setEveryCampaign(PathId::of($ctx), $payload), $goalFigures);
            });
            $r->delete('/{id}/every-campaign', function ($ctx) use ($crud, $cls, $appGoalWrite) {
                $appGoalWrite($crud($cls)->scopeOf(PathId::of($ctx)));
                $crud($cls)->clearEveryCampaign(PathId::of($ctx));
                return null; // 204
            });
            $r->get('/{id}/reevaluation',  fn($ctx) => $campaignFigures($crud($cls)->reevaluationPreview(PathId::of($ctx), $queryParams), $outcomeFigures));
            $r->post('/{id}/reevaluation', function ($ctx) use ($crud, $cls, $payload, $campaignFigures, $outcomeFigures, $appGoalWrite) {
                $appGoalWrite($crud($cls)->scopeOf(PathId::of($ctx)));
                return $campaignFigures($crud($cls)->reevaluate(PathId::of($ctx), $payload), $outcomeFigures);
            });
        }, [$setupSection]);

        // ── Events (plan §2.2) ──────────────────────────────────────────
        // A web campaign's events, keyed by click_id, evaluated by its
        // goals. Not wrapped in the 201 of a create: an all-duplicate retry
        // answers 200, and the controller says which. Idempotency-Key is
        // honored as for every write; each event's own id already makes a
        // retry safe.
        $router->post('/events', fn() => $idempotent('events', $payload, fn() => $crud(\Api\V3\Controllers\EventsController::class)->create($payload)));

        // ── Users (admin-gated writes, self-or-admin for reads) ──────────
        $router->group('/users', function (Router $r) use ($db, $auth, $idempotent, $payload, $queryParams) {
            $make = fn() => new \Api\V3\Controllers\UsersController($db);
            // A user who is not there, removed or never created, is a 404 on
            // every route under /users/{id}, as GET /users/{id} is. Asked
            // after the route's authorization, so a caller refused there
            // learns nothing of which users exist.
            $liveUser = static fn(int $id) => $make()->requireUser($id);

            $r->get('/roles', fn() => $make()->listRoles());

            $r->get('', function () use ($auth, $make, $queryParams) {
                $auth->requireAdmin();
                return $make()->list($queryParams);
            });
            $r->post('', function () use ($auth, $make, $idempotent, $payload) {
                $auth->requireAdmin();
                return ['_status' => 201] + $idempotent('users', $payload, fn() => $make()->create($payload));
            });
            $r->get('/{id}', function ($ctx) use ($auth, $make) {
                $auth->requireSelfOrAdmin(PathId::of($ctx));
                return $make()->get(PathId::of($ctx));
            });
            // Writes to another user's account follow user-management.php:
            // requireSelfOrMayManageUser() and its siblings in Auth say how.
            $r->put('/{id}', function ($ctx) use ($auth, $make, $payload, $db) {
                $auth->requireSelfOrMayManageUser($db, PathId::of($ctx));
                // A rename and the active flag are the Users page's, not
                // Personal settings': they need a user you may manage, even
                // when that is you. The time zone is Personal settings'.
                if (array_key_exists('user_name', $payload) || array_key_exists('user_active', $payload)) {
                    $auth->requireMayManageUser($db, PathId::of($ctx));
                }
                if (array_key_exists('user_timezone', $payload)) {
                    $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                }
                return $make()->update(PathId::of($ctx), $payload, $auth->userId());
            });
            $r->delete('/{id}', function ($ctx) use ($auth, $make, $db) {
                $auth->requireMayDeleteUser($db, PathId::of($ctx));
                $make()->delete(PathId::of($ctx));
                return null; // 204
            });

            // Roles sub-resource
            $r->post('/{id}/roles', function ($ctx) use ($auth, $make, $payload, $db, $liveUser) {
                $auth->requireMayChangeRoles($db, PathId::of($ctx), \Api\V3\Controllers\UsersController::roleIdFrom($payload));
                $liveUser(PathId::of($ctx));
                return $make()->assignRole(PathId::of($ctx), $payload, $auth->userId());
            });
            $r->delete('/{id}/roles/{roleId}', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requireMayChangeRoles($db, PathId::of($ctx), null);
                $liveUser(PathId::of($ctx));
                $make()->removeRole(PathId::of($ctx), PathId::of($ctx, 'roleId'));
                return null;
            });

            // API keys (Personal settings: yours with the page's permission,
            // or a user you may manage)
            $r->get('/{id}/api-keys', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $make()->listApiKeys(PathId::of($ctx));
            });
            $r->post('/{id}/api-keys', function ($ctx) use ($auth, $make, $payload, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return ['_status' => 201] + $make()->createApiKey(PathId::of($ctx), $payload, $auth);
            });
            $r->delete('/{id}/api-keys/{keyId}', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                $make()->deleteApiKey(PathId::of($ctx), (string)$ctx['keyId'], $auth->userId());
                return null;
            });
            // By the ref the list answers, for a key nobody holds any more.
            // A path of its own: a key and a ref can look alike.
            $r->delete('/{id}/api-keys/by-ref/{ref}', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                $make()->deleteApiKey(PathId::of($ctx), (string)$ctx['ref'], $auth->userId(), true);
                return null;
            });
            // The key to replace is in the body: it works for a day more,
            // and a path is logged.
            $r->post('/{id}/api-keys/replace', function ($ctx) use ($auth, $make, $payload, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return ['_status' => 201] + $make()->replaceApiKey(PathId::of($ctx), $payload, $auth);
            });

            // Identity linking key (self-or-admin): what the operator's
            // server signs customer ids with (cust_sig).
            $r->get('/{id}/identity-key', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requireSelfOrMayManageUser($db, PathId::of($ctx));
                // A read that hands out a signing secret: whoever holds the
                // key can link any click to any customer id, which is a write
                // to the account's identity graph. So a read-only or
                // propose-only key (a reporting agent's) cannot fetch it.
                $auth->requireScope('users:write');
                $liveUser(PathId::of($ctx));
                return $make()->identityKey(PathId::of($ctx));
            });
            $r->post('/{id}/identity-key/rotate', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requireSelfOrMayManageUser($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $make()->rotateIdentityKey(PathId::of($ctx));
            });

            // Preferences (Personal settings: yours with the page's
            // permission, or a user you may manage; they hold the account's
            // integration secrets, which GET answers only as stored or not)
            $r->get('/{id}/preferences', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $make()->getPreferences(PathId::of($ctx));
            });
            $r->put('/{id}/preferences', function ($ctx) use ($auth, $make, $payload, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $make()->updatePreferences(
                    PathId::of($ctx),
                    $payload,
                    null,
                    // The LTV › Settings values ask what the LTV Settings writes ask.
                    static fn () => \Api\V3\Support\LtvAccess::require($auth, $db, 'settings_write'),
                    $auth->userId()
                );
            });

            // Click filtering (Personal settings' card, asked the same way):
            // the switches, the address list, and a test of one address
            // (?ip=), a read.
            $filter = fn() => new \Api\V3\Controllers\ClickFilterController($db);
            $r->get('/{id}/click-filter', function ($ctx) use ($auth, $filter, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $filter()->get(PathId::of($ctx));
            });
            $r->put('/{id}/click-filter', function ($ctx) use ($auth, $filter, $payload, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $filter()->update(PathId::of($ctx), $payload);
            });
            $r->post('/{id}/click-filter/entries', function ($ctx) use ($auth, $filter, $payload, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $filter()->addEntry(PathId::of($ctx), $payload);
            });
            $r->put(
                '/{id}/click-filter/entries/{entryId}',
                function ($ctx) use ($auth, $filter, $payload, $db, $liveUser) {
                    $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                    $liveUser(PathId::of($ctx));
                    return $filter()->updateEntry(PathId::of($ctx), PathId::of($ctx, 'entryId'), $payload);
                }
            );
            $r->delete('/{id}/click-filter/entries/{entryId}', function ($ctx) use ($auth, $filter, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                $filter()->deleteEntry(PathId::of($ctx), PathId::of($ctx, 'entryId'));
                return null;
            });
            $r->get('/{id}/click-filter/test', function ($ctx) use ($auth, $filter, $queryParams, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $filter()->test(PathId::of($ctx), $queryParams);
            });

            // Money-loss alerts (Personal settings' card, asked the same way).
            $alerts = fn() => new \Api\V3\Controllers\AlertsController($db);
            $r->get('/{id}/alert-settings', function ($ctx) use ($auth, $alerts, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $alerts()->settings(PathId::of($ctx));
            });
            $r->put('/{id}/alert-settings', function ($ctx) use ($auth, $alerts, $payload, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $alerts()->updateSettings(PathId::of($ctx), $payload);
            });
            $r->get('/{id}/alerts', function ($ctx) use ($auth, $alerts, $queryParams, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $alerts()->list(PathId::of($ctx), $queryParams);
            });
            $r->get('/{id}/watched-links', function ($ctx) use ($auth, $alerts, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $alerts()->links(PathId::of($ctx));
            });

            // Whether a user is sent the weekly brief (Account › Weekly brief's switch).
            $brief = fn() => new \Api\V3\Controllers\WeeklyBriefController($db);
            $r->get('/{id}/weekly-brief', function ($ctx) use ($auth, $brief, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $brief()->settings(PathId::of($ctx));
            });
            $r->put('/{id}/weekly-brief', function ($ctx) use ($auth, $brief, $payload, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $brief()->update(PathId::of($ctx), $payload);
            });
        });

        // ── What needs attention ─────────────────────────────────────────
        // The caller's own account, as Home shows it: the alerts and the
        // unsent postbacks to every role, the postback token notice and the
        // old Google feed notice to the roles Home shows them to, and the
        // losing campaigns to who may read GET /reports/waste. A signal the
        // caller may not see is named in the answer, not refused. A
        // dismissal is the caller's own, of an item it may see. Not
        // stageable, and no preview.
        $router->group('/dashboard/attention', function (Router $r) use ($db, $auth, $actorUserId, $queryParams, $payload) {
            $make = static fn (): \Api\V3\Controllers\AttentionController
                => new \Api\V3\Controllers\AttentionController(
                    $db,
                    $actorUserId,
                    \Prosper202\Attention\AttentionList::refusedTo($auth, $db)
                );
            $r->get('', fn() => $make()->list($queryParams));
            $r->post('/{item}/dismiss', fn($ctx) => $make()->dismiss((string) $ctx['item'], $payload));
            $r->post('/{item}/restore', fn($ctx) => $make()->restore((string) $ctx['item'], $payload));
        });

        // ── System (admin only; /health is handled above without auth) ─────
        // Account › Settings shows these (versions, cron, the data engine,
        // database size, errors): Admin, and the page's own permission,
        // access_to_settings, as the routes below ask for it. These asked for
        // Admin alone, so a custom Admin-like role without Settings read them.
        $settingsPage = static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_settings');
        };
        $router->group('/system', function (Router $r) use ($db, $queryParams) {
            $make = fn() => new \Api\V3\Controllers\SystemController($db);

            $r->get('/version',    fn() => $make()->version());
            $r->get('/db-stats',   fn() => $make()->dbStats());
            $r->get('/partitions', fn() => $make()->partitions($queryParams));
            $r->get('/cron',       fn() => $make()->cronStatus());
            $r->get('/errors',     fn() => $make()->errors($queryParams));
            $r->get('/dataengine', fn() => $make()->dataengineStatus());
            $r->get('/metrics',    fn() => $make()->metrics());
        }, [$auth->requireAdmin(...), $settingsPage]);

        // ── Administration (202-account/administration.php, api-integrations.php) ──
        // What Account › Settings shows and changes for this install, and the
        // URLs Account › API integrations hands out. Admin, as the rest of
        // /system, and the pages' own permission on top (CLAUDE.md #5):
        // access_to_settings for Settings, access_to_api_integrations for the
        // integrations. Not stageable; the one-off deletion previews with
        // `?dry_run=1` through the same handler, so it is gated identically.
        // AdministrationRoutesPermissionTest holds all of this. ($settingsPage
        // is defined above, with the older /system routes it also gates.)
        $integrationsPage = static function () use ($auth, $db): void {
            $auth->requirePermission($db, 'access_to_api_integrations');
        };
        $router->group('/system', function (Router $r) use ($crud, $payload, $queryParams) {
            $cls = \Api\V3\Controllers\AdministrationController::class;
            $r->get('/info',                     fn() => $crud($cls)->info(isset($GLOBALS['mchost']) && is_string($GLOBALS['mchost']) ? $GLOBALS['mchost'] : null));
            $r->get('/release-notes',            fn() => $crud($cls)->releaseNotes($queryParams));
            $r->get('/diagnostics',              fn() => $crud(\Api\V3\Controllers\DiagnosticsController::class)->bundle(isset($GLOBALS['mchost']) && is_string($GLOBALS['mchost']) ? $GLOBALS['mchost'] : null));
            $r->get('/login-log',                fn() => $crud($cls)->loginLog($queryParams));
            $r->get('/retention',                fn() => $crud($cls)->retention());
            $r->put('/retention',                fn() => $crud($cls)->setRetention($payload));
            $r->post('/retention/delete-before', fn() => $crud($cls)->scheduleDeletion($payload, writeDryRunRequested($queryParams)));
            $r->get('/isp-lookup',               fn() => $crud($cls)->ispLookup());
            $r->put('/isp-lookup',               fn() => $crud($cls)->setIspLookup($payload));
            $r->get('/host-survey',              fn() => $crud($cls)->hostSurvey());
            $r->put('/host-survey',              fn() => $crud($cls)->setHostSurvey($payload));
        }, [$auth->requireAdmin(...), $settingsPage]);
        // AutoCron asks the hosted service before it saves, so it has a controller of its own.
        $router->group('/system', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\AutoCronController::class;
            $r->get('/autocron', fn() => $crud($cls)->show());
            $r->put('/autocron', fn() => $crud($cls)->set($payload));
        }, [$auth->requireAdmin(...), $settingsPage]);
        $router->group('/system', function (Router $r) use ($crud, $payload) {
            $cls = \Api\V3\Controllers\AdministrationController::class;
            $r->get('/integrations', fn() => $crud($cls)->integrations());
            $r->post('/integrations/record-held', fn() => $crud($cls)->recordHeld($payload));
        }, [$auth->requireAdmin(...), $integrationsPage]);

        // ── The install's signed licence (202-account/licence.php) ───────
        // Outside the Go CLI's licence gate (isCliGateExempt()), not outside
        // these two. Not stageable: a proposal would keep the licence file.
        $router->group('/system', function (Router $r) use ($db, $payload) {
            $make = fn() => new \Api\V3\Controllers\LicenceController($db);
            $r->get('/licence', fn() => $make()->show());
            $r->post('/licence', fn() => $make()->install($payload));
            $r->post('/licence/renew', fn() => $make()->renew($payload));
        }, [$auth->requireAdmin(...), $settingsPage]);

        // ── Traffic sources another user's accounts name ─────────────────
        // What Setup › Traffic Sources' rename could leave before 1.9.79, and
        // the repair and split an operator runs on it. Gated as the install
        // settings above (it names every user's sources); a repair or split
        // also asks that the caller may act on each user it changes
        // (TrafficSourceOwnersController). Not stageable, and no preview: the
        // GET is what a repair or split would do.
        $router->group('/system', function (Router $r) use ($db, $auth, $payload) {
            $make = fn() => new \Api\V3\Controllers\TrafficSourceOwnersController($db, $auth);
            $r->get('/traffic-source-owners', fn() => $make()->report());
            $r->post('/traffic-source-owners/repair', fn() => $make()->repair($payload));
            $r->post('/traffic-source-owners/split', fn() => $make()->split($payload));
        }, [$auth->requireAdmin(...), $settingsPage]);

        // ── The edge: its key, and what it has sent ──────────────────────
        // Install-wide, so gated as the install's settings. The edge itself
        // calls /edge/... with the key made here (EdgeEndpoints, above).
        $router->group('/system/edge', function (Router $r) use ($db, $auth, $payload, $queryParams) {
            $make = fn() => new \Api\V3\Controllers\EdgeController($db, $auth->userId());
            $r->get('',          fn() => $make()->status());
            $r->post('/key',     fn() => $make()->issueKey($payload));
            $r->delete('/key',   fn() => $make()->revokeKeys());
            $r->get('/refusals', fn() => $make()->refusals($queryParams));
        }, [$auth->requireAdmin(...), $settingsPage]);

        // ── API root ─────────────────────────────────────────────────────
        $router->get('/', fn() => [
            'api' => 'Prosper202 API v3',
            'endpoints' => [
                'versions'      => '/versions',
                'capabilities'  => '/capabilities',
                'campaigns'     => '/campaigns[/setup|/{id}[/economics|/clone]], /setup/templates',
                'aff_networks'  => '/aff-networks',
                'ppc_networks'  => '/ppc-networks',
                'ppc_accounts'  => '/ppc-accounts',
                'trackers'      => '/trackers, /trackers/check-links',
                'landing_pages' => '/landing-pages',
                'setup'         => '/setup/tracking-check, /setup/progress, /landing-pages/{id}/code, /conversions/postback-code, /conversions/postbacks[/{id}[/readiness|/rotate]|/apply-mode], /ppc-networks/{id}/variables, /ppc-accounts/{id}/pixels',
                'text_ads'      => '/text-ads, /text-ads/check-copy',
                'forecast_events' => '/forecast-events',
                'campaign_overview' => '/campaigns/overview',
                'clicks'        => '/clicks',
                'conversions'   => '/conversions',
                'update'        => '/clicks/cpc, /conversions/{subids|subids/delete|subids/reset|uploads}',
                'reports'       => '/reports/{summary|breakdown|timeseries|daypart|weekpart|groups|late-sales|geo|payout|test-plan|pacing|'
                    . 'client|weekly-brief|waste|bot-clicks|budget-curves|bids|channel-mix|refused-sales|claims|cohort-curves|hour-by-day|fatigue[/learn]|payback[/learning]|account-health|skills[/{id}|/check]|'
                    . 'review-plans[/suggest|/{id}[/run|/runs]]|journal[/export|/{id}]}',
                'privacy'       => '/privacy/{requests|export|delete}',
                'referral'      => '/referral/{settings|key[/rotate]|ledger[/verify]|clicks/{click}|claims[/{id}]|receipts|resolve/{referrer}|register|registry[/{referrer}]}',
                'spend_ledger'  => '/spend-ledger[/conversions|/sync[/{id}[/run]]]',
                'learning'      => '/learning[/refresh|/hold|/release]',
                'extensions'    => '/extensions[/validate|/self|/{id}[/activate|/deactivate|/upgrade|/rollback|/rotate-credentials|/health-check|/settings]]',
                'ltv'           => '/ltv/{summary|customers|companies|breakdown|mrr|predict|products|offer-pools|offer-tests|fields|revenue|subscriptions|webhooks|integrations}[/{id}][/deliveries|/rotate-secret]',
                'rotators'      => '/rotators[/{id}/rules|/{id}/stats]',
                'split_tests'   => '/landing-pages/{id}/{split-test[/winner]|test-plan}, /rotators/{id}/rules/{ruleId}/{split-test[/winner]|test-plan}',
                'price_tests'   => '/landing-pages/{id}/price-test, /rotators/{id}/rules/{ruleId}/price-test',
                'attribution'   => '/attribution/{models|reports/breakdown|reports/journeys|journeys|conversions/{id}/journey|queue|exports}',
                'apps'          => '/apps/{id|skan-encodings|postbacks|report|notifications|verify|schema|installs}[/installs|/install-token|/store-link|/integrity|/integrity-credential]',
                'goals'         => '/goals/{id|validate|evaluate}',
                'destinations'  => '/destinations[/payload-check|/hash-match|/{id}][/test|/deliveries[/resend]|/backfill|/strategy|/oauth/start|/google-ads/accounts|/google-ads/conversion-actions|/google-ads/campaigns|/google-ads/pick|/google-ads/geo-bids]',
                'deliveries'    => '/deliveries[/{channel}/{id}/replay]',
                'integrations'  => '/integrations[/{key}][/test]',
                'ad_connections' => '/ad-connections[/{id}][/check|/setup|/spend|/campaigns|/ad-groups|/ads[/{id}[/pause|/activate|/template|/event-settings|/hints|/target|/ad-groups]]]',
                'maxx'          => '/maxx/{sites[/{siteKey}/seen|/rotate-ingest|/revoke|/connect]|experiments[/{key}[/sections|/goal|/publish|/pause|/archive|/changes|/stats|/sources|/test-plan|/results|/insights|/live|/edit-link]]}',
                'events'        => '/events',
                'users'         => '/users[/{id}[/alert-settings|/alerts|/watched-links|/weekly-brief]]',
                'dashboard'     => '/dashboard/attention[/{item}/dismiss|/{item}/restore]',
                'system'        => '/system/{health|version|db-stats|partitions|cron|errors|dataengine|metrics|info|diagnostics|release-notes|login-log|retention|retention/delete-before|isp-lookup|licence|licence/renew|autocron|host-survey|integrations|integrations/record-held|traffic-source-owners|traffic-source-owners/repair|traffic-source-owners/split|edge[/key|/refusals]}',
                'sync'          => '/sync/{plan|jobs|status|history|re-sync}',
                'changes'       => '/changes/{entity}',
                'audit'         => '/audit[/verify|/settings|/sync-jobs]',
            ],
            'auth' => 'Authorization: Bearer <api_key>',
        ]);

        // ── DELETE dry-run previews ─────────────────────────────────────
        // `?dry_run=1` on a DELETE returns what the delete would remove without
        // removing anything. Fail-closed by construction: a dry-run DELETE is
        // only ever dispatched to a handler registered here, and a DELETE with
        // dry_run set whose path has no preview is rejected — it can never fall
        // through to the real delete. Auth checks that live inside a main
        // DELETE handler are replicated on its preview below
        // (PreviewAuthParityTest holds that); group middleware runs from the
        // main match before this router is consulted, for a dry run and for a
        // staged write alike.
        $previewRouter = new Router();
        foreach ($crudMap as $resource => $class) {
            $previewRouter->delete("/$resource/{id}", fn($ctx) => $crud($class)->deletePreview(PathId::of($ctx)));
        }
        $previewRouter->delete('/reports/journal/{id}', fn($ctx) => $crud(\Api\V3\Controllers\JournalController::class)->deletePreview(PathId::of($ctx)));
        $previewRouter->delete('/reports/review-plans/{id}', fn($ctx) => $crud(\Api\V3\Controllers\ReviewPlansController::class)->deletePreview(PathId::of($ctx)));
        $previewRouter->delete('/destinations/{id}', fn($ctx) => $crud(\Api\V3\Controllers\DestinationsController::class)->deletePreview(PathId::of($ctx)));
        $previewRouter->delete('/ad-connections/{id}', fn($ctx) => $crud(\Api\V3\Controllers\AdConnectionsController::class)->deletePreview(PathId::of($ctx)));
        $previewRouter->delete('/extensions/{key}', fn($ctx) => $extensions()->uninstallPreview((string) $ctx['key']));
        $previewRouter->delete('/maxx/experiments/{key}', fn($ctx) => $crud(\Api\V3\Controllers\MaxxController::class)->deleteExperiment((string) $ctx['key'], [], true));
        $previewRouter->delete('/conversions/postbacks/{id}', fn($ctx) => $crud(\Api\V3\Controllers\SavedPostbacksController::class)->deletePreview(PathId::of($ctx)));
        $previewRouter->delete('/conversions/{id}', fn($ctx) => $crud(\Api\V3\Controllers\ConversionsController::class)->deletePreview(PathId::of($ctx)));
        $previewRouter->delete('/rotators/{id}', fn($ctx) => $crud(\Api\V3\Controllers\RotatorsController::class)->deletePreview(PathId::of($ctx)));
        $previewRouter->delete('/rotators/{id}/rules/{ruleId}', fn($ctx) => $crud(\Api\V3\Controllers\RotatorsController::class)->deleteRulePreview(PathId::of($ctx), PathId::of($ctx, 'ruleId')));
        // The Setup variables and pixels deletes ask for their groups'
        // permissions (remove_traffic_source and access_to_setup_section;
        // access_to_setup_section) in middleware, which runs from the main
        // match before this router is consulted; their handlers check
        // nothing more.
        $previewRouter->delete('/ppc-networks/{id}/variables/{variableId}', fn($ctx) => $crud(\Api\V3\Controllers\PpcNetworkVariablesController::class)->deletePreview(
            PathId::of($ctx),
            PathId::of($ctx, 'variableId')
        ));
        $previewRouter->delete('/ppc-accounts/{id}/pixels/{pixelId}', fn($ctx) => $crud(\Api\V3\Controllers\PpcAccountPixelsController::class)->deletePreview(
            PathId::of($ctx),
            PathId::of($ctx, 'pixelId')
        ));
        // The real DELETE checks manage_attribution_models inside its handler
        // (the group middleware only asks for view_attribution_reports), so
        // the preview repeats it, as the users previews repeat requireAdmin.
        $previewRouter->delete('/attribution/models/{id}', function ($ctx) use ($crud, $auth, $db) {
            $auth->requirePermission($db, 'manage_attribution_models');
            return $crud(\Api\V3\Controllers\AttributionController::class)->deleteModelPreview(PathId::of($ctx));
        });
        $previewRouter->delete('/attribution/exports/{id}', fn($ctx) => $crud(\Api\V3\Controllers\AttributionController::class)->deleteExportPreview(PathId::of($ctx)));
        // The /apps deletes check manage_attribution_models inside their
        // handlers; the previews repeat it.
        $previewRouter->delete('/apps/skan-encodings/{id}', function ($ctx) use ($crud, $auth, $db) {
            $auth->requirePermission($db, 'manage_attribution_models');
            return $crud(\Api\V3\Controllers\AppSkanEncodingsController::class)->deletePreview(PathId::of($ctx));
        });
        $previewRouter->delete('/apps/{id}', function ($ctx) use ($crud, $auth, $db) {
            $auth->requirePermission($db, 'manage_attribution_models');
            return $crud(\Api\V3\Controllers\AppRegistrationsController::class)->deletePreview(PathId::of($ctx));
        });
        // The goals routes ask for access_to_setup_section in middleware; the
        // archive of an app's or the account's goal also checks
        // manage_attribution_models inside its handler, so its preview
        // repeats that. Both previews show a goal's money, masked as the
        // goal's own reads are.
        $previewRouter->delete('/goals/{id}', function ($ctx) use ($crud, $appGoalWrite, $campaignFigures) {
            $goals = $crud(\Api\V3\Controllers\GoalsController::class);
            $appGoalWrite($goals->scopeOf(PathId::of($ctx)));
            return $campaignFigures($goals->deletePreview(PathId::of($ctx)), \Api\V3\Support\CampaignFigures::GOAL);
        });
        $previewRouter->delete('/goals/{id}/campaigns/{campaignId}', fn($ctx) => $campaignFigures($crud(\Api\V3\Controllers\GoalsController::class)->detachCampaignPreview(
            PathId::of($ctx),
            PathId::of($ctx, 'campaignId')
        ), \Api\V3\Support\CampaignFigures::GOAL));
        $previewRouter->delete('/goals/{id}/every-campaign', function ($ctx) use ($crud, $appGoalWrite, $campaignFigures) {
            $goals = $crud(\Api\V3\Controllers\GoalsController::class);
            $appGoalWrite($goals->scopeOf(PathId::of($ctx)));
            return $campaignFigures($goals->clearEveryCampaignPreview(PathId::of($ctx)), \Api\V3\Support\CampaignFigures::GOAL);
        });
        // The LTV deletes make no authorization check inside their handlers:
        // the groups' ltv:write scope and role-permission middleware, run from
        // the main match before this router is consulted, are their only ones.
        $previewRouter->group('/ltv', function (Router $r) use ($crud) {
            $cls = \Api\V3\Controllers\LtvController::class;
            $r->delete('/customers/{id}',                   fn($ctx) => $crud($cls)->deleteCustomerPreview(PathId::of($ctx)));
            $r->delete('/customers/{id}/aliases/{aliasId}', fn($ctx) => $crud($cls)->deleteCustomerAliasPreview(PathId::of($ctx), PathId::of($ctx, 'aliasId')));
            $r->delete('/companies/{id}',                   fn($ctx) => $crud($cls)->deleteCompanyPreview(PathId::of($ctx)));
            $r->delete('/fields/{id}',                      fn($ctx) => $crud($cls)->deleteFieldPreview(PathId::of($ctx)));
            $r->delete('/products/{id}',                    fn($ctx) => $crud($cls)->deleteProductPreview(PathId::of($ctx)));
            $r->delete('/webhooks/{id}',                    fn($ctx) => $crud($cls)->deleteWebhookPreview(PathId::of($ctx)));
            $r->delete('/integrations/{id}',                fn($ctx) => $crud($cls)->deleteIntegrationPreview(PathId::of($ctx)));
        });
        $previewRouter->group('/users', function (Router $r) use ($db, $auth) {
            $make = fn() => new \Api\V3\Controllers\UsersController($db);
            // A user who is not there, removed or never created, is a 404 on
            // every route under /users/{id}, as GET /users/{id} is. Asked
            // after the route's authorization, so a caller refused there
            // learns nothing of which users exist.
            $liveUser = static fn(int $id) => $make()->requireUser($id);
            $r->delete('/{id}', function ($ctx) use ($auth, $make, $db) {
                $auth->requireMayDeleteUser($db, PathId::of($ctx));
                return $make()->deletePreview(PathId::of($ctx));
            });
            $r->delete('/{id}/api-keys/{keyId}', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $make()->deleteApiKeyPreview(PathId::of($ctx), (string)$ctx['keyId']);
            });
            $r->delete('/{id}/api-keys/by-ref/{ref}', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return $make()->deleteApiKeyPreview(PathId::of($ctx), (string)$ctx['ref'], true);
            });
            $r->delete('/{id}/roles/{roleId}', function ($ctx) use ($auth, $make, $db, $liveUser) {
                $auth->requireMayChangeRoles($db, PathId::of($ctx), null);
                $liveUser(PathId::of($ctx));
                return $make()->removeRolePreview(PathId::of($ctx), PathId::of($ctx, 'roleId'));
            });
            $r->delete('/{id}/click-filter/entries/{entryId}', function ($ctx) use ($auth, $db, $liveUser) {
                $auth->requirePersonalSettingsOf($db, PathId::of($ctx));
                $liveUser(PathId::of($ctx));
                return (new \Api\V3\Controllers\ClickFilterController($db))->deleteEntryPreview(
                    PathId::of($ctx),
                    PathId::of($ctx, 'entryId')
                );
            });
        });


        // What a write would store, computed by the code that stores it and
        // written nowhere: a proposal's review shows it (StagedChangeRecord).
        // Dispatched to only from there, after the write's own middleware.
        $planRouter = new Router();
        $plan = static fn (array $values): array => ['data' => $values];
        foreach ([...$crudMap, 'apps' => \Api\V3\Controllers\AppRegistrationsController::class, 'apps/skan-encodings' => \Api\V3\Controllers\AppSkanEncodingsController::class] as $resource => $class) {
            $planRouter->post("/$resource", fn() => $plan($crud($class)->planned($payload)));
            $planRouter->put("/$resource/{id}", fn($ctx) => $plan($crud($class)->planned($payload, PathId::of($ctx))));
        }
        $planRouter->post('/campaigns/setup', fn() => $plan($crud(\Api\V3\Controllers\CampaignsController::class)->plannedSetup($payload)));
        $planRouter->post('/campaigns/{id}/clone', fn($ctx) => $plan($crud(\Api\V3\Controllers\CampaignsController::class)->cloneCampaign(PathId::of($ctx), $payload, true)['data']['record']));
        $planRouter->group('/ppc-networks/{id}/variables', function (Router $r) use ($crud, $plan, $payload) {
            $cls = \Api\V3\Controllers\PpcNetworkVariablesController::class;
            $r->post('', fn($ctx) => $plan($crud($cls)->planned(PathId::of($ctx), null, $payload)));
            $r->put('/{variableId}', fn($ctx) => $plan($crud($cls)->planned(PathId::of($ctx), PathId::of($ctx, 'variableId'), $payload)));
        });
        $planRouter->group('/ppc-accounts/{id}/pixels', function (Router $r) use ($crud, $plan, $payload) {
            $cls = \Api\V3\Controllers\PpcAccountPixelsController::class;
            $r->post('', fn($ctx) => $plan($crud($cls)->planned(PathId::of($ctx), null, $payload)));
            $r->put('/{pixelId}', fn($ctx) => $plan($crud($cls)->planned(PathId::of($ctx), PathId::of($ctx, 'pixelId'), $payload)));
        });
        $planRouter->group('/rotators', function (Router $r) use ($crud, $plan, $payload, $rotators, $auth, $db) {
            $r->post('', fn() => $plan($crud($rotators)->planned($payload)));
            $r->put('/{id}', fn($ctx) => $plan($crud($rotators)->planned($payload, PathId::of($ctx))));
            $r->post('/{id}/rules', fn($ctx) => $plan($crud($rotators)->plannedRule(PathId::of($ctx), null, $payload)));
            $r->put('/{id}/rules', fn($ctx) => $plan($rotators::plannedRuleSet($crud($rotators)->setRules(
                PathId::of($ctx),
                $payload,
                true,
                static fn () => $auth->requirePermission($db, 'remove_rotator_rule')
            )['data'])));
            $r->put('/{id}/rules/{ruleId}', fn($ctx) => $plan($crud($rotators)->plannedRule(PathId::of($ctx), PathId::of($ctx, 'ruleId'), $payload)));
        });
        $planRouter->group('/goals', function (Router $r) use ($crud, $plan, $payload) {
            $cls = \Api\V3\Controllers\GoalsController::class;
            $r->post('', fn() => $plan($crud($cls)->planned($payload)));
            $r->put('/{id}', fn($ctx) => $plan($crud($cls)->plannedVersion(PathId::of($ctx), $payload)));
            $r->put('/{id}/campaigns/{campaignId}', fn() => $plan($cls::plannedCampaign($payload)));
        });
        $planRouter->post('/conversions', fn() => $plan($crud(\Api\V3\Controllers\ConversionsController::class)->planned($payload)));
        $planRouter->post('/events', fn() => $plan($crud(\Api\V3\Controllers\EventsController::class)->planned($payload)));
        $planRouter->group('/attribution/models', function (Router $r) use ($crud, $plan, $payload) {
            $cls = \Api\V3\Controllers\AttributionController::class;
            $r->post('', fn() => $plan($crud($cls)->plannedModel($payload)));
            $r->put('/{id}', fn($ctx) => $plan($crud($cls)->plannedModel($payload, PathId::of($ctx))));
        });
        $planRouter->group('/ltv', function (Router $r) use ($crud, $plan, $payload) {
            $cls = \Api\V3\Controllers\LtvController::class;
            $r->put('/offer-pools', fn() => $plan($crud($cls)->plannedOfferPools($payload)));
            $r->post('/customers/{id}/merge', fn($ctx) => $plan($crud($cls)->plannedCustomerMerge(PathId::of($ctx), $payload)));
            $r->post('/companies/{id}/merge', fn($ctx) => $plan($crud($cls)->plannedCompanyMerge(PathId::of($ctx), $payload)));
        });
        $planRouter->group('/users/{id}', function (Router $r) use ($auth, $db, $plan, $payload) {
            $users = static fn() => new \Api\V3\Controllers\UsersController($db);
            $r->put('', fn($ctx) => $plan($users()->planned(PathId::of($ctx), $payload, $auth->userId())));
            $r->put('/preferences', fn($ctx) => $plan($users()->plannedPreferences(
                PathId::of($ctx),
                $payload,
                static fn () => \Api\V3\Support\LtvAccess::require($auth, $db, 'settings_write')
            )));
            $r->put('/alert-settings', fn($ctx) => $plan((new \Api\V3\Controllers\AlertsController($db))->planned(PathId::of($ctx), $payload)));
            $r->put('/weekly-brief', fn($ctx) => $plan((new \Api\V3\Controllers\WeeklyBriefController($db))->planned(PathId::of($ctx), $payload)));
            $filter = static fn() => new \Api\V3\Controllers\ClickFilterController($db);
            $r->put('/click-filter', fn($ctx) => $plan($filter()->planned(PathId::of($ctx), $payload)));
            $r->post('/click-filter/entries', fn() => $plan($filter()->plannedNewEntry($payload)));
            $r->put('/click-filter/entries/{entryId}', fn($ctx) => $plan($filter()->plannedEntry(PathId::of($ctx), PathId::of($ctx, 'entryId'), $payload)));
        });
        $planRouter->group('/extensions', function (Router $r) use ($extensions, $plan, $payload) {
            $r->post('', fn() => $plan($extensions()->planned('install', null, $payload)));
            $r->post('/{key}/upgrade', fn($ctx) => $plan($extensions()->planned('upgrade', (string) $ctx['key'], $payload)));
            $r->post('/{key}/deactivate', fn($ctx) => $plan($extensions()->planned('deactivate', (string) $ctx['key'], $payload)));
            $r->post('/{key}/rollback', fn($ctx) => $plan($extensions()->planned('previous', (string) $ctx['key'], $payload)));
        });

        return ['router' => $router, 'preview' => $previewRouter, 'plan' => $planRouter];
    };

    $built = $buildRouters($payload, $queryParams, $userId);
    $router = $built['router'];
    $previewRouter = $built['preview'];
    // ── Write previews ──────────────────────────────────────────────
    // `?dry_run=1` on a POST, PUT or PATCH previews only where the route's
    // own handler implements a preview: it reads writeDryRunRequested() and
    // writes nothing when asked (the Update routes, the scheduled click
    // deletion). Every other write refuses the parameter, as a DELETE with
    // no preview does. It was ignored there, so the write ran: measured
    // live, PUT /system/retention?dry_run=1 -- the spelling the route's own
    // 422 for a body dry_run told callers to use -- changed the retention
    // setting, and POST /aff-networks?dry_run=1 created a category.
    // DryRunRoutesTest holds this list to the handlers that read the flag.
    $writePreviewRouter = new Router();
    $writePreview = static fn() => true;
    $writePreviewRouter->post('/campaigns/setup', $writePreview);
    $writePreviewRouter->post('/campaigns/{id}/clone', $writePreview);
    $writePreviewRouter->post('/clicks/cpc', $writePreview);
    $writePreviewRouter->post('/clicks/delete', $writePreview);
    $writePreviewRouter->post('/privacy/delete', $writePreview);
    $writePreviewRouter->post('/spend-ledger', $writePreview);
    $writePreviewRouter->post('/ltv/revenue/{id}/references', $writePreview);
    $writePreviewRouter->group('/conversions', function (Router $r) use ($writePreview) {
        $r->post('/subids', $writePreview);
        $r->post('/subids/delete', $writePreview);
        $r->post('/subids/reset', $writePreview);
        $r->post('/postbacks/apply-mode', $writePreview);
        $r->post('/uploads', $writePreview);
        $r->post('/uploads/{id}/undo', $writePreview);
    });
    $writePreviewRouter->post('/system/retention/delete-before', $writePreview);
    $writePreviewRouter->post('/destinations/{id}/google-ads/geo-bids', $writePreview);
    $writePreviewRouter->put('/rotators/{id}/rules', $writePreview);
    $writePreviewRouter->post('/rotators/{id}/rules/{ruleId}/split-test/winner', $writePreview);
    $writePreviewRouter->post('/landing-pages/{id}/split-test/winner', $writePreview);
    $writePreviewRouter->post('/destinations/{id}/strategy', $writePreview);
    $writePreviewRouter->group('/ad-connections/{id}', function (Router $r) use ($writePreview) {
        $r->post('/campaigns/{objectId}/pause', $writePreview);
        $r->post('/campaigns/{objectId}/activate', $writePreview);
        $r->post('/campaigns/{objectId}/template', $writePreview);
        $r->post('/ad-groups/{objectId}/pause', $writePreview);
        $r->post('/ad-groups/{objectId}/activate', $writePreview);
        $r->post('/ad-groups/{objectId}/template', $writePreview);
        $r->post('/ads/{objectId}/pause', $writePreview);
        $r->post('/ads/{objectId}/activate', $writePreview);
        $r->post('/ads/{objectId}/template', $writePreview);
        $r->post('/campaigns/{objectId}/event-settings', $writePreview);
        $r->post('/ad-groups/{objectId}/hints', $writePreview);
        $r->post('/ad-groups/{objectId}/target', $writePreview);
        $r->post('/campaigns/{objectId}/ad-groups', $writePreview);
    });
    // Maxx: every write previews (MaxxController), sending Maxx reads only.
    $writePreviewRouter->group('/maxx', function (Router $r) use ($writePreview) {
        $r->post('/sites', $writePreview);
        $r->post('/sites/{siteKey}/rotate-ingest', $writePreview);
        $r->post('/sites/{siteKey}/revoke', $writePreview);
        $r->post('/sites/{siteKey}/connect', $writePreview);
        $r->post('/experiments', $writePreview);
        $r->patch('/experiments/{key}', $writePreview);
        $r->put('/experiments/{key}/sections', $writePreview);
        $r->put('/experiments/{key}/goal', $writePreview);
        $r->post('/experiments/{key}/publish', $writePreview);
        $r->post('/experiments/{key}/pause', $writePreview);
        $r->post('/experiments/{key}/archive', $writePreview);
    });
    // ── Staged writes ───────────────────────────────────────────────
    // `?staged=1` on an operator-surface write records it as a proposal
    // (server-issued change id) instead of executing it; a person applies
    // or discards it through /staged-changes. Fail-closed like dry-run: a
    // write outside this allowlist rejects the parameter rather than
    // executing, and applying re-dispatches through the real route so
    // validation and authorization re-run against current state and the
    // applier's credentials.
    $stageableRouter = new Router();
    $stageable = static fn() => true;
    foreach ($crudMap as $resource => $class) {
        $stageableRouter->group("/$resource", function (Router $r) use ($stageable) {
            $r->post('', $stageable);
            $r->put('/{id}', $stageable);
            $r->delete('/{id}', $stageable);
        });
    }
    $stageableRouter->post('/campaigns/setup', $stageable);
    $stageableRouter->post('/campaigns/{id}/clone', $stageable);
    $stageableRouter->group('/conversions', function (Router $r) use ($stageable) {
        $r->post('', $stageable);
        $r->delete('/{id}', $stageable);
    });
    // A traffic source's variables and an account's pixels are Setup records
    // like the CRUD entities they hang off: stageable, and applied through
    // the real route, whose permission middleware (access_to_setup_section,
    // and remove_traffic_source to remove a variable) runs against the applier.
    $stageableRouter->group('/ppc-networks/{id}/variables', function (Router $r) use ($stageable) {
        $r->post('', $stageable);
        $r->put('/{variableId}', $stageable);
        $r->delete('/{variableId}', $stageable);
    });
    $stageableRouter->group('/ppc-accounts/{id}/pixels', function (Router $r) use ($stageable) {
        $r->post('', $stageable);
        $r->put('/{pixelId}', $stageable);
        $r->delete('/{pixelId}', $stageable);
    });
    $stageableRouter->group('/rotators', function (Router $r) use ($stageable) {
        $r->post('', $stageable);
        $r->put('/{id}', $stageable);
        $r->delete('/{id}', $stageable);
        $r->post('/{id}/rules', $stageable);
        $r->put('/{id}/rules', $stageable);
        $r->put('/{id}/rules/{ruleId}', $stageable);
        $r->delete('/{id}/rules/{ruleId}', $stageable);
        $r->post('/{id}/rules/{ruleId}/split-test/winner', $stageable);
    });
    $stageableRouter->post('/landing-pages/{id}/split-test/winner', $stageable);
    $stageableRouter->group('/attribution/models', function (Router $r) use ($stageable) {
        $r->post('', $stageable);
        $r->put('/{id}', $stageable);
        $r->delete('/{id}', $stageable);
    });
    $stageableRouter->group('/attribution/exports', function (Router $r) use ($stageable) {
        $r->post('', $stageable);
        $r->post('/{id}/retry', $stageable);
        $r->delete('/{id}', $stageable);
    });
    $stageableRouter->group('/apps', function (Router $r) use ($stageable) {
        $r->post('/skan-encodings', $stageable);
        $r->put('/skan-encodings/{id}', $stageable);
        $r->delete('/skan-encodings/{id}', $stageable);
        $r->post('', $stageable);
        $r->put('/{id}', $stageable);
        $r->delete('/{id}', $stageable);
        $r->post('/{id}/app-token/rotate', $stageable);
    });
    $stageableRouter->group('/goals', function (Router $r) use ($stageable) {
        $r->post('', $stageable);
        $r->put('/{id}', $stageable);
        $r->delete('/{id}', $stageable);
        $r->put('/{id}/campaigns/{campaignId}', $stageable);
        $r->delete('/{id}/campaigns/{campaignId}', $stageable);
        $r->put('/{id}/every-campaign', $stageable);
        $r->delete('/{id}/every-campaign', $stageable);
        $r->post('/{id}/reevaluation', $stageable);
    });
    // Removals outside the Setup records, so that one can be proposed too. An
    // erased customer is not here: its proposal would keep the personal data
    // the erase removes.
    $stageableRouter->delete('/reports/review-plans/{id}', $stageable);
    $stageableRouter->post('/ltv/customers/{id}/merge', $stageable);
    $stageableRouter->put('/ltv/offer-pools', $stageable);
    $stageableRouter->post('/ltv/companies/{id}/merge', $stageable);
    $stageableRouter->post('/conversions/uploads/{id}/undo', $stageable);
    // An event is a write like a conversion: stageable, and applied through
    // the real route (received at apply time).
    $stageableRouter->post('/events', $stageable);
    // A ChatGPT Ads destination's optimization strategy, apart from its settings (whose PATCH carries keys).
    $stageableRouter->post('/destinations/{id}/strategy', $stageable);
    // The ChatGPT Ads campaign writes: a proposal is applied through the
    // same route, so a propose-only key (an AI connection's) proposes a
    // pause and a person applies it, as every other hosted write.
    $stageableRouter->group('/ad-connections/{id}', function (Router $r) use ($stageable) {
        $r->post('/campaigns/{objectId}/pause', $stageable);
        $r->post('/campaigns/{objectId}/activate', $stageable);
        $r->post('/campaigns/{objectId}/template', $stageable);
        $r->post('/ad-groups/{objectId}/pause', $stageable);
        $r->post('/ad-groups/{objectId}/activate', $stageable);
        $r->post('/ad-groups/{objectId}/template', $stageable);
        $r->post('/ads/{objectId}/pause', $stageable);
        $r->post('/ads/{objectId}/activate', $stageable);
        $r->post('/ads/{objectId}/template', $stageable);
        $r->post('/campaigns/{objectId}/event-settings', $stageable);
        $r->post('/ad-groups/{objectId}/hints', $stageable);
        $r->post('/ad-groups/{objectId}/target', $stageable);
        $r->post('/campaigns/{objectId}/ad-groups', $stageable);
    });
    // Maxx's writes: a propose-only key (an AI connection's) proposes a
    // publish or a new test and a person applies it through the same route,
    // which forwards it to Maxx with the install's key at apply time.
    $stageableRouter->group('/maxx', function (Router $r) use ($stageable) {
        $r->post('/sites', $stageable);
        $r->post('/sites/{siteKey}/rotate-ingest', $stageable);
        $r->post('/sites/{siteKey}/revoke', $stageable);
        $r->post('/sites/{siteKey}/connect', $stageable);
        $r->post('/experiments', $stageable);
        $r->patch('/experiments/{key}', $stageable);
        $r->put('/experiments/{key}/sections', $stageable);
        $r->put('/experiments/{key}/goal', $stageable);
        $r->post('/experiments/{key}/publish', $stageable);
        $r->post('/experiments/{key}/pause', $stageable);
        $r->post('/experiments/{key}/archive', $stageable);
        $r->delete('/experiments/{key}', $stageable);
    });
    $stageableRouter->group('/users', function (Router $r) use ($stageable) {
        $r->post('', $stageable);
        $r->put('/{id}', $stageable);
        $r->delete('/{id}', $stageable);
        $r->post('/{id}/roles', $stageable);
        $r->delete('/{id}/roles/{roleId}', $stageable);
        $r->delete('/{id}/api-keys/{keyId}', $stageable);
        $r->delete('/{id}/api-keys/by-ref/{ref}', $stageable);
        $r->post('/{id}/identity-key/rotate', $stageable);
        $r->put('/{id}/preferences', $stageable);
        $r->put('/{id}/click-filter', $stageable);
        $r->post('/{id}/click-filter/entries', $stageable);
        $r->put('/{id}/click-filter/entries/{entryId}', $stageable);
        $r->delete('/{id}/click-filter/entries/{entryId}', $stageable);
        $r->put('/{id}/alert-settings', $stageable);
        $r->put('/{id}/weekly-brief', $stageable);
    });

    // Settings are not here: a body can hold a secret. Nor are new
    // credentials: applying a proposal would show them to nobody.
    $stageableRouter->group('/extensions', function (Router $r) use ($stageable) {
        $r->post('', $stageable);
        $r->delete('/{key}', $stageable);
        $r->post('/{key}/deactivate', $stageable);
        $r->post('/{key}/upgrade', $stageable);
        $r->post('/{key}/rollback', $stageable);
    });

    $stagedChanges = fn() => (new \Api\V3\Controllers\StagedChangesController($stateStore(), $auth, $agentRemovals, static function (array $change) use ($db): void {
        // Only a proposal sent with a key was counted for a notice.
        if ((string) ($change['staged_by_key_ref'] ?? '') !== '') {
            \Prosper202\Proposals\ProposalNotices::noteDecided(
                $db,
                (int) $change['created_by'],
                (string) $change['change_id'],
                (int) $change['created_at_epoch']
            );
        }
    }))->auditedBy($auditLine);

    // Changing them asks what minting the keys they hold asks (Account ›
    // API keys); reading them and asking a check need no permission.
    $router->group('/agent-guard', function (Router $r) use ($db, $auth, $userId, $agentGuard, $signedInBySession, $payload, $queryParams) {
        $make = fn() => new \Api\V3\Controllers\AgentGuardController(
            $db,
            $userId,
            $agentGuard,
            $signedInBySession ? 'signed in as user ' . $userId : $agentGuard->callerLabel(),
            static fn (): int => (int) floor(microtime(true) * 1000),
        );
        $r->get('', fn() => $make()->get());
        $r->put('', function () use ($make, $auth, $db, $payload) {
            $auth->requirePermission($db, 'access_to_personal_settings');
            return $make()->put($payload);
        });
        $r->post('/kill', function () use ($make, $auth, $db, $payload) {
            $auth->requirePermission($db, 'access_to_personal_settings');
            return $make()->kill($payload, true);
        });
        $r->post('/reset', function () use ($make, $auth, $db, $payload) {
            $auth->requirePermission($db, 'access_to_personal_settings');
            return $make()->kill($payload, false);
        });
        $r->get('/log', fn() => $make()->log($queryParams));
        $r->post('/check', fn() => $make()->check($payload));
    });

    // What Account › Key activity shows of this key; told below what the request is.
    $keyUse = KeyUse::of($db, $userId, $signedInBySession ? '' : Auth::bearerKey($headers));
    // The record a proposal is about, read in the PROPOSER's account by the
    // routes this API serves, whose own checks run against the reader. Only
    // a GET, a delete's preview, a route that previews or a plan is ever run here.
    $stagedRecord = static fn (int $proposerId): StagedChangeRecord => new StagedChangeRecord(
        $auth,
        static function (string $m, string $p, array $body, string $as) use ($buildRouters, $writePreviewRouter, $proposerId): mixed {
            $previews = $as === 'dry_run' && $writePreviewRouter->match($m, $p) !== null;
            if (!($as === 'get' && $m === 'GET') && !($as === 'delete_preview' && $m === 'DELETE') && $as !== 'plan' && !$previews) {
                return null;
            }
            $routers = $buildRouters($body, $previews ? ['dry_run' => '1'] : [], $proposerId);
            $route = $routers['router']->match($m, $p);
            $handled = match ($as) {
                'delete_preview' => $routers['preview']->match($m, $p),
                'plan' => $routers['plan']->match($m, $p),
                default => $route,
            };
            if ($route === null || $handled === null) {
                return null;
            }
            foreach ($route['middleware'] as $mw) {
                $mw();
            }
            $answer = ($handled['handler'])($handled['pathParams']);

            return is_array($answer) ? ($answer['data'] ?? null) : null;
        }
    );

    $router->group('/staged-changes', function (Router $r) use ($stagedChanges, $stagedRecord, $buildRouters, $queryParams, $payload, $agentGuard, $auth, $db, $keyUse) {
        $r->get('', fn() => $stagedChanges()->list($queryParams));
        $r->get('/{id}/review', fn($ctx) => $stagedChanges()->review((string)$ctx['id'], $stagedRecord, new StagedChangePeople($db)));
        $r->get('/{id}', fn($ctx) => $stagedChanges()->get((string)$ctx['id']));
        $r->post('/{id}/discard', fn($ctx) => $stagedChanges()->discard((string)$ctx['id']));
        $r->post('/{id}/apply', function ($ctx) use ($stagedChanges, $stagedRecord, $buildRouters, $payload, $agentGuard, $auth, $db, $keyUse) {
            return $stagedChanges()->apply(
                (string)$ctx['id'],
                // Rebuild the routes around the recorded payload and the
                // PROPOSER's id: the write lands in the account that
                // proposed it, while authorization (requireAdmin, scope)
                // still runs against the applier's credentials below.
                function (string $m, string $p, array $body, int $proposerId, ?string $agent, array $approval) use ($buildRouters, $agentGuard, $auth, $keyUse) {
                    $target = $buildRouters($body, [], $proposerId, $approval)['router']->match($m, $p);
                    if ($target === null) {
                        throw new ConflictException('The staged operation no longer matches a route on this server.');
                    }
                    foreach ($target['middleware'] as $mw) {
                        $mw();
                    }
                    // A key the proposer's AI agent limits hold is held here
                    // too: applying is not a way round them.
                    // apply() asked for the path's own area; the write may name more.
                    foreach (writtenAreas($m, $p, $body) as $area) {
                        $auth->requireScope($area . ':write');
                    }
                    $guardLogs = checkAgentLimits($agentGuard, $proposerId, $m, $p, $body, AgentGuardGate::APPLY, true, $approval['preview']);
                    // Applied by a person: logged as the agent's proposal, so the kill switch pauses what it changed.
                    $approvedLogs = $guardLogs !== [] ? [] : $agentGuard->approved($proposerId, $agent, $m, $p, writtenAreas($m, $p, $body), $body, $approval['preview']);
                    $keyUse->movedTo(scopeAreaForPath($p));
                    try {
                        $answer = $agentGuard->run($proposerId, $p, $body, static fn (): mixed => ($target['handler'])($target['pathParams']));
                        $agentGuard->answered($proposerId, [...$guardLogs, ...$approvedLogs], $answer);
                        if (KeyUse::isReplay($answer)) {
                            // Only the proposal was settled.
                            $keyUse->movedTo('staged-changes');
                        }

                        return $answer;
                    } catch (\Throwable $e) {
                        foreach ([...$guardLogs, ...$approvedLogs] as $guardLog) {
                            $agentGuard->notRun($proposerId, $guardLog, $e);
                        }
                        throw $e;
                    } finally {
                        foreach ($guardLogs as $guardLog) {
                            $agentGuard->release($proposerId);
                        }
                        if ($approvedLogs !== []) {
                            $agentGuard->release($proposerId);
                        }
                    }
                },
                $payload,
                $stagedRecord,
                static fn (\Closure $apply): array => \Api\V3\Support\StagedApplyLock::run(new \Prosper202\Database\Connection($db), $apply)
            );
        });
    });

    // ─── Dispatch ────────────────────────────────────────────────────
    $match = $router->match($method, $path);

    if ($match === null) {
        Bootstrap::errorResponse('Not found', 404);
        exit;
    }
    RequestContext::setOperation($method . ' ' . $match['pattern']);
    $requestLog->matched($match);
    // A PATCH reaches every PUT route (Router::match), and a rule set is
    // replaced whole: a PATCH naming one rule would remove the others.
    if ($method === 'PATCH' && preg_match('#^/rotators/[^/]+/rules$#', $path) === 1) {
        throw new HttpException('A rule set is replaced whole: send it with PUT, listing every rule the redirector is to have. '
            . 'PUT /rotators/{id}/rules/{ruleId} changes one rule.', 405);
    }

    // Central scope enforcement: every authenticated endpoint requires
    // `<area>:read` for GET/HEAD and `<area>:write` for anything else, so a
    // key scoped `read` can never write and a key scoped to one area can
    // never touch another. Keys without a stored scope parse to `*` and pass
    // everything, exactly as before scoping existed. `/capabilities` and the
    // API root stay readable by any valid key — clients probe them to decide
    // what they can do. Route-level checks (requireAdmin, the ltv/sync
    // requireScope middleware) still run below; this is the floor, not a
    // replacement.
    $stagedWrite = stagedWriteRequested($method, $queryParams);
    // Read for every write, not only a DELETE: a POST, PUT or PATCH that
    // asks for a preview gets one or a 422 (below), never the write.
    $dryRun = $method === 'DELETE'
        ? deleteDryRunRequested($method, $queryParams)
        : in_array($method, ['POST', 'PUT', 'PATCH'], true) && writeDryRunRequested($queryParams);
    if ($stagedWrite && $dryRun) {
        throw new ValidationException('staged and dry_run are mutually exclusive', [
            'staged' => 'Use dry_run=1 to preview a write, or staged=1 to record it for approval — not both.',
        ]);
    }

    $scopeArea = scopeAreaForPath($path);
    $usedArea = $scopeArea;
    $scopeAction = 'read';
    if ($scopeArea === null && !Auth::isScopeExemptPath($path)) {
        // Default-deny. The route matched, so it exists; it just has no
        // scope area. Letting it through would hand every key unchecked
        // access to a whole route family — the failure mode of a mapping
        // list maintained separately from the routes themselves.
        // The 500 handler replaces the message with a generic one, so log
        // the specifics or the operator sees an unexplained failure.
        error_log(sprintf(
            'p202: refusing %s %s — its route family has no API key scope area. '
            . 'Add it to Auth::KNOWN_SCOPE_AREAS (or Auth::isScopeExemptPath if deliberately unscoped).',
            $method,
            $path
        ));
        throw new HttpException(
            'This endpoint is not mapped to an API key scope and cannot be served. '
            . 'Add its area to Auth::KNOWN_SCOPE_AREAS.',
            500
        );
    }
    if ($scopeArea !== null) {
        $scopeAction = in_array($method, ['GET', 'HEAD'], true) ? 'read' : 'write';
        if ($method === 'POST' && $path === '/sync/plan') {
            // Planning computes a diff without applying it; sync:read keys
            // could always call it through the group middleware.
            $scopeAction = 'read';
        }
        if ($stagedWrite) {
            // Staging proposes rather than performs, so a propose-only
            // (`stage`) key suffices; the write scope is required of the
            // applier instead.
            $scopeAction = 'stage';
        }
        if ($method === 'POST' && in_array($path, [
            '/ltv/offer-pools/preview', '/ltv/offer-pools/compare', '/ltv/offer-tests/preview',
        ], true)) {
            // A policy draft is too large for a query string. The preview writes nothing.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && $path === '/apps/verify') {
            // Signature verification computes over the submitted payload and
            // stores nothing — a read that arrives as POST only because the
            // postback JSON is its input. Deliberately AFTER the staged
            // override: verify?staged=1 stays a read, so a read-scoped key
            // reaches the staging branch's "staged is not supported here"
            // 422 instead of a baffling 403 about stage scope.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && $path === '/agent-guard/check') {
            // Asking what the AI agent limits decide changes no setup: a key
            // that may read them may ask, the agent they hold included.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && ($path === '/destinations/payload-check' || $path === '/destinations/hash-match')) {
            // Checking a payload or a hash computes over the body and stores
            // and sends nothing: reads that arrive as POST, as below.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && $path === '/reports/skills/check') {
            // Checking a SKILL.md computes over the body and stores nothing:
            // a read that arrives as POST because the text is its input.
            // After the staged override, as /apps/verify is.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && ($path === '/goals/validate' || $path === '/goals/evaluate' || $path === '/goals/plan/preview')) {
            // Validating a definition and evaluating definitions against
            // events compute over the body and store nothing: reads that
            // arrive as POST because the definitions are their input. After
            // the staged override for the same reason as /apps/verify.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && $path === '/privacy/export') {
            // It answers what the account holds; only the record of the request is written.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && $path === '/ltv/revenue/reconcile/preview') {
            $scopeAction = 'read';
        }
        if ($method === 'POST' && $path === '/reports/account-health') {
            // An account health check computes over the export in the body
            // (and reads the account's reports) and stores nothing. After the
            // staged override, as /apps/verify is.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && $path === '/text-ads/check-copy') {
            // Checking ad copy computes over the body (or reads the account's
            // text ads) and stores nothing. After the staged override, as
            // /apps/verify is.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && preg_match('#^/landing-pages/[^/]+/check$#', $path) === 1) {
            // "Check my page" fetches the landing page's own saved URL and
            // keeps what it found beside the page: no setup changes, so a
            // key that may read landing pages may ask. After the staged
            // override, as /apps/verify is.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && $path === '/extensions/validate') {
            // Checking a manifest computes over the body and stores nothing.
            // After the staged override, as /apps/verify is.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && $path === '/trackers/check-links') {
            // Checking links reads the account's trackers and stores
            // nothing: a read that arrives as POST because the links are
            // its input. After the staged override, as /apps/verify is.
            $scopeAction = 'read';
        }
        if ($method === 'POST' && preg_match('#^/staged-changes/[^/]+/discard$#', $path) === 1) {
            // Gated on the change's own area, like apply below. Demanding
            // `staged-changes:stage` here locked the documented granular
            // approver key (`read,campaigns:write`) out of *rejecting* a
            // proposal while leaving it able to approve one — an approval
            // queue that can only be drained by approving. The controller
            // requires `<area>:write` (an approver), or `<area>:stage` from
            // the key that staged the change, withdrawing its own proposal.
            $scopeArea = null;
        }
        if ($method === 'POST' && preg_match('#^/staged-changes/[^/]+/apply$#', $path) === 1) {
            // Applying is gated on the area the change actually touches —
            // StagedChangesController::apply() requires `<area>:write` once
            // it has read the record. Demanding `staged-changes:write` here
            // as well would lock out the documented granular approver key
            // (e.g. `read,campaigns:write`), which no scope token satisfies.
            $scopeArea = null;
        }
    }
    if ($scopeArea !== null) {
        $auth->requireScope($scopeArea . ':' . $scopeAction);
        foreach (writtenAreas($method, $path, $payload) as $area) {
            $auth->requireScope($area . ':' . $scopeAction);
        }
    }

    $keyUse->is($usedArea, match (true) {
        $stagedWrite => ApiKeyActivity::PROPOSE,
        $dryRun, $scopeAction === 'read' => ApiKeyActivity::READ,
        default => ApiKeyActivity::WRITE,
    });

    if ($stagedWrite) {
        // Record the proposal instead of executing. Fail-closed: a write
        // outside the stageable allowlist rejects the parameter — it must
        // never fall through to the immediate write.
        if ($stageableRouter->match($method, $path) === null) {
            throw new ValidationException('staged is not supported for this endpoint', [
                'staged' => 'This write cannot be staged; remove staged to perform it directly.',
            ]);
        }
        // The real route's middleware (its role gate: e.g. the attribution
        // routes' view_attribution_reports) runs before a proposal is
        // recorded, exactly as it does before the write and before a dry
        // run. Without it a key whose role may not read the area could
        // stage a DELETE and read the record back from the preview
        // embedded in the staged change. A refusal here is the route's own
        // 403, not a proposal without a preview.
        foreach ($match['middleware'] as $mw) {
            $mw();
        }
        $stagePreview = null;
        $answeredPayload = null;
        if ($method === 'DELETE') {
            $previewMatch = $previewRouter->match('DELETE', $path);
            if ($previewMatch !== null) {
                try {
                    // The preview embeds the full record in the staged
                    // change, so it is a read: a propose-only key without
                    // read scope must not obtain through staging what GET
                    // would refuse it.
                    if ($scopeArea !== null) {
                        $auth->requireScope($scopeArea . ':read');
                    }
                    $previewResponse = ($previewMatch['handler'])($previewMatch['pathParams']);
                    if (is_array($previewResponse)) {
                        $stagePreview = $previewResponse['data'] ?? null;
                    }
                } catch (AuthException) {
                    // The proposer may lack the preview's authorization (e.g.
                    // a non-admin staging a user delete for an admin to
                    // apply); stage without the embedded preview. Not-found
                    // and validation errors still propagate — a proposal
                    // that cannot name its target is rejected up front.
                    $stagePreview = null;
                }
            }
        }
        if ($method === 'POST' && preg_match('#^/ad-connections/([1-9][0-9]*)/(campaigns|ad-groups|ads)/([^/]+)/(pause|activate|template|event-settings|hints|target|ad-groups)$#', $path, $m) === 1) {
            if ($m[4] === 'hints' && !isset($payload['expected'])) {
                throw new ValidationException(
                    'Validation failed',
                    ['expected' => 'Send the list returned by the dry run.']
                );
            }
            // A ChatGPT Ads proposal carries what the person approving it needs: the object as OpenAI has it now
            // and what would change, read as the dry run reads it. The preview is a read of the area; without
            // it, or when OpenAI cannot be asked, the proposal is recorded without one.
            try {
                $auth->requireScope('ad-connections:read');
                $campaigns = new \Api\V3\Controllers\AdCampaignsController($db, $userId);
                $previewed = match ($m[4]) {
                    'pause', 'activate' => $campaigns->setStatus((int) $m[1], $m[2], $m[3], $m[4], $payload, true),
                    'template' => $campaigns->setTemplate((int) $m[1], $m[2], $m[3], $payload, true),
                    'hints' => $campaigns->setHints((int) $m[1], $m[3], $payload, true),
                    'target' => $campaigns->setTarget((int) $m[1], $m[3], $payload, true),
                    'ad-groups' => $campaigns->createAdGroup((int) $m[1], $m[3], $payload, true),
                    default => $campaigns->attachEventSettings((int) $m[1], $m[3], $payload, true),
                };
                $stagePreview = $previewed['data'] ?? null;
            } catch (AuthException | \Api\V3\Exception\UpstreamUnavailableException | \Api\V3\Exception\TooManyRequestsException $e) {
                if ($m[4] === 'ad-groups') {
                    throw $e;
                }
                $stagePreview = null;
            }
        }
        if ($method === 'POST' && preg_match('#^/extensions(?:/[^/]+/upgrade)?$#', $path) === 1) {
            // The manifest is one string in the body: the person approving
            // it is shown what it says, and one that cannot be used is refused here.
            $stagePreview = (new \Api\V3\Controllers\ExtensionsController($db, $userId, $auth))->stagePreview($payload);
        }
        if ($method === 'POST' && $path === '/campaigns/setup') {
            // The approver sees what would be created as the dry run answers
            // it, and a proposal that names no campaign, or a field there is
            // not, is refused now. A key that may not read campaigns stages it blind.
            try {
                $auth->requireScope('campaigns:read');
                $previewed = $buildRouters($payload, ['dry_run' => '1'], $userId)['router']->match($method, $path);
                $stagePreview = $previewed === null ? null : ($previewed['handler'])($previewed['pathParams'])['data'];
            } catch (AuthException) {
                $stagePreview = null;
            }
        }
        if ($method === 'POST' && preg_match('#^/destinations/([1-9][0-9]*)/strategy$#', $path, $m) === 1) {
            // The change and what the rules would have done with recent sales, read as the dry run reads it.
            try {
                $auth->requireScope('destinations:read');
                $auth->requirePermission($db, 'access_to_campaign_data');
                $previewed = (new \Api\V3\Controllers\DestinationsController($db, $userId))
                    ->setStrategy((int) $m[1], $payload, true);
                $stagePreview = $previewed['data'] ?? null;
            } catch (AuthException) {
                $stagePreview = null;
            }
        }
        if ($method === 'POST' && preg_match('#^/conversions/uploads/[^/]+/undo$#D', $path) === 1) {
            // What the undo would delete, as its dry run counts it; the rows it
            // lists stay in the dry run.
            try {
                $auth->requireScope('conversions:read');
                $previewed = (new \Api\V3\Controllers\UpdateController($db, $userId))
                    ->undoUpload(PathId::of($match['pathParams']), $payload, true);
                $stagePreview = $previewed['data'];
                unset(
                    $stagePreview['rows'],
                    $stagePreview['rows_unlisted'],
                    $stagePreview['click_values'],
                    $stagePreview['click_values_unlisted']
                );
            } catch (AuthException) {
                $stagePreview = null;
            }
        }
        $isRuleSet = \Prosper202\AgentGuard\RouteTool::isRuleSet($method, $path);
        if ($isRuleSet || ($method === 'PUT' && $path === '/ltv/offer-pools')) {
            // Each replaces a whole set. The proposal names what it leaves out,
            // and applying it removes nothing else (AgentRemovals::refuseLeftOut()).
            try {
                $auth->requireScope($scopeArea . ':read');
                $stagePreview = $isRuleSet
                    ? \Api\V3\Controllers\RotatorsController::ruleSetPreview(
                        (new \Api\V3\Controllers\RotatorsController($db, $userId))->setRules(
                            PathId::of($match['pathParams']),
                            $payload,
                            true,
                            static fn () => $auth->requirePermission($db, 'remove_rotator_rule')
                        )
                    )
                    : (new \Api\V3\Controllers\LtvController($db, $userId))->previewSaveOfferPools($payload);
            } catch (AuthException) {
                $stagePreview = null;
            }
        }
        if ($method === 'POST' && preg_match('#^/campaigns/[^/]+/clone$#', $path) === 1) {
            // The approver sees the copy as the dry run answers it, and the
            // proposal names the source's version, so applying it makes that
            // copy or none. One that names no campaign, or a field there is
            // not, is refused now. A key that may not read campaigns stages
            // it without the preview.
            $campaigns = new \Api\V3\Controllers\CampaignsController($db, $userId);
            $sourceId = PathId::of($match['pathParams']);
            $sentPayload = $payload;
            $payload = $campaigns->pinnedClone($sourceId, $payload);
            try {
                $auth->requireScope('campaigns:read');
                $stagePreview = $campaigns->cloneCampaign($sourceId, $payload, true)['data'];
            } catch (AuthException) {
                $stagePreview = null;
                $answeredPayload = $sentPayload;
            }
        }
        if ($method === 'POST' && preg_match('#^/(?:landing-pages/([^/]+)|rotators/([^/]+)/rules/([^/]+))/split-test/winner$#', $path) === 1) {
            // Who approves it sees which version gets everyone, and each weight before and after. It is read as
            // the write reads it, so what the write would refuse now is refused here, and no proposal is recorded.
            $auth->requireScope('reports:read');
            $winner = new \Api\V3\Controllers\SplitTestWinnerController($db, $userId);
            $figures = $auth->hasPermission($db, 'access_to_campaign_data');
            $ids = $match['pathParams'];
            $stagePreview = (isset($ids['ruleId'])
                ? $winner->rotatorRule(PathId::of($ids), PathId::of($ids, 'ruleId'), $payload, true, $figures)
                : $winner->landingPage(PathId::of($ids), $payload, true, $figures))['data'];
        }
        if ($scopeArea !== null) {
            // A proposal the AI agent limits refuse outright is not recorded.
            checkAgentLimits($agentGuard, $userId, $method, $path, $payload, AgentGuardGate::STAGED, true, $stagePreview);
        }
        $response = ['_status' => 202] + $keyUse->run(static fn (): array => $stagedChanges()->stage(
            $method,
            $path,
            $payload,
            $stagePreview,
            $agentGuard->covers($userId) ? $agentGuard->callerLabel() : null
        ));
        if ($answeredPayload !== null) {
            // The version added is a read of the campaign, which this key may not make.
            $response['data']['payload'] = $answeredPayload;
        }
        if (!$signedInBySession) {
            // A person proposing on their own page needs no notice of it.
            \Prosper202\Proposals\ProposalNotices::noteStaged(
                $db,
                $userId,
                (string) $response['data']['change_id'],
                (int) $response['data']['expires_at_epoch'],
                (int) $response['data']['created_at_epoch']
            );
            \Prosper202\Brief\BriefSchedule::noteProposed(
                $db,
                $userId,
                (string) $response['data']['change_id'],
                (int) $response['data']['expires_at_epoch']
            );
        }
    } else {
        // Run middleware stack
        foreach ($match['middleware'] as $mw) {
            $mw();
        }

        // Execute handler (or the dry-run preview for a DELETE that asked for one)
        if ($dryRun && $method === 'DELETE') {
            $preview = $previewRouter->match('DELETE', $path);
            if ($preview === null) {
                throw new ValidationException('dry_run is not supported for this endpoint', [
                    'dry_run' => 'This DELETE has no preview; remove dry_run to perform the delete.',
                ]);
            }
            $response = $keyUse->run(static fn (): mixed => ($preview['handler'])($preview['pathParams']));
        } elseif ($dryRun && $writePreviewRouter->match($method, $path) === null) {
            // A write whose handler has no preview: refused, never run.
            throw new ValidationException('dry_run is not supported for this endpoint', [
                'dry_run' => 'This route has no preview; remove dry_run to perform the write.',
            ]);
        } else {
            // A write a key the AI agent limits hold sends runs only when
            // they allow it; a preview is not a write and is not held.
            $guardLogs = [];
            if (!$dryRun) {
                // An AI agent's removal waits for a person, before the limits
                // are asked: they log a write they let through as run.
                $agentRemovals->refuseWrite(
                    $method,
                    $path,
                    $payload,
                    $stageableRouter->match($method, $path) !== null
                        && \Api\V3\Controllers\StagedChangesController::canRecord($path, $payload)
                );
            }
            if (!$dryRun && $scopeArea !== null && $scopeAction === 'write') {
                $guardLogs = checkAgentLimits($agentGuard, $userId, $method, $path, $payload, AgentGuardGate::DIRECT, $stageableRouter->match($method, $path) !== null);
            }
            try {
                // A previewing write's handler reads dry_run itself.
                $write = static fn (): mixed => $keyUse->run(static fn (): mixed => ($match['handler'])($match['pathParams']));
                $response = $dryRun ? $write() : $agentGuard->run($userId, $path, $payload, $write);
                $agentGuard->answered($userId, $guardLogs, $response);
            } catch (\Throwable $e) {
                foreach ($guardLogs as $guardLog) {
                    $agentGuard->notRun($userId, $guardLog, $e);
                }
                throw $e;
            } finally {
                foreach ($guardLogs as $guardLog) {
                    $agentGuard->release($userId);
                }
            }
        }
    }

    // Product analytics (consent-gated; never fails the request): which
    // client kind is used, and the setup milestone a real write reaches.
    require_once dirname(__DIR__, 2) . '/202-config/Messaging/ApiUsage.class.php';
    ApiUsage::record(
        $db,
        $userId,
        static fn (): string => ApiUsage::clientKind(
            $auth->isAiConnection(),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
        ),
        $method,
        $path,
        $response === null ? 204 : (int) ($response['_status'] ?? 200),
        $dryRun || $stagedWrite
    );

    // ─── Send response ───────────────────────────────────────────────
    if ($response === null) {
        // DELETE — 204 No Content
        http_response_code(204);
    } elseif (isset($response['_file']) && is_array($response['_file'])) {
        // A file download (an attribution export): the bytes, not JSON.
        // The filename is built by the controller from fixed parts; it is
        // still reduced to a safe set here because it reaches a header.
        $file = $response['_file'];
        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($file['filename'] ?? 'download')) ?? 'download';
        http_response_code(200);
        header('Content-Type: ' . (string) ($file['content_type'] ?? 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen((string) $file['body']));
        header('Cache-Control: no-store');
        echo (string) $file['body'];
    } elseif (isset($response['_stream']) && is_array($response['_stream'])) {
        // A file written to a temporary stream (an offline conversion file),
        // sent without reading it into memory.
        $stream = $response['_stream'];
        \Prosper202\OfflineConversion\OfflineFile::send($stream['handle'], (string) $stream['filename'], $stream['summary'] ?? null);
    } else {
        $status = $response['_status'] ?? 200;
        unset($response['_status']);
        Bootstrap::jsonResponse($response, $status);
    }

} catch (AuthException $e) {
    $code = $e->getCode() ?: 401;
    $message = $e->getMessage();
    $extra = [];
    if ($e instanceof InsufficientScopeException) {
        $keySource = ScopeRefusal::keySource($db, Auth::bearerKey($headers), RequestContext::actorUserId());
        [$message, $extra] = ScopeRefusal::answer($e, $keySource);
    }
    if ($code >= 500) {
        error_log(p202UncaughtLogLine($requestLog->failed('API v3 answered ' . $code), $e));
        $pending = Bootstrap::pendingUpgrade($db);
        if ($pending !== null) {
            [$message, $code, $extra] = [$pending, 503, ['code' => ErrorCode::UPGRADE_PENDING]];
        }
    }
    Bootstrap::errorResponse($message, $code, $extra);
} catch (ValidationException $e) {
    Bootstrap::errorResponse(
        $e->getMessage(),
        422,
        ['code' => $e->errorCode()] + ($e->getFieldErrors() ? ['field_errors' => $e->getFieldErrors()] : [])
    );
} catch (ConflictException $e) {
    Bootstrap::errorResponse(
        $e->getMessage(),
        409,
        ['code' => $e->errorCode()] + ($e->getDetails() ? ['details' => $e->getDetails()] : [])
    );
} catch (WriteCommittedException $e) {
    error_log(p202UncaughtLogLine($requestLog->failed('API v3 write committed, then failed'), $e));
    Bootstrap::errorResponse(
        $e->getMessage(),
        $e->getHttpStatus(),
        ['code' => $e->errorCode()] + ($e->getDetails() !== [] ? ['details' => $e->getDetails()] : [])
    );
} catch (TooManyRequestsException $e) {
    header('Retry-After: ' . $e->retryAfter);
    Bootstrap::errorResponse(
        $e->getMessage(),
        429,
        ['code' => $e->errorCode(), 'retry_after_seconds' => $e->retryAfter] + $e->getDetails()
    );
} catch (UpstreamUnavailableException $e) {
    // Another service's failure, in its own words: nothing here is broken, so the upgrade is not named for it.
    error_log(p202UncaughtLogLine($requestLog->failed('API v3 answered ' . $e->getHttpStatus() . ' for an ad platform'), $e));
    $extra = ['code' => $e->errorCode(), 'details' => $e->getDetails()];
    if ($e->retryAfter !== null) {
        header('Retry-After: ' . $e->retryAfter);
        $extra = ['retry_after_seconds' => $e->retryAfter] + $extra;
    }
    Bootstrap::errorResponse($e->getMessage(), $e->getHttpStatus(), $extra);
} catch (GuardRefusedException $e) {
    Bootstrap::errorResponse($e->getMessage(), 403, ['code' => $e->errorCode(), 'details' => $e->getDetails()]);
} catch (HttpException $e) {
    $code = $e->getHttpStatus();
    $message = $e->getMessage();
    $errorCode = $e->errorCode();
    if ($code >= 500) {
        // The answer names no cause but a pending upgrade; the log keeps it.
        error_log(p202UncaughtLogLine($requestLog->failed('API v3 answered ' . $code), $e));
        $pending = Bootstrap::pendingUpgrade($db);
        [$message, $code, $errorCode] = $pending !== null
            ? [$pending, 503, ErrorCode::UPGRADE_PENDING]
            : ['Internal server error', $code, $errorCode];
    }
    Bootstrap::errorResponse($message, $code, ['code' => $errorCode]);
} catch (\Throwable $e) {
    error_log(p202UncaughtLogLine($requestLog->failed('API v3 answered 500'), $e));
    $pending = Bootstrap::pendingUpgrade($db);
    Bootstrap::errorResponse(
        $pending ?? 'Internal server error',
        $pending !== null ? 503 : 500,
        ['code' => $pending !== null ? ErrorCode::UPGRADE_PENDING : ErrorCode::SERVER_ERROR]
    );
}

// ─── Helper ──────────────────────────────────────────────────────────
/**
 * Execute a side-effect on an object and return null (for DELETE handlers).
 */
function tap(object $obj, callable $fn): null
{
    $fn($obj);
    return null;
}

/**
 * Whether a DELETE request asked for a dry-run preview. The parameter is
 * strictly validated: an unrecognized value is an error, never a fall-through
 * to the real delete — a typo like dry_run=tru must not destroy data.
 */
function deleteDryRunRequested(string $method, array $queryParams): bool
{
    if ($method !== 'DELETE' || !array_key_exists('dry_run', $queryParams)) {
        return false;
    }
    $flag = strtolower(trim((string)$queryParams['dry_run']));
    if (in_array($flag, ['1', 'true', 'yes', ''], true)) {
        return true;
    }
    if (in_array($flag, ['0', 'false', 'no'], true)) {
        return false;
    }
    throw new ValidationException('Invalid dry_run value', [
        'dry_run' => "Use dry_run=1 to preview the delete, or omit the parameter to perform it (got '$flag').",
    ]);
}

/**
 * Whether a POST, PUT or PATCH asked for a preview with `?dry_run=1`. Read
 * by the dispatcher for every write, which refuses it where the route has
 * no preview ($writePreviewRouter), and by a previewing route's handler,
 * which previews instead of writing; the strict values are
 * deleteDryRunRequested()'s, so a typo like dry_run=tru is an error and
 * never the write.
 */
function writeDryRunRequested(array $queryParams): bool
{
    if (!array_key_exists('dry_run', $queryParams)) {
        return false;
    }
    $raw = $queryParams['dry_run'];
    $flag = is_string($raw) ? strtolower(trim($raw)) : null;
    if (in_array($flag, ['1', 'true', 'yes', ''], true)) {
        return true;
    }
    if (in_array($flag, ['0', 'false', 'no'], true)) {
        return false;
    }
    throw new ValidationException('Invalid dry_run value', [
        'dry_run' => 'Use dry_run=1 to preview without writing, or omit the parameter to write (got '
            . ($flag === null ? 'a list' : "'$flag'") . ').',
    ]);
}

/**
 * Map a request path to the scope area that governs it, or null for paths
 * exempt from scope checks (discovery metadata and the pre-auth endpoints).
 */
function scopeAreaForPath(string $path): ?string
{
    return Auth::scopeAreaForPath($path);
}

/**
 * The areas a request to $path is held to, by the key's scopes and by the AI
 * agent limits: the path's own, and for a write that makes records of several
 * kinds each of theirs, as their own routes would ask.
 *
 * @param array<array-key, mixed> $body
 * @return list<string>
 */
function writtenAreas(string $method, string $path, array $body): array
{
    if ($method === 'POST' && $path === '/setup/tracking-check') {
        return \Api\V3\Controllers\TrackingCheckController::WRITTEN_AREAS;
    }
    if ($method === 'POST' && $path === '/campaigns/setup') {
        return \Api\V3\Controllers\CampaignsController::setupAreas($body);
    }
    $area = scopeAreaForPath($path);

    return $area === null ? [] : [$area];
}

/**
 * The AI agent limits' check of a write, for each area it writes
 * (AgentGuardGate::checkEach()).
 *
 * @param array<array-key, mixed> $body
 * @return list<int> the log ids to release() and, when the write fails, notRun()
 */
function checkAgentLimits(AgentGuardGate $guard, int $accountId, string $method, string $path, array $body, string $source, bool $stageable, ?array $preview = null): array
{
    return $guard->checkEach($accountId, $method, $path, writtenAreas($method, $path, $body), $source, $stageable, $body, $preview);
}

/**
 * Whether a mutating request asked to be staged for approval instead of
 * executed. Same strict validation as dry_run: an unrecognized value is an
 * error, never a fall-through to the immediate write.
 */
function stagedWriteRequested(string $method, array $queryParams): bool
{
    if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) || !array_key_exists('staged', $queryParams)) {
        return false;
    }
    $flag = strtolower(trim((string)$queryParams['staged']));
    if (in_array($flag, ['1', 'true', 'yes', ''], true)) {
        return true;
    }
    if (in_array($flag, ['0', 'false', 'no'], true)) {
        return false;
    }
    throw new ValidationException('Invalid staged value', [
        'staged' => "Use staged=1 to stage the write for approval, or omit the parameter to perform it (got '$flag').",
    ]);
}

function shouldEmitDeprecationNotice(string $path, string $requestedVersion): bool
{
    if ($requestedVersion !== '') {
        return false;
    }

    // Only emit for legacy v3 workload paths, never for health/version discovery.
    if ($path === '/versions' || $path === '/system/health') {
        return false;
    }

    return str_starts_with($path, '/sync')
        || str_starts_with($path, '/changes')
        || str_starts_with($path, '/audit/sync-jobs')
        || str_contains($path, '/bulk-upsert');
}
