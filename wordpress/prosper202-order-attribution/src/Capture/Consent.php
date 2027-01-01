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
     * a banner that has not been answered.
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
            '^(?=.*; OptanonAlertBoxClosed=).*; OptanonConsent=[^;]*groups=([^;&]*,)?(C000)?4:0',
            '^(?!.*; OptanonAlertBoxClosed=).*; OptanonConsent=[^;]*groups=([^;&]*,)?(C000)?4:1',
            '; OptanonConsent=[^;]*groups=([^;&]*,)?(C000)?4:1',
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
        'iubenda' => array('; _iub_cs-s?\d+=[^;]*"5": ?false', '', '; _iub_cs-s?\d+=[^;]*"5": ?true', ''),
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

    /**
     * What browsers found that PHP cannot see: the last banner added by a tag and when, and when one last found nobody
     * asking. Anybody can send such a report, so it only ever holds back PHP's own recording.
     */
    const SEEN = 'prosper202_oa_banner_seen';
    const SEEN_SECONDS = 30 * 86400;
    const LOOK_AGAIN_SECONDS = 7 * 86400;
    const TAGGED = array('OneTrust', 'Cookiebot', 'CookieYes', 'Termly', 'iubenda', 'CookieScript', 'CookieFirst', 'Google consent mode', 'IAB consent');

    /**
     * Whether what this browser came by may be used: for its order, or to know its customer again. A click already
     * recorded was recorded rightly, and a no since then would have removed it.
     */
    public static function allowed(): bool
    {
        $state = self::state();
        return $state === 'allowed' || $state === 'unknown' && (Visitor::saidYes() || self::isOnlyADoubt() && Visitor::wasRecorded());
    }

    /**
     * Whether PHP may store a new click by itself. Having been recorded before is not enough: a banner may have been
     * added since. What PHP may not, the script decides in the browser.
     */
    public static function mayRecord(): bool
    {
        $state = self::state();
        return $state === 'allowed' || $state === 'unknown' && Visitor::saidYes();
    }

    /** Whether PHP itself sees nobody asking, and is unsure only because of what other browsers found or none has looked. */
    public static function isOnlyADoubt(): bool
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
        return $mode === 'auto' && ($answer === 'implied' || $answer === '' && self::foundNone()) ? 'allowed' : 'unknown';
    }

    /** True only when a banner's own yes was read, here or by the script. */
    public static function answered(): bool
    {
        $answer = self::answer();
        return $answer === 'yes' || $answer !== 'no' && Visitor::saidYes();
    }

    /** The browser asks that data about it not be sold or shared. */
    public static function gpc(): bool
    {
        return isset($_SERVER['HTTP_SEC_GPC']) && $_SERVER['HTTP_SEC_GPC'] === '1';
    }

    /** The consent banner in use on this store, or ''. */
    public static function banner(): string
    {
        return self::plugin() ?: self::sighting();
    }

    /** The banner plugin switched on here, or ''. */
    public static function plugin(): string
    {
        foreach (self::PLUGINS as $sign => $name) {
            if (defined($sign) || class_exists($sign, false)) {
                return $name;
            }
        }
        return '';
    }

    /**
     * The cookies worth reading on this store: of the banner plugin in use, or of every banner that comes without a
     * plugin. An answer once given to a banner that is gone says nothing today.
     *
     * @return array<int, string[]>
     */
    public static function patterns(): array
    {
        $plugin = self::plugin();
        return array_values(array_intersect_key(self::COOKIES, array_flip($plugin !== '' ? array($plugin) : array_merge(self::TAGGED, array('Cookie Consent')))));
    }

    /** The banner a browser found here in the last month, or ''. */
    public static function sighting(): string
    {
        $seen = self::seen();
        return $seen['at'] > time() - self::SEEN_SECONDS ? $seen['banner'] : '';
    }

    /** Whether a browser looked in the last month and found nobody asking. Any sighting of a banner outweighs it. */
    public static function foundNone(): bool
    {
        return self::sighting() === '' && self::seen()['none'] > time() - self::SEEN_SECONDS;
    }

    /** Whether it is time for a browser to say what it finds. */
    public static function isLookDue(): bool
    {
        $seen = self::seen();
        return self::plugin() === '' && Settings::get('consent') !== 'not_needed' && max($seen['at'], $seen['none']) < time() - self::LOOK_AGAIN_SECONDS;
    }

    /** @param string $banner what a browser found: a name, or '' when nobody asks. Written at most once a day each. */
    public static function looked(string $banner): void
    {
        $seen = self::seen();
        $when = $banner === '' ? 'none' : 'at';
        if ($seen[$when] > time() - DAY_IN_SECONDS || $banner !== '' && !in_array($banner, self::TAGGED, true)) {
            return;
        }
        update_option(self::SEEN, array_merge($seen, array($when => time()), $banner === '' ? array() : array('banner' => $banner)), true);
    }

    /** @return array{banner: string, at: int, none: int} */
    private static function seen(): array
    {
        $seen = get_option(self::SEEN);
        $seen = is_array($seen) ? $seen : array();
        $banner = $seen['banner'] ?? '';
        return array('banner' => in_array($banner, self::TAGGED, true) ? $banner : '', 'at' => (int) ($seen['at'] ?? 0), 'none' => (int) ($seen['none'] ?? 0));
    }

    /** @return string 'yes', 'no', 'implied' (allowed until refused), 'waiting', or '' when PHP sees nobody asking */
    private static function answer(): string
    {
        $said = apply_filters('prosper202_oa_consent', null);
        if (is_bool($said)) {
            return $said ? 'yes' : 'no';
        }
        $cookies = '';
        foreach (array_keys($_COOKIE) as $name) {
            $cookies .= '; ' . $name . '=' . Visitor::cookie((string) $name);
        }
        $answer = self::readCookies($cookies . ';', self::patterns());
        if ($answer !== '') {
            return $answer;
        }
        if (self::plugin() !== '') {
            return 'waiting';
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
     * @param string $cookies every cookie as "; name=value"
     * @param array<int, string[]> $patterns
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
