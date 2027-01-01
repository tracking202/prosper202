<?php

namespace Prosper202\OrderAttribution\Capture;

defined('ABSPATH') || exit;

/** Reads what an address says about the ad or campaign link that brought a visitor. The only classifier; no WordPress needed. */
final class ClickParams
{
    /**
     * Click ids, in the order of trust when an address holds several: platform, type stored, is_ad when nothing
     * else decides, and the source shown when the link states none. Google sends gclid and gbraid together, and
     * gclid is the one its click record knows.
     */
    const CLICK_IDS = array(
        'gclid' => array('google', 'gclid', 2, ''),
        'wbraid' => array('google', 'wbraid', 2, ''),
        'gbraid' => array('google', 'gbraid', 2, ''),
        'dclid' => array('google', 'dclid', 2, ''),
        'msclkid' => array('microsoft', 'msclkid', 2, ''),
        'ttclid' => array('tiktok', 'ttclid', 2, ''),
        'twclid' => array('x', 'twclid', 2, ''),
        'li_fat_id' => array('linkedin', 'li_fat_id', 2, ''),
        'sccid' => array('snapchat', 'sccid', 2, ''),
        'rdt_cid' => array('reddit', 'rdt_cid', 2, ''),
        'oppref' => array('other', 'other', 2, 'chatgpt'),
        'tblci' => array('other', 'other', 2, 'taboola'),
        'dicbo' => array('other', 'other', 2, 'outbrain'),
        'aleid' => array('other', 'other', 2, 'applovin'),
        'yclid' => array('other', 'other', 2, 'yandex'),
        'vmcid' => array('other', 'other', 2, 'yahoo'),
        // Put on ordinary posts as well as ads.
        'fbclid' => array('meta', 'fbclid', 1, ''),
        'epik' => array('pinterest', 'epik', 1, ''),
        // Their platforms do not say whether only ads carry them.
        'qclid' => array('other', 'other', 1, 'quora'),
        'ndclid' => array('other', 'other', 1, 'nextdoor'),
        // A paid partner, not an ad.
        'irclickid' => array('', 'other', 0, 'impact'),
        'awc' => array('', 'other', 0, 'awin'),
        'cjevent' => array('', 'other', 0, 'cj'),
        'ransiteid' => array('', 'other', 0, 'rakuten'),
        'sscid' => array('', 'other', 0, 'shareasale'),
    );

    /** Where each id is looked for, best first. Names used by ValueTrack, the ad platforms' macros and common templates. */
    const CAMPAIGN_IDS = array('gad_campaignid', 'utm_id', 'campaignid', 'campaign_id', 'hsa_cam');
    const ADGROUP_IDS = array('ad_group_id', 'adgroupid', 'adgroup_id', 'adset_id', 'adsetid', 'hsa_grp', 'asset_group_id', 'assetgroupid');
    const AD_IDS = array('ad_id', 'creative', 'adid', 'hsa_ad');

    /** Worth keeping beside the ids, but never a reason to record a visit: shops use these names for filters and searches. */
    const DETAILS = array('keyword', 'hsa_kw', 'network', 'hsa_net', 'device', 'placement', 'hsa_src', 'pp');

    /** A visit is worth recording when its address has one of these (or an ad group or ad id). */
    const TAGS = array('utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gad_source', 'srsltid');

    /** Every value the channel column can hold. 'social' is a click from a social network that may be an ad or a post. */
    const CHANNELS = array(
        'paid_search', 'paid_shopping', 'paid_social', 'paid_video', 'display', 'paid_other', 'social', 'organic_shopping',
        'organic_social', 'organic_search', 'email', 'sms', 'push', 'affiliate', 'referral', 'other',
    );

    /** What a click id may look like, a campaign's own number (or the long id Snapchat uses), and a value the ad platform did not fill in. The script reads these too. */
    const ID = '(?=[^0-9A-Za-z]*[0-9A-Za-z])[!#$%()*+,./0-9:;=@A-Z_a-z\\[\\]^|~-]+';
    const ID_MAX = 1000;
    const NUMBER = '[0-9]{1,30}|[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}';
    const UNFILLED = '[$]?[{]+[^{}]*[}]+|\\[[^\\[\\]]*\\]|<[^<>]*>|__[a-z0-9_]+__|%+[a-z0-9_.]+%+|[$][a-z0-9_.]+[$]?|undefined|null|nan|none|true|false|[(]?not (set|provided)[)]?|[(]none[)]';

    /** An ads account named in a medium or a source: google_ads, FacebookAds, fbads. Not leads, threads or uploads, nor ad.nl. */
    const ADS = '((google|g|youtube|yt|facebook|fb|instagram|ig|meta|tiktok|tt|bing|microsoft|ms|pinterest|snapchat|snap|twitter|x|linkedin|reddit|quora|amazon|taboola|outbrain|search|shopping|social|video|native|display|text|image|lead)[ _-]?ads?|ads|adwords)';

    const SOCIAL = array('meta', 'tiktok', 'pinterest', 'x', 'linkedin', 'snapchat', 'reddit');
    const TEXT_MAX = 2000;
    const QUERY_MAX = 16384;

    /** @return string[] every query name worth keeping, lower case */
    public static function names(): array
    {
        return array_values(array_unique(array_merge(self::triggers(), array('campaign_id'), self::DETAILS)));
    }

    /** @return string[] the names that make a visit worth recording; the rest only add detail */
    public static function triggers(): array
    {
        // A bare campaign_id is also what newsletters and coupon plugins put in links.
        $ids = array_diff(array_merge(self::CAMPAIGN_IDS, self::ADGROUP_IDS, self::AD_IDS), array('campaign_id'));
        return array_values(array_merge(array_keys(self::CLICK_IDS), self::TAGS, $ids));
    }

    /**
     * The known names in a raw query string, lower case, with their decoded values. Used for both the page's address
     * and the script's report, so both read alike. Of a repeated name the last usable value counts: ad platforms put
     * theirs behind the address the advertiser typed, which may hold an old one. An empty or unfilled one behind it
     * takes nothing away. A name with [] is not a value and is left out.
     *
     * @return array<string, string>
     */
    public static function parse(string $query): array
    {
        $known = array_flip(self::names());
        $ids = self::CLICK_IDS + array('srsltid' => true);
        $found = array();
        // A link copied out of a page's source has &amp; for &, and a template put after a full address a second ?.
        $pairs = preg_split('/&(?:amp;)*|[?](?=[a-z_]+=)/i', substr($query, 0, self::QUERY_MAX));
        if (strlen($query) > self::QUERY_MAX) {
            array_pop($pairs); // Cut short, it would be another value.
        }
        foreach (array_reverse($pairs) as $pair) {
            $parts = explode('=', $pair, 2);
            $name = strtolower(urldecode($parts[0]));
            if (!isset($known[$name]) || isset($found[$name])) {
                continue;
            }
            // A plus in a click id is a plus, not a space.
            $value = self::usable($name, isset($ids[$name]) ? rawurldecode($parts[1] ?? '') : urldecode($parts[1] ?? ''));
            if ($value !== '') {
                $found[$name] = $value;
            }
        }
        return array_reverse($found, true);
    }

    /**
     * @param array<string, mixed> $query names to decoded values
     * @return array<string, int|string>|null the touch's columns, or null when nothing in the address is worth recording
     */
    public static function read(array $query, string $referrerHost, string $path, string $userAgent): ?array
    {
        $values = self::clean($query);
        if (!array_intersect_key($values, array_flip(self::triggers()))) {
            return null;
        }

        $clickId = $type = $platform = $fallbackSource = '';
        $isAd = 0;
        foreach (self::CLICK_IDS as $name => $known) {
            if (isset($values[$name])) {
                list($platform, $type, $isAd, $fallbackSource) = $known;
                $clickId = $values[$name];
                break;
            }
        }
        $source = $values['utm_source'] ?? '';
        $medium = $values['utm_medium'] ?? '';
        $campaignId = self::firstId($values, self::CAMPAIGN_IDS);
        $adgroupId = self::firstId($values, self::ADGROUP_IDS);
        $adId = self::firstId($values, self::AD_IDS);
        $isPartner = $clickId !== '' && $platform === '';
        $unpaid = self::unpaidChannel($medium !== '' ? $medium : $source);
        $isPaid = self::isPaid($medium) || $unpaid === '' && self::isAds($source);
        if ($clickId . $campaignId . $adgroupId . $adId === '' && !array_intersect_key($values, array_flip(self::TAGS))) {
            return null;
        }

        if ($clickId === '' && (isset($values['gad_source']) || isset($values['gad_campaignid']))) {
            // Google puts these on every ad's address, and browsers that strip gclid leave them.
            $platform = 'google';
            $isAd = 2;
        }
        if ($platform === '' && !$isPartner) {
            $platform = self::platformOf($source !== '' ? $source : ($values['hsa_net'] ?? ''));
            if ($platform === '' && self::isAds($medium)) {
                $platform = self::platformOf($medium);
            }
        }
        if ($isAd < 2 && !$isPartner) {
            // Pinterest: pp=0 is a paid click, pp=1 an unpaid click on a saved copy of the ad.
            $pinterest = $platform === 'pinterest' ? ($values['pp'] ?? '') : '';
            if ($isPaid || $pinterest === '0') {
                $isAd = 2;
            } elseif ($pinterest === '1' || $unpaid !== '') {
                $isAd = 0;
            } elseif ($adgroupId . $adId !== '') {
                // Only an ad's tracking template fills these in.
                $isAd = 2;
            }
        }
        if ($isAd > 0 && $platform === '') {
            $platform = 'other';
        }
        if ($isAd === 0 && isset($values['srsltid']) && $clickId === '') {
            $platform = 'google';
            $fallbackSource = 'google';
        }
        if ($isAd === 0 && $clickId === '' && $medium === '' && $unpaid === '' && self::firstId($values, array('campaignid', 'hsa_cam')) !== '') {
            // A campaign number that templates fill in, and nothing else: an ad, but not proven.
            $isAd = 1;
            $platform = $platform !== '' ? $platform : 'other';
        }
        // Where the link states the campaign's number as its name, the number is the id too.
        $campaign = $values['utm_campaign'] ?? '';
        if ($campaignId === '' && $isAd > 0 && preg_match('/^[0-9]{10,30}$/D', $campaign)) {
            $campaignId = $campaign;
        }

        $channel = self::channel($isAd, $platform, $type, $values, $unpaid, $isPartner);
        if ($isAd === 0 && in_array($channel, array('email', 'sms', 'push', 'affiliate'), true)) {
            $platform = '';
        }
        return array(
            'is_ad' => $isAd,
            'platform' => $platform,
            'channel' => $channel,
            'click_id_type' => $type,
            'click_id' => $clickId,
            'source' => $source !== '' ? $source : $fallbackSource,
            'medium' => $medium,
            'campaign' => $campaign,
            'content' => $values['utm_content'] ?? '',
            'term' => $values['utm_term'] ?? $values['keyword'] ?? $values['hsa_kw'] ?? '',
            'campaign_id' => $campaignId,
            'adgroup_id' => $adgroupId,
            'ad_id' => $adId,
            'landing_path' => self::path($path),
            'referrer_host' => self::host($referrerHost),
            'device' => self::device($values['device'] ?? '', $userAgent),
        );
    }

    /** A host name out of a host or an address, or '' when it is neither. */
    public static function host(string $value): string
    {
        $value = strtolower(trim($value));
        if (strpos($value, '//') !== false) {
            $value = (string) preg_replace('~^[a-z][a-z0-9+.-]*://([^/?#]*).*$~s', '$1', $value);
            $value = (string) preg_replace('~^.*@~', '', $value);
        }
        $value = (string) preg_replace('~:\d+$~D', '', $value);
        return preg_match('~^[a-z0-9_]([a-z0-9_.-]{0,188}[a-z0-9_])?$~D', $value) ? $value : '';
    }

    /** The page's path, readable, without the query string. */
    public static function path(string $value): string
    {
        $value = (string) preg_replace('~[?#].*$~s', '', $value);
        $value = self::line(rawurldecode($value));
        return $value === '' || $value[0] !== '/' || strlen($value) > self::TEXT_MAX ? '' : $value;
    }

    /**
     * Known names, lower case, with the values fit to keep. Lists are refused.
     *
     * @return array<string, string>
     */
    private static function clean(array $query): array
    {
        $known = array_flip(self::names());
        $clean = array();
        foreach ($query as $name => $value) {
            $name = strtolower((string) $name);
            $value = isset($known[$name]) && is_scalar($value) ? self::usable($name, (string) $value) : '';
            if ($value !== '') {
                $clean[$name] = $value;
            }
        }
        return $clean;
    }

    /**
     * The value, or '' when it says nothing: over-long, a macro the ad platform did not fill in, for a click id one
     * with characters no platform uses, for a campaign's, ad group's or ad's id an owner's own wording. Never repaired:
     * a changed id names another click.
     */
    private static function usable(string $name, string $value): string
    {
        $value = trim($value);
        if (isset(self::CLICK_IDS[$name]) || $name === 'srsltid') {
            $value = strlen($value) <= self::ID_MAX && preg_match('"^(' . self::ID . ')$"D', $value) ? $value : '';
        } else {
            $value = strlen($value) > self::TEXT_MAX ? '' : self::line($value);
            if (in_array($name, array_merge(self::CAMPAIGN_IDS, self::ADGROUP_IDS, self::AD_IDS), true) && !preg_match('/^(' . self::NUMBER . ')$/D', $value)) {
                return '';
            }
        }
        return preg_match('"^(' . self::UNFILLED . ')$"Di', $value) ? '' : $value;
    }

    /** One line of valid UTF-8. A link made in an old editor arrives as Latin-1, which the database would refuse whole. */
    private static function line(string $value): string
    {
        if (!preg_match('//u', $value)) {
            $value = (string) preg_replace_callback('/[\x80-\xFF]/', static function ($byte) {
                $code = ord($byte[0]);
                return $code < 0xA0 ? '' : chr(0xC0 | $code >> 6) . chr(0x80 | $code & 0x3F);
            }, $value);
        }
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }

    /** @param string[] $names */
    private static function firstId(array $values, array $names): string
    {
        foreach ($names as $name) {
            if (isset($values[$name])) {
                return $values[$name];
            }
        }
        return '';
    }

    public static function isPaid(string $medium): bool
    {
        return self::isAds($medium) || preg_match('/(^|[^a-z])(cp[acelmpv]|cpcv|ppc|paid[a-z]*|retargeting|remarketing|display|banner|pmax|sem|ad|adset|boost(ed)?|sponsored)([^a-z]|$)/i', $medium);
    }

    private static function isAds(string $text): bool
    {
        return (bool) preg_match('/(^|[^a-z])' . self::ADS . '([^a-z]|$)/i', $text);
    }

    /** What an unpaid utm_medium says the link was, or '' when it does not say. */
    private static function unpaidChannel(string $medium): string
    {
        $words = array(
            'email' => 'e-?mail|mail|newsletter',
            'sms' => 'sms|whatsapp|text',
            'push' => 'push|notification',
            'affiliate' => 'affiliates?|partner|influencer|ambassador',
            'organic' => 'organic|post|bio|story|qr|print',
            'referral' => 'referral|press|pr',
        );
        foreach ($words as $channel => $pattern) {
            if (preg_match('/(^|[^a-z])(' . $pattern . ')([^a-z]|$)/i', $medium)) {
                return $channel;
            }
        }
        return '';
    }

    public static function platformOf(string $source): string
    {
        $source = strtolower($source);
        if (preg_match('/^(an|msg)$/', $source)) {
            return 'meta'; // {{site_source_name}} for Audience Network and Messenger.
        }
        if (preg_match('/^x([_ -]|\.com|$)/', $source)) {
            return 'x';
        }
        $exact = array(
            'fb' => 'meta', 'ig' => 'meta', 'meta' => 'meta', 'threads' => 'meta', 'messenger' => 'meta',
            'yt' => 'google', 'gads' => 'google', 'ytads' => 'google', 'adwords' => 'google', 'msads' => 'microsoft',
            'snap' => 'snapchat', 'snapads' => 'snapchat', 'ttads' => 'tiktok', 'xads' => 'x',
        );
        foreach (preg_split('/[^a-z0-9]+/', $source) as $word) {
            if (isset($exact[$word])) {
                return $exact[$word];
            }
        }
        $starts = array(
            'google' => 'google|youtube', 'microsoft' => 'bing|microsoft', 'meta' => 'facebook|instagram|fbads?|igads?|metaads?', 'tiktok' => 'tiktok',
            'pinterest' => 'pinterest', 'x' => 'twitter', 'linkedin' => 'linkedin', 'snapchat' => 'snapchat', 'reddit' => 'reddit',
        );
        foreach ($starts as $platform => $pattern) {
            if (preg_match('/(^|[^a-z0-9])(' . $pattern . ')/', $source)) {
                return $platform;
            }
        }
        return '';
    }

    private static function channel(int $isAd, string $platform, string $type, array $values, string $unpaid, bool $isPartner): string
    {
        $medium = strtolower($values['utm_medium'] ?? '');
        $social = in_array($platform, self::SOCIAL, true);
        if ($isPartner) {
            return 'affiliate';
        }
        if ($isAd === 1) {
            return $social ? 'social' : 'paid_other';
        }
        if ($isAd === 0) {
            if ($unpaid !== '' && $unpaid !== 'organic') {
                return $unpaid;
            }
            if (isset($values['srsltid']) && $platform === 'google') {
                return 'organic_shopping';
            }
            if ($social || strpos($medium, 'social') !== false) {
                return 'organic_social';
            }
            return $unpaid === 'organic' && $platform !== '' ? 'organic_search' : 'other';
        }
        $networks = array(
            'google' => array('g' => 'paid_search', 's' => 'paid_search', 'd' => 'display', 'ytv' => 'paid_video', 'vp' => 'paid_video', 'gtv' => 'paid_video', 'x' => 'paid_other'),
            'microsoft' => array('o' => 'paid_search', 's' => 'paid_search', 'a' => 'display'),
        );
        $network = strtolower($values['network'] ?? $values['hsa_src'] ?? '');
        if (isset($networks[$platform][$network])) {
            return $networks[$platform][$network];
        }
        if (preg_match('/shopping|(^|[^a-z])pla([^a-z]|$)/', $medium)) {
            return 'paid_shopping';
        }
        if (preg_match('/video|(^|[^a-z])cpc?v([^a-z]|$)/', $medium)) {
            return 'paid_video';
        }
        if ($social || strpos($medium, 'social') !== false) {
            return 'paid_social';
        }
        if ($type === 'dclid' || preg_match('/display|banner|(^|[^a-z])cpm([^a-z]|$)/', $medium)) {
            return 'display';
        }
        return $platform === 'google' || $platform === 'microsoft' ? 'paid_search' : 'paid_other';
    }

    private static function device(string $stated, string $userAgent): string
    {
        $codes = array('m' => 'mobile', 'mobile' => 'mobile', 't' => 'tablet', 'tablet' => 'tablet', 'c' => 'desktop', 'desktop' => 'desktop');
        if (isset($codes[strtolower($stated)])) {
            return $codes[strtolower($stated)];
        }
        if ($userAgent === '') {
            return '';
        }
        if (preg_match('/iPad|Tablet|PlayBook|Silk|Android(?!.*Mobile)/i', $userAgent)) {
            return 'tablet';
        }
        return preg_match('/Mobi|iPhone|iPod|Android/i', $userAgent) ? 'mobile' : 'desktop';
    }
}
