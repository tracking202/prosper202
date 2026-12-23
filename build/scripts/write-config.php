<?php
declare(strict_types=1);
// Wherever a checkout is the web root (the dev compose stack), this file is
// served: a request would write 202-config.php before the setup wizard does.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
/**
 * The container's own configuration, on every start (the Docker entrypoint
 * runs this): Prosper202\Install\ContainerInstall, the engine the terminal
 * and the wizard use. An existing 202-config.php is never changed.
 */

// The app directory: the argument the Docker entrypoint passes (the image
// keeps this script outside the docroot), else the checkout this file is in.
$root = isset($argv[1]) ? rtrim($argv[1], '/') : dirname(__DIR__, 2);
if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Error: {$root} is not Prosper202 with its vendor/ directory\n");
    exit(1);
}
require_once $root . '/vendor/autoload.php';

try {
    // Apache runs as www-data and this as root: a file root kept would answer every page with a 500.
    $named = getenv('APACHE_RUN_USER');
    (new Prosper202\Install\ContainerInstall(
        $root,
        getenv(),
        static function (string $line): void {
            fwrite(STDERR, "prosper202: {$line}\n");
        }
    ))->run(Prosper202\Install\WebUser::resolve(is_string($named) && $named !== '' ? $named : null));
} catch (Prosper202\Install\InstallProblem $e) {
    fwrite(STDERR, "Error [{$e->step}]: {$e->getMessage()}\n" . ($e->hint === '' ? '' : "Hint: {$e->hint}\n"));
    exit(1);
}
