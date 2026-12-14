<?php

declare(strict_types=1);

/**
 * Analyze › Review Plans: saved plans of which reports to look at and how
 * often, each rows check judged against the plan's own action points (the
 * target cost per sale or return, and the cut and scale points around it).
 * The hourly cron job runs what is due; Run now runs a plan at once.
 *
 * Every read and write goes through ReviewPlansController, the API's own
 * handler, so this page, the API, the CLI and the connector refuse alike.
 */

use Api\V3\Controllers\ReviewPlansController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Prosper202\Http\PostedId;
use Prosper202\Report\ReviewPlan\Cadence;
use Prosper202\Report\ReviewPlan\PlanBuilder;

$rootPath = dirname(__DIR__, 2);
include_once $rootPath . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data'); // the checks read cost and income
AUTH::set_timezone($_SESSION['user_timezone']);

$api = new ReviewPlansController($db, (int) $_SESSION['user_id']);
$base = rtrim(get_absolute_url(), '/');
$self = $base . '/tracking202/analyze/review_plans.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$errorText = static function (ValidationException $v): string {
    $parts = [];
    foreach ($v->getFieldErrors() as $field => $message) {
        $parts[] = $field . ' ' . $message;
    }

    return $v->getMessage() . ($parts === [] ? '' : ': ' . implode('; ', $parts));
};

$flash = '';
// Said after a redirect, so a reload does not post the form again.
$done = [
    'saved' => 'Plan saved. Its checks run on their own schedule from the hourly cron job.',
    'ran' => 'Plan ran. Each check\'s result is under it.',
    'deleted' => 'Plan deleted, with its checks and their results.',
];
$doneKey = is_string($_GET['done'] ?? null) ? $_GET['done'] : null;
if ($doneKey !== null && isset($done[$doneKey])) {
    $flash = p202_flash('ok', $done[$doneKey]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!AUTH::check_csrf_token()) {
        $flash = p202_flash('bad', 'This form had expired, so nothing was changed. Try again.');
    } elseif (!in_array($action, ['save', 'run', 'delete'], true)) {
        $flash = p202_flash('bad', 'Nothing was changed: the form asked for an action this page does not do.');
    } else {
        try {
            if ($action === 'save') {
                $draft = is_string($_POST['draft'] ?? null) ? $_POST['draft'] : '';
                $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
                $body = json_decode($draft, true, 64, JSON_THROW_ON_ERROR);
                if (!is_array($body)) {
                    throw new ValidationException('The plan was not saved', ['draft' => 'is not a plan; suggest one again']);
                }
                $api->create(['name' => $name] + $body);
            } else {
                $planId = PostedId::read($_POST['plan_id'] ?? null);
                if ($planId === null) {
                    throw new ValidationException('Nothing was changed', ['plan_id' => 'must be the id of one of your plans']);
                }
                $action === 'run' ? $api->run($planId, []) : $api->delete($planId);
            }
            header('Location: ' . $self . '?done=' . ['save' => 'saved', 'run' => 'ran', 'delete' => 'deleted'][$action]);
            exit;
        } catch (\JsonException) {
            $flash = p202_flash('bad', 'The plan was not saved: the suggested plan did not come back whole. Suggest it again.');
        } catch (ValidationException $v) {
            $flash = p202_flash('bad', $errorText($v));
        } catch (NotFoundException $n) {
            $flash = p202_flash('bad', $n->getMessage() . '. It may have been deleted in another tab.');
        }
    }
}

// The suggestion form: a GET, since suggesting changes nothing. A blank
// budget is read from the account's last 30 days (from_data), as the form
// says; every other field is passed as typed and read strictly.
$suggestion = null;
$suggestError = '';
$typed = [];
if (isset($_GET['suggest'])) {
    foreach (['mode', 'target', 'budget', 'type', 'aov'] as $field) {
        if (is_string($_GET[$field] ?? null) && trim($_GET[$field]) !== '') {
            $typed[$field] = $_GET[$field];
        }
    }
    foreach (['channels', 'problems'] as $field) {
        if (isset($_GET[$field])) {
            $typed[$field] = is_array($_GET[$field])
                ? implode(',', array_map(static fn (mixed $v): string => is_string($v) ? $v : '(a list)', $_GET[$field]))
                : $_GET[$field];
        }
    }
    try {
        $suggestion = $api->suggest($typed + ['from_data' => '1'])['data'];
    } catch (ValidationException $v) {
        $suggestError = $errorText($v);
    }
}

$plans = $api->list([])['data'];
$latest = [];
foreach ($plans as $plan) {
    foreach ($api->runs($plan['id'], ['limit' => '200'])['data'] as $run) {
        $latest[$run['check_id']] ??= $run;
    }
}

$cadenceLabel = ['once' => 'Once', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'half' => 'Twice a year', 'launch' => 'At each launch'];
$when = static fn (?int $ts): string => $ts === null ? 'Not scheduled' : date('D j M Y, g:i a', $ts);
$money = static fn (float $v): string => number_format($v, 2);
$token = (string) ($_SESSION['token'] ?? '');
$tokenField = '<input type="hidden" name="token" value="' . $e($token) . '">';
$whereLink = static function (?array $where) use ($e, $base): string {
    if ($where === null) {
        return '';
    }

    // A check done only from the CLI has no page.
    $page = $where['path'] === null ? '' : '<a href="' . $e($base . '/' . $where['path']) . '">' . $e($where['page']) . '</a> ';

    return $page . '<code>' . $e($where['command']) . '</code>';
};
$sel = static fn (string $field, string $value, string $default = ''): string => (($typed[$field] ?? $default) === $value) ? ' selected' : '';
$ticked = static fn (string $field, string $value): string => in_array($value, explode(',', (string) ($typed[$field] ?? '')), true) ? ' checked' : '';

template_top('Review Plans');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-calendar-check"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Review Plans</h1>
        <p class="p202-page-header__desc">Which reports to look at and how often, each judged against your own target, so a check says what to cut and what to scale.</p>
    </div>
</div>

<?php echo $flash; ?>

<?php if ($plans === []) { ?>
    <div class="p202-empty mb-4">
        <i class="bi bi-calendar-check p202-empty__icon"></i>
        <strong class="p202-empty__title">No review plans yet</strong>
        <div>Give your target below and Prosper202 suggests the checks worth your time, read from your own last 30 days.</div>
    </div>
<?php } ?>

<?php foreach ($plans as $plan) { ?>
    <div class="p202-panel mb-4">
        <div class="p202-panel__head">
            <h2 class="p202-panel__title"><?php echo $e($plan['name']); ?></h2>
            <span class="p202-panel__sub">
                <?php echo $plan['target_mode'] === 'roas'
                    ? 'Target return ' . $e(rtrim(rtrim(number_format((float) $plan['target'], 2), '0'), '.')) . 'x'
                    : 'Target cost per sale ' . $e($money((float) $plan['target'])); ?>
                <?php if ($plan['monthly_budget'] !== null) {
                    echo ' · Monthly budget ' . $e($money((float) $plan['monthly_budget']));
                } ?>
            </span>
        </div>
        <div class="p202-panel__body">
            <div class="p202-table-wrap mb-3">
                <table class="table p202-table">
                    <thead><tr><th>Check</th><th>How often</th><th>Next run</th><th>Last result</th><th>Where</th></tr></thead>
                    <tbody>
                    <?php foreach ($plan['checks'] as $check) {
                        $run = $latest[$check['id']] ?? null; ?>
                        <tr>
                            <td><?php echo $e($check['title']); ?></td>
                            <td><?php echo $e($cadenceLabel[$check['cadence']] ?? $check['cadence']); ?></td>
                            <td><?php echo $e($when($check['next_run_at'])); ?></td>
                            <td>
                                <?php if ($run === null) {
                                    echo '<span class="p202-pill">not run yet</span>';
                                } elseif ($run['status'] === 'flagged') {
                                    echo '<span class="p202-pill p202-pill--warn">' . $e($run['flagged_rows']) . ' to act on</span>';
                                } elseif ($run['status'] === 'clear') {
                                    echo '<span class="p202-pill p202-pill--good">clear</span>';
                                } elseif ($run['status'] === 'failed') {
                                    echo '<span class="p202-pill p202-pill--bad">could not run</span>';
                                } else {
                                    echo '<span class="p202-pill">' . $e($run['status'] === 'due' ? 'due to look at' : $run['status']) . '</span>';
                                }
                                $watching = $run !== null && in_array($run['status'], ['flagged', 'clear'], true) ? (int) ($run['result']['watch'] ?? 0) : 0;
                                if ($watching > 0) {
                                    echo ' <span class="p202-pill">' . $e($watching) . ' to watch</span>';
                                }
                                if ($run !== null) {
                                    echo ' <span class="text-secondary small">' . $e($when($run['ran_at'])) . '</span>';
                                } ?>
                            </td>
                            <td><?php echo $whereLink($check['where']); ?></td>
                        </tr>
                        <?php $rows = $run !== null && in_array($run['status'], ['flagged', 'clear'], true) ? ($run['result']['rows'] ?? []) : [];
                        $arrivedShare = $run !== null ? (float) ($run['result']['share_arrived'] ?? 1.0) : 1.0;
                        if ($rows !== []) { ?>
                            <tr><td colspan="5">
                                <table class="table table-sm mb-0">
                                    <thead><tr><th>Action</th><th>Name</th><th class="num">Cost</th><th class="num">Conversions</th><th class="num">Income</th><th class="num"><?php echo $plan['target_mode'] === 'roas' ? 'Return' : 'Cost per sale'; ?></th><th class="num">Chance if on target</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($rows as $row) {
                                        $chance = $row['chance_if_on_target'] ?? null; ?>
                                        <tr>
                                            <td><?php echo match ($row['action']) {
                                                'cut' => '<span class="p202-pill p202-pill--bad">cut</span>',
                                                'scale' => '<span class="p202-pill p202-pill--good">scale</span>',
                                                default => '<span class="p202-pill">watch</span>',
                                            }; ?></td>
                                            <td><?php echo $e($row['name'] ?? ('#' . ($row['id'] ?? ''))); ?></td>
                                            <td class="num"><?php echo $e($money((float) $row['cost'])); ?></td>
                                            <td class="num"><?php echo $e($row['conversions']);
                                            if (isset($row['conversions_expected']) && $arrivedShare < 1.0) {
                                                echo ' <span class="text-secondary small">(' . $e(number_format((float) $row['conversions_expected'], 1)) . ' once all are in)</span>';
                                            } ?></td>
                                            <td class="num"><?php echo $e($money((float) $row['income'])); ?></td>
                                            <td class="num"><?php echo $plan['target_mode'] === 'roas'
                                                ? ($row['roas'] === null ? '–' : $e(number_format((float) $row['roas'], 2) . 'x'))
                                                : ($row['cpa'] === null ? 'no sales' : $e($money((float) $row['cpa']))); ?></td>
                                            <td class="num"><?php echo $chance === null ? '–' : $e($chance < 0.001 ? 'under 0.1%' : number_format($chance * 100, 1) . '%'); ?></td>
                                        </tr>
                                    <?php } ?>
                                    </tbody>
                                </table>
                                <p class="text-secondary small mb-0 mt-1">Chance if on target: how often a row exactly on your target would look this far off. A row is cut or scaled only where that is rare enough that fewer than 1 call in 10 is chance; one past the cut point that is not yet is listed to watch.<?php
                                if ($arrivedShare < 1.0) {
                                    echo ' ' . $e(round($arrivedShare * 100)) . '% of this window\'s sales are in by now, from how late your sales usually come; the cost per sale and return count the rest.';
                                } ?></p>
                            </td></tr>
                        <?php }
                    } ?>
                    </tbody>
                </table>
            </div>
            <div class="p202-form-actions">
                <form method="post" action="<?php echo $e($self); ?>" class="d-inline" onsubmit="return confirm('Delete this plan, its checks and their results?');">
                    <?php echo $tokenField; ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="plan_id" value="<?php echo $e($plan['id']); ?>">
                    <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                </form>
                <form method="post" action="<?php echo $e($self); ?>" class="d-inline">
                    <?php echo $tokenField; ?>
                    <input type="hidden" name="action" value="run">
                    <input type="hidden" name="plan_id" value="<?php echo $e($plan['id']); ?>">
                    <button type="submit" class="btn btn-primary btn-sm">Run now</button>
                </form>
            </div>
        </div>
    </div>
<?php } ?>

<form class="p202-panel mb-4" method="get" action="<?php echo $e($self); ?>">
    <input type="hidden" name="suggest" value="1">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Suggest a plan</h2><span class="p202-panel__sub">from your target and your own last 30 days</span></div>
    <div class="p202-panel__body">
        <?php if ($suggestError !== '') {
            echo p202_flash('bad', $suggestError);
        } ?>
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <label class="form-label" for="rp-mode">Judge by</label>
                <select class="form-select" id="rp-mode" name="mode">
                    <option value="cpa"<?php echo $sel('mode', 'cpa', 'cpa'); ?>>Cost per sale</option>
                    <option value="roas"<?php echo $sel('mode', 'roas', 'cpa'); ?>>Return on ad spend</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="rp-target">Target <span class="text-danger">*</span></label>
                <input type="text" inputmode="decimal" class="form-control" id="rp-target" name="target" value="<?php echo $e($typed['target'] ?? ''); ?>" required>
                <div class="form-text">The most you will pay for a sale, or the return you want (3 for 3x).</div>
            </div>
        </div>
        <details class="p202-disclosure mb-3" data-p202-remember="review-plans-advanced"<?php echo array_diff_key($typed, ['mode' => 1, 'target' => 1]) !== [] ? ' open' : ''; ?>>
            <summary>Advanced <span class="p202-disclosure__hint">budget, business type, channels, problems</span></summary>
            <div class="p202-disclosure__body">
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label" for="rp-budget">Monthly ad budget</label>
                        <input type="text" inputmode="decimal" class="form-control" id="rp-budget" name="budget" value="<?php echo $e($typed['budget'] ?? ''); ?>">
                        <div class="form-text">Leave blank to use what you spent in the last 30 days.</div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="rp-aov">Average order value</label>
                        <input type="text" inputmode="decimal" class="form-control" id="rp-aov" name="aov" value="<?php echo $e($typed['aov'] ?? ''); ?>">
                        <div class="form-text">Return on ad spend only. Leave blank to use income per sale.</div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="rp-type">Business</label>
                        <select class="form-select" id="rp-type" name="type">
                            <?php foreach (PlanBuilder::TYPES as $key => $type) { ?>
                                <option value="<?php echo $e($key); ?>"<?php echo $sel('type', $key, 'ecom'); ?>><?php echo $e($type['label']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <span class="form-label d-block" id="rp-channels-label">Ad platforms you buy from</span>
                    <div class="d-flex flex-wrap gap-3" role="group" aria-labelledby="rp-channels-label">
                        <?php foreach (PlanBuilder::CHANNELS as $key => $label) { ?>
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="channels[]" value="<?php echo $e($key); ?>" id="rp-ch-<?php echo $e($key); ?>"<?php echo $ticked('channels', $key); ?>><label class="form-check-label" for="rp-ch-<?php echo $e($key); ?>"><?php echo $e($label); ?></label></div>
                        <?php } ?>
                    </div>
                </div>
                <div class="mb-1">
                    <span class="form-label d-block" id="rp-problems-label">What goes wrong most</span>
                    <?php foreach (PlanBuilder::PROBLEMS as $key => $label) { ?>
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="problems[]" value="<?php echo $e($key); ?>" id="rp-pr-<?php echo $e($key); ?>"<?php echo $ticked('problems', $key); ?>><label class="form-check-label" for="rp-pr-<?php echo $e($key); ?>"><?php echo $e($label); ?></label></div>
                    <?php } ?>
                    <div class="form-text">Checks for what you tick come first.</div>
                </div>
            </div>
        </details>
        <div class="p202-form-actions">
            <button type="submit" class="btn btn-primary">Suggest a plan</button>
        </div>
    </div>
</form>

<?php if ($suggestion !== null && $suggestion['draft'] === null) {
    echo p202_flash('warn', 'Give a target to get a plan you can save.');
} elseif ($suggestion !== null) { ?>
    <form class="p202-panel mb-4" method="post" action="<?php echo $e($self); ?>">
        <?php echo $tokenField; ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="draft" value="<?php echo $e(json_encode($suggestion['draft'], JSON_THROW_ON_ERROR)); ?>">
        <div class="p202-panel__head"><h2 class="p202-panel__title">Suggested plan</h2>
            <span class="p202-panel__sub"><?php echo $e(count($suggestion['checks'])); ?> checks
                <?php if (isset($suggestion['filled_from_data']['budget'])) {
                    echo ' · budget ' . $e($money((float) $suggestion['filled_from_data']['budget'])) . ', from your last 30 days';
                } ?>
            </span>
        </div>
        <div class="p202-panel__body">
            <div class="p202-table-wrap mb-3">
                <table class="table p202-table">
                    <thead><tr><th>Check</th><th>How often</th><th>Why</th><th>Where</th></tr></thead>
                    <tbody>
                    <?php foreach ($suggestion['checks'] as $i => $check) {
                        $cadence = $suggestion['draft']['checks'][$i]['cadence']; ?>
                        <tr>
                            <td><?php echo $e($check['title']); ?></td>
                            <td><?php echo $e($cadenceLabel[$cadence] ?? $cadence); ?></td>
                            <td><?php echo $e($check['why']); ?></td>
                            <td><?php echo $whereLink($check['where']); ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
            <?php if ($suggestion['skipped'] !== []) { ?>
                <p class="text-secondary small">Left out: <?php echo $e(implode('; ', array_map(static fn (array $s): string => $s['title'] . ' (' . $s['why'] . ')', $suggestion['skipped']))); ?></p>
            <?php } ?>
            <div class="row g-3 align-items-end">
                <div class="col-md-6">
                    <label class="form-label" for="rp-name">Plan name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="rp-name" name="name" maxlength="100" value="Review plan" required>
                </div>
                <div class="col-md-6 p202-form-actions">
                    <button type="submit" class="btn btn-primary">Save this plan</button>
                </div>
            </div>
            <div class="form-text">Checks run on their schedule at 6 a.m. in your time zone, weekly ones on Mondays, and read whole days ending yesterday (<?php echo $e(Cadence::defaultLookback('weekly', 'wasted_spend')); ?> days for a weekly check).</div>
        </div>
    </form>
<?php } ?>

<?php template_bottom();
