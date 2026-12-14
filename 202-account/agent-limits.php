<?php

declare(strict_types=1);

include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';

use Api\V3\Controllers\AgentGuardController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AgentGuardGate;
use Prosper202\AgentGuard\UnreadableGuardException;

/*
 * Account › AI agent limits: the caps, step limits, approvals and kill switch
 * the writes of an agent using an API key are held to, and the log of every
 * decision. The figures and the save are GET and PUT /agent-guard's, from
 * the same controller, which refuses a malformed value with a sentence
 * naming it. The limits hold the keys minted on Account › API keys, so the
 * page asks what minting one asks.
 *
 * The form posts every value it shows; the policy's tools and default
 * action, which it does not show, are kept as saved (the API and
 * `p202 agent-guard set --policy-file` change those).
 */

AUTH::require_user();

if (!$userObj->hasPermission('access_to_personal_settings')) {
    header('location: ' . get_absolute_url() . '202-account/');
    exit;
}

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self = '202-account/agent-limits.php';
$userId = (int) $_SESSION['user_own_id'];
$clock = static fn (): int => (int) floor(microtime(true) * 1000);
$controller = new AgentGuardController($db, $userId, AgentGuardGate::forRequest($db, '', $userId, true), 'signed in as user ' . $userId, $clock);

/** The form's number fields: name => [policy group, key, label, help, unit]. */
$numberFields = [
    'daily_spend' => ['caps', 'daily_spend', 'Daily spend cap', 'The most the account may spend in a day on every platform, from midnight in the account\'s time zone. 0 turns it off.', 'money'],
    'monthly_spend' => ['caps', 'monthly_spend', 'Monthly spend cap', 'The most the account may spend in its month (its own time zone), projected from today\'s budgets. 0 turns it off.', 'money'],
    'campaign_daily_budget' => ['caps', 'campaign_daily_budget', 'Largest campaign budget', 'The largest daily budget one campaign may have. 0 turns it off.', 'money'],
    'max_budget_change_pct' => ['steps', 'max_budget_change_pct', 'Largest budget raise', 'In percent, in one change; a larger one waits for you.', '%'],
    'max_bid_change_pct' => ['steps', 'max_bid_change_pct', 'Largest bid raise', 'In percent, in one change; a larger one waits for you.', '%'],
    'max_changes_per_24h' => ['steps', 'max_changes_per_24h', 'Changes in 24 hours', 'The most changes to what spends.', ''],
    'cooldown_hours' => ['steps', 'cooldown_hours', 'Hours between raises', 'Before the same campaign may be raised again.', 'hours'],
    'budget_increase_over' => ['approval', 'budget_increase_over', 'Ask a person for raises over', 'A raise larger than this a day waits for a person. 0 turns it off.', 'money'],
    'target_cpa' => ['kill_switch', 'target_cpa', 'Target cost per conversion', 'The kill switch trips when far fewer sales came than this cost per sale would bring. 0 turns it off.', 'money'],
    'cpa_multiple' => ['kill_switch', 'cpa_multiple', 'Judged at this multiple of the target', 'It trips when so few sales at this cost would come by chance less than once in 2,400 checks. 1 judges at the target.', '×'],
    'roas_floor' => ['kill_switch', 'roas_floor', 'Trips below this return on spend', 'Sales value over spend, judged the same way. 0 turns it off.', '×'],
    'hours' => ['kill_switch', 'hours', 'Hours it reads', 'Of clicks, with their spend and sales, before the newest hours, too young for half their sales to be in.', 'hours'],
    'min_spend' => ['kill_switch', 'min_spend', 'Spend before it may trip', 'In those hours. It also waits until they would bring 5 sales at the target.', 'money'],
    'spend_multiple' => ['anomaly', 'spend_multiple', 'Spend spike', 'A full hour spending this many times the usual waits for a person. 0 turns it off.', '×'],
];
$fieldErrors = [];
$extraFlashes = [];
$posted = null;
// What the form shows and a save rewrites: a save over a newer version is refused.
$shownOf = static fn (array $data): array => array_intersect_key($data, array_flip(['saved', 'enabled', 'applies_to', 'policy']));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
        p202_account_redirect($self);
    }
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    try {
        if ($action === 'kill' || $action === 'reset') {
            try {
                $controller->kill([], $action === 'kill');
            } catch (UnreadableGuardException) {
                // The switch is written before the limits are read back.
            }
            p202_account_flash('ok', $action === 'kill'
                ? 'The kill switch is on: keys the limits hold may only pause until you reset it.'
                : 'The kill switch is reset.');
            p202_account_redirect($self);
        }
        if ($action === 'start_over') {
            $controller->startOver();
            p202_account_flash('ok', 'The limits are back at their starting values, in a dry run that holds every API key. Check them and save.');
            p202_account_redirect($self);
        }
        if ($action !== 'save') {
            p202_account_flash('bad', 'Nothing was changed: the form did not say what to do.');
            p202_account_redirect($self);
        }
        $current = p202_account_require_shown($db, $userId, 'agent_limits', static fn (): array => $shownOf($controller->get()['data']), $self);
        $posted = $_POST;
        $policy = $current['policy'];
        $mode = isset($_POST['mode']) && is_string($_POST['mode']) ? $_POST['mode'] : '';
        $appliesTo = isset($_POST['applies_to']) && is_string($_POST['applies_to']) ? $_POST['applies_to'] : '';
        $policy['mode'] = $mode;
        foreach ($numberFields as $name => [$group, $key, $label]) {
            $text = isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
            if (preg_match('/^[0-9]{1,12}(\.[0-9]{1,6})?$/D', $text) !== 1) {
                $fieldErrors['policy.' . $group . '.' . $key] = $label . ': a number of 0 or more, with up to 6 decimals.';
                continue;
            }
            $policy[$group][$key] = str_contains($text, '.') ? (float) $text : (int) $text;
        }
        $policy['approval']['new_spend'] = isset($_POST['new_spend']) && $_POST['new_spend'] === '1';
        if ($fieldErrors !== []) {
            throw new ValidationException('The AI agent limits were not saved', $fieldErrors);
        }
        $controller->put([
            'enabled' => isset($_POST['enabled']) && $_POST['enabled'] === '1',
            'applies_to' => $appliesTo,
            'policy' => $policy,
        ]);
        p202_account_flash('ok', 'The AI agent limits are saved.');
        p202_account_redirect($self);
    } catch (ValidationException $invalid) {
        $fieldErrors = $invalid->getFieldErrors();
        $extraFlashes[] = ['kind' => 'bad', 'text' => $invalid->getMessage() . ': see the fields marked below.'];
    } catch (NotFoundException $missing) {
        p202_account_flash('bad', 'Save the limits once before using the kill switch.');
        p202_account_redirect($self);
    } catch (\Throwable $failed) {
        error_log('202-account: AI agent limits: ' . $failed->getMessage());
        p202_account_flash('bad', 'The AI agent limits could not be changed just now; nothing changed. Try again.');
        p202_account_redirect($self);
    }
}

$view = null;
$entries = [];
$readError = '';
$unreadable = false;
try {
    $view = $controller->get()['data'];
    $entries = $controller->log(['limit' => '50'])['data'];
} catch (UnreadableGuardException $failed) {
    error_log('202-account: AI agent limits do not read: ' . $failed->getMessage());
    $unreadable = true;
    $readError = 'The saved AI agent limits do not read, so every write an API key sends is refused until they are saved again. Start over from the starting limits, then set them as you want them.';
} catch (\Throwable $failed) {
    error_log('202-account: AI agent limits could not be read: ' . $failed->getMessage());
    $readError = 'The AI agent limits could not be read just now. Nothing is shown rather than limits that may not be the ones in force.';
}

$value = static function (string $name, string $group, string $key) use ($view, $posted): string {
    if (is_array($posted) && isset($posted[$name]) && is_string($posted[$name])) {
        return $posted[$name];
    }
    $v = $view['policy'][$group][$key] ?? 0;

    return is_float($v) ? rtrim(rtrim(sprintf('%.6F', $v), '0'), '.') : (string) $v;
};
$fieldError = static fn (string $group, string $key): string => p202_account_field_error($fieldErrors, 'policy.' . $group . '.' . $key);
$invalid = static fn (string $group, string $key): string => p202_account_invalid($fieldErrors, 'policy.' . $group . '.' . $key);
$decisionPill = static fn (string $d): string => match ($d) {
    'allow' => 'p202-pill--good',
    'deny' => 'p202-pill--bad',
    default => 'p202-pill--warn',
};

template_top('AI agent limits');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-shield-check"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">AI agent limits</h1>
        <p class="p202-page-header__desc">Caps and step limits on what an agent using an API key may change, the changes that wait for you, and a kill switch. Every write a held key sends is checked before it runs and logged here. You, signed in, are never held.</p>
    </div>
</div>

<?php echo p202_account_render_flashes($extraFlashes); ?>

<?php if ($view === null) { ?>
    <?php echo p202_flash('bad', $readError); ?>
    <?php if ($unreadable) { ?>
<div class="p202-panel">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Start over</h2></div>
    <div class="p202-panel__body">
        <p class="text-secondary">Saves the starting limits in a dry run that holds every API key: each write a key sends is refused and logged with what the limits would decide. The kill switch stays as it is.</p>
        <div class="p202-form-actions">
            <form method="post" action="<?php echo $e(get_absolute_url() . $self); ?>">
                <?php echo p202_account_token_field(); ?>
                <input type="hidden" name="action" value="start_over">
                <button type="submit" class="btn btn-primary">Start over from the starting limits</button>
            </form>
            <form method="post" id="agent-limits-repair-kill" action="<?php echo $e(get_absolute_url() . $self); ?>">
                <?php echo p202_account_token_field(); ?>
                <input type="hidden" name="action" value="kill">
                <button type="submit" class="btn btn-danger">Turn the kill switch on</button>
            </form>
        </div>
    </div>
</div>
    <?php } ?>
<?php } else {
    $currency = (string) $view['policy']['currency'];
    $money = static fn (float $amount): string => $e(dollar_format($amount, $currency));
    $status = $view['status'];
    $caps = $view['policy']['caps'];
    $kill = $status['kill_switch'];
    ?>
<div class="p202-tiles mb-4">
    <div class="p202-tile<?php echo $view['enabled'] ? ' is-good' : ' is-muted'; ?>">
        <div class="p202-tile__label">Limits</div>
        <div class="p202-tile__value"><?php echo !$view['enabled'] ? 'Off' : ($view['policy']['mode'] === 'enforce' ? 'Enforcing' : 'Dry run'); ?></div>
        <div class="p202-tile__sub"><?php echo !$view['saved'] ? 'not saved yet' : ($view['applies_to'] === 'api_keys' ? 'every API key' : 'AI assistant connections'); ?></div>
    </div>
    <div class="p202-tile<?php echo $view['killed'] || $kill['tripped'] ? ' is-bad' : ''; ?>">
        <div class="p202-tile__label">Kill switch</div>
        <div class="p202-tile__value"><?php echo $view['killed'] ? 'On' : ($kill['tripped'] ? 'Tripped' : 'Off'); ?></div>
        <div class="p202-tile__sub"><?php echo $e($view['killed'] ? (string) $view['killed_by'] : (string) ($kill['text'] ?? '')); ?></div>
    </div>
    <div class="p202-tile">
        <div class="p202-tile__label">Spend today</div>
        <div class="p202-tile__value"><?php echo $money((float) $status['spend_today']); ?></div>
        <div class="p202-tile__sub"><?php echo $caps['daily_spend'] > 0 ? 'of ' . $money((float) $caps['daily_spend']) : 'no daily cap'; ?></div>
    </div>
    <div class="p202-tile">
        <div class="p202-tile__label">Spend this month</div>
        <div class="p202-tile__value"><?php echo $money((float) $status['spend_month']); ?></div>
        <div class="p202-tile__sub"><?php echo $caps['monthly_spend'] > 0 ? 'of ' . $money((float) $caps['monthly_spend']) : 'no monthly cap'; ?></div>
    </div>
    <div class="p202-tile">
        <div class="p202-tile__label">Changes in 24 hours</div>
        <div class="p202-tile__value"><?php echo (int) $status['changes_24h']; ?></div>
        <div class="p202-tile__sub">of <?php echo $e($view['policy']['steps']['max_changes_per_24h']); ?></div>
    </div>
</div>
    <?php foreach ((array) $status['unknown'] as $why) { ?>
        <?php echo p202_flash('warn', (string) $why); ?>
    <?php } ?>

<div class="row g-4">
    <div class="col-lg-7">
        <form class="p202-panel" method="post" action="<?php echo $e(get_absolute_url() . $self); ?>">
            <?php echo p202_account_token_field(); ?>
            <input type="hidden" name="action" value="save">
            <?php echo p202_account_shown_field('agent_limits', $shownOf($view)); ?>
            <div class="p202-panel__head"><h2 class="p202-panel__title">Limits</h2><span class="p202-panel__sub">in <?php echo $e($currency); ?></span></div>
            <div class="p202-panel__body">
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="agent-enabled" name="enabled" value="1"<?php echo (is_array($posted) ? ($posted['enabled'] ?? '') === '1' : $view['enabled']) ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="agent-enabled">Hold agents to these limits</label>
                </div>
                <fieldset class="mb-3">
                    <legend class="form-label fs-6">Mode</legend>
                    <?php $mode = is_array($posted) ? (string) ($posted['mode'] ?? '') : (string) $view['policy']['mode']; ?>
                    <div class="form-check">
                        <input class="form-check-input<?php echo p202_account_invalid($fieldErrors, 'policy.mode'); ?>" type="radio" name="mode" id="agent-mode-dry" value="dry_run"<?php echo $mode === 'dry_run' ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="agent-mode-dry">Dry run</label>
                        <div class="form-text">Every write a held key sends is logged with what the limits would decide, and none runs. Watch the log below until it decides what you would.</div>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input<?php echo p202_account_invalid($fieldErrors, 'policy.mode'); ?>" type="radio" name="mode" id="agent-mode-enforce" value="enforce"<?php echo $mode === 'enforce' ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="agent-mode-enforce">Enforce</label>
                        <div class="form-text">A write the limits allow runs; one they refuse does not; one that waits for you can be sent again as a proposal for you to apply.</div>
                    </div>
                    <?php echo p202_account_field_error($fieldErrors, 'policy.mode'); ?>
                </fieldset>
                <?php foreach (['daily_spend', 'monthly_spend', 'campaign_daily_budget'] as $name) {
                    [$group, $key, $label, $help] = $numberFields[$name]; ?>
                <div class="mb-3">
                    <label class="form-label" for="agent-<?php echo $name; ?>"><?php echo $e($label); ?></label>
                    <input type="text" inputmode="decimal" class="form-control<?php echo $invalid($group, $key); ?>" id="agent-<?php echo $name; ?>" name="<?php echo $name; ?>" value="<?php echo $e($value($name, $group, $key)); ?>">
                    <div class="form-text"><?php echo $e($help); ?></div>
                    <?php echo $fieldError($group, $key); ?>
                </div>
                <?php } ?>
                <details class="p202-disclosure mb-3" data-p202-remember="agent-limits-advanced"<?php echo array_diff_key($fieldErrors, array_flip(['policy.mode', 'policy.caps.daily_spend', 'policy.caps.monthly_spend', 'policy.caps.campaign_daily_budget'])) !== [] ? ' open' : ''; ?>>
                    <summary>Advanced <span class="p202-disclosure__hint">which keys, step limits, approvals, kill switch, spend spikes</span></summary>
                    <div class="p202-disclosure__body">
                        <fieldset class="mb-3">
                            <legend class="form-label fs-6">Which keys they hold</legend>
                            <?php $appliesTo = is_array($posted) ? (string) ($posted['applies_to'] ?? '') : (string) $view['applies_to']; ?>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="applies_to" id="agent-applies-ai" value="ai_connections"<?php echo $appliesTo === 'ai_connections' ? ' checked' : ''; ?>>
                                <label class="form-check-label" for="agent-applies-ai">Keys made by connecting an AI assistant</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="applies_to" id="agent-applies-all" value="api_keys"<?php echo $appliesTo === 'api_keys' ? ' checked' : ''; ?>>
                                <label class="form-check-label" for="agent-applies-all">Every API key, scripts included</label>
                            </div>
                            <?php echo p202_account_field_error($fieldErrors, 'applies_to'); ?>
                        </fieldset>
                        <div class="row g-3">
                            <?php foreach (array_slice($numberFields, 3, null, true) as $name => [$group, $key, $label, $help]) { ?>
                            <div class="col-sm-6">
                                <label class="form-label" for="agent-<?php echo $name; ?>"><?php echo $e($label); ?></label>
                                <input type="text" inputmode="decimal" class="form-control<?php echo $invalid($group, $key); ?>" id="agent-<?php echo $name; ?>" name="<?php echo $name; ?>" value="<?php echo $e($value($name, $group, $key)); ?>">
                                <div class="form-text"><?php echo $e($help); ?></div>
                                <?php echo $fieldError($group, $key); ?>
                            </div>
                            <?php } ?>
                        </div>
                        <div class="form-check mt-3">
                            <?php $newSpend = is_array($posted) ? ($posted['new_spend'] ?? '') === '1' : (bool) $view['policy']['approval']['new_spend']; ?>
                            <input class="form-check-input" type="checkbox" id="agent-new-spend" name="new_spend" value="1"<?php echo $newSpend ? ' checked' : ''; ?>>
                            <label class="form-check-label" for="agent-new-spend">Turning on or creating something that spends waits for you</label>
                        </div>
                        <?php foreach (array_filter($fieldErrors, static fn (string $k): bool => str_starts_with($k, 'policy.rules') || str_starts_with($k, 'policy.tools'), ARRAY_FILTER_USE_KEY) as $why) { ?>
                        <div class="invalid-feedback d-block"><?php echo $e($why); ?></div>
                        <?php } ?>
                    </div>
                </details>
                <div class="p202-form-actions">
                    <button type="submit" class="btn btn-primary">Save limits</button>
                </div>
            </div>
        </form>
    </div>
    <div class="col-lg-5">
        <div class="p202-panel">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Kill switch</h2></div>
            <div class="p202-panel__body">
                <p class="text-secondary">While it is on, keys the limits hold may only pause. It turns on by itself when the figures trip it, in enforce mode, and stays on until you reset it. The figures are judged once 20 sales on clicks a month old or more show how long sales take to come.</p>
                <form method="post" id="agent-limits-kill" action="<?php echo $e(get_absolute_url() . $self); ?>">
                    <?php echo p202_account_token_field(); ?>
                    <?php if ($view['killed']) { ?>
                    <input type="hidden" name="action" value="reset">
                    <button type="submit" class="btn btn-secondary"<?php echo $view['saved'] ? '' : ' disabled'; ?>>Reset the kill switch</button>
                    <?php } else { ?>
                    <input type="hidden" name="action" value="kill">
                    <button type="submit" class="btn btn-danger"<?php echo $view['saved'] ? '' : ' disabled'; ?>>Turn the kill switch on</button>
                    <?php } ?>
                </form>
                <?php if (!$view['saved']) { ?>
                <div class="form-text mt-2">Save the limits once to use it.</div>
                <?php } ?>
            </div>
        </div>
    </div>
</div>

<section class="p202-section mt-4">
    <h2 class="p202-section__title">Recent decisions</h2>
    <?php if ($entries === []) { ?>
    <div class="p202-empty">
        <i class="bi bi-journal-text p202-empty__icon"></i>
        <strong class="p202-empty__title">Nothing logged yet</strong>
        <div>Each write a held key sends, and each check an agent asks, is listed here with the decision and why.</div>
    </div>
    <?php } else { ?>
    <div class="p202-table-wrap">
        <table class="table table-hover p202-table">
            <thead><tr><th>When (UTC)</th><th>Agent</th><th>Change</th><th>Decision</th><th>Ran</th><th>Why</th></tr></thead>
            <tbody>
            <?php foreach ($entries as $row) { ?>
                <tr>
                    <td><?php echo $e(substr($row['ts'], 0, 16)); ?></td>
                    <td><?php echo $e($row['agent']); ?></td>
                    <td><?php echo $e($row['tool']); ?>
                    <?php if ($row['campaign'] !== null) { ?>
                        <span class="text-secondary"><?php echo $e($row['campaign']); ?></span>
                    <?php } ?></td>
                    <td><span class="p202-pill <?php echo $decisionPill($row['decision']); ?>"><?php echo $e($row['decision']); ?></span><?php echo $row['mode'] !== 'enforce' ? ' <span class="text-secondary">dry run</span>' : ''; ?></td>
                    <td><?php echo $row['executed'] ? 'yes' : 'no'; ?></td>
                    <td><?php echo $e(implode(' ', array_map(static fn (array $r): string => (string) $r['text'], $row['reasons']))); ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    <?php } ?>
</section>
<?php }

template_bottom();
