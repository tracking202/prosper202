<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

use Api\V3\Controllers\AffNetworksController;
use Api\V3\Controllers\CampaignsController;
use Api\V3\Controllers\TrackersController;
use Prosper202\Database\Connection;
use Prosper202\Setup\TestAccount;

/**
 * The campaign and tracking link a tracking check clicks, owned by the
 * operator's test account and made the first time they are needed. The offer
 * is under the reserved .invalid domain, which resolves nowhere, and is only
 * read out of the redirect.
 */
final class TestFixtures
{
    public const OFFER = 'https://tracking-check.invalid/offer?subid=';
    public const NAME = 'Prosper202 tracking check';

    public function __construct(private readonly \mysqli $db)
    {
    }

    /** The public id (t202id) of the test account's tracking link. */
    public function trackerPublicId(int $testAccount): int
    {
        if (TestAccount::operatorOf($testAccount) === null || TestAccount::isRealUser(new Connection($this->db), $testAccount)) {
            throw new \LogicException('Account ' . $testAccount . ' is not a test account.');
        }
        $existing = $this->existing($testAccount);
        if ($existing !== null) {
            return $existing;
        }
        $network = (new AffNetworksController($this->db, $testAccount))->create(['aff_network_name' => self::NAME]);
        $campaign = (new CampaignsController($this->db, $testAccount))->create([
            'aff_campaign_name' => self::NAME,
            'aff_campaign_url' => self::OFFER . '[[subid]]',
            'aff_campaign_payout' => 0,
            'aff_network_id' => (int) $network['data']['aff_network_id'],
        ]);
        $campaignId = (int) $campaign['data']['aff_campaign_id'];
        // The test account has no currency. The column's default (USD) would
        // have every check ask for an exchange rate that cannot exist.
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite("UPDATE 202_aff_campaigns SET aff_campaign_currency = '' WHERE aff_campaign_id = ? AND user_id = ?");
        $conn->bind($stmt, 'ii', [$campaignId, $testAccount]);
        $conn->executeUpdate($stmt);
        $tracker = (new TrackersController($this->db, $testAccount))->create([
            'aff_campaign_id' => $campaignId,
            'click_cloaking' => 0,
            'click_cpc' => 0,
        ]);

        return (int) $tracker['data']['tracker_id_public'];
    }

    private function existing(int $testAccount): ?int
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite(
            'SELECT t.tracker_id_public FROM 202_aff_campaigns AS c'
            . ' JOIN 202_trackers AS t ON t.aff_campaign_id = c.aff_campaign_id AND t.user_id = c.user_id'
            . ' WHERE c.user_id = ? AND c.aff_campaign_deleted = 0 AND c.aff_campaign_url = ? AND c.aff_campaign_currency = \'\''
            . ' ORDER BY t.tracker_id LIMIT 1'
        );
        $conn->bind($stmt, 'is', [$testAccount, self::OFFER . '[[subid]]']);
        $row = $conn->fetchOne($stmt);

        return $row === null ? null : (int) $row['tracker_id_public'];
    }
}
