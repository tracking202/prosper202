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
     * could pass for its groups: with two of them it says nothing.
     */
    const COOKIES = array(
        'CookieYes' => array(
            '; cookieyes-consent=(?=[^;]*action:yes)[^;]*advertisement:no|; viewed_cookie_policy=no|; viewed_cookie_policy=yes.*; cookielawinfo-checkbox-advertisement=no|; cookielawinfo-checkbox-advertisement=no.*; viewed_cookie_policy=yes',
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
        'WP Cookie Consent' => array('; wpl_viewed_cookie=no|; wpl_user_preference=[^;]*"marketing": ?"no".*; wpl_viewed_cookie=yes|; wpl_viewed_cookie=yes.*; wpl_user_preference=[^;]*"marketing": ?"no"', '', '; wpl_viewed_cookie=yes', '; wpl_user_preference='),
        'CookieScript' => array('; CookieScriptConsent=[^;]*"action": ?"reject"|; CookieScriptConsent=(?![^;]*targeting)[^;]*"action": ?"accept"', '', '; CookieScriptConsent=(?=[^;]*targeting)[^;]*"action": ?"accept"', '; CookieScriptConsent='),
        'iubenda' => array(
            '; _iub_cs-s?\d+=[^;]*"5": ?false|; _iub_cs-s?\d+=(?![^;]*"purposes")[^;]*"consent": ?false',
            '',
            '; _iub_cs-s?\d+=[^;]*"5": ?true|; _iub_cs-s?\d+=(?![^;]*"purposes")[^;]*"consent": ?true',
            '',
        ),
        'CookieFirst' => array('; cookiefirst-consent=[^;]*"advertising": ?false', '', '; cookiefirst-consent=[^;]*"advertising": ?true', ''),
        'Pressidium' => array('; pressidium_cookie_consent=(?![^;]*"targeting")[^;]*"categories"', '', '; pressidium_cookie_consent=[^;]*"targeting"', ''),
        'Cookie Consent' => array('; cookieconsent_status=deny', '; cookieconsent_status=dismiss', '; cookieconsent_status=allow', ''),
    );

    /** Banner plugins, by a constant or class each one defines. */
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
    );

    /** The option that names the banner an answer was last read from. */
    const ANSWERED = 'prosper202_oa_banner_seen';

    /** Banners that a tag manager can add without a plugin. */
    const TAGGED = array('OneTrust', 'Cookiebot', 'CookieYes', 'iubenda', 'CookieScript', 'CookieFirst', 'Cookie Consent');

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

    /** The banner plugin switched on here, or ''. */
    public static function plugin(): string
    {
        foreach (self::PLUGINS as $sign => $name) {
            if (defined($sign) || class_exists($sign, false)) {
                return $name === 'Cookiebot' && self::isUsercentrics() ? 'Usercentrics' : $name;
            }
        }
        return '';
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
        return self::plugin() ?: (function_exists('wp_get_consent_type') && (string) wp_get_consent_type() !== '' ? 'WP Consent API' : '');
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
     * The cookies worth reading on this store: of the banner plugin in use, or of every banner that comes without a
     * plugin. An answer once given to a banner that is gone says nothing today.
     *
     * @return array<string, string[]>
     */
    public static function patterns(): array
    {
        $plugin = self::plugin();
        return array_intersect_key(self::COOKIES, array_flip($plugin !== '' ? array($plugin) : self::TAGGED));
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
            return $answer !== '' ? $answer : (isset(self::COOKIES[$plugin]) ? 'waiting' : 'hidden');
        }
        // Only the page shows which banner a tag adds today. Until the script has read a yes, a no to any of them counts.
        if ($answer === 'no' && !Visitor::saidYes()) {
            return 'no';
        }
        if (!function_exists('wp_has_consent')) {
            return '';
        }
        $type = (string) wp_get_consent_type();
        if (preg_match('/; \w*wp_consent_marketing=(allow|deny)/', $cookies, $found)) {
            return $found[1] === 'allow' ? 'yes' : 'no';
        }
        // The API alone asks nobody: without a type there is no banner behind it.
        return $type === '' ? '' : (strpos($type, 'optout') !== false ? 'implied' : 'waiting');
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
