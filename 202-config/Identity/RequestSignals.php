<?php

declare(strict_types=1);

namespace Prosper202\Identity;

/**
 * The identity signals a tracking request carries, read strictly.
 *
 * Browser ids are 128-bit random values the tracker minted itself, so a
 * value that is not exactly 32 lowercase hex characters did not come from
 * us and is ignored (not "fixed"). A customer id is a signal only when its
 * cust_sig verifies against the account's linking key; an unsigned cust
 * keeps its LTV role and links nothing.
 */
final class RequestSignals
{
    public const VISITOR_COOKIE = 'p202vid';
    public const OPT_OUT_COOKIE = 'p202optout';
    public const LANDING_PAGE_PARAM = 'p202lpid';
    public const CONSENT_PARAM = 'p202_consent';

    private function __construct()
    {
    }

    /**
     * Whether this request may carry browser signals at all. One switch
     * suppresses every one of them: `p202_consent=0` on the URL, or a
     * campaign that has identity capture turned off. The journey is then one
     * touch.
     *
     * Absent, the parameter gives consent; present, only `1` does. A refusal
     * spelled `false`, `off`, `00` or as a list read as consent when only
     * `0` refused, and an unreadable privacy switch must not resolve to
     * capturing (CLAUDE.md #11, as campaignAllows() reads its setting).
     *
     * @param array<string, mixed> $get
     */
    public static function consentGiven(array $get, bool $campaignAllows = true): bool
    {
        if (!$campaignAllows) {
            return false;
        }
        if (!array_key_exists(self::CONSENT_PARAM, $get)) {
            return true;
        }
        $value = $get[self::CONSENT_PARAM];

        return is_string($value) && trim($value) === '1';
    }

    /**
     * Whether the visitor said yes: the parameter is present and reads as
     * consentGiven() reads it. A visitor the privacy setting holds back
     * (trackingEnabled() false) has to say yes before a browser id of theirs
     * is linked; having said nothing is not consent (EDPB 2/2023), and not
     * a refusal either, so nothing is stored as refused.
     *
     * @param array<string, mixed> $get
     */
    public static function consentSaidYes(array $get): bool
    {
        return array_key_exists(self::CONSENT_PARAM, $get) && self::consentGiven($get);
    }

    /**
     * Whether the browser sent Global Privacy Control (`Sec-GPC: 1`): the
     * visitor's opt-out of the sale and sharing of their data, honoured as a
     * refusal under every privacy setting.
     *
     * @param array<string, mixed> $server
     */
    public static function globalPrivacyControl(array $server): bool
    {
        $value = $server['HTTP_SEC_GPC'] ?? null;

        return is_string($value) && trim($value) === '1';
    }

    /**
     * Whether this browser opted out on the tracking domain's privacy page
     * (tracking202/static/privacy.php): a refusal under every privacy
     * setting, as Global Privacy Control is.
     *
     * @param array<string, mixed> $server
     */
    public static function optedOut(array $server): bool
    {
        $cookies = $server['HTTP_COOKIE'] ?? null;

        return is_string($cookies) && preg_match('/(?:^|;)\s*' . self::OPT_OUT_COOKIE . '=1\s*(?:;|$)/', $cookies) === 1;
    }

    /**
     * Whether the browser refuses for every link and page: Global Privacy
     * Control, or the opt-out it was given.
     *
     * @param array<string, mixed> $server
     */
    public static function browserRefuses(array $server): bool
    {
        return self::globalPrivacyControl($server) || self::optedOut($server);
    }

    /** The opt-out holds no id. SameSite=None where it can, so a page on another site's request brings it too. */
    public static function setOptOut(bool $secure): void
    {
        setcookie(self::OPT_OUT_COOKIE, '1', [
            'expires' => time() + VisitorCookieLifetime::MAX_DAYS * 86400,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $secure ? 'None' : 'Lax',
        ]);
    }

    public static function clearOptOut(bool $secure): void
    {
        setcookie(self::OPT_OUT_COOKIE, '', [
            'expires' => 1,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $secure ? 'None' : 'Lax',
        ]);
    }

    /**
     * The request's parameters as the consent readers take them: with
     * Global Privacy Control sent, or this browser opted out, a refusal
     * (p202_consent=0) whatever the request names, so it also wins over a yes.
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    public static function withGlobalPrivacyControl(array $get, array $server): array
    {
        if (self::browserRefuses($server)) {
            $get[self::CONSENT_PARAM] = '0';
        }

        return $get;
    }

    /**
     * A campaign's identity_signals setting as a tracker query returns it.
     * No campaign (a tracker or rotator rule that points at a bare URL)
     * leaves capture on; a campaign turns it off with 0. Anything else
     * stored there is not a setting this code wrote, and is read as off:
     * an unreadable privacy switch must not resolve to capturing
     * (CLAUDE.md #11).
     */
    public static function campaignAllows(mixed $stored): bool
    {
        if ($stored === null) {
            return true;
        }
        $value = is_int($stored) ? (string) $stored : $stored;

        return $value === '1';
    }

    /**
     * An advanced landing page's capture, which its tracker's campaign
     * decides ($row from ClickPathReads::landingPageCapture()). No tracker
     * named, or a tracker that names no campaign, is no campaign: capture
     * stays on. A tracker named but not among the page's account's (a stale
     * or malformed id, another account's), or one whose campaign is not the
     * account's, is a setting that cannot be read: off (CLAUDE.md #11).
     *
     * @param array<string, mixed> $row
     */
    public static function trackerAllows(bool $trackerNamed, array $row): bool
    {
        if (!$trackerNamed) {
            return self::campaignAllows(null);
        }
        if (($row['tracker_found'] ?? null) === null) {
            return false;
        }
        $named = $row['tracker_campaign_named'] ?? null;
        if ($named === null || (string) $named === '0') {
            return self::campaignAllows(null);
        }
        if (($row['tracker_campaign'] ?? null) === null) {
            return false;
        }

        return self::campaignAllows($row['tracker_setting'] ?? null);
    }

    /**
     * A click's capture from the tracker row its script read
     * (ClickPathReads::tracker(), accountTracker()): a tracker that names no
     * campaign leaves capture on; one whose campaign the account-tied join
     * did not find (another account's) is a setting that cannot be read, so
     * capture is off, as trackerAllows() decides for a landing page.
     *
     * @param array<string, mixed> $row
     */
    public static function trackerRowAllows(array $row): bool
    {
        // A row from a read that does not say which campaign the tracker
        // names cannot tell "none" from "not the account's": off.
        if (!array_key_exists('tracker_campaign_named', $row)) {
            return false;
        }
        $named = $row['tracker_campaign_named'];
        if ($named === null || (string) $named === '0') {
            return self::campaignAllows(null);
        }
        if ((string) ($row['aff_campaign_id'] ?? '0') === '0') {
            return false;
        }

        return self::campaignAllows($row['identity_signals'] ?? null);
    }

    /** @param array<string, mixed> $cookies */
    public static function visitorCookie(array $cookies): ?string
    {
        return self::browserId($cookies[self::VISITOR_COOKIE] ?? null);
    }

    /** @param array<string, mixed> $get */
    public static function landingPageId(array $get): ?string
    {
        return self::browserId($get[self::LANDING_PAGE_PARAM] ?? null);
    }

    /**
     * Whether the request refuses: by the browser (browserRefuses()), or by a
     * p202_consent other than 1 in any of $parameters (its query, its body).
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> ...$parameters
     */
    public static function refused(array $server, array ...$parameters): bool
    {
        if (self::browserRefuses($server)) {
            return true;
        }
        foreach ($parameters as $sent) {
            if (!self::consentGiven($sent)) {
                return true;
            }
        }

        return false;
    }

    public static function mintVisitorId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Set the tracking-domain visitor cookie: HttpOnly (no page script needs
     * it), SameSite=Lax (sent on the top-level navigations redirects are),
     * Secure when the request came over HTTPS.
     */
    public static function setVisitorCookie(#[\SensitiveParameter] string $visitorId, bool $secure, int $days): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::VISITOR_COOKIE, $visitorId, [
            'expires' => time() + $days * 86400,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** Take the visitor cookie back, with the attributes it was set with. */
    public static function expireVisitorCookie(bool $secure): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::VISITOR_COOKIE, '', [
            'expires' => 1,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * The customer signal, when the request carries a customer id AND the
     * operator's signature of it.
     *
     * @param array<string, mixed> $get
     */
    public static function signedCustomer(array $get, string $linkKeyHex): ?IdentitySignal
    {
        $id = null;
        foreach (['cust', 'customer_ref'] as $key) {
            if (isset($get[$key]) && is_string($get[$key]) && trim($get[$key]) !== '') {
                $id = $get[$key];
                break;
            }
        }
        $sig = $get['cust_sig'] ?? null;
        if ($id === null || !is_string($sig)) {
            return null;
        }
        $type = null;
        foreach (['cust_type', 'customer_ref_type'] as $key) {
            if (isset($get[$key]) && is_string($get[$key])) {
                $type = $get[$key];
                break;
            }
        }
        $canonical = CustomerId::canonical($id, $type);

        return $canonical !== null && CustomerId::verify($linkKeyHex, $canonical, $sig)
            ? new IdentitySignal(SignalType::CUSTOMER, $canonical)
            : null;
    }

    /**
     * The p202vid cookie's Secure flag: p202_request_is_https(), the answer
     * every other cookie takes, which believes a forwarded scheme only from
     * a proxy listed in P202_TRUSTED_PROXIES.
     *
     * @param array<string, mixed> $server
     */
    public static function requestIsHttps(array $server, ?\Prosper202\Http\TrustedProxies $trusted = null): bool
    {
        require_once dirname(__DIR__) . '/request-https.php';

        return p202_request_is_https($server, $trusted);
    }

    private static function browserId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f]{32}$/D', $value) === 1 ? $value : null;
    }
}
