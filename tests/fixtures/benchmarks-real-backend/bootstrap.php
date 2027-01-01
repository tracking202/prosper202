<?php

namespace Tests\Benchmarks\RealBackendFixture;

use App;
use CreateBenchmarkTables;
use Exception;
use Illuminate;
use Monolog;
use ReflectionClass;
use RuntimeException;

function realBackendFixtureDirectory()
{
    $directory = realpath((string) getenv('P202_BENCHMARKS_FIXTURE_DIR'));
    if ($directory === false || strpos(basename($directory), 'p202-benchmarks-backend-') !== 0) {
        throw new RuntimeException('P202_BENCHMARKS_FIXTURE_DIR must name the temporary backend fixture directory');
    }

    return $directory;
}

function realBackendContext()
{
    $root = realpath((string) getenv('P202_BENCHMARKS_BACKEND_ROOT'));
    if ($root === false || !is_file($root . '/vendor/autoload.php')) {
        throw new RuntimeException(
            'P202_BENCHMARKS_BACKEND_ROOT must contain the backend and its Composer dependencies'
        );
    }
    require_once $root . '/vendor/autoload.php';
    date_default_timezone_set('UTC');
    $aliases = array(
        'Schema' => 'Illuminate\Support\Facades\Schema',
        'Route' => 'Illuminate\Support\Facades\Route',
        'DB' => 'Illuminate\Support\Facades\DB',
        'Log' => 'Illuminate\Support\Facades\Log',
        'Cache' => 'Illuminate\Support\Facades\Cache',
    );
    foreach ($aliases as $alias => $class) {
        if (!class_exists($alias)) {
            class_alias($class, $alias);
        }
    }

    $config = require $root . '/config/benchmarks.php';
    $config['enabled'] = true;
    $config['key_secret'] = 'test-secret-0123456789-abcdefghijklmnopq';
    $app = new Illuminate\Container\Container();
    Illuminate\Container\Container::setInstance($app);
    $app->instance('config', new Illuminate\Config\Repository(array('benchmarks' => $config)));
    $capsule = new Illuminate\Database\Capsule\Manager($app);
    $capsule->addConnection(
        array(
            'driver' => 'sqlite',
            'database' => realBackendFixtureDirectory() . '/backend.sqlite',
            'prefix' => '',
        )
    );
    $app->instance('db', $capsule->getDatabaseManager());
    Illuminate\Support\Facades\Facade::clearResolvedInstances();
    Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $database = $capsule->getConnection();
    $database->statement('PRAGMA busy_timeout = 5000');

    $cache = new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore());
    $app->instance('cache', $cache);
    $app->instance('Illuminate\Contracts\Cache\Repository', $cache);
    $logger = new Monolog\Logger('benchmarks-integration');
    $logger->pushHandler(new Monolog\Handler\NullHandler());
    $app->instance('log', $logger);
    $app->alias('request', 'Illuminate\Http\Request');
    $factory = new ReflectionClass('Illuminate\Routing\ResponseFactory');
    $app->instance('Illuminate\Contracts\Routing\ResponseFactory', $factory->newInstanceWithoutConstructor());

    return array($app, $database, $config, $root);
}

function realBackendRouter($app, $root)
{
    $router = new Illuminate\Routing\Router(new Illuminate\Events\Dispatcher($app), $app);
    $app->instance('router', $router);
    $kernel = new ReflectionClass('App\Http\Kernel');
    $defaults = $kernel->getDefaultProperties();
    foreach ($defaults['routeMiddleware'] as $name => $class) {
        $router->middleware($name, $class);
    }
    Illuminate\Support\Facades\Facade::clearResolvedInstances();
    $router->group(
        array('namespace' => 'App\Http\Controllers'),
        function () use ($root) {
            require $root . '/app/Http/routes.php';
        }
    );

    return $router;
}

function realBackendInitialize($database, $root)
{
    require_once $root . '/database/migrations/2026_12_04_000001_create_benchmark_tables.php';
    $migration = new CreateBenchmarkTables();
    $migration->up();
    $database->statement(
        'CREATE TABLE customers (id INTEGER PRIMARY KEY, created_at DATETIME NULL, api_key VARCHAR(64) NULL)'
    );
    $database->statement(
        'CREATE TABLE messaging_installs (id INTEGER PRIMARY KEY, install_hash VARCHAR(70), customer_id INTEGER,'
            . ' status VARCHAR(10), p202_version VARCHAR(20), first_seen_at DATETIME, last_seen_at DATETIME,'
            . ' created_at DATETIME, updated_at DATETIME)'
    );
    $database->statement(
        'CREATE TABLE bandit_p202_links (id INTEGER PRIMARY KEY, install_hash VARCHAR(70),'
            . ' customer_id INTEGER, status VARCHAR(10))'
    );
    foreach (array(42, 43) as $customer) {
        $database->table('customers')->insert(
            array(
                'id' => $customer, 'created_at' => '2020-01-01 00:00:00', 'api_key' => 'live-key-' . $customer,
            )
        );
    }
    $old = gmdate('Y-m-d H:i:s', time() - 400 * 86400);
    foreach (array('install-hash-one', 'install-hash-two') as $hash) {
        $database->table('messaging_installs')->insert(
            array(
                'install_hash' => $hash, 'customer_id' => 42, 'status' => 'active',
                'first_seen_at' => $old, 'last_seen_at' => $old, 'created_at' => $old, 'updated_at' => $old,
            )
        );
    }

    return array('initialized' => true);
}

function realBackendPublish($database, array $config, $wireBody)
{
    $body = json_decode($wireBody, true);
    if (!is_array($body) || !isset($body['contribution'], $body['identity']['install_hash'])) {
        throw new RuntimeException('The release fixture requires a contribution wire body');
    }
    $now = time();
    $previous = App\Services\Benchmarks\Periods::ofTimestamp($now) - 1;
    $period = App\Services\Benchmarks\Periods::format($previous);
    $body['contribution']['period'] = $period;
    $registry = new App\Services\Benchmarks\DefinitionRegistry();
    $validator = new App\Services\Benchmarks\RequestValidator($registry);
    $at = App\Services\Benchmarks\Periods::start($previous) + 86400;
    $parsed = $validator->contribute($body, $at);
    if (!$parsed['ok']) {
        throw new RuntimeException('The release fixture was refused: ' . json_encode($parsed));
    }
    $keys = new App\Services\Benchmarks\BenchmarkKeys($config['key_secret']);
    $store = new App\Services\Benchmarks\BenchmarkStore($database);
    $stored = $store->contribute($parsed, $keys->install($body['identity']['install_hash']), $keys->owner(42), $at);
    if (!$stored['ok']) {
        throw new RuntimeException('The release fixture could not be stored: ' . json_encode($stored));
    }
    if (!class_exists(__NAMESPACE__ . '\\RealBackendZeroNoiseSource', false)) {
        class RealBackendZeroNoiseSource extends App\Services\Benchmarks\RandomSource
        {
            public function uniform()
            {
                return 0.5;
            }
        }
    }
    $config['thresholds'] = array($parsed['tool'] => 1);
    $builder = new App\Services\Benchmarks\BenchmarkBuilder(
        $database,
        $registry,
        $keys,
        $config,
        new RealBackendZeroNoiseSource()
    );
    $result = $builder->build($parsed['tool'], $previous, $now);
    if (!$result['built']) {
        throw new RuntimeException('The release fixture was not built: ' . json_encode($result));
    }

    return array('built' => true, 'period' => $period);
}

function realBackendFixtureCommand(array $arguments)
{
    if (\PHP_SAPI !== 'cli') {
        \http_response_code(404);
        exit;
    }
    try {
        $command = isset($arguments[1]) ? $arguments[1] : '';
        if ($command === 'init') {
            $path = realBackendFixtureDirectory() . '/backend.sqlite';
            if (file_exists($path) || !touch($path)) {
                throw new RuntimeException('The fixture requires a new temporary SQLite file');
            }
        }
        list($app, $database, $config, $root) = realBackendContext();
        if ($command === 'init') {
            $result = realBackendInitialize($database, $root);
        } elseif ($command === 'publish' && isset($arguments[2])) {
            $result = realBackendPublish($database, $config, $arguments[2]);
        } else {
            throw new RuntimeException('Unknown backend fixture command');
        }
        $json = json_encode($result);
        if (!is_string($json)) {
            throw new RuntimeException('The fixture command did not encode');
        }
        fwrite(\STDOUT, $json);
    } catch (Exception $error) {
        fwrite(\STDERR, $error->getMessage() . "\n");
        exit(1);
    }
}
