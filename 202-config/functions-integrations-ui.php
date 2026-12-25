<?php

declare(strict_types=1);

use Prosper202\Integrations\Health;

/**
 * What Account › API integrations and a connection's own page
 * (202-account/integration.php) show of a connection
 * (Prosper202\Integrations\Connections). Pure: no session, no database.
 */

/** The kinds of connection, in a sentence. */
const P202_CONNECTION_KINDS = [
    'integration' => 'integrations',
    'postbacks' => 'postbacks and pixels',
    'traffic_sources' => 'traffic source postbacks',
    'webhook' => 'webhooks',
    'destination' => 'destinations',
    'ad_connection' => 'ad accounts',
    'app' => 'mobile apps',
    'network' => 'offer networks',
];

function p202_connection_pill(string $status): string
{
    [$kind, $label] = [
        Health::WORKING => [' p202-pill--good', 'Working'],
        Health::SOME_FAILED => [' p202-pill--warn', 'Newest failed'],
        Health::FAILING => [' p202-pill--bad', 'Failing'],
        Health::WAITING => [' p202-pill--accent', 'Waiting for its first'],
        Health::OFF => ['', 'Paused'],
        Health::NOT_SET_UP => ['', 'Not set up'],
        Health::NO_HISTORY => ['', 'Set up'],
    ][$status] ?? throw new LogicException('no connection status is named ' . $status);

    return '<span class="p202-pill' . $kind . '">' . $label . '</span>';
}

/** @param array<string, mixed> $connection */
function p202_connection_last_event(array $connection): ?int
{
    $times = array_filter([$connection['last_in_at'], $connection['last_out_at']], is_int(...));

    return $times === [] ? null : max($times);
}

/** "3 of 40 failed (7.5%)", or null for a connection with no recent tries. */
function p202_connection_failures(?array $recent): ?string
{
    return $recent === null ? null : number_format($recent['failed']) . ' of ' . number_format($recent['tries']) . ' failed ('
        . rtrim(rtrim(number_format($recent['error_rate'] * 100, 1), '0'), '.') . '%)';
}

/** The address of a connection's own page. */
function p202_connection_url(string $base, string $key): string
{
    return $base . '202-account/integration.php?connection=' . rawurlencode($key);
}

/** Why the list is short, when a kind could not be read; '' when it is whole. @param list<string> $unread */
function p202_connections_unread(array $unread): string
{
    if ($unread === []) {
        return '';
    }
    $kinds = array_map(static fn (string $kind): string => P202_CONNECTION_KINDS[$kind] ?? $kind, $unread);

    return p202_flash('warn', 'Not listed, because they could not be read just now: ' . implode(', ', $kinds)
        . '. Reload the page; if it keeps failing, the server\'s error log says why.');
}

/**
 * The connections that are set up, the ones that need a look first.
 *
 * @param array{connections: list<array<string, mixed>>, unread: list<string>} $list
 */
function p202_connections_panel(array $list, string $base): string
{
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $order = [Health::FAILING => 0, Health::SOME_FAILED => 1];
    $set = array_values(array_filter($list['connections'], static fn (array $c): bool => $c['status'] !== Health::NOT_SET_UP));
    usort($set, static fn (array $a, array $b): int => ($order[$a['status']] ?? 2) <=> ($order[$b['status']] ?? 2));
    $bad = count(array_filter($set, static fn (array $c): bool => isset($order[$c['status']])));
    // The account's own postback URLs exist before anything is connected.
    $own = count(array_filter($set, static fn (array $c): bool => $c['kind'] !== 'postbacks' || $c['status'] !== Health::WAITING));

    $html = '<section class="p202-panel" id="connections"><div class="p202-panel__head"><h2 class="p202-panel__title">Your connections</h2>'
        . ($bad === 0 ? '' : '<span class="p202-pill p202-pill--bad">' . $bad . ($bad === 1 ? ' needs a look' : ' need a look') . '</span>')
        . '</div><div class="p202-panel__body">' . p202_connections_unread($list['unread']);
    if ($own === 0 && $list['unread'] === []) {
        $html .= '<div class="p202-empty"><i class="bi bi-plug p202-empty__icon"></i><strong class="p202-empty__title">Nothing is connected yet</strong>'
            . '<div>Each connection shows up here once it is set up, with whether it works and when it was last heard from.</div></div>';
    }
    if ($set !== []) {
        $html .= '<div class="p202-table-wrap"><table class="table p202-table" id="connections-table"><thead><tr><th>Connection</th><th>Status</th>'
            . '<th>Last event</th><th>Recent</th></tr></thead><tbody>';
        foreach ($set as $c) {
            $at = p202_connection_last_event($c);
            $html .= '<tr data-connection="' . $e($c['key']) . '"><td><a href="' . $e(p202_connection_url($base, $c['key'])) . '">' . $e($c['name']) . '</a>'
                . '<div class="form-text">' . ($c['direction'] === 'in' ? 'Sends to Prosper202' : 'Prosper202 sends to it') . '</div></td>'
                . '<td>' . p202_connection_pill($c['status']) . '<div class="form-text">' . $e(mb_strimwidth($c['detail'], 0, 200, '…', 'UTF-8')) . '</div></td>'
                . '<td class="text-nowrap">' . ($at === null ? '<span class="text-secondary">none</span>' : $e(date('M j, g:i a', $at))) . '</td>'
                . '<td class="text-nowrap">' . $e(p202_connection_failures($c['recent']) ?? '') . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    }

    return $html . '</div></section>';
}

/** Where a connection's secret stands: never the secret. @param array<string, mixed>|null $secret */
function p202_connection_secret(?array $secret): string
{
    if ($secret === null) {
        return '';
    }
    $said = match ($secret['stored']) {
        true => ($secret['count'] ?? 1) > 1 ? $secret['count'] . ' are saved' : 'Saved',
        false => 'None is saved',
        null => 'Saved, but it cannot be read',
    };
    if (($secret['set_at'] ?? null) !== null) {
        $said .= ' on ' . date('M j, Y', $secret['set_at']);
    }
    if (($secret['previous_expires_at'] ?? null) !== null) {
        $said .= '; the one it replaced works until ' . date('M j, Y g:i a', $secret['previous_expires_at']);
    }
    if (($secret['verified'] ?? null) === false && $secret['stored']) {
        $said .= '; the provider\'s own test has not arrived yet';
    }

    return $said . '.';
}

/** How a test went, a line per step. @param array<string, mixed> $test IntegrationsController::test()'s data */
function p202_connection_test_result(array $test): string
{
    $html = p202_flash($test['passed'] ? 'ok' : 'bad', $test['passed'] ? 'The test passed.' : 'The test did not pass.') 
        . '<div class="p202-table-wrap mb-3"><table class="table p202-table" id="connection-test"><tbody>';
    foreach ($test['steps'] as $step) {
        [$kind, $label] = match ($step['ok']) {
            true => [' p202-pill--good', 'OK'],
            false => [' p202-pill--bad', 'Failed'],
            null => ['', 'Not made'],
        };
        $html .= '<tr><td class="text-nowrap"><span class="p202-pill' . $kind . '">' . $label . '</span></td><td class="text-nowrap">'
            . htmlspecialchars($step['step'], ENT_QUOTES, 'UTF-8') . '</td><td class="text-break">'
            . htmlspecialchars($step['detail'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
    }

    return $html . '</tbody></table></div>';
}
