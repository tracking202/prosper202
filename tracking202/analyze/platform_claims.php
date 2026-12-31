<?php

/**
 * Analyze › Platform Claims: what each ad platform says it drove, beside
 * what Prosper202 counted for that traffic source over the same range, and
 * how far the platforms' claims add up past the sales Prosper202 counted.
 *
 * The person types each platform's claimed conversions (and, under
 * Advanced, its claimed revenue and view-through) against the traffic
 * source it sends; everything else is Prosper202's. The figures are GET
 * /reports/claims's, from the same controller, over the window the other
 * Analyze reports share (read and stored as wasted spend and publishers.php
 * do it). The fields join the filter bar's form (form="claims"), so one
 * submit carries the range and the claims, and the URL is the check.
 */

declare(strict_types=1);

use Api\V3\Controllers\PlatformClaimsController;
use Api\V3\Exception\ValidationException;
use Tracking202\Analyze\AnalyzeReportController;
use Tracking202\Report\ReportFilterInput;
use Tracking202\Report\ReportPrefsStore;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';
require_once __DIR__ . '/AnalyzeReportController.php';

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

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/platform_claims.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$claimsController = new PlatformClaimsController($db, $accountId);
$sources = [];
$sourcesFailed = false;
try {
    $sources = $claimsController->sources();
} catch (\Throwable $failure) {
    error_log('Analyze platform claims: the traffic source list failed: ' . $failure->getMessage());
    $sourcesFailed = true;
}
$sourceNames = array_column($sources, 'name', 'id');

// The per-source fields: conv[ID], rev[ID], view[ID]. Each is read as the
// API reads it, and a value it cannot read is named, never dropped (CLAUDE.md #4).
$fields = ['conv' => 'Claimed conversions', 'rev' => 'Claimed revenue', 'view' => 'Of which view-through'];
$typed = ['conv' => [], 'rev' => [], 'view' => []];
$fieldErrors = [];
if (isset($_GET['claims_form']) && ($_GET['claims_complete'] ?? '') !== '1') {
    $fieldErrors[] = 'The browser submission was cut short. Enable JavaScript and submit the form again.';
}
foreach ($fields as $field => $label) {
    if (!array_key_exists($field, $_GET)) {
        continue;
    }
    if (!is_array($_GET[$field])) {
        $fieldErrors[] = "$label: not a value this form sends.";
        continue;
    }
    foreach ($_GET[$field] as $id => $value) {
        $id = (string) $id;
        if (preg_match('/^[1-9][0-9]{0,9}$/', $id) !== 1 || !isset($sourceNames[(int) $id])) {
            $fieldErrors[] = "$label: no traffic source $id in this account.";
            continue;
        }
        if (!is_string($value)) {
            $fieldErrors[] = $sourceNames[(int) $id] . ": $label is not a value this form sends.";
            continue;
        }
        $value = trim($value);
        if ($value === '') {
            continue;
        }
        if (!PlatformClaimsController::isClaimValue($value)) {
            $fieldErrors[] = $sourceNames[(int) $id] . ": $label \"$value\" is not a number of 0 or more (digits, up to 4 decimals, no commas).";
            continue;
        }
        $typed[$field][(int) $id] = $value;
    }
}
foreach (['rev', 'view'] as $field) {
    foreach (array_diff_key($typed[$field], $typed['conv']) as $id => $_) {
        $fieldErrors[] = $sourceNames[$id] . ': ' . strtolower($fields[$field]) . ' needs its claimed conversions too.';
    }
}
foreach ($typed['view'] as $id => $view) {
    if (isset($typed['conv'][$id]) && (float) $view > (float) $typed['conv'][$id]) {
        $fieldErrors[] = $sourceNames[$id] . ': ' . $view . ' view-through is more than its ' . $typed['conv'][$id]
            . ' claimed conversions; view-through is the part of the claim credited to ad views.';
    }
}
$clickOnly = false;
if (array_key_exists('click_only', $_GET)) {
    $clickOnly = $_GET['click_only'] === '1';
    if (!$clickOnly) {
        $fieldErrors[] = 'Count clicks only: not a value this form sends.';
    } else {
        $missingViews = array_intersect_key($sourceNames, array_diff_key($typed['conv'], $typed['view']));
        if ($missingViews !== []) {
            $fieldErrors[] = 'Enter view-through under Advanced for ' . implode(', ', $missingViews)
                . '. Enter 0 if a source reports none.';
        }
    }
}

// How a platform counts: Every purchase (the default for sales in Google Ads,
// and how Meta counts purchases) or One per click, as a lead form counts.
$counting = 'every';
if (array_key_exists('counting', $_GET)) {
    if (is_string($_GET['counting']) && in_array($_GET['counting'], PlatformClaimsController::COUNTING, true)) {
        $counting = $_GET['counting'];
    } else {
        $fieldErrors[] = 'Platforms count: not a value this form sends.';
    }
}

$list = static function (array $values): string {
    $parts = [];
    foreach ($values as $id => $value) {
        $parts[] = $id . ':' . $value;
    }

    return implode(',', $parts);
};

$report = null;
$failed = false;
if ($fieldErrors === [] && $typed['conv'] !== []) {
    try {
        $report = $claimsController->claims(array_filter([
            'time_from' => (string) $time['from'],
            'time_to' => (string) $time['to'],
            'claimed_conversions' => $list($typed['conv']),
            'claimed_revenue' => $list(array_intersect_key($typed['rev'], $typed['conv'])),
            'claimed_view_through' => $list(array_intersect_key($typed['view'], $typed['conv'])),
            'click_only' => $clickOnly ? '1' : '',
            'counting' => $counting,
        ], static fn (string $v): bool => $v !== ''));
    } catch (ValidationException $invalid) {
        $fieldErrors = array_values($invalid->getFieldErrors()) ?: [$invalid->getMessage()];
    } catch (\Throwable $failure) {
        error_log('Analyze platform claims report failed: ' . $failure->getMessage());
        $failed = true;
    }
}

$currency = is_array($report) ? (string) $report['currency'] : 'USD';
$money = static fn (?float $amount): string => $amount === null ? '&ndash;' : $e(dollar_format($amount, $currency));
$count = static fn (float|int $n): string => $e(number_format((float) $n, floor((float) $n) === (float) $n ? 0 : 2));
$times = static fn (?float $r): string => $r === null ? '&ndash;' : $e(number_format($r, 2)) . '&times;';

template_top('Platform Claims');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-bullseye"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Platform Claims</h1>
        <p class="p202-page-header__desc">Type what each ad platform says it drove. Prosper202 puts it beside the sales it counted from that traffic source, and shows how far the claims add up past what Prosper202 counted.</p>
    </div>
</div>

<?php if ($errors !== []) {
    echo p202_flash('bad', 'The range was not applied: ' . implode(' ', $errors) . ' The report still shows your previous range.');
} ?>
<?php if ($fieldErrors !== []) {
    echo p202_flash('bad', 'The claims were not checked. ' . implode(' ', $fieldErrors));
} ?>
<?php if ($failed || $sourcesFailed) {
    echo p202_flash('bad', 'The report could not be read. Try again in a moment; if it keeps happening, the server log says why.');
} ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'claims',
    'range' => $rangeSpec,
    'submit' => 'Check claims',
    'note' => 'Use the same dates as the platforms\' reports. Each platform counts by its own window, shown in the table.',
]); ?>

<?php if (!$sourcesFailed && $sources === []) { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">No traffic sources yet</strong>
        <div>Claims are checked per traffic source. Add your ad platforms under Setup › Traffic Sources first.</div>
    </div>
<?php } elseif ($sources !== []) { ?>
    <input type="hidden" form="claims" name="claims_form" value="1">
    <div class="p202-table-wrap mb-3">
        <table class="table p202-table" id="claims-input">
            <caption class="visually-hidden">What each ad platform claims for the range</caption>
            <thead>
                <tr>
                    <th scope="col">Traffic source</th>
                    <th scope="col" class="num">Claimed conversions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($sources as $source) {
                    $fieldId = 'claims-conv-' . $source['id']; ?>
                    <tr>
                        <td><label for="<?php echo $e($fieldId); ?>"><?php echo $e($source['name']); ?></label><?php echo $source['deleted'] ? ' <span class="text-secondary">(deleted)</span>' : ''; ?></td>
                        <td class="num"><input type="text" inputmode="decimal" class="form-control form-control-sm" form="claims" id="<?php echo $e($fieldId); ?>" name="conv[<?php echo (int) $source['id']; ?>]" value="<?php echo $e($typed['conv'][$source['id']] ?? ''); ?>" placeholder="Leave empty to skip"></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <?php // A set value is never folded out of sight: p202-ui.js would restore a remembered "closed" over `open`.
    $advancedSet = $typed['rev'] !== [] || $typed['view'] !== [] || $clickOnly || $counting !== 'every'; ?>
    <details class="p202-disclosure mb-3"<?php echo $advancedSet ? ' open' : ' data-p202-remember="claims-advanced"'; ?>>
        <summary>Advanced <span class="p202-disclosure__hint">claimed revenue, view-through, how the platforms count</span></summary>
        <div class="p202-disclosure__body">
            <div class="p202-table-wrap mb-3">
                <table class="table p202-table">
                    <caption class="visually-hidden">Claimed revenue and view-through for each traffic source</caption>
                    <thead>
                        <tr>
                            <th scope="col">Traffic source</th>
                            <th scope="col" class="num">Claimed revenue</th>
                            <th scope="col" class="num">Of which view-through</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sources as $source) { ?>
                            <tr>
                                <td><?php echo $e($source['name']); ?><?php echo $source['deleted'] ? ' <span class="text-secondary">(deleted)</span>' : ''; ?></td>
                                <td class="num"><input type="text" inputmode="decimal" class="form-control form-control-sm" form="claims" name="rev[<?php echo (int) $source['id']; ?>]" value="<?php echo $e($typed['rev'][$source['id']] ?? ''); ?>" aria-label="<?php echo $e($source['name'] . ': claimed revenue'); ?>"></td>
                                <td class="num"><input type="text" inputmode="decimal" class="form-control form-control-sm" form="claims" name="view[<?php echo (int) $source['id']; ?>]" value="<?php echo $e($typed['view'][$source['id']] ?? ''); ?>" aria-label="<?php echo $e($source['name'] . ': view-through conversions'); ?>"></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" form="claims" id="claims-click-only" name="click_only" value="1"<?php echo $clickOnly ? ' checked' : ''; ?>>
                <label class="form-check-label" for="claims-click-only">Count clicks only</label>
                <div class="form-text">Enter view-through for every claimed source, including 0 if it reports none.</div>
            </div>
            <fieldset class="mt-3">
                <legend class="form-label fs-6">The platforms count</legend>
                <div class="form-check">
                    <input class="form-check-input" type="radio" form="claims" id="claims-counting-every" name="counting" value="every"<?php echo $counting === 'every' ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="claims-counting-every">Every purchase</label>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="radio" form="claims" id="claims-counting-one" name="counting" value="one"<?php echo $counting === 'one' ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="claims-counting-one">One per click</label>
                </div>
                <div class="form-text">Match the platform's setting. Ads platforms count every purchase by default, so a click that bought twice is two sales on both sides. Choose one per click when the platform counts a conversion once per ad interaction, as for leads.</div>
            </fieldset>
        </div>
    </details>
    <input type="hidden" form="claims" name="claims_complete" value="1">
    <p><button type="submit" class="btn btn-primary" form="claims">Check claims</button></p>
    <script src="<?php echo $e(p202_own_asset_url('202-js/platform-claims.js', $base)); ?>" defer></script>
<?php } ?>

<?php if (is_array($report)) {
    $t = $report['totals'];
    $headline = match ($t['verdict']) {
        'over' => $t['claimed_sources_conversions'] === 0
            ? 'The platforms claim ' . $count($t['claimed']) . ' sales. Prosper202 counted none from those sources, and '
                . $count($t['other_conversions']) . ' from others: check that their conversions reach Prosper202.'
            : 'The platforms claim ' . $count($t['claimed']) . ' sales. Prosper202 counted ' . $count($t['claimed_sources_conversions'])
            . ' from those sources: ' . $times($t['over_claim']) . ', ' . $count($t['extra_conversions']) . ' more than Prosper202 counted.',
        'under' => 'The platforms claim ' . $count($t['claimed']) . ' sales, fewer than the ' . $count($t['claimed_sources_conversions'])
            . ' Prosper202 counted from those sources. A platform that cannot see every sale under-reports.',
        'matches' => 'The platforms claim ' . $count($t['claimed']) . ' sales, about the ' . $count($t['claimed_sources_conversions'])
            . ' Prosper202 counted from those sources.',
        default => 'Prosper202 counted no sales in this range, so there is nothing to compare the claims with.',
    }; ?>
    <p class="lead"><?php echo $headline; ?></p>
    <?php $otherCurrencies = \Prosper202\Conversion\Ledger\RevenueCurrencies::sentence($report['other_currencies'], $currency);
    if ($t['claimed_revenue'] !== null) { ?>
        <p class="form-text">Claimed revenue is compared as it was typed, in <?php echo $e($currency); ?>, the account's currency.<?php echo $otherCurrencies === '' ? '' : ' ' . $e($otherCurrencies); ?></p>
    <?php } elseif ($otherCurrencies !== '') { ?>
        <p class="form-text"><?php echo $e($otherCurrencies); ?></p>
    <?php } ?>
    <div class="p202-tiles mb-3">
        <div class="p202-tile<?php echo $t['verdict'] === 'over' ? ' is-bad' : ''; ?>">
            <div class="p202-tile__label">Claimed</div>
            <div class="p202-tile__value"><?php echo $count($t['claimed']); ?></div>
            <div class="p202-tile__sub"><?php echo $report['click_only'] ? 'clicks only' : 'as the platforms report them'; ?></div>
        </div>
        <div class="p202-tile">
            <div class="p202-tile__label">Prosper202 counted</div>
            <div class="p202-tile__value"><?php echo $count($t['claimed_sources_conversions']); ?></div>
            <div class="p202-tile__sub"><?php echo $report['counting'] === 'one' ? 'clicks that bought, from these sources' : 'purchases from these sources'; ?></div>
        </div>
        <div class="p202-tile">
            <div class="p202-tile__label">Over-claim</div>
            <div class="p202-tile__value"><?php echo $times($t['over_claim']); ?></div>
        </div>
        <div class="p202-tile is-muted">
            <div class="p202-tile__label">Other sales</div>
            <div class="p202-tile__value"><?php echo $count($t['other_conversions']); ?></div>
            <div class="p202-tile__sub">from sources not claimed, of <?php echo $count($t['conversions']); ?> in all</div>
        </div>
    </div>

    <div class="p202-table-wrap">
        <table class="table table-hover p202-table" id="claims-table">
            <caption class="visually-hidden">Each platform's claim beside Prosper202's count</caption>
            <thead>
                <tr>
                    <th scope="col">Traffic source</th>
                    <th scope="col" class="num">Claimed</th>
                    <th scope="col" class="num">Prosper202</th>
                    <th scope="col" class="num">Over-claim</th>
                    <th scope="col" class="num">Likely share</th>
                    <th scope="col" class="num">CPA claimed / real</th>
                    <th scope="col" class="num">ROAS claimed / real</th>
                    <th scope="col" class="num">From views</th>
                    <th scope="col">Default window</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($report['data'] as $row) { ?>
                    <tr>
                        <td><?php echo $e($row['name']); ?><?php echo $row['platform'] !== null && $row['platform'] !== $row['name'] ? ' <span class="text-secondary">(' . $e($row['platform']) . ')</span>' : ''; ?></td>
                        <td class="num"><?php echo $count($row['counted_conversions']); ?></td>
                        <td class="num"><?php echo $count($row['tracked_conversions']); ?></td>
                        <td class="num"><?php echo $times($row['over_claim']); ?></td>
                        <td class="num"><?php echo $row['likely_share'] === null ? '&ndash;' : $count($row['likely_share']) . ' <span class="text-secondary">(' . $count($row['likely_share_low']) . '&ndash;' . $count($row['likely_share_high']) . ')</span>'; ?></td>
                        <td class="num"><?php echo $money($row['cpa_claimed']); ?> / <?php echo $money($row['cpa_tracked']); ?></td>
                        <td class="num"><?php echo $row['roas_claimed'] === null ? '&ndash;' : $e(number_format($row['roas_claimed'], 2)); ?> / <?php echo $row['roas_tracked'] === null ? '&ndash;' : $e(number_format($row['roas_tracked'], 2)); ?></td>
                        <td class="num"><?php echo $row['view_share'] === null ? '&ndash;' : $e(number_format($row['view_share'] * 100, 0)) . '%'; ?></td>
                        <td><?php echo $e($row['platform_window'] ?? 'Not known'); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <p class="form-text">Over-claim is the claim divided by the sales Prosper202 counted from that traffic source. Likely share is what the claims alone suggest each platform drove if the sales they both claim were split evenly; the figures in brackets are the same share if the claims overlap as much, or as little, as they can, not a statistical interval. A source whose own count is far below it may be missing conversions in Prosper202. Claimed revenue is compared with Prosper202's revenue before refunds, because the platforms keep a sale they credited when it is refunded; CPA and ROAS on Prosper202's side are after refunds.</p>

    <details class="p202-disclosure mb-3" data-p202-remember="claims-why">
        <summary>Why the platforms claim more</summary>
        <div class="p202-disclosure__body">
            <ul class="mb-0">
                <li>Views counted as sales: Meta, Google, TikTok and LinkedIn credit some sales to people who only saw an ad.</li>
                <li>Different windows: each platform counts a sale if it came within its own days after a click or view, so two platforms can both claim one sale.</li>
                <li>Modeled conversions: platforms add estimated conversions they could not observe.</li>
                <li>Dates: Google Ads reports a conversion on the day of the click, not the sale.</li>
                <li>Time zones: Prosper202 counts days in your account's time zone, and each platform in its ad account's. Near the ends of the range a few sales can fall on different days.</li>
                <li>Counting: a platform set to count one conversion per click claims fewer than every purchase. Match it under Advanced.</li>
            </ul>
        </div>
    </details>
<?php } ?>

<?php template_bottom();
