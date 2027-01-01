<?php

/**
 * Overview › Channel mix: what each traffic source's spend adds to total
 * sales, beside the sales its own clicks are credited with, what its next
 * dollar returns, and the one budget move the model can stand behind.
 *
 * The figures are GET /reports/channel-mix's, from the same controller
 * (Prosper202\Report\ChannelMix says how they are worked out). The weeks are
 * whole weeks back from this one, so the page has no date range: its own
 * small form, read by the controller, which refuses a bad value by name.
 */

declare(strict_types=1);

use Api\V3\Controllers\ChannelMixController;
use Api\V3\Exception\ValidationException;
use Prosper202\Conversion\Ledger\RevenueCurrencies;
use Prosper202\DataEngine\DataScope;
use Prosper202\Report\ChannelMix\ChannelMix;
use Prosper202\Report\ChannelMix\MixModel;

include_once dirname(__DIR__, 2) . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/overview/channel-mix.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

/** The form's fields, as the controller names them; anything else in the URL is not passed on. */
const P202_CHANNEL_MIX_FIELDS = ['margin', 'weeks', 'sales'];
/** The spans the form offers, in weeks. */
const P202_CHANNEL_MIX_SPANS = [26 => 'Last 26 weeks', 52 => 'Last year', 104 => 'Last 2 years', 156 => 'Last 3 years'];

$asked = [];
$unread = [];
foreach (P202_CHANNEL_MIX_FIELDS as $field) {
    if (!isset($_GET[$field])) {
        continue;
    }
    if (!is_string($_GET[$field])) {
        $unread[] = $field;
    } elseif (trim($_GET[$field]) !== '') {
        $asked[$field] = trim($_GET[$field]);
    }
}

// Whose clicks: the signed-in account's, as the other reports read them.
$accountId = DataScope::userId();
$report = null;
$problem = null;
if ($accountId === null) {
    $problem = 'The channel mix is worked out for one account\'s spend; this session reads every account\'s clicks.';
} else {
    try {
        if ($unread !== []) {
            throw new ValidationException('Channel mix', array_fill_keys($unread, 'it takes one value'));
        }
        $answer = (new ChannelMixController($db, $accountId))->channelMix($asked);
        $report = $answer['data'] + array_intersect_key($answer, ['spend_ledger' => true, 'other_currencies' => true]);
    } catch (ValidationException $refused) {
        $problem = 'That was not shown: ' . implode(' ', array_map(
            static fn (string $field, string $why): string => $field . ': ' . $why . '.',
            array_keys($refused->getFieldErrors()),
            $refused->getFieldErrors()
        ));
    } catch (\Throwable $failure) {
        error_log('Channel mix page failed: ' . $failure->getMessage());
        $problem = 'The report could not be read. Try again in a moment;'
            . ' if it keeps happening, the server log says why.';
    }
}

$shown = static fn (string $field, string $default): string => $asked[$field] ?? $default;
$selected = static fn (bool $is): string => $is ? ' selected' : '';
$currency = is_array($report) ? (string) $report['currency'] : 'USD';
$money = static fn (mixed $v): string => $v === null ? '&ndash;' : $e(dollar_format((float) $v, $currency));
$percent = static fn (float $v): string => $e(number_format($v * 100, 0) . '%');
$count = static fn (float $v): string => $e(number_format($v, $v >= 100 ? 0 : 1));
$isMoney = is_array($report) && $report['sales']['measure'] === 'revenue';
$sales = $isMoney ? $money : $count;
// What the next dollar brings, as a reader says it.
$brings = static function (?float $v) use ($isMoney, $money): string {
    if ($isMoney) {
        return 'about ' . $money($v) . ' in sales';
    }

    return $v !== null && $v > 1e-9 ? 'a sale for about ' . $money(1 / $v) : 'almost nothing';
};
$verdicts = [
    'no_effect' => ['No effect found', ''],
    'unclear' => ['Can\'t tell', ' p202-pill--warn'],
    'clear' => ['Clear effect', ' p202-pill--good'],
    'pays_back' => ['Pays back', ' p202-pill--good'],
    'below_break_even' => ['Below break-even', ' p202-pill--bad'],
    'near_break_even' => ['Near break-even', ' p202-pill--warn'],
    'follows_demand' => ['Follows your sales', ' p202-pill--warn'],
    'moves_with_sales' => ['Moves with sales', ' p202-pill--warn'],
];
$saturation = ['none' => 'Not yet', 'little' => 'Little', 'some' => 'Some', 'near_top' => 'Near the top'];

template_top('Channel Mix');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-diagram-3"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Channel Mix</h1>
        <p class="p202-page-header__desc">What each traffic source's spend adds to your total sales, week by week,
            beside the sales its own clicks are credited with, and where the next dollar does the most.</p>
    </div>
</div>

<form method="get" action="<?php echo $e($self); ?>" class="mb-3" id="channel-mix-form">
    <div class="p202-toolbar mb-2">
        <label class="form-label mb-0" for="channel-mix-margin">Gross margin %</label>
        <input class="form-control form-control-sm w-auto" type="text" inputmode="decimal" id="channel-mix-margin"
            name="margin" placeholder="optional" value="<?php echo $e($shown('margin', '')); ?>">
        <button type="submit" class="btn btn-primary btn-sm">Show</button>
    </div>
    <details class="p202-disclosure" data-p202-remember="channel-mix-advanced">
        <summary>Advanced <span class="p202-disclosure__hint">how many weeks, and what counts as a sale</span></summary>
        <div class="p202-disclosure__body">
            <div class="row g-3">
                <div class="col-sm-6">
                    <label class="form-label" for="channel-mix-weeks">Weeks</label>
                    <select class="form-select form-select-sm" id="channel-mix-weeks" name="weeks">
                        <?php
                        $weeksShown = $shown('weeks', (string) ChannelMix::DEFAULT_WEEKS);
                        $spans = P202_CHANNEL_MIX_SPANS;
                        if (!isset($spans[(int) $weeksShown]) && preg_match('/^[0-9]{1,3}$/D', $weeksShown) === 1) {
                            $spans[(int) $weeksShown] = 'Last ' . $weeksShown . ' weeks';
                            ksort($spans);
                        }
                        foreach ($spans as $span => $label) { ?>
                            <option value="<?php echo $e($span); ?>"<?php
                                echo $selected($weeksShown === (string) $span); ?>><?php echo $e($label); ?></option>
                        <?php } ?>
                    </select>
                    <div class="form-text">Whole weeks, Monday to Sunday, before this one. Two years lets the model
                        tell your busy season apart from your spend.</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="channel-mix-sales">Sales are</label>
                    <select class="form-select form-select-sm" id="channel-mix-sales" name="sales">
                        <option value="">Revenue when there is any</option>
                        <option value="revenue"<?php
                            echo $selected($shown('sales', '') === 'revenue'); ?>>Revenue</option>
                        <option value="conversions"<?php
                            echo $selected($shown('sales', '') === 'conversions'); ?>>Conversions</option>
                    </select>
                </div>
            </div>
        </div>
    </details>
</form>

<?php
// Account-wide currency disclosure for these weeks. The model verifies its own scoped clicks.
$otherCurrencies = is_array($report) ? RevenueCurrencies::sentence(array_map(
    static fn (array $o): array => ['currency' => $o['currency'], 'conversions' => $o['conversions'],
        'amount' => (string) $o['amount']],
    $report['other_currencies'] ?? []
), $currency) : '';
if ($otherCurrencies !== '') { ?>
    <div class="alert alert-warning p202-flash" role="alert" id="channel-mix-currencies"><i
        class="bi bi-exclamation-triangle"></i><div class="p202-flash__body"><?php
            echo $e($otherCurrencies); ?></div></div>
<?php } ?>
<?php if ($problem !== null || $report === null) { ?>
    <?php echo p202_flash('bad', $problem ?? 'The report could not be read.'); ?>
<?php } elseif ($report['state'] !== 'modelled') { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <strong class="p202-empty__title">Not enough to model yet</strong>
        <div><?php echo $e($report['reason']); ?></div>
        <?php foreach ($report['notes'] as $note) { ?>
            <div class="form-text"><?php echo $e($note); ?></div>
        <?php } ?>
        <?php if ($report['state'] === 'no_spend') { ?>
            <div class="p202-empty__action"><a class="btn btn-primary btn-sm"
                href="<?php echo $e($base . '/tracking202/update/cpc.php'); ?>">Update costs</a></div>
        <?php } ?>
    </div>
<?php } else { ?>
    <?php
    $channels = $report['channels'];
    $plan = $report['plan'];
    $be = $report['break_even'];
    $marginPct = $report['margin'] === null ? '' : $e(number_format($report['margin'] * 100, 0) . '%');
    $mediaShare = $report['sales']['media_share'];
    $salesWord = $isMoney ? 'sales' : 'conversions';
    $from = $plan['from'];
    $to = $plan['to'];
    $byName = [];
    foreach ($channels as $channel) {
        $byName[$channel['name']] = $channel;
    }
    $agree = static fn (float $p): string => $p >= 0.95
        ? 'Almost every rerun of the model agrees on the order.'
        : (int) round($p * 10) . ' in 10 reruns of the model agree on the order.';
    if ($plan['kind'] === 'move') {
        $headline = 'Move about ' . $money($plan['weekly_amount']) . ' a week from ' . $e($from['name'])
            . ' to ' . $e($to['name']) . '.';
        $lead = 'At the spend of these weeks, ' . $e($to['name']) . '\'s next dollar brings '
            . $brings($byName[$to['name']]['next_return']['mid']) . '; ' . $e($from['name']) . '\'s brings '
            . $brings($byName[$from['name']]['next_return']['mid']) . '. '
            . ($be !== null ? 'Break-even at your margin is ' . $money($be) . ' in sales per $1. '
                : ($plan['ranking'] !== null ? $agree($plan['ranking']['agreement']) . ' ' : ''))
            . 'Move it in steps and watch the next few weeks.';
    } elseif ($plan['kind'] === 'cut') {
        $headline = 'Cut about ' . $money($plan['weekly_amount']) . ' a week from ' . $e($from['name']) . '.';
        $lead = 'Its next dollar brings ' . $brings($byName[$from['name']]['next_return']['mid']) . ', under the '
            . $money($be) . ' you need to break even at a ' . $marginPct . ' margin, and no source has clear'
            . ' room to grow. Cut in steps and watch the next few weeks.';
    } elseif ($plan['kind'] === 'grow') {
        $headline = $e($to['name']) . ' can take more budget.';
        $lead = 'Its next dollar brings ' . $brings($byName[$to['name']]['next_return']['mid']) . ', above the '
            . $money($be) . ' you need to break even at a ' . $marginPct . ' margin. Raise it about 15% for four'
            . ' weeks and check the return held up.';
    } else {
        $headline = 'Paid traffic drove about ' . $percent($mediaShare) . ' of your ' . $salesWord . '.';
        $lead = 'The rest is base demand that would have come anyway.';
        $ranking = $plan['ranking'];
        if ($ranking !== null) {
            $lead .= $ranking['agreement'] >= 0.8
                ? ' ' . $e($ranking['to']['name']) . '\'s next dollar looks a little better than '
                    . $e($ranking['from']['name']) . '\'s, but not by enough to act on.'
                : ' No source is clearly better for the next dollar: the reruns rank ' . $e($ranking['to']['name'])
                    . ' above ' . $e($ranking['from']['name']) . ' only ' . (int) round($ranking['agreement'] * 10)
                    . ' times in 10.';
        }
    }
    $fit = $report['fit'];
    ?>
    <?php if (isset($report['spend_ledger'])) {
        echo p202_spend_ledger_note($report['spend_ledger'] + ['currency' => $currency], false);
    } ?>

    <h2 class="h4"><?php echo $headline; ?></h2>
    <p><?php echo $lead; ?></p>

    <div class="p202-toolbar mb-3">
        <span class="p202-pill p202-pill--accent"><?php
            echo $percent($mediaShare); ?> of <?php echo $salesWord; ?> from paid traffic</span>
        <span class="p202-pill"><?php echo $e($report['weeks']['used']); ?> weeks</span>
        <?php if ($fit['holdout_error'] !== null) { ?>
            <span class="p202-pill"><?php echo $percent($fit['holdout_error']); ?> average miss on the last
                <?php echo $e($fit['holdout_weeks']); ?> weeks, held out</span>
        <?php } else { ?>
            <span class="p202-pill">R² <?php echo $e(number_format($fit['r2'], 2)); ?></span>
        <?php } ?>
    </div>

    <?php if ($report['warnings'] !== []) { ?>
        <h2 class="h5 mt-4">Read these before trusting the numbers</h2>
        <ul id="channel-mix-warnings">
            <?php foreach ($report['warnings'] as $warning) { ?>
                <li><span class="p202-pill<?php
                    echo $warning['level'] === 'serious' ? ' p202-pill--bad' : ' p202-pill--warn'; ?>"><?php
                    echo $warning['level'] === 'serious' ? 'Serious' : 'Caution'; ?></span>
                    <strong><?php echo $e($warning['title']); ?>.</strong> <?php echo $e($warning['detail']); ?></li>
            <?php } ?>
        </ul>
    <?php } ?>

    <h2 class="h5 mt-4">What each traffic source adds</h2>
    <p class="form-text">
        <?php echo $isMoney ? 'Sales for each $1 spent' : 'What one extra conversion costs'; ?>, on average across
        your weeks, with its 80% range from reruns of the model (on test weeks with a known answer, the range
        held the true return about 8 times in 10).
        <?php if ($be !== null) { ?>
            Break-even at your <?php echo $marginPct; ?> margin is <?php echo $money($be); ?> in sales per $1.
        <?php } ?>
        Credited is what the clicks of each source are credited with; the model's figure is what its spend adds
        to the total, whichever clicks the sales came through.
    </p>
    <div class="p202-table-wrap">
        <table class="table table-hover p202-table" id="channel-mix-channels">
            <caption class="visually-hidden">Each traffic source's spend, the sales its clicks are credited with,
                and what the model finds its spend adds</caption>
            <thead>
                <tr>
                    <th scope="col">Traffic source</th>
                    <th scope="col" class="num">Spend</th>
                    <th scope="col" class="num">Credited <?php echo $salesWord; ?></th>
                    <th scope="col" class="num"><?php echo $isMoney ? 'Sales added' : 'Conversions added'; ?></th>
                    <th scope="col" class="num"><?php echo $isMoney ? 'Per $1, average' : 'Cost per conversion'; ?></th>
                    <th scope="col" class="num"><?php echo $isMoney ? 'Next $1 returns' : 'Next one costs'; ?></th>
                    <th scope="col" class="num">Carryover</th>
                    <th scope="col">Saturation</th>
                    <th scope="col">Verdict</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($channels as $channel) {
                    $contribution = $channel['contribution'];
                    $return = $channel['return'];
                    [$verdict, $tone] = $verdicts[$channel['verdict']]; ?>
                    <tr>
                        <th scope="row"><?php echo $e($channel['name']); ?></th>
                        <td class="num"><?php echo $money($channel['spend']); ?></td>
                        <td class="num"><?php echo $sales($channel['tracked_sales']); ?>
                            <div class="form-text"><?php echo $percent($channel['tracked_share']); ?> of all</div></td>
                        <td class="num"><?php echo $sales($contribution['mid'] ?? 0.0); ?>
                            <div class="form-text"><?php echo $sales($contribution['low'] ?? 0.0); ?> to <?php
                                echo $sales($contribution['high'] ?? 0.0); ?></div></td>
                        <?php if ($isMoney) { ?>
                            <td class="num"><?php echo $money($return['mid']); ?>
                                <div class="form-text"><?php echo $money($return['low']); ?> to <?php
                                    echo $money($return['high']); ?></div></td>
                            <td class="num"><?php echo $money($channel['next_return']['mid']); ?></td>
                        <?php } else {
                            $cost = $channel['cost_per_extra_sale']; ?>
                            <td class="num"><?php echo $money($cost['mid']); ?>
                                <div class="form-text"><?php echo $cost['high'] === null
                                    ? 'from ' . $money($cost['low'])
                                    : $money($cost['low']) . ' to ' . $money($cost['high']); ?></div></td>
                            <td class="num"><?php echo $money($channel['next_sale_cost']); ?></td>
                        <?php } ?>
                        <td class="num"><?php echo $channel['half_life_weeks'] < 0.5
                            ? 'Same week' : $e(number_format($channel['half_life_weeks'], 1)) . ' wk'; ?></td>
                        <td><?php echo $e($saturation[$channel['saturation']]); ?></td>
                        <td><span class="p202-pill<?php echo $tone; ?>"><?php echo $e($verdict); ?></span></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <p class="form-text">Carryover is how many weeks until half of a week's effect has faded. Saturation is how
        close a source is to the point where more spend adds little. The next $1 is what the next 10% of spend
        would return at the level of these weeks.</p>

    <h2 class="h5 mt-4">Suggested weekly mix</h2>
    <div class="p202-table-wrap">
        <table class="table p202-table" id="channel-mix-plan">
            <caption class="visually-hidden">Each traffic source's weekly spend now and after the
                suggested move</caption>
            <thead>
                <tr>
                    <th scope="col">Traffic source</th>
                    <th scope="col" class="num">A week now</th>
                    <th scope="col" class="num">Suggested</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($channels as $channel) { ?>
                    <tr>
                        <th scope="row"><?php echo $e($channel['name']); ?></th>
                        <td class="num"><?php echo $money($channel['weekly_spend']); ?></td>
                        <td class="num"><?php echo $money($channel['suggested_weekly_spend']); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <p class="form-text">A week now is the middle of the last <?php echo $e(ChannelMix::RECENT_WEEKS); ?> weeks'
        spend, and nothing for a source that spent nothing last week. No money is moved from or to a source that
        does not spend now, nor to one tried in only a few weeks.</p>

    <h2 class="h5 mt-4">What to do next</h2>
    <ul id="channel-mix-next">
        <?php if ($plan['kind'] === 'move' || $plan['kind'] === 'cut') { ?>
            <li><strong><?php echo $plan['kind'] === 'move'
                ? 'Shift ' . $money($plan['weekly_amount']) . ' a week from ' . $e($from['name'])
                    . ' to ' . $e($to['name'])
                : 'Cut ' . $money($plan['weekly_amount']) . ' a week from ' . $e($from['name']); ?>.</strong>
                That's 15% of <?php
                $smaller = $plan['kind'] === 'move'
                    && $byName[$to['name']]['weekly_spend'] < $byName[$from['name']]['weekly_spend'] ? $to : $from;
                echo $e($smaller['name']); ?>'s weekly spend now. Do it for four weeks, then come back
                and check the new weeks bear it out.</li>
        <?php } ?>
        <?php foreach ($channels as $channel) {
            if (
                $be !== null && $channel['may_receive_budget'] && $channel['next_return']['low'] !== null
                && $channel['next_return']['low'] > $be && $channel['name'] !== ($to['name'] ?? null)
            ) { ?>
                <li><strong>Room to grow on <?php echo $e($channel['name']); ?>.</strong> Its next dollar returns
                    <?php echo $money($channel['next_return']['mid']); ?> in sales, above the
                    <?php echo $money($be); ?> break-even, in almost all reruns.</li>
            <?php }
        } ?>
        <?php foreach ($channels as $channel) {
            if (in_array($channel['verdict'], ['unclear', 'no_effect'], true)) { ?>
                <li><strong>Test <?php echo $e($channel['name']); ?> directly.</strong> The model can't tell its
                    effect apart from none. Pause it in a few regions (or all of it for two weeks) and compare
                    sales with the regions where it kept running.</li>
            <?php } elseif (in_array($channel['verdict'], ['follows_demand', 'moves_with_sales'], true)) { ?>
                <li><strong>Test <?php echo $e($channel['name']); ?> directly.</strong> Its spend rises and falls
                    with your sales, so the weeks can't say how much of its return is demand that would have come
                    anyway. Pause it in a few regions (or all of it for two weeks) and compare sales with the
                    regions where it kept running before giving it more.</li>
            <?php }
        } ?>
        <li><strong>Check again each month.</strong> Sources change as you scale them, and a fresh fit tells you
            before the quarterly review does.</li>
    </ul>

    <details class="p202-disclosure mt-4" data-p202-remember="channel-mix-weekly">
        <summary>Week by week <span class="p202-disclosure__hint">your <?php echo $salesWord; ?>, split into
            base and paid traffic</span></summary>
        <div class="p202-disclosure__body">
            <div class="p202-table-wrap">
                <table class="table p202-table" id="channel-mix-weekly">
                    <caption class="visually-hidden">Each week's <?php echo $salesWord; ?>, the model's fit, and
                        its split into base and paid traffic</caption>
                    <thead>
                        <tr>
                            <th scope="col">Week of</th>
                            <th scope="col" class="num">Actual</th>
                            <th scope="col" class="num">Model</th>
                            <th scope="col" class="num">Base</th>
                            <th scope="col" class="num">From paid traffic</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_reverse($report['weekly']) as $week) { ?>
                            <tr>
                                <td><?php echo $e((new DateTimeImmutable($week['start']))->format('M j, Y')); ?></td>
                                <td class="num"><?php echo $sales($week['sales']); ?></td>
                                <td class="num"><?php echo $sales($week['fitted']); ?></td>
                                <td class="num"><?php echo $sales(max(0.0, $week['base'])); ?></td>
                                <td class="num"><?php echo $sales($week['media']); ?></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    </details>

    <p class="form-text mt-3">
        Read <?php echo $e($report['weeks']['used']); ?> weeks, <?php
        echo $e($report['weeks']['from']); ?> to <?php echo $e($report['weeks']['to']); ?>, in
        <?php echo $e($report['timezone']); ?>.
        <?php foreach ($report['notes'] as $note) { ?>
            <?php echo $e($note); ?>
        <?php } ?>
        Weekly <?php echo $salesWord; ?> = base + trend<?php echo $fit['seasonal'] ? ' + a yearly season' : ''; ?>
        + each source's spend, carried over into later weeks and levelling off as it grows, times a return that
        is never below zero. It is fitted by ridge regression, and the ranges come from
        <?php echo $e($fit['reruns']); ?> reruns that keep runs of weeks that miss together. A mix model shows
        what moved with sales over time; a holdout test, pausing a source in some places, is how you prove it
        caused them. At most
        <?php echo $e(MixModel::MAX_CHANNELS); ?> sources are told apart.
    </p>
<?php } ?>

<?php template_bottom();
