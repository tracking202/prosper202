<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\Settings;

defined('ABSPATH') || exit;

/** Whether this shopper may be remembered, as far as PHP can tell. The script asks the same of banners only a browser can read. */
final class Consent
{
    /**
     * How each banner's cookies read. PHP and the script match the same patterns against the same text: every cookie as
     * "; name=decoded value". Order: a no, a yes that only the visitor's region implies, the visitor's own yes, and
     * a banner that has not been answered. OneTrust's cookie also holds the address the visitor landed on, whose words
     * could pass for its groups: with two of them it says nothing. CookieYes in its old form keeps a cookie for each of
     * its groups, which the owner can name: one that is neither its own word for something else nor agreed to is a no.
     */
    const COOKIES = array(
        'CookieYes' => array(
            '; cookieyes-consent=(?=[^;]*action:yes)[^;]*advertisement:no|; viewed_cookie_policy=no|; viewed_cookie_policy=yes.*; cookielawinfo-checkbox-(?!(necessary|functional|performance|analytics|others)=)[^=;]+=no|; cookielawinfo-checkbox-(?!(necessary|functional|performance|analytics|others)=)[^=;]+=no.*; viewed_cookie_policy=yes',
            '; cookieyes-consent=(?![^;]*action:yes)[^;]*advertisement:yes',
            '; cookieyes-consent=(?=[^;]*action:yes)[^;]*advertisement:yes|; viewed_cookie_policy=yes',
            '; cookieyes-consent=|; cookielawinfo-checkbox',
        ),
        'Complianz' => array(
            '; cmplz_(rt_)?marketing=deny.*; cmplz_(rt_)?banner-status=dismissed|; cmplz_(rt_)?banner-status=dismissed.*; cmplz_(rt_)?marketing=deny',
            '^(?!.*; cmplz_(rt_)?banner-status=dismissed).*; cmplz_(rt_)?marketing=allow',
            '; cmplz_(rt_)?marketing=allow',
            '; cmplz_(rt_)?(marketing|banner-status)=',
        ),
        'Cookiebot' => array(
            '; CookieConsent=[^;]*marketing:false',
            "; CookieConsent='?-1|; CookieConsent=[^;]*method:'implied'",
            '; CookieConsent=[^;]*marketing:true',
            "; CookieConsent='?0'?;",
        ),
        'OneTrust' => array(
            '^(?=.*; OptanonAlertBoxClosed=).*; OptanonConsent=(?![^;]*groups=[^;]*groups=)[^;]*groups=([^;&]*,)?(C000)?4:0',
            '^(?!.*; OptanonAlertBoxClosed=).*; OptanonConsent=(?![^;]*groups=[^;]*groups=)[^;]*groups=([^;&]*,)?(C000)?4:1',
            '; OptanonConsent=(?![^;]*groups=[^;]*groups=)[^;]*groups=([^;&]*,)?(C000)?4:1',
            '; OptanonConsent=',
        ),
        'Borlabs Cookie' => array(
            '; borlabs-cookie=(?![^;]*"marketing": ?\[ ?")[^;]*"consents"',
            '',
            '; borlabs-cookie=[^;]*"marketing": ?\[ ?"',
            '',
        ),
        'Cookie Notice' => array('; cookie_notice_accepted=false|; hu-consent=[^;]*"4": ?false', '', '; cookie_notice_accepted=true|; hu-consent=[^;]*"4": ?true', '; hu-consent='),
        'GDPR Cookie Compliance' => array('; moove_gdpr_popup=[^;]*"advanced": ?"?0', '', '; moove_gdpr_popup=[^;]*"advanced": ?"?1', ''),
        'WP Cookie Consent' => array('; wpl_viewed_cookie=no|; wpl_optout_cookie=yes|; wpl_user_preference=[^;]*"marketing": ?"no".*; wpl_viewed_cookie=yes|; wpl_viewed_cookie=yes.*; wpl_user_preference=[^;]*"marketing": ?"no"', '', '; wpl_viewed_cookie=yes', '; wpl_user_preference='),
        'CookieScript' => array('; CookieScriptConsent=[^;]*"action": ?"reject"|; CookieScriptConsent=(?![^;]*targeting)[^;]*"action": ?"accept"', '', '; CookieScriptConsent=(?=[^;]*targeting)[^;]*"action": ?"accept"', '; CookieScriptConsent='),
        'iubenda' => array(
            '; _iub_cs-s?\d+=[^;]*"5": ?false|; _iub_cs-s?\d+=(?![^;]*"purposes")[^;]*"consent": ?false',
            '',
            '; _iub_cs-s?\d+=[^;]*"5": ?true|; _iub_cs-s?\d+=(?![^;]*"purposes")[^;]*"consent": ?true',
            '',
        ),
        'CookieFirst' => array('; cookiefirst-consent=[^;]*"advertising": ?false', '', '; cookiefirst-consent=[^;]*"advertising": ?true', ''),
        'Pressidium' => array('; pressidium_cookie_consent=(?![^;]*"targeting")[^;]*"categories"', '', '; pressidium_cookie_consent=[^;]*"targeting"', ''),
        'Cookie Consent' => array('; cookieconsent_status(_marketing)?=deny', '; cookieconsent_status=dismiss', '; cookieconsent_status(_marketing)?=allow', ''),
        'CookieAdmin' => array('; cookieadmin_consent=(?![^;]*"(accept|marketing)": ?"true")[^;]*[{]', '', '; cookieadmin_consent=[^;]*"(accept|marketing)": ?"true"', ''),
        'WPConsent' => array('; wpconsent_preferences=[^;]*"marketing": ?false', '', '; wpconsent_preferences=[^;]*"marketing": ?true', ''),
        'SureCookie' => array('; surecookie_user_consent\w*=[^;]*"marketing": ?false', '', '; surecookie_user_consent\w*=[^;]*"marketing": ?true', ''),
        'Cookiez' => array('; cookiez-user-consent=[^;]*"advertising": ?false', '', '; cookiez-user-consent=[^;]*"advertising": ?true', ''),
        'Blocksy' => array('; blocksy_cookies_consent_accepted=no', '', '; blocksy_cookies_consent_accepted=true', ''),
        'Asesor de Cookies' => array('; cdp_cookie_consent=[^;]*"marketing": ?false', '', '; cdp_cookie_consent=[^;]*"marketing": ?true', ''),
        // It had the word wrong for years, and still reads it so.
        'Cookies and Content Security Policy' => array('; cookies_and_content_security_policy=(?![^;]*"marker?ting")\[', '', '; cookies_and_content_security_policy=[^;]*"marker?ting"', ''),
        // Of its two parts the first stands for measuring and for ads: it holds the ad services' tags back until then.
        'Adapta RGPD' => array('; hasConsent=false|; hasConsent=true.*; hasConsents=(?![^;]*ANLTCS)|; hasConsents=(?![^;]*ANLTCS).*; hasConsent=true', '', '; hasConsent=true', '; hasConsent='),
        'EU Cookies Bar' => array('; eu_cookies_bar_decline=1|; eu_cookies_bar_block=[^;]', '', '; eu_cookies_bar=\d', ''),
        'SEOPress' => array('; seopress-user-consent=(?![^;]*advertising)|; seopress-user-consent-close=1', '', '; seopress-user-consent=[^;]*advertising|; seopress-user-consent-accept=1', ''),
        'SlimStat' => array('; slimstat_gdpr_consent=denied', '', '; slimstat_gdpr_consent=accepted', ''),
        'King Addons' => array('; ka_cookie_consent=(?![^;]*"categories": ?\[[^\]]*"marketing")[^;]*"categories"', '', '; ka_cookie_consent=[^;]*"categories": ?\[[^\]]*"marketing"', ''),
    );

    /** What the script calls Google's consent mode where nothing else asks. */
    const GOOGLE = 'Google consent mode';

    /** Banners that only the script can read. */
    const IN_PAGE = array('Real Cookie Banner', 'Termly', 'Usercentrics', 'IAB consent', self::GOOGLE);

    /** Banner plugins, by a constant, class or function each one defines. What is in neither list above, nobody here can read. */
    const PLUGINS = array(
        'CLI_VERSION' => 'CookieYes',
        'CMPLZ_VERSION' => 'Complianz',
        'CYBOT_COOKIEBOT_PLUGIN_DIR' => 'Cookiebot',
        'RCB_FILE' => 'Real Cookie Banner',
        'BORLABS_COOKIE_VERSION' => 'Borlabs Cookie',
        'TERMLY_FILE' => 'Termly',
        'GDPR_COOKIE_CONSENT_VERSION' => 'WP Cookie Consent',
        'MOOVE_GDPR_VERSION' => 'GDPR Cookie Compliance',
        'COOKIE_NOTICE_PATH' => 'Cookie Notice',
        'nsc_bar_plugin_configs' => 'Cookie Consent',
        'IUBENDA_PLUGIN_BASENAME' => 'iubenda',
        'Pressidium\\WP\\CookieConsent\\Plugin' => 'Pressidium',
        'COOKIEADMIN_VERSION' => 'CookieAdmin',
        'WPCONSENT_VERSION' => 'WPConsent',
        'SURECOOKIE_VERSION' => 'SureCookie',
        'COOKIEZ_VERSION' => 'Cookiez',
        'BlocksyExtensionCookiesConsent' => 'Blocksy',
        'CDP_COOKIES_VERSION' => 'Asesor de Cookies',
        'cacsp_option_actived' => 'Cookies and Content Security Policy',
        'SPDSGVOSettings' => 'WP DSGVO Tools',
        'GDPR_Public' => 'GDPR',
        'GDPR_FRAMEWORK_VERSION' => 'GDPR Framework',
        'LBFA_Option_Helper' => 'LegalBlink',
        'TARTEAUCITRON_FILE' => 'tarteaucitron',
        'WPAUTOTERMS_OPTION_PREFIX' => 'TermsFeed',
        'Adapta_RGPD' => 'Adapta RGPD',
        'EU_COOKIES_BAR_VERSION' => 'EU Cookies Bar',
        'SEOPRESS_VERSION' => 'SEOPress',
        'SLIMSTAT_ANALYTICS_VERSION' => 'SlimStat',
        'King_Addons\\Cookie_Consent' => 'King Addons',
    );

    /** Those an owner has for their banner alone, and may leave on with the banner itself switched off. */
    const BANNER_ONLY = array('Real Cookie Banner', 'WP Cookie Consent', 'Cookie Consent', 'WPConsent', 'Cookies and Content Security Policy', 'Adapta RGPD', 'EU Cookies Bar');

    /** The option that names the banner an answer was last read from. */
    const ANSWERED = 'prosper202_oa_banner_seen';

    /** Banners that a tag manager can add without a plugin. */
    const TAGGED = array('OneTrust', 'Cookiebot', 'CookieYes', 'iubenda', 'CookieScript', 'CookieFirst', 'Cookie Consent');

    /** And those nobody here can read. */
    const UNREAD_TAGS = array('tarteaucitron', 'TermsFeed');

    /** The option that says what clicks wait for, when one last did, on how many days since the last yes, and when that came. */
    const WAITED = 'prosper202_oa_waits_for';

    /** After how many such days the owner is told. */
    const WAITED_LONG = 5;

    /**
     * Whether what this browser came by may be used: for its order, or to know its customer again. A click already
     * recorded was recorded rightly, and a no since then would have removed it.
     */
    public static function allowed(): bool
    {
        $state = self::state();
        return $state === 'allowed' || $state === 'unknown' && (self::isYesKept() || self::isOnlyADoubt() && Visitor::wasRecorded());
    }

    /**
     * Whether PHP may store a new click by itself: nobody has to be asked, or a yes was read. Where no banner plugin is
     * seen, a tag may still add a banner, so the script decides in the browser.
     */
    public static function mayRecord(): bool
    {
        $state = self::state();
        return $state === 'allowed' || $state === 'unknown' && self::isYesKept();
    }

    /** Whether PHP may store the click in the short cookie, which the script had decided on: not once somebody asks. */
    public static function mayTakeOver(): bool
    {
        return self::mayRecord() || self::isOnlyADoubt() && !Visitor::isBeingAsked();
    }

    /**
     * Whether a click the script reports now may be stored. The browser reads the banner as it is; PHP may be reading a
     * cookie from before the answer, or none.
     *
     * @param string $said 'yes', 'implied', or '' when the script found nobody asking
     */
    public static function mayAccept(string $said, bool $gpc): bool
    {
        $state = self::state();
        if ($gpc && Settings::get('respect_gpc') || $state === 'refused' && self::filtered() === false) {
            return false;
        }
        if ($said === 'yes' || $state === 'allowed') {
            return true;
        }
        return $state === 'unknown' && Settings::get('consent') === 'auto' && !Visitor::isBeingAsked() && ($said === 'implied' || $said === '' && self::isOnlyADoubt());
    }

    /** Whether only the script can tell if this browser may be remembered: PHP sees nobody asking, or a banner it cannot read. */
    public static function isForScript(): bool
    {
        return self::state() === 'unknown' && !self::mayRecord() && in_array(self::answer(), array('', 'hidden'), true);
    }

    /** Whether PHP itself sees nobody asking. A tag's banner may still be: only the script can tell. */
    private static function isOnlyADoubt(): bool
    {
        return Settings::get('consent') === 'auto' && self::answer() === '';
    }

    /** @return string 'allowed', 'refused', or 'unknown' when PHP cannot tell what this browser was asked or answered */
    public static function state(): string
    {
        if (Settings::get('respect_gpc') && self::gpc()) {
            return 'refused';
        }
        $mode = Settings::get('consent');
        if ($mode === 'not_needed') {
            return 'allowed';
        }
        $answer = self::answer();
        if ($answer === 'yes' || $answer === 'no') {
            return $answer === 'yes' ? 'allowed' : 'refused';
        }
        return $mode === 'auto' && $answer === 'implied' ? 'allowed' : 'unknown';
    }

    /** True only when a banner's own yes was read, here or by the script. */
    public static function answered(): bool
    {
        return self::answer() === 'yes' || self::isYesKept();
    }

    /** A yes the script read and the browser keeps. It says nothing while PHP itself reads that the banner is asking again. */
    private static function isYesKept(): bool
    {
        return Visitor::saidYes() && in_array(self::answer(), array('', 'hidden'), true);
    }

    /** The browser asks that data about it not be sold or shared. */
    public static function gpc(): bool
    {
        return isset($_SERVER['HTTP_SEC_GPC']) && $_SERVER['HTTP_SEC_GPC'] === '1';
    }

    /** The banner plugin that is followed here, or ''. */
    public static function plugin(): string
    {
        return self::plugins()[0] ?? '';
    }

    /**
     * The banner plugins that are on and show their banner, the one that is followed first; or those that are on and do
     * not show it.
     *
     * @return string[]
     */
    public static function plugins(bool $showing = true): array
    {
        $found = array();
        foreach (self::PLUGINS as $sign => $name) {
            if ((defined($sign) || class_exists($sign, false) || function_exists($sign)) && self::isSwitchedOn($name) === $showing) {
                $found[] = $name === 'Cookiebot' && self::isUsercentrics() ? 'Usercentrics' : $name;
            }
        }
        return $found;
    }

    /**
     * Some do other things besides, and all of these show a banner only where the owner asked for it. Where that cannot
     * be told, they do. A paid add-on may show one to some visitors whatever the setting says.
     */
    private static function isSwitchedOn(string $name): bool
    {
        switch ($name) {
            case 'Real Cookie Banner':
                return self::isTicked('rcb-banner-active');
            case 'WPConsent':
                return self::isTicked('wpconsent_settings', 'enable_consent_banner') || has_filter('wpconsent_get_option_enable_consent_banner');
            case 'Cookie Consent':
                return self::isTicked('nsc_bar_activate_banner') || has_filter('nsc_bar_filter_banner_is_active');
            case 'WP Cookie Consent':
                return !defined('GDPR_COOKIE_CONSENT_SETTINGS_FIELD') || self::isTicked((string) \GDPR_COOKIE_CONSENT_SETTINGS_FIELD, 'is_on');
            case 'Adapta RGPD':
                // In a network it keeps each shop's among those of a network that has the shop's number.
                return self::isOn(get_network_option(get_current_blog_id(), 'argpd_settings', null), 'option-cookies');
            case 'EU Cookies Bar':
                return self::isTicked('eu_cookies_bar_params', 'enable');
            case 'SEOPress':
                return self::isTicked('seopress_toggle', 'toggle-google-analytics', false) && self::isTicked('seopress_google_analytics_option_name', 'seopress_google_analytics_disable', false);
            case 'SlimStat':
                // As it starts it may decide that its own banner has to stand in for another one.
                $settings = class_exists('wp_slimstat', false) && !empty(\wp_slimstat::$settings) ? \wp_slimstat::$settings : get_option('slimstat_options');
                return self::isOn($settings, 'gdpr_enabled', false) && self::isOn($settings, 'use_slimstat_banner', false);
            case 'King Addons':
                return self::isTicked('king_addons_cookie_consent_options', 'enabled', false);
            case 'Cookies and Content Security Policy':
                return (bool) \cacsp_option_actived();
            case 'WP DSGVO Tools':
                return !is_callable(array('SPDSGVOSettings', 'get')) || !in_array(\SPDSGVOSettings::get('cookie_notice_display'), array('none', 'no_popup'), true);
            case 'GDPR':
                return (bool) get_option('gdpr_enable_privacy_bar', true);
            case 'GDPR Framework':
                return (bool) get_option('gdpr_enable_popup');
            case 'LegalBlink':
                return !is_callable(array('LBFA_Option_Helper', 'getOption')) || \LBFA_Option_Helper::getOption('cookie_banner_enabled', false);
            case 'tarteaucitron':
                return (string) get_option('tarteaucitronUUID', '') !== '';
            case 'TermsFeed':
                return (bool) get_option(\WPAUTOTERMS_OPTION_PREFIX . 'cc_enabled');
        }
        return true;
    }

    private static function isTicked(string $option, string $key = '', bool $unsaved = true): bool
    {
        return self::isOn(get_option($option, null) ?? get_site_option($option, null), $key, $unsaved);
    }

    /**
     * A tick in another plugin's settings, which each keeps in its own way: 1, true, 'true', 'yes' or 'on'.
     *
     * @param mixed $settings
     * @param bool $unsaved what it is taken for where the setting is not there: a plugin may have moved it
     */
    private static function isOn($settings, string $key = '', bool $unsaved = true): bool
    {
        $value = $key === '' ? $settings : (is_array($settings) ? $settings[$key] ?? null : null);
        return $value === null ? $unsaved : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** Whether an answer to that banner can be read at all. */
    public static function isRead(string $banner): bool
    {
        return isset(self::COOKIES[$banner]) || in_array($banner, self::IN_PAGE, true) || $banner === 'WP Consent API';
    }

    /** Cookiebot's plugin shows one of two banners, by the kind of id it was given: for any but this one, its maker's other. */
    private static function isUsercentrics(): bool
    {
        $id = (string) get_option('cookiebot-cbid', '') ?: (string) get_site_option('cookiebot-cbid', '');
        return $id !== '' && !preg_match('/[0-9a-f]{8}-([0-9a-f]{4}-){3}[0-9a-f]{12}/', $id);
    }

    /** What asks in this store, as far as PHP knows: a banner plugin, something that tells the WP Consent API so, or ''. */
    public static function banner(): string
    {
        return self::plugin() ?: (self::apiType() !== '' ? 'WP Consent API' : '');
    }

    /** Whether any browser ever had an answer for that banner. Until then it may be one that nobody is shown. */
    public static function wasAnswered(): bool
    {
        return get_option(self::ANSWERED) === self::banner();
    }

    /**
     * Notes that, for the owner to read. What a browser keeps of an earlier answer does not count: that may have been
     * another banner's.
     *
     * @param string $said what the script read just now, where PHP reads nothing
     */
    public static function noteAnswer(string $said = ''): void
    {
        $banner = self::banner();
        if ($banner !== '' && get_option(self::ANSWERED) !== $banner && (in_array($said, array('yes', 'implied'), true) || in_array(self::answer(), array('yes', 'no', 'implied'), true))) {
            update_option(self::ANSWERED, $banner, true);
        }
    }

    /**
     * Notes that a click waits, and for what where PHP sees no banner: once a day at most. Anybody can say so, and that a
     * yes came, so both are for the owner to read and decide nothing.
     */
    public static function noteWaiting(string $for): void
    {
        $banner = self::banner();
        if ($banner === '' && !in_array($for, array_merge(self::TAGGED, self::UNREAD_TAGS, self::IN_PAGE), true)) {
            return;
        }
        $for = $banner ?: $for;
        $was = self::waited();
        $isSame = $was['for'] === $for;
        if ((int) $was['at'] < time() - DAY_IN_SECONDS || $banner !== '' && !$isSame) {
            update_option(self::WAITED, array('for' => $for, 'at' => time(), 'days' => 1 + ($isSame ? (int) $was['days'] : 0)) + $was, false);
        }
    }

    /** Notes a yes to a click that had waited. One the browser brought along may be older than the banner's last day. */
    public static function noteYes(): void
    {
        $was = self::waited();
        if ((int) $was['days'] > 0 || (int) $was['yes'] < time() - DAY_IN_SECONDS) {
            update_option(self::WAITED, array('yes' => time(), 'days' => 0) + $was, false);
        }
    }

    /** What the pages told of late, where PHP sees no banner: 'yes' when one came, or what ad clicks wait for, or ''. */
    public static function toldByPages(): string
    {
        $was = self::waited();
        $isAgreedTo = (int) $was['yes'] > time() - 30 * DAY_IN_SECONDS && self::daysWithoutYes() < self::WAITED_LONG;
        return $isAgreedTo ? 'yes' : ((int) $was['at'] > time() - 7 * DAY_IN_SECONDS ? (string) $was['for'] : '');
    }

    /** On how many days clicks have waited for today's banner and nobody agreed; 0 when none has waited lately. */
    public static function daysWithoutYes(): int
    {
        $was = self::waited();
        return (int) $was['at'] > time() - 7 * DAY_IN_SECONDS && in_array(self::banner(), array('', $was['for']), true) ? (int) $was['days'] : 0;
    }

    /** @return array{for: string, at: int, days: int, yes: int} */
    private static function waited(): array
    {
        return (array) get_option(self::WAITED, array()) + array('for' => '', 'at' => 0, 'days' => 0, 'yes' => 0);
    }

    /**
     * The cookies worth reading on this store: of the banner plugin in use, or of every banner that comes without a
     * plugin and of those that are on and show none, since a no counts on. A yes once given to a banner that is gone says
     * nothing today.
     *
     * @return array<string, string[]>
     */
    public static function patterns(): array
    {
        $plugin = self::plugin();
        $patterns = array_intersect_key(self::COOKIES, array_flip($plugin !== '' ? array($plugin) : array_merge(self::TAGGED, self::plugins(false))));
        foreach (array('SureCookie' => 'surecookie_user_consent\w*', 'King Addons' => 'ka_cookie_consent') as $banner => $usual) {
            $name = isset($patterns[$banner]) ? self::cookieName($banner) : '';
            if ($name !== '') {
                $patterns[$banner] = str_replace($usual, preg_quote($name, '~'), $patterns[$banner]);
            }
        }
        return $patterns;
    }

    /** What this store's banner calls its cookie, or '' for the usual name. */
    private static function cookieName(string $banner): string
    {
        if ($banner === 'SureCookie') {
            // Each shop of a network has its own, and the browser sends them all.
            return (string) apply_filters('surecookie_consent_cookie_name', '');
        }
        $settings = (array) get_option('king_addons_cookie_consent_options', array());
        return (string) (((array) ($settings['advanced'] ?? array()))['cookie_name'] ?? '');
    }

    /** Whether the plugin allows until somebody refuses, for those that keep nothing in the browser before an answer. */
    private static function isFree(string $plugin): bool
    {
        if (in_array($plugin, array('Complianz', 'Cookie Consent', 'WPConsent'), true)) {
            $type = apply_filters('wp_get_consent_type', '');
            // Complianz says there what holds for most of its visitors, and here what holds for this one.
            return ($plugin === 'Complianz' ? apply_filters('cmplz_user_consenttype', $type) : $type) === 'optout';
        }
        $own = 'SureCookie\\Inc\\Functions\\ConsentState';
        return $plugin === 'SureCookie' && is_callable(array($own, 'allows')) && !apply_filters('surecookie_consent_decision_is_provisional', false) && $own::allows('marketing');
    }

    /** What the store's own code says of this browser, or null. */
    private static function filtered(): ?bool
    {
        $said = apply_filters('prosper202_oa_consent', null);
        return is_bool($said) ? $said : null;
    }

    /**
     * @return string 'yes', 'no', 'implied' (allowed until refused), 'waiting', 'hidden' when a banner plugin is on whose
     *                answers PHP cannot read, or '' when PHP sees nobody asking
     */
    private static function answer(): string
    {
        $said = self::filtered();
        if ($said !== null) {
            return $said ? 'yes' : 'no';
        }
        $cookies = self::cookies();
        $answer = self::readCookies($cookies, self::patterns());
        $plugin = self::plugin();
        if ($plugin !== '') {
            return $answer !== '' ? $answer : (self::isFree($plugin) ? 'implied' : (in_array($plugin, self::IN_PAGE, true) ? 'hidden' : 'waiting'));
        }
        // Only the page shows which banner a tag adds today. Until the script has read a yes, a no to any of them counts.
        if ($answer === 'no' && !Visitor::saidYes()) {
            return 'no';
        }
        if (!function_exists('wp_has_consent')) {
            return '';
        }
        if (preg_match('~; ' . self::apiCookie() . '=(allow|deny)~', $cookies, $found)) {
            return $found[1] === 'allow' ? 'yes' : 'no';
        }
        // The API alone asks nobody: without a type there is no banner behind it. It may know of an older no.
        $type = self::apiType();
        return $type === '' ? '' : (strpos($type, 'optout') !== false && wp_has_consent('marketing') ? 'implied' : 'waiting');
    }

    /** What the WP Consent API says of the banner behind it, 'later' when only the page will know, or ''. */
    private static function apiType(): string
    {
        return !function_exists('wp_get_consent_type') ? '' : (apply_filters('wp_consent_api_waitfor_consent_hook', false) ? 'later' : (string) wp_get_consent_type());
    }

    /** As a pattern. In a network whose shops are folders each shop has its own. */
    private static function apiCookie(): string
    {
        $config = class_exists('WP_Consent_API', false) ? \WP_Consent_API::$config : null;
        return preg_quote(is_callable(array($config, 'consent_cookie_prefix')) ? (string) $config->consent_cookie_prefix() : 'wp_consent', '~') . '_marketing';
    }

    /**
     * Every cookie as "; name=value". A value may hold words of a link, as WooCommerce's own do. Nothing in it may pass
     * for the next cookie, or for its end.
     */
    public static function cookies(): string
    {
        $text = '';
        foreach (array_keys($_COOKIE) as $name) {
            $text .= '; ' . strtr($name . '=' . Visitor::cookie((string) $name), ";\r\n", '   ');
        }
        return $text . ';';
    }

    /**
     * @param string $cookies from cookies()
     * @param array<string, string[]> $patterns
     */
    public static function readCookies(string $cookies, array $patterns): string
    {
        $found = array();
        foreach ($patterns as $banner) {
            foreach (array('no', 'implied', 'yes', 'waiting') as $i => $answer) {
                if ($banner[$i] !== '' && preg_match('~' . $banner[$i] . '~s', $cookies)) {
                    $found[$answer] = true;
                    break;
                }
            }
        }
        foreach (array('no', 'yes', 'implied', 'waiting') as $answer) {
            if (isset($found[$answer])) {
                return $answer;
            }
        }
        return '';
    }
}
