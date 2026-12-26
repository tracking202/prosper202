<?php

/**
 * The Partner Platform's /v1 as the WHMCS module uses it, under `php -S`, with its rows in the JSON file
 * P202_API_STATE names.
 * Its refusals are those of workers/partners in tracking202/p202-edge.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$file = (string) getenv('P202_API_STATE');
if ($file === '') {
    http_response_code(500);
    exit;
}
$state = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = (string) $_SERVER['REQUEST_METHOD'];
$raw = (string) file_get_contents('php://input');
$key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
// The cron job reads its credential every time, so that is counted apart.
$state[str_starts_with($path, '/v1/credential') ? 'looks' : 'calls'][] = "$method $path";

$answer = static function (int $status, array $body) use (&$state, $file, $key, $method, $path, $raw): never {
    if ($method === 'POST' && $status < 300) {
        $state['keys'][$key] = ["$method $path $raw", $status, $body];
    }
    $lost = $state['lose'] ?? null;
    if ($lost !== null && $method === $lost) {
        unset($state['lose']);
        [$status, $body] = [502, ['error' => 'a gateway']];
    }
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR));
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body === [] ? new stdClass() : $body, JSON_THROW_ON_ERROR);
    exit;
};
$no = static fn (int $status, string $code, string $message): never => $answer(
    $status,
    ['error' => ['code' => $code, 'message' => $message, 'request_id' => 'req_1']]
);

$credential = substr((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), 7);
[$made, $ends] = $state['credentials'][$credential] ?? $no(401, 'unauthorized', 'the credential is not good');
if ($ends <= time()) {
    $no(401, 'credential_expired', 'this partner credential has expired; ask Prosper202 for a new one');
}
$body = [];
if ($method === 'POST') {
    if ($key === null || !preg_match('/^[\x21-\x7e]{1,200}$/', $key)) {
        $no(400, 'idempotency_key_required', 'send an Idempotency-Key header');
    }
    if (isset($state['keys'][$key])) {
        [$first, $status, $said] = $state['keys'][$key];
        $first === "$method $path $raw" ? $answer($status, $said) : $no(
            409,
            'idempotency_key_reused',
            'the key was used with a different request'
        );
    }
    if ($raw === '' || $raw[0] !== '{') {
        $no(400, 'invalid_body', 'the body must be a JSON object');
    }
    $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
}

if ("$method $path" === 'GET /v1/credential') {
    $answer(200, ['created_at' => gmdate('Y-m-d\TH:i:s\Z', $made), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $ends)]);
}
if ("$method $path" === 'POST /v1/credential/rotate') {
    $new = 'p202p_new' . count($state['credentials']) . '_fresh_secret';
    $state['credentials'][$credential][1] = min($ends, time() + 86400);
    $state['credentials'][$new] = ($state['broken'] ?? false) ? [0, 0] : [time(), time() + 90 * 86400];
    $answer(201, ['credential' => $new, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 90 * 86400)]);
}
if ("$method $path" === 'GET /v1/hosts') {
    $answer(200, ['hosts' => $state['hosts'], 'next' => null]);
}
if ("$method $path" === 'POST /v1/deployments') {
    $fields = ['external_ref', 'customer_ref', 'host_id', 'tracking_domain', 'plan_code', 'cpanel_username', 'folder'];
    if (array_diff($fields, array_keys($body)) || array_diff(array_keys($body), $fields)) {
        $no(422, 'invalid_field', 'the fields are not ' . implode(', ', $fields));
    }
    if (!in_array($body['host_id'], array_column($state['hosts'], 'host_id'), true)) {
        $no(422, 'invalid_field', 'host_id is not one of your hosts');
    }
    if (!preg_match('/^([a-z0-9-]+\.)+[a-z]+$/', $body['tracking_domain'])) {
        $no(422, 'invalid_field', 'tracking_domain must be a lower-case domain name');
    }
    foreach ($state['deployments'] as $other) {
        if ($other['customer_ref'] === $body['customer_ref'] && $other['state'] !== 'terminated') {
            $no(409, 'tenant_exists', 'this customer_ref already has a deployment');
        }
        if ($other['external_ref'] === $body['external_ref']) {
            $no(409, 'external_ref_in_use', 'another of your deployments already has this external_ref');
        }
    }
    $id = 'dep_' . str_pad((string) (count($state['deployments']) + 1), 32, '0', STR_PAD_LEFT);
    $state['deployments'][$id] = $body + [
        'deployment_id' => $id,
        'state' => 'requested',
        'url' => null,
        'last_error' => null,
        'link' => ['state' => 'none', 'url' => null],
    ];
    $answer(202, ['deployment_id' => $id, 'state' => 'requested']);
}
if (
    !preg_match(
        '#^/v1/deployments/(dep_\d{32})(?:/(suspend|resume|terminate|retry|owner-link))?$#',
        $path,
        $m
    ) || !isset($state['deployments'][$m[1]])
) {
    $no(404, 'not_found', 'there is no such deployment');
}
$is = &$state['deployments'][$m[1]];
$what = $m[2] ?? '';
if ($method === 'GET') {
    $answer(200, $what === 'owner-link' ? ['deployment_id' => $m[1]] + $is['link'] : $is);
}
if ($what === 'retry') {
    if ($is['last_error'] === null) {
        $no(409, 'nothing_to_retry', 'the last job of this deployment has not failed');
    }
    $is['last_error'] = null;
    $answer(202, ['deployment_id' => $m[1], 'state' => $is['state']]);
}
if ($what === 'owner-link') {
    $is['link'] = ['state' => 'coming', 'url' => null];
    $answer(202, ['deployment_id' => $m[1], 'state' => 'coming']);
}
$from = [
    'suspend' => ['active', 'grace'],
    'resume' => ['suspended'],
    'terminate' => ['requested', 'provisioning', 'verifying', 'active', 'grace', 'suspended'],
];
$to = ['suspend' => 'suspended', 'resume' => 'active', 'terminate' => 'terminated'];
if (!in_array($is['state'], $from[$what], true)) {
    $no(409, 'transition_not_allowed', "a deployment that is {$is['state']} cannot become {$to[$what]}");
}
$is['state'] = $to[$what];
$answer(202, ['deployment_id' => $m[1], 'state' => $is['state']]);
