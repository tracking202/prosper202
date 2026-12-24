<?php

declare(strict_types=1);

/**
 * Setup › Traffic Sources' ChatGPT Ads spend card: each ChatGPT Ads
 * connection with whether its spend is pulled into the spend ledger every
 * hour (off until turned on here, in `p202 spend sync` or
 * PUT /api/v3/spend-ledger/sync/{id}), its last run, and how far the
 * ledger's spend reaches. Nothing when the account has no connection.
 */
function p202_spend_sync_card(mysqli $db, int $userId, string $base, string $token): string
{
    $conn = new \Prosper202\Database\Connection($db);
    try {
        $sync = new \Prosper202\Spend\OpenAi\SpendSync(
            $conn,
            new \Prosper202\Spend\OpenAi\AdConnectionSpendConnections(new \Prosper202\AdPlatforms\AdConnectionStore($conn))
        );
        $states = $sync->status($userId);
        $reaches = (new \Prosper202\Spend\SpendLedger($conn))->reaches($userId);
        $zone = new DateTimeZone(\Prosper202\Report\AccountZone::read($conn, $userId));
        // The last 7 days' conversions, OpenAI's beside Prosper202's.
        $week = (new \Prosper202\Spend\PlatformConversions($conn))->read(
            $userId,
            (new DateTimeImmutable('-6 days', $zone))->format('Y-m-d'),
            (new DateTimeImmutable('now', $zone))->format('Y-m-d'),
            \Prosper202\Spend\OpenAi\SpendSync::PLATFORM,
            5000
        );
    } catch (\Throwable $e) {
        error_log('Traffic Sources: the ChatGPT Ads spend card could not be read: ' . $e->getMessage());

        return '<section class="p202-panel mt-4" id="chatgpt-spend"><div class="p202-panel__body">'
            . p202_flash('error', 'ChatGPT Ads spend sync could not be read just now; reload the page to try again.')
            . '</div></section>';
    }
    if ($states === []) {
        return '';
    }
    $at = static fn (?int $t): string => $t === null ? 'never' : (new DateTimeImmutable('@' . $t))->setTimezone($zone)->format('Y-m-d H:i');
    $action = $base . 'tracking202/setup/spend_sync.php';

    $rows = '';
    foreach ($states as $state) {
        $on = $state['enabled'] === true;
        $detail = $on
            ? 'Last run ' . $at($state['last_run_at']) . ', ' . (int) $state['last_rows'] . ' hour rows'
                . ($state['backfilled_at'] === null ? '; the first 30 days are still being read' : '')
            : 'Off: reports cost these clicks at their CPC.';
        $rows .= '<li class="p202-list__item">'
            . '<span class="p202-list__name">' . p202_setup_e($state['account_ref']) . '</span>'
            . '<span class="p202-pill' . ($on ? ' p202-pill--accent' : '') . '">' . ($on ? 'Pulling spend hourly' : 'Off') . '</span>'
            . '<span class="p202-list__actions"><form method="post" action="' . p202_setup_e($action) . '" class="d-inline">'
            . p202_setup_token_field($token)
            . '<input type="hidden" name="connection_id" value="' . (int) $state['connection_id'] . '">'
            . '<input type="hidden" name="enabled" value="' . ($on ? '0' : '1') . '">'
            . '<button type="submit" class="p202-list__action">' . ($on ? 'turn off' : 'turn on') . '</button>'
            . '</form></span>'
            . '<div class="form-text w-100">' . p202_setup_e($detail) . '</div>'
            // A run cut short, or OpenAI's conversions still to be read: it goes on by itself.
            . ($on && $state['complete'] !== true && $state['last_error'] === null && $state['last_note'] !== null
                ? '<div class="form-text w-100">Not complete yet: ' . p202_setup_e($state['last_note']) . '</div>' : '')
            . ($state['last_error'] !== null ? '<div class="form-text text-danger w-100">' . p202_setup_e($state['last_error']) . '</div>' : '')
            // Spend OpenAI sent that the ledger could not take: reports are short of it until this clears.
            . ($state['left_out'] !== null ? '<div class="form-text text-warning w-100">Spend missing from reports: ' . p202_setup_e($state['left_out']) . '</div>' : '')
            . '</li>';
    }

    return '<section class="p202-panel mt-4" id="chatgpt-spend">'
        . '<div class="p202-panel__head"><h2 class="p202-panel__title">ChatGPT Ads spend</h2>'
        . '<p class="p202-panel__sub">What OpenAI billed per ad per hour, pulled every hour into the spend ledger. Reports cost the clicks carrying each ad at its share of the hour\'s spend.</p></div>'
        . '<div class="p202-panel__body">'
        . '<p class="mb-2">' . ($reaches === null ? 'No spend data yet.' : 'Spend data reaches ' . p202_setup_e($at($reaches)) . '.') . '</p>'
        . ($week['rows'] === [] ? '' : '<p class="mb-2">Last 7 days\' conversions: ' . array_sum(array_column($week['rows'], 'platform_conversions'))
            . ' reported by ChatGPT Ads, ' . array_sum(array_column($week['rows'], 'prosper202_conversions'))
            . ' recorded here for clicks carrying the same ads (<code>p202 spend conversions</code>).</p>')
        . '<ul class="p202-list">' . $rows . '</ul>'
        . '</div></section>';
}
