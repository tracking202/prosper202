<?php

namespace Prosper202\OrderAttribution\Report;

defined('ABSPATH') || exit;

/** What the stored codes mean, in words a store's owner uses. */
final class Words
{
    public static function platform(string $platform): string
    {
        $names = array(
            'google' => __('Google Ads', 'prosper202-order-attribution'),
            'microsoft' => __('Microsoft Ads (Bing)', 'prosper202-order-attribution'),
            'meta' => __('Meta (Facebook, Instagram)', 'prosper202-order-attribution'),
            'tiktok' => __('TikTok Ads', 'prosper202-order-attribution'),
            'pinterest' => __('Pinterest Ads', 'prosper202-order-attribution'),
            'x' => __('X (Twitter) Ads', 'prosper202-order-attribution'),
            'linkedin' => __('LinkedIn Ads', 'prosper202-order-attribution'),
            'snapchat' => __('Snapchat Ads', 'prosper202-order-attribution'),
            'reddit' => __('Reddit Ads', 'prosper202-order-attribution'),
        );
        return $names[$platform] ?? __('Other ads', 'prosper202-order-attribution');
    }

    /** What the platform itself calls the thing between a campaign and an ad. */
    public static function level(string $platform, string $level): string
    {
        switch ($level) {
            case 'campaign':
                return __('Campaign', 'prosper202-order-attribution');
            case 'adgroup':
                return $platform === 'meta' || $platform === 'snapchat' ? __('Ad set', 'prosper202-order-attribution') : __('Ad group', 'prosper202-order-attribution');
            case 'ad':
                return __('Ad', 'prosper202-order-attribution');
        }
        return __('Source', 'prosper202-order-attribution');
    }

    /** A row's name; an id nobody has named yet is shown as the number it is. */
    public static function rowName(array $row, string $level): string
    {
        if ($row['name'] !== '') {
            return $row['name'];
        }
        if ($row['id'] !== '') {
            /* translators: 1: campaign, ad group, ad set or ad; 2: its number on the ad platform */
            return sprintf(__('%1$s %2$s', 'prosper202-order-attribution'), self::level($row['platform'], $level), $row['id']);
        }
        switch ($level) {
            case 'campaign':
                return __('Campaign not named in the link', 'prosper202-order-attribution');
            case 'adgroup':
                return self::level($row['platform'], 'adgroup') === __('Ad set', 'prosper202-order-attribution')
                    ? __('Ad set not named in the link', 'prosper202-order-attribution')
                    : __('Ad group not named in the link', 'prosper202-order-attribution');
            case 'ad':
                return __('Ad not named in the link', 'prosper202-order-attribution');
        }
        return __('Source not named in the link', 'prosper202-order-attribution');
    }

    /** @return array<string, string> how an order was matched, in a word or two */
    public static function matches(): array
    {
        return array(
            'browser' => __('Same browser', 'prosper202-order-attribution'),
            'account' => __('Same account', 'prosper202-order-attribution'),
            'email' => __('Same email', 'prosper202-order-attribution'),
            'woocommerce' => __('WooCommerce\'s record', 'prosper202-order-attribution'),
        );
    }

    /** @return array<string, string> why an order has no ad, where that is known, in a word or two */
    public static function reasons(): array
    {
        return array(
            'no_consent' => __('Consent refused', 'prosper202-order-attribution'),
            'no_answer' => __('Banner not answered', 'prosper202-order-attribution'),
            'staff' => __('Bought by staff', 'prosper202-order-attribution'),
        );
    }

    /** How an order was matched, or why it was not, in a sentence. */
    public static function evidence(string $evidence): string
    {
        switch ($evidence) {
            case 'browser':
                return __('The browser that clicked the ad placed this order.', 'prosper202-order-attribution');
            case 'account':
                return __('This customer clicked the ad in another browser, signed in to the same account there.', 'prosper202-order-attribution');
            case 'email':
                return __('This customer clicked the ad in another browser, which has used the same billing email.', 'prosper202-order-attribution');
            case 'woocommerce':
                return __('The ad\'s click id was in WooCommerce\'s own record of the visit.', 'prosper202-order-attribution');
            case 'no_consent':
                return __('This shopper did not agree to be remembered, so no ad is looked for.', 'prosper202-order-attribution');
            case 'no_answer':
                return __('No answer to the cookie banner was found when this was ordered, so what that browser had clicked could not be used.', 'prosper202-order-attribution');
            case 'staff':
                return __('Somebody signed in as the store\'s staff went through the checkout. What staff click is not recorded.', 'prosper202-order-attribution');
            case 'erased':
                return __('This customer\'s personal data was erased, so how the ad was found is no longer kept.', 'prosper202-order-attribution');
        }
        return '';
    }

    /** Where WooCommerce says an order came from: 'organic:google' reads "Google, unpaid". */
    public static function source(string $source): string
    {
        $parts = explode(':', $source, 2);
        $from = $parts[1] ?? '';
        switch ($parts[0]) {
            case 'organic':
                /* translators: %s: a search engine, such as google */
                return $from === '' ? __('Unpaid search', 'prosper202-order-attribution') : sprintf(__('Unpaid search on %s', 'prosper202-order-attribution'), $from);
            case 'referral':
                /* translators: %s: a website */
                return $from === '' ? __('A link on another site', 'prosper202-order-attribution') : sprintf(__('A link on %s', 'prosper202-order-attribution'), $from);
            case 'utm':
                /* translators: %s: the utm_source of a link, such as newsletter */
                return $from === '' ? __('A tagged link', 'prosper202-order-attribution') : sprintf(__('A tagged link: %s', 'prosper202-order-attribution'), $from);
            case 'typein':
                return __('Came straight to the store', 'prosper202-order-attribution');
            case 'admin':
                return __('Added by hand in the admin', 'prosper202-order-attribution');
            case 'mobile_app':
                return __('WooCommerce mobile app', 'prosper202-order-attribution');
            case 'pos':
                return __('In person, point of sale', 'prosper202-order-attribution');
            case 'ai_shopper':
                return __('Bought by an AI assistant', 'prosper202-order-attribution');
            case '':
                return __('WooCommerce does not know', 'prosper202-order-attribution');
        }
        return $source;
    }

    /** @return array<string, string> the kinds of source, in the order they are shown */
    public static function sourceKinds(): array
    {
        return array(
            'typein' => __('Came straight to the store', 'prosper202-order-attribution'),
            'organic' => __('Unpaid search', 'prosper202-order-attribution'),
            'referral' => __('Links on other sites', 'prosper202-order-attribution'),
            'utm' => __('Tagged links', 'prosper202-order-attribution'),
            'admin' => __('Added by hand in the admin', 'prosper202-order-attribution'),
            'mobile_app' => __('WooCommerce mobile app', 'prosper202-order-attribution'),
            'pos' => __('In person, point of sale', 'prosper202-order-attribution'),
            'ai_shopper' => __('Bought by an AI assistant', 'prosper202-order-attribution'),
            '' => __('WooCommerce does not know', 'prosper202-order-attribution'),
        );
    }

    /** "3 days", "2 hours" */
    public static function between(int $from, int $to): string
    {
        return human_time_diff($from, max($from, $to));
    }

    /** A moment in the store's own date, time and zone. */
    public static function moment(string $gmt): string
    {
        $at = (int) strtotime($gmt . ' UTC');
        /* translators: 1: date, 2: time of day */
        return sprintf(__('%1$s at %2$s', 'prosper202-order-attribution'), wp_date(get_option('date_format'), $at), wp_date(get_option('time_format'), $at));
    }
}
