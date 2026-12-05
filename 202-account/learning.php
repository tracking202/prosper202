<?php

declare(strict_types=1);

/**
 * My Account › What Prosper202 learned: every setting Prosper202 can learn
 * from the account's own data (Prosper202\Learning), what is used now (the
 * learned value or the expert default) and why, in plain words, with a
 * switch per setting between the expert default and the learned value.
 *
 * Every read and write goes through LearningController, the API's own
 * handler, so this page, the API, the CLI and the connector refuse alike.
 */

use Api\V3\Controllers\LearningController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Prosper202\Learning\Subject;

$rootPath = dirname(__DIR__);
include_once $rootPath . '/202-config/connect.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data'); // learned values and their evidence come from cost and income
AUTH::set_timezone($_SESSION['user_timezone']);

$api = new LearningController($db, (int) $_SESSION['user_id']);
$base = rtrim(get_absolute_url(), '/');
$self = $base . '/202-account/learning.php';
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$flash = '';
// Said after a redirect, so a reload does not post the form again.
$done = [
    'checked' => 'Checked against your data. Each setting below says what is used now.',
    'held' => 'The expert default is used for that setting until you choose Use learned.',
    'released' => 'Prosper202 learns that setting from your data again; the line below says what it found.',
];
$doneKey = is_string($_GET['done'] ?? null) ? $_GET['done'] : null;
if ($doneKey !== null && isset($done[$doneKey])) {
    $flash = p202_flash('ok', $done[$doneKey]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!AUTH::check_csrf_token()) {
        $flash = p202_flash('bad', 'This form had expired, so nothing was changed. Try again.');
    } elseif (!in_array($action, ['refresh', 'hold', 'release'], true)) {
        $flash = p202_flash('bad', 'Nothing was changed: the form asked for an action this page does not do.');
    } else {
        try {
            if ($action === 'refresh') {
                $api->refresh([]);
            } else {
                $postedKey = is_string($_POST['key'] ?? null) ? $_POST['key'] : '';
                $postedSubject = is_string($_POST['subject'] ?? null) ? $_POST['subject'] : '';
                if (preg_match('/^([a-z_]{1,16}):([0-9]{1,18})$/D', $postedSubject, $m) !== 1 || !in_array($m[1], Subject::KINDS, true)) {
                    throw new ValidationException('Nothing was changed', ['subject' => 'is not one of the subjects listed on this page']);
                }
                $target = ['key' => $postedKey, 'subject' => ['kind' => $m[1], 'id' => (int) $m[2]]];
                $action === 'hold' ? $api->hold($target) : $api->release($target);
            }
            header('Location: ' . $self . '?done=' . ['refresh' => 'checked', 'hold' => 'held', 'release' => 'released'][$action]);
            exit;
        } catch (ValidationException $v) {
            $parts = [];
            foreach ($v->getFieldErrors() as $field => $message) {
                $parts[] = $field . ' ' . $message;
            }
            $flash = p202_flash('bad', $v->getMessage() . ($parts === [] ? '' : ': ' . implode('; ', $parts)));
        } catch (NotFoundException $n) {
            $flash = p202_flash('bad', 'Nothing was changed: ' . $n->getMessage() . '.');
        } catch (ConflictException $c) {
            $flash = p202_flash('warn', $c->getMessage());
        }
    }
}

$entries = $api->list([])['data'];
$token = (string) ($_SESSION['token'] ?? '');
$tokenField = '<input type="hidden" name="token" value="' . $e($token) . '">';
$when = static fn (?int $ts): string => $ts === null ? 'Not yet' : date('j M Y, g:i a', $ts);
$learnedCount = count(array_filter($entries, static fn (array $x): bool => ($x['source'] ?? null) === 'learned'));
$subjectName = static function (?array $subject): string {
    if ($subject === null) {
        return '';
    }
    $kinds = ['account' => 'Whole account', 'ppc_network' => 'Traffic source', 'ppc_account' => 'Traffic source account',
        'aff_campaign' => 'Campaign', 'landing_page' => 'Landing page'];
    if ($subject['kind'] === 'account') {
        return $kinds['account'];
    }

    return ($kinds[$subject['kind']] ?? $subject['kind']) . ': ' . ($subject['name'] ?? ('#' . $subject['id'] . ' (no longer in this account)'));
};

template_top('What Prosper202 learned'); ?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-lightbulb"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">What Prosper202 learned from your data</h1>
        <p class="p202-page-header__desc">Prosper202 starts from expert defaults and switches a setting to a value learned from your own data only when that value did better on your past results. You can keep the expert default for any setting.</p>
    </div>
    <?php if ($entries !== []) { ?>
    <div class="p202-page-header__actions">
        <form method="post" action="<?php echo $e($self); ?>">
            <?php echo $tokenField; ?>
            <input type="hidden" name="action" value="refresh">
            <button type="submit" class="btn btn-primary"><i class="bi bi-arrow-repeat"></i> Check now</button>
        </form>
    </div>
    <?php } ?>
</div>

<?php echo $flash; ?>

<?php if ($entries === []) { ?>
<div class="p202-empty">
    <i class="bi bi-lightbulb p202-empty__icon"></i>
    <strong class="p202-empty__title">Nothing to learn yet</strong>
    <div>This version of Prosper202 has no settings that learn from your data, so every setting uses its expert default.</div>
</div>
<?php } else { ?>
    <?php if ($learnedCount === 0) { ?>
<div class="alert alert-info p202-flash" role="status"><i class="bi bi-info-circle"></i><div class="p202-flash__body"><strong>Nothing learned yet.</strong> Every setting below uses its expert default until your own data shows a better value. Settings are checked once a week.</div></div>
    <?php } ?>
<div class="p202-table-wrap">
    <table class="table p202-table">
        <thead><tr><th>Setting</th><th>Used now</th><th>Evidence</th><th>Last checked</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($entries as $entry) {
            $learned = ($entry['source'] ?? null) === 'learned';
            $held = ($entry['held'] ?? false) === true;
            $subject = $entry['subject'] ?? null;
            ?>
            <tr>
                <td><strong><?php echo $e($entry['label']); ?></strong><br><span class="text-body-secondary small"><?php echo $e($subjectName($subject)); ?></span></td>
                <?php if (isset($entry['error']) && !isset($entry['value'])) { ?>
                <td colspan="4"><span class="p202-pill p202-pill--bad">not read</span> <?php echo $e($entry['error']); ?></td>
                <?php } else { ?>
                <td>
                    <?php if ($learned) { ?>
                    <span class="p202-pill p202-pill--good">learned</span>
                    <?php } elseif ($held) { ?>
                    <span class="p202-pill p202-pill--accent">expert default, kept by you</span>
                    <?php } else { ?>
                    <span class="p202-pill">expert default</span>
                    <?php } ?>
                    <div><?php echo $e($entry['describe']); ?></div>
                    <?php if ($learned) { ?>
                    <div class="text-body-secondary small">Expert default: <?php echo $e($entry['expert_default_describe']); ?></div>
                    <?php } ?>
                </td>
                <td><?php echo $e($entry['summary']); ?></td>
                <td><?php echo $e($when($entry['checked_at'] ?? null)); ?></td>
                <td>
                    <?php if ($subject !== null) { ?>
                    <form method="post" action="<?php echo $e($self); ?>">
                        <?php echo $tokenField; ?>
                        <input type="hidden" name="action" value="<?php echo $held ? 'release' : 'hold'; ?>">
                        <input type="hidden" name="key" value="<?php echo $e($entry['key']); ?>">
                        <input type="hidden" name="subject" value="<?php echo $e($subject['kind'] . ':' . $subject['id']); ?>">
                        <button type="submit" class="btn btn-secondary btn-sm"><?php echo $held ? 'Use learned' : 'Use expert default'; ?></button>
                    </form>
                    <?php } ?>
                </td>
                <?php } ?>
            </tr>
        <?php } ?>
        </tbody>
    </table>
</div>
<?php } ?>

<?php template_bottom();
