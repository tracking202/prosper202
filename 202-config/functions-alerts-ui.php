<?php

/**
 * Personal settings' Money-loss alerts card (202-account/account.php): its
 * form's handling, its test alert, the read the card shows, and the card;
 * and the account's alerts as Home and the card list them. Every value goes
 * through AlertSettings::fromInput(). The card needs functions-account-ui.php.
 * And Setup › Check Links' list of the links being watched.
 */

declare(strict_types=1);

use Prosper202\Alerts\AlertKind;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Alerts\AlertRun;
use Prosper202\Alerts\AlertSettings;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Attention\AttentionSignals;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Links\LinkState;
use Prosper202\Links\LinkWatchStore;
use Prosper202\Links\WatchedLinks;

const P202_ALERTS_RETURN = '202-account/account.php#money-loss-alerts';
/** The seconds between an account's test alerts. */
const P202_ALERTS_TEST_EVERY = 30;

/**
 * A POST of the card: saved and redirected, or answered with the refusals
 * to show in place, and what was typed.
 *
 * @param array<array-key, mixed> $post the request body
 * @return array{errors: array<string, string>, form: array<string, mixed>,
 *     flashes: list<array{kind: string, text: string}>}
 */
function p202_alerts_post(\mysqli $db, int $userId, array $post): array
{
    $answer = ['errors' => [], 'form' => [], 'flashes' => []];
    if (!isset($post['update_money_loss_alerts']) && !isset($post['send_test_money_loss_alert'])) {
        return $answer;
    }
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
        p202_account_redirect(P202_ALERTS_RETURN);
    }
    if (isset($post['send_test_money_loss_alert'])) {
        [$kind, $text] = p202_alerts_send_test($db, $userId, $_SERVER, dirname(__DIR__), time());
        p202_account_flash($kind, $text);
        p202_account_redirect(P202_ALERTS_RETURN);
    }
    p202_account_require_shown(
        $db,
        $userId,
        'money_loss_alerts',
        static fn (): array => (new MysqlAlertStore(new Connection($db)))->settings($userId)->toArray(),
        P202_ALERTS_RETURN
    );
    $posted = [
        'enabled' => $post['alerts_enabled'] ?? '0',
        'notify_slack' => $post['alerts_notify_slack'] ?? '0',
        'notify_telegram' => $post['alerts_notify_telegram'] ?? '0',
        'notify_email' => $post['alerts_notify_email'] ?? '0',
        'notify_webhook' => $post['alerts_notify_webhook'] ?? '0',
        'check_links' => $post['alerts_check_links'] ?? '0',
        'open_offer_links' => $post['alerts_open_offer_links'] ?? '0',
        'switch_off_dead_rules' => $post['alerts_switch_off_dead_rules'] ?? '0',
        'gap_multiple' => $post['alerts_gap_multiple'] ?? '',
        'min_conversions' => $post['alerts_min_conversions'] ?? '',
        'daily_cost_cap' => $post['alerts_daily_cost_cap'] ?? '',
    ];
    [$settings, $errors] = AlertSettings::fromInput($posted);
    if ($settings === null) {
        $labels = [
            'enabled' => 'Alerts', 'notify_slack' => 'Slack', 'notify_telegram' => 'Telegram',
            'notify_email' => 'Email',
            'notify_webhook' => 'Webhooks',
            'gap_multiple' => 'The multiple of the usual gap', 'min_conversions' => 'The converting hours a week',
            'daily_cost_cap' => 'The daily cost cap',
            'check_links' => 'Check my links', 'open_offer_links' => 'Open offer links',
            'switch_off_dead_rules' => 'Switch off redirector rules',
        ];
        foreach ($errors as $field => $why) {
            $answer['errors']['alerts_' . $field] = ($labels[$field] ?? $field) . ' ' . $why . '.';
        }
        $answer['form'] = $posted;
        $answer['flashes'][] = [
            'kind' => 'bad',
            'text' => 'Money-loss alerts were not saved; see the fields marked below.',
        ];

        return $answer;
    }
    try {
        (new MysqlAlertStore(new Connection($db)))->saveSettings($userId, $settings);
    } catch (QueryException | \mysqli_sql_exception $e) {
        error_log('account.php: the money-loss alert settings were not saved: ' . $e->getMessage());
        $answer['flashes'][] = [
            'kind' => 'bad',
            'text' => 'Your money-loss alerts could not be saved. Nothing changed; try again.',
        ];

        return $answer;
    }
    p202_account_flash('ok', match (true) {
        !$settings->enabled => 'Money-loss alerts are off for your account. Turn them back on here at any time.',
        !$settings->anyChannel() => 'Money-loss alerts are on, with nowhere to send them turned on: you will see'
            . ' them only on Home and on this card. The cron job checks your campaigns every hour.',
        default => 'Money-loss alerts are on. The cron job checks your campaigns every hour.',
    });
    p202_account_redirect(P202_ALERTS_RETURN);
}

/**
 * Sends a test alert on the channels the account's saved settings turn on,
 * as the hourly run sends a real one: the flash's kind and its sentence,
 * which says what each channel did.
 *
 * @param array<string, mixed> $server normally $_SERVER
 * @param ?AlertNotifier $notifier the install's when null
 * @return array{0: 'ok'|'warn'|'bad', 1: string}
 */
function p202_alerts_send_test(
    \mysqli $db,
    int $userId,
    array $server,
    string $installRoot,
    int $now,
    ?AlertNotifier $notifier = null
): array {
    $conn = new Connection($db);
    try {
        $settings = (new MysqlAlertStore($conn))->settings($userId);
        if (!$settings->enabled) {
            return ['warn', 'No test alert was sent: money-loss alerts are off for your account. Turn them on and'
                . ' save, then send the test.'];
        }
        $wait = (new MysqlAlertStore($conn))->claimTurn($userId, 'test', P202_ALERTS_TEST_EVERY, $now);
        if ($wait > 0 && $settings->anyChannel()) {
            return ['warn', 'No test alert was sent: one was sent less than ' . P202_ALERTS_TEST_EVERY
                . ' seconds ago. Send the next in ' . $wait . ' seconds.'];
        }
        if (!$settings->anyChannel()) {
            return ['warn', 'No test alert was sent: everywhere alerts can go is off in your saved settings,'
                . ' so your alerts are shown only on Home and on this card.'];
        }
        $notifier ??= new AlertNotifier(
            $conn,
            new \Prosper202\Notifications\SlackWebhook(),
            null,
            AlertNotifier::settingsUrl($conn, $server, $installRoot)
        );
        $contact = $notifier->contact($userId);
        $result = $notifier->deliver(AlertNotifier::testAlert($userId, $now), $settings, $contact);
    } catch (\Throwable $e) {
        error_log('account.php: the test alert could not be sent: ' . get_class($e) . ': ' . $e->getMessage());

        return ['bad', 'The test alert could not be sent. Try again; if it keeps failing, the server error log'
            . ' says why.'];
    }
    $took = [
        AlertNotifier::SLACK => 'Slack took it: look for it in your channel.',
        AlertNotifier::TELEGRAM => 'Telegram took it: look for it in your chat.',
        AlertNotifier::EMAIL => 'Email: this server\'s mail system accepted it for ' . $contact['email']
            . '. If it has not arrived in a few minutes (look in spam too), this server is not delivering mail:'
            . ' use Slack, Telegram or a webhook as well. Every alert is listed on Home and on this card whatever happens'
            . ' its message.',
        AlertNotifier::WEBHOOK => 'Webhooks: queued as alert.test for your webhooks that take the alerts; the cron'
            . ' job sends it within a minute.',
    ];
    $lines = [];
    foreach ($result['taken'] as $channel) {
        $lines[] = $took[$channel];
    }
    foreach ($result['failed'] as $channel => $why) {
        $lines[] = AlertNotifier::CHANNEL_NAMES[$channel] . ': failed, ' . $why . '.';
    }
    foreach ($result['skipped'] as $channel => $why) {
        $lines[] = AlertNotifier::CHANNEL_NAMES[$channel] . ': not tried, ' . $why . '.';
    }
    if ($result['taken'] === []) {
        return ['bad', 'The test alert reached no channel, so a real alert would be shown only on Home and on this'
            . ' card. ' . implode(' ', $lines)];
    }

    return [
        $result['failed'] === [] ? 'ok' : 'warn',
        'Test alert sent with your saved settings. ' . implode(' ', $lines),
    ];
}

/**
 * The account's alerts as Home and the settings card list them: when, what,
 * the page that shows the problem, and what each channel did with it. ''
 * when there are none.
 *
 * @param list<array{kind: ?AlertKind, campaign_id: int, message: string, first_seen_at: int, last_seen_at: int,
 *     delivery: int, attempts: int, sent_by: list<string>, delivery_note: string, dismissed_at?: ?int}> $alerts
 *        MysqlAlertStore::recent()
 * @param string $base the install's address (get_absolute_url())
 */
function p202_alerts_list(array $alerts, string $base, int $now): string
{
    if ($alerts === []) {
        return '';
    }
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $rows = '';
    foreach ($alerts as $alert) {
        $active = AlertRun::isGoingOn($alert['last_seen_at'], $now);
        $names = implode(', ', array_map(
            static fn (string $channel): string => AlertNotifier::CHANNEL_NAMES[$channel] ?? $channel,
            $alert['sent_by']
        ));
        $note = $alert['delivery_note'] !== '' ? ' ' . $alert['delivery_note'] . '.' : '';
        $delivery = match ($alert['delivery']) {
            MysqlAlertStore::SENT => 'Sent by ' . $names . '.' . $note,
            MysqlAlertStore::FAILED => ($alert['attempts'] >= AlertRun::MAX_ATTEMPTS
                ? 'Never sent, after ' . $alert['attempts'] . ' tries.'
                : 'Not sent yet (try ' . $alert['attempts'] . ' of ' . AlertRun::MAX_ATTEMPTS . ').') . $note,
            MysqlAlertStore::NOWHERE => 'Shown here only: no channel had anywhere to send it.' . $note,
            default => 'Not sent yet.',
        };
        $kind = $alert['kind'];
        $rows .= '<tr><td class="text-nowrap">' . $e(date('Y-m-d H:i', $alert['first_seen_at'])) . '</td>'
            . '<td><span class="p202-pill' . ($active ? ' p202-pill--bad">Going on' : '">Earlier') . '</span> '
            . (($alert['dismissed_at'] ?? null) === null ? '' : '<span class="p202-pill">Dismissed</span> ')
            . '<strong>' . $e($kind === null ? 'Alert' : $kind->title()) . '</strong><div>' . $e($alert['message'])
            . '</div>' . ($kind === null ? '' : '<div><a href="' . $e($base . $kind->page($alert['campaign_id']))
                . '">' . $e($kind->pageLabel()) . '</a></div>') . p202_alerts_actions($alert['actions'] ?? [], $base) . '</td>'
            . '<td' . ($alert['delivery'] === MysqlAlertStore::FAILED ? ' class="text-danger"' : '') . '>'
            . $e($delivery) . '</td></tr>';
    }

    return '<div class="p202-table-wrap"><table class="table p202-table">'
        . '<thead><tr><th>First seen</th><th>Alert</th><th>How it was sent</th></tr></thead>'
        . '<tbody>' . $rows . '</tbody></table></div>';
}

/**
 * Home's panel: the account's alerts of the last 7 days that it has not
 * dismissed (AttentionSignals::alerts(), GET /dashboard/attention's too), the
 * latest seen first. '' when there are none; a read that fails is logged and
 * the panel says so.
 */
function p202_alerts_home_panel(\mysqli $db, int $userId, string $base, int $now): string
{
    try {
        $conn = new Connection($db);
        AlertNotifier::rememberWebAddress($conn, $_SERVER, dirname(__DIR__), $now);
        $alerts = (new AttentionSignals($conn, $userId))->alertRows($now, false);
    } catch (\Throwable $e) {
        error_log('Home: the money-loss alerts could not be read: ' . get_class($e) . ': ' . $e->getMessage());

        return '<section class="p202-panel mb-4" id="money-loss-alerts"><div class="p202-panel__head">'
            . '<h2 class="p202-panel__title">Money-loss alerts</h2></div><div class="p202-panel__body">'
            . 'Your alerts could not be read just now. Reload the page to see them.</div></section>';
    }
    if ($alerts === []) {
        return '';
    }
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

    return '<section class="p202-panel mb-4" id="money-loss-alerts"><div class="p202-panel__head">'
        . '<h2 class="p202-panel__title">Money-loss alerts</h2>'
        . '<span class="p202-panel__sub">the last 7 days · <a href="' . $e($base . AlertNotifier::SETTINGS_PAGE)
        . '">settings</a></span></div>'
        . '<div class="p202-panel__body">' . p202_alerts_list($alerts, $base, $now) . '</div></section>';
}

/**
 * The card's read: the settings as stored and where alerts would go, or
 * null with a flash when they cannot be read (so no form of defaults is
 * shown to save over them); whether messages can link this install (it has
 * a stored address); and the alerts of the last 30 days, null when they
 * cannot be read (the card says so rather than "none").
 *
 * @return array{settings: ?AlertSettings, contact: array{email: string, slack: string, telegram: bool, domain: string},
 *     recent: ?list<array<string, mixed>>, links: bool, flashes: list<array{kind: string, text: string}>}
 */
function p202_alerts_view(\mysqli $db, int $userId): array
{
    $view = [
        'settings' => null,
        'contact' => ['email' => '', 'slack' => '', 'telegram' => false, 'domain' => ''],
        'recent' => [],
        'links' => true,
        'flashes' => [],
    ];
    $conn = new Connection($db);
    try {
        $view['settings'] = (new MysqlAlertStore($conn))->settings($userId);
        $view['contact'] = (new AlertNotifier($conn))->contact($userId);
        AlertNotifier::rememberWebAddress($conn, $_SERVER, dirname(__DIR__), time());
        $view['links'] = AlertNotifier::settingsUrl($conn, $_SERVER, dirname(__DIR__)) !== null;
    } catch (QueryException | \mysqli_sql_exception | \UnexpectedValueException $e) {
        error_log('Account page: the money-loss alert settings could not be read: ' . $e->getMessage());
        $view['settings'] = null;
        $view['flashes'][] = [
            'kind' => 'bad',
            'text' => 'Your money-loss alert settings could not be read just now. Reload the page to see them.',
        ];

        return $view;
    }
    try {
        $view['recent'] = (new MysqlAlertStore($conn))->recent(
            $userId,
            time() - MysqlAlertStore::LISTED_DAYS * 86400,
            MysqlAlertStore::LISTED
        );
    } catch (\Throwable $e) {
        error_log('Account page: the money-loss alerts could not be read: ' . get_class($e) . ': ' . $e->getMessage());
        $view['recent'] = null;
    }

    return $view;
}

/**
 * @param array{email: string, slack: string, telegram: bool, domain: string} $contact
 * @param array<string, string> $errors
 * @param array<string, mixed> $form what a refused save sent
 * @param ?list<array<string, mixed>> $recent the account's alerts of the last 30 days (MysqlAlertStore::recent()),
 *        null when they could not be read
 * @param bool $links whether messages can link this install (AlertNotifier::settingsUrl())
 */
function p202_alerts_card(
    AlertSettings $settings,
    array $contact,
    array $errors,
    array $form,
    ?array $recent = [],
    bool $links = true
): string {
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $action = $e(get_absolute_url() . P202_ALERTS_RETURN);
    $values = $settings->toArray();
    if ($form !== []) {
        foreach ($form as $key => $value) {
            $values[$key] = is_string($value) ? $value : '';
        }
    }
    $on = static fn (string $key): bool => $values[$key] === true || $values[$key] === '1';
    $text = static fn (string $key): string => is_bool($values[$key]) ? '' : (string) $values[$key];
    $switch = static function (string $key, string $label, string $help) use ($e, $on, $errors): string {
        $name = 'alerts_' . $key;

        return '<div class="form-check form-switch mb-2">'
            . '<input class="form-check-input' . p202_account_invalid($errors, $name) . '"'
            . ' type="checkbox" role="switch" id="'
            . $e($name) . '" name="' . $e($name) . '" value="1"' . ($on($key) ? ' checked' : '') . '>'
            . '<label class="form-check-label" for="' . $e($name) . '">' . $e($label) . '</label>'
            . '<div class="form-text mt-0">' . $help . '</div>' . p202_account_field_error($errors, $name) . '</div>';
    };
    $number = static function (
        string $key,
        string $label,
        string $help,
        string $attrs
    ) use (
        $e,
        $text,
        $errors
    ): string {
        $name = 'alerts_' . $key;

        return '<div class="col-md-4"><label class="form-label" for="' . $e($name) . '">' . $e($label) . '</label>'
            . '<input type="text" inputmode="decimal" class="form-control' . p202_account_invalid($errors, $name)
            . '" id="'
            . $e($name) . '" name="' . $e($name) . '" value="' . $e($text($key)) . '" ' . $attrs . '>'
            . '<div class="form-text">' . $e($help) . '</div>' . p202_account_field_error($errors, $name) . '</div>';
    };
    $integrations = static fn (string $id): string => '<a href="'
        . $e(get_absolute_url() . '202-account/api-integrations.php#' . $id) . '">API integrations</a>';
    $slackHelp = $contact['slack'] === ''
        ? 'No Slack webhook is set for your account: add one on ' . $integrations('slack') . '.'
        : 'To the Slack incoming webhook set on ' . $integrations('slack') . '.';
    $telegramHelp = $contact['telegram']
        ? 'By the Telegram bot set on ' . $integrations('telegram') . '.'
        : 'No Telegram bot is set for your account: add one on ' . $integrations('telegram') . '.';
    $emailHelp = $contact['email'] === ''
        ? 'Your account has no valid email address; set one under your profile above.'
        : 'To ' . $e($contact['email']) . ', sent by this server\'s mail().';
    $events = array_map(
        static fn (AlertKind $kind): string => '<code>' . $e($kind->value) . '</code>',
        AlertKind::DETECTED
    );
    $last = array_pop($events);
    $webhookHelp = 'Queued for your account\'s webhooks subscribed to ' . implode(', ', $events) . ' or ' . $last
        . ' (or to every event).';

    return '<section class="p202-panel mt-4" id="money-loss-alerts">'
        . '<div class="p202-panel__head"><h2 class="p202-panel__title">Money-loss alerts</h2>'
        . '<span class="p202-panel__sub">when a campaign keeps buying clicks but its conversions stop</span></div>'
        . '<div class="p202-panel__body">'
        . '<p class="form-text mt-0">A postback or pixel that breaks quietly costs every click until someone looks.'
        . ' Once an hour the cron job checks each of your campaigns, and tells you once per incident when a campaign'
        . ' that converts steadily has had no conversion for several times its usual gap while real clicks keep'
        . ' arriving, when a campaign\'s cost today passes your daily cap with no conversion today, or when far more'
        . ' of your postbacks and pixels are refused in an hour than usual (Setup › Inbound Log), or when a traffic'
        . ' source whose clicks carried the ad platform\'s click ID (gclid, gbraid, wbraid, msclkid, fbclid, ttclid,'
        . ' oppref) stops sending it, so conversions can no longer be sent back to the platform'
        . ' (Setup › Check Links). It also checks the links you send visitors to, and tells you when an offer or'
        . ' landing page stops working or starts going somewhere new.'
        . ' Email goes to your account\'s address, Slack'
        . ' only if you set a webhook, Telegram only if you set a bot, and webhooks only to ones subscribed to'
        . ' the alerts.</p>'
        . '<form method="post" action="' . $action . '">'
        . '<input type="hidden" name="update_money_loss_alerts" value="1">' . p202_account_token_field()
        . p202_account_shown_field('money_loss_alerts', $settings->toArray())
        . $switch(
            'enabled',
            'Alerts on',
            'On by default. Turn this off to stop every money-loss alert for your account.'
        )
        . '<h3 class="p202-panel__title mb-2 mt-3">Where they go</h3>'
        . $switch('notify_slack', 'Slack', $slackHelp)
        . $switch('notify_telegram', 'Telegram', $telegramHelp)
        . $switch('notify_email', 'Email', $emailHelp)
        . $switch('notify_webhook', 'Webhooks', $webhookHelp)
        . '<p class="form-text mt-0">With all of them off you are sent nothing: your alerts are shown only on Home and'
        . ' in the list below.</p>'
        . ($links ? '' : '<p class="form-text mt-0" id="money-loss-alerts-no-links">Messages carry'
            . ' no links yet, because this install has no tracking domain stored: set one in the first account\'s'
            . ' Personal settings. The alerts listed on Home and below always link.</p>')
        . '<h3 class="p202-panel__title mb-2 mt-3">When</h3>'
        . '<div class="row g-3 mb-3">'
        . $number(
            'gap_multiple',
            'Times the usual gap',
            'No conversion for this many times the campaign\'s usual time between conversions, and as many times'
            . ' its usual clicks per conversion. ' . AlertSettings::GAP_MULTIPLE_MIN . ' to '
            . AlertSettings::GAP_MULTIPLE_MAX . '; 5 by default.',
            'maxlength="2"'
        )
        . $number(
            'min_conversions',
            'Converting hours a week to be steady',
            'A campaign whose conversions arrived in fewer different hours of the last ' . AlertSettings::LOOKBACK_DAYS
            . ' days is not checked for this. Uploaded conversions do not count. 10 by default.',
            'maxlength="4"'
        )
        . $number(
            'daily_cost_cap',
            'Daily cost cap per campaign',
            'In your account currency, for each campaign, on your account\'s day. 0 is no cap.',
            'maxlength="10"'
        )
        . '</div>'
        . '<h3 class="p202-panel__title mb-2 mt-3">Your links</h3>'
        . $switch(
            'check_links',
            'Check my links every hour',
            'Every offer and landing page with a click in the last '
                . WatchedLinks::DAYS
                . ' days. See them under <a href="'
                . $e(
                    get_absolute_url()
                    . 'tracking202/setup/check_links.php#watched-links'
                ) . '">Setup › Check Links</a>.'
        )
        . '<details class="p202-disclosure mb-3" data-p202-remember="alerts-links-advanced"'
        . (
            isset($errors['alerts_open_offer_links'])
            || isset($errors['alerts_switch_off_dead_rules'])
            ? ' open'
            : ''
        ) . '>'
        . '<summary>Advanced <span class="p202-disclosure__hint">open offers, switch off dead rules</span></summary>'
        . '<div class="p202-disclosure__body">'
        . $switch(
            'open_offer_links',
            'Open each offer link once a day',
            'Off, an offer is checked only for whether its site answers, because your network may count an opened link'
                . ' as a click. On, you are also told when an offer is gone, goes to a new site or drops your click\'s'
                . ' values, and your network may show about one extra click a day for each, and one an hour'
                . ' while it is down.'
        )
        . $switch(
            'switch_off_dead_rules',
            'Switch off a redirector rule while its links are down',
            'Its visitors go to the next rule or the redirector\'s default, as long as the default works. The rule is'
                . ' switched back on when a link answers.'
        )
        . '</div></details>'
        . '<div class="p202-form-actions">'
        . '<button class="btn btn-primary" type="submit">Save money-loss alerts</button></div>'
        . '</form>'
        . '<h3 class="p202-panel__title mb-2 mt-4">Check that they reach you</h3>'
        . '<form method="post" action="' . $action . '" id="money-loss-alerts-test">'
        . '<input type="hidden" name="send_test_money_loss_alert" value="1">' . p202_account_token_field()
        . '<button class="btn btn-secondary" type="submit">Send a test alert</button>'
        . '<div class="form-text">Sent now to each place switched on above, with your saved settings, the way a real'
        . ' alert is. This page then says what each one did with it.</div></form>'
        . '<h3 class="p202-panel__title mb-2 mt-4" id="money-loss-alerts-recent">Your alerts, the last 30 days</h3>'
        . match (true) {
            $recent === null => '<p class="form-text mt-0 mb-0">Your alerts could not be read just now. Reload the'
                . ' page to see them.</p>',
            $recent === [] => '<p class="form-text mt-0 mb-0">None. An alert is listed here and on Home when it is'
                . ' raised, whether or not its message arrives.</p>',
            default => p202_alerts_list($recent, get_absolute_url(), time()),
        }
        . '</div></section>';
}

/**
 * The alert's buttons: for each ChatGPT Ads campaign its clicks came from, a
 * Pause that opens the campaigns view with that pause previewed (read from
 * OpenAI, nothing changed); the pause itself is a confirmed button there.
 *
 * @param list<array{action: string, connection_id: int, campaign_id: string}> $actions
 */
function p202_alerts_actions(array $actions, string $base): string
{
    $out = '';
    foreach ($actions as $a) {
        if ($a['action'] !== 'chatgpt_pause') {
            continue;
        }
        $href = $base . 'tracking202/setup/destinations.php?ad_campaigns=' . $a['connection_id'] . '&preview_pause=' . rawurlencode($a['campaign_id']) . '#ad-campaigns';
        $out .= '<a class="btn btn-sm btn-outline-danger me-2 mt-2" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">Pause '
            . htmlspecialchars($a['campaign_id'], ENT_QUOTES, 'UTF-8') . ' in ChatGPT Ads</a>';
    }

    return $out === '' ? '' : '<div>' . $out . '</div>';
}

/**
 * Setup › Check Links' list of the links the hourly check watches
 * (Prosper202\Links\LinkWatch), those that need a look first, and the
 * redirector rules it switched off.
 */
function p202_watched_links_panel(\mysqli $db, int $userId, string $base): string
{
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $panel = static fn (string $body): string => '<section class="p202-panel mt-4" id="watched-links">'
        . '<div class="p202-panel__head"><h2 class="p202-panel__title">Links being watched</h2>'
        . '<p class="p202-panel__sub">The offers and landing pages that got a click in the last ' . WatchedLinks::DAYS
        . ' days, checked every hour. <a href="' . $e($base . P202_ALERTS_RETURN) . '">Settings</a></p></div>'
        . '<div class="p202-panel__body">' . $body . '</div></section>';
    try {
        $conn = new Connection($db);
        $settings = (new MysqlAlertStore($conn))->settings($userId);
        $store = new LinkWatchStore($conn);
        $rows = $store->rows($userId);
        $rules = $store->switchedOff($userId);
    } catch (\Throwable $error) {
        error_log(
            'check_links.php: the watched links could not be read: '
            . get_class($error)
            . ': '
            . $error->getMessage()
        );

        return $panel('Your watched links could not be read just now. Reload the page to see them.');
    }
    $body = '';
    if (!$settings->enabled || !$settings->checkLinks) {
        $body .= '<p>Your links are not being checked. Turn on <strong>Check my links every hour</strong> under'
            . ' Money-loss alerts in <a href="' . $e($base . P202_ALERTS_RETURN) . '">Personal settings</a>.</p>';
    }
    foreach ($rules as $rule) {
        $body .= '<p><span class="p202-pill p202-pill--warn">Rule off</span> ' . $e($rule['rule']) . ' of redirector '
            . $e($rule['redirector']) . ' has been off since ' . $e(date('Y-m-d H:i', $rule['since']))
            . ' because its links are down. It is switched back on when one answers.</p>';
    }
    if ($rows === []) {
        return $panel(
            $body
            . '<p class="mb-0">None yet. Links are listed here after the cron job\'s next hourly run.</p>'
        );
    }
    $pills = [
        LinkState::DOWN => ['p202-pill--bad', 'Down'],
        LinkState::FAILING => ['p202-pill--warn', 'Failed once'],
        LinkState::UNKNOWN => ['', 'Can\'t tell'],
        LinkState::OK => ['p202-pill--good', 'Works'],
    ];
    $rank = array_flip(array_keys($pills));
    usort($rows, static fn (array $a, array $b): int =>
        ($rank[$a['state']->status] ?? 9) <=> ($rank[$b['state']->status] ?? 9)
        ?: ($b['state']->changedAt ?? 0) <=> ($a['state']->changedAt ?? 0));
    $lines = '';
    foreach ($rows as ['link' => $link, 'state' => $state]) {
        [$class, $word] = $pills[$state->status] ?? ['', $state->status];
        $lines .= '<tr><td class="text-nowrap"><span class="p202-pill ' . $class . '">' . $e($word) . '</span></td>'
            . '<td><strong>' . $e(
                mb_strtoupper(mb_substr($link->label, 0, 1))
                . mb_substr($link->label, 1)
            ) . '</strong><div>'
            . $e($state->detail)
            . ($state->downSince === null ? '' : ', since ' . $e(date('Y-m-d H:i', $state->downSince))) . '</div>'
            . ($state->changedAt === null ? '' : '<div>' . $e(date(
                'Y-m-d H:i',
                $state->changedAt
            ) . ': ' . $state->change) . '</div>')
            . '</td><td class="text-nowrap">' . $e(date('Y-m-d H:i', $state->checkedAt)) . '</td></tr>';
    }

    return $panel($body . '<div class="p202-table-wrap"><table class="table p202-table"><thead><tr><th>Now</th>'
        . '<th>Link</th>'
        . '<th>Last checked</th></tr></thead><tbody>' . $lines . '</tbody></table></div>');
}
