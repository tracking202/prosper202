<?php

declare(strict_types=1);

include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';

use Api\V3\Auth as ApiAuth;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Brief\BriefSchedule;
use Prosper202\Brief\BriefText;
use Prosper202\Brief\WeeklyBrief;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;

/*
 * Account › Weekly brief: last week in one page, and the switch that sends it
 * on Monday mornings (Prosper202\Brief\BriefRun). Opening the page sends nothing.
 */

AUTH::require_user();
if (
    !$userObj->hasPermission('access_to_personal_settings')
    || !WeeklyBrief::mayRead(ApiAuth::forSignedInUser((int) $_SESSION['user_own_id'], $db), $db)
) {
    header('location: ' . get_absolute_url() . '202-account/');
    exit;
}

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$self = BriefText::PAGE;
$userId = (int) $_SESSION['user_own_id'];
$conn = new Connection($db);
$schedule = new BriefSchedule($conn);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!AUTH::check_csrf_token()) {
        p202_account_flash('bad', P202_ACCOUNT_TOKEN_REFUSED);
        p202_account_redirect($self);
    }
    p202_account_require_shown(
        $db,
        $userId,
        'weekly_brief',
        static fn (): array => ['enabled' => $schedule->status($userId)['enabled']],
        $self
    );
    $on = isset($_POST['weekly_brief']) && $_POST['weekly_brief'] === '1';
    try {
        $schedule->save($userId, $on, new \DateTimeZone(AccountZone::read($conn, $userId)), time());
        p202_account_flash('ok', $on
            ? 'The brief will be sent on Monday mornings.'
            : 'The brief will not be sent. You can still read it here.');
    } catch (\Throwable $failed) {
        error_log('202-account: the weekly brief setting was not saved: ' . $failed->getMessage());
        p202_account_flash('bad', 'Your setting could not be saved just now; nothing changed. Try again.');
    }
    p202_account_redirect($self);
}

$status = null;
$channels = [];
try {
    AlertNotifier::rememberWebAddress($conn, $_SERVER, dirname(__DIR__), time());
    $settings = (new MysqlAlertStore($conn))->settings($userId);
    $contact = (new AlertNotifier($conn))->contact($userId);
    if ($settings->notifySlack && $contact['slack'] !== '') {
        $channels[] = 'your Slack webhook';
    }
    if ($settings->notifyTelegram && $contact['telegram']) {
        $channels[] = 'your Telegram chat';
    }
    if ($settings->notifyEmail && $contact['email'] !== '') {
        $channels[] = $contact['email'];
    }
    $status = $schedule->status($userId);
} catch (\Throwable $failed) {
    error_log('202-account: the weekly brief setting could not be read: ' . $failed->getMessage());
}

$last = array_pop($channels);
$goesTo = $last === null
    ? 'Neither Slack, Telegram nor email is on for your account, so it cannot be sent.'
    : 'To ' . ($channels === [] ? '' : implode(', ', $channels) . ' and ') . $last . ', after 6 AM in your time zone.';
$at = static fn (int $time): string => date('l, F j, Y, g:i A', $time) . '.';
$when = ($status['next_at'] ?? null) === null ? '' : 'The next one: ' . $at($status['next_at']);
$when .= ($status['sent_at'] ?? null) === null ? '' : ' The last one went out ' . $at($status['sent_at']);

$brief = null;
try {
    $brief = (new WeeklyBrief($db, $userId, ApiAuth::forSignedInUser($userId, $db)))->read(time());
} catch (\Throwable $failed) {
    error_log('202-account: the weekly brief could not be read: ' . $failed::class . ': ' . $failed->getMessage());
}

template_top('Weekly brief');
?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-calendar-week"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Weekly brief</h1>
        <p class="p202-page-header__desc">Last week, Monday to Sunday, against the week before: what you spent and earned, what made and lost the most, and what is waiting for your approval.</p>
    </div>
</div>

<?php echo p202_account_render_flashes(); ?>

<section class="p202-panel mb-4" id="send">
    <div class="p202-panel__head"><h2 class="p202-panel__title">Send it to me on Mondays</h2></div>
    <div class="p202-panel__body">
        <?php if ($status === null) { ?>
            <?php echo p202_flash('bad', 'Your setting could not be read just now. Reload the page to see it.'); ?>
        <?php } else { ?>
            <?php if ($status['problem'] !== null) { ?>
                <?php echo p202_flash('warn', $status['problem']); ?>
            <?php } ?>
        <form method="post" action="<?php echo $e(get_absolute_url() . $self); ?>">
            <?php echo p202_account_token_field(); ?>
            <?php echo p202_account_shown_field('weekly_brief', ['enabled' => $status['enabled']]); ?>
            <div class="form-check form-switch mb-2">
                <input class="form-check-input" type="checkbox" role="switch" id="weekly-brief" name="weekly_brief" value="1"<?php echo $status['enabled'] ? ' checked' : ''; ?>>
                <label class="form-check-label" for="weekly-brief">Send me the brief every Monday morning</label>
                <div class="form-text mt-0"><?php echo $e($goesTo); ?>
                    Where it goes is set under <a href="<?php echo $e(get_absolute_url() . AlertNotifier::SETTINGS_PAGE); ?>">Money-loss alerts</a>.
                    <?php echo $e($when); ?></div>
            </div>
            <button type="submit" class="btn btn-secondary">Save</button>
        </form>
        <?php } ?>
    </div>
</section>

<?php if ($brief === null) { ?>
    <?php echo p202_flash('bad', 'Last week could not be read just now. Reload the page to try again.'); ?>
<?php } else {
    $text = new BriefText($brief, get_absolute_url()); ?>
<section class="p202-panel mb-4" id="brief">
    <div class="p202-panel__head"><h2 class="p202-panel__title"><?php echo $e($text->title()); ?></h2></div>
    <div class="p202-panel__body">
        <p class="lead"><?php echo $e($brief['headline']); ?></p>
        <?php foreach ($text->parts() as $part) { ?>
        <h3 class="h6 mt-4"><?php echo $e($part['title']); ?></h3>
        <ul class="mb-0">
            <?php foreach ($part['lines'] as $line) { ?>
            <li>
                <?php echo $e($line['text']); ?>
                <?php if ($line['url'] !== null) { ?>
                <a href="<?php echo $e($line['url']); ?>"><?php echo $e($line['label']); ?></a>
                <?php } ?>
            </li>
            <?php } ?>
        </ul>
        <?php } ?>
    </div>
</section>
<?php }

template_bottom();
