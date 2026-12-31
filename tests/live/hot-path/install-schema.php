<?php

declare(strict_types=1);

/**
 * Installs a tree with the tree's own code, in a process of its own: what
 * INSTALL::install_databases() does, minus the first user, whom the seed makes.
 *
 *   php install-schema.php DIR
 */

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require $argv[1] . '/202-config/mysql-error-args.php';
require $argv[1] . '/202-config/functions-shared.php';
require $argv[1] . '/vendor/autoload.php';
require $argv[1] . '/202-config.php';

$db = DB::getInstance()->getConnection();
$installed = (new \Prosper202\Database\SchemaInstaller($db))->install();
if (!$installed->success) {
    fwrite(STDERR, implode("\n", $installed->errors) . "\n");
    exit(1);
}
(new \Prosper202\Database\DataSeeder($db))->seed();
\Api\V3\Apps\Android\InstallTokenKey::ensure($db);
\Prosper202\Database\InstallId::ensure($db);
