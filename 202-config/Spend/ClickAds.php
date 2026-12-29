<?php

declare(strict_types=1);

namespace Prosper202\Spend;

use Prosper202\Database\Connection;

/**
 * The ad each of the account's clicks says it came from: the value of its
 * traffic source variable whose parameter is `ad_id`, the one the spend
 * ledger is matched by (LedgerCost::AD_PARAMETER).
 *
 * It names the ad, not a cost: which clicks share an ad's spend is
 * LedgerCost's to say. A click that carries no ad, two different ones, or a
 * value the ledger would refuse as an ad id (SpendRow) has none here.
 */
final class ClickAds
{
    /** SpendRow::REF_WIDTH's characters, and only those an ad id has. */
    private const string AD_ID = '/^[\x21-\x7E](?:[\x20-\x7E]{0,126}[\x21-\x7E])?$/D';

    /**
     * @param list<int> $clickIds
     * @return array<int, string> click id => ad id, clicks with none left out
     */
    public static function of(Connection $conn, int $userId, array $clickIds): array
    {
        $clickIds = array_values(array_unique(array_filter($clickIds, static fn (int $id): bool => $id > 0)));
        $out = [];
        foreach (array_chunk($clickIds, 500) as $chunk) {
            $stmt = $conn->prepareRead(
                'SELECT cl.click_id, MIN(CONVERT(cv.variable USING utf8mb4) COLLATE utf8mb4_bin) AS ad_ref'
                . ' FROM 202_clicks_variable cl'
                . ' JOIN 202_variable_sets2 vs ON vs.variable_set_id = cl.variable_set_id'
                . ' JOIN 202_custom_variables cv ON cv.custom_variable_id = CAST(vs.variables AS UNSIGNED)'
                . ' JOIN 202_ppc_network_variables pv ON (cv.ppc_variable_id = pv.ppc_variable_id'
                . " OR cv.ppc_variable_id = pv.copied_from_ppc_variable_id) AND pv.parameter COLLATE utf8mb4_bin = '" . LedgerCost::AD_PARAMETER . "'"
                . ' JOIN 202_ppc_networks pn ON pn.ppc_network_id = pv.ppc_network_id AND pn.user_id = ?'
                . ' WHERE cl.click_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ") AND cv.variable <> ''"
                . ' GROUP BY cl.click_id HAVING COUNT(DISTINCT CONVERT(cv.variable USING utf8mb4) COLLATE utf8mb4_bin) = 1'
            );
            $conn->bind($stmt, 'i' . str_repeat('i', count($chunk)), [$userId, ...$chunk]);
            foreach ($conn->fetchAll($stmt) as $row) {
                $ad = (string) $row['ad_ref'];
                if (preg_match(self::AD_ID, $ad) === 1) {
                    $out[(int) $row['click_id']] = $ad;
                }
            }
        }

        return $out;
    }
}
