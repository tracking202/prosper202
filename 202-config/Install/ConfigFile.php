<?php

declare(strict_types=1);

namespace Prosper202\Install;

use Prosper202\License\Entitlement\Identity;

/**
 * An install's 202-config.php. create() never replaces one: the file is put
 * in place with link(), which fails when the name is taken, so two installs
 * racing cannot overwrite each other.
 */
final readonly class ConfigFile
{
    /** The sample's line after its settings. */
    private const string SETTINGS_END = '/*---DONT EDIT ANYTHING BELOW THIS LINE!---*/';

    public string $path;
    private string $root;

    public function __construct(string $root)
    {
        require_once __DIR__ . '/../functions-setup-config.php';
        $this->root = rtrim($root, '/');
        $this->path = $this->root . '/202-config.php';
    }

    public function exists(): bool
    {
        // A broken link is there too: writing through it would land elsewhere.
        return file_exists($this->path) || is_link($this->path);
    }

    /** @throws InstallProblem when it cannot be read as the plain settings */
    public function read(): DatabaseTarget
    {
        $source = @file_get_contents($this->path);
        $target = is_string($source) ? DatabaseTarget::fromConfig(p202_setup_config_values($source)) : null;
        if ($target === null) {
            throw new InstallProblem(
                'config',
                "{$this->path} is there, but its database settings could not be read. It was left as it is.",
                'Check that this user may read it, or correct it against 202-config-sample.php.'
            );
        }

        return $target;
    }

    /** @return array{string, string}|null the tenant and the deployment create() wrote */
    public function tenant(): ?array
    {
        $source = @file_get_contents($this->path);
        if ($source === false) {
            throw new InstallProblem('config', "{$this->path} could not be read. It was left as it is.");
        }
        $found = [];
        foreach ([Identity::TENANT, Identity::DEPLOYMENT] as $name) {
            if (preg_match("/^define\\('{$name}', '([a-z]{3}_[0-9a-f]{32})'\\);$/m", $source, $m) !== 1) {
                return null;
            }
            $found[] = $m[1];
        }

        return $found;
    }

    /**
     * @param array{string, string}|null $tenant whose licences it takes (Identity)
     * @throws InstallProblem when a file is there already, or it could not be written
     */
    public function create(DatabaseTarget $target, WebUser $owner, ?array $tenant = null): void
    {
        $sample = @file($this->root . '/202-config-sample.php');
        if ($sample === false) {
            throw new InstallProblem('config', "202-config-sample.php could not be read in {$this->root}.");
        }
        $content = p202_setup_config_render($sample, $target->toConfig());
        // A sample with other placeholders would leave a setting unwritten.
        if (p202_setup_config_values($content) != $target->toConfig()) {
            throw new InstallProblem(
                'config',
                '202-config-sample.php does not hold every setting; nothing was written.'
            );
        }
        if ($tenant !== null) {
            $ids = "// Which tenant of a hosting company this is; its licence names both.\n"
                . sprintf("define('%s', '%s');\n", Identity::TENANT, $tenant[0])
                . sprintf("define('%s', '%s');\n\n", Identity::DEPLOYMENT, $tenant[1]);
            $content = str_replace(self::SETTINGS_END, $ids . self::SETTINGS_END, $content, $placed);
            if ($placed !== 1) {
                throw new InstallProblem(
                    'config',
                    '202-config-sample.php has no place for the tenant\'s ids; nothing was written.'
                );
            }
        }
        $temp = $this->root . '/.202-config.' . bin2hex(random_bytes(8)) . '.tmp.php';
        try {
            if (!p202_setup_config_replace($temp, $content)) {
                throw new InstallProblem(
                    'config',
                    "202-config.php could not be written in {$this->root}.",
                    'Check the directory permissions and the free disk space.'
                );
            }
            $owner->own($temp);
            if (!@link($temp, $this->path)) {
                throw new InstallProblem('config', $this->exists()
                    ? "{$this->path} appeared while this ran, and was left as it is."
                    : "202-config.php could not be put in place in {$this->root}.");
            }
        } finally {
            if (is_file($temp) && !@unlink($temp)) {
                error_log("Prosper202 install: remove {$temp}; it holds the database password");
            }
        }
    }
}
