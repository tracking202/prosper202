<?php

/**
 * Stands in for cPanel's whmapi1 and uapi commands in tests/live/whm-provision.sh:
 * the answers its API reference documents, with real system users, databases
 * and crontabs. It is not cPanel, and shows nothing about how one is set up.
 *
 *   php fake-whm.php whmapi1|uapi <the command's own arguments>
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/FakeCpanel.php';

const STATE = '/var/cpanel/fake';

$arguments = array_slice($argv, 2);
$options = [];
while (str_starts_with($arguments[0] ?? '', '--')) {
    [$name, $value] = explode('=', substr((string) array_shift($arguments), 2), 2);
    $options[$name] = $value;
}
$settings = json_decode((string) file_get_contents(STATE . '/settings.json'), true, 8, JSON_THROW_ON_ERROR);
file_put_contents(STATE . '/calls', implode(' ', array_slice($argv, 1)) . "\n", FILE_APPEND);

$given = static function (array $list) use ($options): array {
    if (($options['input'] ?? '') === 'json') {
        return json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    }
    $given = [];
    foreach ($list as $argument) {
        [$name, $value] = explode('=', $argument, 2);
        $given[$name] = rawurldecode($value);
    }

    return $given;
};
$file = static fn (string $user): string => STATE . '/account-' . basename($user) . '.json';
$account = static fn (string $user): ?array => is_file($file($user))
    ? json_decode((string) file_get_contents($file($user)), true, 8, JSON_THROW_ON_ERROR) : null;
$run = static function (string ...$command): void {
    exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $said, $code);
    if ($code !== 0) {
        fwrite(STDERR, implode("\n", $said) . "\n");
        exit(1);
    }
};
// Each account's names begin with its own prefix, as on cPanel; short, for MySQL's 32 characters.
$prefix = static fn (string $user): string => $settings['prefix'] . substr(md5($user), 0, 3) . '_';
$server = new mysqli('127.0.0.1', $settings['db_user'], $settings['db_pass']);

if ($argv[1] === 'uapi') {
    [$module, $function] = array_splice($arguments, 0, 2);
    $user = $account($options['user']) ?? exit(1);
    $cpanel = new Tests\Install\fixtures\FakeCpanel(
        "/home/{$user['user']}/public_html",
        $server,
        '127.0.0.1',
        $prefix($user['user'])
    );
    $cpanel->version = $user['php'];
    if (str_starts_with($user['domain'], 'p202-refused-')) {
        $cpanel->refuse['set_privileges_on_database'] = 'refused by the pass';
    }
    $answer = $cpanel->uapi($module, $function, $given($arguments))['cpanelresult'];
    echo json_encode(['apiversion' => 3, 'module' => $module, 'func' => $function] + $answer, JSON_THROW_ON_ERROR);
    exit;
}

$function = (string) array_shift($arguments);
$given = $given($arguments);
$answer = static function (array $data, int $result = 1, string $reason = 'OK') use ($function): never {
    echo json_encode([
        'data' => $data,
        'metadata' => ['command' => $function, 'result' => $result, 'reason' => $reason, 'version' => 1],
    ], JSON_THROW_ON_ERROR);
    exit;
};
$accounts = array_map(
    static fn (string $path): array => json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR),
    glob(STATE . '/account-*.json') ?: []
);
$owners = array_column($accounts, 'user', 'domain');

switch ($function) {
    case 'listaccts':
        $found = $account($given['search']);
        $answer(['acct' => $found === null ? [] : [$found]]);
        // no break
    case 'getdomainowner':
        $answer(['user' => $owners[$given['domain']] ?? null]);
        // no break
    case 'createacct':
        $user = $given['username'];
        if (isset($owners[$given['domain']]) || $account($user) !== null || posix_getpwnam($user) !== false) {
            $answer([], 0, 'The username or the domain is taken.');
        }
        $run('useradd', '--create-home', '--user-group', '--shell', '/bin/bash', $user);
        $run('install', '-d', '-o', $user, '-g', $user, '-m', '0755', "/home/{$user}/public_html");
        $run('chmod', '0711', "/home/{$user}");
        file_put_contents($file($user), json_encode([
            'user' => $user, 'domain' => $given['domain'], 'email' => $given['contactemail'] ?? '', 'suspended' => 0,
            'unix_startdate' => time(), 'php' => $settings['php'],
        ], JSON_THROW_ON_ERROR));
        $answer(['ip' => '127.0.0.1']);
        // no break
    case 'removeacct':
        $user = $account($given['username'])['user'] ?? $answer([], 0, 'No such account.');
        $queries = ['DATABASE' => 'SHOW DATABASES', 'USER' => 'SELECT DISTINCT user FROM mysql.user'];
        foreach ($queries as $kind => $query) {
            foreach ($server->query($query)->fetch_all() as [$name]) {
                if (str_starts_with($name, $prefix($user))) {
                    $server->query("DROP {$kind} " . ($kind === 'USER' ? "'{$name}'@'%'" : "`{$name}`"));
                }
            }
        }
        $run('userdel', '--remove', $user);
        rename($file($user), STATE . '/removed.json');
        $answer([]);
        // no break
    case 'php_get_installed_versions':
        $answer(['versions' => ['ea-php74', 'ea-php83']]);
        // no break
    case 'php_set_vhost_versions':
        $changed = ['php' => $given['version']] + $account($owners[$given['vhost']]);
        file_put_contents($file($changed['user']), json_encode($changed, JSON_THROW_ON_ERROR));
        $answer(['vhosts' => [$given['vhost']]]);
}
$answer([], 0, "Unknown app (\"{$function}\") requested");
