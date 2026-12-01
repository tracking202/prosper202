<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * A campaign's or landing page's public id is stored only by
 * RecordPublicId::assign(), which makes it with PublicId::forRow() and
 * stores it under the public id lock while no other record holds it
 * (documentation/invariants/schema.md, SCHEMA-28). PublicIdsFitTheirColumnsTest
 * holds the generator; this holds the writes.
 */
final class PublicIdsAreMintedInOnePlaceTest extends TestCase
{
    /** Files that still write one => why. */
    private const OTHER_WRITERS = [
        '202-config/functions-upgrade.php' => 'tagged rungs, frozen',
    ];

    public function testOnlyRecordPublicIdWritesACampaignOrLandingPagePublicId(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (isset(self::OTHER_WRITERS[$path])) {
                continue;
            }
            if (preg_match('/\bSET\b(?:(?!\bWHERE\b)[^;])*?`?(?:aff_campaign_id_public|landing_page_id_public)`?\s*=/i', $source) === 1
                || preg_match('/RAND\(\)\s*\*/i', $source) === 1) {
                $found[] = $path;
            }
        }

        $this->assertSame([], $found, 'store a campaign or landing page public id with RecordPublicId::assign()');
    }
}
