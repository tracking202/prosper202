<?php

/**
 * Analyze › Test Planner: how big a split test has to be before it starts,
 * the day it can stop, and whether it has the power to answer by a deadline
 * (Prosper202\Stats\TestSizing).
 *
 * The figures are GET /reports/test-plan's, or, for a test that exists, GET
 * /landing-pages/{id}/test-plan's and /rotators/{id}/rules/{ruleId}/test-plan's
 * from all of its real clicks, from the same controller: it reads and refuses
 * every field, so this page only passes on what was typed. Opened with
 * nothing asked, it plans the test whose weights were set last, so a
 * person with a test sees its plan before typing anything.
 *
 * Plans are sized for the split test results' own call (TestSizing's
 * sequential rule): two-sided, the confidence split over the challengers.
 * one_sided is still read so a link carrying it is refused, not dropped.
 */

declare(strict_types=1);

use Api\V3\Controllers\TestPlansController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$text = static fn (string $name): string => isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
$fields = ['test', 'baseline', 'visitors_per_day', 'mde', 'variants', 'weights', 'confidence', 'power', 'one_sided', 'start', 'end', 'cost_per_visitor'];
$form = [];
foreach ($fields as $name) {
    $form[$name] = $text($name);
}
$asked = $text('plan') === '1';
$prefilled = false;

$planner = new TestPlansController($db, (int) ($_SESSION['user_own_id'] ?? 0));
$tests = [];
$testsError = false;
try {
    $tests = $planner->tests();
} catch (\Throwable $failure) {
    error_log('Test planner: the split tests could not be listed: ' . $failure->getMessage());
    $testsError = true;
}
$testKey = static fn (array $t): string => $t['kind'] === 'landing_page' ? 'lp:' . $t['id'] : 'rule:' . $t['id'] . ':' . $t['rule_id'];
$testNames = [];
foreach ($tests as $t) {
    $testNames[$testKey($t)] = $t['name'];
}
if (!$asked && !isset($_GET['test']) && $tests !== []) {
    $latest = $tests[0];
    foreach ($tests as $t) {
        if (($t['weights_set_at'] ?? 0) > ($latest['weights_set_at'] ?? 0)) {
            $latest = $t;
        }
    }
    $form['test'] = $testKey($latest);
    $asked = true;
    $prefilled = true;
}

$fieldErrors = [];
$refusal = '';
$answer = null;
$failed = false;
if ($asked) {
    $params = array_filter(
        array_diff_key($form, ['test' => true]),
        static fn (string $v): bool => $v !== ''
    );
    try {
        if ($form['test'] === '') {
            $answer = $planner->calculator($params);
        } elseif (preg_match('/^lp:([1-9][0-9]{0,9})$/D', $form['test'], $m) === 1) {
            unset($params['variants'], $params['weights']);
            $answer = $planner->landingPage((int) $m[1], $params);
        } elseif (preg_match('/^rule:([1-9][0-9]{0,9}):([1-9][0-9]{0,9})$/D', $form['test'], $m) === 1) {
            unset($params['variants'], $params['weights']);
            $answer = $planner->rotatorRule((int) $m[1], (int) $m[2], $params);
        } else {
            $fieldErrors['test'] = 'Choose one of the listed tests, or enter the figures yourself.';
        }
    } catch (ValidationException $invalid) {
        $fieldErrors = $invalid->getFieldErrors() ?: ['plan' => $invalid->getMessage()];
    } catch (ConflictException | NotFoundException $refused) {
        $refusal = $refused->getMessage();
    } catch (\Throwable $failure) {
        error_log('Test planner failed: ' . $failure->getMessage());
        $failed = true;
    }
    if ($prefilled && ($fieldErrors !== [] || $refusal !== '' || $failed)) {
        // Nobody asked: a test that cannot be planned yet (no clicks since
        // its weights were set) leaves the page as it opens, test selected.
        [$fieldErrors, $refusal, $failed, $answer] = [[], '', false, null];
    }
}
$plan = $answer['data']['plan'] ?? null;
$fromTest = $answer !== null && isset($answer['data']['test']);

$labels = [
    'test' => 'Plan from', 'baseline' => 'Conversion rate now', 'visitors_per_day' => 'Visitors a day', 'mde' => 'Smallest lift worth finding',
    'variants' => 'Versions', 'weights' => 'Weights', 'confidence' => 'Confidence', 'power' => 'Power', 'one_sided' => 'One-sided',
    'start' => 'Start', 'end' => 'Must end by', 'cost_per_visitor' => 'Cost per visitor', 'plan' => 'Plan',
];
$pct = static fn (?float $x, int $places = 1): string => $x === null ? '–' : number_format($x * 100, $places) . '%';
// A setting as it was entered (99.5% is not 100%): up to two places, no trailing zeros.
$setting = static fn (float $x): string => rtrim(rtrim(number_format($x * 100, 2, '.', ''), '0'), '.') . '%';
$count = static fn (float|int $n): string => number_format((float) $n);
$day = static fn (string $ymd): string => date('D M j, Y', (int) strtotime($ymd . ' 12:00:00'));
$statusText = ['ok' => 'A sensible length', 'warn' => 'Long: over 4 weeks', 'bad' => 'Too long: over 8 weeks'];
$statusTone = ['ok' => ' is-good', 'warn' => '', 'bad' => ' is-bad'];
$input = static function (string $name, string $label, string $hint, string $placeholder = '') use ($e, $form, $fieldErrors): string {
    $error = $fieldErrors[$name] ?? '';
    return '<div class="mb-3"><label class="form-label" for="tp-' . $name . '">' . $e($label) . '</label>'
        . '<input type="text" inputmode="decimal" class="form-control' . ($error !== '' ? ' is-invalid' : '') . '" id="tp-' . $name . '" name="' . $name . '" value="' . $e($form[$name]) . '"'
        . ($placeholder !== '' ? ' placeholder="' . $e($placeholder) . '"' : '') . ' aria-describedby="tp-' . $name . '-hint">'
        . ($error !== '' ? '<div class="invalid-feedback">' . $e($error) . '</div>' : '')
        . '<div class="form-text" id="tp-' . $name . '-hint">' . $e($hint) . '</div></div>';
};

template_top('Test Planner');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-hourglass-split"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Test Planner</h1>
        <p class="p202-page-header__desc">How many visitors and days a split test needs before it starts, the day it can stop, and whether it can answer by a deadline. Pick one of your tests and its own traffic fills the figures in.</p>
    </div>
</div>

<?php if ($fieldErrors !== []) {
    echo p202_flash('bad', 'The test was not planned. ' . implode(' ', array_map(
        static fn (string $f, string $m): string => ($labels[$f] ?? $f) . ': ' . rtrim($m, '.') . '.',
        array_keys($fieldErrors),
        $fieldErrors
    )));
} elseif ($refusal !== '') {
    echo p202_flash('bad', $refusal);
} elseif ($failed) {
    echo p202_flash('bad', 'The plan could not be worked out just now. Try again in a moment; if it keeps happening, the server log says why.');
} ?>

<div class="row g-4">
    <div class="col-lg-5">
        <form class="p202-panel" action="<?php echo $e(rtrim(get_absolute_url(), '/') . '/tracking202/analyze/test_planner.php'); ?>" method="get">
            <input type="hidden" name="plan" value="1">
            <div class="p202-panel__head"><h2 class="p202-panel__title">The test</h2></div>
            <div class="p202-panel__body">
                <div class="mb-3">
                    <label class="form-label" for="tp-test">Plan from</label>
                    <select class="form-select<?php echo isset($fieldErrors['test']) ? ' is-invalid' : ''; ?>" id="tp-test" name="test" aria-describedby="tp-test-hint">
                        <option value=""<?php echo $form['test'] === '' ? ' selected' : ''; ?>>Figures I enter (a test not set up yet)</option>
                        <?php if ($form['test'] !== '' && !isset($testNames[$form['test']])) { ?>
                            <option value="<?php echo $e($form['test']); ?>" selected><?php echo $e($form['test']); ?> (not one of your tests)</option>
                        <?php } ?>
                        <?php foreach ($tests as $t) {
                            $key = $testKey($t); ?>
                            <option value="<?php echo $e($key); ?>"<?php echo $form['test'] === $key ? ' selected' : ''; ?>><?php echo $e(($t['kind'] === 'landing_page' ? 'Landing page: ' : 'Rotator: ') . $t['name']); ?></option>
                        <?php } ?>
                    </select>
                    <?php if (isset($fieldErrors['test'])) { ?><div class="invalid-feedback"><?php echo $e($fieldErrors['test']); ?></div><?php } ?>
                    <div class="form-text" id="tp-test-hint"><?php echo $testsError
                        ? 'Your split tests could not be listed just now; you can still enter the figures.'
                        : 'A landing page split test or a rotator rule with two destinations or more. Its rate, traffic, versions and weights come from its real clicks; anything you type below replaces them.'; ?></div>
                </div>
                <?php echo $input('baseline', 'Conversion rate now (%)', 'The rate the control converts at, as a percent: 3.2 for 3.2%.', '3.2'); ?>
                <?php echo $input('visitors_per_day', 'Visitors a day', 'All versions together.', '4000'); ?>
                <?php echo $input('mde', 'Smallest lift worth finding (%)', 'A percent of the rate now: 10 finds 3.2% becoming 3.52%. Smaller lifts take much longer.', '10'); ?>
                <details class="p202-disclosure mb-3"<?php echo array_intersect_key($fieldErrors, array_flip(['variants', 'weights', 'confidence', 'power', 'start', 'end', 'cost_per_visitor'])) !== [] ? ' open' : ''; ?>>
                    <summary>Advanced <span class="p202-disclosure__hint">versions, weights, confidence, dates, cost</span></summary>
                    <div class="p202-disclosure__body">
                        <?php echo $input('variants', 'Versions', 'Counting the control, 2 to 10. A test you picked above uses its own.', '2'); ?>
                        <?php echo $input('weights', 'Weights', 'Each version\'s share, control first: 70,30. The smallest share sets the pace.', '50,50'); ?>
                        <?php echo $input('confidence', 'Confidence (%)', 'How sure a winner must be: the split test results read it the same way.', '95'); ?>
                        <?php echo $input('power', 'Power (%)', 'The chance of catching the lift if it is real.', '80'); ?>
                        <?php echo $input('start', 'Start (YYYY-MM-DD)', 'Today unless given; a test you picked above starts at its first click.'); ?>
                        <?php echo $input('end', 'Must end by (YYYY-MM-DD)', 'Checks whether the test has the power to answer by then.'); ?>
                        <?php echo $input('cost_per_visitor', 'Cost per visitor', 'To price the test, in your account\'s currency.'); ?>
                    </div>
                </details>
                <div class="p202-form-actions">
                    <button type="submit" class="btn btn-primary">Plan the test</button>
                </div>
            </div>
        </form>
    </div>
    <div class="col-lg-7">
        <?php if ($plan === null) { ?>
            <div class="p202-empty">
                <i class="bi bi-hourglass-split p202-empty__icon"></i>
                <strong class="p202-empty__title">No plan yet</strong>
                <div>Enter the rate a test starts from and its traffic, or pick one of your tests.</div>
            </div>
        <?php } else {
            $data = $answer['data']; ?>
            <?php if ($fromTest) { ?>
                <p class="mb-2">From <?php echo $e($testNames[$form['test']] ?? 'the test'); ?>'s real clicks<?php
                    echo isset($data['measured']['first_click_at']) && $data['measured']['first_click_at'] !== null ? ' since ' . $e(date('M j, Y', (int) $data['measured']['first_click_at'])) : ''; ?>:
                    a rate of <?php echo $pct($plan['baseline_rate'], 2); ?> (<?php echo $data['source']['baseline'] === 'measured' ? 'measured' : 'as you entered it'; ?>)
                    and <?php echo $count(round($plan['visitors_per_day'])); ?> visitors a day (<?php echo $data['source']['visitors_per_day'] === 'measured' ? 'measured' : 'as you entered it'; ?>),
                    split <?php echo $e(implode(' / ', array_map(static fn (array $v): string => (string) $v['weight'], array_filter($data['versions'], static fn (array $v): bool => $v['tested'])))); ?>.</p>
            <?php } ?>
            <div class="p202-tiles mb-3">
                <div class="p202-tile">
                    <div class="p202-tile__label">Visitors each version needs</div>
                    <div class="p202-tile__value"><?php echo $count($plan['visitors_needed_per_variant']); ?></div>
                    <div class="p202-tile__sub"><?php echo $count($plan['visitors_needed']); ?> in all</div>
                </div>
                <div class="p202-tile<?php echo $statusTone[$plan['status']]; ?>">
                    <div class="p202-tile__label">Run it for</div>
                    <div class="p202-tile__value"><?php echo (int) $plan['weeks']; ?> week<?php echo $plan['weeks'] === 1 ? '' : 's'; ?></div>
                    <div class="p202-tile__sub"><?php echo $e($statusText[$plan['status']]); ?></div>
                </div>
                <?php if (isset($plan['planned_end'])) { ?>
                    <div class="p202-tile">
                        <div class="p202-tile__label">Can stop on</div>
                        <div class="p202-tile__value"><?php echo $e(date('M j, Y', (int) strtotime($plan['planned_end'] . ' 12:00:00'))); ?></div>
                        <div class="p202-tile__sub">started <?php echo $e($day($plan['start'])); ?></div>
                    </div>
                <?php } ?>
                <?php if ($plan['cost_per_visitor'] > 0) { ?>
                    <div class="p202-tile is-muted">
                        <div class="p202-tile__label">Traffic cost</div>
                        <div class="p202-tile__value"><?php echo $e(number_format((float) $plan['cost_planned'], 2)); ?></div>
                        <div class="p202-tile__sub">for <?php echo $count($plan['visitors_planned']); ?> visitors</div>
                    </div>
                <?php } ?>
            </div>
            <p>Run it whole weeks, so every weekday counts the same. Stopped on <?php echo isset($plan['planned_end']) ? $e($day($plan['planned_end'])) : 'that day'; ?>,
                its chance of catching a <?php echo $pct($plan['mde'], 0); ?> lift
                (<?php echo $pct($plan['baseline_rate'], 2); ?> to <?php echo $pct($plan['baseline_rate'] + $plan['absolute_lift'], 2); ?>) is at least <?php echo $pct($plan['at_planned_end']['power'], 0); ?>.
                The split test results can be read every day: they call a winner only once it holds however often they are read, so a lift larger than this one can be called sooner.</p>

            <?php if (isset($plan['power_check'])) {
                $check = $plan['power_check']; ?>
                <div class="p202-panel mb-3">
                    <div class="p202-panel__head"><h3 class="p202-panel__title">Ending by <?php echo $e($day($check['end'])); ?></h3></div>
                    <div class="p202-panel__body">
                        <p class="mb-0"><?php echo $check['enough']
                            ? 'Enough: ' . $check['days'] . ' days give each version ' . $count($check['visitors_per_variant']) . ' visitors, a ' . $pct($check['power'], 0) . ' chance of catching the lift.'
                            : 'Not enough: ' . $check['days'] . ' days give each version ' . $count($check['visitors_per_variant']) . ' visitors, only a ' . $pct($check['power'], 0) . ' chance of catching a ' . $pct($plan['mde'], 0) . ' lift. By then it can only catch a lift of ' . $pct($check['detectable_lift'], 0) . ' or more.'; ?>
                            <?php echo $check['whole_weeks'] ? '' : ' It is not a whole number of weeks, so some weekdays count more than others.'; ?></p>
                    </div>
                </div>
            <?php } ?>

            <?php if (isset($plan['progress'])) {
                $progress = $plan['progress']; ?>
                <div class="p202-panel mb-3">
                    <div class="p202-panel__head"><h3 class="p202-panel__title">So far</h3></div>
                    <div class="p202-panel__body">
                        <p class="mb-0"><?php echo $progress['more_visitors_per_variant'] === 0
                            ? 'Every version has the visitors it needs: the test can be read now.'
                            : 'The version with the fewest visitors has ' . $count($progress['visitors_per_variant']) . ' of its ' . $count($plan['visitors_needed_per_variant']) . ' visitors (' . $pct($progress['share_of_needed'], 1) . '). At this pace, all versions will have enough visitors in ' . $count($progress['more_days']) . ' more day' . ($progress['more_days'] === 1 ? '' : 's') . (isset($progress['enough_visitors_on']) ? ', on ' . $day($progress['enough_visitors_on']) : '') . '.'; ?></p>
                    </div>
                </div>
            <?php } ?>

            <?php $faster = $plan['faster']; ?>
            <h3 class="h6 mt-3">To finish sooner</h3>
            <ul class="mb-3">
                <li>In 2 weeks it can catch a lift of <?php echo $pct($faster['detectable_lift_in_2_weeks'], 0); ?>; in 4 weeks, <?php echo $pct($faster['detectable_lift_in_4_weeks'], 0); ?>.</li>
                <li>To finish in 4 weeks at this lift, it needs <?php echo $count($faster['visitors_per_day_for_4_weeks']); ?> visitors a day.</li>
                <?php if (isset($faster['two_variants'])) { ?>
                    <li>With only the control and one challenger: <?php echo (int) $faster['two_variants']['weeks']; ?> weeks.</li>
                <?php } ?>
                <?php if (isset($faster['looser'])) { ?>
                    <li>At 90% confidence, read the same way in the results: <?php echo (int) $faster['looser']['weeks']; ?> weeks.</li>
                <?php } ?>
            </ul>

            <?php $shown = [1, 2, 3, 4, 6, 8, 12, 16, 26, 52, $plan['weeks']];
            $marks = array_values(array_filter($plan['curve'], static fn (array $p): bool => $p['day'] % 7 === 0 && in_array(intdiv($p['day'], 7), $shown, true))); ?>
            <div class="p202-table-wrap">
                <table class="table p202-table">
                    <caption class="visually-hidden">The smallest lift the test can catch if it stops after each week</caption>
                    <thead><tr><th scope="col">Stop after</th><th scope="col" class="num">Visitors each</th><th scope="col" class="num">Smallest lift it can catch</th></tr></thead>
                    <tbody>
                        <?php foreach ($marks as $p) { ?>
                            <tr<?php echo $p['day'] === $plan['days'] ? ' class="table-active"' : ''; ?>>
                                <td><?php echo (int) ($p['day'] / 7); ?> week<?php echo $p['day'] === 7 ? '' : 's'; ?></td>
                                <td class="num"><?php echo $count(floor($plan['visitors_per_variant_per_day'] * $p['day'])); ?></td>
                                <td class="num"><?php echo $pct($p['detectable_lift'], 1); ?></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
            <p class="form-text">Sized for the split test results' own test, one that can be read every day: <?php echo $setting(1 - $plan['settings']['alpha']); ?> confidence and <?php echo $setting($plan['settings']['power']); ?> power, two-sided<?php echo $plan['settings']['comparisons'] > 1 ? ', each of the ' . (int) $plan['settings']['comparisons'] . ' challengers held to ' . $pct($plan['settings']['alpha_each'], 2) . ' (Bonferroni)' : ''; ?>, and no call before a week and 30 conversions a version. Lifts are relative to the rate now.</p>
        <?php } ?>
    </div>
</div>

<?php template_bottom();
