<?php

/**
 * Overview › Pacing: where this month's spend lands at today's pace.
 *
 * Against a monthly budget it gives the chance of going over and the average
 * daily budget for the days left that lands the month on it; with a target
 * cost per sale, the daily spend that keeps the month at that target where
 * it binds first. The figures are GET /reports/pacing's, from the same
 * controller (Prosper202\Report\Pacing says how they are worked out).
 *
 * The month is the current one, so the page has no date range: its own small
 * form, read by the controller, which refuses a bad value by name.
 */

declare(strict_types=1);

use Api\V3\Controllers\PacingController;
use Api\V3\Exception\ValidationException;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\DataScope;
use Prosper202\Report\Pacing\PaceEngine;

include_once dirname(__DIR__, 2) . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/overview/pacing.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

/** The form's fields, as the controller names them; anything else in the URL is not passed on. */
const P202_PACING_FIELDS = ['ppc_network_id', 'budget', 'target_cpa', 'daily_budget', 'platform'];

$asked = [];
$unread = [];
foreach (P202_PACING_FIELDS as $field) {
    if (!isset($_GET[$field])) {
        continue;
    }
    if (!is_string($_GET[$field])) {
        $unread[] = str_replace('_', ' ', $field);
    } elseif (trim($_GET[$field]) !== '') {
        $asked[$field] = trim($_GET[$field]);
    }
}

// Whose clicks: the signed-in account's, as the other reports read them.
$accountId = DataScope::userId();
$report = null;
$problem = null;
$sources = [];
if ($accountId === null) {
    $problem = 'Pacing is worked out for one account\'s spend; this session reads every account\'s clicks.';
} else {
    try {
        $conn = new Connection($db);
        $stmt = $conn->prepareRead('SELECT ppc_network_id, ppc_network_name FROM 202_ppc_networks
            WHERE user_id = ? AND ppc_network_deleted = 0 ORDER BY ppc_network_name, ppc_network_id');
        $conn->bind($stmt, 'i', [$accountId]);
        $sources = $conn->fetchAll($stmt);
        if ($unread !== []) {
            throw new ValidationException('Pacing', array_fill_keys($unread, 'it takes one value'));
        }
        // With no budget entered, plan against last month's spend, labelled as such.
        $answer = (new PacingController($db, $accountId, null, null, true))->pacing($asked);
        $report = $answer['data'] + array_intersect_key($answer, ['spend_ledger' => true]);
    } catch (ValidationException $refused) {
        $problem = 'That was not shown: ' . implode(' ', array_map(
            static fn (string $field, string $why): string => str_replace('_', ' ', $field) . ': ' . $why . '.',
            array_keys($refused->getFieldErrors()),
            $refused->getFieldErrors()
        ));
    } catch (\Throwable $failure) {
        error_log('Pacing page failed: ' . $failure->getMessage());
        $problem = 'The report could not be read. Try again in a moment;'
            . ' if it keeps happening, the server log says why.';
    }
}

$shown = static fn (string $field, string $default): string => $asked[$field] ?? $default;
$selected = static fn (bool $is): string => $is ? ' selected' : '';
$currency = is_array($report) ? (string) $report['currency'] : 'USD';
$money = static fn (mixed $v): string => $v === null ? '&ndash;' : $e(dollar_format((float) $v, $currency));
$count = static fn (mixed $v): string => $e(number_format((float) $v, 0));
$percent = static fn (float $v): string => $e(number_format($v * 100, 0) . '%');
$days = static fn (int $n): string => $n === 1 ? '1 day' : $n . ' days';
$monthName = is_array($report) ? $e((new DateTimeImmutable($report['month']['start']))->format('F')) : '';
$weekdays = [
    'mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun',
];

template_top('Pacing');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-speedometer2"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Pacing</h1>
        <p class="p202-page-header__desc">Where this month's spend lands at today's pace, and the daily budget
            for the days left that lands it on your budget and your target cost per sale.</p>
    </div>
</div>

<form method="get" action="<?php echo $e($self); ?>" class="mb-3" id="pacing-form">
    <div class="p202-toolbar mb-2">
        <label class="form-label mb-0" for="pacing-source">Traffic source</label>
        <select class="form-select form-select-sm w-auto" id="pacing-source" name="ppc_network_id">
            <option value="">All</option>
            <?php foreach ($sources as $source) {
                $sourceId = (string) $source['ppc_network_id']; ?>
                <option value="<?php echo $e($sourceId); ?>"<?php
                    echo $selected($shown('ppc_network_id', '') === $sourceId); ?>><?php
                    echo $e($source['ppc_network_name']); ?></option>
            <?php } ?>
            <option value="none"<?php
                echo $selected($shown('ppc_network_id', '') === 'none'); ?>>No traffic source</option>
        </select>
        <label class="form-label mb-0" for="pacing-budget">Monthly budget</label>
        <input class="form-control form-control-sm w-auto" type="text" inputmode="decimal" id="pacing-budget"
            name="budget" placeholder="<?php echo $e(is_array($report) && ($report['budget_source'] ?? null) === 'last_month'
                ? 'last month: ' . number_format((float) $report['budget'], 2, '.', '') : 'e.g. 45000'); ?>"
            value="<?php echo $e($shown('budget', '')); ?>">
        <label class="form-label mb-0" for="pacing-target">Target cost per sale</label>
        <input class="form-control form-control-sm w-auto" type="text" inputmode="decimal" id="pacing-target"
            name="target_cpa" placeholder="optional" value="<?php echo $e($shown('target_cpa', '')); ?>">
        <button type="submit" class="btn btn-primary btn-sm">Show</button>
    </div>
    <details class="p202-disclosure" data-p202-remember="pacing-advanced">
        <summary>Advanced <span class="p202-disclosure__hint">the daily budget set now, and whose budget
            rules apply</span></summary>
        <div class="p202-disclosure__body">
            <div class="row g-3">
                <div class="col-sm-4">
                    <label class="form-label" for="pacing-daily">Current daily budget</label>
                    <input class="form-control form-control-sm" type="text" inputmode="decimal" id="pacing-daily"
                        name="daily_budget" placeholder="optional"
                        value="<?php echo $e($shown('daily_budget', '')); ?>">
                    <div class="form-text">With budget rules below, the forecast holds each day and the month to
                        the platform's caps on it.</div>
                </div>
                <div class="col-sm-8">
                    <label class="form-label" for="pacing-platform">Budget rules</label>
                    <select class="form-select form-select-sm" id="pacing-platform" name="platform">
                        <?php foreach (PaceEngine::RULES as $ruleId => $rule) { ?>
                            <option value="<?php echo $e($ruleId); ?>"<?php
                                echo $selected($shown('platform', 'none') === $ruleId); ?>><?php
                                echo $e($rule['label']); ?></option>
                        <?php } ?>
                    </select>
                    <div class="form-text"><?php
                        echo $e(PaceEngine::RULES[$shown('platform', 'none')]['note'] ?? ''); ?></div>
                </div>
            </div>
        </div>
    </details>
</form>

<?php if ($problem !== null || $report === null) { ?>
    <?php echo p202_flash('bad', $problem ?? 'The report could not be read.'); ?>
<?php } elseif (!$report['tracked']) { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">No clicks to pace</strong>
        <div>Nothing came in over the last <?php echo $e(PaceEngine::HISTORY_DAYS); ?> days<?php
            echo isset($asked['ppc_network_id']) ? ' from this traffic source' : ''; ?>.</div>
        <div class="p202-empty__action"><a class="btn btn-primary btn-sm"
            href="<?php echo $e($base . '/tracking202/setup/get_trackers.php'); ?>">Get tracking links</a></div>
    </div>
<?php } else { ?>
    <?php
    $month = $report['month'];
    $f = $report['forecast'];
    $plan = $report['plan'];
    $target = $report['target'];
    $budget = $report['budget'];
    $range = $money($f['spend']['low']) . ' and ' . $money($f['spend']['high']);
    $assumed = $report['budget_source'] === 'last_month';
    if ($budget === null) {
        $headline = $monthName . ' is heading for about ' . $money($f['spend']['mid']) . '.';
        $lead = 'About 8 times in 10 the month ends between ' . $range . ' if nothing changes.'
            . ' Add your monthly budget to see the daily budget that lands on it.';
    } else {
        $gap = abs($f['spend']['mid'] - $budget);
        $headline = match ($report['verdict']) {
            'on_budget' => $monthName . ' is on pace to land on budget.',
            'over' => $monthName . ' is on pace to finish ' . $money($gap) . ' over budget.',
            default => $monthName . ' is on pace to finish ' . $money($gap) . ' under budget.',
        };
        $over = $f['chance_over_budget'];
        $chance = match (true) {
            $over < 0.05 => 'Under 1 in 20 chance of going over.',
            $over > 0.95 => 'It goes over in almost every run.',
            default => $percent($over) . ' chance of going over.',
        };
        $lead = 'If nothing changes, about 8 times in 10 the month ends between ' . $range
            . ' against ' . ($assumed ? 'last month\'s spend of ' : '') . $money($budget) . '. ' . $chance
            . ($assumed ? ' No budget was entered, so last month\'s spend stands in for one: enter yours above.' : '');
        if ($assumed) {
            $headline = str_replace('budget.', 'last month\'s spend.', $headline);
        }
    }
    $flagged = static fn (string $flag): bool => $plan !== null && in_array($flag, $plan['flags'], true);
    $platformLabel = $e($report['platform']['label']);
    $targetCpa = $money($report['target_cpa']);
    ?>
    <?php if (isset($report['spend_ledger'])) {
        echo p202_spend_ledger_note($report['spend_ledger'] + ['currency' => $currency], false);
    } ?>

    <h2 class="h4"><?php echo $headline; ?></h2>
    <p><?php echo $lead; ?></p>

    <div class="p202-table-wrap">
        <table class="table p202-table" id="pacing-figures">
            <caption class="visually-hidden">The month so far and where it lands at today's pace</caption>
            <thead>
                <tr>
                    <th scope="col"></th>
                    <th scope="col" class="num">So far (<?php echo $e($days($month['days_done'])); ?>)</th>
                    <th scope="col" class="num">Month end, if nothing changes</th>
                    <th scope="col" class="num">8 times in 10</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <th scope="row">Spend</th>
                    <td class="num"><?php echo $money($report['so_far']['spend_expected']);
                        if (abs($report['so_far']['spend_expected'] - $report['so_far']['spend']) >= 0.01) { ?>
                            <div class="form-text"><?php echo $money($report['so_far']['spend']); ?> recorded; spend
                                data is complete through <?php echo $e($report['so_far']['spend_complete_through']); ?></div>
                        <?php } ?></td>
                    <td class="num"><?php echo $money($f['spend']['mid']); ?></td>
                    <td class="num"><?php
                        echo $money($f['spend']['low']); ?> &ndash; <?php echo $money($f['spend']['high']); ?></td>
                </tr>
                <tr>
                    <th scope="row">Conversions</th>
                    <td class="num"><?php echo $count($report['so_far']['conversions_expected']);
                        if ($report['so_far']['conversions_to_come'] >= 0.5) { ?>
                            <div class="form-text"><?php echo $count($report['so_far']['conversions']); ?> in,
                                about <?php echo $count($report['so_far']['conversions_to_come']); ?> still to come</div>
                        <?php } ?></td>
                    <td class="num"><?php echo $count($f['conversions']['mid']); ?></td>
                    <td class="num"><?php
                        echo $count($f['conversions']['low']); ?> &ndash; <?php
                        echo $count($f['conversions']['high']); ?></td>
                </tr>
                <tr>
                    <th scope="row">Cost per sale</th>
                    <td class="num"><?php echo $money($report['so_far']['cpa']); ?></td>
                    <td class="num"><?php echo $money($f['cpa']); ?></td>
                    <td class="num"></td>
                </tr>
                <?php if ($report['so_far']['revenue'] !== null || $f['revenue'] !== null) { ?>
                    <tr>
                        <th scope="row">Revenue</th>
                        <td class="num"><?php echo $money($report['so_far']['revenue']); ?></td>
                        <td class="num"><?php echo $money($f['revenue']); ?></td>
                        <td class="num"></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>

    <?php if ($plan !== null) { ?>
        <h2 class="h5 mt-4">The daily budget for the rest of <?php echo $monthName; ?></h2>
        <ul>
            <?php if ($plan['set_by'] === 'budget_spent') { ?>
                <li><strong>The budget is already spent.</strong>
                    You've spent <?php echo $money($report['so_far']['spend']); ?> of <?php echo $money($budget); ?><?php
                    echo $plan['remaining'] < -0.005 ? ', ' . $money(-$plan['remaining']) . ' over' : ''; ?>. Pause or cut to the minimum for the last
                    <?php echo $e($days($plan['days_left'])); ?>, or agree the overage now.</li>
            <?php } else { ?>
                <?php $change = $plan['change_vs_last_7_days']; ?>
                <li>
                    <strong>Set the average daily budget to <?php echo $money($plan['daily_budget']); ?>.</strong>
                    <?php if ($plan['set_by'] === 'target') { ?>
                        That keeps the month at your <?php echo $targetCpa; ?> cost per sale.
                        The full budget pace would be <?php echo $money($plan['even_pace']); ?> a day.
                    <?php } else { ?>
                        That spends the <?php echo $money($plan['remaining']); ?> left over
                        <?php echo $e($days($plan['days_left'])); ?>, today included.
                    <?php } ?>
                    <?php if ($change !== null && abs($change) < 0.03) { ?>
                        It's about what you've spent a day this past week.
                    <?php } elseif ($change !== null) { ?>
                        It's <?php echo $percent(abs($change)); ?> <?php echo $change > 0 ? 'more' : 'less'; ?>
                        than you've spent a day this past week (<?php
                        echo $money($report['pace']['last_7_days']); ?>).
                    <?php } ?>
                </li>
                <?php if ($flagged('platform_caps_month')) { ?>
                    <li><strong><?php echo $platformLabel; ?> won't let the month overshoot.</strong>
                        Change the budget today and the rest of the month is capped at
                        <?php echo $money($plan['daily_budget']); ?> times
                        <?php echo $e($days($plan['days_left'])); ?>, so the month can't pass
                        <?php echo $money($plan['month_cap']); ?>.
                        Any one day can still spend up to <?php echo $money($plan['day_cap']); ?>.</li>
                <?php } ?>
                <?php if ($flagged('day_can_run_over')) { ?>
                    <li><strong>Meta can run a day over.</strong>
                        A day can spend up to about <?php echo $money($plan['day_cap']); ?>, and Meta states no
                        monthly cap for daily budgets. Check pacing again in a week, or switch to a lifetime budget
                        that ends on the last day of the month.</li>
                <?php } ?>
                <?php if ($flagged('not_budget_limited')) { ?>
                    <li><strong>A higher budget may not spend.</strong>
                        You're spending <?php echo $percent($report['share_of_daily_budget']); ?> of your current
                        <?php echo $money($report['daily_budget']); ?> daily budget, so the budget isn't what's
                        holding spend back. To spend more, widen targeting or raise bids, then raise the budget.</li>
                <?php } ?>
                <?php if ($flagged('big_jump')) { ?>
                    <li><strong>That's more than double your recent pace.</strong>
                        Doubling spend in a few days usually costs more per sale.
                        Consider moving part of the budget to next month instead.</li>
                <?php } ?>
            <?php } ?>
            <?php if ($flagged('daily_budget_holds_forecast')) { ?>
                <li><strong>Your current daily budget is holding the forecast down.</strong>
                    <?php echo $platformLabel; ?> caps
                    <?php echo $f['month_cap'] !== null ? 'the month at ' . $money($f['month_cap']) . ' and' : ''; ?>
                    a day at <?php echo $money($f['day_cap']); ?> on your
                    <?php echo $money($report['daily_budget']); ?> daily budget. Those caps stopped spend in
                    <?php echo $percent($f['capped_share']); ?> of the simulated months, so the forecast above
                    already allows for them.</li>
            <?php } ?>
        </ul>
    <?php } ?>

    <?php if ($target !== null) { ?>
        <h2 class="h5 mt-4">Your <?php echo $targetCpa; ?> target cost per sale</h2>
        <ul>
            <?php if ($target['state'] === 'no_conversions') { ?>
                <li>No conversions in the last 42 days, so there's nothing to judge the target by.</li>
            <?php } elseif ($target['state'] === 'no_recent_spend') { ?>
                <li>Nothing was spent in the last 7 days, so there's no pace to judge the target by.</li>
            <?php } else { ?>
                <li>
                    <?php if ($target['state'] === 'out_of_reach') { ?>
                        <strong>The month can't get <?php echo $plan !== null ? 'to target within the budget' : 'back to target'; ?>.</strong>
                        <?php if ($report['so_far']['cpa'] === null) { ?>
                            No sales yet this month, on <?php echo $money($report['so_far']['spend']); ?> spent.
                        <?php } else { ?>
                            You're at <?php echo $money($report['so_far']['cpa']); ?> per sale so far.
                        <?php } ?>
                        The lowest the month can land is near
                        <?php echo $money($target['best_month_cpa']); ?> per sale, at about
                        <?php echo $money($target['best_daily_spend']); ?> a day.
                        <?php echo $plan !== null
                            ? 'No daily spend within the budget gets it to ' . $targetCpa . ', only a better rate does'
                            : 'No daily spend up to three times your recent pace gets it to ' . $targetCpa; ?>:
                        cut the costliest campaigns and judge next month on the target.
                    <?php } elseif ($target['state'] === 'budget_spent') { ?>
                        <strong>The target has nothing left to limit.</strong>
                        The month's budget is used up, so the plan above decides what to do next.
                    <?php } elseif ($target['state'] === 'not_limiting') { ?>
                        <strong>The target isn't what limits you.</strong>
                        Even at <?php echo $money($target['daily_spend']); ?> a day the month stays under <?php echo $targetCpa; ?> per sale.
                    <?php } elseif ($target['state'] === 'on_target') { ?>
                        <strong>Spending the budget keeps you under <?php echo $targetCpa; ?>.</strong>
                        At <?php echo $money($plan['even_pace'] ?? null); ?> a day the month lands near
                        <?php echo $money($target['month_cpa_at_budget']); ?> per sale, with about
                        <?php echo $count($target['conversions_at_budget']); ?> conversions.
                        You could go up to about <?php echo $money($target['daily_spend']); ?> a day before the month
                        passes your target.
                    <?php } else {
                        $low = $target['daily_spend_low'];
                        $high = $target['daily_spend_high'];
                        $likely = $low === null || $high === null
                            ? ' (a rough figure, so check again in a week)'
                            : ' (likely ' . $money(min($low, $high)) . ' to ' . $money(max($low, $high)) . ')';
                        $unspent = $budget !== null
                            ? ', leaving ' . $money($budget - $target['spend_at_daily_spend'])
                                . ' of the budget unspent'
                            : '';
                        ?>
                        <strong>Hold at <?php echo $money($target['daily_spend']); ?> a day.</strong>
                        <?php if ($target['month_cpa_at_budget'] !== null) { ?>
                            Spending the full budget would take the month to about
                            <?php echo $money($target['month_cpa_at_budget']); ?> per sale.
                        <?php } ?>
                        At <?php echo $money($target['daily_spend']); ?> a day<?php echo $likely; ?>
                        it lands on <?php echo $targetCpa; ?> with about
                        <?php echo $count($target['conversions_at_daily_spend']); ?> conversions<?php
                        echo $unspent; ?>.
                    <?php } ?>
                </li>
                <li>
                    <strong>The next sale costs more than the average one.</strong>
                    At today's pace your average is <?php echo $money($report['pace']['cost_per_sale']); ?> per sale,
                    but the extra sales from spending a bit more cost about
                    <?php echo $money($target['next_sale_cost']); ?> each<?php
                    echo $report['elasticity']['from_data']
                        ? ''
                        : ' (a typical rate; your days don\'t vary enough in spend to measure your own)'; ?>.
                    <?php if ($target['rough']) { ?>
                        The budget pace is far from your recent spend, so treat these numbers as rough.
                    <?php } ?>
                </li>
            <?php } ?>
        </ul>
    <?php } ?>

    <?php if ($plan !== null && $plan['schedule'] !== []) { ?>
        <h2 class="h5 mt-4">Spend to expect each day</h2>
        <p class="form-text">Once your weekday pattern plays out at the daily budget above. Platforms move spend
            between days on their own; the average is what you set.</p>
        <div class="p202-table-wrap">
            <table class="table table-hover p202-table" id="pacing-schedule">
                <caption class="visually-hidden">Each day left this month: the spend to expect, and the month's
                    spend through that day</caption>
                <thead>
                    <tr>
                        <th scope="col">Day</th>
                        <th scope="col" class="num">Expected spend</th>
                        <th scope="col" class="num">Month so far</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($plan['schedule'] as $day) { ?>
                        <tr>
                            <td><?php echo $e((new DateTimeImmutable($day['date']))->format('D, M j')); ?></td>
                            <td class="num"><?php echo $money($day['spend']); ?></td>
                            <td class="num"><?php echo $money($day['month_so_far']); ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>

    <h2 class="h5 mt-4">Your weekday pattern</h2>
    <p class="form-text">
        <?php if ($report['weeks_seen'] >= 2) { ?>
            How much each weekday spends against an average day, from your last
            <?php echo $e(PaceEngine::HISTORY_DAYS); ?> days. The forecast and the schedule use it.
        <?php } else { ?>
            Fewer than two weeks of days, so the pattern is mostly flat.
        <?php } ?>
    </p>
    <div class="p202-table-wrap">
        <table class="table p202-table" id="pacing-weekdays">
            <caption class="visually-hidden">Each weekday's spend against an average day</caption>
            <thead>
                <tr>
                    <?php foreach ($weekdays as $label) { ?>
                        <th scope="col" class="num"><?php echo $label; ?></th>
                    <?php } ?>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <?php foreach (array_keys($weekdays) as $weekday) { ?>
                        <td class="num"><?php echo $percent($report['weekday_pattern'][$weekday]); ?></td>
                    <?php } ?>
                </tr>
            </tbody>
        </table>
    </div>

    <p class="form-text">
        Read <?php echo $e($days($month['days_done'])); ?> of <?php echo $monthName; ?>, through yesterday;
        <?php echo $e($days($month['days_left'])); ?> left, today included.
        Days are in <?php echo $e($report['timezone']); ?>.
        <?php foreach ($report['notes'] as $note) { ?>
            <?php echo $e($note); ?>
        <?php } ?>
        The range comes from 2,000 simulated rest-of-months at your recent level, trend, weekday pattern and
        day-to-day spread, and covers the month end about 8 times in 10. Sales still to come on recent clicks,
        from your usual delay between click and sale, count in the conversions and the cost per sale.
        Budget changes made this month are not in it.
    </p>
<?php } ?>

<?php template_bottom();
