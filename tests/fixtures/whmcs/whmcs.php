<?php

/**
 * What the module uses of WHMCS, from its published references (developers.whmcs.com, classdocs.whmcs.com): the tables,
 * two classes, and the helper functions. Tests\Install\WhmcsModuleTest sets the statics.
 */

namespace {
    if (\PHP_SAPI !== 'cli') {
        \http_response_code(404);
        exit;
    }
}

namespace WHMCS\Database {
    final class Capsule
    {
        public static ?\PDO $pdo = null;

        public static function connection(): object
        {
            return new class () {
                public function getPdo(): \PDO
                {
                    return Capsule::$pdo ?? throw new \LogicException('no database');
                }
            };
        }
    }
}

namespace WHMCS\Service {
    use WHMCS\Database\Capsule;

    final class Addon
    {
        /** @var list<int> The add-ons WHMCS wrote a welcome e-mail about */
        public static array $welcomed = [];

        public function __construct(public int $id, private bool $addon = true)
        {
        }

        public static function find(int $id): ?self
        {
            return Capsule::$pdo?->query("SELECT 1 FROM tblhostingaddons WHERE id = $id")->fetch()
                ? new self($id)
                : null;
        }

        public function isAddon(): bool
        {
            return $this->addon;
        }

        /** "Run provision action in legacy mode. Returns 'success' on success and an error message string on failure." */
        public function legacyProvision(): string
        {
            return self::run($this->id, 'CreateAccount', 'Active');
        }

        /** Runs a module action as WHMCS does: the status changes on the word "success" and on nothing else. */
        public static function run(int $id, string $action, ?string $status = null, array $change = []): mixed
        {
            $answer = ('prosper202_' . $action)($change + self::params($id));
            if ($answer === 'success' && $status !== null) {
                Capsule::$pdo?->exec("UPDATE tblhostingaddons SET status = '$status' WHERE id = $id");
                if ($action === 'CreateAccount') {
                    self::$welcomed[] = $id;
                }
            }

            return $answer;
        }

        public static function params(int $id): array
        {
            $row = Capsule::$pdo?->query("SELECT a.id, a.hostingid, a.server, s.hostname, s.port, s.password
                FROM tblhostingaddons a JOIN tblservers s ON s.id = a.server WHERE a.id = $id")
                ->fetch(\PDO::FETCH_ASSOC);

            return [
                'serviceid' => $row['hostingid'], 'serverid' => $row['server'], 'model' => new self($id),
                'serverhostname' => $row['hostname'], 'serverport' => $row['port'], 'serversecure' => false,
                'serverpassword' => strrev($row['password']),
                'configoption1' => '', 'configoption2' => 'partner-standard', 'configoption3' => 'p202',
            ];
        }
    }
}

namespace {
    define('WHMCS', true);

    final class WhmcsStandIn
    {
        /** @var list<string> */
        public static array $activity = [];
        /** @var list<string> What is kept of each call, with its secrets taken out */
        public static array $calls = [];
        /** @var array<string, callable> */
        public static array $hooks = [];
    }

    function add_hook(string $point, int $priority, callable $function): void
    {
        WhmcsStandIn::$hooks[$point] = $function;
    }

    function logActivity(string $message): void
    {
        WhmcsStandIn::$activity[] = $message;
    }

    function logModuleCall(
        string $module,
        string $action,
        string $sent,
        string $answered,
        string $processed,
        array $replace
    ): void {
        WhmcsStandIn::$calls[] = str_replace($replace, '***', "$action $sent $answered");
    }

    function localAPI(string $command, array $values): array
    {
        return in_array($command, ['DecryptPassword', 'EncryptPassword'], true) ? [
            'result' => 'success',
            'password' => strrev($values['password2']),
        ] : ['result' => 'error', 'message' => 'not in the stand-in'];
    }
}
