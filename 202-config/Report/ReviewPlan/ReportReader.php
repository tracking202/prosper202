<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/**
 * The reports a review check reads, as the v3 API answers them for one
 * account (ReportsController's breakdown, daypart, summary and late-sales).
 */
interface ReportReader
{
    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function breakdown(array $params): array;

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function daypart(array $params): array;

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function summary(array $params): array;

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function lateSales(array $params): array;
}
