<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

use Api\V3\Controllers\ReportsController;

/** One account's reports, read the way the API reads them. */
final class AccountReports implements ReportReader
{
    private readonly ReportsController $reports;

    public function __construct(\mysqli $db, int $userId)
    {
        $this->reports = new ReportsController($db, $userId);
    }

    #[\Override]
    public function breakdown(array $params): array
    {
        return $this->reports->breakdown($params);
    }

    #[\Override]
    public function daypart(array $params): array
    {
        return $this->reports->daypart($params);
    }

    #[\Override]
    public function summary(array $params): array
    {
        return $this->reports->summary($params);
    }

    #[\Override]
    public function lateSales(array $params): array
    {
        return $this->reports->lateSales($params);
    }
}
