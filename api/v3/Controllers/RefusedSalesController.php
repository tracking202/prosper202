<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\QueryInt;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\StatementHelpers;
use Prosper202\Conversion\RefusedSales;
use Prosper202\Database\Connection;

/**
 * GET /reports/refused-sales: how many sales the account's pixels reported
 * for visitors who refused tracking, and their amount, by day and campaign
 * (Prosper202\Conversion\RefusedSales). They are in no other report: which
 * ad brought the visitor, if any, is not known.
 *
 * Counted by the account's days, so a window that begins or ends inside a
 * day takes the whole of it.
 */
final class RefusedSalesController
{
    use StatementHelpers;
    use AccountTimezone;

    /** Every filter but the campaign asks about a click, and these sales have none. */
    public const array PARAMS = [...ReportFilter::WINDOW, 'aff_campaign_id', 'limit'];

    private const int DEFAULT_ROWS = 500;
    private const int MAX_ROWS = 5000;

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * @param array<string, mixed> $params the query string
     * @return array<string, mixed>
     */
    public function refusedSales(array $params): array
    {
        ReportFilter::rejectUnknown($params, self::PARAMS);
        $campaigns = ReportFilter::campaigns($params);
        $limit = QueryInt::param($params, 'limit', self::DEFAULT_ROWS, 1, self::MAX_ROWS, 'days and campaigns, newest first');
        $timezone = $this->accountTimezone();
        [$from, $to] = ReportFilter::bounds($params, static fn (): string => $timezone);
        $fromDay = $from === null ? null : self::day($from, $timezone);
        $toDay = $to === null ? null : self::day($to, $timezone);

        $sales = new RefusedSales(new Connection($this->db));
        $window = [$fromDay ?? '1970-01-01', $toDay ?? '9999-12-31', $campaigns];
        try {
            $rows = $sales->rows($this->userId, ...$window, limit: $limit + 1);
            $totals = $sales->totals($this->userId, ...$window);
        } catch (\Throwable $failure) {
            throw new DatabaseException('The sales of visitors who refused could not be read', $failure);
        }

        return [
            'data' => array_slice($rows, 0, $limit),
            'totals' => $totals,
            'window' => ['from_day' => $fromDay, 'to_day' => $toDay, 'timezone' => $timezone],
            'truncated' => count($rows) > $limit,
        ];
    }

    private static function day(int $at, string $timezone): string
    {
        return (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d');
    }
}
