<?php

declare(strict_types=1);

namespace Prosper202\Links;

use Prosper202\Click\PublicId;
use Prosper202\Database\Connection;

/**
 * The part of the link check only the install can do: a link that carries
 * `t202id` is held to the tracker it names in the account. A t202id that
 * names none of the account's trackers records nothing for it, a traffic
 * source variable missing from the link records nothing for that variable,
 * and a link to the redirect with no t202id is refused by it.
 *
 * It reads the account's own trackers, campaigns and traffic sources, and
 * stores nothing. Runs over TrackingLinkLint::checkAll()'s answer.
 */
final class TrackerLinkCheck
{
    private const REDIRECT_PATH = '/tracking202/redirect/';

    /** The redirect scripts that read a link's t202id; the others never look at it. */
    private const TRACKER_SCRIPTS = ['dl.php', 'pt.php', 'rtr.php'];

    /** @var array<int, ?array<string, mixed>> */
    private array $trackers = [];

    /** @var array<int, list<array{name: string, parameter: string, placeholder: string}>> */
    private array $variables = [];

    /**
     * @param string $trackingDomain the account's tracking domain as stored (user_tracking_domain), '' when unset
     */
    public function __construct(
        private readonly Connection $conn,
        private readonly int $userId,
        private readonly string $trackingDomain,
    ) {
    }

    /**
     * @param array{
     *     links: list<array<string, mixed>>, counts: array{break: int, warn: int, ok: int}, total: int
     * } $checked
     * @return array{links: list<array<string, mixed>>, counts: array{break: int, warn: int, ok: int}, total: int}
     */
    public function apply(array $checked): array
    {
        $trackerInputs = array_map(self::trackerInput(...), $checked['links']);
        $this->loadTrackers($trackerInputs);
        $counts = ['break' => 0, 'warn' => 0, 'ok' => 0];
        foreach ($checked['links'] as $i => $result) {
            $result = $this->checkOne($result, $trackerInputs[$i]);
            $checked['links'][$i] = $result;
            $counts[$result['status']]++;
        }
        $checked['counts'] = $counts;

        return $checked;
    }

    /**
     * @param array<string, mixed> $result one link's TrackingLinkLint::check() answer
     * @return array<string, mixed>
     */
    private function checkOne(array $result, mixed $t202id): array
    {
        // Every parameter name, when the lint cut `params`: what the link
        // lacks is read from it, never from the cut list.
        $allKeys = is_string($result['_keys'] ?? null) ? $result['_keys'] : null;
        unset($result['_keys']);
        $result['tracker'] = null;
        if ($result['kind'] === 'bad') {
            return $result;
        }
        /** @var list<array{severity: string, code: string, text: string, fix: ?string, count: int}> $issues */
        $issues = $result['issues'];
        /** @var list<array{key: string, value: string}> $params */
        $params = $result['params'];
        $present = [];
        $hasTrackerKey = false;
        $caseOnly = null;
        foreach ($params as $param) {
            $present[$param['key']] = $param['value'];
            $key = TrackingLinkLint::decode($param['key']);
            if ($key === 't202id') {
                $hasTrackerKey = true;
            } elseif (strtolower($key) === 't202id') {
                $caseOnly = $param['key'];
            }
        }
        // Defined after $present is filled: an arrow function captures it by value.
        $has = static fn (string $key): bool => array_key_exists($key, $present)
            || ($allKeys !== null && !str_contains($key, "\n") && str_contains($allKeys, "\n" . $key . "\n"));
        $path = '';
        if ($result['kind'] === 'url') {
            $parsed = parse_url((string) ($result['fixed'] ?? $result['link']));
            $path = is_array($parsed) ? (string) ($parsed['path'] ?? '') : '';
        }
        $at = strpos(strtolower($path), self::REDIRECT_PATH);
        $toRedirect = $at !== false;
        // The segment after the directory, as served: a path after the script
        // (rtr.php/x) still runs rtr.php, and RTR.PHP is no script on Linux.
        $script = $at !== false
            ? explode('/', substr($path, $at + strlen(self::REDIRECT_PATH)), 2)[0]
            : '';
        // The directory in another case is not served on Linux either.
        $dirServed = $at !== false && substr($path, $at, strlen(self::REDIRECT_PATH)) === self::REDIRECT_PATH;
        $readsTracker = $dirServed && in_array($script, self::TRACKER_SCRIPTS, true);

        if ($t202id === null) {
            if ($hasTrackerKey) {
                $issues[] = self::issue(
                    'break',
                    'trackerinput',
                    'PHP did not read t202id from this query. Check that it appears before the server’s input limit '
                    . 'and before any fragment. Copy a shorter link from Setup › Get Links.'
                );
            } elseif ($caseOnly !== null) {
                $issues[] = self::issue('break', 'trackercase', sprintf(
                    '“%s” isn’t read: Prosper202 reads t202id in lowercase, so this link names no tracker.',
                    $caseOnly
                ));
            } elseif ($readsTracker || ($toRedirect && $script === '')) {
                $issues[] = self::issue(
                    'break',
                    'notrackerid',
                    'Goes to Prosper202’s redirect with no t202id, so the redirect has no tracker to send the click to '
                    . 'and refuses it. Copy the link again from Setup › Get Links.'
                );
            }

            return self::withIssues($result, $issues);
        }

        $publicId = PublicId::parse($t202id);
        if ($publicId === null) {
            $issues[] = self::issue('break', 'trackerid', sprintf(
                'Its t202id, “%s”, isn’t a tracker id (a whole number), so Prosper202 refuses these clicks. Copy the '
                . 'link again from Setup › Get Links.',
                is_string($t202id) ? TrackingLinkLint::quote($t202id) : 'list of values'
            ));

            return self::withIssues($result, $issues);
        }

        $tracker = $this->tracker($publicId);
        if ($tracker === null) {
            $issues[] = self::issue('break', 'notracker', sprintf(
                't202id=%d is none of your trackers, so these clicks are not recorded in your account. It may be a '
                . 'deleted tracker or one from another install. Copy the link again from Setup › Get Links.',
                $publicId
            ));

            return self::withIssues($result, $issues);
        }

        $campaign = $tracker['aff_campaign_name'] !== null ? (string) $tracker['aff_campaign_name'] : null;
        $source = $tracker['ppc_network_name'] !== null ? (string) $tracker['ppc_network_name'] : null;
        $account = $tracker['ppc_account_name'] !== null ? (string) $tracker['ppc_account_name'] : null;
        $result['tracker'] = [
            'tracker_id' => (int) $tracker['tracker_id'],
            'tracker_id_public' => $publicId,
            'campaign' => $campaign,
            'traffic_source' => $source,
            'traffic_source_account' => $account,
        ];

        // Get Links stores campaign 0 for a redirector tracker and for an
        // advanced landing page's (TrackersController::requiredLinkMayBeNone):
        // the click goes to the redirector or the page, so that is what must
        // still be the account's. Each kind runs only through some scripts:
        // rtr.php answers 404 to a tracker with no redirector, dl.php sends
        // one with no campaign nowhere, and pt.php hands one with no landing
        // page to dl.php.
        $landingPageId = (int) $tracker['landing_page_id'];
        $isRedirector = (int) $tracker['rotator_id'] > 0;
        $isAdvanced = !$isRedirector && (int) $tracker['tracker_campaign_id'] === 0 && $landingPageId > 0;
        if ($toRedirect && !$readsTracker) {
            $issues[] = self::issue('break', 'trackerpath', sprintf(
                'Goes to %s, which never reads t202id (only dl.php, pt.php and rtr.php do, in lowercase), so these '
                . 'clicks are not recorded for the tracker. Copy the link again from Setup › Get Links.',
                TrackingLinkLint::quote($dirServed
                    ? ($script !== '' ? $script : self::REDIRECT_PATH)
                    : substr($path, (int) $at, strlen(self::REDIRECT_PATH)) . $script)
            ));
        } elseif ($isRedirector) {
            if ($toRedirect && $script !== 'rtr.php') {
                $issues[] = self::issue('break', 'trackerpath', sprintf(
                    'Its tracker is a redirector’s, which only rtr.php runs: through %s it has no campaign, so these '
                    . 'clicks go nowhere. Copy the link again from Setup › Get Links.',
                    TrackingLinkLint::quote($script)
                ));
            } elseif ($tracker['rotator_row'] === null) {
                $issues[] = self::issue(
                    'break',
                    'trackerredirector',
                    'Its tracker’s redirector is gone from your account, so these clicks have nowhere to go. Make a '
                    . 'new link in Setup › Get Links.'
                );
            }
        } elseif ($isAdvanced) {
            if ($toRedirect && $script !== 'pt.php') {
                $issues[] = self::issue('break', 'trackerpath', sprintf(
                    'Its tracker is an advanced landing page’s, whose link is the page’s own address: through %s it '
                    . 'has no campaign, so these clicks go nowhere. Copy the link again from Setup › Get Links.',
                    TrackingLinkLint::quote($script)
                ));
            } elseif ($tracker['landing_page_deleted'] === null) {
                $issues[] = self::issue(
                    'break',
                    'trackerlanding',
                    'Its tracker’s landing page is gone from your account, so these clicks have no page to go to. '
                    . 'Make a new link in Setup › Get Links.'
                );
            } elseif ((int) $tracker['landing_page_deleted'] === 1) {
                $issues[] = self::issue('break', 'trackerlanding', sprintf(
                    'Its tracker’s landing page, “%s”, is deleted, so these clicks have no live page to go to. Make a '
                    . 'new link in Setup › Get Links.',
                    (string) $tracker['landing_page_nickname']
                ));
            }
        } elseif ($toRedirect && $script === 'rtr.php') {
            $issues[] = self::issue(
                'break',
                'trackerpath',
                'Goes to rtr.php, which runs only a redirector’s tracker, and this one names no redirector, so these '
                . 'clicks are refused. Copy the link again from Setup › Get Links.'
            );
        } else {
            if ($campaign === null) {
                $issues[] = self::issue(
                    'break',
                    'trackercampaign',
                    'Its tracker’s campaign is gone from your account, so these clicks have no campaign to go to. '
                    . 'Make a new link in Setup › Get Links.'
                );
            } elseif ((int) $tracker['aff_campaign_deleted'] === 1) {
                $issues[] = self::issue('break', 'trackercampaign', sprintf(
                    'Its tracker’s campaign, “%s”, is deleted, so these clicks have no live campaign to go to. Make '
                    . 'a new link in Setup › Get Links.',
                    $campaign
                ));
            }
            // A simple landing page's tracker: pt.php refuses one whose page
            // is not the account's; elsewhere the click still reaches the
            // campaign, but not through the page it was made for.
            if ($landingPageId > 0) {
                if ($tracker['landing_page_deleted'] === null) {
                    $issues[] = self::issue(
                        $toRedirect && $script === 'pt.php' ? 'break' : 'warn',
                        'trackerlanding',
                        'Its tracker’s landing page is gone from your account. Make a new link in Setup › Get Links.'
                    );
                } elseif ((int) $tracker['landing_page_deleted'] === 1) {
                    $issues[] = self::issue('warn', 'trackerlanding', sprintf(
                        'Its tracker’s landing page, “%s”, is deleted. Make a new link in Setup › Get Links.',
                        (string) $tracker['landing_page_nickname']
                    ));
                }
            }
        }

        $networkId = $tracker['ppc_network_id'] !== null ? (int) $tracker['ppc_network_id'] : 0;
        if ($networkId > 0) {
            foreach ($this->variables($networkId) as $variable) {
                if ($has($variable['parameter'])) {
                    continue;
                }
                $issues[] = self::issue('warn', 'trackervar', sprintf(
                    'Your traffic source “%s” passes %s as %s=%s, but this link has no %s, so Prosper202 records '
                    . 'nothing for it. Add %s=%s.',
                    (string) $source,
                    $variable['name'] !== '' ? '“' . $variable['name'] . '”' : 'a variable',
                    $variable['parameter'],
                    $variable['placeholder'],
                    $variable['parameter'],
                    $variable['parameter'],
                    $variable['placeholder']
                ));
            }
        }

        if (!$has('t202kw')) {
            $issues[] = self::issue(
                'info',
                'nokeyword',
                'Has no t202kw, so Prosper202 records no keyword for these clicks. Links from Get Links carry it.'
            );
        }

        $domainHost = self::hostOf($this->trackingDomain);
        if ($toRedirect && $domainHost !== '' && $result['host'] !== '' && $result['host'] !== $domainHost) {
            $issues[] = self::issue('info', 'trackerdomain', sprintf(
                'Goes to %s, but your tracking domain is %s. Fine if both reach this install.',
                (string) $result['host'],
                $domainHost
            ));
        }

        return self::withIssues($result, $issues);
    }

    /** @param array<string, mixed> $result */
    private static function trackerInput(array $result): mixed
    {
        if ($result['kind'] === 'bad') {
            return null;
        }

        $link = trim((string) $result['link']);
        $query = $result['kind'] === 'params'
            ? explode('#', ltrim($link, '?'), 2)[0]
            : parse_url($link, PHP_URL_QUERY);
        // PHP still returns the accepted fields when max_input_vars is exceeded.
        @parse_str(is_string($query) ? $query : '', $accepted);

        return $accepted['t202id'] ?? null;
    }

    /**
     * Reads all named trackers in one query. The first row of a public ID
     * is its tracker, as tracker() reads it.
     *
     * @param list<mixed> $trackerInputs
     */
    private function loadTrackers(array $trackerInputs): void
    {
        $ids = [];
        foreach ($trackerInputs as $t202id) {
            $publicId = PublicId::parse($t202id);
            if ($publicId !== null && !array_key_exists($publicId, $this->trackers)) {
                $ids[$publicId] = $publicId;
            }
        }
        if ($ids === []) {
            return;
        }
        $ids = array_values($ids);
        $stmt = $this->conn->prepareRead(
            'SELECT tr.tracker_id_public, tr.tracker_id, ac.aff_campaign_name, ac.aff_campaign_deleted,
                    ppc.ppc_account_name, pn.ppc_network_id, pn.ppc_network_name,
                    tr.aff_campaign_id AS tracker_campaign_id, tr.rotator_id, rot.id AS rotator_row,
                    tr.landing_page_id, lp.landing_page_nickname, lp.landing_page_deleted
               FROM 202_trackers AS tr
               LEFT JOIN 202_aff_campaigns AS ac
                      ON ac.aff_campaign_id = tr.aff_campaign_id AND ac.user_id = tr.user_id
               LEFT JOIN 202_ppc_accounts AS ppc
                      ON ppc.ppc_account_id = tr.ppc_account_id AND ppc.user_id = tr.user_id
               LEFT JOIN 202_ppc_networks AS pn
                      ON pn.ppc_network_id = ppc.ppc_network_id AND pn.user_id = tr.user_id
               LEFT JOIN 202_rotators AS rot
                      ON rot.id = tr.rotator_id AND rot.user_id = tr.user_id
               LEFT JOIN 202_landing_pages AS lp
                      ON lp.landing_page_id = tr.landing_page_id AND lp.user_id = tr.user_id
              WHERE tr.user_id = ? AND tr.tracker_id_public IN ('
                . implode(', ', array_fill(0, count($ids), '?')) . ')
              ORDER BY tr.tracker_id'
        );
        $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$this->userId, ...$ids]);
        foreach ($ids as $publicId) {
            $this->trackers[$publicId] = null;
        }
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $publicId = (int) $row['tracker_id_public'];
            if (array_key_exists($publicId, $this->trackers) && $this->trackers[$publicId] === null) {
                unset($row['tracker_id_public']);
                $this->trackers[$publicId] = $row;
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function tracker(int $publicId): ?array
    {
        if (!array_key_exists($publicId, $this->trackers)) {
            $stmt = $this->conn->prepareRead(
                'SELECT tr.tracker_id, ac.aff_campaign_name, ac.aff_campaign_deleted,
                        ppc.ppc_account_name, pn.ppc_network_id, pn.ppc_network_name,
                        tr.aff_campaign_id AS tracker_campaign_id, tr.rotator_id, rot.id AS rotator_row,
                        tr.landing_page_id, lp.landing_page_nickname, lp.landing_page_deleted
                   FROM 202_trackers AS tr
                   LEFT JOIN 202_aff_campaigns AS ac
                          ON ac.aff_campaign_id = tr.aff_campaign_id AND ac.user_id = tr.user_id
                   LEFT JOIN 202_ppc_accounts AS ppc
                          ON ppc.ppc_account_id = tr.ppc_account_id AND ppc.user_id = tr.user_id
                   LEFT JOIN 202_ppc_networks AS pn
                          ON pn.ppc_network_id = ppc.ppc_network_id AND pn.user_id = tr.user_id
                   LEFT JOIN 202_rotators AS rot
                          ON rot.id = tr.rotator_id AND rot.user_id = tr.user_id
                   LEFT JOIN 202_landing_pages AS lp
                          ON lp.landing_page_id = tr.landing_page_id AND lp.user_id = tr.user_id
                  WHERE tr.tracker_id_public = ? AND tr.user_id = ?
                  ORDER BY tr.tracker_id
                  LIMIT 1'
            );
            $this->conn->bind($stmt, 'ii', [$publicId, $this->userId]);
            $this->trackers[$publicId] = $this->conn->fetchOne($stmt);
        }

        return $this->trackers[$publicId];
    }

    /**
     * The traffic source's live variables, a source of this account's.
     *
     * @return list<array{name: string, parameter: string, placeholder: string}>
     */
    private function variables(int $networkId): array
    {
        if (!array_key_exists($networkId, $this->variables)) {
            $stmt = $this->conn->prepareRead(
                'SELECT v.name, v.parameter, v.placeholder
                   FROM 202_ppc_network_variables AS v
                   INNER JOIN 202_ppc_networks AS pn ON pn.ppc_network_id = v.ppc_network_id
                  WHERE v.ppc_network_id = ? AND pn.user_id = ? AND v.deleted = 0
                  ORDER BY v.ppc_variable_id'
            );
            $this->conn->bind($stmt, 'ii', [$networkId, $this->userId]);
            $this->variables[$networkId] = array_map(
                static fn (array $row): array => [
                    'name' => (string) $row['name'],
                    'parameter' => (string) $row['parameter'],
                    'placeholder' => (string) $row['placeholder'],
                ],
                $this->conn->fetchAll($stmt)
            );
        }

        return $this->variables[$networkId];
    }

    /** The host of a stored tracking domain, which may be saved with or without a scheme, path or port. */
    private static function hostOf(string $domain): string
    {
        $domain = trim($domain);
        if ($domain === '') {
            return '';
        }
        $parsed = parse_url(str_contains($domain, '://') ? $domain : 'https://' . $domain);
        if (!is_array($parsed) || !isset($parsed['host'])) {
            return '';
        }
        $host = strtolower($parsed['host']);

        return isset($parsed['port']) ? $host . ':' . $parsed['port'] : $host;
    }

    /** @return array{severity: string, code: string, text: string, fix: ?string, count: int} */
    private static function issue(string $severity, string $code, string $text): array
    {
        return ['severity' => $severity, 'code' => $code, 'text' => $text, 'fix' => null, 'count' => 1];
    }

    /**
     * @param array<string, mixed> $result
     * @param list<array{severity: string, code: string, text: string, fix: ?string, count: int}> $issues
     * @return array<string, mixed>
     */
    private static function withIssues(array $result, array $issues): array
    {
        // The tracker's own issues first among equals, so the bound never
        // cuts them for the lint's.
        $issues = array_merge(array_slice($issues, count($result['issues'])), $result['issues']);
        $result['status'] = TrackingLinkLint::statusOf($issues);
        $result['issues'] = TrackingLinkLint::capIssues($issues);
        foreach ($issues as $issue) {
            // A tracker the link names wrongly is not fixed by the platform half's
            // changes, so a "fixed" link would still break.
            if ($issue['severity'] === 'break' && $issue['fix'] === null) {
                $result['fixed'] = null;
                break;
            }
        }

        return $result;
    }
}
