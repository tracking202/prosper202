<?php

declare(strict_types=1);

// Only as installed in WHM, never from a checkout a web server serves.
if (strpos(__DIR__, '/usr/local/cpanel/') !== 0) {
    http_response_code(404);
    exit;
}

// WHM runs this as root and lets in who has every privilege (acls=all in prosper202.conf). It
// asks again, for root alone.
if (($_SERVER['REMOTE_USER'] ?? getenv('REMOTE_USER')) !== 'root') {
    http_response_code(403);
    exit('Only root may see this page.');
}

require_once '/usr/local/cpanel/php/WHM.php';
require_once __DIR__ . '/PanelAgent.php';

$text = static function ($value): string {
    return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, 'UTF-8');
};
$seen = null;
$problem = null;
try {
    $errors = tmpfile();
    $process = $errors === false ? false : proc_open(
        ['/usr/local/bin/p202-agent', 'panel'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errors],
        $pipes,
        '/',
        ['PATH' => '/usr/bin:/bin']
    );
    if (!is_resource($process)) {
        throw new RuntimeException('p202-agent could not be started.');
    }
    $said = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    rewind($errors);
    $detail = trim((string) stream_get_contents($errors));
    if ($status !== 0) {
        throw new RuntimeException($detail === '' ? "p202-agent ended with status {$status}." : $detail);
    }
    try {
        $seen = \Prosper202\Cpanel\PanelAgent::listOf(\Prosper202\Cpanel\PanelAgent::read($said));
    } catch (RuntimeException $e) {
        throw new RuntimeException(trim($e->getMessage() . ' ' . $detail));
    }
} catch (RuntimeException $e) {
    $problem = $e->getMessage();
}

WHM::header('Prosper202', 0, 0);
if ($problem !== null) { ?>
<div class="alert alert-danger"><?php echo $text($problem); ?></div>
<?php }
if ($seen !== null) { ?>
<p><?php echo $seen['available']
    ? 'Accounts whose feature list has Prosper202 may install it from cPanel. Each install is billed to you.'
    : 'Accounts cannot install it themselves: your partner account has not opened it for this server.'; ?></p>
    <?php if ($seen['installs'] === []) { ?>
<p>There is no Prosper202 on this server.</p>
    <?php } else { ?>
<table class="table table-striped">
    <thead><tr><th>Account</th><th>Address</th><th>State</th><th>Problem</th><th>Install</th></tr></thead>
    <tbody>
        <?php foreach ($seen['installs'] as $install) { ?>
        <tr>
            <td><?php echo $text($install['cpanel_username'] ?? ''); ?></td>
            <td><?php echo $text($install['url'] ?? ''); ?></td>
            <td><?php echo $text(\Prosper202\Cpanel\PanelAgent::words($install)); ?></td>
            <td><?php echo $text($install['problem'] ?? ''); ?></td>
            <td><code><?php echo $text($install['deployment_id'] ?? ''); ?></code></td>
        </tr>
        <?php } ?>
    </tbody>
</table>
        <?php if ($seen['truncated']) { ?>
<p>These are the newest 1,000.</p>
        <?php }
    }
}
WHM::footer();
