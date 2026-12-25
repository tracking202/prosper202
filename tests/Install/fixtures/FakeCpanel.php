<?php

declare(strict_types=1);

namespace Tests\Install\fixtures;

/**
 * Stands in for cPanel's CPANEL class: the answers its API reference
 * documents, with the databases and users made on a real server. It is not
 * cPanel, and shows nothing about how one is set up.
 */
final class FakeCpanel
{
    public const PREFIX = 'p202cp_';

    /** @var list<array{string, array<string, string>}> */
    public array $calls = [];
    /** @var array<string, string> function => the error it answers */
    public array $refuse = [];
    public string $version = 'ea-php83';

    public function __construct(
        private readonly string $documentRoot,
        private readonly ?\mysqli $server = null,
        private readonly string $serverHost = '',
        private readonly string $prefix = self::PREFIX
    ) {
    }

    /**
     * @param array<string, string> $arguments
     * @return array<string, mixed>
     */
    public function uapi(string $module, string $function, array $arguments = []): array
    {
        $this->calls[] = ["{$module}::{$function}", $arguments];
        if (isset($this->refuse[$function])) {
            return $this->answer(0, null, [$this->refuse[$function]]);
        }
        $name = $arguments['name'] ?? $arguments['database'] ?? $this->prefix;
        if ($module === 'Mysql' && preg_match('/\A' . $this->prefix . '[a-z0-9]*\z/', $name) !== 1) {
            return $this->answer(0, null, ['The name must begin with ' . $this->prefix]);
        }
        switch ($function) {
            case 'domains_data':
                return $this->answer(1, [
                    ['domain' => 'example.com', 'documentroot' => $this->documentRoot, 'type' => 'main_domain'],
                    ['domain' => 'no-root.example.com', 'type' => 'sub_domain'],
                    ['domain' => '*.example.com', 'documentroot' => $this->documentRoot . '/any', 'type' => 'sub_domain'],
                    // Served by the virtual host shop.example.com.
                    ['domain' => 'shop.net', 'documentroot' => $this->documentRoot . '/shop', 'type' => 'addon_domain'],
                ]);
            case 'single_domain_data':
                return $this->answer(1, ['domain' => $arguments['domain'], 'documentroot' => $this->documentRoot]);
            case 'list_domains':
                return $this->answer(1, [
                    'main_domain' => 'example.com', 'addon_domains' => [], 'parked_domains' => [], 'sub_domains' => [],
                ]);
            case 'php_get_vhost_versions':
                if (isset($arguments['vhost'])) {
                    return $this->answer(1, [['vhost' => $arguments['vhost'], 'documentroot' => $this->documentRoot, 'version' => $this->version]]);
                }

                return $this->answer(1, [
                    ['vhost' => 'shop.example.com', 'documentroot' => $this->documentRoot . '/shop', 'version' => $this->version],
                    ['vhost' => 'example.com', 'documentroot' => $this->documentRoot, 'version' => $this->version],
                ]);
            case 'get_restrictions':
                return $this->answer(1, ['prefix' => $this->prefix, 'max_database_name_length' => 64]);
            case 'locate_server':
                return $this->answer(1, ['is_remote' => 1, 'remote_host' => $this->serverHost]);
            case 'list_databases':
                return $this->names('database', 'SHOW DATABASES');
            case 'list_users':
                return $this->names('user', 'SELECT DISTINCT user FROM mysql.user');
            case 'create_database':
                return $this->sql("CREATE DATABASE `{$name}`");
            case 'create_user':
                $password = $this->server?->real_escape_string($arguments['password']) ?? '';

                return $this->sql("CREATE USER '{$name}'@'%' IDENTIFIED BY '{$password}'");
            case 'set_privileges_on_database':
                return $this->sql("GRANT {$arguments['privileges']} ON `" . addcslashes($name, '_%')
                    . "`.* TO '{$arguments['user']}'@'%'");
            case 'delete_database':
                return $this->sql("DROP DATABASE `{$name}`");
            case 'delete_user':
                return $this->sql("DROP USER '{$name}'@'%'");
        }

        return $this->answer(0, null, ["No function {$module}::{$function}"]);
    }

    public function cpanelfeature(string $name): int
    {
        return isset($this->refuse[$name]) ? 0 : 1;
    }

    public function header(string $title = '', string $key = ''): string
    {
        return "<!doctype html><title>{$title}</title>";
    }

    public function footer(): string
    {
        return '';
    }

    public function end(): void
    {
    }

    /** @return array<string, mixed> */
    private function names(string $key, string $query): array
    {
        $rows = $this->server?->query($query);
        $names = $rows instanceof \mysqli_result ? array_column($rows->fetch_all(), 0) : [];
        $own = array_filter($names, fn (string $name): bool => str_starts_with($name, $this->prefix));

        return $this->answer(1, array_map(static fn (string $name): array => [$key => $name], array_values($own)));
    }

    /** @return array<string, mixed> */
    private function sql(string $statement): array
    {
        try {
            $done = $this->server === null || $this->server->query($statement) !== false;
        } catch (\mysqli_sql_exception) {
            $done = false;
        }

        return $done ? $this->answer(1, null) : $this->answer(0, null, [(string) $this->server?->error]);
    }

    /**
     * @param array<mixed>|null $data
     * @param list<string>|null $errors
     * @return array<string, mixed>
     */
    private function answer(int $status, ?array $data, ?array $errors = null): array
    {
        return ['cpanelresult' => ['result' => ['status' => $status, 'data' => $data, 'errors' => $errors]]];
    }
}
