<?php

declare(strict_types=1);

namespace Prosper202\Links;

use Prosper202\Alerts\AlertNotifier;
use Prosper202\Alerts\AlertRun;
use Prosper202\Alerts\AlertSettings;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Database\Connection;
use Prosper202\Notifications\SlackWebhook;

/**
 * The hourly check of the links each account sends visitors to
 * (WatchedLinks), for every account whose alerts are on and check links.
 *
 * A landing page is opened every hour. An offer's link is not: opening one
 * can count as a click with its network, so its host is only connected to,
 * and the link is opened once a day where the account asked for that. One
 * that failed, or went somewhere new, is opened again the next hour, since
 * one check is not a verdict (LinkState), and hourly while it is down.
 *
 * The link longest unchecked goes first, so a run whose time is up leaves
 * the next hour to start with the others. An address several links share is
 * asked once a run. In a run where no server anywhere answered, this server
 * is likelier to be offline than all of them down, so it takes twice as many
 * such checks to call a link down.
 */
final class LinkWatch
{
    public const RUN_SECONDS = 90;
    /** A link is due again after this: under an hour, so a run a little early does not skip one. */
    public const EVERY_SECONDS = 3000;
    public const OPEN_OFFER_SECONDS = 86400 - 600;
    /** Seconds before a failure another hour would only repeat is asked about again. */
    private const AGAIN_AFTER = 5;
    /** With this many hosts asked and none answering, the fault is likely this server's own network. */
    private const OFFLINE_HOSTS = 3;
    private const DOWN_AFTER_OFFLINE = 2 * LinkState::DOWN_AFTER;

    private readonly LinkWatchStore $store;
    private readonly RuleFailover $failover;
    /** @var callable(int): void */
    private $sleep;

    /** @param (callable(int): void)|null $sleep */
    public function __construct(
        private readonly Connection $conn,
        private readonly LinkProbe $probe = new LinkProbe(),
        ?callable $sleep = null
    ) {
        $this->store = new LinkWatchStore($conn);
        $this->failover = new RuleFailover($conn);
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * The cron job's run on the install's connection, and the alerts of the
     * accounts it found something for: the line to print, null when there is
     * nothing to say.
     *
     * @param array<string, mixed> $server normally $_SERVER, for the links in a message
     */
    public static function hourly(\mysqli $db, array $server, string $installRoot): ?string
    {
        $conn = new Connection($db);
        if (!(new LinkWatchStore($conn))->isThere()) {
            return null;
        }
        $report = (new self($conn))->run(time(), time() + self::RUN_SECONDS);
        if ($report['tell'] !== []) {
            $notifier = new AlertNotifier(
                $conn,
                new SlackWebhook(),
                null,
                AlertNotifier::settingsUrl($conn, $server, $installRoot)
            );
            (new AlertRun($conn, $notifier, AlertRun::linkDetectors()))->run(time(), time() + 30, $report['tell']);
        }
        if ($report['offline']) {
            return 'none of the ' . $report['checked'] . ' links checked answered: this server may be offline';
        }

        return $report['down'] + $report['changed'] + $report['off'] + $report['on'] === 0 ? null
            : $report['checked'] . ' checked, ' . $report['down'] . ' newly down, ' . $report['changed'] . ' changed'
                . ($report['off'] > 0 ? ', ' . $report['off'] . ' redirector rule(s) switched off' : '')
                . ($report['on'] > 0 ? ', ' . $report['on'] . ' switched back on' : '');
    }

    /**
     * @return array{checked: int, down: int, changed: int, off: int, on: int, offline: bool, tell: list<int>}
     */
    public function run(int $now, int $deadline): array
    {
        $report = [
            'checked' => 0,
            'down' => 0,
            'changed' => 0,
            'off' => 0,
            'on' => 0,
            'offline' => false,
            'tell' => [],
        ];
        /** @var array<int, WatchedLinks> $watched */
        $watched = [];
        $due = [];
        $unreadable = [];
        $accounts = (new MysqlAlertStore($this->conn))->enabledAccounts($unreadable);
        $accounts = array_filter($accounts, static fn (AlertSettings $s): bool => $s->checkLinks);
        foreach ($accounts as $userId => $settings) {
            try {
                $watched[$userId] = WatchedLinks::read($this->conn, $userId, $now);
                $this->store->keepOnly($userId, $watched[$userId]->links);
                array_push($due, ...$this->due($userId, $watched[$userId], $settings, $now));
            } catch (\Throwable $e) {
                unset($watched[$userId]);
                error_log(
                    'Link checks: account '
                    . $userId
                    . '\'s links could not be read: '
                    . get_class($e)
                    . ': '
                    . $e->getMessage()
                );
            }
        }
        usort($due, static fn (array $a, array $b): int => $a['state']->checkedAt <=> $b['state']->checkedAt);

        [$answers, $report['offline']] = $this->ask($due, $deadline);
        foreach ($answers as $i => [$answer, $checks]) {
            ['user' => $userId, 'link' => $link, 'state' => $before, 'open' => $open] = $due[$i];
            $after = $before->after(
                $answer,
                $open,
                $now,
                $checks,
                $report['offline'] ? self::DOWN_AFTER_OFFLINE : LinkState::DOWN_AFTER
            );
            try {
                $this->store->save($userId, $link, $after);
            } catch (\Throwable $e) {
                error_log(
                    'Link checks: account '
                    . $userId
                    . '\'s '
                    . $link->key()
                    . ' could not be recorded: '
                    . $e->getMessage()
                );
                continue;
            }
            $report['checked']++;
            $down = $after->status === LinkState::DOWN && $before->status !== LinkState::DOWN;
            $changed = $after->changedAt !== $before->changedAt;
            $report['down'] += $down ? 1 : 0;
            $report['changed'] += $changed ? 1 : 0;
            if ($down || $changed) {
                $report['tell'][$userId] = $userId;
            }
        }
        $report['tell'] = array_values($report['tell']);
        [$report['off'], $report['on']] = $this->failOver($accounts, $watched, array_keys($unreadable), $now);

        return $report;
    }

    /**
     * @return list<array{user: int, link: WatchedLink, state: LinkState, open: bool}>
     */
    private function due(int $userId, WatchedLinks $watched, AlertSettings $settings, int $now): array
    {
        $rows = $this->store->rows($userId);
        $due = [];
        foreach ($watched->links as $key => $link) {
            $state = $rows[$key]['state'] ?? null;
            // A link whose address was changed starts over.
            if ($state === null || $state->url !== $link->url) {
                $state = new LinkState($link->url);
            }
            if ($state->checkedAt > $now - self::EVERY_SECONDS) {
                continue;
            }
            $open = $link->kind === WatchedLink::LANDING_PAGE || ($settings->openOfferLinks
                && (
                    $state->failures > 0
                    || $state->newRoute !== null
                    || $state->openedAt <= $now - self::OPEN_OFFER_SECONDS
                ));
            $due[] = ['user' => $userId, 'link' => $link, 'state' => $state, 'open' => $open];
        }

        return $due;
    }

    /**
     * Each due link's answer and how many checks it stands for, by its place
     * in $due; and whether this server seems to be offline.
     *
     * @param list<array{user: int, link: WatchedLink, state: LinkState, open: bool}> $due
     * @return array{array<int, array{LinkAnswer, int}>, bool}
     */
    private function ask(array $due, int $deadline): array
    {
        /** @var array<string, array{LinkAnswer, int}> $asked */
        $asked = [];
        $askedAt = [];
        /** @var array<string, bool> $undecided what a second look decides: one known to be down is not opened twice an hour */
        $undecided = [];
        $of = [];
        $hosts = [];
        $reached = false;
        foreach ($due as $i => ['link' => $link, 'state' => $state, 'open' => $open]) {
            $down = $state->status === LinkState::DOWN;
            $of[$i] = $open ? 'open ' . $link->url : 'connect ' . LinkProbe::originOf(trim($link->url));
            if (isset($asked[$of[$i]])) {
                $undecided[$of[$i]] = $undecided[$of[$i]] || !$down;
                continue;
            }
            if (time() >= $deadline) {
                unset($of[$i]);
                continue;
            }
            $answer = $open ? $this->probe->open($link->url) : $this->probe->connect($link->url);
            $asked[$of[$i]] = [$answer, 1];
            $undecided[$of[$i]] = !$down;
            $askedAt[$of[$i]] = time();
            $reached = $reached || $answer->reached;
            if ($answer->status === LinkAnswer::DOWN) {
                $hosts[LinkProbe::hostOf($link->url)] = true;
            }
        }
        foreach ($asked as $what => [$answer, $checks]) {
            if ($answer->status !== LinkAnswer::DOWN || !$answer->certain || !$undecided[$what]) {
                continue;
            }
            $wait = $askedAt[$what] + self::AGAIN_AFTER - time();
            if (time() + max(0, $wait) >= $deadline) {
                break;
            }
            if ($wait > 0) {
                ($this->sleep)($wait);
            }
            [$how, $url] = explode(' ', $what, 2);
            $again = $how === 'open' ? $this->probe->open($url) : $this->probe->connect($url);
            $asked[$what] = [$again, $again->status === LinkAnswer::DOWN && $again->certain ? 2 : 1];
        }

        return [
            array_map(static fn (string $what): array => $asked[$what], $of),
            !$reached && count($hosts) >= self::OFFLINE_HOSTS,
        ];
    }

    /**
     * @param array<int, AlertSettings> $accounts
     * @param array<int, WatchedLinks> $watched
     * @param list<int> $unreadable accounts whose settings could not be read, which are left as they are
     * @return array{int, int} rules switched off, and back on
     */
    private function failOver(array $accounts, array $watched, array $unreadable, int $now): array
    {
        $asked = array_keys(array_filter($accounts, static fn (AlertSettings $s): bool => $s->switchOffDeadRules));
        [$off, $on] = [0, $this->failover->restoreOthers([...$asked, ...$unreadable])];
        foreach ($asked as $userId) {
            if (!isset($watched[$userId])) {
                continue;
            }
            try {
                $statuses = [];
                foreach ($this->store->rows($userId) as $key => $row) {
                    if ($row['state']->url === ($watched[$userId]->links[$key]->url ?? null)) {
                        $statuses[$key] = $row['state']->status;
                    }
                }
                $done = $this->failover->apply($userId, $watched[$userId]->rules, $statuses, $now);
                $off += $done['off'];
                $on += $done['on'];
            } catch (\Throwable $e) {
                error_log(
                    'Link checks: account '
                    . $userId
                    . '\'s redirector rules could not be switched: '
                    . get_class($e)
                    . ': '
                    . $e->getMessage()
                );
            }
        }

        return [$off, $on];
    }
}
