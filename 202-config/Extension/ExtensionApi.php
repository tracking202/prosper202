<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Api\V3\Auth;
use Prosper202\Ltv\MysqlWebhookRepository;

/**
 * What this core offers extensions: the extension API's version, the UI
 * slots, the permissions an extension may hold and what each event needs.
 * An extension names what it was built for in its manifest; the two are
 * compared at install, and again whenever the core changes.
 */
final class ExtensionApi
{
    /** major.minor. A minor adds; a change an extension could misread takes a new major. */
    public const string VERSION = '1.0';

    public const string CORE_API = 'v3';

    /** Each slot's contract, and the bridge between a slot and its frame. */
    public const int SLOT_VERSION = 1;

    public const string SLOT_NAVIGATION = 'navigation.extensions';
    public const string SLOT_DASHBOARD = 'dashboard.widgets';
    public const string SLOT_CAMPAIGN = 'campaign.sidebar';
    public const string SLOT_REPORTING = 'reporting.tabs';
    public const string SLOT_SETTINGS = 'customer.settings';

    /** slot => the versions of its contract this core renders */
    public const array SLOTS = [
        self::SLOT_NAVIGATION => [self::SLOT_VERSION],
        self::SLOT_DASHBOARD => [self::SLOT_VERSION],
        self::SLOT_CAMPAIGN => [self::SLOT_VERSION],
        self::SLOT_REPORTING => [self::SLOT_VERSION],
        self::SLOT_SETTINGS => [self::SLOT_VERSION],
    ];

    /** Areas an extension may ask for: the installing account's own records and reports. */
    public const array OFFERED_AREAS = [
        'campaigns', 'aff-networks', 'ppc-networks', 'ppc-accounts', 'trackers', 'landing-pages', 'text-ads',
        'forecast-events', 'clicks', 'conversions', 'reports', 'spend-ledger', 'ltv', 'rotators', 'attribution',
        'apps', 'goals', 'events', 'destinations', 'ad-connections', 'maxx', 'learning',
    ];

    /**
     * Areas no extension is granted: they reach past the installing account
     * (users, the install, other installs' records), would let an extension
     * grant itself more (extensions, the limits on agents, applying what it
     * was only allowed to propose), are the record of who did what (audit), or
     * export and delete people (privacy), or sign in the install's name (referral),
     * or are what the person's own pages tell them: how far their setup is, a
     * tracking check, what needs their attention, how each connection is
     * doing and what went out over all of them (setup, dashboard,
     * integrations, deliveries).
     * An area in neither list is refused too (ManifestTest).
     */
    public const array REFUSED_AREAS = [
        'users', 'system', 'sync', 'agent-guard', 'staged-changes', 'extensions', 'audit', 'privacy', 'referral', 'setup', 'dashboard',
        'integrations', 'deliveries',
    ];

    /**
     * Always in an extension key's scope, and satisfied by no route's check:
     * a key granted nothing must not read as one stored without a scope,
     * which has full access.
     */
    public const string SELF_SCOPE = 'extension:self';

    /** The permission an event needs: it carries the records that scope reads. */
    public const array EVENT_SCOPES = [
        'customer.updated' => 'ltv:read',
        'revenue.recorded' => 'ltv:read',
        'subscription.changed' => 'ltv:read',
        'engagement.recorded' => 'ltv:read',
        'conversion.recorded' => 'conversions:read',
        'alert.conversions_stopped' => 'reports:read',
        'alert.spend_without_conversions' => 'reports:read',
        'alert.postback_refusals_spiked' => 'reports:read',
        'alert.click_ids_missing' => 'reports:read',
        'alert.link_down' => 'reports:read',
        'alert.link_changed' => 'reports:read',
        'alert.test' => 'reports:read',
    ];

    /** The version of every event's data (StandardWebhook::versionedType()). */
    public const int EVENT_VERSION = 1;

    public const int DEFAULT_REQUESTS_PER_MINUTE = 60;
    public const int MAX_REQUESTS_PER_MINUTE = 600;

    private function __construct()
    {
    }

    /** Why a permission may not be asked for, or null: `<area>:read|write|stage` of an area not refused. */
    public static function permissionProblem(string $permission): ?string
    {
        if (preg_match('/^([a-z-]+):(read|write|stage)$/D', $permission, $m) !== 1 || !Auth::isValidScopeToken($permission)) {
            return 'is not an API scope of one area, such as reports:read, campaigns:stage or conversions:write';
        }
        if (!in_array($m[1], self::OFFERED_AREAS, true)) {
            return 'is not given to extensions: ' . $m[1] . ' reaches past the account, or past what the extension was granted';
        }

        return null;
    }

    /**
     * The event a manifest names, `conversion.recorded` or
     * `conversion.recorded.v1`, as the outbound queue names it, or null when
     * this install does not send it at that version.
     */
    public static function eventName(string $named): ?string
    {
        $suffix = '.v' . self::EVENT_VERSION;
        $event = str_ends_with($named, $suffix) ? substr($named, 0, -strlen($suffix)) : $named;

        return in_array($event, MysqlWebhookRepository::KNOWN_EVENTS, true) && isset(self::EVENT_SCOPES[$event]) ? $event : null;
    }
}
