<?php

/**
 * Analyze › Budget Curves: what a day's spend brings back from each traffic
 * source account, campaign or traffic source, drawn as a curve from its own
 * days, and today's budget moved to where the next dollar earns most.
 *
 * The figures are GET /reports/budget-curves', from the same controller. The
 * window is whole days ending yesterday (today is not over), chosen here as a
 * number of days rather than the shared Analyze range: a curve needs weeks.
 */

declare(strict_types=1);

use Api\V3\Controllers\BudgetCurvesController;
use Api\V3\Exception\ValidationException;
use Prosper202\Report\Budget\BreakEven;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::set_timezone($_SESSION['user_timezone']);

$text = static fn (string $name): string => isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$groupLabels = [
    'ppc_account' => 'Traffic source accounts',
    'campaign' => 'Campaigns',
    'ppc_network' => 'Traffic sources',
];
$goalLabels = ['revenue' => 'Revenue', 'conversions' => 'Conversions'];
$dayChoices = ['28' => 'Last 28 days', '42' => 'Last 42 days', '60' => 'Last 60 days', '90' => 'Last 90 days'];

$fieldErrors = [];
$pick = static function (string $name, string $default, array $allowed) use ($text, &$fieldErrors): string {
    $value = $text($name);
    if ($value === '') {
        return $default;
    }
    if (!isset($allowed[$value])) {
        $fieldErrors[$name] = 'Choose one of the listed options.';
        return $default;
    }
    return $value;
};
$groupBy = $pick('group_by', 'ppc_account', $groupLabels);
$goal = $pick('goal', 'revenue', $goalLabels);
$days = $pick('days', '42', $dayChoices);
$stepText = $text('step');
$budgetText = $text('budget');
$breakEvenText = $text('break_even');
$maxCpaText = $text('max_cpa');

$params = ['group_by' => $groupBy, 'goal' => $goal];
if ($days !== '42') {
    $yesterday = new DateTimeImmutable('yesterday');
    $params['time_from'] = $yesterday->modify('-' . ((int) $days - 1) . ' days')->format('Y-m-d');
    $params['time_to'] = $yesterday->format('Y-m-d');
}
if ($stepText !== '') {
    // Typed as a percentage; the API takes a share.
    if (preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,2})?$/D', $stepText) !== 1) {
        $fieldErrors['step'] = 'A plain percentage, such as 20.';
    } else {
        $params['step'] = rtrim(rtrim(sprintf('%.4f', (float) $stepText / 100), '0'), '.');
    }
}
if ($budgetText !== '') {
    $params['budget'] = $budgetText;
}
// Each break-even belongs to one goal; the API refuses the other by name.
if ($breakEvenText !== '' && $goal !== 'revenue') {
    $fieldErrors['break_even'] = 'Only for Aim for Revenue. With Conversions, use Most to pay for a conversion.';
} elseif ($breakEvenText !== '') {
    $params['break_even'] = $breakEvenText;
}
if ($maxCpaText !== '' && $goal !== 'conversions') {
    $fieldErrors['max_cpa'] = 'Only for Aim for Conversions. With Revenue, use Break-even return.';
} elseif ($maxCpaText !== '') {
    $params['max_cpa'] = $maxCpaText;
}

$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/budget_curves.php';
$accountId = (int) ($_SESSION['user_own_id'] ?? 0);
$report = null;
if ($fieldErrors === []) {
    try {
        $report = (new BudgetCurvesController($db, $accountId))->curves($params, true);
    } catch (ValidationException $invalid) {
        foreach ($invalid->getFieldErrors() ?: ['group_by' => $invalid->getMessage()] as $field => $message) {
            $fieldErrors[in_array($field, ['time_from', 'time_to', 'period'], true) ? 'days' : $field] = $message;
        }
    } catch (\Throwable $failure) {
        error_log('Analyze budget curves failed: ' . $failure->getMessage());
        $report = null;
    }
}
$currency = is_array($report) ? (string) $report['currency'] : 'USD';
$money = static fn (?float $amount): string => $amount === null ? '' : $e(dollar_format($amount, $currency));
$isRevenue = is_array($report) && $report['goal'] === 'revenue';
$outcome = static fn (?float $v): string => $v === null ? '' : ($isRevenue ? $money($v) : $e(number_format($v, 1)));
$names = static function (array $list): string {
    return count($list) <= 2 ? implode(' and ', $list) : count($list) . ' sources';
};
$canUpdate = $userObj->hasPermission('access_to_update_section');
$canSetup = $userObj->hasPermission('access_to_setup_section');

$filters = [
    [
        'name' => 'group_by', 'label' => 'Compare', 'type' => 'select', 'value' => $groupBy,
        'options' => $groupLabels, 'any' => null, 'error' => $fieldErrors['group_by'] ?? '',
    ],
    [
        'name' => 'goal', 'label' => 'Aim for', 'type' => 'select', 'value' => $goal,
        'options' => $goalLabels, 'any' => null, 'error' => $fieldErrors['goal'] ?? '',
    ],
    [
        'name' => 'days', 'label' => 'From', 'type' => 'select', 'value' => $days,
        'options' => $dayChoices, 'any' => null, 'error' => $fieldErrors['days'] ?? '',
    ],
    [
        'name' => 'step', 'label' => 'Most change in one step (%)', 'type' => 'text', 'value' => $stepText,
        'placeholder' => '20',
        'hint' => 'No source moves by more than this at once, so each step stays close to spend it has seen.',
        'error' => $fieldErrors['step'] ?? '', 'advanced' => true,
    ],
    [
        'name' => 'budget', 'label' => 'Total to spend a day', 'type' => 'text', 'value' => $budgetText,
        'placeholder' => "today's total", 'hint' => 'Plan a bigger or smaller budget across the same sources.',
        'error' => $fieldErrors['budget'] ?? '', 'advanced' => true,
    ],
    [
        'name' => 'break_even', 'label' => 'Break-even return', 'type' => 'text', 'value' => $breakEvenText,
        'placeholder' => '1.00',
        'hint' => 'For Revenue: what a dollar of spend has to bring back to pay for itself.'
            . ' 1 when revenue is all profit, 2.5 at a 40% margin.',
        'error' => $fieldErrors['break_even'] ?? '', 'advanced' => true,
    ],
    [
        'name' => 'max_cpa', 'label' => 'Most to pay for a conversion', 'type' => 'text', 'value' => $maxCpaText,
        'placeholder' => 'none',
        'hint' => 'For Conversions: a source whose next conversion costs more is cut.',
        'error' => $fieldErrors['max_cpa'] ?? '', 'advanced' => true,
    ],
];

$noteText = [
    'no_recent_spend' => 'No spend in the last 7 days, so it is left as it is.',
    'few_spend_days' => 'Fewer than 7 days with spend, so it is left as it is.',
    'no_outcome' => 'Nothing came back yet, so it can give budget to the others but takes none.',
    'no_fit' => 'Its days did not give a curve, so it is left as it is.',
    'spend_barely_moved' => 'Its spend barely moved, so its days cannot show where returns fall off.',
    'few_sales' => 'Too few sales to say much, so the curve leans on how sources usually bend.',
    'outside_seen' => 'This budget is outside the spend its days have shown, so the curve is a guess there.',
];
$fallsOff = ['fast' => 'fast', 'steadily' => 'steadily', 'slowly' => 'slowly'];

/**
 * One source's curve as an SVG: its days as dots, the expected return with
 * the range around it, today's spend dashed and the suggestion solid.
 *
 * @param array<string, mixed> $row
 */
$drawCurve = static function (array $row) use ($e, $money, $outcome): string {
    $w = 320;
    $h = 170;
    [$left, $right, $top, $bottom] = [8, 8, 18, 20];
    $xMax = 0.0;
    $yMax = 0.0;
    foreach ($row['points'] as $p) {
        $xMax = max($xMax, (float) $p['spend']);
        $yMax = max($yMax, (float) ($p['high'] ?? $p['expected']));
    }
    foreach ($row['days'] as $d) {
        $xMax = max($xMax, (float) $d['spend']);
        $yMax = max($yMax, (float) $d['outcome']);
    }
    if (!($xMax > 0) || !($yMax > 0)) {
        return '';
    }
    $x = static fn (float $v): string => number_format($left + $v / $xMax * ($w - $left - $right), 1, '.', '');
    $y = static fn (float $v): string => number_format($h - $bottom - $v / $yMax * ($h - $top - $bottom), 1, '.', '');
    $band = [];
    $back = [];
    $line = [];
    foreach ($row['points'] as $p) {
        $line[] = $x((float) $p['spend']) . ',' . $y((float) $p['expected']);
        if ($p['low'] !== null && $p['high'] !== null) {
            $band[] = $x((float) $p['spend']) . ',' . $y((float) $p['low']);
            $back[] = $x((float) $p['spend']) . ',' . $y((float) $p['high']);
        }
    }
    $floor = $h - $bottom;
    $svg = '<svg class="p202-curve" viewBox="0 0 ' . $w . ' ' . $h . '" role="img"'
        . ' aria-label="' . $e('Returns curve for ' . $row['name']) . '">';
    $svg .= '<line class="p202-curve__axis" x1="' . $left . '" y1="' . $floor . '"'
        . ' x2="' . ($w - $right) . '" y2="' . $floor . '"/>';
    if ($band !== []) {
        $outline = implode(' ', [...$band, ...array_reverse($back)]);
        $svg .= '<polygon class="p202-curve__band" points="' . $outline . '"/>';
    }
    foreach ($row['days'] as $d) {
        if ((float) $d['spend'] > 0) {
            $svg .= '<circle class="p202-curve__day" r="2.5"'
                . ' cx="' . $x((float) $d['spend']) . '" cy="' . $y((float) $d['outcome']) . '"/>';
        }
    }
    $svg .= '<polyline class="p202-curve__line" points="' . implode(' ', $line) . '"/>';
    $lines = ['today' => 'p202-curve__now', 'new' => 'p202-curve__next', 'break_even_spend' => 'p202-curve__even'];
    foreach ($lines as $key => $class) {
        if ($row[$key] !== null && $row[$key] > 0 && $row[$key] <= $xMax) {
            $at = $x((float) $row[$key]);
            $svg .= '<line class="' . $class . '" x1="' . $at . '" y1="' . $top . '"'
                . ' x2="' . $at . '" y2="' . $floor . '"/>';
        }
    }
    $svg .= '<text class="p202-curve__label" x="' . $left . '" y="' . ($h - 4) . '">Spend a day &rarr;</text>';
    $svg .= '<text class="p202-curve__tick" x="' . ($w - $right) . '" y="' . ($h - 4) . '" text-anchor="end">'
        . $money($xMax) . '</text>';
    $svg .= '<text class="p202-curve__tick" x="' . $left . '" y="' . ($top - 6) . '">' . $outcome($yMax)
        . ' a day</text>';

    return $svg . '</svg>';
};

template_top('Budget Curves');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-graph-up"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Budget Curves</h1>
        <p class="p202-page-header__desc">What a day's spend brings back from each source, read from its own
            days, and where today's budget would bring more.</p>
    </div>
</div>

<?php if ($fieldErrors !== []) {
    $fieldNames = [
        'group_by' => 'Compare',
        'goal' => 'Aim for',
        'days' => 'From',
        'step' => 'Most change in one step',
        'budget' => 'Total to spend a day',
        'break_even' => 'Break-even return',
        'max_cpa' => 'Most to pay for a conversion',
    ];
    echo p202_flash('bad', 'The report was not run. ' . implode(' ', array_map(
        static fn (string $f, string $m): string => ($fieldNames[$f] ?? $f) . ': ' . rtrim($m, '.') . '.',
        array_keys($fieldErrors),
        $fieldErrors
    )));
} ?>

<?php echo p202_report_filter_bar([
    'action' => $self,
    'id' => 'budget-curves',
    'filters' => $filters,
    'advanced_hint' => 'break-even, step and budget',
    'note' => 'Sales and revenue count on the day their click was bought, late ones included.'
        . ' Days run to yesterday, since today is not over.',
]); ?>

<?php if ($fieldErrors === [] && $report === null) { ?>
    <?php echo p202_flash(
        'bad',
        'The report could not be read. Try again in a moment; if it keeps happening, the server log says why.'
    ); ?>
<?php } elseif ($fieldErrors !== []) {
    // The flash above says what to change; the form keeps what was typed.
} elseif ($report['verdict'] === 'no_spend') { ?>
    <div class="p202-empty">
        <i class="bi bi-inbox p202-empty__icon"></i>
        <?php if ($report['data'] !== []) { ?>
            <strong class="p202-empty__title">No spend in the last 7 days</strong>
            <div>None of these sources spent in the last 7 days, so there is no budget today to move.</div>
        <?php } else { ?>
            <strong class="p202-empty__title">No spend in this window</strong>
            <div><?php
            echo 'With no cost recorded there is no budget to move. ';
            echo $canUpdate
                ? 'Set what past clicks cost in <a href="' . $e($base . '/tracking202/update/cpc.php')
                    . '">Update CPC</a>'
                : 'Costs come from each click\'s CPC';
            echo $canSetup
                ? ', or turn on the ChatGPT Ads spend sync on <a href="'
                    . $e($base . '/tracking202/setup/ppc_accounts.php#chatgpt-spend') . '">Traffic Sources</a>.'
                : ', or from imported spend.'; ?></div>
        <?php } ?>
    </div>
<?php } else {
    // A budget other than today's total is split in today's shares first;
    // a move is then measured from that split, not from today's spend.
    $current = (float) ($report['current_budget'] ?? 0);
    $planned = (float) ($report['budget'] ?? $current);
    $rescaled = abs($planned - $current) > $current * 0.005;
    $atBudget = $rescaled ? 'At ' . dollar_format($planned, $currency) . ' a day, ' : '';
    $breakEven = $report['break_even'];
    // The break-even as a sum: revenue back per dollar, or a conversion's cost.
    $evenText = $breakEven['value'] === null ? '' : dollar_format((float) $breakEven['value'], $currency);
    $byReturn = $breakEven['basis'] === 'return';
    $byAction = static function (string $action) use ($report): array {
        return array_values(array_map(
            static fn (array $r): string => (string) $r['name'],
            array_filter($report['data'], static fn (array $r): bool => $r['action'] === $action)
        ));
    };
    $raise = $byAction('scale');
    $cut = $byAction('cut');
    $moveHeadline = ($rescaled ? $atBudget . 'move ' : 'Move ') . dollar_format((float) $report['moved'], $currency)
        . ' a day ' . ($rescaled ? 'of it ' : '') . 'from '
        . $names($report['move_from']) . ' to ' . $names($report['move_to'])
        . ($rescaled ? ', against today\'s shares.' : '.');
    $readyIn = (int) ($report['ready_in_days'] ?? 0);
    $headline = match ($report['advice']) {
        'spend_less' => count($report['data']) === 1
            ? 'Spend less: its next dollar does not pay for itself.'
            : 'Spend less: no source\'s next dollar pays for itself.',
        'move' => $moveHeadline,
        'adjust' => implode('; ', array_filter([
            $raise === [] ? '' : 'Raise ' . $names($raise),
            $cut === [] ? '' : ($raise === [] ? 'Cut ' : 'cut ') . $names($cut),
        ])) . '.',
        'vary_spend' => 'Change ' . $report['vary_spend_of'] . '\'s budget by about 20% for a week.',
        'wait' => 'Ready after ' . $readyIn . ' more ' . ($readyIn === 1 ? 'day' : 'days') . ' of spend.',
        'needs_max_cpa' => $report['goal_asked'] === 'conversions'
            ? 'Enter the most a conversion may cost to see what to raise or cut.'
            : (\Prosper202\DataEngine\ClickCurrencies::hasMoney($report['other_currencies']) ? 'Aim' : 'Nothing had revenue: aim') . ' for Conversions and enter the most a conversion may cost'
                . ' to see what to raise or cut.',
        'keep' => $rescaled
            ? 'Split ' . dollar_format($planned, $currency) . ' a day in today\'s shares.'
            : 'Keep your budget where it is.',
        default => 'Not enough to read a curve yet.',
    };
    $why = match ($report['advice']) {
        'spend_less' => ($byReturn
            ? 'At today\'s spend the next dollar brings back less than ' . $evenText . ', your break-even.'
            : 'At today\'s spend the next conversion costs more than ' . $evenText . ', the most it may cost.')
            . ' Cut each to the amount under Do, a step at a time, and come back after a week.',
        'move' => 'Each source gets the budget where its next dollar brings as much as any other\'s, a step at a time.',
        'adjust' => ($byReturn
            ? 'Raise where the next dollar very likely brings back at least ' . $evenText
            : 'Raise where the next conversion very likely costs at most ' . $evenText)
            . ', cut where it very likely does not, and hold the rest. No step is more than half of today\'s spend.',
        'vary_spend' => 'Its own days cannot yet show where its returns fall off.'
            . ' A week at a different budget gives its curve something to read.',
        'wait' => 'A curve needs 7 days with spend for each source.',
        'needs_max_cpa' => 'The next conversion always costs more than the average one, so there is no safe'
            . ' limit to assume. Set it under Advanced, as Most to pay for a conversion.',
        'keep' => 'No source\'s next dollar is clearly above or below break-even, and moving budget would'
            . ' not reliably bring more.',
        default => 'Each source needs 7 or more days with spend and something coming back.',
    };
    if ($report['goal'] !== $report['goal_asked'] && \Prosper202\DataEngine\ClickCurrencies::hasMoney($report['other_currencies'])) {
        $why .= ' Revenue is in more than one currency and nothing converts it, so this plans conversions.';
    }
    if ($evenText === '' && !$byReturn && in_array($report['advice'], ['move', 'keep'], true)) {
        $why .= $report['goal_asked'] === 'conversions'
            ? ' Enter the most to pay for a conversion, under Advanced, to see which sources to raise or cut.'
            : ' To see which sources to raise or cut, aim for Conversions and enter the most to pay for one,'
                . ' under Advanced.';
    }
    if ($report['advice'] === 'move' && $cut !== []) {
        $why .= ' Even so, ' . $names($cut) . ' ' . (count($cut) === 1 ? 'spends' : 'spend')
            . ' past where the next dollar pays for itself.';
    }
    if (
        $report['budget_asked'] !== null && $report['held_budget'] !== null
        && (float) $report['budget_asked'] < $planned - 0.005
    ) {
        $why .= ' The ' . dollar_format((float) $report['budget_asked'], $currency)
            . ' asked for is less than the sources left as they are spend, so it plans '
            . dollar_format($planned, $currency) . '.';
    }
    $showMove = $report['advice'] === 'move' || $rescaled;
    // What each $100 brought, or what each conversion cost.
    $perDollar = static function (?float $v) use ($isRevenue, $money): string {
        if ($v === null || !($v > 0)) {
            return '';
        }
        return $isRevenue ? $money($v * 100) : $money(1 / $v);
    };
    // One row's cells: what to do, its tone, where it pays for itself, the step and the note.
    // Break-even in the row's own unit per dollar, as the API compares its average.
    $evenPerDollar = match (true) {
        $breakEven['value'] === null || !((float) $breakEven['value'] > 0) => null,
        $byReturn => (float) $breakEven['value'],
        default => 1 / (float) $breakEven['value'],
    };
    $rowCells = static function (array $row) use ($money, $currency, $noteText, $evenPerDollar): array {
        $do = match ($row['action']) {
            'scale' => 'Raise to ' . dollar_format((float) $row['action_to'], $currency),
            'cut' => 'Cut to ' . dollar_format((float) $row['action_to'], $currency),
            'hold' => 'Hold',
            default => '',
        };
        $doTone = match ($row['action']) {
            'scale' => 'text-success-emphasis',
            'cut' => 'text-danger-emphasis',
            default => '',
        };
        $paysTo = match ($row['break_even_seen']) {
            'within' => $money($row['break_even_spend']) . ' a day',
            'above' => 'More than it has spent',
            'below' => 'Less than it has spent',
            default => '',
        };
        $change = $row['change'] === null ? '' : sprintf(' (%+d%%)', (int) round($row['change'] * 100));
        $note = $row['note'] === null ? '' : ($noteText[$row['note']] ?? $row['note']);
        if ($row['note'] === 'few_spend_days' && $row['ready_in_days'] !== null) {
            $note = 'Ready after ' . $row['ready_in_days'] . ' more '
                . ($row['ready_in_days'] === 1 ? 'day' : 'days') . ' of spend; left as it is until then.';
        }
        if (
            $note === '' && $row['action'] === 'cut' && $evenPerDollar !== null
            && $row['average'] !== null && $row['average'] >= $evenPerDollar
        ) {
            $note = 'Pays for itself overall, but its last dollars do not, so cutting back raises profit.';
        }
        if ($note === '' && $row['action'] === 'hold' && $row['chance_pays'] !== null) {
            if ($row['chance_pays'] <= BreakEven::CUT_CHANCE) {
                $note = 'Its last dollars probably earn less than they cost, but its own days cannot yet show '
                    . 'how fast its returns fall off, so it is left as it is.';
            } elseif ($row['chance_pays'] >= BreakEven::SCALE_CHANCE) {
                $note = 'Probably has room to grow, but its own days cannot yet rule out returns that fall off '
                    . 'fast, so it is left as it is.';
            }
        }

        return [$do, $doTone, $paysTo, $change, $note];
    };
    $evenSentence = match (true) {
        $evenText === '' => '',
        $byReturn => ' A source pays for itself while its next dollar brings back at least ' . $e($evenText) . '.',
        default => ' A source pays for itself while its next conversion costs at most ' . $e($evenText) . '.',
    };
    $unit = $isRevenue ? '' : ' conversions'; ?>
    <div class="p202-panel mb-3">
        <div class="p202-panel__body">
            <h2 class="h5 mb-1"><?php echo $e($headline); ?></h2>
            <p class="mb-0 text-secondary"><?php echo $e($why); ?></p>
        </div>
    </div>

    <div class="p202-tiles mb-3">
        <div class="p202-tile">
            <div class="p202-tile__label">Budget a day</div>
            <div class="p202-tile__value"><?php echo $money($planned); ?></div>
            <div class="p202-tile__sub"><?php echo $rescaled
                ? 'today ' . $money($current)
                : 'the last 7 days\' average'; ?></div>
        </div>
        <?php if (in_array($report['advice'], ['move', 'keep'], true)) { ?>
            <div class="p202-tile<?php echo $report['advice'] === 'move' ? ' is-good' : ' is-muted'; ?>">
                <div class="p202-tile__label"><?php echo $report['advice'] === 'move'
                    ? 'More a day after one step'
                    : 'One step anyway would bring'; ?></div>
                <div class="p202-tile__value"><?php echo $outcome($report['gain']) . $e($unit); ?></div>
                <div class="p202-tile__sub">likely <?php echo $outcome($report['gain_low']); ?>
                    to <?php echo $outcome($report['gain_high']); ?></div>
            </div>
            <div class="p202-tile">
                <div class="p202-tile__label">Chance it does better</div>
                <div class="p202-tile__value"><?php echo $report['chance_better'] === null
                    ? ''
                    : (int) round($report['chance_better'] * 100) . '%'; ?></div>
                <div class="p202-tile__sub">than today's shares</div>
            </div>
            <div class="p202-tile is-muted">
                <div class="p202-tile__label">At the best split</div>
                <div class="p202-tile__value"><?php echo $outcome($report['gain_at_best_split']) . $e($unit); ?></div>
                <div class="p202-tile__sub"><?php echo (int) $report['steps_to_best_split']; ?> steps away</div>
            </div>
        <?php } ?>
    </div>

    <div class="p202-table-wrap">
        <table class="table table-hover p202-table" id="budget-curves-table">
            <caption class="visually-hidden">Each source's budget a day now, what to do with it and where its
                next dollar stops paying for itself</caption>
            <thead>
                <tr>
                    <th scope="col"><?php echo $e($groupLabels[$report['group_by']]); ?></th>
                    <th scope="col">Do</th>
                    <th scope="col" class="num">Now a day</th>
                    <?php if ($showMove) { ?>
                        <th scope="col" class="num">Next step</th>
                    <?php } ?>
                    <th scope="col" class="num">Pays for itself up to</th>
                    <th scope="col" class="num"><?php echo $isRevenue
                        ? 'Each ' . str_replace('.00', '', $money(100.0)) . ' so far brought'
                        : 'Each conversion so far cost'; ?></th>
                    <th scope="col" class="num"><?php echo $isRevenue
                        ? 'Next ' . str_replace('.00', '', $money(100.0)) . ' brings'
                        : 'Next conversion costs'; ?></th>
                    <th scope="col">Note</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($report['data'] as $row) {
                    [$do, $doTone, $paysTo, $change, $note] = $rowCells($row); ?>
                    <tr>
                        <td><?php echo $e($row['name'] ?? ''); ?></td>
                        <td class="<?php echo $doTone; ?>"><?php echo $e($do); ?></td>
                        <td class="num"><?php echo $money($row['today']); ?></td>
                        <?php if ($showMove) { ?>
                            <td class="num"><?php echo $money($row['new']) . $e($change); ?></td>
                        <?php } ?>
                        <td class="num"><?php echo $paysTo; ?></td>
                        <td class="num"><?php echo $perDollar($row['average']); ?></td>
                        <td class="num"><?php echo $row['note'] === 'spend_barely_moved'
                            ? ''
                            : $perDollar($row['marginal']); ?></td>
                        <td class="text-secondary"><?php echo $e($note); ?></td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
    <p class="form-text"><?php
    echo 'From ' . $e($report['window']['from']) . ' to ' . $e($report['window']['to']) . '.'
        . ' Now is the last 7 days\' average'
        . ($rescaled ? '; the next step splits ' . $money($planned) . ' a day.' : '.')
        . $evenSentence;
    if ($report['left_out']['groups'] > 0) {
        $atLeast = $report['left_out']['more'] === true ? 'at least ' : '';
        echo ' The ' . BudgetCurvesController::MAX_GROUPS . ' costliest are planned; ' . $atLeast
            . number_format((int) $report['left_out']['groups']) . ' more, with ' . $atLeast
            . $money((float) $report['left_out']['spend']) . ' of spend, are left as they are.';
    } ?></p>

    <h2 class="h5 mt-4">The curves</h2>
    <p class="form-text">Dots are days. The line is what a day's spend is expected to bring, the shaded band
        where it likely falls; the dashed line is today's spend, the solid one the next step and the dotted one
        where the next dollar stops paying for itself.</p>
    <div class="p202-curves mb-3">
        <?php foreach ($report['data'] as $row) {
            if ($row['points'] === []) {
                continue;
            }
            $caption = [];
            if ($row['range_low'] !== null) {
                $caption[] = 'Safe range ' . dollar_format((float) $row['range_low'], $currency) . ' to '
                    . dollar_format((float) $row['range_high'], $currency)
                    . ' a day, within spend its days have shown.';
            }
            if ($row['falls_off'] !== null) {
                $caption[] = 'Returns fall off ' . ($fallsOff[$row['falls_off']] ?? $row['falls_off']) . '.';
            } ?>
            <div class="p202-panel">
                <div class="p202-panel__head">
                    <h3 class="p202-panel__title"><?php echo $e($row['name'] ?? ''); ?></h3>
                </div>
                <div class="p202-panel__body"><?php echo $drawCurve($row); ?>
                    <?php if ($caption !== []) { ?>
                        <p class="form-text mb-0"><?php echo $e(implode(' ', $caption)); ?></p>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>
    </div>
<?php } ?>

<?php template_bottom();
