<?php

/**
 * Analyze › Bot Clicks: every click in the window scored for bot
 * likelihood from what Prosper202 recorded (its bot check, the
 * always-filtered list, data-centre networks, repeat and back-to-back
 * clicks from one address, the small hours, countries outside the ones
 * targeted, landing page visits that went no further), what the likely ones
 * cost, the addresses and placements to exclude on one ad platform, and a
 * review request to send that platform's support. A table counts the clicks
 * AI agents made, a person's agents apart from crawlers (AgentSessions).
 *
 * The figures are GET /reports/bot-clicks', from the same controller, over
 * the window the other Analyze reports share. Its own fields are read by the
 * controller, which refuses a malformed one with a sentence naming it.
 */

declare(strict_types=1);

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\BotClickAnswer;
use Prosper202\Report\Bots\BotClickRequest;
use Tracking202\Analyze\AgentSessions;
use Tracking202\Analyze\AnalyzeReportController;
use Tracking202\Report\ReportFilterInput;
use Tracking202\Report\ReportPrefsStore;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';
require_once __DIR__ . '/AnalyzeReportController.php';
require_once __DIR__ . '/AgentSessions.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$store = new ReportPrefsStore($db);
$userId = (int) $_SESSION['user_id'];
$input = ReportFilterInput::fromQuery($_GET, []);
// Only the window is read by the shared store; this page's own fields are read below.
$errors = array_diff_key($input->errors, ['page' => true, 'order' => true]);
if ($input->speaks && $errors === []) {
    $errors = $store->save($userId, [], $input->window);
}

$time = grab_timeframe();
$window = AnalyzeReportController::windowOf($time);
$rangeSpec = ['range' => $window['range'], 'from' => $window['from'], 'to' => $window['to']];
if (isset($errors['range'])) {
    $rangeSpec['error'] = $errors['range'];
}

$text = static fn (string $name): string => isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
$fields = [];
foreach (['aff_campaign_id', 'ppc_account_id', 'platform', 'targets', 'cpc', 'place_by', 'account'] as $name) {
    $fields[$name] = $text($name);
}

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/bot_clicks.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$report = null;
$agents = null;
$currency = 'USD';
$fieldErrors = [];
$lists = ['aff_campaign_id' => [], 'ppc_account_id' => []];
try {
    $lists = array_intersect_key($store->lists($accountId), $lists) + $lists;
    $reports = new ReportsController($db, $accountId);
    [$currency, $report] = (new \Prosper202\Database\Connection($db))->atOneMoment(static fn (): array => [
        $reports->accountCurrency(),
        $reports->botClicks(array_filter([
            'time_from' => (string) $time['from'],
            'time_to' => (string) $time['to'],
        ] + $fields, static fn (string $v): bool => $v !== '')),
    ]);
} catch (ValidationException $invalid) {
    $fieldErrors = $invalid->getFieldErrors() ?: ['platform' => $invalid->getMessage()];
} catch (\Throwable $failure) {
    error_log('Analyze bot clicks report failed: ' . $failure->getMessage());
    $report = null;
}
if ($report !== null && $report['summary']['clicks'] > 0) {
    // Its own read: a failure here leaves the bot scores on the page.
    try {
        $agents = AgentSessions::read($reports, array_filter([
            'time_from' => (string) $time['from'],
            'time_to' => (string) $time['to'],
            'aff_campaign_id' => $fields['aff_campaign_id'],
            'ppc_account_id' => $fields['ppc_account_id'],
        ], static fn (string $v): bool => $v !== ''));
    } catch (\Throwable $failure) {
        error_log('Analyze bot clicks: the AI agents were not read: ' . $failure->getMessage());
    }
}
$money = static fn (float $amount): string => $e(dollar_format($amount, $currency));

$platforms = array_map(static fn (array $p): string => ucfirst($p['name']), BotClickRequest::PLATFORMS);
$placeBy = [];
foreach (BotClickAnswer::PLACE_BY as $by) {
    $placeBy[$by] = $by === 'referer' ? 'Referring site' : (str_starts_with($by, 'c') ? "Tracking variable $by" : $by);
}

$filters = [
    [
        'name' => 'aff_campaign_id',
        'label' => 'Campaign',
        'type' => 'select',
        'value' => $fields['aff_campaign_id'],
        'options' => $lists['aff_campaign_id'],
        'error' => $fieldErrors['aff_campaign_id'] ?? '',
    ],
    [
        'name' => 'ppc_account_id',
        'label' => 'Traffic source account',
        'type' => 'select',
        'value' => $fields['ppc_account_id'],
        'options' => $lists['ppc_account_id'],
        'error' => $fieldErrors['ppc_account_id'] ?? '',
    ],
    [
        'name' => 'platform',
        'label' => 'Ad platform',
        'type' => 'select',
        'value' => $fields['platform'] === '' ? 'google' : $fields['platform'],
        'options' => $platforms,
        'any' => null,
        'default' => 'google',
        'error' => $fieldErrors['platform'] ?? '',
    ],
    [
        'name' => 'targets',
        'label' => 'Countries you target',
        'type' => 'text',
        'value' => $fields['targets'],
        'placeholder' => 'US,CA,GB',
        'hint' => 'Two-letter codes. Clicks from other countries count as a sign of bots.',
        'error' => $fieldErrors['targets'] ?? '',
        'advanced' => true,
    ],
    [
        'name' => 'cpc',
        'label' => 'Cost per click',
        'type' => 'text',
        'value' => $fields['cpc'],
        'placeholder' => 'the clicks\' own cost',
        'hint' => 'Used for clicks with no cost recorded.',
        'error' => $fieldErrors['cpc'] ?? '',
        'advanced' => true,
    ],
    [
        'name' => 'place_by',
        'label' => 'Placement',
        'type' => 'select',
        'value' => $fields['place_by'] === '' ? 'referer' : $fields['place_by'],
        'options' => $placeBy,
        'any' => null,
        'default' => 'referer',
        'hint' => 'Where the site or app a click came from is recorded.',
        'error' => $fieldErrors['place_by'] ?? '',
        'advanced' => true,
    ],
    [
        'name' => 'account',
        'label' => 'Ad account for the request',
        'type' => 'text',
        'value' => $fields['account'],
        'placeholder' => 'left for you to fill in',
        'error' => $fieldErrors['account'] ?? '',
        'advanced' => true,
    ],
];
$fieldLabels = array_column($filters, 'label', 'name') + ['time_from' => 'Range', 'time_to' => 'Range'];

template_top('Bot Clicks');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-robot"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Bot Clicks</h1>
        <p class="p202-page-header__desc">
            Each click scored for how likely it is to be a bot, what the likely ones cost, what to exclude on your
            ad platform, and a review request to send its support.
        </p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash(
        'bad',
        'The range was not applied: ' . implode(' ', $errors) . ' The report still shows your previous range.'
    );
} ?>
<?php if ($fieldErrors !== []) {
    echo p202_flash('bad', 'The report was not run. ' . implode(' ', array_map(
        static fn (string $f, string $m): string => ($fieldLabels[$f] ?? $f) . ': ' . rtrim($m, '.') . '.',
        array_keys($fieldErrors),
        $fieldErrors
    )));
} ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'bot-clicks',
    'range' => $rangeSpec,
    'filters' => $filters,
    'advanced_hint' => 'countries, cost and placement',
    'note' => 'Likely bots score 5 or more, suspect 3 or 4. A click that converted loses 3, unless'
        . ' Prosper202\'s bot check caught it.',
]); ?>

<?php if ($fieldErrors === [] && $report === null) { ?>
    <?php echo p202_flash(
        'bad',
        'The report could not be read. Try again in a moment; if it keeps happening, the server log says why.'
    ); ?>
<?php } elseif ($fieldErrors !== []) {
    // The flash above says what to change; the form keeps what was typed.
} elseif ($report['summary']['clicks'] === 0) { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">No clicks in this range</strong>
        <div>Pick a longer range, or clear the campaign and traffic source filters.</div>
    </div>
<?php } else {
    $s = $report['summary'];
    $costKnown = (bool) $s['cost_known'];
    $ex = $report['exclusions'];
    $request = $report['request']; ?>
    <div class="p202-tiles mb-3">
        <div class="p202-tile<?php echo $s['likely'] > 0 ? ' is-bad' : ''; ?>">
            <div class="p202-tile__label">Likely bots</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['likely']); ?></div>
            <div class="p202-tile__sub"><?php
                echo $costKnown ? $money((float) $s['likely_cost']) . ' spent' : 'no cost recorded';
            ?></div>
        </div>
        <div class="p202-tile">
            <div class="p202-tile__label">Suspect</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['suspect']); ?></div>
            <div class="p202-tile__sub"><?php
                echo $costKnown ? $money((float) $s['suspect_cost']) . ' spent' : 'worth a look';
            ?></div>
        </div>
        <div class="p202-tile is-muted">
            <div class="p202-tile__label">Clicks scored</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['clicks']); ?></div>
            <div class="p202-tile__sub"><?php
                echo $costKnown
                    ? $money((float) $s['total_cost']) . ' in all'
                    : number_format((int) $s['addresses']) . ' addresses';
            ?></div>
        </div>
        <div class="p202-tile is-good">
            <div class="p202-tile__label">Already filtered</div>
            <div class="p202-tile__value"><?php echo number_format((int) $s['likely_already_filtered']); ?></div>
            <div class="p202-tile__sub">of the likely bots, already filtered: reports leave them out when Show is set to real clicks</div>
        </div>
    </div>

    <?php if ($report['not_checked'] !== []) { ?>
        <details class="p202-disclosure mb-3">
            <summary>
                Not checked <span class="p202-disclosure__hint"><?php echo count($report['not_checked']); ?></span>
            </summary>
            <div class="p202-disclosure__body">
                <ul class="mb-0">
                    <?php foreach ($report['not_checked'] as $note) { ?>
                        <li><?php echo $e($note); ?></li>
                    <?php } ?>
                </ul>
            </div>
        </details>
    <?php } ?>

    <?php if ($report['data'] === []) { ?>
        <div class="p202-empty">
            <i class="bi bi-check-circle p202-empty__icon"></i>
            <strong class="p202-empty__title">No address looks like a bot</strong>
            <div>None of the clicks with an address scored 3 or more.</div>
        </div>
    <?php } else { ?>
        <h2 class="h5">Addresses</h2>
        <div class="p202-table-wrap">
            <table class="table table-hover p202-table" id="bot-clicks-addresses">
                <caption class="visually-hidden">
                    Addresses with likely or suspect clicks, the costliest likely ones first
                </caption>
                <thead>
                    <tr>
                        <th scope="col">Address</th>
                        <th scope="col" class="num">Clicks</th>
                        <th scope="col" class="num">Likely</th>
                        <th scope="col" class="num">Suspect</th>
                        <?php if ($costKnown) { ?>
                            <th scope="col" class="num">Likely cost</th>
                        <?php } ?>
                        <th scope="col" class="num">Conversions</th>
                        <th scope="col">ISP</th>
                        <th scope="col">Country</th>
                        <th scope="col">Signs</th>
                        <th scope="col">Exclude</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $labels = array_column($report['signals'], 'label', 'signal');
                    foreach ($report['data'] as $row) { ?>
                        <tr>
                            <td class="font-monospace"><?php
                                echo $e($row['address']);
                                echo $row['masked'] ? ' <span class="text-body-secondary">(masked)</span>' : '';
                            ?></td>
                            <td class="num"><?php echo number_format((int) $row['clicks']); ?></td>
                            <td class="num"><?php echo number_format((int) $row['likely']); ?></td>
                            <td class="num"><?php echo number_format((int) $row['suspect']); ?></td>
                            <?php if ($costKnown) { ?>
                                <td class="num"><?php echo $money((float) $row['likely_cost']); ?></td>
                            <?php } ?>
                            <td class="num"><?php echo number_format((int) $row['conversions']); ?></td>
                            <td><?php echo $e((string) ($row['isp'] ?? '')); ?></td>
                            <td><?php echo $e(implode(', ', $row['countries'])); ?></td>
                            <td><?php echo $e(implode('; ', array_map(
                                static fn (string $sig, int $n): string => ($labels[$sig] ?? $sig) . " ($n)",
                                array_keys($row['signals']),
                                $row['signals']
                            ))); ?></td>
                            <td><?php echo $row['exclude'] ? 'Yes' : ''; ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <p class="form-text"><?php
            echo $report['truncated']
                ? 'The ' . count($report['data']) . ' costliest of '
                    . number_format((int) $s['flagged_addresses']) . ' flagged addresses are listed. '
                : '';
        ?>An address is excluded when at least half its clicks are likely bots, none converted, and 3 or more
            are likely bots or Prosper202's bot check, your always-filtered list or the crawler ranges flagged one.
            Your own clicks (from where a user of this install signed in) are not scored. A masked
            address stands for its range and is never excluded. Three or more excluded addresses in one /24 go
            as one wildcard only when every address seen in it is excluded.</p>
    <?php } ?>

    <?php if ($report['placements'] !== []) { ?>
        <h2 class="h5 mt-4">Placements</h2>
        <div class="p202-table-wrap">
            <table class="table table-hover p202-table" id="bot-clicks-placements">
                <caption class="visually-hidden">Placements with likely or suspect clicks</caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo $e($placeBy[$report['place_by']] ?? 'Placement'); ?></th>
                        <th scope="col" class="num">Clicks</th>
                        <th scope="col" class="num">Likely</th>
                        <th scope="col" class="num">Suspect</th>
                        <?php if ($costKnown) { ?>
                            <th scope="col" class="num">Likely cost</th>
                        <?php } ?>
                        <th scope="col" class="num">Conversions</th>
                        <th scope="col">Exclude</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($report['placements'] as $row) { ?>
                        <tr>
                            <td><?php echo $e($row['placement']); ?></td>
                            <td class="num"><?php echo number_format((int) $row['clicks']); ?></td>
                            <td class="num"><?php echo number_format((int) $row['likely']); ?></td>
                            <td class="num"><?php echo number_format((int) $row['suspect']); ?></td>
                            <?php if ($costKnown) { ?>
                                <td class="num"><?php echo $money((float) $row['likely_cost']); ?></td>
                            <?php } ?>
                            <td class="num"><?php echo number_format((int) $row['conversions']); ?></td>
                            <td><?php echo $row['exclude'] ? 'Yes' : ''; ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <p class="form-text">
            A placement is excluded when it has 5 clicks or more, at least half of them likely bots, and no conversion.
        </p>
    <?php } ?>

    <h2 class="h5 mt-4" id="bot-clicks-agents-title">AI agents</h2>
    <?php if ($agents === null) {
        echo p202_flash('bad', 'The AI agents could not be read. The figures above are complete; the server log says why.');
    } elseif ($agents['agents'] === []) { ?>
        <p class="form-text">No click in this range came from an AI agent. Agents are recorded from version 1.9.82 on.</p>
    <?php } else { ?>
        <p class="form-text"><?php echo $e(sprintf(
            '%s agent sessions: %s from agents acting for a person and %s from agents Prosper202 does not know.'
                . ' Clicks from crawlers, counted apart: %s.',
            number_format($agents['sessions']),
            number_format($agents['person']),
            number_format($agents['unknown']),
            number_format($agents['crawler'])
        )); ?></p>
        <div class="p202-table-wrap">
            <table class="table table-hover p202-table" id="bot-clicks-agents" aria-labelledby="bot-clicks-agents-title">
                <thead>
                    <tr>
                        <th scope="col">Agent</th>
                        <th scope="col">What it is</th>
                        <th scope="col" class="num">Clicks</th>
                        <th scope="col" class="num">Verified</th>
                        <th scope="col" class="num">Leads</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $kindLabels = [
                        'person' => 'Acts for a person', 'crawler' => 'Crawler', 'unknown' => 'Not known',
                    ];
                    foreach ($agents['agents'] as $row) { ?>
                        <tr>
                            <td><?php echo $e($row['name']); ?></td>
                            <td><?php echo $e($kindLabels[$row['kind']]); ?></td>
                            <td class="num"><?php echo number_format($row['clicks']); ?></td>
                            <td class="num"><?php echo number_format($row['verified']); ?></td>
                            <td class="num"><?php echo number_format($row['leads']); ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <p class="form-text">
            Verified clicks came from an address the agent's operator publishes. For the others there is only the
            request's own word, which anyone can give. This table does not change which clicks are filtered.
        </p>
    <?php } ?>

    <h2 class="h5 mt-4">On <?php echo $e($request['platform_name']); ?></h2>
    <?php if ($request['all_traffic_sources']) {
        echo p202_flash('warn', sprintf(
            'These figures cover every traffic source you track, not only %s. Pick its traffic source account'
                . ' above before you copy the addresses or send the request.',
            $request['platform'] === 'other' ? 'this network' : $request['platform_name']
        ));
    } ?>
    <div class="row g-3">
        <?php
        $ipText = implode("\n", $ex['ips']);
        $placeText = implode("\n", $ex['placements']);
        $ipTitle = $ex['ip_max'] === 0 ? 'Addresses for your records' : 'Addresses to exclude'; ?>
        <div class="col-lg-4">
            <div class="p202-panel">
                <div class="p202-panel__head"><h3 class="p202-panel__title"><?php echo $e($ipTitle); ?></h3></div>
                <div class="p202-panel__body">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <span class="form-text mt-0"><?php echo $e($ex['ip_note']); ?></span>
                        <?php if ($ipText !== '') { ?>
                            <button type="button" class="btn btn-secondary btn-sm p202-copy"
                                data-p202-copy="<?php echo $e($ipText); ?>"
                                ><i class="bi bi-clipboard"></i> Copy</button>
                        <?php } ?>
                    </div>
                    <?php if ($ipText === '') { ?>
                        <p class="form-text">No address flagged.</p>
                    <?php } else { ?>
                        <textarea class="form-control form-control-sm font-monospace mt-2" rows="8" readonly
                            aria-label="<?php echo $e($ipTitle); ?>"><?php echo $e($ipText); ?></textarea>
                        <?php if ($ex['over_limit']) { ?>
                            <p class="form-text text-danger-emphasis"><?php echo $e(sprintf(
                                '%d entries, more than the %d %s takes: start with the first ones,'
                                    . ' which cost the most.',
                                count($ex['ips']),
                                $ex['ip_max'],
                                $request['platform_name']
                            )); ?></p>
                        <?php } elseif ($ex['ip_list_total'] > count($ex['ips'])) { ?>
                            <p class="form-text"><?php echo $e(sprintf(
                                'The first %d of %d are listed.',
                                count($ex['ips']),
                                $ex['ip_list_total']
                            )); ?></p>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="p202-panel">
                <div class="p202-panel__head"><h3 class="p202-panel__title">Placements to exclude</h3></div>
                <div class="p202-panel__body">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <span class="form-text mt-0"><?php echo $e($ex['placement_note']); ?></span>
                        <?php if ($placeText !== '') { ?>
                            <button type="button" class="btn btn-secondary btn-sm p202-copy"
                                data-p202-copy="<?php echo $e($placeText); ?>"
                                ><i class="bi bi-clipboard"></i> Copy</button>
                        <?php } ?>
                    </div>
                    <?php if ($placeText === '') { ?>
                        <p class="form-text">No placement to exclude.</p>
                    <?php } else { ?>
                        <textarea class="form-control form-control-sm font-monospace mt-2" rows="8" readonly
                            aria-label="Placements to exclude"><?php echo $e($placeText); ?></textarea>
                    <?php } ?>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="p202-panel">
                <div class="p202-panel__head"><h3 class="p202-panel__title">Review request</h3></div>
                <div class="p202-panel__body">
                    <?php if ((int) $s['likely'] === 0) { ?>
                        <p class="form-text mt-0">No click scored as a likely bot, so there is nothing to ask
                            <?php echo $e($request['platform_name']); ?> to review.</p>
                    <?php } else { ?>
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <span class="form-text mt-0">Send to <?php echo $e($request['where']); ?></span>
                        <button type="button" class="btn btn-secondary btn-sm p202-copy"
                            data-p202-copy="<?php echo $e($request['text']); ?>"
                            ><i class="bi bi-clipboard"></i> Copy</button>
                    </div>
                    <textarea class="form-control form-control-sm mt-2" rows="12" readonly
                        aria-label="Review request"><?php echo $e($request['text']); ?></textarea>
                    <p class="form-text"><?php echo $e($request['what']); ?></p>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>
    <p class="form-text">
        Nothing is sent and nothing is changed on any platform. Fill in the bracketed parts before you send the request.
    </p>
<?php } ?>

<?php template_bottom();
