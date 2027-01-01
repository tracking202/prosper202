<?php

declare(strict_types=1);

namespace Prosper202\Privacy;

use Prosper202\Install\HeldFeatures;

/**
 * Everything this install, and the browser of someone signed in to it, sends
 * to another server: what, to whom, when, and where it is switched. Account ›
 * What is sent renders it (202-account/disclosure.php).
 *
 * OutboundFlowsAreDisclosedTest ties every place in the code that makes a
 * request, and every outside address a page loads, to an entry here, so a new
 * one is refused until it is described. The words are what the operator is
 * told: change them with the code that sends.
 */
final class OutboundFlows
{
    /** Sent without being asked for; no switch. */
    public const ALWAYS = 'always';
    /** Sent until switched off. */
    public const UNTIL_OFF = 'until_off';
    /** Nothing until someone switches it on or saves its key. */
    public const WHEN_ON = 'when_on';
    /** Sent by the act of using it. */
    public const IN_USE = 'in_use';

    /** group => its heading and one line, in the order the page shows them */
    public const GROUPS = [
        self::WHEN_ON => ['Only when you switch it on', 'Nothing is sent until you turn these on or save their key.'],
        self::UNTIL_OFF => ['Until you switch it off', 'On by default, with a switch.'],
        self::IN_USE => ['Only when you use it', 'Sent by opening the page or pressing the button.'],
        self::ALWAYS => ['Always', 'Part of how Prosper202 runs. There is no switch.'],
    ];

    private const TRACKING202 = 'Tracking202 (my.prosper202.com)';

    /**
     * key => title, to, sends, when, group; switch: [label, page]; visitor:
     * for a flow that carries something about a visitor, what holds it back.
     *
     * @var array<string, array{title: string, to: string, sends: string, when: string, group: string, switch?: array{string, string}, visitor?: string}>
     */
    private const FLOWS = [
        // Only when switched on.
        'usage' => [
            'title' => 'Usage data',
            'to' => self::TRACKING202,
            'sends' => 'How you use Prosper202, including campaign names, revenue and 30-day traffic totals. Listed in full at the end of this page.',
            'when' => 'Hourly.',
            'group' => self::WHEN_ON,
            'switch' => ['Personal Settings › Data & communication', '202-account/account.php#data-consent'],
        ],
        'host_survey' => [
            'title' => 'Hosting details',
            'to' => self::TRACKING202,
            'sends' => 'What this server runs: control panel, whether it is in a container, PHP version and database version, without anything that names this install.',
            'when' => 'Once, after an administrator says yes in the installer or in Settings.',
            'group' => self::WHEN_ON,
            'switch' => ['Settings › Hosting details', '202-account/administration.php#host-survey'],
        ],
        'benchmarks' => [
            'title' => 'Shared benchmarks',
            'to' => self::TRACKING202,
            'sends' => 'Rounded figures for the tools you choose, shown to you before they go, with your customer API key.'
                . ' Withdrawing also deletes what was contributed.',
            'when' => 'Every half year, and when you open the page to compare.',
            'group' => self::WHEN_ON,
            'switch' => ['Shared Benchmarks', '202-account/benchmarks.php'],
        ],
        'maxx' => [
            'title' => 'Landing page optimizer (Maxx)',
            'to' => self::TRACKING202,
            'sends' => 'To pair: your customer API key, this install\'s id and address. Then the names and ids of your traffic sources,'
                . ' campaigns and landing pages; each conversion with its click id, transaction id, campaign, amount and times, without the visitor\'s address;'
                . ' and customer, revenue and subscription changes by customer number, without a name or an email.',
            'when' => 'Nightly, after a change to those names, and with each conversion.',
            'group' => self::WHEN_ON,
            'switch' => ['3rd Party API Integrations', '202-account/api-integrations.php#lpo'],
            'visitor' => 'Checked again just before each send: a conversion or an engagement event of a visitor who refused consent is not sent.',
        ],
        'ad_platforms' => [
            'title' => 'Conversions to ad platforms',
            'to' => 'Google, Meta, TikTok, LinkedIn, OpenAI or Google Analytics, whichever you connect',
            'sends' => 'The conversion\'s time, amount and id with the platform\'s own click id. Where the destination\'s settings say so,'
                . ' the visitor\'s address and browser, and a hashed email, phone number or customer id.',
            'when' => 'With each conversion.',
            'group' => self::WHEN_ON,
            'switch' => ['Destinations', 'tracking202/setup/destinations.php'],
            'visitor' => 'Checked again just before each send: nothing goes for a visitor who refused consent.',
        ],
        'traffic_source_postbacks' => [
            'title' => 'Traffic source postbacks and pixels',
            'to' => 'The addresses you enter',
            'sends' => 'What the URL you enter names: the source\'s click id, the payout, and any other token you put in it.',
            'when' => 'With each conversion.',
            'group' => self::WHEN_ON,
            'switch' => ['Traffic Sources', 'tracking202/setup/ppc_accounts.php'],
            'visitor' => 'Checked again just before each send: nothing goes for a visitor who refused consent, except to take back a value already sent.',
        ],
        'landing_page_pixels' => [
            'title' => 'Pixels on your landing pages',
            'to' => 'Meta or OpenAI, whichever you switch on',
            'sends' => 'The visitor\'s browser loads the platform\'s script, which sees its address, may set its own cookies, and is told of the page\'s events.',
            'when' => 'When someone opens the page.',
            'group' => self::WHEN_ON,
            'switch' => ['Landing Pages', 'tracking202/setup/landing_pages.php'],
            'visitor' => 'Not loaded once the visitor refused consent, or where your privacy settings hold it back.',
        ],
        'google_ads' => [
            'title' => 'Google Ads account',
            'to' => 'Google',
            'sends' => 'Your Google sign-in, to list accounts and conversion actions, and the country bids you approve.',
            'when' => 'When you press its buttons.',
            'group' => self::WHEN_ON,
            'switch' => ['Destinations', 'tracking202/setup/destinations.php'],
        ],
        'webhooks' => [
            'title' => 'Your webhooks',
            'to' => 'The addresses you enter',
            'sends' => 'The events you subscribe to: conversions, customers, subscriptions, alerts, or a finished attribution export.'
                . ' A test sends an event that names nobody.',
            'when' => 'As each happens, and when you press Test.',
            'group' => self::WHEN_ON,
            'switch' => ['Customer LTV › Settings', 'tracking202/analyze/ltv.php'],
            'visitor' => 'It is your own system, so a conversion still goes when its visitor refused consent, marked consent_withheld.',
        ],
        'extensions' => [
            'title' => 'Extensions',
            'to' => 'The service of each extension you install',
            'sends' => 'The events you allowed it when you installed it, as your webhooks send them; when you update or remove it, its id,'
                . ' its versions and this install\'s id for it; and an empty request to see that it is running.',
            'when' => 'As each happens, and hourly for the check, while the extension is active.',
            'group' => self::WHEN_ON,
            'switch' => ['Extensions', '202-account/extensions.php'],
            'visitor' => 'It gets what a webhook gets, so a conversion still goes when its visitor refused consent, marked consent_withheld.',
        ],
        'backups' => [
            'title' => 'Database backups',
            'to' => 'The S3-compatible storage you enter',
            'sends' => 'The whole database, encrypted on this server with a key that is never sent, and your storage access key\'s signature.',
            'when' => 'Daily, before a 1-click upgrade, and when you press the button.',
            'group' => self::WHEN_ON,
            'switch' => ['Settings › Backups', '202-account/administration.php#backups'],
            'visitor' => 'A refusal does not stop it: it is your own copy of your own database, readable only with your backup key.',
        ],
        'slack' => [
            'title' => 'Slack notices',
            'to' => 'Your Slack webhook',
            'sends' => 'Setup and settings changes and who made them, failed sign-ins with the address they came from, and alerts.',
            'when' => 'As each happens, and when you press Test.',
            'group' => self::WHEN_ON,
            'switch' => ['3rd Party API Integrations', '202-account/api-integrations.php'],
        ],
        'telegram' => [
            'title' => 'Telegram notices',
            'to' => 'Telegram (api.telegram.org)',
            'sends' => 'Your bot\'s token and the chat\'s ID, setup and settings changes and who made them, failed'
                . ' sign-ins with the address they came from, and alerts.',
            'when' => 'As each happens; when you connect a bot, which also asks which chats it has heard from;'
                . ' and when you press Test.',
            'group' => self::WHEN_ON,
            'switch' => ['3rd Party API Integrations', '202-account/api-integrations.php#telegram'],
        ],
        'alert_email' => [
            'title' => 'Alert emails',
            'to' => 'Your email address, through this server\'s own mail',
            'sends' => 'The alert: the campaign and what changed.',
            'when' => 'When an alert you set fires.',
            'group' => self::WHEN_ON,
            'switch' => ['Personal Settings › Money-loss alerts', '202-account/account.php#money-loss-alerts'],
        ],
        'ipqs' => [
            'title' => 'IPQualityScore fraud checks',
            'to' => 'ipqualityscore.com',
            'sends' => 'The address of a click placed outside Europe. A redirector\'s fraud rule also sends the browser name and language.'
                . ' A test sends 8.8.8.8, no visitor\'s address.',
            'when' => 'After a click, or during it where a redirector rule asks; and when you press Test.',
            'group' => self::WHEN_ON,
            'switch' => ['3rd Party API Integrations', '202-account/api-integrations.php'],
            'visitor' => 'Never for a visitor in Europe or one that cannot be placed. A refusal elsewhere does not stop it: it is a fraud check.',
        ],
        'openai_ads' => [
            'title' => 'ChatGPT Ads account',
            'to' => 'OpenAI (api.ads.openai.com)',
            'sends' => 'Your ads API key, to read spend and set up tracking templates.',
            'when' => 'Hourly, and when you press its buttons.',
            'group' => self::WHEN_ON,
            'switch' => ['Traffic Sources › ChatGPT Ads', 'tracking202/setup/ppc_accounts.php'],
        ],
        'geoip' => [
            'title' => 'GeoIP database download',
            'to' => 'MaxMind',
            'sends' => 'Your MaxMind account id and licence key. Visitors are looked up on this server.',
            'when' => 'Weekly.',
            'group' => self::WHEN_ON,
            'switch' => ['Settings › GeoIP', '202-account/administration.php#geoip'],
        ],
        'play_integrity' => [
            'title' => 'Google Play Integrity',
            'to' => 'Google',
            'sends' => 'The token an Android app sent with its install, and your Google service account\'s sign-in.',
            'when' => 'With each install, where the app\'s settings ask for it.',
            'group' => self::WHEN_ON,
            'switch' => ['Mobile Apps', 'tracking202/setup/mobile_apps.php'],
            'visitor' => 'The app decides whether to send a token.',
        ],
        'ai_connector' => [
            'title' => 'AI app connections',
            'to' => 'Tracking202 (mcp.prosper202.com)',
            'sends' => 'The connector reads and changes your data with the key you gave it, as the app you connected asks. This install also asks it which'
                . ' watchers run under a key, naming the key by a token made from it.',
            'when' => 'When the app asks, and when you open the page.',
            'group' => self::WHEN_ON,
            'switch' => ['Connect AI', '202-account/connect-ai.php'],
        ],
        'egress_proxy' => [
            'title' => 'Outgoing proxy test',
            'to' => self::TRACKING202 . ', through your proxy',
            'sends' => 'Nothing about you or this install.',
            'when' => 'When you test a proxy.',
            'group' => self::WHEN_ON,
            'switch' => ['Settings › Outgoing proxy', '202-account/administration.php#egress-proxy'],
        ],

        // Until switched off.
        'autocron' => [
            'title' => 'AutoCron',
            'to' => self::TRACKING202,
            'sends' => 'This install\'s address, so the service can call its scheduled jobs.',
            'when' => 'When Prosper202 is installed, and when you switch it on or off. The service then calls this install.',
            'group' => self::UNTIL_OFF,
            'switch' => ['Settings › AutoCron', '202-account/administration.php#autocron'],
        ],
        'offers' => [
            'title' => 'Partner offers on the account home',
            'to' => 'Tracking202 (ads.prosper202.com)',
            'sends' => 'Nothing: this server asks for the offers and Prosper202 draws them. Your browser goes there only if you click one.'
                . ' Which offers you hide, and why, stays on this install.',
            'when' => 'When someone whose ad settings show offers opens the account home, at most once a day.',
            'group' => self::UNTIL_OFF,
            'switch' => ['Personal Settings › Ad settings', '202-account/account.php#profile'],
        ],
        'sign_in_ad' => [
            'title' => 'Ad on the sign-in page',
            'to' => 'Tracking202 (tracking202.com)',
            'sends' => 'Nothing from this install: it comes with the picture behind the page. The browser loads it as an image, so the server'
                . ' sees the browser\'s address, and not which page it is on.',
            'when' => 'When the sign-in page opens.',
            'group' => self::UNTIL_OFF,
            'switch' => ['Settings › Sign-in page ad (Pro)', '202-account/administration.php#sign-in-ad'],
        ],

        // By using it.
        'offer_import' => [
            'title' => 'Offers from affiliate networks',
            'to' => self::TRACKING202,
            'sends' => 'This install\'s id, the network\'s API key you entered, your affiliate id, and your search.',
            'when' => 'When you connect a network or open its offers. Opening the integrations page asks for the list of networks, with this install\'s id.',
            'group' => self::IN_USE,
            'switch' => ['3rd Party API Integrations', '202-account/api-integrations.php#dni'],
        ],
        'vip_perks' => [
            'title' => 'VIP Perks answers',
            'to' => self::TRACKING202,
            'sends' => 'Your answers, with this install\'s id.',
            'when' => 'When you send them.',
            'group' => self::IN_USE,
            'switch' => ['VIP Perks Profile', '202-account/vip-perks.php'],
        ],
        'one_click_upgrade' => [
            'title' => 'One-click upgrade',
            'to' => self::TRACKING202,
            'sends' => 'Nothing about you or this install.',
            'when' => 'When you press Upgrade.',
            'group' => self::IN_USE,
        ],
        'app_store' => [
            'title' => 'App name and icon lookup',
            'to' => 'Apple or Google Play',
            'sends' => 'The app\'s store id.',
            'when' => 'When you register a mobile app.',
            'group' => self::IN_USE,
        ],
        'landing_page_check' => [
            'title' => 'Landing page check',
            'to' => 'Your own landing page',
            'sends' => 'A visit to the page\'s address.',
            'when' => 'When you check a page.',
            'group' => self::IN_USE,
        ],
        'link_check' => [
            'title' => 'Checks of the links you send visitors to',
            'to' => 'The sites of your offers and landing pages',
            'sends' => 'A visit to each landing page, and for an offer a connection with no request in it.'
                . ' If you turn on opening offer links, also a visit to the offer.'
                . ' The address has made-up click values, never a visitor\'s.',
            'when' => 'Hourly, for the links with a click in the last 7 days; an offer is opened once a day,'
                . ' and hourly while it is down.',
            'group' => self::UNTIL_OFF,
            'switch' => ['Personal Settings › Money-loss alerts', '202-account/account.php#money-loss-alerts'],
        ],
        'address_check' => [
            'title' => 'Address check during setup',
            'to' => 'This install\'s own address, wherever it leads',
            'sends' => 'A request for one small file with a random name, which is written for the check and removed after it.',
            'when' => 'When setup checks the server before there is an account, and when you run bin/p202-preflight with an address.',
            'group' => self::IN_USE,
        ],
        'redirector_suggestions' => [
            'title' => 'Redirector suggestions',
            'to' => self::TRACKING202,
            'sends' => 'What you type in the field.',
            'when' => 'As you type a country, city, provider or similar in a rule.',
            'group' => self::IN_USE,
        ],
        'feeds' => [
            'title' => 'TV202, Hot Deals and the App Store',
            'to' => self::TRACKING202 . ', and YouTube for the videos',
            'sends' => 'Nothing about you or this install. Your browser loads the videos, so YouTube sees its address.'
                . ' The hosting list on the install and upgrade pages is read the same way.',
            'when' => 'When you open them.',
            'group' => self::IN_USE,
        ],
        'sync' => [
            'title' => 'Copying to another Prosper202',
            'to' => 'The install you name',
            'sends' => 'Your setup: campaigns, sources, landing pages, tracking links and redirectors, with that install\'s API key.',
            'when' => 'When you run a sync.',
            'group' => self::IN_USE,
        ],
        'referral' => [
            'title' => 'Referral keys, witness and registry',
            'to' => 'A merchant\'s domain, and the witness or registry you name',
            'sends' => 'To a merchant: a request for its published keys. To a witness: the event ledger\'s latest fingerprint, which names no visitor or sale.'
                . ' To a registry: this install\'s domain, to register its public keys, or the referrer id to look up.',
            'when' => 'When a merchant sends a receipt; every few minutes while clicks come in, to a witness you named; when you register or look a referrer up.',
            'group' => self::IN_USE,
        ],
        'password_reset' => [
            'title' => 'Password reset email',
            'to' => 'The user\'s email address, through this server\'s own mail',
            'sends' => 'The reset link.',
            'when' => 'When someone asks for it on the sign-in page.',
            'group' => self::IN_USE,
        ],

        // Always.
        'licence' => [
            'title' => 'Licence check',
            'to' => self::TRACKING202,
            'sends' => 'Your customer API key.',
            'when' => 'When you sign in or save a key, and when the API or command line is used; the answer is remembered between.',
            'group' => self::ALWAYS,
        ],
        'signed_licence' => [
            'title' => 'Signed licence',
            'to' => self::TRACKING202 . ', or the company that hosts this install, when its licence is that company\'s',
            'sends' => 'Your customer API key, this install\'s id, its tracking domain and its version. Without a key, or while a licence is good:'
                . ' nothing about you or this install, a list of current licence documents is fetched. The hosting company is sent the licence this install holds, and no key.',
            'when' => 'By a release that uses signed licences: once a day, hourly while no answer comes, and when you ask on Account › Licence.',
            'group' => self::ALWAYS,
        ],
        'skill_updates' => [
            'title' => 'Signed updates of the AI assistant skills',
            'to' => self::TRACKING202,
            'sends' => 'The name of a skill that takes updates, the version this install serves and this install\'s Prosper202 version. Nothing about you or your data.',
            'when' => 'Once a day from the cron job, and when an admin asks for a check. Not for a skill an admin set to pinned or off (p202 skill updates).',
            'group' => self::ALWAYS,
        ],
        'updates' => [
            'title' => 'Update check and release notes',
            'to' => self::TRACKING202,
            'sends' => 'Nothing about you or this install.',
            'when' => 'When you are signed in, and on the upgrade page.',
            'group' => self::ALWAYS,
        ],
        'survey_status' => [
            'title' => 'VIP Perks status',
            'to' => self::TRACKING202,
            'sends' => 'This install\'s id, to ask whether its VIP Perks profile is filled in.',
            'when' => 'When you sign in.',
            'group' => self::ALWAYS,
        ],
        'support_chat' => [
            'title' => 'Support chat',
            'to' => self::TRACKING202,
            'sends' => 'Your name, email and user id, this install\'s address, id and version, and your customer API key, so the chat can open.'
                . ' What you write in it goes to the chat service.',
            'when' => 'On signed-in pages, once a customer API key is saved.',
            'group' => self::ALWAYS,
        ],
        'exchange_rates' => [
            'title' => 'Exchange rates',
            'to' => self::TRACKING202,
            'sends' => 'Two currencies and an amount, without a key or an id.',
            'when' => 'Daily, and when you save an amount in another currency.',
            'group' => self::ALWAYS,
        ],
        'assistant_ranges' => [
            'title' => 'AI assistants\' address lists',
            'to' => 'openai.com, claude.com, perplexity.ai',
            'sends' => 'Nothing about you or your visitors: their published lists are read, to tell their visits from people\'s.',
            'when' => 'Daily.',
            'group' => self::ALWAYS,
        ],
        'sign_in_picture' => [
            'title' => 'Picture behind the sign-in page',
            'to' => 'Tracking202 and Amazon S3',
            'sends' => 'Nothing from this install: the browser loads the picture, so the server sees its address.',
            'when' => 'When the sign-in, install or upgrade page opens.',
            'group' => self::ALWAYS,
        ],
        'way_back' => [
            'title' => 'Way back from your Tracking202 account',
            'to' => self::TRACKING202,
            'sends' => 'This install\'s address, kept in a cookie in your browser, so links in your account can return here.',
            'when' => 'When you open the account home or the licence key page.',
            'group' => self::ALWAYS,
        ],
        'charts' => [
            'title' => 'Chart library',
            'to' => 'Highcharts (code.highcharts.com)',
            'sends' => 'Nothing from this install: your browser loads the script, so the server sees its address.',
            'when' => 'On pages with a chart.',
            'group' => self::ALWAYS,
        ],
        'name_lookups' => [
            'title' => 'Name lookups',
            'to' => 'Your server\'s own DNS servers',
            'sends' => 'The host names of the addresses above and of the postbacks and webhooks you enter.',
            'when' => 'Before a request to them.',
            'group' => self::ALWAYS,
        ],
    ];

    /** @return array<string, array{title: string, to: string, sends: string, when: string, group: string, switch?: array{string, string}, visitor?: string}> */
    public static function all(): array
    {
        $flows = self::FLOWS;
        if (!HeldFeatures::isOpen(HeldFeatures::SHARED_BENCHMARKS)) {
            unset($flows['benchmarks']);
        }

        return $flows;
    }

    /** @return array<string, array{title: string, to: string, sends: string, when: string, group: string, switch?: array{string, string}, visitor?: string}> */
    public static function of(string $group): array
    {
        return array_filter(self::all(), static fn (array $flow): bool => $flow['group'] === $group);
    }
}
