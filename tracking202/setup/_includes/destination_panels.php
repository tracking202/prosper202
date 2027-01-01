<?php

declare(strict_types=1);

use Prosper202\Conversion\BotHold;
use Prosper202\Destinations\Capi\PayloadCheck;
use Prosper202\Destinations\ConversionsApiDestination;
use Prosper202\Destinations\DestinationForm;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\Ga4Destination;
use Prosper202\Destinations\GoogleAdsDestination;
use Prosper202\Destinations\GoogleDataManager;
use Prosper202\Destinations\LinkedInCapiDestination;
use Prosper202\Destinations\MetaCapiDestination;
use Prosper202\Destinations\OpenAiAdsDestination;
use Prosper202\Destinations\OpenAiStrategy\StrategySettings;
use Prosper202\Destinations\RefundRate;
use Prosper202\Destinations\TikTokEventsDestination;
use Prosper202\Destinations\VisitorIp;

/**
 * Setup › Destinations' per-destination panels: what its conversions came to,
 * the edit form, and the full delivery log. Pure functions of their
 * arguments; destinations.php reads the request and the database.
 */

/** The privacy setting's name as Personal settings shows it. */
function p202_destination_privacy_name(string $setting): string
{
    return ['disabled' => 'Disabled', 'eu' => 'Enabled for European Traffic', 'all' => 'Enabled for All Traffic'][$setting] ?? $setting;
}

/** Whether a destination states both consent signals granted. */
function p202_destination_consent_granted(array $settings): bool
{
    $consent = (array) ($settings['consent'] ?? []);

    return ($consent['ad_user_data'] ?? null) === 'granted' && ($consent['ad_personalization'] ?? null) === 'granted';
}

/** What the privacy setting in force does to a destination's sends, for a form's consent fields. */
function p202_destination_privacy_sentence(string $setting): string
{
    return match ($setting) {
        'all' => 'Your privacy setting (' . p202_destination_privacy_name($setting) . ') holds back every visitor, so no conversion is sent whatever is stated here.',
        'disabled' => 'Your privacy setting is ' . p202_destination_privacy_name($setting) . ', so a visitor who may be in the EEA or UK is sent only with their own yes, recorded on your landing page by your consent tool or a p202.consent() call (the built-in banner does not ask under this setting). What you state here is sent for everyone else.',
        default => 'Your privacy setting (' . p202_destination_privacy_name($setting) . ') holds back every visitor who may be in the EEA or UK, whatever is stated here. They are sent only with the setting Disabled and their own yes, recorded on your landing page.',
    };
}

/** The link to where the privacy setting is changed. */
function p202_destination_privacy_link(string $base): string
{
    return '<a href="' . p202_setup_e($base) . '202-account/account.php#user_pref_privacy">Personal settings › Advanced › GDPR &amp; privacy</a>, Ask for consent first'
        . ' (the stricter of your setting and the install owner\'s applies)';
}

/** What ChatGPT Ads' `scope` setting sends, in words. */
function p202_destination_openai_scope(string $scope): string
{
    return [
        'oppref' => 'conversions from ChatGPT ad clicks',
        'source' => 'every conversion of one traffic source',
        'all' => 'every conversion',
    ][$scope] ?? $scope;
}

/** What the privacy setting does to a destination with no field for consent to measurement (ChatGPT Ads). */
function p202_destination_openai_privacy_sentence(string $setting): string
{
    return $setting === 'all'
        ? 'Your privacy setting (' . p202_destination_privacy_name($setting) . ') holds back every visitor, so nothing is sent.'
        : 'A visitor who may be in the EEA, the UK or Switzerland is never sent: OpenAI has no field that states their consent'
            . ' to measurement.';
}

/** What the privacy setting does to Meta, TikTok and LinkedIn, which take no consent signal. */
function p202_destination_capi_privacy_sentence(string $setting): string
{
    return $setting === 'all'
        ? 'Your privacy setting (' . p202_destination_privacy_name($setting) . ') holds back every visitor, so nothing is sent.'
        : 'A visitor who refused consent, or who may be in the EEA, the UK or Switzerland, is never sent: these platforms have no field that states consent.';
}

/** The ip_address setting's choices, in words. @return array<string, string> */
function p202_destination_ip_choices(): array
{
    return [
        VisitorIp::FULL => 'Sent as recorded',
        VisitorIp::TRUNCATED => 'Network only (IPv4 /24, IPv6 /48)',
        VisitorIp::NONE => 'Not sent',
    ];
}

/** The google_api setting's choices, in words. @return array<string, string> */
function p202_destination_google_apis(): array
{
    return [
        GoogleDataManager::DATA_MANAGER => 'Data Manager API (any Google Cloud project)',
        GoogleDataManager::GOOGLE_ADS => 'Google Ads API (projects that already upload conversions)',
    ];
}

function p202_destination_google_api_help(): string
{
    return 'Not sure? Use the Data Manager API. The Google Ads API takes conversions only from Google Cloud projects that uploaded some between 17 December 2025 and 15 June 2026; it is the one of the two that can take a fully refunded sale back out of Google Ads, where the Data Manager API can only set it to 0.';
}

/**
 * What a test fire's forecast (DestinationQueue::forecast()) says of the
 * account's recent sales under the destination's settings: a warning when
 * any would fail and an error when half or more would, naming the commonest
 * failure's cause, since a made-up conversion
 * passing says nothing of the real ones. Empty without one.
 *
 * @param array<string, mixed>|null $forecast
 */
function p202_destination_forecast_flash(?array $forecast): string
{
    if ($forecast === null || !isset($forecast['checked'], $forecast['sales'])) {
        return '';
    }
    $days = (int) ($forecast['days'] ?? DestinationQueue::FORECAST_DAYS);
    if ((int) $forecast['sales'] === 0) {
        return p202_flash('info', 'No sales in the last ' . $days . ' days to check these settings against; look at the delivery log after the first real ones.');
    }
    $checked = (int) $forecast['checked'];
    $of = $checked === (int) $forecast['sales'] ? 'Of your ' . number_format($checked) . ' sales of the last ' . $days . ' days'
        : 'Of your latest ' . number_format($checked) . ' sales (of ' . number_format((int) $forecast['sales']) . ' in the last ' . $days . ' days)';
    $fail = (int) ($forecast['would_fail'] ?? 0);
    $held = (int) ($forecast['withheld'] ?? 0);
    $text = $of . ', ' . number_format((int) ($forecast['would_send'] ?? 0)) . ' would be sent with these settings, '
        . number_format($fail) . ' would fail unsent and ' . number_format($held) . ' would be held back.';
    $first = null;
    foreach ((array) ($forecast['reasons'] ?? []) as $reason) {
        if (($reason['status'] ?? '') === 'failed') {
            $first = $reason;
            break;
        }
    }
    if ($fail > 0 && is_array($first)) {
        $cause = rtrim((string) preg_replace('/\A(?:not sent|withheld): /', '', (string) $first['reason']), '.');

        return p202_flash($fail * 2 >= $checked ? 'bad' : 'warn', $text . ' The commonest cause (' . number_format((int) $first['n']) . '): ' . $cause . '.');
    }

    return p202_flash('info', $text);
}

/**
 * What each conversions API type's forms show: the id that names where its
 * events go, where the token is found, and its choices.
 *
 * @return array{title: string, sub: string, name: string, id: array{0: string, 1: string, 2: string}, token: string, selects: array<string, array{0: string, 1: array<string, string>, 2: string}>, test_code: bool}
 */
function p202_destination_capi_spec(string $type): array
{
    $same = static fn (array $values): array => array_combine($values, $values);

    return match ($type) {
        MetaCapiDestination::TYPE => [
            'title' => 'Add Meta', 'sub' => 'Conversions API', 'name' => 'Meta pixel',
            'id' => ['pixel_id', 'Pixel ID', 'Events Manager › Data sources › your pixel: the number under its name.'],
            'token' => 'Events Manager › your pixel › Settings › Conversions API › Generate access token.',
            'selects' => [
                'event_name' => ['Event name', $same(MetaCapiDestination::EVENT_NAMES), 'The standard event the conversion goes as; Purchase matches a Meta Pixel purchase image of the same sale.'],
                'action_source' => ['Action source', ['' => 'Pick from my sales'] + $same(['website', ...array_values(array_diff(PayloadCheck::META_ACTION, ['website']))]),
                    'A website event needs the visitor\'s browser and the page, which only a sale a pixel in their browser reported has, with hashed user data on: Meta refuses every other sale as a website event. Pick from my sales chooses website only when hashed user data is on and nearly all of the last 30 days\' sales of the campaigns it sends came from such a pixel, else system_generated. The test fire says how many of your recent sales the saved settings would fail.'],
            ],
            'test_code' => true,
        ],
        TikTokEventsDestination::TYPE => [
            'title' => 'Add TikTok', 'sub' => 'Events API', 'name' => 'TikTok pixel',
            'id' => ['event_source_id', 'Pixel code', 'TikTok Events Manager › your web pixel: its code. For offline or CRM events, the event set id, with the event source under Advanced.'],
            'token' => 'TikTok Events Manager › your pixel or event set › Settings › Generate access token.',
            'selects' => [
                'event_name' => ['Event name', $same(['Purchase', ...array_values(array_diff(PayloadCheck::TIKTOK_STANDARD, ['Purchase']))]), 'The standard event the conversion goes as.'],
                'event_source' => ['Event source', $same(TikTokEventsDestination::EVENT_SOURCES), 'web sends to a pixel; offline and crm to an event set made for them.'],
            ],
            'test_code' => true,
        ],
        default => [
            'title' => 'Add LinkedIn', 'sub' => 'Conversions API', 'name' => 'LinkedIn conversion',
            'id' => ['conversion_rule_id', 'Conversion ID', 'Campaign Manager › Conversions › your conversion (method Conversions API): its id, digits.'],
            'token' => 'An OAuth token of your LinkedIn app with the rw_conversions scope.',
            'selects' => [],
            'test_code' => false,
        ],
    };
}

/**
 * The add form of one conversions API destination: name, id, access token
 * and hashed user data shown; event, test code and IP address under Advanced.
 *
 * @param array<string, mixed> $errors the form's own
 * @param array<string, mixed>|null $posted the form as it was refused, to show again
 */
function p202_destination_capi_form(string $type, array $errors, ?array $posted, string $self, string $token, string $privacy): string
{
    $spec = p202_destination_capi_spec($type);
    $action = 'create_' . $type;
    $prefix = 'capi_' . $type . '_';
    $value = static fn (string $key, string $default = ''): string => $posted !== null && is_string($posted[$key] ?? null) ? $posted[$key] : $default;
    [$idKey, $idLabel, $idHelp] = $spec['id'];
    $input = static function (string $name, string $key, string $label, string $type, string $shown, string $help, string $placeholder = '') use ($prefix, $errors): string {
        return '<div class="mb-3"><label class="form-label" for="' . $prefix . $name . '">' . p202_setup_e($label) . '</label>'
            . '<input type="' . $type . '" class="form-control' . p202_setup_invalid($errors, $key) . '" id="' . $prefix . $name . '" name="' . $name . '" value="' . p202_setup_e($shown) . '" placeholder="' . p202_setup_e($placeholder) . '">'
            . p202_setup_feedback($errors, $key)
            . ($help !== '' ? '<div class="form-text">' . p202_setup_e($help) . '</div>' : '') . '</div>';
    };
    $select = static function (string $name, string $key, string $label, array $choices, string $selected, string $help) use ($prefix, $errors): string {
        return '<div class="mb-3"><label class="form-label" for="' . $prefix . $name . '">' . p202_setup_e($label) . '</label>'
            . '<select class="form-select' . p202_setup_invalid($errors, $key) . '" id="' . $prefix . $name . '" name="' . $name . '">' . p202_setup_options($choices, $selected) . '</select>'
            . p202_setup_feedback($errors, $key)
            . ($help !== '' ? '<div class="form-text">' . p202_setup_e($help) . '</div>' : '') . '</div>';
    };
    $advancedKeys = ['settings.ip_address', 'settings.test_event_code', ...array_map(static fn (string $k): string => 'settings.' . $k, array_keys($spec['selects']))];
    ob_start(); ?>
        <form class="p202-panel mt-4" id="add-<?php echo p202_setup_e($type); ?>" method="post" action="<?php echo p202_setup_e($self); ?>#add-<?php echo p202_setup_e($type); ?>" autocomplete="off">
            <?php echo p202_setup_token_field($token); ?>
            <input type="hidden" name="action" value="<?php echo p202_setup_e($action); ?>">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title"><?php echo p202_setup_e($spec['title']); ?></h2>
                <span class="p202-panel__sub"><?php echo p202_setup_e($spec['sub']); ?></span>
            </div>
            <div class="p202-panel__body">
                <?php echo $input('name', 'name', 'Name', 'text', $value('name'), '', $spec['name']);
                echo $input($idKey, 'settings.' . $idKey, $idLabel, 'text', $value($idKey), $idHelp);
                echo $input('access_token', 'credentials.access_token', 'Access token', 'password', '', $spec['token'] . ' Stored encrypted, never shown again.'); ?>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="<?php echo $prefix; ?>send_user_data" name="send_user_data" value="1"<?php echo $value('send_user_data') === '1' ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="<?php echo $prefix; ?>send_user_data">Send hashed email and phone, the visitor's IP address<?php echo $type === LinkedInCapiDestination::TYPE ? '' : ' and browser'; ?></label>
                </div>
                <div class="form-text mb-3">Each event is checked before it goes; one the platform would reject fails unsent, with the reason in its log. <?php echo p202_setup_e(p202_destination_capi_privacy_sentence($privacy)); ?></div>
                <details class="p202-disclosure mb-3" data-p202-remember="setup-destinations-<?php echo p202_setup_e($type); ?>"<?php echo array_intersect_key($errors, array_flip($advancedKeys)) !== [] ? ' open' : ''; ?>>
                    <summary>Advanced <span class="p202-disclosure__hint"><?php echo $spec['test_code'] ? 'event, test event code, ' : ''; ?>how much of the IP address goes</span></summary>
                    <div class="p202-disclosure__body">
                        <?php foreach ($spec['selects'] as $key => [$label, $choices, $help]) {
                            echo $select($key, 'settings.' . $key, $label, $choices, $value($key, (string) array_key_first($choices)), $help);
                        }
                        if ($spec['test_code']) {
                            echo $input('test_event_code', 'settings.test_event_code', 'Test event code', 'text', $value('test_event_code'), 'From the test events tool. Only the test fire goes under it, kept out of your reports; real sales always go as real events.');
                        }
                        echo $select('ip_address', 'settings.ip_address', 'Visitor\'s IP address', p202_destination_ip_choices(), $value('ip_address', VisitorIp::FULL), 'Sent only with hashed user data on. Network only cuts it before it leaves this server; a network names no visitor, so it never counts as the identifier a platform requires.'); ?>
                    </div>
                </details>
                <div class="p202-form-actions">
                    <button type="submit" class="btn btn-primary">Add destination</button>
                </div>
            </div>
        </form>
    <?php return (string) ob_get_clean();
}

/**
 * Check a payload: a conversions API request body someone sends themselves,
 * read by PayloadCheck. Reads only; nothing is stored or sent.
 *
 * @param array<string, mixed>|null $report PayloadCheck::report()'s answer
 * @param array<string, mixed> $errors
 */
function p202_destination_payload_panel(?array $report, string $payload, array $errors, string $self, string $token): string
{
    $kind = ['rejected' => 'bad', 'warnings' => 'warn', 'ok' => 'ok'];
    ob_start(); ?>
        <form class="p202-panel mt-4" id="check-payload" method="post" action="<?php echo p202_setup_e($self); ?>#check-payload" autocomplete="off">
            <?php echo p202_setup_token_field($token); ?>
            <input type="hidden" name="action" value="payload_check">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title">Check a payload</h2>
                <span class="p202-panel__sub">Meta, TikTok, Google, LinkedIn</span>
            </div>
            <div class="p202-panel__body">
                <div class="mb-3">
                    <label class="form-label" for="payload_check_payload">Request body</label>
                    <textarea class="form-control font-monospace<?php echo p202_setup_invalid($errors, 'payload'); ?>" id="payload_check_payload" name="payload" rows="6" placeholder="{&quot;data&quot;: [{&quot;event_name&quot;: &quot;Purchase&quot;, …}]}"><?php echo p202_setup_e($payload); ?></textarea>
                    <?php echo p202_setup_feedback($errors, 'payload'); ?>
                    <div class="form-text">The body you send a conversions API yourself, or the curl command. It is read here and kept nowhere; nothing goes to the platform.</div>
                </div>
                <?php if ($report !== null) {
                    echo p202_flash($kind[$report['verdict']] ?? 'info', (string) $report['message']); ?>
                <?php if ($report['findings'] !== []) { ?>
                <ul class="mb-3">
                    <?php foreach ($report['findings'] as $finding) { ?>
                    <li><strong><?php echo $finding['severity'] === 'bad' ? 'Rejected' : 'Warning'; ?></strong> <code><?php echo p202_setup_e($finding['where']); ?></code> <?php echo p202_setup_e($finding['message']); ?></li>
                    <?php } ?>
                </ul>
                <?php } ?>
                <?php } ?>
                <div class="p202-form-actions">
                    <button type="submit" class="btn btn-secondary">Check</button>
                </div>
            </div>
        </form>
    <?php return (string) ob_get_clean();
}

/**
 * Which clean-up gives this hash: HashMatch on an email or phone number.
 * Reads only; nothing is stored or sent.
 *
 * @param array<string, mixed>|null $match HashMatch::match()'s answer
 * @param array<string, mixed>|null $posted
 * @param array<string, mixed> $errors
 */
function p202_destination_hash_panel(?array $match, ?array $posted, array $errors, string $self, string $token): string
{
    $value = static fn (string $key): string => $posted !== null && is_string($posted[$key] ?? null) ? $posted[$key] : '';
    ob_start(); ?>
        <form class="p202-panel mt-4" id="hash-match" method="post" action="<?php echo p202_setup_e($self); ?>#hash-match" autocomplete="off">
            <?php echo p202_setup_token_field($token); ?>
            <input type="hidden" name="action" value="hash_match">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title">Which clean-up gives this hash</h2>
            </div>
            <div class="p202-panel__body">
                <div class="mb-3">
                    <label class="form-label" for="hash_match_value">Email or phone number</label>
                    <input type="text" class="form-control<?php echo p202_setup_invalid($errors, 'value'); ?>" id="hash_match_value" name="value" value="<?php echo p202_setup_e($value('value')); ?>">
                    <?php echo p202_setup_feedback($errors, 'value'); ?>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="hash_match_hash">SHA-256 hash</label>
                    <input type="text" class="form-control font-monospace<?php echo p202_setup_invalid($errors, 'hash'); ?>" id="hash_match_hash" name="hash" value="<?php echo p202_setup_e($value('hash')); ?>">
                    <?php echo p202_setup_feedback($errors, 'hash'); ?>
                    <div class="form-text">Leave it empty to list each platform's version and its hash.</div>
                </div>
                <details class="p202-disclosure mb-3" data-p202-remember="setup-destinations-hash-match"<?php echo isset($errors['calling_code']) ? ' open' : ''; ?>>
                    <summary>Advanced <span class="p202-disclosure__hint">calling code for a phone number written without one</span></summary>
                    <div class="p202-disclosure__body">
                        <div class="mb-3">
                            <label class="form-label" for="hash_match_calling_code">Calling code</label>
                            <input type="text" class="form-control<?php echo p202_setup_invalid($errors, 'calling_code'); ?>" id="hash_match_calling_code" name="calling_code" value="<?php echo p202_setup_e($value('calling_code')); ?>" placeholder="1">
                            <?php echo p202_setup_feedback($errors, 'calling_code'); ?>
                        </div>
                    </div>
                </details>
                <?php if ($match !== null) {
                    if ($match['message'] !== '') {
                        echo p202_flash(['match' => 'ok', 'no_cleanup' => 'warn', 'no_match' => 'bad', 'not_a_hash' => 'bad', 'unreadable' => 'bad'][$match['verdict']] ?? 'info', (string) $match['message']);
                    }
                    if ($match['candidates'] !== []) { ?>
                <div class="p202-table-wrap mb-3">
                    <table class="table p202-table">
                        <thead><tr><th>Used by</th><th>Cleaned up</th><th>SHA-256</th></tr></thead>
                        <tbody>
                            <?php foreach ($match['candidates'] as $row) { ?>
                            <tr><td><?php echo p202_setup_e($row['used_by']) . ($row['match'] ? ' (yours)' : ''); ?></td><td><code><?php echo p202_setup_e($row['value']); ?></code></td><td><code><?php echo p202_setup_e($row['sha256']); ?></code></td></tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
                    <?php }
                } ?>
                <div class="form-text mb-3">Read here and kept nowhere; nothing goes to a platform.</div>
                <div class="p202-form-actions">
                    <button type="submit" class="btn btn-secondary">Compare</button>
                </div>
            </div>
        </form>
    <?php return (string) ob_get_clean();
}

/**
 * The account's traffic source accounts, id to "network › account", for
 * ChatGPT Ads' scope source.
 *
 * @return array<int, string>
 */
function p202_destination_traffic_sources(\Prosper202\Database\Connection $conn, int $userId): array
{
    $stmt = $conn->prepareRead('SELECT a.ppc_account_id, a.ppc_account_name, n.ppc_network_name FROM 202_ppc_accounts AS a
        LEFT JOIN 202_ppc_networks AS n ON n.ppc_network_id = a.ppc_network_id AND n.user_id = a.user_id
        WHERE a.user_id = ? AND a.ppc_account_deleted = 0 ORDER BY n.ppc_network_name, a.ppc_account_name LIMIT 1000');
    $conn->bind($stmt, 'i', [$userId]);
    $out = [];
    foreach ($conn->fetchAll($stmt) as $row) {
        $out[(int) $row['ppc_account_id']] = trim((string) ($row['ppc_network_name'] ?? '') . ' › ' . (string) $row['ppc_account_name'], ' ›');
    }

    return $out;
}

/** The note under a destination whose sends the privacy setting holds back; '' when it holds none it would otherwise send. */
function p202_destination_privacy_note(string $setting, array $settings, string $base, bool $takesConsent = true): string
{
    if ($setting === 'all') {
        $text = 'Nothing is sent: your privacy setting (' . p202_destination_privacy_name($setting) . ') holds back every visitor.';
    } elseif (!$takesConsent) {
        $text = 'Visitors who may be in the EEA, the UK or Switzerland are withheld: this platform has no field that states their'
            . ' consent to measurement.';
    } elseif ($setting !== 'disabled' && p202_destination_consent_granted($settings)) {
        $text = 'Both consent signals are Granted, but visitors who may be in the EEA or UK are still withheld: your privacy setting ('
            . p202_destination_privacy_name($setting) . ') holds them back. They are sent only with the setting Disabled and their own recorded yes.';
    } else {
        return '';
    }

    return '<div class="alert alert-warning p202-flash" role="status"><i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body">'
        . p202_setup_e($text) . ' Change it in ' . p202_destination_privacy_link($base) . '.</div></div>';
}

/** About how long the cron job takes to send $n rows. */
function p202_destination_send_time(int $n): string
{
    $minutes = (int) ceil($n / DestinationQueue::SENT_A_MINUTE);

    return $minutes < 90 ? 'about ' . $minutes . ($minutes === 1 ? ' minute' : ' minutes') : 'about ' . round($minutes / 60, 1) . ' hours';
}

/** How many conversions a destination still has to send, and how long that takes. */
function p202_destination_waiting_sentence(int $waiting): string
{
    return number_format($waiting) . ' still to send: ' . p202_destination_send_time($waiting) . ' at the cron job\'s rate (about '
        . DestinationQueue::SENT_A_MINUTE . ' a minute, shared with your other destinations), longer for a Google Ads click under 6 hours old.'
        . ' Reload the page to see the counts move.';
}

/**
 * The last 7 days of a destination's conversions by status, why the failed
 * and withheld ones were, and the buttons that send them again.
 *
 * @param array<string, mixed> $d
 * @param array{counts: array<string, int>, reasons: list<array{status: string, reason: string, n: int}>, resendable: array<string, int>} $health
 */
function p202_destination_health(array $d, array $health, string $self, string $token, bool $canSeeLog): string
{
    $id = (int) $d['destination_id'];
    $labels = ['sent' => ['sent', ' p202-pill--good'], 'pending' => ['waiting', ''], 'failed' => ['failed', ' p202-pill--bad'], 'withheld' => ['withheld', ' p202-pill--warn'], 'cancelled' => ['cancelled', '']];
    $log = p202_setup_e($self) . '?log=' . $id;
    ob_start(); ?>
    <div class="form-text mb-2">Last 7 days:
        <?php echo array_sum($health['counts']) === 0 ? 'no conversions queued for it.' : ''; ?>
        <?php foreach ($labels as $status => [$label, $class]) {
            $n = $health['counts'][$status] ?? 0;
            if ($n === 0) {
                continue;
            }
            $pill = '<span class="p202-pill' . $class . '">' . number_format($n) . ' ' . $label . '</span>';
            echo $canSeeLog ? '<a href="' . $log . '&amp;status=' . $status . '">' . $pill . '</a> ' : $pill . ' ';
        } ?>
        <?php echo $canSeeLog ? '· <a href="' . $log . '">full log</a>' : ''; ?>
    </div>
    <?php if (($health['waiting'] ?? 0) > 0) { ?>
    <div class="form-text mb-2"><?php echo p202_setup_e(p202_destination_waiting_sentence((int) $health['waiting'])); ?></div>
    <?php } ?>
    <?php foreach ($health['reasons'] as $reason) { ?>
    <div class="form-text"><?php echo number_format($reason['n']) . ' ' . p202_setup_e($reason['status']); ?>: <?php echo p202_setup_e($reason['reason'] !== '' ? (string) preg_replace('/\A(withheld|not sent): /', '', $reason['reason']) : 'no reason recorded'); ?></div>
    <?php } ?>
    <div class="d-flex flex-wrap gap-2 align-items-center mt-2 mb-3">
        <?php foreach (['failed' => 'Fix the cause first (the reason above), then send them again with all their tries.', 'withheld' => 'They are checked again: one still held back is withheld again.'] as $status => $title) {
            $n = $health['resendable'][$status] ?? 0;
            if ($n === 0) {
                continue;
            } ?>
        <form method="post" action="<?php echo p202_setup_e($self); ?>#d<?php echo $id; ?>" data-p202-confirm="Send the <?php echo number_format($n) . ' ' . $status; ?> conversions of the last <?php echo DestinationQueue::RESEND_DAYS; ?> days again?">
            <?php echo p202_setup_token_field($token); ?>
            <input type="hidden" name="action" value="resend_all"><input type="hidden" name="destination_id" value="<?php echo $id; ?>"><input type="hidden" name="status" value="<?php echo $status; ?>">
            <button type="submit" class="btn btn-sm btn-outline-secondary" title="<?php echo p202_setup_e($title); ?>">Send the <?php echo number_format($n) . ' ' . $status; ?> again</button>
        </form>
        <?php } ?>
        <form method="post" action="<?php echo p202_setup_e($self); ?>#d<?php echo $id; ?>" class="d-flex gap-2 align-items-center">
            <?php echo p202_setup_token_field($token); ?>
            <input type="hidden" name="action" value="backfill"><input type="hidden" name="destination_id" value="<?php echo $id; ?>">
            <label class="form-text mt-0" for="backfill<?php echo $id; ?>">Send earlier conversions, from the last</label>
            <select class="form-select form-select-sm w-auto" id="backfill<?php echo $id; ?>" name="days">
                <?php foreach ([1, 3, 7, 30, 90] as $days) {
                    if ($days <= (DestinationStore::builtInTypes()[(string) $d['type']] ?? null)?->backfillDays() ?? 0) {
                        echo '<option value="' . $days . '">' . $days . ($days === 1 ? ' day' : ' days') . '</option>';
                    }
                } ?>
            </select>
            <button type="submit" class="btn btn-sm btn-outline-secondary">Send</button>
        </form>
    </div>
    <?php return (string) ob_get_clean();
}

/**
 * A destination's edit form, closed until asked for or refused.
 *
 * @param array<string, mixed> $d as DestinationStore::get() shapes it
 * @param array<int, string> $campaigns the account's live campaigns, id to label
 * @param array<string, mixed>|null $posted the refused edit of this destination, to show again
 * @param array<string, mixed> $errors its errors
 */
function p202_destination_edit(array $d, array $campaigns, ?array $posted, array $errors, string $self, string $token, string $privacy, string $base, array $trafficSources = []): string
{
    $id = (int) $d['destination_id'];
    $isAds = $d['type'] === GoogleAdsDestination::TYPE;
    $isOai = $d['type'] === OpenAiAdsDestination::TYPE;
    $isCapi = in_array($d['type'], [MetaCapiDestination::TYPE, TikTokEventsDestination::TYPE, LinkedInCapiDestination::TYPE], true);
    $settings = (array) $d['settings'];
    $consent = (array) ($settings['consent'] ?? []);
    $text = static fn (string $key, string $stored): string => p202_setup_e($posted === null ? $stored : (is_string($posted[$key] ?? null) ? $posted[$key] : ''));
    $stored = static fn (string $key): string => is_scalar($settings[$key] ?? null) ? (string) $settings[$key] : '';
    $choice = static fn (string $key, string $storedValue): string => $posted === null ? $storedValue : (is_string($posted[$key] ?? null) ? $posted[$key] : '');
    $selectedCampaigns = array_map('strval', $posted === null ? (array) ($settings['campaign_ids'] ?? []) : array_filter((array) ($posted['campaign_ids'] ?? []), 'is_string'));
    $every = $posted === null ? ($settings['campaign_ids'] ?? null) === [] : ($posted['all_campaigns'] ?? '') === '1';
    $checked = static fn (bool $on): string => $on ? ' checked' : '';
    // A stored campaign that is gone is still offered, selected (CLAUDE.md #4): saving says to take it out.
    $offered = $campaigns;
    foreach ($selectedCampaigns as $one) {
        $offered[(int) $one] ??= 'Campaign ' . $one . ' (deleted)';
    }
    if ($isAds || $isOai) {
        [$mapKey, $firstName, $secondName] = $isAds ? ['campaign_conversion_actions', 'cca_campaign', 'cca_action'] : ['event_types', 'et_campaign', 'et_type'];
        $rows = $posted === null
            ? array_map(static fn ($campaign, $action): array => [(string) $campaign, (string) $action], array_keys((array) ($settings[$mapKey] ?? [])), array_values((array) ($settings[$mapKey] ?? [])))
            : array_map(null, array_map('strval', array_filter((array) ($posted[$firstName] ?? []), 'is_string')), array_map('strval', array_filter((array) ($posted[$secondName] ?? []), 'is_string')));
    } else {
        $rows = $posted === null
            ? array_map(static fn ($name, $field): array => [(string) $name, (string) $field], array_keys((array) ($settings['params'] ?? [])), array_values((array) ($settings['params'] ?? [])))
            : array_map(null, array_map('strval', array_filter((array) ($posted['param_name'] ?? []), 'is_string')), array_map('strval', array_filter((array) ($posted['param_field'] ?? []), 'is_string')));
    }
    $rows = array_values(array_filter($rows, static fn ($row): bool => is_array($row) && is_string($row[0] ?? null) && is_string($row[1] ?? null) && $row[0] . $row[1] !== ''));
    for ($i = 0; $i < DestinationForm::BLANK_ROWS; $i++) {
        $rows[] = ['', ''];
    }
    $field = static function (string $name, string $key, string $label, string $value, string $help = '', string $type = 'text', string $placeholder = '') use ($id, $errors): string {
        return '<div class="mb-3"><label class="form-label" for="e' . $id . '_' . $name . '">' . p202_setup_e($label) . '</label>'
            . '<input type="' . $type . '" class="form-control' . p202_setup_invalid($errors, $key) . '" id="e' . $id . '_' . $name . '" name="' . $name . '" value="' . $value . '" placeholder="' . p202_setup_e($placeholder) . '">'
            . p202_setup_feedback($errors, $key)
            . ($help !== '' ? '<div class="form-text">' . p202_setup_e($help) . '</div>' : '') . '</div>';
    };
    $shown = ['name', 'settings.measurement_id', 'settings.event_name', 'settings.client_id_source', 'settings.user_id_source', 'settings.params', 'credentials.api_secret',
        'settings.google_api', 'settings.customer_id', 'settings.login_customer_id', 'settings.conversion_action', 'settings.campaign_conversion_actions', 'credentials.developer_token',
        'credentials.oauth_client_id', 'credentials.oauth_client_secret', 'settings.campaign_ids', 'settings.consent.ad_user_data', 'settings.consent.ad_personalization',
        'settings.pixel_id', 'settings.event_type', 'settings.custom_event_name', 'settings.event_types', 'settings.scope', 'settings.ppc_account_id', 'credentials.conversions_api_key',
        'settings.event_source_id', 'settings.event_source', 'settings.action_source', 'settings.test_event_code', 'settings.conversion_rule_id', 'settings.ip_address', 'settings.' . RefundRate::SETTING, 'credentials.access_token'];
    $oaiTypes = array_keys(OpenAiAdsDestination::EVENT_TYPES);
    $keep = 'Leave blank to keep the stored one.';
    ob_start(); ?>
    <details class="p202-disclosure mb-3" id="edit<?php echo $id; ?>"<?php echo $posted !== null ? ' open' : ''; ?>>
        <summary>Edit <span class="p202-disclosure__hint">name, settings, campaigns, credentials</span></summary>
        <div class="p202-disclosure__body">
            <form method="post" action="<?php echo p202_setup_e($self); ?>#d<?php echo $id; ?>" autocomplete="off">
                <?php echo p202_setup_token_field($token); ?>
                <input type="hidden" name="action" value="update"><input type="hidden" name="destination_id" value="<?php echo $id; ?>">
                <?php echo p202_setup_error_flashes($errors, $shown); ?>
                <?php echo $field('name', 'name', 'Name', $text('name', (string) $d['name'])); ?>
                <?php if ($isOai) {
                    echo $field('pixel_id', 'settings.pixel_id', 'Pixel ID', $text('pixel_id', $stored('pixel_id')), 'Ads Manager › Conversions › your web pixel.');
                    echo $field('conversions_api_key', 'credentials.conversions_api_key', 'Conversions API key', '', $keep . ' Stored encrypted, never shown.', 'password'); ?>
                <div class="row g-3 mb-3">
                    <div class="col-12 col-sm-6">
                        <label class="form-label" for="e<?php echo $id; ?>_event_type">Event type</label>
                        <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.event_type'); ?>" id="e<?php echo $id; ?>_event_type" name="event_type">
                            <?php echo p202_setup_options(array_combine($oaiTypes, $oaiTypes), $choice('event_type', $stored('event_type') ?: 'order_created')); ?>
                        </select>
                        <?php echo p202_setup_feedback($errors, 'settings.event_type'); ?>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label" for="e<?php echo $id; ?>_scope">Which conversions</label>
                        <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.scope'); ?>" id="e<?php echo $id; ?>_scope" name="scope">
                            <?php echo p202_setup_options(array_combine(OpenAiAdsDestination::SCOPES, array_map('p202_destination_openai_scope', OpenAiAdsDestination::SCOPES)), $choice('scope', $stored('scope') ?: 'oppref')); ?>
                        </select>
                        <?php echo p202_setup_feedback($errors, 'settings.scope'); ?>
                    </div>
                </div>
                <?php echo $field('custom_event_name', 'settings.custom_event_name', 'Custom event name', $text('custom_event_name', $stored('custom_event_name')), 'Only with the event type custom.'); ?>
                <div class="mb-3">
                    <label class="form-label" for="e<?php echo $id; ?>_ppc_account_id">Traffic source account</label>
                    <?php $sources = $trafficSources;
                    if ($stored('ppc_account_id') !== '') {
                        $sources[(int) $stored('ppc_account_id')] ??= 'Account ' . $stored('ppc_account_id') . ' (deleted)';
                    } ?>
                    <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.ppc_account_id'); ?>" id="e<?php echo $id; ?>_ppc_account_id" name="ppc_account_id">
                        <?php echo p202_setup_options($sources, $choice('ppc_account_id', $stored('ppc_account_id')), 'Only with one traffic source…'); ?>
                    </select>
                    <?php echo p202_setup_feedback($errors, 'settings.ppc_account_id'); ?>
                </div>
                <?php echo p202_destination_strategy_fields($id, $settings, $posted, $errors); ?>
                <?php } elseif ($isCapi) {
                    $spec = p202_destination_capi_spec((string) $d['type']);
                    [$idKey, $idLabel, $idHelp] = $spec['id'];
                    echo $field($idKey, 'settings.' . $idKey, $idLabel, $text($idKey, $stored($idKey)), $idHelp);
                    echo $field('access_token', 'credentials.access_token', 'Access token', '', $keep . ' Stored encrypted, never shown.', 'password');
                    foreach ($spec['selects'] as $key => [$label, $choices, $help]) {
                        $current = $stored($key) !== '' ? $stored($key) : (string) array_key_first($choices);
                        // A stored value the form no longer lists is still offered, selected (CLAUDE.md #4).
                        $choices[$current] ??= $current; ?>
                <div class="mb-3">
                    <label class="form-label" for="e<?php echo $id . '_' . $key; ?>"><?php echo p202_setup_e($label); ?></label>
                    <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.' . $key); ?>" id="e<?php echo $id . '_' . $key; ?>" name="<?php echo $key; ?>">
                        <?php echo p202_setup_options($choices, $choice($key, $current)); ?>
                    </select>
                    <?php echo p202_setup_feedback($errors, 'settings.' . $key); ?>
                    <div class="form-text"><?php echo p202_setup_e($help); ?></div>
                </div>
                    <?php }
                    if ($spec['test_code']) {
                        echo $field('test_event_code', 'settings.test_event_code', 'Test event code', $text('test_event_code', $stored('test_event_code')), 'Only the test fire goes under it, kept out of your reports; real sales always go as real events.');
                    }
                } elseif ($isAds) {
                    $googleApi = $stored('google_api') ?: GoogleDataManager::GOOGLE_ADS;
                    // A stored value the form does not list is still offered, selected (CLAUDE.md #4).
                    $googleApis = p202_destination_google_apis() + [$googleApi => $googleApi]; ?>
                <div class="mb-3">
                    <label class="form-label" for="e<?php echo $id; ?>_google_api">Send through</label>
                    <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.google_api'); ?>" id="e<?php echo $id; ?>_google_api" name="google_api">
                        <?php echo p202_setup_options($googleApis, $choice('google_api', $googleApi)); ?>
                    </select>
                    <?php echo p202_setup_feedback($errors, 'settings.google_api'); ?>
                    <div class="form-text"><?php echo p202_setup_e(p202_destination_google_api_help()); ?> After switching to the Data Manager API, press Connect Google Ads again: it needs a permission of its own, and conversions wait until it is given.</div>
                </div>
                    <?php echo $field('customer_id', 'settings.customer_id', 'Customer ID', $text('customer_id', $stored('customer_id')), 'The Google Ads account the conversions go to.', 'text', '123-456-7890');
                    echo $field('login_customer_id', 'settings.login_customer_id', 'Manager account ID (optional)', $text('login_customer_id', $stored('login_customer_id')), 'Only when your access to that account is through a manager account.');
                    echo $field('conversion_action', 'settings.conversion_action', 'Conversion action ID', $text('conversion_action', $stored('conversion_action')), 'Goals › Conversions › your action: the number after ctId= in its address.');
                } else {
                    echo $field('measurement_id', 'settings.measurement_id', 'Measurement ID', $text('measurement_id', $stored('measurement_id')), '', 'text', 'G-XXXXXXXXXX');
                    echo $field('api_secret', 'credentials.api_secret', 'API secret', '', $keep . ' Stored encrypted, never shown.', 'password');
                    echo $field('event_name', 'settings.event_name', 'Event name', $text('event_name', $stored('event_name')));
                } ?>
                <?php if (!$isAds && !$isOai && !$isCapi) { ?>
                <div class="row g-3 mb-3">
                    <div class="col-12 col-sm-6">
                        <label class="form-label" for="e<?php echo $id; ?>_client_id_source">GA client id</label>
                        <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.client_id_source'); ?>" id="e<?php echo $id; ?>_client_id_source" name="client_id_source">
                            <?php echo p202_setup_options(['click' => 'Made from the click', 'c1' => 'In c1', 'c2' => 'In c2', 'c3' => 'In c3', 'c4' => 'In c4'], $choice('client_id_source', $stored('client_id_source') ?: 'click')); ?>
                        </select>
                        <?php echo p202_setup_feedback($errors, 'settings.client_id_source'); ?>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label" for="e<?php echo $id; ?>_user_id_source">GA user id</label>
                        <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.user_id_source'); ?>" id="e<?php echo $id; ?>_user_id_source" name="user_id_source">
                            <?php echo p202_setup_options(['none' => 'Not sent', 'customer' => 'The customer (p202c.<customer id>)'], $choice('user_id_source', $stored('user_id_source') ?: 'none')); ?>
                        </select>
                        <?php echo p202_setup_feedback($errors, 'settings.user_id_source'); ?>
                    </div>
                </div>
                <?php } ?>
                <?php if (!$isCapi) { ?>
                <div class="mb-3">
                    <span class="form-label d-block"><?php echo $isAds ? 'Conversion action per campaign' : ($isOai ? 'Event type per campaign' : 'Event parameters'); ?></span>
                    <?php foreach ($rows as $n => [$first, $second]) { ?>
                    <div class="row g-2 mb-2">
                        <?php if ($isAds || $isOai) {
                            $rowCampaigns = $campaigns;
                            if ($first !== '') {
                                $rowCampaigns[(int) $first] ??= 'Campaign ' . $first . ' (deleted)';
                            } ?>
                        <div class="col-7">
                            <select class="form-select" name="<?php echo $isOai ? 'et_campaign[]' : 'cca_campaign[]'; ?>" aria-label="Campaign <?php echo $n + 1; ?>">
                                <?php echo p202_setup_options($rowCampaigns, $first, 'Campaign…'); ?>
                            </select>
                        </div>
                        <?php if ($isOai) { ?>
                        <div class="col-5">
                            <select class="form-select" name="et_type[]" aria-label="Event type <?php echo $n + 1; ?>">
                                <?php echo p202_setup_options(array_combine(array_diff($oaiTypes, ['custom']), array_diff($oaiTypes, ['custom'])), $second, 'Not set'); ?>
                            </select>
                        </div>
                        <?php } else { ?>
                        <div class="col-5"><input type="text" class="form-control" name="cca_action[]" value="<?php echo p202_setup_e($second); ?>" placeholder="Conversion action ID" aria-label="Conversion action <?php echo $n + 1; ?>"></div>
                        <?php } ?>
                        <?php } else { ?>
                        <div class="col-6"><input type="text" class="form-control" name="param_name[]" value="<?php echo p202_setup_e($first); ?>" placeholder="Parameter name" aria-label="Parameter name <?php echo $n + 1; ?>"></div>
                        <div class="col-6">
                            <select class="form-select" name="param_field[]" aria-label="Click field <?php echo $n + 1; ?>">
                                <?php echo p202_setup_options(array_combine(Ga4Destination::PARAM_FIELDS, Ga4Destination::PARAM_FIELDS), $second, 'Not sent'); ?>
                            </select>
                        </div>
                        <?php } ?>
                    </div>
                    <?php } ?>
                    <?php echo p202_setup_feedback($errors, $isAds ? 'settings.campaign_conversion_actions' : ($isOai ? 'settings.event_types' : 'settings.params')); ?>
                    <div class="form-text"><?php echo $isOai
                        ? 'A campaign listed here is sent as its own event type; every other campaign uses the type above. Set a row to Not set to remove it. Save to get more rows.'
                        : ($isAds
                        ? 'A campaign listed here uploads to its own action; every other campaign uses the action above. Clear a row\'s action to remove it. Save to get more rows.'
                        : 'Each parameter is sent with the click field you pick (value, currency and transaction_id are always sent). A value that looks like an email address or a phone number is left out, since Google Analytics takes neither; the log names the parameter. Set a row to Not sent to remove it. Save to get more rows.'); ?></div>
                </div>
                <?php } ?>
                <div class="mb-3">
                    <span class="form-label d-block">Campaigns</span>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="e<?php echo $id; ?>_all_campaigns" name="all_campaigns" value="1"<?php echo $checked($every); ?>>
                        <label class="form-check-label" for="e<?php echo $id; ?>_all_campaigns">Every campaign</label>
                    </div>
                    <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.campaign_ids'); ?>" name="campaign_ids[]" multiple size="<?php echo max(2, min(8, count($offered))); ?>" aria-label="Only these campaigns">
                        <?php foreach ($offered as $campaignId => $label) {
                            echo '<option value="' . (int) $campaignId . '"' . (in_array((string) $campaignId, $selectedCampaigns, true) ? ' selected' : '') . '>' . p202_setup_e($label) . '</option>';
                        } ?>
                    </select>
                    <?php echo p202_setup_feedback($errors, 'settings.campaign_ids'); ?>
                    <div class="form-text">To send only some campaigns' conversions, untick Every campaign and select them (Ctrl or ⌘ click for several).</div>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="e<?php echo $id; ?>_send_user_data" name="send_user_data" value="1"<?php echo $checked($posted === null ? !empty($settings['send_user_data']) : ($posted['send_user_data'] ?? '') === '1'); ?>>
                    <label class="form-check-label" for="e<?php echo $id; ?>_send_user_data">Send hashed email and phone<?php echo $isOai ? ', and the visitor\'s IP address' : ($isCapi ? ', the visitor\'s IP address' . ($d['type'] === LinkedInCapiDestination::TYPE ? '' : ' and browser') : ''); ?></label>
                </div>
                <?php if ($isOai || $isCapi) {
                    $ip = VisitorIp::setting($settings); ?>
                <div class="mb-3">
                    <label class="form-label" for="e<?php echo $id; ?>_ip_address">Visitor's IP address</label>
                    <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.ip_address'); ?>" id="e<?php echo $id; ?>_ip_address" name="ip_address">
                        <?php echo p202_setup_options(p202_destination_ip_choices(), $choice('ip_address', $ip)); ?>
                    </select>
                    <?php echo p202_setup_feedback($errors, 'settings.ip_address'); ?>
                    <div class="form-text">Sent only with hashed user data on. Network only cuts it before it leaves this server; a network names no visitor, so it never counts as the identifier a platform requires.</div>
                </div>
                    <?php
                    $rate = $settings[RefundRate::SETTING] ?? null;
                    echo $field(
                        'refund_rate_percent',
                        'settings.' . RefundRate::SETTING,
                        'Expected refunds (%)',
                        $text('refund_rate_percent', is_int($rate) || is_float($rate) ? DestinationForm::refundPercent($rate) : ''),
                        'This platform takes no refund back, so each sale goes at its value less this share, and a sale refunded in full before it goes is not sent. Blank learns it from your own refunds, and uses none until they predict better than none.',
                        'text',
                        'Learned from your refunds'
                    );
                } ?>
                <?php if (!$isOai && !$isCapi) { ?>
                <div class="row g-3 mb-2">
                    <?php foreach (['ad_user_data' => 'Ad User Data', 'ad_personalization' => 'Ad Personalization'] as $key => $label) { ?>
                    <div class="col-12 col-sm-6">
                        <label class="form-label" for="e<?php echo $id . '_' . $key; ?>"><?php echo $label; ?> consent</label>
                        <select class="form-select<?php echo p202_setup_invalid($errors, 'settings.consent.' . $key); ?>" id="e<?php echo $id . '_' . $key; ?>" name="<?php echo $key; ?>">
                            <?php echo p202_setup_options(['' => 'Not stated', 'granted' => 'Granted', 'denied' => 'Denied'], $choice($key, is_string($consent[$key] ?? null) ? $consent[$key] : '')); ?>
                        </select>
                        <?php echo p202_setup_feedback($errors, 'settings.consent.' . $key); ?>
                    </div>
                    <?php } ?>
                </div>
                <?php } ?>
                <div class="form-text mb-3"><?php echo p202_setup_e($isOai ? p202_destination_openai_privacy_sentence('') : ($isCapi ? p202_destination_capi_privacy_sentence('') : $privacy)); ?> Change it in <?php echo p202_destination_privacy_link($base); ?>.</div>
                <?php if ($isAds) {
                    echo $field('developer_token', 'credentials.developer_token', 'Developer token (optional)', '', $keep . ' Google no longer asks for one.', 'password');
                    echo $field('oauth_client_id', 'credentials.oauth_client_id', 'OAuth client ID', '', $keep . ' A different client needs Connect Google Ads again.');
                    echo $field('oauth_client_secret', 'credentials.oauth_client_secret', 'OAuth client secret', '', $keep, 'password');
                } ?>
                <div class="p202-form-actions">
                    <button type="submit" class="btn btn-primary">Save changes</button>
                </div>
                <div class="form-text">Saving makes the conversions waiting for this destination due at once.</div>
            </form>
        </div>
    </details>
    <?php return (string) ob_get_clean();
}

/**
 * The ChatGPT Ads optimization strategy's fields in a destination's edit
 * form: the stored strategy (or the defaults), or what was posted when the
 * save was refused.
 *
 * @param array<string, mixed> $settings
 * @param array<string, mixed>|null $posted
 * @param array<string, string> $errors
 */
function p202_destination_strategy_fields(int $id, array $settings, ?array $posted, array $errors): string
{
    $stored = array_merge(StrategySettings::defaults(), is_array($settings['optimize'] ?? null) ? $settings['optimize'] : []);
    $shown = static function (string $key) use ($stored, $posted): string {
        if ($posted !== null) {
            return is_string($posted['opt_' . $key] ?? null) ? $posted['opt_' . $key] : '';
        }
        $v = $stored[$key] ?? null;

        return is_bool($v) ? ($v ? '1' : '') : (is_scalar($v) ? (string) $v : '');
    };
    $on = static fn (string $key): string => $shown($key) === '1' ? ' checked' : '';
    $input = static function (string $key, string $label, string $help, string $placeholder = '') use ($id, $errors, $shown): string {
        $name = 'opt_' . $key;

        return '<div class="col-12 col-sm-6"><label class="form-label" for="e' . $id . '_' . $name . '">' . p202_setup_e($label) . '</label>'
            . '<input type="text" inputmode="decimal" class="form-control' . p202_setup_invalid($errors, 'settings.optimize.' . $key) . '" id="e' . $id . '_' . $name . '" name="' . $name . '" value="' . p202_setup_e($shown($key)) . '" placeholder="' . p202_setup_e($placeholder) . '">'
            . p202_setup_feedback($errors, 'settings.optimize.' . $key)
            . '<div class="form-text">' . p202_setup_e($help) . '</div></div>';
    };
    $select = static function (string $key, string $label, array $choices) use ($id, $shown): string {
        $current = $shown($key);
        // A stored value the form does not list is still offered, selected (CLAUDE.md #4).
        $choices[$current] ??= $current;

        return '<div class="col-12 col-sm-6"><label class="form-label" for="e' . $id . '_opt_' . $key . '">' . p202_setup_e($label) . '</label>'
            . '<select class="form-select" id="e' . $id . '_opt_' . $key . '" name="opt_' . $key . '">' . p202_setup_options($choices, $current) . '</select></div>';
    };
    ob_start(); ?>
                <div class="mb-3">
                    <input type="hidden" name="opt_present" value="1">
                    <span class="form-label d-block">Optimization strategy</span>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="e<?php echo $id; ?>_opt_enabled" name="opt_enabled" value="1"<?php echo $on('enabled'); ?>>
                        <label class="form-check-label" for="e<?php echo $id; ?>_opt_enabled">Send OpenAI only the sales worth paying for again</label>
                    </div>
                    <div class="form-text mb-2">Off by default. A sale waits, then goes as the event type above only if it meets the refund limit and the other rules below; the rest go as the custom event <?php echo StrategySettings::OTHER_EVENT; ?>, which OpenAI reports but does not bid on. Preview it before you switch it on.</div>
                    <div class="row g-3 mb-2">
                        <?php echo $input('hold_days', 'Wait (days)', 'From 0 to 6: OpenAI refuses events more than 7 days old.', (string) StrategySettings::DEFAULT_HOLD_DAYS);
                        echo $input('max_refund_pct', 'Refund limit (%)', 'A sale refunded by this percentage or more during the wait does not count.', (string) StrategySettings::DEFAULT_MAX_REFUND_PCT); ?>
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="e<?php echo $id; ?>_opt_new_customers_only" name="opt_new_customers_only" value="1"<?php echo $on('new_customers_only'); ?>>
                        <label class="form-check-label" for="e<?php echo $id; ?>_opt_new_customers_only">New customers only</label>
                    </div>
                    <details class="p202-disclosure mb-2">
                        <summary>Advanced <span class="p202-disclosure__hint">minimums, value sent, sales that do not count</span></summary>
                        <div class="p202-disclosure__body">
                            <div class="row g-3 mb-2">
                                <?php echo $input('min_value', 'Minimum order value', 'Both minimums use the account currency. When either is set, sales in other currencies do not qualify.');
                                echo $input('min_profit', 'Minimum profit', 'Optional. Profit is revenue less refunds, multiplied by the margin.');
                                echo $select('value', 'Value sent', ['revenue' => 'Revenue', 'profit' => 'Profit']);
                                echo $input('margin_pct', 'Margin (%)', 'For profit; blank uses the campaign\'s, then the account\'s.');
                                echo $select('others', 'Sales that do not count', ['custom' => 'Send as ' . StrategySettings::OTHER_EVENT, 'withhold' => 'Do not send']); ?>
                            </div>
                        </div>
                    </details>
                </div>
    <?php return (string) ob_get_clean();
}

/**
 * What the strategy would have done with recent sales (StrategyRead's
 * preview and target), as flashes.
 *
 * @param array<string, mixed> $read
 */
function p202_destination_strategy_flash(array $read): string
{
    if (isset($read['strategy_unavailable'])) {
        return p202_flash('info', (string) $read['strategy_unavailable']);
    }
    $p = (array) ($read['preview'] ?? []);
    if (!isset($p['checked'], $p['goal'], $p['excluded'])) {
        return '';
    }
    $days = (int) ($p['days'] ?? 30);
    $as = ($read['on'] ?? false) === true ? 'With the strategy as it is' : 'If the strategy were switched on with these settings';
    if ((int) $p['checked'] === 0) {
        return p202_flash('info', $as . ': no sales this destination takes in the last ' . $days . ' days, so there is nothing to preview yet.')
            . p202_destination_strategy_targets($read);
    }
    $amount = static function (array $sums): string {
        $parts = [];
        foreach ($sums as $currency => $text) {
            $parts[] = $text . ' ' . $currency;
        }

        return $parts === [] ? '' : ' (' . implode(', ', $parts) . ')';
    };
    $text = $as . ', of ' . number_format((int) $p['checked']) . ' sales of the last ' . $days . ' days, '
        . number_format((int) $p['goal']['n']) . ' would go as the goal' . $amount((array) ($p['goal']['amount'] ?? [])) . ' and '
        . number_format((int) $p['excluded']['n']) . ' would not count' . $amount((array) ($p['excluded']['net'] ?? [])) . '.';
    $why = [];
    foreach ((array) ($p['excluded']['reasons'] ?? []) as $r) {
        $why[] = number_format((int) ($r['n'] ?? 0)) . ' ' . (string) ($r['words'] ?? $r['code'] ?? '');
    }
    if ($why !== []) {
        $text .= ' Not counted: ' . implode('; ', $why) . '.';
    }
    if ((int) ($p['not_sent']['n'] ?? 0) > 0) {
        $text .= ' ' . number_format((int) $p['not_sent']['n']) . ' would not be sent for other reasons (the delivery log says which).';
    }
    $out = p202_flash('info', $text);
    foreach ((array) ($p['notes'] ?? []) as $note) {
        $out .= p202_flash('warn', (string) $note);
    }
    return $out . p202_destination_strategy_targets($read);
}

/**
 * The target uses a longer window than the preview and can stand on its own.
 *
 * @param array<string, mixed> $read
 */
function p202_destination_strategy_targets(array $read): string
{
    $out = '';
    foreach ((array) ($read['target'] ?? []) as $t) {
        if (!is_array($t)) {
            continue;
        }
        $type = (string) ($t['event_type'] ?? '');
        $notes = implode(' ', array_map('strval', (array) ($t['notes'] ?? [])));
        if (is_string($t['suggested'] ?? null)) {
            $range = is_array($t['value'] ?? null) ? ' Each is worth ' . $t['value']['low'] . ' to ' . $t['value']['high'] . ' in profit (80% range).' : '';
            $out .= p202_flash('info', 'Target cost per ' . $type . ':' . $range . ' ' . $notes);
        } elseif (is_string($t['reason'] ?? null)) {
            $out .= p202_flash('info', 'Target cost per ' . $type . ': not suggested yet. ' . $t['reason'] . ($notes !== '' ? ' ' . $notes : ''));
        }
    }

    return $out;
}

/**
 * A destination's delivery log, a page at a time, with a send-again button on
 * each failed or withheld row that can be retried; on one held back because
 * its click looks like a bot the button says the sale is real (BotHold).
 *
 * @param array<string, mixed> $d
 * @param list<array<string, mixed>> $rows one more than $perPage when a next page exists
 */
function p202_destination_log(array $d, array $rows, ?string $status, int $page, int $perPage, string $self, string $base, string $token, callable $when): string
{
    $id = (int) $d['destination_id'];
    $more = count($rows) > $perPage;
    $rows = array_slice($rows, 0, $perPage);
    $here = p202_setup_e($self) . '?log=' . $id;
    $link = static fn (?string $s, int $p): string => $here . ($s !== null ? '&amp;status=' . $s : '') . ($p > 1 ? '&amp;page=' . $p : '');
    $pill = ['sent' => ' p202-pill--good', 'failed' => ' p202-pill--bad', 'withheld' => ' p202-pill--warn'];
    ob_start(); ?>
    <section class="p202-panel" id="log">
        <div class="p202-panel__head">
            <h2 class="p202-panel__title">Delivery log: <?php echo p202_setup_e($d['name']); ?></h2>
            <span class="p202-panel__sub"><a href="<?php echo p202_setup_e($self); ?>#d<?php echo $id; ?>">back to destinations</a></span>
        </div>
        <div class="p202-panel__body">
            <div class="form-text mb-3">Show:
                <?php foreach ([null => 'everything'] + array_combine(DestinationQueue::STATUSES, ['waiting', 'sent', 'failed', 'withheld', 'cancelled']) as $s => $label) {
                    $s = $s === '' ? null : (string) $s;
                    echo $s === $status ? '<span class="p202-pill p202-pill--accent">' . $label . '</span> ' : '<a href="' . $link($s, 1) . '">' . $label . '</a> ';
                } ?>
            </div>
            <?php if ($rows === []) { ?>
            <div class="p202-empty">
                <i class="bi bi-send p202-empty__icon"></i>
                <strong class="p202-empty__title">Nothing here</strong>
                <div><?php echo $page > 1 ? 'No more rows.' : ($status === null ? 'No conversion has been queued for this destination yet.' : 'No delivery has this status.'); ?></div>
            </div>
            <?php } else { ?>
            <div class="p202-table-wrap">
                <table class="table p202-table">
                    <thead><tr><th>When</th><th>Conversion</th><th>Status</th><th class="num">Tries</th><th>Last answer</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($rows as $row) {
                            $unconfirmedRefund = $row['kind'] === DestinationQueue::KIND_CORRECTION
                                && str_starts_with((string) ($row['last_error'] ?? ''), Ga4Destination::REFUND_UNCONFIRMED);
                            $conversion = match (true) {
                                $row['conv_id'] === null => 'test',
                                $row['click_id'] !== null => '<a href="' . p202_setup_e($base) . 'tracking202/logs/?click_id=' . (int) $row['click_id']
                                    . '" title="This click\'s conversions in Conversion Logs">' . (int) $row['conv_id'] . '</a>',
                                default => (string) (int) $row['conv_id'],
                            } . ($row['kind'] === DestinationQueue::KIND_CORRECTION ? ' <span class="text-body-secondary">correction</span>' : ''); ?>
                        <tr>
                            <td><?php echo p202_setup_e($when((int) $row['created_at'])); ?></td>
                            <td><?php echo $conversion; ?></td>
                            <td><span class="p202-pill<?php echo $pill[(string) $row['status']] ?? ''; ?>"><?php echo p202_setup_e($row['status'] === 'pending' ? 'waiting' : (string) $row['status']); ?></span></td>
                            <td class="num"><?php echo (int) $row['attempts']; ?></td>
                            <td><?php echo p202_setup_e(trim(($row['last_status_code'] !== null ? $row['last_status_code'] . ' ' : '') . (string) ($row['last_error'] ?? ''))); ?></td>
                            <td>
                                <?php if ($unconfirmedRefund) { ?>
                                <span class="text-body-secondary">Check the original GA4 stream before making a manual correction.</span>
                                <code>php bin/reconcile-ga4-refund.php <?php echo (int) $row['user_id']; ?> <?php echo (int) $row['delivery_id']; ?> show</code>
                                <?php } elseif (in_array($row['kind'], DestinationQueue::SENT_KINDS, true) && in_array($row['status'], DestinationQueue::RESENDABLE, true)) { ?>
                                <form method="post" action="<?php echo $link($status, $page); ?>">
                                    <?php echo p202_setup_token_field($token); ?>
                                    <input type="hidden" name="action" value="resend"><input type="hidden" name="destination_id" value="<?php echo $id; ?>"><input type="hidden" name="delivery_id" value="<?php echo (int) $row['delivery_id']; ?>">
                                    <?php if ($row['kind'] === DestinationQueue::KIND_CONVERSION && $row['status'] === 'withheld' && str_starts_with((string) $row['last_error'], BotHold::HELD)) { ?>
                                    <input type="hidden" name="real_sale" value="1">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary" title="You know this sale is real, although its click looks like a bot: send it. Offline conversion files take it from now on too.">real sale, send it</button>
                                    <?php } else { ?>
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">send again</button>
                                    <?php } ?>
                                </form>
                                <?php } ?>
                            </td>
                        </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php } ?>
            <?php if ($page > 1 || $more) { ?>
            <nav class="mt-3" aria-label="Pages">
                <ul class="pagination pagination-sm mb-0">
                    <li class="page-item<?php echo $page > 1 ? '' : ' disabled'; ?>"><a class="page-link" href="<?php echo $link($status, max(1, $page - 1)); ?>">‹ newer</a></li>
                    <li class="page-item active" aria-current="page"><a class="page-link" href="<?php echo $link($status, $page); ?>"><?php echo $page; ?></a></li>
                    <li class="page-item<?php echo $more ? '' : ' disabled'; ?>"><a class="page-link" href="<?php echo $link($status, $page + 1); ?>">older ›</a></li>
                </ul>
            </nav>
            <?php } ?>
        </div>
    </section>
    <?php return (string) ob_get_clean();
}
