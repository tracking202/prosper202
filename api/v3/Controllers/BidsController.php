<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Support\BidReport;
use Api\V3\Support\PayloadKeys;
use Prosper202\Bids\CampaignEconomics;
use Prosper202\Database\Connection;

/**
 * A campaign's unit economics and the target bids worked out from them:
 *
 *  - GET /campaigns/{id}/economics: what the owner gave (null for each
 *    figure not given), and when it was saved;
 *  - PATCH /campaigns/{id}/economics: change the figures the body names,
 *    null clearing one back to measured or default; the answer is the
 *    economics as stored;
 *  - GET /reports/bids: BidReport.
 *
 * The economics are Setup › Campaigns' record, held to its permission
 * (index.php); the bids are a report, for a role that sees the campaign's
 * figures.
 */
final class BidsController
{
    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /** @return array{data: array<string, mixed>} */
    public function economics(int $campaignId): array
    {
        $store = new CampaignEconomics(new Connection($this->db));
        if (!$store->isTheirs($this->userId, $campaignId)) {
            throw new NotFoundException('Campaign not found');
        }

        return ['data' => self::shown($campaignId, $store)];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function updateEconomics(int $campaignId, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, CampaignEconomics::FIELDS, "a campaign's economics");
        $errors = PayloadKeys::listErrors($payload, 'platforms', ['name', 'ctr_pct', 'converts_pct'], 'an ad platform');
        $changes = $errors === [] ? CampaignEconomics::fromBody($payload, $errors) : [];
        PayloadKeys::refuse($errors);

        $store = new CampaignEconomics(new Connection($this->db));
        if ($store->update($this->userId, $campaignId, $changes) === null) {
            throw new NotFoundException('Campaign not found');
        }

        return ['data' => self::shown($campaignId, $store)];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function bids(array $params): array
    {
        return (new BidReport($this->db, $this->userId))->read($params);
    }

    /** @return array<string, mixed> */
    private function shown(int $campaignId, CampaignEconomics $store): array
    {
        $economics = $store->load($this->userId, $campaignId) ?? CampaignEconomics::none();

        return ['aff_campaign_id' => $campaignId] + $economics + [
            'updated_at' => $store->updatedAt($this->userId, $campaignId),
        ];
    }
}
