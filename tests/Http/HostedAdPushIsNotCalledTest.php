<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * Nothing in the install calls the hosted RevContent and Facebook Ads push,
 * which Tracking202 is retiring: the Facebook endpoints called Graph API
 * v2.7, which Facebook retired, and RevContent push is no longer offered.
 * The four helpers in functions-tracking202.php had no caller in 1.9.77
 * to 1.9.79 or since, and a new one would only ever reach a retired
 * endpoint.
 *
 * 1.9.82 dropped the RevContent credentials (202_users_pref's
 * revcontent_user_id and revcontent_user_secret). The other columns and
 * tables those features wrote (202_users_pref.facebook_ads_linked,
 * 202_ad_network_feeds' revcontent_boost_id and facebook_ad_set_id,
 * 202_ad_feed_revcontent_tokens, 202_ad_feed_facebook_tokens) stay until an
 * upgrade step drops them.
 *
 * Read as text, in any case, comments and strings included. Not seen: a name
 * assembled from pieces at run time.
 */
final class HostedAdPushIsNotCalledTest extends TestCase
{
    /** The endpoints and the helpers that called them; no other code uses these names. */
    private const NAMES = [
        'premium-p202/validate-revcontent-credentials',
        'premium-p202/push-revcontent',
        'premium-p202/facebook-ads/',
        'validateRevContentCredentials',
        'pushToRevContent',
        'pushToFacebook',
        'getFacebookCampaignsAndAdSets',
    ];

    public function testNoSourceNamesTheAdPushServiceOrItsHelpers(): void
    {
        $files = SourceScan::phpFiles();
        self::assertArrayHasKey('202-config/functions-tracking202.php', $files, 'the scan read the tree');

        $found = [];
        foreach ($files as $path => $source) {
            foreach (self::NAMES as $name) {
                if (stripos($source, $name) !== false) {
                    $found[] = "$path: $name";
                }
            }
        }
        self::assertSame([], $found, 'the hosted RevContent and Facebook Ads push is retired; nothing calls it');
    }
}
