<?php

declare(strict_types=1);

// The tracking domain's page for its visitors: the id this browser carries,
// a copy of its visits, an opt-out, and a request to be deleted
// (Prosper202\Privacy\VisitorPrivacy). It loads nothing from anywhere else.
//   GET   the page
//   POST  do = export | delete | optout | optin, with the page's proof

use Api\V3\Apps\Android\InstallTokenKey;
use Api\V3\Apps\PublicIntake;
use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Database\Connection;
use Prosper202\Identity\RequestSignals;
use Prosper202\Privacy\VisitorPrivacy;

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$root = dirname(__DIR__, 2);
if (!is_file($root . '/202-config.php') || !is_file($root . '/vendor/autoload.php')) {
    http_response_code(503);
    exit;
}
require_once $root . '/vendor/autoload.php';
const P202_VISITOR_BODY_LIMIT = 1024;
$method = PublicIntake::preflight(P202_VISITOR_BODY_LIMIT, ['GET', 'POST']);
// At file scope: the DB constructor reads its settings through `global`,
// and the rate limiter's store is scoped by the database those settings name.
require_once $root . '/202-config.php';
PublicIntake::rateLimit('visitor-privacy', 60, 60);
if ($method === 'POST') {
    PublicIntake::rateLimit('visitor-privacy-post', 10, 60);
}

$now = time();
$secure = RequestSignals::requestIsHttps($_SERVER);
$visitorId = RequestSignals::visitorCookie($_COOKIE) ?? '';
$optedOut = RequestSignals::optedOut($_SERVER);
$status = 200;
$said = null;
$copy = null;
$accounts = [];
$policies = [];
$proof = '';
try {
    $db = PublicIntake::database();
    $conn = new Connection($db);
    $key = InstallTokenKey::load($db) ?? throw new RuntimeException('installation token key is missing');
    $page = new VisitorPrivacy($db, $conn);
    if ($visitorId !== '') {
        $accounts = $page->accounts($visitorId);
        $policies = $page->policies($accounts);
    }
    if ($method === 'POST') {
        parse_str(PublicIntake::readBody(P202_VISITOR_BODY_LIMIT), $fields);
        $do = $fields['do'] ?? null;
        if (
            VisitorPrivacy::fromAnotherSite($_SERVER, TrackingBaseUrl::requestOrigin($_SERVER))
            || !VisitorPrivacy::proofHolds($fields['proof'] ?? null, $visitorId, $now, $key)
        ) {
            [$status, $said] = [403, 'This page was open too long, or the request did not come from it. Nothing was done. Please try again.'];
        } elseif (!in_array($do, VisitorPrivacy::ACTIONS, true)) {
            [$status, $said] = [422, 'That is not something this page can do. Nothing was done.'];
        } elseif ($do === VisitorPrivacy::OPT_IN) {
            RequestSignals::clearOptOut($secure);
            [$optedOut, $said] = [false, 'You are no longer opted out. A new id may be given to this browser on your next visit.'];
        } elseif ($do === VisitorPrivacy::EXPORT) {
            $copy = $page->copy($visitorId, $accounts, $now);
        } else {
            // Asked first: opting out takes apart the links the request lists.
            $full = $do === VisitorPrivacy::DELETE ? $page->askForDeletion($visitorId, $accounts, $now) : [];
            $visits = $page->visitNumbers($visitorId, $full);
            $page->optOut($visitorId, $accounts, $now);
            RequestSignals::setOptOut($secure);
            VisitorPrivacy::forgetCookies($_COOKIE, $secure);
            $said = match (true) {
                $do !== VisitorPrivacy::DELETE || $accounts === [] => 'You are opted out. This browser no longer has a visitor id here.',
                $full === [] => 'Your request to be deleted was passed on, and you are opted out. The site\'s owner carries it out; this page does not delete anything itself.',
                default => 'You are opted out, but ' . (count($full) < count($accounts) ? 'one of the sites measured here' : 'the site')
                    . ' has too many requests waiting and did not take yours. Ask the site you visited to delete these visits: '
                    . implode(', ', $visits) . '. Write the numbers down: they are not shown again.',
            };
            $status = $full === [] ? 200 : 503;
            [$optedOut, $visitorId] = [true, ''];
        }
    }
    $proof = VisitorPrivacy::proof($visitorId, $now, $key);
} catch (Throwable $error) {
    error_log('p202 privacy page: ' . strtolower($method) . ' failed: ' . get_class($error) . ': ' . $error->getMessage());
    [$status, $said, $copy] = [503, 'Something went wrong here, and we cannot say that your request was carried out. Please try again in a few minutes.', null];
}

http_response_code($status);
if ($copy !== null) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="my-visits.json"');
    echo json_encode($copy, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}
header('Content-Type: text/html; charset=utf-8');
$usable = $status !== 503 || $optedOut;
$e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$button = static function (string $do, string $label) use ($e, $proof): void {
    echo '<form method="post"><input type="hidden" name="proof" value="' . $e($proof) . '">'
        . '<button name="do" value="' . $e($do) . '">' . $e($label) . '</button></form>';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Your privacy</title>
<style>
:root { color-scheme: light dark; }
body { font: 1rem/1.6 system-ui, sans-serif; max-width: 40rem; margin: 0 auto; padding: 2rem 1rem; }
h1 { font-size: 1.6rem; line-height: 1.2; }
h2 { font-size: 1.1rem; margin: 2rem 0 .25rem; }
p { margin: .25rem 0 .75rem; }
code { font-size: 1rem; overflow-wrap: anywhere; }
button { font: inherit; padding: .5rem 1rem; cursor: pointer; }
[role=status] { border: 1px solid; padding: .75rem 1rem; }
</style>
</head>
<body>
<h1>Your privacy</h1>
<?php if ($said !== null) { ?>
<p role="status"><?php echo $e($said); ?></p>
<?php } ?>
<p>This address measures which ads and pages bring visitors to a site. To tell that two visits came from the same browser, it may keep a random id in a cookie. The id is not your name, but it can link your visits to each other and to a purchase you made.</p>
<?php if ($usable && $visitorId !== '') { ?>
<h2>This browser's id</h2>
<p><code><?php echo $e($visitorId); ?></code></p>
<p>Keep it private: whoever has it can ask the site for your data.</p>
<h2>Get a copy</h2>
<p>A file with the visits this browser made under this id.</p>
<?php $button(VisitorPrivacy::EXPORT, 'Download my visits'); ?>
<h2>Opt out</h2>
<p>Removes the id from this browser, takes apart the links between your visits, and tells the tracker to give this browser no new one. Your next visits are still counted, without an id.</p>
<?php $button(VisitorPrivacy::OPT_OUT, 'Opt out'); ?>
<h2>Ask to be deleted</h2>
<p>Sends the site's owner a request to delete what is kept about you, and opts you out. Download your copy first: afterwards nothing here can tell which visits were yours.</p>
<?php $button(VisitorPrivacy::DELETE, 'Ask for deletion and opt out'); ?>
<?php } elseif ($usable && $optedOut) { ?>
<h2>You are opted out</h2>
<p>This browser has no visitor id here and gets no new one. The choice is kept in a cookie that is the same for everyone, so it lasts until you clear your cookies, or 13 months.</p>
<?php $button(VisitorPrivacy::OPT_IN, 'Undo the opt-out'); ?>
<?php } elseif ($usable) { ?>
<h2>This browser has no visitor id here</h2>
<p>There is nothing to look up. If you visited with another browser or device, open this page there.</p>
<?php $button(VisitorPrivacy::OPT_OUT, 'Opt out of getting one'); ?>
<?php } ?>
<h2>More</h2>
<p>For anything this page does not cover, such as a purchase record under your name or email address, contact the site you visited.</p>
<?php foreach ($policies as $policy) { ?>
<p><a href="<?php echo $e($policy); ?>" rel="noopener noreferrer">Privacy policy</a></p>
<?php } ?>
</body>
</html>
