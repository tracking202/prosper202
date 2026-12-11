<?php

namespace Tests\Benchmarks\RealBackendFixture;

use Illuminate;
use RuntimeException;

require_once __DIR__ . '/bootstrap.php';

function realBackendServeRequest()
{
    if (\PHP_SAPI !== 'cli-server') {
        \http_response_code(404);
        exit;
    }
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $paths = array(
        '/v3/benchmarks/accepted',
        '/v3/benchmarks/contribute',
        '/v3/benchmarks/read',
        '/v3/benchmarks/delete',
    );
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($path, $paths, true)) {
        http_response_code(404);
        exit;
    }
    list($app, $database, $config, $root) = realBackendContext();
    $router = realBackendRouter($app, $root);
    $request = Illuminate\Http\Request::capture();
    $app->instance('request', $request);
    $response = $router->dispatch($request);
    $directory = realBackendFixtureDirectory();
    $entry = json_encode(
        array(
            'path' => $path,
            'body' => $request->getContent(),
            'status' => $response->getStatusCode(),
            'response' => $response->getContent(),
        )
    );
    if (!is_string($entry)) {
        throw new RuntimeException('The backend fixture could not encode its response log');
    }
    if (file_put_contents($directory . '/requests.jsonl', $entry . "\n", FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('The backend fixture could not record its response');
    }
    $counter = $directory . '/discard-' . basename($path);
    if (is_file($counter)) {
        $contents = file_get_contents($counter);
        if ($contents === false) {
            throw new RuntimeException('The backend fixture could not read its response fault');
        }
        $remaining = (int) $contents;
        if ($remaining > 0) {
            if (file_put_contents($counter, (string) ($remaining - 1), LOCK_EX) === false) {
                throw new RuntimeException('The backend fixture could not consume its response fault');
            }
            http_response_code(200);
            exit;
        }
    }
    $response->send();
}
