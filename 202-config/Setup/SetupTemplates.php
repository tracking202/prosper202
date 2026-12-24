<?php

declare(strict_types=1);

namespace Prosper202\Setup;

use Prosper202\Links\TrackingLinkLint;

/**
 * What a new campaign needs from its two sides, as the platforms' own help
 * pages give it: a traffic source's tokens for the tracking link, and a
 * network's parameter for the click id and macros for its postback. A
 * campaign takes one of each.
 *
 * GET /setup/templates lists them, POST /campaigns/setup fills in from them,
 * and TrackingLinkLint reads the tokens here of the platforms it has no list
 * for. The name of a platform it does have is its own.
 *
 * `docs` is the page an entry was read on and `docs_date` that page's own
 * date, null when it shows none. A value the page does not give is null and
 * the notes say where to get it: nothing here is inferred from another
 * network. No source has a cost token: Taboola's {cpc} is encrypted, and the
 * others' pages give none for links.
 */
final class SetupTemplates
{
    /** A source TrackingLinkLint::PLATFORMS has takes its name and click id from there. */
    private const array SOURCES = [
        'google' => [
            'variables' => [
                ['Campaign ID', 'campaign_id', '{campaignid}'],
                ['Ad group ID', 'adgroup_id', '{adgroupid}'],
                ['Ad ID', 'ad_id', '{creative}'],
                ['Keyword', 't202kw', '{keyword}'],
                ['Match type', 'match_type', '{matchtype}'],
                ['Network', 'network', '{network}'],
                ['Device', 'device', '{device}'],
                ['Placement', 'placement', '{placement}'],
            ],
            'notes' => [
                'Turn on auto-tagging in Google Ads: it adds the click id.',
                'The keyword is blank when the ad matched without one (AI Max, dynamic search ads, Performance Max).',
            ],
            'docs' => 'https://support.google.com/google-ads/answer/6305348',
            'docs_date' => null,
        ],
        'meta' => [
            'variables' => [
                ['Campaign ID', 'campaign_id', '{{campaign.id}}'],
                ['Ad set ID', 'adset_id', '{{adset.id}}'],
                ['Ad ID', 'ad_id', '{{ad.id}}'],
                ['Placement', 'placement', '{{placement}}'],
                ['Site', 'site', '{{site_source_name}}'],
            ],
            'notes' => ['Meta adds the click id, fbclid, itself.'],
            'docs' => 'https://www.facebook.com/business/help/2360940870872492',
            'docs_date' => null,
        ],
        'tiktok' => [
            'variables' => [
                ['Campaign ID', 'campaign_id', '__CAMPAIGN_ID__'],
                ['Ad group ID', 'adgroup_id', '__AID__'],
                ['Creative ID', 'creative_id', '__CID__'],
                ['Placement', 'placement', '__PLACEMENT__'],
            ],
            'notes' => [
                'TikTok adds the click id, ttclid, itself.',
                'An upgraded Smart+ campaign gives the ad\'s id as __ADID_V2__: add a variable for it if you run one.',
            ],
            'docs' => 'https://ads.tiktok.com/resources/help/article/track-offsite-web-events-with-utm-parameters',
            'docs_date' => '2026-02',
        ],
        'taboola' => [
            'name' => 'Taboola',
            'click' => 'tblci',
            'variables' => [
                ['Campaign ID', 'campaign_id', '{campaign_id}'],
                ['Item ID', 'item_id', '{campaign_item_id}'],
                ['Site ID', 'site_id', '{site_id}'],
                ['Site', 'site', '{site}'],
            ],
            'notes' => [
                'Taboola adds the click id, tblci, itself.',
                'Do not use Taboola\'s {cpc} as the click\'s cost: it arrives encrypted. Enter a cost per click instead.',
            ],
            'docs' => 'https://realize.com/help/en/articles/3878091-creating-and-adding-url-parameters-for-tracking',
            'docs_date' => '2026-12-09',
        ],
        'outbrain' => [
            'name' => 'Outbrain',
            'click' => 'ob_click_id',
            'variables' => [
                ['Click ID', 'ob_click_id', '{{ob_click_id}}'],
                ['Campaign ID', 'campaign_id', '{{campaign_id}}'],
                ['Ad ID', 'ad_id', '{{ad_id}}'],
                ['Section ID', 'section_id', '{{section_id}}'],
                ['Section', 'section_name', '{{section_name}}'],
            ],
            'notes' => [
                'The link\'s ob_click_id variable carries the click id.',
                'Outbrain asks for no parameters in the ad\'s own URL. Put the link up to its first & there, and what follows'
                    . ' that & in the campaign\'s Tracking section.',
            ],
            'docs' => 'https://www.outbrain.com/help/advertisers/utm-tracking/',
            'docs_date' => '2025-05-05',
        ],
    ];

    private const array NETWORKS = [
        'clickbank' => [
            'name' => 'ClickBank',
            'click_id_parameter' => 'tid', 'subid' => '{tid}', 'payout' => '{affiliate_earnings}', 'transaction_id' => '{receipt_id}',
            'notes' => [
                'Choose the Initial Purchase and Upsell Purchase events, and leave Order form impression off: it would count as a sale.',
                'The payout is in US dollars.',
                'Refunds are not among these events: ClickBank\'s Instant Notification Service sends those.',
            ],
            'docs' => 'https://support.clickbank.com/en/articles/10535373-postback-pixels-integration-guide',
            'docs_date' => '2026-08-13',
        ],
        'everflow' => [
            'name' => 'Everflow',
            'click_id_parameter' => 'sub1', 'subid' => '{sub1}', 'payout' => '{payout_amount}', 'transaction_id' => '{transaction_id}',
            'notes' => [
                'For the networks that run on Everflow. Its page for partners writes the payout as {payout}: use that if {payout_amount} arrives unfilled.',
                'The transaction id is the click\'s at Everflow, so a second event of the same click counts as the first one again.',
            ],
            'docs' => 'https://helpdesk.everflow.io/customer/your-guide-to-parameters-macros',
            'docs_date' => '2026-12-11',
        ],
        'affise' => [
            'name' => 'Affise',
            'click_id_parameter' => null, 'subid' => '{sub1}', 'payout' => '{sum}', 'transaction_id' => '{transactionid}',
            'notes' => [
                'For the networks that run on Affise. Its page does not name the link parameter that comes back as {sub1}:'
                    . ' take it from your network, and put [[subid]] there in the offer URL.',
                'Set the postback to approved conversions only: otherwise declined ones are sent and counted too.',
            ],
            'docs' => 'https://help-center.affise.com/en/articles/6483741-affiliate-postback-url-macros',
            'docs_date' => '2024-09-26',
        ],
        'cake' => [
            'name' => 'CAKE',
            'click_id_parameter' => 's2', 'subid' => '#s2#', 'payout' => '#price#', 'transaction_id' => '#leadid#',
            'notes' => [
                'For the networks that run on CAKE.',
                'The page that gives #price# is from 2015 and does not say whose price it is: compare the first conversion\'s amount with your payout.',
            ],
            'docs' => 'https://support.getcake.com/support/solutions/articles/5000546096-how-affiliates-can-use-tokens-to-send-dynamic-values-in-pixels',
            'docs_date' => '2020-12-15',
        ],
        'crakrevenue' => [
            'name' => 'CrakRevenue',
            'click_id_parameter' => 'aff_sub', 'subid' => '{aff_sub}', 'payout' => '{payout}', 'transaction_id' => '{transaction_id}',
            'notes' => ['The network\'s page is from 2018: send a test conversion before you buy traffic.'],
            'docs' => 'https://support.crakrevenue.com/knowledge-base/setting-postback/',
            'docs_date' => '2018-03-26',
        ],
        'clickdealer' => [
            'name' => 'ClickDealer',
            'click_id_parameter' => 's2', 'subid' => '#s2#', 'payout' => '#price#', 'transaction_id' => '#leadid#',
            'notes' => ['The network\'s page is from 2019: send a test conversion before you buy traffic.'],
            'docs' => 'https://blog.clickdealer.com/clickdealer-platform-feature-breakdown-global-postbacks/',
            'docs_date' => '2019-02-26',
        ],
        'mylead' => [
            'name' => 'MyLead',
            'click_id_parameter' => 'ml_sub1', 'subid' => '[ml_sub1]', 'payout' => '[payout_decimal]', 'transaction_id' => '[transaction_id]',
            'notes' => ['Keep [payout_decimal]: MyLead\'s [payout] is in pennies and would record 100 times the amount.'],
            'docs' => 'https://mylead.global/en/blog/using-postback-in-affiliate-marketing',
            'docs_date' => '2026-03-09',
        ],
        'cpalead' => [
            'name' => 'CPAlead',
            'click_id_parameter' => 'subid', 'subid' => '{subid}', 'payout' => '{payout}', 'transaction_id' => '{lead_id}',
            'notes' => ['The network\'s page is about its offerwall. For its other offers, check these macros with CPAlead first.'],
            'docs' => 'https://www.cpalead.com/blog/tutorials/how-to-setup-postback-for-cpalead-offerwall',
            'docs_date' => '2024-09-20',
        ],
        'adcombo' => [
            'name' => 'AdCombo',
            'click_id_parameter' => 'clickid', 'subid' => '{clickid}', 'payout' => '{revenue}', 'transaction_id' => '{trans_id}',
            'notes' => [
                'AdCombo has a separate postback field for each status. Put this URL in the one you are paid for, not in lead, hold or reject.',
                'The network\'s page is from 2021: send a test conversion before you buy traffic.',
            ],
            'docs' => 'https://blog.adcombo.com/cai-dat-postback-trong-phan-offer-hoac-my-campaings/',
            'docs_date' => '2021-06-11',
        ],
    ];

    private function __construct()
    {
    }

    /**
     * The traffic sources by key.
     *
     * @return array<string, array{name: string, click_id: string,
     *     variables: list<array{name: string, parameter: string, placeholder: string}>,
     *     notes: list<string>, docs: string, docs_date: ?string}>
     */
    public static function sources(): array
    {
        $sources = [];
        foreach (self::SOURCES as $key => $source) {
            $platform = TrackingLinkLint::PLATFORMS[$key] ?? $source;
            $sources[$key] = [
                'name' => $platform['name'],
                'click_id' => $platform['click'],
                'variables' => array_map(
                    static fn (array $v): array => ['name' => $v[0], 'parameter' => $v[1], 'placeholder' => $v[2]],
                    $source['variables']
                ),
                'notes' => $source['notes'],
                'docs' => $source['docs'],
                'docs_date' => $source['docs_date'],
            ];
        }

        return $sources;
    }

    /**
     * The networks by key. `click_id_parameter` is the offer URL's parameter
     * that takes [[subid]], null where the network's page does not say.
     *
     * @return array<string, array{name: string, click_id_parameter: ?string, subid: string, payout: string,
     *     transaction_id: string, notes: list<string>, docs: string, docs_date: ?string}>
     */
    public static function networks(): array
    {
        return self::NETWORKS;
    }

    /**
     * The postback URL to give the network, on $root as PostbackCode takes it.
     *
     * @param string $token the account's postback token, or '' to leave it out
     */
    public static function postbackUrl(string $network, string $root, string $token): string
    {
        $macros = self::NETWORKS[$network];

        return PostbackCode::postbackUrl($root, $macros['payout'], $macros['subid'], $token, $macros['transaction_id']);
    }

    /** The key of the source here, other than TrackingLinkLint's own platforms, that fills $macro, or null. */
    public static function sourceFilling(string $macro): ?string
    {
        foreach (array_diff_key(self::SOURCES, TrackingLinkLint::PLATFORMS) as $key => $source) {
            if (in_array($macro, array_column($source['variables'], 2), true)) {
                return $key;
            }
        }

        return null;
    }
}
