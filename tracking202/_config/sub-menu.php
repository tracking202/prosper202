<?php
/**
 * The sub-menu under the Prosper202 CS section tabs: one strip of links for
 * Setup, Overview, Analyze and Update. Setup had its own grid of outlined
 * icon buttons; it uses the same light strip as the other sections now.
 *
 * Part of the shared chrome — framework-neutral markup styled by
 * 202-css/p202-chrome.css. The strip keeps its historical id and its
 * li.active shape because 202-js/p202-chrome.js scrolls the active item into
 * view. Keep Bootstrap classes out of it;
 * tests/Api/V3/NoLegacyBootstrapClassesTest.php scans this file.
 *
 * The setup pages' own component styles (page header, side panel) used to be
 * emitted from here as an inline <style> block; the pages render the
 * component layer's parts instead (202-css/p202-components.css).
 */
$p202Nav1 = (string) ($navigation[1] ?? '');
$p202Nav2 = (string) ($navigation[2] ?? '');
$p202Nav3 = (string) ($navigation[3] ?? '');
$p202Base = get_absolute_url();
$p202E = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

// label, path, the page names it is current for ('' is the section index)
$p202StripItems = [];
$p202StripLabel = '';
// A role without Setup reaches one Setup page (the Shopify refunds of the
// Inbound Log, RefundAccess); every other entry would be a dead end for it.
if ($p202Nav2 === 'setup' && isset($userObj) && !$userObj->hasPermission('access_to_setup_section')) {
    $p202StripItems = [];
} elseif ($p202Nav2 === 'setup') {
    $p202StripLabel = 'Setup';
    $p202StripItems = [
        ['Start from a Template', 'tracking202/setup/campaign_template.php', ['campaign_template.php']],
        ['Traffic Sources', 'tracking202/setup/ppc_accounts.php', ['ppc_accounts.php', '']],
        ['Categories', 'tracking202/setup/aff_networks.php', ['aff_networks.php']],
        ['Campaigns', 'tracking202/setup/aff_campaigns.php', ['aff_campaigns.php']],
        ['Offer Pools', 'tracking202/setup/offer_pools.php', ['offer_pools.php']],
        ['Landing Pages', 'tracking202/setup/landing_pages.php', ['landing_pages.php']],
        ['Text Ads', 'tracking202/setup/text_ads.php', ['text_ads.php']],
        ['Check Ad Copy', 'tracking202/setup/check_ad_copy.php', ['check_ad_copy.php']],
        ['Redirector', 'tracking202/setup/rotator.php', ['rotator.php']],
        ['Mobile Apps', 'tracking202/setup/mobile_apps.php', ['mobile_apps.php']],
        ['Get LP Code', 'tracking202/setup/get_landing_code.php', ['get_landing_code.php', 'get_simple_landing_code.php', 'get_adv_landing_code.php']],
        ['Get Links', 'tracking202/setup/get_trackers.php', ['get_trackers.php']],
        ['Check Links', 'tracking202/setup/check_links.php', ['check_links.php']],
        ['Postback/Pixel', 'tracking202/setup/get_postback.php', ['get_postback.php']],
        ['Offline Conversions', 'tracking202/setup/offline_conversions.php', ['offline_conversions.php']],
        ['Destinations', 'tracking202/setup/destinations.php', ['destinations.php']],
        ['Inbound Log', 'tracking202/setup/inbound_log.php', ['inbound_log.php']],
        ['Outbound Log', 'tracking202/setup/outbound_log.php', ['outbound_log.php']],
    ];
} elseif (($p202Nav1 === 'account' && $p202Nav2 === '') || $p202Nav2 === 'overview') {
    $p202StripLabel = 'Overview reports';
    $p202StripItems = [
        ['Campaign Overview', 'tracking202/overview', ['campaign.php', '']],
        ['Breakdown Analysis', 'tracking202/overview/breakdown.php', ['breakdown.php']],
        ['Day Parting', 'tracking202/overview/day-parting.php', ['day-parting.php']],
        ['Week Parting', 'tracking202/overview/week-parting.php', ['week-parting.php']],
        ['Group Overview', 'tracking202/overview/group-overview.php', ['group-overview.php']],
    ];
    // Pacing is spend and sales throughout, so it needs campaign data.
    if (isset($userObj) && $userObj->hasPermission('access_to_campaign_data')) {
        $p202StripItems[] = ['Pacing', 'tracking202/overview/pacing.php', ['pacing.php']];
    }
    // Late Sales and Untracked Sales are counts and money throughout, and
    // Channel Mix spend and sales throughout, so all need campaign data.
    if (isset($userObj) && $userObj->hasPermission('access_to_campaign_data')) {
        $p202StripItems[] = ['Late Sales', 'tracking202/overview/late-sales.php', ['late-sales.php']];
        $p202StripItems[] = ['Channel Mix', 'tracking202/overview/channel-mix.php', ['channel-mix.php']];
        $p202StripItems[] = ['Untracked Sales', 'tracking202/overview/refused-sales.php', ['refused-sales.php']];
    }
} elseif ($p202Nav2 === 'analyze') {
    $p202StripLabel = 'Analyze reports';
    $p202StripItems = [
        ['Keywords', 'tracking202/analyze/keywords.php', ['keywords.php', '']],
        ['Text Ads', 'tracking202/analyze/text_ads.php', ['text_ads.php']],
        ['Referers', 'tracking202/analyze/referers.php', ['referers.php']],
        ['IPs', 'tracking202/analyze/ips.php', ['ips.php']],
        ['Countries', 'tracking202/analyze/countries.php', ['countries.php']],
        ['Regions', 'tracking202/analyze/regions.php', ['regions.php']],
        ['Cities', 'tracking202/analyze/cities.php', ['cities.php']],
        ['ISP/Carrier', 'tracking202/analyze/isp.php', ['isp.php']],
        ['Landing Pages', 'tracking202/analyze/landing_pages.php', ['landing_pages.php']],
        ['Devices', 'tracking202/analyze/devices.php', ['devices.php']],
        ['Browsers', 'tracking202/analyze/browsers.php', ['browsers.php']],
        ['Platforms', 'tracking202/analyze/platforms.php', ['platforms.php']],
        ['Custom Variables', 'tracking202/analyze/variables.php', ['variables.php']],
    ];
    // The pages ask for the permission; without it each entry is a dead end.
    if (isset($userObj) && $userObj->hasPermission('access_to_campaign_data')) {
        $p202StripItems[] = ['Customer LTV', 'tracking202/analyze/ltv.php', ['ltv.php']];
        $p202StripItems[] = ['Cohort curves', 'tracking202/analyze/cohort_curves.php', ['cohort_curves.php']];
        $p202StripItems[] = ['Publishers', 'tracking202/analyze/publishers.php', ['publishers.php']];
        $p202StripItems[] = ['Platform Claims', 'tracking202/analyze/platform_claims.php', ['platform_claims.php']];
        $p202StripItems[] = ['Geo Confidence', 'tracking202/analyze/geo_confidence.php', ['geo_confidence.php']];
        $p202StripItems[] = ['Wasted Spend', 'tracking202/analyze/wasted_spend.php', ['wasted_spend.php']];
        $p202StripItems[] = ['Ad Fatigue', 'tracking202/analyze/ad_fatigue.php', ['ad_fatigue.php']];
        $p202StripItems[] = ['Client Report', 'tracking202/analyze/client_report.php', ['client_report.php']];
        $p202StripItems[] = ['Account Health', 'tracking202/analyze/account_health.php', ['account_health.php']];
        $p202StripItems[] = ['Payback', 'tracking202/analyze/payback.php', ['payback.php']];
        $p202StripItems[] = ['Target Bids', 'tracking202/analyze/target_bids.php', ['target_bids.php']];
        $p202StripItems[] = ['Bot Clicks', 'tracking202/analyze/bot_clicks.php', ['bot_clicks.php']];
        $p202StripItems[] = ['Hour by Day', 'tracking202/analyze/hour_by_day.php', ['hour_by_day.php']];
        $p202StripItems[] = ['Budget Curves', 'tracking202/analyze/budget_curves.php', ['budget_curves.php']];
        $p202StripItems[] = ['Review Plans', 'tracking202/analyze/review_plans.php', ['review_plans.php']];
        $p202StripItems[] = ['Test Planner', 'tracking202/analyze/test_planner.php', ['test_planner.php']];
    }
    require_once dirname(__DIR__, 2) . '/202-config/functions-extensions-ui.php';
    foreach (p202_extension_slots('reporting.tabs') as $p202Slot) {
        $p202StripItems[] = [
            $p202Slot['title'],
            'tracking202/analyze/extension.php?extension=' . rawurlencode($p202Slot['extension']),
            ($_GET['extension'] ?? null) === $p202Slot['extension'] ? ['extension.php'] : [],
        ];
    }
    // Gated like every other attribution link (202-config/template.php) and
    // like Delete Subids below: the page itself redirects anyone without the
    // permission, so an ungated entry is a visible dead end that also tells
    // an account the feature exists when the Attribution tab is hidden from
    // it.
    if (isset($userObj) && $userObj->hasPermission('view_attribution_reports')) {
        $p202StripItems[] = ['Mobile Apps', 'tracking202/analyze/mobile_apps.php', ['mobile_apps.php']];
    }
} elseif ($p202Nav2 === 'update') {
    $p202StripLabel = 'Update tools';
    $p202StripItems = [
        ['Update Subids', 'tracking202/update/subids.php', ['subids.php', '']],
        ['Update CPC', 'tracking202/update/cpc.php', ['cpc.php']],
        ['Reset Campaign Subids', 'tracking202/update/clear-subids.php', ['clear-subids.php']],
    ];
    if (isset($userObj) && $userObj->hasPermission('delete_individual_subids')) {
        $p202StripItems[] = ['Delete Subids', 'tracking202/update/delete-subids.php', ['delete-subids.php']];
    }
    $p202StripItems[] = ['Upload Revenue Reports', 'tracking202/update/upload.php', ['upload.php']];
}

if ($p202StripItems !== []) { ?>
<nav id="sub-menu" class="p202c-strip" aria-label="<?php echo $p202E($p202StripLabel); ?>">
    <ul class="p202c-strip__list">
        <?php foreach ($p202StripItems as [$p202Label, $p202Href, $p202Pages]) {
            $p202Active = in_array($p202Nav3, $p202Pages, true); ?>
        <li<?php echo $p202Active ? ' class="active"' : ''; ?>><a href="<?php echo $p202E($p202Base . $p202Href); ?>"<?php echo $p202Active ? ' aria-current="page"' : ''; ?>><?php echo $p202E($p202Label); ?></a></li>
        <?php } ?>
    </ul>
</nav>
<?php } ?>
