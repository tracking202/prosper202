<?php

declare(strict_types=1);

// Only as installed in cPanel's theme, never from a checkout a web server serves.
if (strpos(__DIR__, '/usr/local/cpanel/') !== 0) {
    http_response_code(404);
    exit;
}

require_once '/usr/local/cpanel/php/cpanel.php';
require_once __DIR__ . '/PanelInstall.php';
require_once __DIR__ . '/PanelAgent.php';

// cPanel answers a page only inside its session's own address (cpsess…), so a form posted here from another
// site has no address to post to; that is the token.
header('Cache-Control: no-store');
$cpanel = new CPANEL();
$panel = new P202PanelInstall($cpanel);
$agent = new \Prosper202\Cpanel\PanelAgent($panel);
$text = static function ($value): string {
    return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
};
$field = static function (string $name): string {
    return isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
};
$problem = null;
$seen = ['available' => false, 'installs' => []];
$domains = [];
$none = null;
$act = $field('act');
try {
    // WHM's Feature Manager hides the icon; the page has to refuse on its own.
    if (!$cpanel->cpanelfeature('prosper202')) {
        throw new RuntimeException('Your host has not switched Prosper202 on for this account.');
    }
    try {
        if ($act === 'install') {
            $agent->install($field('domain'), $field('folder'));
        } elseif ($act === 'retry' || $act === 'link') {
            $agent->again($act, $field('deployment'));
        }
    } catch (RuntimeException $e) {
        // What there is may say more: an answer that was lost had done its work.
        $problem = $e->getMessage();
    }
    $seen = $agent->installs();
    if ($seen['available'] && $seen['installs'] === []) {
        $domains = $panel->domains();
    }
    if ($seen['installs'] === [] && !$seen['available']) {
        $none = 'Your host does not offer Prosper202 on this server.';
    }
} catch (RuntimeException $e) {
    $problem = $problem ?? $e->getMessage();
}

print $cpanel->header('Prosper202', 'prosper202');
if (array_filter($seen['installs'], 'Prosper202\Cpanel\PanelAgent::moves') !== []) { ?>
<meta http-equiv="refresh" content="20;url=index.live.php">
<?php }
if ($problem !== null) { ?>
<div class="alert alert-danger"><?php echo $text($problem); ?></div>
<?php }
if ($none !== null) { ?>
<div class="alert alert-info"><?php echo $text($none); ?></div>
<?php }
foreach ($seen['installs'] as $install) {
    $url = \Prosper202\Cpanel\PanelAgent::link($install['url'] ?? null);
    $link = $install['owner_link'] ?? [];
    $first = \Prosper202\Cpanel\PanelAgent::link($link['url'] ?? null);
    $stands = $link['state'] ?? ''; ?>
<h2><?php echo $text($install['url'] ?? ''); ?></h2>
<p><strong><?php echo $text(\Prosper202\Cpanel\PanelAgent::words($install)); ?></strong></p>
    <?php if (!empty($install['problem'])) { ?>
<div class="alert alert-warning"><?php echo $text($install['problem']); ?></div>
    <?php }
    if (\Prosper202\Cpanel\PanelAgent::moves($install)) { ?>
<p>This takes a few minutes. The page reads it again by itself.</p>
    <?php }
    if ($first !== '') { ?>
<div class="alert alert-success">
    <p><strong>Create your account now:</strong></p>
    <p><a href="<?php echo $text($first); ?>" target="_blank" rel="noreferrer">Create my account</a></p>
    <p>The link works once, for 72 hours. Whoever has it can create the account, so do not share it. If your browser
        warns about the certificate, run AutoSSL under SSL/TLS Status first.</p>
</div>
    <?php } elseif ($stands === 'owned' && $url !== '') { ?>
<p><a href="<?php echo $text($url); ?>" target="_blank" rel="noreferrer" class="btn btn-primary">Open Prosper202</a></p>
    <?php }
    if (!empty($install['can_retry'])) { ?>
<p>Put right what it says, then try again. Your host can help.</p>
    <?php }
    foreach (['retry' => 'Try again', 'link' => 'Make a new link to create my account'] as $again => $label) {
        $wanted = $again === 'retry' ? !empty($install['can_retry']) : in_array($stands, ['failed', 'expired'], true);
        if (!$wanted) {
            continue;
        } ?>
<form method="post">
    <input type="hidden" name="act" value="<?php echo $again; ?>">
    <input type="hidden" name="deployment" value="<?php echo $text($install['deployment_id'] ?? ''); ?>">
    <button type="submit" class="btn btn-secondary"><?php echo $label; ?></button>
</form>
    <?php }
}
if ($domains !== []) {
    $chosen = strtolower($field('domain')); ?>
<form method="post">
    <input type="hidden" name="act" value="install">
    <div>
        <label for="p202-domain">Domain</label>
        <select id="p202-domain" name="domain" class="form-control">
            <?php foreach (array_keys($domains) as $each) { ?>
                <?php $selected = strtolower((string) $each) === $chosen ? ' selected' : ''; ?>
            <option<?php echo $selected; ?>><?php echo $text($each); ?></option>
            <?php } ?>
        </select>
    </div>
    <div>
        <label for="p202-folder">Folder, which must not be there yet</label>
        <input id="p202-folder" name="folder" class="form-control" maxlength="63" required pattern="[a-z0-9][a-z0-9-]*"
            value="<?php echo $text($act === 'install' ? $field('folder') : 'p202'); ?>">
    </div>
    <p>This makes a database, puts Prosper202 at that address and adds one cron job. It takes a few minutes.
        To end it later, ask your host.</p>
    <button type="submit" class="btn btn-primary">Install Prosper202</button>
</form>
<?php }
print $cpanel->footer();
$cpanel->end();
