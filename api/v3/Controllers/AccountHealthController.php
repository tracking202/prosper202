<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\ResponseSanitizer;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TimeBound;
use Prosper202\AccountHealth\AccountExport;
use Prosper202\AccountHealth\ExportReader;
use Prosper202\AccountHealth\HealthCheck;
use Prosper202\AccountHealth\TrackedSales;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;

/**
 * POST /reports/account-health: a Google Ads account export (the campaign,
 * keyword, negative, ad and search term reports, pasted or as a file) read
 * and checked against 55 rules on settings, match types, negatives, ads and
 * spend. Stores nothing and changes nothing in the ad account.
 *
 * With ppc_network_id, the waste checks judge spend on the sales Prosper202
 * tracked from that traffic source over the export's dates, not on Google's
 * conversion count, and one more check compares the two (TrackedSales says
 * what is matched to what). The sales are read for the source account the
 * export names (its Account or Customer ID column) when ppc_account_id is
 * not given, and over the export's dates in export_time_zone when given.
 */
final class AccountHealthController
{
    use StatementHelpers;
    use AccountTimezone;

    /** The largest export one check reads. */
    public const int MAX_EXPORT_BYTES = 4_194_304;

    /** The body around it: the export escaped as JSON, and the other keys. */
    public const int MAX_BODY_BYTES = 9_437_184;

    /** Pages of Prosper202's keyword report read, ReportsController::BREAKDOWN_MAX_LIMIT rows each. */
    public const int KEYWORD_PAGES = 20;

    /** Pages of Prosper202's utm_campaign report read. */
    public const int CAMPAIGN_PAGES = 4;

    private const array KEYS = ['export', 'ppc_network_id', 'ppc_account_id', 'time_from', 'time_to', 'period', 'export_time_zone'];

    private const array WINDOW = ['time_from', 'time_to', 'period'];

    private const int MAX_ID = 16_777_215;

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?ReportsController $reports = null,
        private readonly ?int $now = null
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function check(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::KEYS, 'an account health check');

        $errors = [];
        $export = $payload['export'] ?? null;
        if (!array_key_exists('export', $payload)) {
            $errors['export'] = 'Required: the Google Ads export as text (the campaign, keyword, negative keyword, ad and search terms reports, as CSV or tab-separated, one after another)';
        } elseif (!is_string($export)) {
            $errors['export'] = 'must be text: the Google Ads reports as CSV or tab-separated';
        } elseif (strlen($export) > self::MAX_EXPORT_BYTES) {
            $errors['export'] = 'at most ' . self::MAX_EXPORT_BYTES . ' bytes, ' . strlen($export) . ' given; export fewer reports or a shorter date range';
        } elseif (!mb_check_encoding($export, 'UTF-8')) {
            $errors['export'] = 'is not UTF-8 text; save the export as UTF-8 (Google Ads offers "CSV" or "TSV" downloads in UTF-8)';
        }
        $network = self::idField($payload, 'ppc_network_id', 'a traffic source id (`p202 ppc-network list`)', $errors);
        $account = self::idField($payload, 'ppc_account_id', 'a traffic source account id (`p202 ppc-account list`)', $errors);
        if ($account !== null && !array_key_exists('ppc_network_id', $payload)) {
            $errors['ppc_account_id'] = 'needs ppc_network_id: the traffic source the account belongs to';
        }
        foreach (self::WINDOW as $field) {
            if (!array_key_exists($field, $payload)) {
                continue;
            }
            if (!is_string($payload[$field]) || $payload[$field] === '') {
                $errors[$field] = $field === 'period'
                    ? 'must be a period name, as the reports take it (last30, lastmonth, ...)'
                    : 'must be a date, YYYY-MM-DD';
            } elseif (!array_key_exists('ppc_network_id', $payload)) {
                $errors[$field] = 'applies with ppc_network_id only: the dates Prosper202 reads that traffic source\'s sales for';
            }
        }
        $exportZone = null;
        if (array_key_exists('export_time_zone', $payload)) {
            $z = $payload['export_time_zone'];
            if (!is_string($z) || !AccountZone::isZone($z)) {
                $errors['export_time_zone'] = 'must be a time zone name, as the Google Ads account\'s settings name it (America/New_York, Europe/Berlin)';
            } elseif (!array_key_exists('ppc_network_id', $payload)) {
                $errors['export_time_zone'] = 'applies with ppc_network_id only: the zone the export\'s dates are read in for that source\'s sales';
            } elseif (array_key_exists('period', $payload)) {
                $errors['export_time_zone'] = 'applies to dates, not to period: give time_from and time_to, or neither to use the export\'s';
            } else {
                $exportZone = $z;
            }
        }
        PayloadKeys::refuse($errors);
        /** @var string $export */

        try {
            $d = ExportReader::read($export);
        } catch (\InvalidArgumentException $e) {
            throw new ValidationException('Invalid export', ['export' => $e->getMessage()]);
        }

        if (count($d->currencies) > 1) {
            throw new ValidationException('Invalid export', [
                'export' => 'contains multiple currencies (' . implode(', ', $d->currencies)
                    . '); check reports in one currency at a time',
            ]);
        }

        $window = $network === null ? null : self::trackedWindow($d, $payload);
        $reports = $this->reports ?? new ReportsController($this->db, $this->userId);
        if (count($d->currencies) === 1) {
            [$currency, $from] = [$d->currencies[0], 'export'];
        } else {
            [$currency, $from] = [$reports->accountCurrency(), 'account'];
        }
        $gap = null;
        $tracked = $network === null ? null : $this->tracked($d, $reports, $network, $account, $window, $exportZone, $currency, $gap);

        return ['data' => HealthCheck::answer($d, $currency, $from, $tracked, $gap, ($tracked['window']['sales_may_still_arrive'] ?? false) === true)];
    }

    /**
     * Puts the traffic source's tracked sales in place of Google's counts
     * (TrackedSales) and answers what was matched.
     *
     * @param array{array<string, mixed>, bool} $window trackedWindow()'s answer
     * @param string $currency the export's currency, or the account's where it names none
     * @param array<string, mixed>|null $gap set to TrackedSales::gapCheck()'s result
     * @return array<string, mixed>
     */
    private function tracked(AccountExport $d, ReportsController $reports, int $network, ?int $account, array $window, ?string $exportZone, string $currency, ?array &$gap): array
    {
        [$window, $fromExport] = $window;
        $source = $this->sourceName($network);
        $accountFrom = $account === null ? null : 'request';
        if ($account === null) {
            $account = $this->accountTheExportNames($d, $network);
            $accountFrom = $account === null ? null : 'export';
        }
        $accountName = $account === null ? null : $this->accountName($network, $account);

        // The export's dates are the Google Ads account's days: read in its
        // zone when given, else in Prosper202's, and handed on as instants.
        $now = $this->now ?? time();
        $prosperZone = $this->accountTimezone();
        $zone = $exportZone ?? $prosperZone;
        [$start, $end] = TimeBound::window($window, static fn (): string => $zone);
        if (($window['period'] ?? '') !== '') {
            [$periodStart, $periodEnd] = TimeBound::period($window['period'], static fn (): string => $prosperZone, $now);
            $start = $start === null ? $periodStart : ($periodStart === null ? $start : max($start, $periodStart));
            $end = $end === null ? $periodEnd : ($periodEnd === null ? $end : min($end, $periodEnd));
        }
        $scope = ['ppc_network_id' => (string) $network] + ($account === null ? [] : ['ppc_account_id' => (string) $account]);
        $filters = ($start === null ? [] : ['time_from' => (string) $start])
            + ($end === null ? [] : ['time_to' => (string) $end])
            + $scope;

        [$summary, [$keywords, $keywordsCut], [$campaigns, $campaignsCut], $arrived] = (new Connection($this->db))->atOneMoment(
            function () use ($reports, $filters, $scope, $start, $end, $now): array {
                $summary = $reports->summary($filters);

                return [
                    $summary,
                    $this->rows($reports, $filters, 'keyword', self::KEYWORD_PAGES),
                    $this->rows($reports, $filters, 'utm_campaign', self::CAMPAIGN_PAGES),
                    $reports->salesArrived($scope, $start, $end ?? $now, (int) $summary['data']['total_clicks'], $now),
                ];
            }
        );
        $clean = static fn (string $s): string => (string) ResponseSanitizer::cleanVisitorString($s);
        $revenueCurrency = (string) $summary['data']['currency'];
        $sameCurrency = $revenueCurrency === $currency;
        // Revenue in a third currency is no part of total_income, so the
        // rows' value would be read as less than they earned.
        $oneCurrency = !ClickCurrencies::hasMoney($summary['other_currencies']);
        $matched = TrackedSales::apply($d, $keywords, $campaigns, $clean, $sameCurrency && $oneCurrency);
        $clicks = (int) $summary['data']['total_clicks'];
        $scopeName = $source . ($accountName === null ? '' : ' › ' . $accountName);
        $gap = TrackedSales::gapCheck($matched, $source, ['share' => $arrived['share'], 'basis' => $arrived['basis']], $clicks, $scopeName);

        return [
            'traffic_source' => ['id' => $network, 'name' => $source],
            'ppc_account' => $account === null ? null : ['id' => $account, 'name' => $accountName, 'from' => $accountFrom],
            'export_accounts' => array_values(array_unique([...$d->accounts, ...$d->customerIds])),
            'window' => [
                'time_from' => $window['time_from'] ?? null,
                'time_to' => $window['time_to'] ?? null,
                'period' => $window['period'] ?? null,
                'from_export' => $fromExport,
                'time_zone' => $zone,
                'time_zone_from' => $exportZone === null ? 'prosper202' : 'export_time_zone',
                'start' => $start,
                'end' => $end,
                'sales_arrived_share' => round($arrived['share'], 4),
                'delay_basis' => $arrived['basis'],
                'delay_median_days' => round($arrived['median_days'], 2),
                'sales_may_still_arrive' => $arrived['share'] < TrackedSales::ARRIVED_SHARE,
            ],
            'clicks' => ['google' => $matched['clicks']['export'], 'prosper202' => $clicks],
            'keywords' => $matched['keywords'] + ['prosper202_rows' => count($keywords), 'truncated' => $keywordsCut],
            'campaigns' => $matched['campaigns'] + ['prosper202_rows' => count($campaigns), 'truncated' => $campaignsCut],
            'conversions' => [
                'google' => $matched['google_conversions'],
                'used' => $matched['conversions_used'],
                'matched_google' => $matched['matched']['google_conversions'],
                'matched_tracked' => $matched['matched']['tracked_conversions'],
                'prosper202_total' => (int) $summary['data']['total_leads'],
                'prosper202_revenue' => (float) $summary['data']['total_income'],
                'revenue_currency' => $revenueCurrency,
                'revenue_currency_matches' => $sameCurrency,
            ] + ($oneCurrency ? [] : ['other_currencies' => $summary['other_currencies']]),
            'search_terms' => TrackedSales::GOOGLE,
            'judged_on' => $matched['judged_on'],
        ];
    }

    /**
     * The window the source's sales are read over, and whether it is the
     * export's own, after refusing an export that cannot be judged on them.
     *
     * @param array<string, mixed> $payload
     * @return array{array<string, mixed>, bool}
     */
    private static function trackedWindow(AccountExport $d, array $payload): array
    {
        if (!isset($d->has['conv'])) {
            throw new ValidationException('Invalid export', [
                'export' => 'has no Conversions column, so there is no conversion count for Prosper202\'s tracked sales to replace; add the Conversions column to the reports, or leave out ppc_network_id',
            ]);
        }
        if (!isset($d->has['clicks'])) {
            throw new ValidationException('Invalid export', [
                'export' => 'has no Clicks column, so Prosper202\'s clicks cannot be compared with Google\'s to tell which tracked sales stand for a keyword\'s; add the Clicks column to the reports, or leave out ppc_network_id',
            ]);
        }
        $window = array_intersect_key($payload, array_flip(self::WINDOW));
        if ($window !== []) {
            return [$window, false];
        }
        if ($d->range === null) {
            throw new ValidationException('Missing time_from', [
                'time_from' => 'The export names no date range (its report titles carry none), so give the dates it covers: time_from and time_to (YYYY-MM-DD), or period',
            ]);
        }

        return [['time_from' => $d->range['from'], 'time_to' => $d->range['to']], true];
    }

    /**
     * The source's one account that the export names, by its Account column
     * (the account's name, compared without regard to case or spacing) or
     * its Customer ID column (its digits found in the account's name); null
     * when the export names none or more than one, or it matches none or
     * several of the source's accounts.
     */
    private function accountTheExportNames(AccountExport $d, int $network): ?int
    {
        $norm = static fn (string $n): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $n)), 'UTF-8');
        $names = array_values(array_unique(array_filter(array_map($norm, $d->accounts), static fn (string $n): bool => $n !== '')));
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (string $n): string => (string) preg_replace('/[^0-9]/', '', $n), $d->customerIds),
            static fn (string $n): bool => strlen($n) >= 6
        )));
        if (count($names) > 1 || count($ids) > 1 || ($names === [] && $ids === [])) {
            return null;
        }
        $found = [];
        foreach ($this->sources() as $s) {
            if ($s['id'] !== $network) {
                continue;
            }
            foreach ($s['accounts'] as $a) {
                $digits = (string) preg_replace('/[^0-9]/', '', $a['name']);
                if (($names !== [] && $norm($a['name']) === $names[0]) || ($ids !== [] && str_contains($digits, $ids[0]))) {
                    $found[$a['id']] = true;
                }
            }
        }

        return count($found) === 1 ? (int) array_key_first($found) : null;
    }

    /**
     * Every row of one breakdown, up to $pages pages, and whether more were left.
     *
     * @param array<string, string> $filters
     * @return array{list<array{name: string, clicks: int, conversions: int, revenue: float}>, bool}
     */
    private function rows(ReportsController $reports, array $filters, string $breakdown, int $pages): array
    {
        [$rows, $cut] = $reports->breakdownPages($filters + ['breakdown' => $breakdown], $pages);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'name' => (string) ($row['name'] ?? ''),
                'clicks' => (int) $row['total_clicks'],
                'conversions' => (int) $row['total_leads'],
                'revenue' => (float) $row['total_income'],
            ];
        }

        return [$out, $cut];
    }

    /**
     * This account's traffic sources and their accounts, for the page's
     * choice of whose sales the waste is judged on.
     *
     * @return list<array{id: int, name: string, accounts: list<array{id: int, name: string}>}>
     */
    public function sources(): array
    {
        $stmt = $this->prepare('SELECT ppc_network_id, ppc_network_name FROM 202_ppc_networks WHERE user_id = ? AND ppc_network_deleted = 0 ORDER BY ppc_network_name, ppc_network_id');
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Traffic source list failed');
        $result = $this->resultOf($stmt, 'Traffic source list failed');
        $sources = [];
        while ($row = $result->fetch_assoc()) {
            $sources[(int) $row['ppc_network_id']] = ['id' => (int) $row['ppc_network_id'], 'name' => (string) $row['ppc_network_name'], 'accounts' => []];
        }
        $stmt->close();

        $stmt = $this->prepare('SELECT ppc_account_id, ppc_account_name, ppc_network_id FROM 202_ppc_accounts WHERE user_id = ? AND ppc_account_deleted = 0 ORDER BY ppc_account_name, ppc_account_id');
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Traffic source account list failed');
        $result = $this->resultOf($stmt, 'Traffic source account list failed');
        while ($row = $result->fetch_assoc()) {
            $network = (int) $row['ppc_network_id'];
            if (isset($sources[$network])) {
                $sources[$network]['accounts'][] = ['id' => (int) $row['ppc_account_id'], 'name' => (string) $row['ppc_account_name']];
            }
        }
        $stmt->close();

        return array_values($sources);
    }

    /** The traffic source's name, if it is this account's (a deleted one included: its clicks stay). */
    private function sourceName(int $id): string
    {
        $stmt = $this->prepare('SELECT ppc_network_name FROM 202_ppc_networks WHERE user_id = ? AND ppc_network_id = ?');
        $this->bind($stmt, 'ii', $this->userId, $id);
        $this->execute($stmt, 'Traffic source lookup failed');
        $row = $this->resultOf($stmt, 'Traffic source lookup failed')->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            throw new ValidationException('Unknown traffic source', [
                'ppc_network_id' => "No traffic source $id in this account; ids are from `p202 ppc-network list`",
            ]);
        }

        return (string) $row['ppc_network_name'];
    }

    /** The traffic source account's name, if it is this account's and under that source. */
    private function accountName(int $network, int $id): string
    {
        $stmt = $this->prepare('SELECT ppc_account_name, ppc_network_id FROM 202_ppc_accounts WHERE user_id = ? AND ppc_account_id = ?');
        $this->bind($stmt, 'ii', $this->userId, $id);
        $this->execute($stmt, 'Traffic source account lookup failed');
        $row = $this->resultOf($stmt, 'Traffic source account lookup failed')->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            throw new ValidationException('Unknown traffic source account', [
                'ppc_account_id' => "No traffic source account $id in this account; ids are from `p202 ppc-account list`",
            ]);
        }
        $owner = (int) $row['ppc_network_id'];
        if ($owner !== $network) {
            throw new ValidationException('Invalid ppc_account_id', [
                'ppc_account_id' => "Traffic source account $id belongs to traffic source $owner, not $network",
            ]);
        }

        return (string) $row['ppc_account_name'];
    }

    /**
     * An optional id: a JSON whole number from 1 up, never a string or a float.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $errors
     */
    private static function idField(array $payload, string $field, string $what, array &$errors): ?int
    {
        if (!array_key_exists($field, $payload)) {
            return null;
        }
        $v = $payload[$field];
        if (!is_int($v) || $v < 1 || $v > self::MAX_ID) {
            $errors[$field] = "must be $what: a whole number from 1 to " . self::MAX_ID;

            return null;
        }

        return $v;
    }
}
