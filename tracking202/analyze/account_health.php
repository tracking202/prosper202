<?php

/**
 * Analyze › Account Health: a Google Ads account export checked against 55
 * rules on conversion tracking, budgets and bidding, settings, match types,
 * search terms and negatives, ads and structure. The answer is POST
 * /reports/account-health's, from the same controller.
 *
 * The export is posted (it is too long for a URL) and nothing is stored: the
 * page answers the post it was sent. Choosing the traffic source the
 * account's clicks were sent through judges the waste checks on the sales
 * Prosper202 tracked from it; the dates are the export's own unless given
 * under Advanced. A made-up sample export (SampleExport) can be checked
 * before one's own is at hand, and a single traffic source named for
 * Google is chosen for a first visit.
 */

declare(strict_types=1);

use Api\V3\Controllers\AccountHealthController;
use Api\V3\Exception\ValidationException;
use Prosper202\AccountHealth\SampleExport;
use Prosper202\Http\PostedId;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$self = rtrim(get_absolute_url(), '/') . '/tracking202/analyze/account_health.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$token = (string) ($_SESSION['token'] ?? '');

$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$controller = new AccountHealthController($db, $accountId);
$sources = [];
$sourcesFailed = false;
try {
    $sources = $controller->sources();
} catch (\Throwable $failure) {
    error_log('Analyze account health: the traffic source list failed: ' . $failure->getMessage());
    $sourcesFailed = true;
}

$posted = ['export' => '', 'ppc_network_id' => '', 'ppc_account_id' => '', 'time_from' => '', 'time_to' => '', 'export_time_zone' => ''];
$fieldErrors = [];
$report = null;
$failed = false;
$sample = false;
$zones = DateTimeZone::listIdentifiers();
$ownZone = (string) ($_SESSION['user_timezone'] ?? 'UTC');

// A first visit: the one traffic source named for Google is the likely one.
$preselected = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $google = array_values(array_filter($sources, static fn (array $s): bool => preg_match('/\b(google|adwords)\b/i', $s['name']) === 1));
    if (count($google) === 1) {
        $preselected = $google[0];
        $posted['ppc_network_id'] = (string) $google[0]['id'];
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $fieldErrors[] = 'The export was larger than this server accepts in one form post. Paste fewer reports or a shorter date range, or ask your host to raise post_max_size.';
    } elseif (!AUTH::check_csrf_token()) {
        $fieldErrors[] = 'The form had expired. Paste the export again and check it.';
    } elseif (($_POST['sample'] ?? null) === '1') {
        // The made-up export, on its own conversion counts: no source's sales are its.
        $sample = true;
        try {
            $report = $controller->check(['export' => SampleExport::TEXT])['data'];
        } catch (\Throwable $failure) {
            error_log('Analyze account health: the sample check failed: ' . $failure->getMessage());
            $failed = true;
        }
    } else {
        foreach (array_keys($posted) as $field) {
            if (!array_key_exists($field, $_POST)) {
                continue;
            }
            if (!is_string($_POST[$field])) {
                $fieldErrors[] = "$field: not a value this form sends.";
                continue;
            }
            $posted[$field] = $field === 'export' ? $_POST[$field] : trim($_POST[$field]);
        }

        // A file, when one was chosen, is the export; the pasted text is used otherwise.
        $file = $_FILES['export_file'] ?? null;
        if (is_array($file) && is_int($file['error'] ?? null) && $file['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
                $fieldErrors[] = 'The file is larger than this server accepts as an upload. Paste the export instead, or export a shorter date range.';
            } elseif ($file['error'] !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
                $fieldErrors[] = 'The file did not arrive whole. Choose it again, or paste the export.';
            } elseif ($posted['export'] !== '' && trim($posted['export']) !== '') {
                $fieldErrors[] = 'Both a file and pasted text were sent. Clear one and check again.';
            } else {
                $size = filesize($file['tmp_name']);
                if ($size === false || $size > AccountHealthController::MAX_EXPORT_BYTES) {
                    $fieldErrors[] = 'The file is over ' . number_format(AccountHealthController::MAX_EXPORT_BYTES) . ' bytes. Export fewer reports or a shorter date range.';
                } else {
                    $read = file_get_contents($file['tmp_name']);
                    if ($read === false) {
                        $fieldErrors[] = 'The file could not be read. Choose it again, or paste the export.';
                    } else {
                        $posted['export'] = $read;
                    }
                }
            }
        }

        $payload = [];
        foreach (['ppc_network_id' => 'Traffic source', 'ppc_account_id' => 'Traffic source account'] as $field => $label) {
            if ($posted[$field] === '') {
                continue;
            }
            $id = PostedId::read($posted[$field]);
            if ($id === null) {
                $fieldErrors[] = "$label: not a value this form sends.";
                continue;
            }
            $payload[$field] = $id;
        }
        // Sent as chosen: the API refuses a zone or dates without a source, and says so.
        foreach (['export_time_zone', 'time_from', 'time_to'] as $field) {
            if ($posted[$field] !== '') {
                $payload[$field] = $posted[$field];
            }
        }
        if (trim($posted['export']) === '' && $fieldErrors === []) {
            $fieldErrors[] = 'Paste the export or choose its file.';
        }

        if ($fieldErrors === []) {
            try {
                $report = $controller->check(['export' => $posted['export']] + $payload)['data'];
            } catch (ValidationException $invalid) {
                $fieldErrors = array_values($invalid->getFieldErrors()) ?: [$invalid->getMessage()];
            } catch (\Throwable $failure) {
                error_log('Analyze account health check failed: ' . $failure->getMessage());
                $failed = true;
            }
        }
    }
}

$currency = is_array($report) ? (string) $report['currency'] : 'USD';
$money = static fn (mixed $amount): string => is_int($amount) || is_float($amount) ? $e(dollar_format($amount, $currency)) : '&ndash;';
$count = static fn (mixed $n): string => is_int($n) || is_float($n) ? $e(number_format((float) $n, floor((float) $n) === (float) $n ? 0 : 2)) : '&ndash;';
$pill = static fn (string $status): string => [
    'pass' => '<span class="p202-pill p202-pill--good">pass</span>',
    'review' => '<span class="p202-pill p202-pill--warn">review</span>',
    'fix' => '<span class="p202-pill p202-pill--bad">fix</span>',
][$status] ?? '<span class="p202-pill">' . $e(str_replace('_', ' ', $status)) . '</span>';

template_top('Account Health');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-clipboard2-pulse"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Account Health</h1>
        <p class="p202-page-header__desc">Paste a Google Ads export and Prosper202 checks it for wasted spend and setup problems. Choose the traffic source its clicks came through, and the waste is judged on the sales Prosper202 tracked, not on Google's count.</p>
    </div>
</div>

<?php if ($report === null) { ?>
    <form method="post" action="<?php echo $e($self); ?>" class="mb-3">
        <input type="hidden" name="token" value="<?php echo $e($token); ?>">
        <input type="hidden" name="sample" value="1">
        <p class="mb-0">No export at hand? <button type="submit" class="btn btn-link p-0 align-baseline">Check a sample export</button> to see what the report looks like.</p>
    </form>
<?php } ?>
<?php if ($sample && is_array($report)) {
    echo p202_flash('info', 'This is a made-up roofing account\'s export, checked on its own conversion counts. Paste your own below to check yours.');
} ?>

<?php if ($fieldErrors !== []) {
    echo p202_flash('bad', 'The export was not checked. ' . implode(' ', $fieldErrors));
} ?>
<?php if ($failed || $sourcesFailed) {
    echo p202_flash('bad', 'The check could not be finished. Try again in a moment; if it keeps happening, the server log says why.');
} ?>

<form method="post" enctype="multipart/form-data" action="<?php echo $e($self); ?>" class="mb-4" id="account-health">
    <input type="hidden" name="token" value="<?php echo $e($token); ?>">
    <div class="mb-3">
        <label class="form-label" for="health-export">Google Ads export</label>
        <textarea class="form-control font-monospace" id="health-export" name="export" rows="8" spellcheck="false" placeholder="Paste the campaign, keyword, negative keyword, ad and search terms reports, one after another, as Google Ads downloads them (CSV or tab-separated)"><?php echo $e($report === null ? $posted['export'] : ''); ?></textarea>
        <div class="form-text">Or choose the file: <input type="file" name="export_file" accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values,text/plain" aria-label="Google Ads export file">. A Google Ads Editor export works too. Nothing is stored, and nothing is changed in Google Ads.</div>
    </div>
    <div class="mb-3">
        <label class="form-label" for="health-source">Judge waste on sales from</label>
        <select class="form-select" id="health-source" name="ppc_network_id">
            <option value="">Google's own conversion count</option>
            <?php foreach ($sources as $source) { ?>
                <option value="<?php echo (int) $source['id']; ?>"<?php echo $posted['ppc_network_id'] === (string) $source['id'] ? ' selected' : ''; ?>><?php echo $e($source['name']); ?></option>
            <?php } ?>
        </select>
        <div class="form-text">The traffic source the account's clicks were sent through. Its keywords and utm_campaign values are matched to the export's by name, and only where Prosper202 saw between half and one and a half times the clicks Google counted on them.<?php echo $preselected === null ? '' : ' ' . $e($preselected['name']) . ' is chosen because its name is Google\'s; choose Google\'s own count to judge on that instead.'; ?></div>
    </div>
    <?php // A set value is never folded out of sight.
    $advancedSet = $posted['ppc_account_id'] !== '' || $posted['time_from'] !== '' || $posted['time_to'] !== '' || $posted['export_time_zone'] !== ''; ?>
    <details class="p202-disclosure mb-3"<?php echo $advancedSet ? ' open' : ' data-p202-remember="health-advanced"'; ?>>
        <summary>Advanced <span class="p202-disclosure__hint">one account, other dates, the export's time zone</span></summary>
        <div class="p202-disclosure__body">
            <div class="mb-3">
                <label class="form-label" for="health-account">Only the traffic source account</label>
                <select class="form-select" id="health-account" name="ppc_account_id">
                    <option value="">The one the export names, else all of its accounts</option>
                    <?php foreach ($sources as $source) {
                        foreach ($source['accounts'] as $account) { ?>
                            <option value="<?php echo (int) $account['id']; ?>"<?php echo $posted['ppc_account_id'] === (string) $account['id'] ? ' selected' : ''; ?>><?php echo $e($source['name'] . ' › ' . $account['name']); ?></option>
                        <?php }
                    } ?>
                </select>
                <div class="form-text">An export with the Account or Customer ID column names its account, and that account's sales are read when it is one of the source's. Reading every account counts other accounts' clicks and sales on the same keywords.</div>
            </div>
            <div class="row g-3">
                <div class="col-sm-6">
                    <label class="form-label" for="health-from">Sales from</label>
                    <input type="date" class="form-control" id="health-from" name="time_from" value="<?php echo $e($posted['time_from']); ?>">
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="health-to">Sales to</label>
                    <input type="date" class="form-control" id="health-to" name="time_to" value="<?php echo $e($posted['time_to']); ?>">
                </div>
            </div>
            <div class="form-text">Empty uses the dates in the export's report titles.</div>
            <div class="mt-3">
                <label class="form-label" for="health-zone">The Google Ads account's time zone</label>
                <select class="form-select" id="health-zone" name="export_time_zone">
                    <option value="">The same as Prosper202's (<?php echo $e($ownZone); ?>)</option>
                    <?php foreach ($zones as $zone) { ?>
                        <option value="<?php echo $e($zone); ?>"<?php echo $posted['export_time_zone'] === $zone ? ' selected' : ''; ?>><?php echo $e($zone); ?></option>
                    <?php } ?>
                    <?php if ($posted['export_time_zone'] !== '' && !in_array($posted['export_time_zone'], $zones, true)) { ?>
                        <option value="<?php echo $e($posted['export_time_zone']); ?>" selected><?php echo $e($posted['export_time_zone']); ?></option>
                    <?php } ?>
                </select>
                <div class="form-text">Google Ads reports each day in the account's own zone (Admin › Account settings). Prosper202's sales are read over the same hours.</div>
            </div>
        </div>
    </details>
    <button type="submit" class="btn btn-primary">Check account</button>
</form>

<?php if (is_array($report)) {
    $t = $report['totals'];
    $tracked = $report['tracked'];
    $headline = $report['score'] === null
        ? 'Only ' . $count($report['checked']) . ' checks could run on this export; a score needs ' . $count($report['min_checks']) . '. Add more of the reports to check more.'
        : 'Score ' . $count($report['score']) . ' out of 100: ' . $e($report['grade']) . '.'; ?>
    <p class="lead"><?php echo $headline; ?></p>
    <div class="p202-tiles mb-3">
        <div class="p202-tile<?php echo $report['fix'] > 0 ? ' is-bad' : ' is-good'; ?>">
            <div class="p202-tile__label">To fix</div>
            <div class="p202-tile__value"><?php echo $count($report['fix']); ?></div>
            <div class="p202-tile__sub"><?php echo $count($report['review']); ?> to review, <?php echo $count($report['pass']); ?> pass</div>
        </div>
        <div class="p202-tile">
            <div class="p202-tile__label">Spend</div>
            <div class="p202-tile__value"><?php echo $money($t['cost']); ?></div>
            <div class="p202-tile__sub"><?php echo $t['from'] === null ? 'no cost in the export' : 'from the ' . $e(str_replace('_', ' ', $t['from'])); ?></div>
        </div>
        <div class="p202-tile">
            <div class="p202-tile__label">Conversions</div>
            <div class="p202-tile__value"><?php echo $count($t['conversions']); ?></div>
            <div class="p202-tile__sub"><?php echo $t['cost_per_conversion'] === null ? 'no cost per conversion' : $money($t['cost_per_conversion']) . ' each'; ?></div>
        </div>
        <div class="p202-tile is-muted">
            <div class="p202-tile__label">Not checked</div>
            <div class="p202-tile__value"><?php echo $count($report['not_checked']); ?></div>
            <div class="p202-tile__sub">need reports the export lacks</div>
        </div>
    </div>

    <?php if (is_array($tracked)) {
        $k = $tracked['keywords'];
        $c = $tracked['campaigns']; ?>
        <p>The waste checks (keywords and campaigns with no sales, and costly campaigns) are judged on <?php echo $e($tracked['traffic_source']['name']); ?>'s tracked sales<?php echo $tracked['ppc_account'] === null ? ', every account of it' : ' (' . $e($tracked['ppc_account']['name']) . ($tracked['ppc_account']['from'] === 'export' ? ', the account the export names' : '') . ')'; ?>:
            <?php echo $count($tracked['conversions']['used']); ?> conversions in place of Google's <?php echo $count($tracked['conversions']['google']); ?>. The other checks use Google's count, which its bidding learns from.
            Keywords: <?php echo $count($k['matched']); ?> matched; <?php echo $count($k['in_several_places']); ?> in several places, <?php echo $count($k['too_few_clicks']); ?> with under half of Google's clicks in Prosper202, <?php echo $count($k['too_many_clicks']); ?> with over one and a half times them and <?php echo $count($k['not_found']); ?> not found keep Google's count.
            Campaigns: <?php echo $count($c['matched_by_utm_campaign'] + $c['matched_by_keywords']); ?> matched, <?php echo $count($c['not_matched']); ?> not.
            Search terms always use Google's count.
            A matched keyword is expected sales on the share of its clicks Prosper202 saw, and one is flagged only when its spend with none is more than chance across the keywords judged.</p>
        <p class="form-text">Prosper202 counted <?php echo $count($tracked['clicks']['prosper202']); ?> clicks from this source over the export's dates, read in <?php echo $e($tracked['window']['time_zone']); ?><?php echo $tracked['window']['time_zone_from'] === 'prosper202' ? ' (Prosper202\'s zone; set the Google Ads account\'s under Advanced if it differs)' : ''; ?>; Google counted <?php echo $count($tracked['clicks']['google']); ?>.
            <?php
            if (!$tracked['conversions']['revenue_currency_matches']) {
                echo "Prosper202's revenue is in " . $e($tracked['conversions']['revenue_currency']) . ", not the export's "
                    . $e($report['currency']) . ", so conversion value is Google's throughout.";
            } elseif (isset($tracked['conversions']['other_currencies'])) {
                echo 'This source also earned ' . $e(\Prosper202\Conversion\Ledger\RevenueCurrencies::list($tracked['conversions']['other_currencies']))
                    . ", which nothing converts, so conversion value is Google's throughout.";
            }
            ?></p>
        <?php if ($tracked['window']['sales_may_still_arrive']) { ?>
            <p class="form-text">About <?php echo $count(round($tracked['window']['sales_arrived_share'] * 100)); ?>% of these dates' sales are expected in by now (<?php echo $e(['preset' => 'by an assumed click-to-sale delay: too few sales measured', 'account' => 'by the click-to-sale delay of all of Prosper202\'s sales: too few of this source\'s'][$tracked['window']['delay_basis']] ?? 'by this source\'s measured click-to-sale delay'); ?>), so the rest may still arrive.</p>
        <?php } ?>
        <?php if ($k['not_found_by_spend'] !== []) { ?>
            <p class="form-text">Spending keywords Prosper202 saw no click on: <?php echo $e(implode(', ', $k['not_found_by_spend'])); ?>. Check that their final URLs carry the tracking link.</p>
        <?php }
    } ?>

    <?php if ($report['skipped'] !== []) { ?>
        <p class="form-text">Not read: <?php echo $e(implode('; ', array_map(static fn (array $s): string => $s['what'] . ' (' . $s['count'] . ')', $report['skipped']))); ?>.</p>
    <?php } ?>

    <h2 class="h5 mt-4">Fixes, biggest first</h2>
    <pre class="p202-code mb-4" id="health-fix-list"><?php echo $e($report['fix_list']); ?></pre>

    <?php foreach ($report['areas'] as $area) {
        $areaChecks = array_values(array_filter($report['checks'], static fn (array $check): bool => $check['area'] === $area['area'] && in_array($check['status'], ['pass', 'review', 'fix'], true)));
        if ($areaChecks === []) {
            continue;
        } ?>
        <h2 class="h5 mt-4"><?php echo $e($area['area']); ?></h2>
        <div class="p202-table-wrap mb-3">
            <table class="table p202-table">
                <caption class="visually-hidden"><?php echo $e($area['area']); ?> checks</caption>
                <thead>
                    <tr>
                        <th scope="col">Status</th>
                        <th scope="col">Check</th>
                        <th scope="col" class="num">At stake</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($areaChecks as $check) { ?>
                        <tr>
                            <td><?php echo $pill($check['status']); ?></td>
                            <td>
                                <strong><?php echo $e($check['title']); ?></strong>
                                <?php if ($check['evidence'] !== null) {
                                    ?><div><?php echo $e($check['evidence']); ?></div><?php
                                } ?>
                                <?php if ($check['items'] !== []) {
                                    $shown = array_slice($check['items'], 0, 10); ?>
                                    <ul class="mb-1"><?php foreach ($shown as $item) {
                                        ?><li><?php echo $e($item); ?></li><?php
                                                     } ?></ul>
                                    <?php if (count($check['items']) > count($shown)) {
                                        ?><div class="form-text">and <?php echo $count(count($check['items']) - count($shown)); ?> more</div><?php
                                    }
                                } ?>
                                <?php if ($check['status'] !== 'pass' && $check['fix'] !== null) {
                                    ?><div class="form-text">Fix: <?php echo $e($check['fix']); ?></div><?php
                                } ?>
                                <?php if ($check['copy'] !== null) { ?>
                                    <details class="p202-disclosure"><summary><?php echo $e($check['copy_label'] ?? 'Copy'); ?></summary><div class="p202-disclosure__body"><pre class="p202-code mb-0"><?php echo $e($check['copy']); ?></pre></div></details>
                                <?php } ?>
                                <?php if ($check['judged_on'] !== null && is_array($tracked)) {
                                    ?><div class="form-text">Conversions: <?php echo $e(['prosper202' => 'Prosper202\'s', 'google' => 'Google\'s', 'mixed' => 'Prosper202\'s where matched, Google\'s elsewhere'][$check['judged_on']] ?? $check['judged_on']); ?></div><?php
                                } ?>
                            </td>
                            <td class="num"><?php echo $check['money'] === null || $check['money'] <= 0 ? '&ndash;' : $money($check['money']); ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>

    <?php $notChecked = array_values(array_filter($report['checks'], static fn (array $check): bool => $check['status'] === 'not_checked'));
    if ($notChecked !== []) { ?>
        <details class="p202-disclosure mb-3" data-p202-remember="health-not-checked">
            <summary>Not checked <span class="p202-disclosure__hint"><?php echo $count(count($notChecked)); ?> checks and the reports they need</span></summary>
            <div class="p202-disclosure__body">
                <ul class="mb-0">
                    <?php foreach ($notChecked as $check) { ?>
                        <li><?php echo $e($check['title']); ?>: <?php echo $e($check['needs'] ?? ''); ?></li>
                    <?php } ?>
                </ul>
            </div>
        </details>
    <?php } ?>
<?php } ?>

<?php template_bottom();
