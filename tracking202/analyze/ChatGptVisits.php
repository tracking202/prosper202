<?php

declare(strict_types=1);

namespace Tracking202\Analyze;

use Api\V3\Controllers\ReportsController;

/**
 * Analyze › Referers' ChatGPT table: GET /reports/breakdown?breakdown=chatgpt
 * from the API's own controller, over the page's window and filters.
 */
final class ChatGptVisits
{
    /** The page's filters (AnalyzeReportController::FILTERS) as the API's parameters. */
    private const FILTERS = [
        'ppc_network_id' => 'ppc_network_id', 'aff_campaign_id' => 'aff_campaign_id', 'user_pref_show' => 'show',
        'ppc_account_id' => 'ppc_account_id', 'aff_network_id' => 'aff_network_id', 'landing_page_id' => 'landing_page_id',
        'text_ad_id' => 'text_ad_id', 'method_of_promotion' => 'method_of_promotion', 'country_id' => 'country_id',
        'region_id' => 'region_id', 'isp_id' => 'isp_id', 'device_id' => 'device_type', 'browser_id' => 'browser_id',
        'platform_id' => 'platform_id', 'publisher_id' => 'publisher_id', 'ip' => 'ip', 'keyword' => 'keyword',
        'referer' => 'referer',
    ];

    private function __construct()
    {
    }

    /**
     * @param array<string, string> $values the page's filters in force
     * @return list<array<string, mixed>> the breakdown's rows, the ads' first; [] with no visit from ChatGPT
     */
    public static function read(ReportsController $reports, int $from, int $to, array $values): array
    {
        $rows = $reports->breakdown([
            'breakdown' => 'chatgpt', 'time_from' => (string) $from, 'time_to' => (string) $to,
        ] + self::params($values))['data'];
        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $rows;
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    public static function params(array $values): array
    {
        $params = [];
        foreach (self::FILTERS as $field => $name) {
            $value = trim($values[$field] ?? '');
            if ($value !== '' && $value !== '0') {
                $params[$name] = $value;
            }
        }

        return $params;
    }
}
