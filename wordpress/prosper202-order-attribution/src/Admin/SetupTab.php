<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Capture\ClickParams;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Words;

defined('ABSPATH') || exit;

/** What works already, what to paste into each ad platform to see names, and a check of any link. */
final class SetupTab
{
    public static function render(): void
    {
        self::health();
        self::suffixes();
        self::checkLink();
        self::nameFile();
    }

    private static function health(): void
    {
        echo '<section class="p202-sheet"><h2>' . esc_html__('Is it working?', 'prosper202-order-attribution') . '</h2><ul class="p202-health">';
        $words = array(
            Health::GOOD => __('Good', 'prosper202-order-attribution'),
            Health::WAIT => __('Waiting', 'prosper202-order-attribution'),
            Health::LOOK => __('Look at this', 'prosper202-order-attribution'),
        );
        $icons = array(Health::GOOD => 'yes-alt', Health::WAIT => 'clock', Health::LOOK => 'warning');
        $offered = false;
        foreach (Health::checks() as $check) {
            printf(
                '<li class="is-%1$s"><span class="dashicons dashicons-%2$s" aria-hidden="true"></span><div><strong><span class="screen-reader-text">%3$s: </span>%4$s</strong> %5$s',
                esc_attr($check['state']),
                esc_attr($icons[$check['state']]),
                esc_html($words[$check['state']]),
                esc_html($check['title']),
                '<span>' . esc_html($check['text']) . '</span>'
            );
            if (($check['action'] ?? '') === 'run' && !$offered) {
                $offered = true;
                echo ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="p202-inline"><input type="hidden" name="action" value="prosper202_oa_run"><input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('prosper202_oa_run')) . '"><button class="button-link">' . esc_html__('Check now', 'prosper202-order-attribution') . '</button></form>';
            }
            echo '</div></li>';
        }
        echo '</ul></section>';
    }

    /**
     * What to paste where. utm_id, ad_group_id and ad_id carry the platform's own numbers; the names carry its words.
     *
     * @return array<string, array{text: string, steps: string[], note: string}>
     */
    public static function platforms(): array
    {
        return array(
            'google' => array(
                'text' => 'utm_source=google&utm_medium=cpc&utm_campaign={campaignid}&utm_id={campaignid}&utm_content={creative}&utm_term={keyword}&ad_group_id={adgroupid}&ad_id={creative}&network={network}&device={device}',
                'steps' => array(
                    __('In Google Ads, open Admin, then Account settings.', 'prosper202-order-attribution'),
                    __('Open Tracking and paste the text into "Final URL suffix", not into "Tracking template" beside it.', 'prosper202-order-attribution'),
                    __('Save. It covers every campaign that has no suffix of its own.', 'prosper202-order-attribution'),
                ),
                'note' => __('Google puts numbers in links, never names. The campaign\'s number shows even without this text; give it a name once in the Ads report and the name stays. Performance Max campaigns show the campaign only, because their links name no ad.', 'prosper202-order-attribution'),
            ),
            'meta' => array(
                'text' => 'utm_source={{site_source_name}}&utm_medium=paid_social&utm_campaign={{campaign.name}}&utm_id={{campaign.id}}&utm_term={{adset.name}}&utm_content={{ad.name}}&ad_group_id={{adset.id}}&ad_id={{ad.id}}&placement={{placement}}',
                'steps' => array(
                    __('In Meta Ads Manager, open an ad and choose Edit.', 'prosper202-order-attribution'),
                    __('Scroll to Tracking and paste the text into "URL parameters". If something is there already, replace it; if another tool needs it, leave it and paste behind it, with & between the two.', 'prosper202-order-attribution'),
                    __('Publish. Do the same for each ad; to save time, select several ads and edit them together.', 'prosper202-order-attribution'),
                ),
                'note' => __('Worth doing: without it, Facebook marks clicks on ads and on ordinary posts the same way. Meta may let a running ad set learn again after this change, so begin with new ads, or on a quiet day. An ad renamed later keeps its first name here.', 'prosper202-order-attribution'),
            ),
            'microsoft' => array(
                'text' => 'utm_source=bing&utm_medium=cpc&utm_campaign={CampaignId}&utm_id={CampaignId}&utm_content={AdId}&utm_term={keyword}&ad_group_id={AdGroupId}&ad_id={AdId}&network={Network}&device={Device}',
                'steps' => array(
                    __('In Microsoft Advertising, open Campaigns, then Settings, then Account level options.', 'prosper202-order-attribution'),
                    __('Paste the text into "Final URL suffix".', 'prosper202-order-attribution'),
                    __('On the same page, turn on adding the Microsoft Click ID (MSCLKID) to URLs if it is off, and save.', 'prosper202-order-attribution'),
                ),
                'note' => __('Microsoft puts numbers in links. Give each campaign a name once in the Ads report and the name stays.', 'prosper202-order-attribution'),
            ),
            'tiktok' => array(
                'text' => 'utm_source=tiktok&utm_medium=paid_social&utm_campaign=__CAMPAIGN_NAME__&utm_id=__CAMPAIGN_ID__&utm_term=__AID_NAME__&utm_content=__CID_NAME__&ad_group_id=__AID__&ad_id=__CID__&placement=__PLACEMENT__',
                'steps' => array(
                    __('In TikTok Ads Manager, open an ad and go to Ad details.', 'prosper202-order-attribution'),
                    __('In the web address of the ad, type ? after your page\'s address and paste the text behind it.', 'prosper202-order-attribution'),
                    __('Submit. Do the same for each ad.', 'prosper202-order-attribution'),
                ),
                'note' => __('If your page\'s address has a ? already, type & instead. In Smart+ campaigns use __ADID_V2__ in place of __CID__. TikTok checks a running ad again after this change, so begin with new ads, or on a quiet day.', 'prosper202-order-attribution'),
            ),
            'pinterest' => array(
                'text' => 'utm_source=pinterest&utm_medium=paid_social&utm_campaign={campaignname}&utm_id={campaignid}&utm_term={adgroupname}&utm_content={adid}&ad_group_id={adgroupid}&ad_id={adid}&device={device}',
                'steps' => array(
                    __('In Pinterest Ads Manager, open an ad and find its destination link.', 'prosper202-order-attribution'),
                    __('Type ? after your page\'s address and paste the text behind it.', 'prosper202-order-attribution'),
                    __('Save. Do the same for each ad.', 'prosper202-order-attribution'),
                ),
                'note' => __('If your page\'s address has a ? already, type & instead.', 'prosper202-order-attribution'),
            ),
        );
    }

    private static function suffixes(): void
    {
        echo '<section class="p202-sheet" id="names"><h2>' . esc_html__('See which campaign and which ad', 'prosper202-order-attribution') . '</h2>';
        echo '<p class="p202-lead">' . esc_html__('Orders are matched to their ad platform with no set-up. To see the campaign and the ad as well, paste one line of text into each platform you advertise on. It tells your store which ad was clicked; shoppers see the same ad.', 'prosper202-order-attribution') . '</p>';
        foreach (self::platforms() as $platform => $one) {
            $field = 'p202-suffix-' . $platform;
            echo '<details class="p202-platform"><summary>' . esc_html(Words::platform($platform)) . '</summary><div class="p202-platform__body">';
            echo '<label for="' . esc_attr($field) . '">' . esc_html__('The text to paste', 'prosper202-order-attribution') . '</label><div class="p202-copy"><textarea id="' . esc_attr($field) . '" readonly rows="3" dir="ltr" spellcheck="false">' . esc_textarea($one['text']) . '</textarea>';
            echo '<button type="button" class="button button-primary" data-p202-copy="' . esc_attr($field) . '">' . esc_html__('Copy', 'prosper202-order-attribution') . '<span class="screen-reader-text"> ' . esc_html(Words::platform($platform)) . '</span></button></div><ol>';
            foreach ($one['steps'] as $step) {
                echo '<li>' . esc_html($step) . '</li>';
            }
            echo '</ol><p class="p202-quiet">' . esc_html($one['note']) . '</p></div></details>';
        }
        echo '<p class="p202-quiet">' . esc_html__('LinkedIn, X, Snapchat, Reddit and others: their clicks are recognised too. To see campaign and ad, put their names behind your page\'s address in each ad, such as ?utm_campaign=Spring+sale&utm_content=Blue+mug.', 'prosper202-order-attribution') . '</p></section>';
    }

    private static function checkLink(): void
    {
        $link = Menu::askedExactly('link');
        echo '<section class="p202-sheet" id="check-link"><h2>' . esc_html__('Check a link', 'prosper202-order-attribution') . '</h2>';
        echo '<p>' . esc_html__('Click one of your ads, copy the address of the page it opens, and paste it here. You see what would be recorded; nothing is saved. That click costs what any click on your ad costs.', 'prosper202-order-attribution') . '</p>';
        echo '<p class="p202-quiet">' . esc_html__('To see a click really arrive, open the ad in a private window: visits by signed-in store staff are never recorded. Keep the page open for 15 seconds.', 'prosper202-order-attribution') . '</p>';
        echo '<form method="get" action="' . esc_url(admin_url('admin.php') . '#check-link') . '" class="p202-check"><input type="hidden" name="page" value="' . esc_attr(Menu::PAGE) . '"><input type="hidden" name="tab" value="setup">';
        echo '<label for="p202-link">' . esc_html__('The address', 'prosper202-order-attribution') . '</label> <input type="text" inputmode="url" id="p202-link" name="link" dir="ltr" class="regular-text" value="' . esc_attr($link) . '" placeholder="' . esc_attr(home_url('/?gclid=…')) . '"> <button class="button">' . esc_html__('Check', 'prosper202-order-attribution') . '</button></form>';
        if (trim($link) !== '') {
            echo '<div class="p202-answer" role="status">';
            self::answer(trim($link));
            echo '</div>';
        }
        echo '</section>';
    }

    private static function answer(string $link): void
    {
        $query = wp_parse_url($link, PHP_URL_QUERY);
        $host = strtolower((string) wp_parse_url($link, PHP_URL_HOST));
        $own = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if ($host === '' && preg_match('~^[\w.-]+=~', $link)) {
            echo '<p><strong>' . esc_html__('This is the text for your ad platform, not an address.', 'prosper202-order-attribution') . '</strong> ' . esc_html__('Paste it where the steps above say. Then click the ad and check the address of the page it opens.', 'prosper202-order-attribution') . '</p>';
            return;
        }
        if (!is_string($query) || $query === '') {
            echo '<p><strong>' . esc_html__('Nothing would be recorded.', 'prosper202-order-attribution') . '</strong> ' . esc_html__('This address has nothing after a question mark, so it does not say that an ad brought the visitor. Google and Meta add that when a real person clicks, so copy the address from your browser after clicking the ad.', 'prosper202-order-attribution') . '</p>';
            return;
        }
        $touch = ClickParams::read(ClickParams::parse($query), '', (string) wp_parse_url($link, PHP_URL_PATH), '');
        if ($touch === null) {
            echo '<p><strong>' . esc_html__('Nothing would be recorded.', 'prosper202-order-attribution') . '</strong> ' . esc_html__('This address has no ad platform\'s click id and no campaign tags, so the visit counts as an ordinary one.', 'prosper202-order-attribution') . '</p>';
        } else {
            $kinds = array(
                2 => __('An ad click would be recorded.', 'prosper202-order-attribution'),
                1 => __('A click would be recorded, from an ad or an ordinary post: the address does not say which.', 'prosper202-order-attribution'),
                0 => __('A visit from a tagged link that is not an ad would be recorded.', 'prosper202-order-attribution'),
            );
            echo '<p><strong>' . esc_html($kinds[(int) $touch['is_ad']]) . '</strong></p>';
            $facts = array();
            if ($touch['is_ad'] > 0) {
                $facts[__('Platform', 'prosper202-order-attribution')] = Words::platform($touch['platform']);
            }
            $facts[__('Source', 'prosper202-order-attribution')] = $touch['source'];
            foreach (Labels::KINDS as $level) {
                $id = (string) $touch[$level . '_id'];
                $name = array('campaign' => $touch['campaign'], 'adgroup' => in_array($touch['platform'], Query::TERM_IS_ADGROUP, true) ? $touch['term'] : '', 'ad' => $touch['content'])[$level];
                $label = $id === '' ? '' : Labels::name((string) $touch['platform'], $level, $id);
                $name = $label !== '' ? $label : ($name !== $id ? $name : '');
                $facts[Words::level((string) $touch['platform'], $level)] = trim($name . ($id !== '' ? ($name !== '' ? ' (' . $id . ')' : $id) : ''));
            }
            $facts[__('Click id', 'prosper202-order-attribution')] = $touch['click_id'] !== '' ? __('yes', 'prosper202-order-attribution') . ' (' . $touch['click_id_type'] . ')' : '';
            echo '<dl class="p202-facts">';
            foreach ($facts as $name => $value) {
                echo '<div><dt>' . esc_html($name) . '</dt><dd>' . ((string) $value !== '' ? '<bdi>' . esc_html((string) $value) . '</bdi>' : '<span class="p202-nil">' . esc_html__('not in this address', 'prosper202-order-attribution') . '</span>') . '</dd></div>';
            }
            echo '</dl>';
        }
        if (preg_match('/\{[^{}]*\}|%7B[^&]*%7D|__[A-Z0-9_]+__/i', $query)) {
            echo '<p>' . esc_html__('The parts in braces or double underscores are blanks that the ad platform fills in when a real person clicks. That is right for a template; they are left out above.', 'prosper202-order-attribution') . '</p>';
        }
        if ($host !== '' && $host !== $own) {
            /* translators: 1: a website, 2: this store's website */
            echo '<p>' . esc_html(sprintf(__('This address is on %1$s, and this store is %2$s. Only visits that arrive at this store are recorded.', 'prosper202-order-attribution'), $host, $own)) . '</p>';
        }
    }

    private static function nameFile(): void
    {
        echo '<section class="p202-sheet" id="name-file"><h2>' . esc_html__('Name many campaigns at once', 'prosper202-order-attribution') . '</h2>';
        Actions::flash('name-file');
        echo '<p>' . esc_html__('For one or two, use "Name it" in the Ads report. For many: download the list of numbers seen in your links, fill in the name column in a spreadsheet, and bring the file back.', 'prosper202-order-attribution') . '</p>';
        echo '<p><a class="button" href="' . esc_url(Actions::url('prosper202_oa_names_csv')) . '">' . esc_html__('Download the list', 'prosper202-order-attribution') . '</a></p>';
        echo '<form method="post" class="p202-check" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="prosper202_oa_names"><input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('prosper202_oa_names')) . '">';
        echo '<label for="p202-file">' . esc_html__('The filled-in file (CSV)', 'prosper202-order-attribution') . '</label> <input type="file" id="p202-file" name="file" accept=".csv,text/csv" required> <button class="button">' . esc_html__('Save these names', 'prosper202-order-attribution') . '</button></form></section>';
    }
}
