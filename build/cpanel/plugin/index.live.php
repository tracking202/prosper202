<?php

declare(strict_types=1);

// Only as installed in cPanel's theme, never from a checkout a web server serves.
if (strpos(__DIR__, '/usr/local/cpanel/') !== 0) {
    http_response_code(404);
    exit;
}

require_once '/usr/local/cpanel/php/cpanel.php';
require_once __DIR__ . '/PanelInstall.php';

// cPanel answers a page only inside its session's own address (cpsess…), so a form posted here from another
// site has no address to post to; that is the token.
header('Cache-Control: no-store');
set_time_limit(0);
$cpanel = new CPANEL();
$panel = new P202PanelInstall($cpanel);
$text = static function ($value): string {
    return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
};
$field = static function (string $name): string {
    return isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
};
$domain = $field('domain');
$folder = $field('folder');
$domains = [];
$answer = null;
$problem = null;
try {
    // WHM's Feature Manager hides the icon; the page has to refuse on its own.
    if (!$cpanel->cpanelfeature('prosper202')) {
        throw new RuntimeException('Your host has not switched Prosper202 on for this account.');
    }
    $domains = $panel->domains();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $answer = $field('act') === 'verify' ? $panel->verify($domain, $folder) : $panel->install($domain, $folder);
    }
} catch (RuntimeException $e) {
    $problem = $e->getMessage();
}

print $cpanel->header('Prosper202', 'prosper202');
if ($problem !== null) { ?>
<div class="alert alert-danger"><?php echo $text($problem); ?></div>
<?php }
if ($answer !== null) {
    if (isset($answer['claim_url'])) { ?>
<div class="alert alert-success">
    <p><strong>Prosper202 is installed. Create your account now:</strong></p>
    <p><a href="<?php echo $text($answer['claim_url']); ?>" target="_blank" rel="noreferrer">Create my account</a></p>
    <p>The link works once, for 72 hours. Whoever has it can create the account, so do not share it. If your browser
        warns about the certificate, run AutoSSL under SSL/TLS Status first.</p>
</div>
    <?php } elseif (!empty($answer['installed'])) { ?>
<div class="alert alert-info">Prosper202 is installed there and has its account. Nothing was changed.</div>
    <?php }
    if (isset($answer['error']['message'])) { ?>
<div class="alert alert-danger"><?php
    echo $text($answer['error']['message']) . ' ' . $text(isset($answer['error']['hint']) ? $answer['error']['hint'] : ''); ?></div>
    <?php } ?>
<table class="table">
    <?php foreach (isset($answer['steps']) && is_array($answer['steps']) ? $answer['steps'] : [] as $step) { ?>
    <tr><td><?php echo $text($step['step']); ?></td><td><?php echo $text($step['status']); ?></td><td><?php echo $text($step['detail']); ?></td></tr>
    <?php } ?>
</table>
<form method="post">
    <input type="hidden" name="act" value="verify">
    <input type="hidden" name="domain" value="<?php echo $text($domain); ?>">
    <input type="hidden" name="folder" value="<?php echo $text($folder); ?>">
    <p>Reports are filled by a job that runs every minute. Wait a minute, then check that it has run.</p>
    <button type="submit" class="btn btn-secondary">Check the install</button>
</form>
<hr>
<?php } ?>
<form method="post">
    <input type="hidden" name="act" value="install">
    <div>
        <label for="p202-domain">Domain</label>
        <select id="p202-domain" name="domain" class="form-control">
            <?php foreach (array_keys($domains) as $each) { ?>
            <option<?php echo (string) $each === $domain ? ' selected' : ''; ?>><?php echo $text($each); ?></option>
            <?php } ?>
        </select>
    </div>
    <div>
        <label for="p202-folder">Folder (leave empty to use the whole domain)</label>
        <input id="p202-folder" name="folder" class="form-control" maxlength="63" pattern="[a-z0-9][a-z0-9-]*" value="<?php echo $text($folder); ?>">
    </div>
    <p>This makes a database, puts Prosper202 at that address and adds one cron job. It takes about a minute.</p>
    <button type="submit" class="btn btn-primary">Install Prosper202</button>
</form>
<?php
print $cpanel->footer();
$cpanel->end();
