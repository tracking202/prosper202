<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Controllers\AdCampaignsController;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsCampaigns;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsConnections;
use Prosper202\Database\Connection;

/**
 * The daily budgets the spend guard adds up before something is turned on:
 * every active campaign on the account's ChatGPT Ads connections, as OpenAI
 * answers now, and the budget of the campaign being turned on. Only
 * ChatGPT Ads budgets are read, the only ones Prosper202 changes.
 *
 * Anything that cannot be read in full (OpenAI not answering, more pages
 * than are read, a campaign with no daily budget, a connection in another
 * currency than the policy's) makes the whole answer unknown, never a
 * smaller total (CLAUDE.md #11).
 */
final class AgentGuardBudgets
{
    private const MAX_PAGES = 10;

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * @param array<string, string|int> $args the turned-on object: connection_id, level, object_id
     * @return array{0: array{budgets: array<string, float>, paused_budgets: array<string, float>}|null, 1: string|null}
     *     the budgets, or null and why they are not known
     */
    public function read(string $currency, array $args): array
    {
        try {
            $connections = (new AdConnectionStore(new Connection($this->db)))->list($this->userId);
        } catch (\Throwable $e) {
            error_log('p202: spend guard: the ad connections could not be read: ' . $e->getMessage());

            return [null, 'The ad connections could not be read, so their daily budgets are not known.'];
        }
        $campaigns = new AdCampaignsController($this->db, $this->userId);
        $budgets = [];
        $paused = [];
        foreach ($connections as $c) {
            if ($c['platform'] !== OpenAiAdsConnections::PLATFORM) {
                continue;
            }
            $id = (int) $c['connection_id'];
            $connCurrency = (string) ($c['account']['currency'] ?? '');
            if ($connCurrency !== $currency) {
                return [null, 'ChatGPT Ads connection ' . $id . ' spends in ' . ($connCurrency !== '' ? $connCurrency : 'an unknown currency')
                    . ', not the policy\'s ' . $currency . ', so the daily budgets cannot be added up.'];
            }
            $after = null;
            for ($page = 0;; $page++) {
                if ($page === self::MAX_PAGES) {
                    return [null, 'ChatGPT Ads connection ' . $id . ' has more than ' . self::MAX_PAGES * OpenAiAdsCampaigns::MAX_PAGE_LIMIT
                        . ' campaigns, more than are read to add up daily budgets.'];
                }
                $params = ['limit' => (string) OpenAiAdsCampaigns::MAX_PAGE_LIMIT] + ($after !== null ? ['after' => $after] : []);
                try {
                    $answer = $campaigns->list($id, 'campaigns', $params);
                } catch (\Throwable $e) {
                    return [null, 'OpenAI did not list connection ' . $id . '\'s campaigns (' . $e->getMessage() . '), so their daily budgets are not known.'];
                }
                foreach ($answer['data'] as $row) {
                    $status = $row['status'] ?? null;
                    if ($status !== 'active' && $status !== 'paused') {
                        continue;
                    }
                    $micros = $row['budget']['daily_spend_limit_micros'] ?? null;
                    $key = (string) ($row['id'] ?? '');
                    if (!is_int($micros)) {
                        if ($status === 'active' || ($key === (string) ($args['object_id'] ?? '') && (int) ($args['connection_id'] ?? 0) === $id)) {
                            return [null, 'Campaign ' . $key . ' has no daily budget at OpenAI, so what it may spend in a day is not known.'];
                        }
                        continue;
                    }
                    if ($status === 'active') {
                        $budgets[$key] = $micros / 1000000;
                    } else {
                        $paused[$key] = $micros / 1000000;
                    }
                }
                $after = $answer['meta']['after'] ?? null;
                if (($answer['meta']['has_more'] ?? false) !== true) {
                    break;
                }
                if (!is_string($after) || $after === '') {
                    return [null, 'OpenAI said connection ' . $id . ' has more campaigns but gave no way to read them.'];
                }
            }
        }

        return [['budgets' => $budgets, 'paused_budgets' => $paused], null];
    }
}
