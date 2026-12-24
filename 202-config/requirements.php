<?php
declare(strict_types=1);
//include mysql settings
include_once(__DIR__ . '/connect.php');

use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Setup\Preflight;
use Prosper202\Setup\PreflightProbe;

//check to see if this is already installed, if so don't do anything
if (is_installed() == true) {
		_die("<h6>Already Installed</h6>
			  <small>You appear to have already installed Prosper202. To reinstall please clear your old database tables first. <a href='" . get_absolute_url() . "202-login.php'>Login Now</a></small>");
}

$db = $db ?? null;
$report = (new Preflight(
    new PreflightProbe(dirname(__DIR__), $db instanceof mysqli ? $db : null),
    TrackingBaseUrl::requestOrigin($_SERVER) . rtrim(get_absolute_url(), '/')
))->report();
$stopped = Preflight::stopsInstall($report['checks']);
$notRun = count(array_filter($report['checks'], static fn (array $check): bool => $check['status'] === Preflight::NOT_RUN));

$partners_data = getData('https://my.tracking202.com/api/v2/hostings');
$partners = $partners_data ? json_decode((string) $partners_data, true) : null;

info_top(['title' => 'Server check - Prosper202 ClickServer', 'wide' => true]);
if ($stopped) {
	echo p202_standalone_card('This server does not meet the requirements', 'Prosper202 cannot be installed here until the items marked below are fixed. An Official Hosting Partner runs it without changes.');
} elseif ($report['verdict'] !== Preflight::READY) {
    echo p202_standalone_card(
        'Prosper202 can be installed here',
        'Step 1 of 3: this server meets the requirements, but '
            . ($report['verdict'] === Preflight::NOT_READY ? 'an item marked below needs fixing before you send traffic'
                : 'a check this install needs could not run') . '. Next, your license key.'
    );
} else {
	echo p202_standalone_card('Your server is ready', 'Step 1 of 3: Prosper202 checked what it needs from this server. Next, your license key.');
}
if ($notRun > 0) {
	echo '<p class="small text-secondary">' . $notRun . ($notRun === 1 ? ' check' : ' checks')
		. ' could not run from this page; each says why. <code>bin/p202-preflight</code> on the server runs them all.</p>';
}
$tones = [Preflight::PASS => 'good', Preflight::WARN => 'warn', Preflight::FAIL => 'bad', Preflight::NOT_RUN => 'neutral'];
echo p202_standalone_requirements(array_map(
    static fn (array $check): array => [$check['label'], $check['observed'], $tones[$check['status']], $check['message']],
    $report['checks']
));
if (!$stopped) { ?>
	<a href="<?php echo get_absolute_url(); ?>202-config/get_apikey.php" class="btn btn-primary btn-lg w-100 mt-3" target="_blank" id="202_lb_install_btn">Install Prosper202 ClickServer now</a>
<?php }
echo p202_standalone_card_end();
echo p202_standalone_card('For best performance, host with an Official Hosting Partner', 'Hosting that runs every Prosper202 requirement out of the box.');
echo p202_standalone_partners($partners);
echo p202_standalone_card_end();
?>
	<script>
var lb_url = "https://202.redirexit.com/tracking202/redirect/dl.php?t202id=72774&t202kw=req-screen-lb";
function leavebehind202() {
	this.target="_blank";
    setTimeout('window.location.href =lb_url', 200);
	return true;
	}

var el = document.getElementById("202_lb_install_btn");
if(el)
    el.addEventListener("click", leavebehind202);
</script>
<?php info_bottom();
