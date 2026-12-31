<?php

declare(strict_types=1);

// The installer's checks as JSON (Prosper202\Setup\Preflight), for whatever
// sets an install up. Answered only until an account exists; after that the
// same report is bin/p202-preflight's, on the server.

use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Setup\Preflight;
use Prosper202\Setup\PreflightProbe;

require_once __DIR__ . '/version.php';
require_once __DIR__ . '/functions-setup-config.php';
require_once __DIR__ . '/Setup/preflight-autoload.php';
require_once __DIR__ . '/functions-shared.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$root = dirname(__DIR__);
$configured = file_exists($root . '/202-config.php');
$source = $configured ? file_get_contents($root . '/202-config.php') : '';
$config = p202_setup_config_values($source === false ? '' : $source);
if (
    p202_setup_config_locked(
        $configured,
        $config['dbhost'] ?? null,
        $config['dbuser'] ?? null,
        $config['dbpass'] ?? null,
        $config['dbname'] ?? null
    )
) {
    http_response_code(403);
    echo json_encode([
        'error' => 'This install has an account, or its database could not be asked whether it has one.'
            . ' Run bin/p202-preflight --json on the server.',
    ], JSON_THROW_ON_ERROR);
    exit;
}

$report = (new Preflight(
    new PreflightProbe($root, $configured ? [
        'host' => $config['dbhost'],
        'user' => $config['dbuser'],
        'pass' => $config['dbpass'] ?? '',
        'name' => $config['dbname'],
    ] : null),
    TrackingBaseUrl::requestOrigin($_SERVER) . rtrim(get_absolute_url(), '/')
))->report();
$json = json_encode(
    $report,
    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
);
// The status answers a caller that reads nothing else.
http_response_code($report['verdict'] === Preflight::READY ? 200 : 503);
echo $json . "\n";
