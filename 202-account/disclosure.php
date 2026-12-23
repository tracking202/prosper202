<?php

/**
 * What Prosper202 sends to other servers: Prosper202\Privacy\OutboundFlows,
 * rendered, and usage data in full.
 *
 * The usage section is the "Full details" target of the consent surfaces (the
 * Account Settings box and the one-time question). Its copy must stay
 * truthful to what the code sends (202-config/Messaging/CENTRAL-API.md,
 * OfferProfile): nothing before the user opts in; then usage including
 * traffic stats, revenue numbers, and campaign names + destination template
 * URLs; visitors' PII and per-customer LTV data are never part of it.
 *
 * Login is required, but NOT a valid license (like the messaging endpoints):
 * a privacy disclosure must stay reachable even when the license check fails.
 */

declare(strict_types=1);
include_once(str_repeat("../", 1) . '202-config/connect.php');

use Prosper202\Privacy\OutboundFlows;

AUTH::require_user('', false);

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$base = get_absolute_url();

template_top('What Is Sent');

?>

<div class="p202-page-header">
	<div class="p202-page-header__icon"><i class="bi bi-shield-check"></i></div>
	<div class="p202-page-header__text">
		<h1 class="p202-page-header__title">What Prosper202 sends</h1>
		<p class="p202-page-header__desc">Everything this install sends to another server, who gets it, and where you switch it. The rest stays in your own database.</p>
	</div>
</div>

<section class="p202-panel mb-4" id="never">
	<div class="p202-panel__head"><h2 class="p202-panel__title">What stays on your server</h2></div>
	<div class="p202-panel__body">
		<ul class="mb-0">
			<li><strong>Your visitors.</strong> Their clicks, addresses, visitor ids and the links between them stay in your
				database. A connection you set up below can pass a visitor's data on, and its row says what.</li>
			<li><strong>Your customers.</strong> Names, emails and custom fields never go to Tracking202.</li>
			<li><strong>Your conversions and revenue,</strong> unless you pair the landing page optimizer or turn on usage data.</li>
			<li><strong>How you use Prosper202,</strong> unless you turn on usage data. Until then nothing about it is recorded for sending.</li>
		</ul>
		<p class="mt-3 mb-0 text-secondary">An AI app you connect is the exception: what it asks for passes through Tracking202's connector
			on its way to the app. The rules for what Tracking202 receives are in its
			<a href="https://prosper.tracking202.com/privacy" target="_blank" rel="noopener">privacy policy</a>.</p>
	</div>
</section>

<?php foreach (OutboundFlows::GROUPS as $group => [$heading, $note]) { ?>
<section class="p202-panel mb-4" id="<?php echo $e($group); ?>">
	<div class="p202-panel__head">
		<h2 class="p202-panel__title"><?php echo $e($heading); ?></h2>
		<span class="p202-panel__sub"><?php echo $e($note); ?></span>
	</div>
	<div class="p202-table-wrap">
		<table class="table p202-table">
			<thead><tr><th scope="col">What, and who gets it</th><th scope="col">What is sent, and when</th><th scope="col">Switch</th></tr></thead>
			<tbody>
				<?php foreach (OutboundFlows::of($group) as $key => $flow) { ?>
				<tr data-p202-flow="<?php echo $e($key); ?>">
					<th scope="row"><?php echo $e($flow['title']); ?><div class="fw-normal text-secondary"><?php echo $e($flow['to']); ?></div></th>
					<td><?php echo $e($flow['sends']); ?><?php if (isset($flow['visitor'])) { ?><div><?php echo $e($flow['visitor']); ?></div><?php } ?><div class="text-secondary"><?php echo $e($flow['when']); ?></div></td>
					<td><?php if (isset($flow['switch'])) { ?><a href="<?php echo $e($base . $flow['switch'][1]); ?>"><?php echo $e($flow['switch'][0]); ?></a><?php } else { ?><span class="text-secondary">None</span><?php } ?></td>
				</tr>
				<?php } ?>
			</tbody>
		</table>
	</div>
</section>
<?php } ?>

<section class="p202-panel mb-4" id="usage-data">
	<div class="p202-panel__head">
		<h2 class="p202-panel__title">Usage data in full</h2>
		<span class="p202-panel__sub">off until you turn it on</span>
	</div>
	<div class="p202-panel__body">
		<p>When it is on, the tips, guides and announcements Tracking202 sends you are picked for how you use Prosper202
			(your traffic, your setup and the features you reach for) instead of being the same for everyone. With it off,
			Prosper202 works exactly the same; you just get the general ones.</p>
		<h3 class="h6">What is sent once you turn it on</h3>
		<ul>
			<li><strong>Who you are to Tracking202:</strong> your account email, the date you signed up, your
				install's identifier and licence key, and your user number on the install.</li>
			<li><strong>Traffic and results:</strong> clicks, conversions, income, cost, and net over the last
				30 days; top countries and device mix.</li>
			<li><strong>Your campaign setup:</strong> category names, traffic source names, campaign
				names, and the shape of the campaign destination (template) URLs you entered at setup: the address,
				path words and query names, with only tracking macros (such as {clickid}) and short numeric ids kept
				as values. A path part, query name or macro is kept only when it reads as short words holding at
				most six digits; tokens, hashes, dotted names (such as first.last, but not tracker macros such as
				{campaign.id}) and longer numbers, even when split up by dashes, dots or spaces, are taken out. If the
				path and query together hold more than six digits, every part with a digit in it is taken out, so a
				number cannot be spread across parts. Every other value, sign-in details and anything after # are
				taken out, a URL longer than 512 characters is cut short, and a URL that is not a plain http(s)
				address is not sent at all.</li>
			<li><strong>Offer performance:</strong> per-campaign payout, currency, EPC, conversion rate, and
				clicks.</li>
			<li><strong>Account-level revenue aggregates:</strong> if you use Customer LTV, only account totals
				(total revenue, MRR/ARR, customer count, average LTV, active subscriptions).</li>
			<li><strong>Product usage:</strong> pages viewed inside Prosper202, your sign-ins and how often you sign
				in, and setup milestones (e.g. campaign created, tracking link generated, integration connected, AI app
				connected, click filtering changed), whether each was made on the pages, with the CLI or through an AI
				app, and which of those you use (at most once a day each). Never what you asked an AI app or the data
				it read.</li>
			<li><strong>Your choices here:</strong> whether this is on, and whether you want offers &amp; tips by
				email, with when you chose.</li>
		</ul>
		<p>Only what is recorded after you turn it on is sent. Tracking202 does not share this data with third parties.</p>
		<h3 class="h6">Your choice and the off switch</h3>
		<ul class="mb-0">
			<li>It is off until you turn it on. Prosper202 asks you once, with "Yes, share usage" and "No thanks"
				side by side, and never asks again whichever you pick or if you leave it. You can turn it on or off
				any time in <a href="<?php echo $e($base); ?>202-account/account.php#data-consent">Personal Settings › Data &amp; communication</a>.</li>
			<li>Switching it off stops collection and sending at once, and deletes the usage data on your install
				that has not been sent yet (queued events and the computed usage profile). Tracking202 is told you
				said no only if it has heard from your install before.</li>
			<li><strong>Money-making offers &amp; tips by email</strong> is a separate, opt-in choice. It is
				never inferred from this setting, and you can unsubscribe anytime.</li>
		</ul>
	</div>
</section>

<?php template_bottom(); ?>
