<?php

namespace Prosper202\Whmcs;

/**
 * An add-on's Prosper202, from the order to its end.
 *
 * WHMCS makes the cPanel account. This asks for the install once that account is there, and never before: the server's
 * agent makes an account that it does not find, and would delete the one it made, with everything in it, when the
 * add-on ends.
 */
final class Lifecycle
{
    /** How long a change is watched: the API takes it before the server has done it. */
    private const WATCHED = 3 * 86400;
    private const RUNS = ['active', 'grace'];
    private const COMING = [
        'requested' => 'the server has been asked to install Prosper202',
        'provisioning' => 'the server is installing Prosper202',
        'verifying' => 'Prosper202 is installed and is being tested',
        'transferring' => 'Prosper202 is moving to another server',
    ];

    private $api;

    public function __construct(Client $api)
    {
        $this->api = $api;
    }

    /**
     * What WHMCS runs on payment, on a click of Create, and again from the cron job when the install runs.
     *
     * @return array The row; its state is active when it is done
     */
    public function create(array $row): array
    {
        if ($row['deployment_id'] !== null) {
            $row = $this->read($row);
            if ($row['state'] === 'suspended') {
                throw new Refused('This Prosper202 is installed and suspended. Use Unsuspend.');
            }
            if ($row['state'] !== 'terminated') {
                return $row;
            }
            // Ordered again after its end: a new install, under a reference that was not used.
            $row = Installs::save(
                $row,
                [
                    'deployment_id' => null,
                    'request' => null,
                    'state' => 'waiting',
                    'round' => (int) $row['round'] + 1,
                    'url' => null,
                    'last_error' => null,
                    'stopped_here' => 0,
                ]
            );
        }

        return $this->request($row);
    }

    /** What the row lacks before the install can be asked for, or null. */
    public static function missing(array $row): ?string
    {
        if ($row['service_status'] === null) {
            return 'the service this add-on belongs to is not in WHMCS any more';
        }
        if (!in_array($row['service_status'], ['Active', 'Completed'], true)) {
            return 'the cPanel account is not there yet (its service is ' . $row['service_status'] . ')';
        }
        if ((string) $row['username'] === '' || (string) $row['domain'] === '') {
            return 'the cPanel service has no user name or domain in WHMCS';
        }

        return null;
    }

    private function request(array $row): array
    {
        if (self::missing($row) !== null) {
            return Installs::save($row, ['checked_at' => time(), 'state' => 'waiting', 'last_error' => null]);
        }
        $round = (int) $row['round'];
        // Kept before it is sent: if the answer is lost, the same request is sent again, whatever changed
        // in WHMCS since.
        if ($row['request'] === null) {
            $settings = json_decode($row['settings'], true, 4, JSON_THROW_ON_ERROR);
            $row = Installs::save($row, ['checked_at' => time(), 'request' => json_encode([
                'external_ref' => $row['reference'] . ($round === 1 ? '' : ':' . $round),
                'customer_ref' => $row['reference'],
                'host_id' => $this->hostOf($row, $settings['host']),
                'tracking_domain' => strtolower((string) $row['domain']),
                'plan_code' => $settings['plan'],
                'cpanel_username' => (string) $row['username'],
                'folder' => $settings['folder'],
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        }

        return $this->send($row);
    }

    /** Sends the request that was kept, for the first time or again. */
    private function send(array $row): array
    {
        try {
            $made = $this->api->post(
                '/v1/deployments',
                json_decode($row['request'], true, 8, JSON_THROW_ON_ERROR),
                $row['reference'] . ':install:' . $row['round']
            );
        } catch (Refused $e) {
            // Nothing was made, so the next one is written from what WHMCS then says.
            Installs::save($row, ['request' => null, 'last_error' => $e->getMessage(), 'checked_at' => time()]);
            throw $e;
        }
        if (!is_string($made['deployment_id'] ?? null) || !is_string($made['state'] ?? null)) {
            throw new Unanswered('Prosper202 answered in a form this module does not know.');
        }

        return Installs::save(
            $row,
            [
                'deployment_id' => $made['deployment_id'],
                'state' => $made['state'],
                'last_error' => null,
                'checked_at' => time(),
            ]
        );
    }

    /** The Prosper202 host that is the service's cPanel server: the one set on the add-on, or the one of its name. */
    private function hostOf(array $row, string $set): string
    {
        if ($set !== '') {
            return $set;
        }
        $server = Whmcs::row('SELECT name, hostname FROM tblservers WHERE id = ?', [(int) $row['cpanel_server_id']]);
        $names = $server === null ? [] : [trim((string) $server['hostname']), trim((string) $server['name'])];
        $names = array_filter(array_map('strtolower', $names), 'strlen');
        if (!$names) {
            throw new Refused(
                'The cPanel service has no server in WHMCS, so it is not known where to install. '
                    . 'Set the host on the add-on.'
            );
        }
        $found = array_filter($this->hosts(), static function (array $host) use ($names) {
            $its = [strtolower((string) $host['label']), strtolower((string) $host['address'])];

            return $host['status'] === 'active' && array_intersect($names, $its);
        });
        if (count($found) !== 1) {
            throw new Refused(sprintf(
                '%s of your Prosper202 hosts %s called %s. '
                    . 'Pair the server under that label, or set the host on the add-on.',
                count($found) ?: 'None',
                count($found) > 1 ? 'are' : 'is',
                reset($names)
            ));
        }

        return reset($found)['host_id'];
    }

    /** @return list<array<string, mixed>> Every host of the partner */
    public function hosts(): array
    {
        $all = [];
        $after = '';
        do {
            $page = $this->api->get('/v1/hosts?limit=200' . ($after === '' ? '' : '&after=' . rawurlencode($after)));
            if (!isset($page['hosts']) || !is_array($page['hosts']) || !array_key_exists('next', $page)) {
                throw new Unanswered('Prosper202 answered in a form this module does not know.');
            }
            $all = array_merge($all, $page['hosts']);
            $after = $page['next'];
        } while (is_string($after) && $after !== '');

        return $all;
    }

    /** The row with its deployment as it is now. */
    public function read(array $row): array
    {
        $is = $this->api->get('/v1/deployments/' . rawurlencode($row['deployment_id']));
        if (!isset($is['state']) || !is_string($is['state']) || !array_key_exists('last_error', $is)) {
            throw new Unanswered('Prosper202 answered in a form this module does not know.');
        }

        return Installs::save(
            $row,
            [
                'state' => $is['state'],
                'url' => $is['url'] ?? null,
                'last_error' => $is['last_error'],
                'checked_at' => time(),
            ]
        );
    }

    /**
     * Suspends, resumes or ends it. `$here`: because of what WHMCS says and not because WHMCS asked, so that it is
     * undone the same way.
     */
    public function change(array $row, string $action, bool $here = false): array
    {
        $to = ['suspend' => 'suspended', 'resume' => 'active', 'terminate' => 'terminated'][$action];
        if ($row['deployment_id'] === null) {
            // A request whose answer was lost may have been taken: the same one again says which deployment it was.
            if ($row['request'] === null || $action === 'resume') {
                return $action === 'terminate'
                    ? Installs::save($row, ['state' => 'terminated', 'checked_at' => time()])
                    : $row;
            }
            try {
                $row = $this->send($row);
            } catch (Refused $e) {
                return Installs::save(
                    $row,
                    [
                        'state' => $action === 'terminate' ? 'terminated' : 'waiting',
                        'request' => null,
                        'checked_at' => time(),
                    ]
                );
            }
        }
        $row = $this->read($row);
        if (
            $row['state'] === $to
            || ($to === 'active' && $row['state'] === 'grace')
            || $row['state'] === 'terminated'
        ) {
            return Installs::save($row, ['stopped_here' => $here && $to === 'suspended' ? 1 : 0]);
        }
        $this->api->post(
            '/v1/deployments/' . rawurlencode($row['deployment_id']) . '/' . $action,
            ['reason' => 'whmcs'],
            $row['reference'] . ':' . $action . ':' . bin2hex(random_bytes(8))
        );

        return Installs::save(
            $row,
            [
                'state' => $to,
                'stopped_here' => $here && $to === 'suspended' ? 1 : 0,
                'last_error' => null,
                'checked_at' => time(),
                'watch_until' => time() + self::WATCHED,
            ]
        );
    }

    /** Has the server do again what failed for good. */
    public function retry(array $row): array
    {
        if ($row['deployment_id'] === null) {
            return $row;
        }
        try {
            $this->api->post(
                '/v1/deployments/' . rawurlencode($row['deployment_id']) . '/retry',
                [],
                $row['reference'] . ':retry:' . bin2hex(random_bytes(8))
            );
        } catch (Refused $e) {
            if ($e->reason !== 'nothing_to_retry') {
                throw $e;
            }
        }

        return $this->read($row);
    }

    /** @return array{state: string, url: ?string} The link that makes the first account. Never kept or logged here */
    public function ownerLink(array $row): array
    {
        $link = $this->api->get('/v1/deployments/' . rawurlencode($row['deployment_id']) . '/owner-link');

        return ['state' => (string) ($link['state'] ?? ''), 'url' => $link['url'] ?? null];
    }

    public function newOwnerLink(array $row): void
    {
        $this->api->post(
            '/v1/deployments/' . rawurlencode($row['deployment_id']) . '/owner-link',
            [],
            $row['reference'] . ':link:' . bin2hex(random_bytes(8))
        );
    }

    /** Brings one row to what WHMCS says about its add-on and service. For the cron job. */
    public function follow(array $row): array
    {
        $ended = $row['addon_status'] === 'Terminated' || $row['service_status'] === 'Terminated';
        $off = $row['addon_status'] === null || $row['service_status'] === null
            || !in_array($row['addon_status'], ['Active', 'Completed', 'Pending', 'Suspended'], true)
            || !in_array($row['service_status'], ['Active', 'Completed', 'Pending', 'Suspended'], true);
        $ran = in_array($row['state'], ['active', 'grace', 'suspended'], true);
        // Whoever cancels an order that never ran wants no install. One that ran has a customer's data: it is only
        // suspended.
        if ($ended || ($off && !$ran)) {
            return $row['state'] === 'terminated' ? $this->watch($row) : $this->change($row, 'terminate');
        }
        if ($ran && ($off || $row['addon_status'] === 'Suspended' || $row['service_status'] === 'Suspended')) {
            return $row['state'] === 'suspended' ? $this->watch($row) : $this->change($row, 'suspend', true);
        }
        if ($row['state'] === 'suspended') {
            return (int) $row['stopped_here'] === 1 ? $this->change($row, 'resume') : $this->watch($row);
        }
        if ($row['state'] === 'terminated') {
            return $this->watch($row);
        }
        if ($row['service_status'] === 'Suspended' || $row['addon_status'] === 'Suspended') {
            return $row['deployment_id'] === null ? Installs::save($row, ['checked_at' => time()]) : $this->read($row);
        }

        return $row['deployment_id'] === null ? $this->request($row) : $this->read($row);
    }

    /** Whether the server has done what was asked. A failure is said once. */
    private function watch(array $row): array
    {
        if ($row['deployment_id'] === null) {
            return Installs::save($row, ['watch_until' => 0]);
        }
        $row = $this->read($row);

        return $row['last_error'] === null ? $row : Installs::save($row, ['watch_until' => 0]);
    }

    public static function runs(array $row): bool
    {
        return in_array($row['state'], self::RUNS, true);
    }

    /** Where it stands, for staff. */
    public static function words(array $row): string
    {
        if (
            $row['last_error'] !== null
            && ($row['state'] === 'suspended' || $row['state'] === 'terminated' || self::runs($row))
        ) {
            return "Prosper202 is {$row['state']}, but its server could not do the last thing it was asked: "
                . $row['last_error'];
        }
        if (self::runs($row)) {
            return $row['state'] === 'grace'
                ? 'Prosper202 runs, and Prosper202 has put a hold on it that ends in a suspension'
                : 'Prosper202 runs';
        }
        if ($row['state'] === 'waiting') {
            return $row['last_error']
                ?? 'waiting: ' . (self::missing($row) ?? 'the install will be asked for by the next cron run');
        }
        if ($row['last_error'] !== null) {
            return (self::COMING[$row['state']] ?? $row['state']) . ', and it stopped: ' . $row['last_error'];
        }

        return self::COMING[$row['state']] ?? $row['state'];
    }
}
