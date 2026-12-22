<?php
declare(strict_types=1);

use Tracking202\Redirect\RedirectHelper;

// go.php is a direct public entry point that uses RedirectHelper before any
// bootstrap (connect2.php) loads the Composer autoloader, so pull in the
// self-contained class explicitly. The class lives in the PSR-4 directory
// tracking202/Redirect/ (capital R), while this script sits in lowercase
// tracking202/redirect/; reference it via ../Redirect/ so the path is correct
// on case-sensitive (Linux production) filesystems. A bare
// __DIR__ . '/RedirectHelper.php' would resolve to the lowercase directory and
// fatal with "Failed opening required" everywhere except case-insensitive macOS.
require_once __DIR__ . '/../Redirect/RedirectHelper.php';
// ClickCookie, for the same reason: it reads the outbound cookie below
// before any bootstrap loads the autoloader (GoPhpBeforeBootstrapTest runs
// this script without one).
require_once __DIR__ . '/../../202-config/Http/ClickCookie.php';

$vars = explode(' ', base64_decode((string) RedirectHelper::getStringParam('202v')));

if (isset($vars[1])) {
    $_GET['pci'] = $vars[1];
    // The click cookies a 202v link carries ("<click id> <public id>
    // <campaign id>") are the click path's tracking cookies, so they are set
    // as every endpoint sets them: through connect2.php's setters, under the
    // privacy setting of the account whose click the link names, and only for
    // a click that exists. They were set here, before any bootstrap, under
    // every setting and for any id a link named. The bootstrap is loaded for
    // this path only; the endpoints included below load it again as a no-op.
    // Goes on when the database is out of reach: lp.php and off.php fall
    // back, and offrtr.php asks for the database itself.
    $p202OutageFallback = true;
    include_once substr(__DIR__, 0, -21) . '/202-config/connect2.php';
    $goClickId = ctype_digit($vars[0]) ? (int) $vars[0] : 0;
    $goClick = p202ClickOwner($goClickId);
    if ($goClick !== null) {
        p202ApplyOwnerPrivacy($goClick['user_id']);
        // The campaign the link names, or the click's own when it names none.
        $goCampaign = ctype_digit($vars[2] ?? '') ? $vars[2] : (string) $goClick['aff_campaign_id'];
        setClickIdCookie((string) $goClickId, $goCampaign);
        if (ctype_digit($vars[1])) {
            setPCIdCookie($vars[1]);
        }
    }
}
$redirect_site_url = '';


// Simple LP redirect
if (isset($_GET['lpip']) && is_numeric($_GET['lpip'])) {
    // A link naming its own destination (PurLinkDestination) is resolved by
    // lp.php: the cookie holds the campaign's URL only.
    // It is the last page the visitor saw: another page's link is lp.php's too.
    $tracking202outbound = isset($_GET['p202_to'])
        ? null : \Prosper202\Http\ClickCookie::outboundOf($_COOKIE, (string) $_GET['lpip']);
    if ($tracking202outbound !== null) {
        // It names pci.php, which sets the click cookies and reads only its own query.
        require_once __DIR__ . '/../../202-config/Identity/RequestSignals.php';
        if (\Prosper202\Identity\RequestSignals::refused($_SERVER, $_GET)
            && preg_match('~/tracking202/redirect/pci\.php\?[^#]*$~D', $tracking202outbound) === 1) {
            $tracking202outbound .= '&p202_consent=0';
        }
    } else {
        require_once substr(__DIR__, 0, -21) . '/tracking202/redirect/lp.php';
    }

    RedirectHelper::redirect($tracking202outbound);
}

// Advanced LP redirect
if (isset($_GET['acip']) && is_numeric($_GET['acip'])) {
    include_once substr(__DIR__, 0, -21) . '/tracking202/redirect/off.php';
}

// Rotator redirect on ALP
if (isset($_GET['rpi']) && is_numeric($_GET['rpi'])) {
    include_once substr(__DIR__, 0, -21) . '/tracking202/redirect/offrtr.php';
}

  die("Missing LPIP, ACIP or RPI variable!");
  



