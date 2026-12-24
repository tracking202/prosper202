<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * A stand-in for an app that signs in to an install
 * (documentation/api/35-app-sign-in.md), as small as a real one can be:
 *
 *   php stand-in-app.php <server address> [client name] [device name] [listen host]
 *
 * It prints {"open": <approval link>} and waits, on a real socket on this
 * computer, for the browser to bring the answer, then exchanges the code and
 * prints {"signed_in": {...}} or {"refused": "<why>"}. listen host is
 * 127.0.0.1 or [::1].
 */

const WAIT_SECONDS = 60;

/** @param array<string, string>|null $body */
function ask(string $url, ?array $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_USERAGENT => 'stand-in-app/1.0']);
    if ($body !== null) {
        curl_setopt_array($ch, [CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    }
    $raw = curl_exec($ch);
    $answer = [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_string($raw) ? json_decode($raw, true) : null];
    curl_close($ch);
    return $answer;
}

function say(array $line): void
{
    fwrite(STDOUT, json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
}

function finish(array $line): never
{
    say($line);
    exit(isset($line['signed_in']) ? 0 : 1);
}

/** The address as the person means it: host, port and path, without the scheme. */
function place(string $url): string
{
    return strtolower((string) preg_replace('#^https?://#i', '', rtrim($url, '/')));
}

$random = static fn (): string => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$server = rtrim($argv[1] ?? '', '/') . '/';
$client = $argv[2] ?? 'Stand-in app';
$device = $argv[3] ?? 'Test computer';
$host = $argv[4] ?? '127.0.0.1';

[$status, $offer] = ask($server . 'api/v3/connect/app');
if ($status !== 200 || ($offer['data']['app_sign_in'] ?? null) !== 1) {
    finish(['refused' => 'this server does not sign apps in']);
}
$listener = stream_socket_server("tcp://$host:0", $errno, $why);
if ($listener === false) {
    finish(['refused' => "cannot listen on $host: $why"]);
}
$at = (string) stream_socket_get_name($listener, false);
$redirect = "http://$host:" . substr($at, strrpos($at, ':') + 1) . '/callback';
$state = $random();
$verifier = $random();
say(['open' => $server . $offer['data']['approval_path'] . '?' . http_build_query([
    'redirect_uri' => $redirect,
    'state' => $state,
    'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
    'code_challenge_method' => 'S256',
    'client_name' => $client,
    'device_name' => $device,
    'install' => $server,
])]);

$until = time() + WAIT_SECONDS;
while (time() < $until) {
    $browser = @stream_socket_accept($listener, max(1, $until - time()));
    if ($browser === false) {
        continue;
    }
    stream_set_timeout($browser, 5);
    $line = (string) fgets($browser, 8192);
    while (($header = fgets($browser, 8192)) !== false && rtrim($header) !== '') {
        continue;
    }
    $reply = static function (string $status, string $text) use ($browser): void {
        fwrite($browser, "HTTP/1.1 $status\r\nContent-Type: text/plain; charset=utf-8\r\nCache-Control: no-store\r\n"
            . 'Content-Length: ' . strlen($text) . "\r\nConnection: close\r\n\r\n" . $text);
        fclose($browser);
    };
    $query = [];
    $target = explode(' ', $line)[1] ?? '';
    parse_str((string) parse_url('http://x' . $target, PHP_URL_QUERY), $query);
    // Anything on this computer can call: only the answer to this sign-in's own state is one.
    if (!str_starts_with($line, 'GET /callback?') || !is_string($query['state'] ?? null) || !hash_equals($state, $query['state'])) {
        $reply('404 Not Found', 'Not a sign-in this app started.');
        continue;
    }
    // Another install answered: its code must never be sent to this one.
    if (!is_string($query['iss'] ?? null) || place($query['iss']) !== place($server)) {
        $reply('400 Bad Request', 'Another server answered this sign-in.');
        finish(['refused' => 'iss is ' . json_encode($query['iss'] ?? null)]);
    }
    if (!is_string($query['code'] ?? null)) {
        $reply('200 OK', 'Not signed in. You can close this page.');
        finish(['refused' => (string) ($query['error'] ?? 'no code')]);
    }
    [$status, $answer] = ask($server . 'api/v3/connect/app/token', [
        'code' => $query['code'],
        'code_verifier' => $verifier,
        'redirect_uri' => $redirect,
    ]);
    if ($status !== 200) {
        $reply('200 OK', 'Not signed in. You can close this page.');
        finish(['refused' => $status . ' ' . json_encode($answer)]);
    }
    $reply('200 OK', 'Signed in. You can close this page.');
    finish(['signed_in' => $answer['data']]);
}
finish(['refused' => 'nobody answered']);
