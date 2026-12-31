<?php

declare(strict_types=1);

include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';

use Prosper202\Benchmarks\BenchmarkDeletes;
use Prosper202\Benchmarks\BenchmarkReader;
use Prosper202\Benchmarks\BenchmarksClient;
use Prosper202\Benchmarks\BenchmarkStore;
use Prosper202\Benchmarks\Group;
use Prosper202\Benchmarks\InstallRefusal;
use Prosper202\Benchmarks\NextContribution;
use Prosper202\Benchmarks\Period;
use Prosper202\Benchmarks\Registry;
use Prosper202\Benchmarks\SourceKinds;
use Prosper202\Benchmarks\ValueRefused;
use Prosper202\Database\Connection;
use Prosper202\Http\PostedId;
use Prosper202\Http\PostedSwitch;
use Prosper202\Install\HeldFeatures;

/*
 * My Account › Shared benchmarks: the account's choice to contribute to the
 * shared benchmarks, one switch per tool, all off until switched on; the
 * group it is compared within (picked, never inferred); beside each tool, in
 * plain words, what it sends and the exact JSON of its next send
 * (NextContribution, the payload the sender sends); the sent log; and
 * deletes, which switch the tool off and ask the service to delete its rows,
 * pending until the service confirms. Switching a tool off stops sending and
 * deletes nothing.
 */

AUTH::require_user();

if (!HeldFeatures::isOpen(HeldFeatures::SHARED_BENCHMARKS)) {
    p202_account_redirect('202-account/');
}

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$userId = (int) $_SESSION['user_own_id'];
$conn = new Connection($db);
$registry = Registry::forDatabase($db);
$store = new BenchmarkStore($conn, $registry);
// The page waits a few seconds at most for the service; the cron jobs wait longer.
$client = static fn (): BenchmarksClient => new BenchmarksClient(null, 4);
$self = '202-account/benchmarks.php';
$isAdmin = isset($userObj) && is_object($userObj) && method_exists($userObj, 'hasPermission') && $userObj->hasPermission('access_to_settings');

$errors = [];
$posted = null;
// The kinds the kinds form shows: each source's kind, '' for none.
$kindsShown = static fn (array $sources): array => array_map(static fn (array $source): string => $source['kind'] ?? '', $sources);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', 'This form expired or did not come from this page, so nothing changed. Reload the page and try again.');
        p202_account_redirect($self);
    }
    $action = $_POST['action'] ?? null;
    if ($action === 'save') {
        p202_account_require_shown($db, $userId, 'benchmarks', static fn (): array => $store->shown($userId), $self . '#settings');
        $pick = static function (mixed $value, string $field) use (&$errors): ?string {
            if ($value === '') {
                return null;
            }
            if (!is_string($value)) {
                $errors[$field] = 'Pick one of the listed values.';

                return null;
            }

            return $value;
        };
        $businessType = $pick($_POST['business_type'] ?? null, 'business_type');
        $region = $pick($_POST['region'] ?? null, 'region');
        $postedTools = $_POST['tools'] ?? null;
        $switches = [];
        if (!is_array($postedTools)) {
            $errors['tools'] = 'The form did not send the switches. Reload the page and try again.';
        } else {
            foreach (array_keys($postedTools) as $tool) {
                if (!$registry->has((string) $tool)) {
                    $errors['tools'] = 'The form sent a tool this install does not have (' . $tool . '). Reload the page and try again.';
                }
            }
            foreach ($registry->tools() as $tool) {
                $on = PostedSwitch::read($postedTools[$tool] ?? null, 'on', 'off');
                if ($on === null) {
                    $errors['tools'] = 'The form did not say whether ' . $tool . ' is on or off. Reload the page and try again.';
                    continue;
                }
                $switches[$tool] = $on;
            }
        }
        $posted = ['business_type' => $businessType, 'region' => $region, 'switches' => $switches];
        if ($errors === []) {
            $saved = false;
            try {
                $store->save($userId, $businessType, $region, $switches, time());
                $saved = true;
            } catch (ValueRefused $refused) {
                $field = str_starts_with($refused->field, 'tools.') ? 'tools' : $refused->field;
                $errors[$field] = ucfirst($refused->why);
            } catch (\Throwable $failed) {
                // A save waits for a contribution being posted (ContributionSender holds the account's lock).
                error_log('Shared benchmarks: the settings of account ' . $userId . ' could not be saved: ' . $failed->getMessage());
                p202_account_flash('bad', 'Your settings were not saved just now, so nothing changed. Try again in a minute.');
                p202_account_redirect($self . '#settings');
            }
            if ($saved) {
                $on = array_keys(array_filter($switches));
                p202_account_flash('ok', $on === []
                    ? 'Saved. Every tool is off, so nothing is sent.'
                    : 'Saved. The next daily send sends what each switched-on tool shows below.');
                p202_account_redirect($self . '#settings');
            }
        }
    } elseif ($action === 'delete') {
        $tool = $_POST['tool'] ?? null;
        if (!is_string($tool) || ($tool !== BenchmarkStore::EVERY_TOOL && !$registry->has($tool))) {
            p202_account_flash('bad', 'The form did not name a tool to delete, so nothing was deleted. Reload the page and try again.');
            p202_account_redirect($self . '#delete');
        }
        $what = $tool === BenchmarkStore::EVERY_TOOL ? 'everything you shared' : 'what you shared from ' . $registry->definition($tool)->title();
        try {
            $result = (new BenchmarkDeletes($conn, $db, $registry, $client))->request($userId, $tool, time());
        } catch (\Throwable $failed) {
            error_log('Shared benchmarks: the delete of ' . $tool . ' for account ' . $userId . ' failed: ' . $failed->getMessage());
            p202_account_flash('bad', 'The delete of ' . $what . ' could not be finished just now. If it shows as pending below, it is tried again every hour; if not, nothing was recorded, so try again.');
            p202_account_redirect($self . '#delete');
        }
        if ($result['state'] === 'deleted') {
            $counts = [];
            foreach ($result['deleted'] as $deletedTool => $count) {
                $title = $registry->has($deletedTool) ? $registry->definition($deletedTool)->title() : $deletedTool;
                $counts[] = $title . ': ' . $count . ($count === 1 ? ' row' : ' rows');
            }
            p202_account_flash('ok', 'Deleted ' . $what . ' (' . implode(', ', $counts) . '; receipt ' . $result['receipt_id'] . '). '
                . BenchmarkDeletes::DELETED_SENTENCE);
        } elseif ($result['state'] === 'pending' && isset(InstallRefusal::WAITING[$result['error']])) {
            p202_account_flash('warn', 'The delete of ' . $what . ' is pending. Sharing is switched off and nothing more is sent. '
                . $result['error']);
        } elseif ($result['state'] === 'pending') {
            p202_account_flash('warn', 'The benchmarks service could not be reached, so the delete of ' . $what . ' is pending. '
                . 'Sharing is switched off and nothing more is sent; the delete is tried again every hour and shows here as pending until the service confirms it.');
        } elseif ($result['state'] === 'refused') {
            p202_account_flash('bad', 'The benchmarks service refused the delete: ' . $result['error'] . '. Sharing is switched off.');
        } else {
            p202_account_flash('info', 'Nothing was ever sent, so there was nothing to delete. Sharing is switched off.');
        }
        p202_account_redirect($self . '#delete');
    } elseif ($action === 'kinds') {
        p202_account_require_shown($db, $userId, 'benchmark_kinds', static fn (): array => $kindsShown((new SourceKinds($conn))->of($userId)), $self . '#kinds');
        $postedKinds = $_POST['kinds'] ?? null;
        $kinds = [];
        if (!is_array($postedKinds)) {
            $errors['kinds'] = 'The form did not send the kinds of traffic. Reload the page and try again.';
        } else {
            foreach ($postedKinds as $key => $kind) {
                $id = PostedId::read((string) $key);
                if ($id === null || !is_string($kind)) {
                    $errors['kinds'] = 'The form sent a traffic source it should not have. Reload the page and try again.';
                    break;
                }
                $kinds[$id] = $kind;
            }
        }
        if ($errors === []) {
            try {
                (new SourceKinds($conn))->save($userId, $kinds, time());
                p202_account_flash('ok', 'Saved the kinds of traffic.');
                p202_account_redirect($self . '#kinds');
            } catch (ValueRefused $refused) {
                $errors['kinds'] = 'Nothing was saved: ' . $refused->field . ' ' . $refused->why . '.';
            }
        }
    } else {
        p202_account_flash('bad', 'The form did not say what to do, so nothing changed. Reload the page and try again.');
        p202_account_redirect($self);
    }
}

$now = time();
$sourceKinds = (new SourceKinds($conn))->of($userId);
$kindLabels = ['search' => 'Search', 'social' => 'Social', 'native' => 'Native', 'display' => 'Display', 'video' => 'Video', 'other' => 'Other'];
$settings = $store->settings($userId);
$switches = $store->switches($userId);
$shown = $store->shown($userId);
$values = $posted ?? $shown;
$hasGroup = $settings['business_type'] !== null && $settings['region'] !== null;
$pendingDeletes = $store->queuedDeletes($userId);
$pendingWaiting = null;
foreach ($pendingDeletes as $row) {
    if (is_string($row['error']) && isset(InstallRefusal::WAITING[$row['error']])) {
        $pendingWaiting = $row['error'];
    }
}
$ownWaiting = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['error'], $store->waitingContributions($userId))));
$waitingOnInstall = [];
foreach ($isAdmin ? $store->waitingOnTheInstall() : [] as $row) {
    $waitingOnInstall[(string) $row['error']][] = $row;
}
$pendingFor = static function (string $tool) use ($pendingDeletes): bool {
    foreach ($pendingDeletes as $row) {
        if ((string) $row['tool'] === $tool || (string) $row['tool'] === BenchmarkStore::EVERY_TOOL) {
            return true;
        }
    }

    return false;
};
$privacy = (new BenchmarkReader($conn, $db, $registry, $client))->privacy($userId, $now);
$budget = $store->budget($userId);
$showAll = $isAdmin && ($_GET['log'] ?? null) === 'all';
$log = $store->sends($showAll ? null : $userId, 100);
$period = Period::current($now);
$epsilon = $privacy['privacy']['epsilon_release'] ?? null;
$perYear = $privacy['privacy']['releases_per_year'] ?? null;
$number = static fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');

$next = [];
foreach ($registry->tools() as $tool) {
    try {
        $next[$tool] = NextContribution::of($store, $registry, $userId, $tool, $now);
    } catch (\Throwable $failed) {
        error_log('Shared benchmarks: the preview of ' . $tool . ' for account ' . $userId . ' failed: ' . $failed->getMessage());
        $next[$tool] = null;
    }
}

/** What each part of a contribution is, for the table under its JSON. */
$fieldRows = static function (string $tool) use ($registry): array {
    $definition = $registry->definition($tool);
    $rows = [
        ['contributor_id', 'A random id made for this account the first time it switches a tool on. It is not your user id, email or install, and it is the same for every tool.'],
        ['contribution.tool, version', 'Which tool and which version of what it sends.'],
        ['contribution.period', 'The half-year the contribution is for: January to June (H1) or July to December (H2). One per tool per half-year.'],
        ['contribution.encoding', 'How the values are written; plain-v1 is the only one now.'],
        ['contribution.replaces', 'true when this replaces what was sent earlier in the same half-year, because your group or the figures changed. Only the latest counts.'],
        ['contribution.group.business_type', 'Your business type, as you picked it.'],
        ['contribution.group.region', 'Your region, as you picked it.'],
    ];
    foreach ($definition->groupFields() as $field) {
        $rows[] = ['contribution.group.' . $field->name, $field->label . '.'];
    }
    foreach ($definition->fields() as $field) {
        $rows[] = ['contribution.values.' . $field->name, $field->label . '.'];
    }

    return $rows;
};

$statusPill = static function (string $status) use ($e): string {
    $class = match (true) {
        in_array($status, BenchmarkStore::ACKNOWLEDGED, true), $status === BenchmarkStore::DELETED => ' p202-pill--good',
        $status === BenchmarkStore::QUEUED => ' p202-pill--warn',
        $status === BenchmarkStore::REFUSED => ' p202-pill--bad',
        default => '',
    };
    $words = [
        'stored' => 'stored', 'already_stored' => 'already stored', 'replaced' => 'replaced',
        BenchmarkStore::QUEUED => 'pending', BenchmarkStore::REFUSED => 'refused', BenchmarkStore::DELETED => 'deleted',
        BenchmarkStore::EXPIRED => 'expired, never sent', BenchmarkStore::WITHDRAWN => 'deleted on request',
    ][$status] ?? $status;

    return '<span class="p202-pill' . $class . '">' . $e($words) . '</span>';
};

template_top('Shared benchmarks');  ?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-people"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Shared benchmarks</h1>
        <p class="p202-page-header__desc">Compare your figures with businesses like yours. Nothing is shared until you switch a tool on, and each tool shows you exactly what it sends first.</p>
    </div>
</div>

<?php echo p202_account_render_flashes(); ?>

<?php if ($ownWaiting !== []) { ?>
<section class="p202-panel mb-4" id="contributions-waiting">
    <div class="p202-panel__body">
        <?php foreach ($ownWaiting as $error) { ?>
        <p><span class="p202-pill p202-pill--warn">Contribution waiting</span> <?php echo $e($error . ' ' . InstallRefusal::WAITING[$error]); ?></p>
        <?php } ?>
    </div>
</section>
<?php } ?>

<?php if ($waitingOnInstall !== []) { ?>
<section class="p202-panel mb-4" id="waiting-on-install">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Waiting on this install</h2></div>
    <div class="p202-panel__body">
        <?php foreach ($waitingOnInstall as $error => $rows) {
            $deletes = count(array_filter($rows, static fn (array $row): bool => $row['kind'] === BenchmarkStore::KIND_DELETE));
            $sends = count($rows) - $deletes;
            $parts = [];
            if ($deletes > 0) {
                $parts[] = $deletes === 1 ? '1 delete' : $deletes . ' deletes';
            }
            if ($sends > 0) {
                $parts[] = $sends === 1 ? '1 contribution' : $sends . ' contributions';
            } ?>
        <p><span class="p202-pill p202-pill--bad"><?php echo $e(implode(' and ', $parts)); ?> waiting</span>
        From accounts <?php echo $e(implode(', ', array_unique(array_map(static fn (array $row): string => (string) (int) $row['user_id'], $rows)))); ?> (some may since be deleted).
        <?php echo $e($error); ?> <?php echo $e(InstallRefusal::WAITING[$error]); ?></p>
        <?php } ?>
    </div>
</section>
<?php } ?>

<div class="row g-4">
    <div class="col-12 col-lg-5">
        <section class="p202-panel mb-4" id="privacy">
            <div class="p202-panel__head"><h2 class="p202-panel__title">How your data is protected</h2></div>
            <div class="p202-panel__body">
                <p>Each tool you switch on sends a few rounded figures once each half-year: the exact text shown beside it, with the business type and region you pick. No names of campaigns, ads, offers or pages, no amounts of spend or revenue, no numbers of ads or customers, and not your currency or time zone.</p>
                <p>The published benchmarks are built with differential privacy, so that no one reading the benchmarks can tell whether your business took part, or what it sent, beyond a strict mathematical limit.</p>
                <?php if ($epsilon !== null && $perYear !== null) { ?>
                <dl class="row mb-3">
                    <dt class="col-7">Strength per release (&epsilon;, smaller is stronger)</dt><dd class="col-5"><?php echo $e($number($epsilon)); ?></dd>
                    <dt class="col-7">Releases per year</dt><dd class="col-5"><?php echo $e((string) $perYear); ?></dd>
                    <dt class="col-7">Most a tool can add up to in a year</dt><dd class="col-5">&epsilon; <?php echo $e($number($epsilon * $perYear)); ?></dd>
                </dl>
                <?php } else { ?>
                <p class="text-secondary"><?php echo $e('The strength per release could not be shown: ' . lcfirst($privacy['words'])); ?></p>
                <?php } ?>
                <p class="mb-0">In this first phase the service receives the rounded values shown in each preview. It deletes them once that half-year's benchmark is built, and at once when you delete them below.</p>
            </div>
        </section>

        <section class="p202-panel mb-4" id="settings">
            <div class="p202-panel__head"><h2 class="p202-panel__title">What you share</h2><span class="p202-panel__sub">every tool is off until you switch it on</span></div>
            <div class="p202-panel__body">
                <form method="post" action="<?php echo $e(get_absolute_url() . $self . '#settings'); ?>">
                    <?php echo p202_account_token_field(); ?>
                    <?php echo p202_account_shown_field('benchmarks', $shown); ?>
                    <input type="hidden" name="action" value="save">
                    <div class="mb-3">
                        <label class="form-label" for="bm-business">Your business type</label>
                        <select class="form-select<?php echo p202_account_invalid($errors, 'business_type'); ?>" id="bm-business" name="business_type">
                            <option value=""<?php echo $values['business_type'] === null ? ' selected' : ''; ?>>Choose your business type</option>
                            <?php foreach (Group::BUSINESS_TYPES as $key => $label) { ?>
                            <option value="<?php echo $e($key); ?>"<?php echo $values['business_type'] === $key ? ' selected' : ''; ?>><?php echo $e($label); ?></option>
                            <?php } ?>
                        </select>
                        <?php echo p202_account_field_error($errors, 'business_type'); ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="bm-region">Your region</label>
                        <select class="form-select<?php echo p202_account_invalid($errors, 'region'); ?>" id="bm-region" name="region">
                            <option value=""<?php echo $values['region'] === null ? ' selected' : ''; ?>>Choose your region</option>
                            <?php foreach (Group::REGIONS as $key => $label) { ?>
                            <option value="<?php echo $e($key); ?>"<?php echo $values['region'] === $key ? ' selected' : ''; ?>><?php echo $e($label); ?></option>
                            <?php } ?>
                        </select>
                        <div class="form-text">You are compared with businesses of the same type and region. Both are needed before a tool can be switched on.</div>
                        <?php echo p202_account_field_error($errors, 'region'); ?>
                    </div>
                    <?php foreach ($registry->tools() as $tool) {
                        $definition = $registry->definition($tool);
                        $isOn = (bool) ($values['switches'][$tool] ?? false);
                        $id = 'bm-tool-' . str_replace('.', '-', $tool); ?>
                    <div class="form-check form-switch mb-2">
                        <input type="hidden" name="tools[<?php echo $e($tool); ?>]" value="off">
                        <input class="form-check-input" type="checkbox" role="switch" id="<?php echo $e($id); ?>" name="tools[<?php echo $e($tool); ?>]" value="on"<?php echo $isOn ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="<?php echo $e($id); ?>">Share from <?php echo $e($definition->title()); ?></label>
                    </div>
                    <?php } ?>
                    <?php echo p202_account_field_error($errors, 'tools'); ?>
                    <p class="form-text">Switching a tool off stops sending; it deletes nothing. To delete what was sent, use Delete below.</p>
                    <button class="btn btn-primary" type="submit">Save</button>
                </form>
            </div>
        </section>

        <section class="p202-panel mb-4" id="kinds">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Kinds of traffic</h2><span class="p202-panel__sub">sent only as the kind most of your customers came from</span></div>
            <div class="p202-panel__body">
                <?php if ($sourceKinds === []) { ?>
                <p class="mb-0">You have no traffic sources yet.</p>
                <?php } else { ?>
                <form method="post" action="<?php echo $e(get_absolute_url() . $self . '#kinds'); ?>">
                    <?php echo p202_account_token_field(); ?>
                    <input type="hidden" name="action" value="kinds">
                    <?php echo p202_account_shown_field('benchmark_kinds', $kindsShown($sourceKinds)); ?>
                    <p class="form-text mt-0">Each tool sends one kind of traffic: the kind most of its figures came from. Pick each source's kind; nothing is worked out from a source's name, and a source left unpicked holds a tool's send back only when it could change the answer.</p>
                    <?php foreach ($sourceKinds as $sourceId => $source) {
                        $fieldId = 'bm-kind-' . $sourceId; ?>
                    <div class="mb-2">
                        <label class="form-label" for="<?php echo $e($fieldId); ?>"><?php echo $e($source['name'] . ($source['removed'] ? ' (removed)' : '')); ?></label>
                        <select class="form-select form-select-sm<?php echo p202_account_invalid($errors, 'kinds'); ?>" id="<?php echo $e($fieldId); ?>" name="kinds[<?php echo $e((string) $sourceId); ?>]">
                            <option value=""<?php echo $source['kind'] === null ? ' selected' : ''; ?>>Not picked</option>
                            <?php foreach ($kindLabels as $kind => $label) { ?>
                            <option value="<?php echo $e($kind); ?>"<?php echo $source['kind'] === $kind ? ' selected' : ''; ?>><?php echo $e($label); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <?php } ?>
                    <?php echo p202_account_field_error($errors, 'kinds'); ?>
                    <button class="btn btn-primary" type="submit">Save kinds</button>
                </form>
                <?php } ?>
            </div>
        </section>

        <section class="p202-panel mb-4" id="delete">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Delete what you shared</h2></div>
            <div class="p202-panel__body">
                <p>A delete switches the tool off and asks the service to delete every row it holds from this account at once. Your rows are then kept out of every future benchmark. Benchmarks already published stay as they are, because they are built so that no one can tell whether a business took part.</p>
                <?php if ($pendingWaiting !== null) { ?>
                <p><span class="p202-pill p202-pill--warn">Delete pending</span> Nothing more is sent. <?php echo $e($pendingWaiting); ?></p>
                <?php } elseif ($pendingDeletes !== []) { ?>
                <p><span class="p202-pill p202-pill--warn">Delete pending</span> The service could not be reached yet. Nothing more is sent, and the delete is tried again every hour until the service confirms it.</p>
                <?php } ?>
                <form method="post" action="<?php echo $e(get_absolute_url() . $self . '#delete'); ?>" data-p202-confirm="Delete everything this account shared, for every tool? Every tool is switched off.">
                    <?php echo p202_account_token_field(); ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="delete_all" value="1">
                    <input type="hidden" name="tool" value="<?php echo $e(BenchmarkStore::EVERY_TOOL); ?>">
                    <button class="btn btn-danger" type="submit"><i class="bi bi-trash"></i> Delete everything I shared</button>
                </form>
            </div>
        </section>
    </div>

    <div class="col-12 col-lg-7">
        <?php foreach ($registry->tools() as $tool) {
            $definition = $registry->definition($tool);
            $item = $next[$tool];
            $used = $budget[$tool][Period::year($period)] ?? []; ?>
        <section class="p202-panel mb-4" id="tool-<?php echo $e(str_replace('.', '-', $tool)); ?>">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title"><?php echo $e($definition->title()); ?></h2>
                <span class="p202-panel__sub"><?php echo $switches[$tool] ? '<span class="p202-pill p202-pill--good">On</span>' : '<span class="p202-pill">Off</span>'; ?>
                    <?php echo $pendingFor($tool) ? ' <span class="p202-pill p202-pill--warn">Delete pending</span>' : ''; ?></span>
            </div>
            <div class="p202-panel__body">
                <p><?php echo $e($definition->explanation()); ?></p>
                <p class="small text-secondary">Privacy budget this year: <?php
                    echo $e(count($used) . ' of ' . ($perYear ?? 2) . ' releases'
                        . ($epsilon !== null ? ', ε ' . $number($epsilon * count($used)) . ' of ' . $number($epsilon * ($perYear ?? 2)) : '')
                        . ' (one per half-year this account contributed to' . ($used === [] ? '' : ': ' . implode(', ', array_map([Period::class, 'words'], $used))) . ').'); ?></p>
                <h3 class="h6">Next send</h3>
                <?php if ($item === null) { ?>
                <p class="text-danger">The next send could not be worked out just now; nothing is sent until it can. Try again later.</p>
                <?php } elseif ($item->json === null) { ?>
                <div class="p202-empty mb-3">
                    <i class="bi bi-hourglass p202-empty__icon"></i>
                    <strong class="p202-empty__title">Nothing to send for <?php echo $e(Period::words($item->period)); ?></strong>
                    <div><?php echo $e($item->reason); ?></div>
                </div>
                <?php } else { ?>
                <p><?php echo $e($switches[$tool] || $item->state !== NextContribution::READY ? $item->reason
                    : 'Nothing is sent while this tool is off. Switched on, the next daily send sends this for ' . Period::words($item->period) . '.'); ?></p>
                <div class="p202-code mb-2">
                    <pre class="p202-code__value p202-code__value--long"><?php echo $e($item->json); ?></pre>
                </div>
                <?php if ($settings['contributor_id'] === null) { ?>
                <p class="small text-secondary">The zeros in contributor_id stand for the random id this account gets when it first switches a tool on.</p>
                <?php } ?>
                <?php } ?>
                <details class="p202-disclosure mb-3">
                    <summary>What each field is</summary>
                    <div class="p202-disclosure__body">
                        <div class="p202-table-wrap">
                            <table class="table p202-table">
                                <thead><tr><th scope="col">Field</th><th scope="col">What it is</th></tr></thead>
                                <tbody>
                                <?php foreach ($fieldRows($tool) as [$name, $what]) { ?>
                                    <tr><td><code><?php echo $e($name); ?></code></td><td><?php echo $e($what); ?></td></tr>
                                <?php } ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </details>
                <form method="post" action="<?php echo $e(get_absolute_url() . $self . '#delete'); ?>" data-p202-confirm="<?php echo $e('Delete everything this account shared for ' . $definition->title() . '? The tool is switched off.'); ?>">
                    <?php echo p202_account_token_field(); ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="delete_tool" value="1">
                    <input type="hidden" name="tool" value="<?php echo $e($tool); ?>">
                    <button class="btn btn-secondary btn-sm" type="submit"><i class="bi bi-trash"></i> Delete what I shared for <?php echo $e($definition->title()); ?></button>
                </form>
            </div>
        </section>
        <?php } ?>

        <section class="p202-panel mb-4" id="log">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title">Sent log</h2>
                <span class="p202-panel__sub"><?php echo $showAll ? 'every account, newest first' : 'newest first'; ?>
                <?php if ($isAdmin) { ?>
                    &middot; <a href="<?php echo $e(get_absolute_url() . $self . ($showAll ? '' : '?log=all') . '#log'); ?>"><?php echo $showAll ? 'Show only this account' : 'Show every account'; ?></a>
                <?php } ?></span>
            </div>
            <div class="p202-panel__body">
                <?php if ($log === []) { ?>
                <div class="p202-empty">
                    <i class="bi bi-inbox p202-empty__icon"></i>
                    <strong class="p202-empty__title">Nothing sent yet</strong>
                    <div>Each send and each delete is listed here with exactly what went.</div>
                </div>
                <?php } else { ?>
                <div class="p202-table-wrap">
                    <table class="table p202-table">
                        <thead><tr>
                            <th scope="col">When</th>
                            <?php if ($showAll) { ?><th scope="col">Account</th><?php } ?>
                            <th scope="col">What</th><th scope="col">Status</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($log as $row) {
                            $rowTool = (string) $row['tool'];
                            $title = $rowTool === BenchmarkStore::EVERY_TOOL ? 'every tool' : ($registry->has($rowTool) ? $registry->definition($rowTool)->title() : $rowTool);
                            $isDelete = (string) $row['kind'] === BenchmarkStore::KIND_DELETE;
                            $what = $isDelete ? 'Delete of ' . $title
                                : $title . ', ' . (Period::isPeriod($row['period']) ? Period::words((string) $row['period']) : (string) $row['period'])
                                    . ((int) $row['revision'] > 0 ? ' (replacement ' . (int) $row['revision'] . ')' : '');
                            $answer = $isDelete && $row['answer'] !== null ? json_decode((string) $row['answer'], true) : null; ?>
                            <tr>
                                <td><?php echo $e(date('Y-m-d H:i', (int) $row['created_at'])); ?></td>
                                <?php if ($showAll) { ?><td><?php echo $e('#' . (int) $row['user_id']); ?></td><?php } ?>
                                <td>
                                    <?php echo $e($what); ?>
                                    <?php if ((string) $row['payload'] !== '') { ?>
                                    <details class="p202-disclosure">
                                        <summary>What was sent</summary>
                                        <div class="p202-disclosure__body"><div class="p202-code"><pre class="p202-code__value p202-code__value--long"><?php echo $e((string) $row['payload']); ?></pre></div></div>
                                    </details>
                                    <?php } ?>
                                    <?php if (is_array($answer) && is_array($answer['deleted'] ?? null)) { ?>
                                    <div class="small text-secondary"><?php
                                        $parts = [];
                                        foreach ($answer['deleted'] as $deletedTool => $count) {
                                            $parts[] = ($registry->has((string) $deletedTool) ? $registry->definition((string) $deletedTool)->title() : (string) $deletedTool) . ': ' . (int) $count;
                                        }
                                        echo $e('Rows deleted: ' . implode(', ', $parts) . '. Receipt ' . (string) $row['receipt_id'] . '. ' . BenchmarkDeletes::DELETED_SENTENCE); ?></div>
                                    <?php } ?>
                                    <?php if ((string) ($row['error'] ?? '') !== '' && (string) $row['status'] !== BenchmarkStore::DELETED) { ?>
                                    <div class="small text-secondary"><?php echo $e((string) $row['error']); ?></div>
                                    <?php } ?>
                                </td>
                                <td><?php echo $statusPill((string) $row['status']); ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
                <?php } ?>
            </div>
        </section>
    </div>
</div>

<?php template_bottom();
