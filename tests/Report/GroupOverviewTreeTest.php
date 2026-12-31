<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;

/**
 * Group Overview's tree adds a row without copying the rows beside it. It
 * wrote each row to a copy of its siblings' list, so a report of 50,000 c1
 * values took 45 seconds to build and one of 200,000 took over ten minutes.
 */
final class GroupOverviewTreeTest extends TestCase
{
    private const SIBLINGS = 5000;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/ReportSummaryForm.class.php';
    }

    public function testARowIsAddedInPlace(): void
    {
        $form = new \ReportSummaryForm();
        $form->setDetails([\ReportBasicForm::DETAIL_LEVEL_C1]);
        $form->setDetailsSort([\ReportBasicForm::SORT_NAME]);
        for ($i = 1; $i <= self::SIBLINGS; $i++) {
            $form->addReportData(self::figures("v$i"));
        }

        // The list of 5,000 is over 250 KB; one more row is a few.
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $form->addReportData(self::figures('one more'));
        self::assertLessThan(64 * 1024, memory_get_peak_usage() - $before, 'the siblings are not copied');

        // A row for a group already there is added to it.
        $form->addReportData(self::figures('v7'));
        $groups = $form->getReportData()->getChildArray();
        self::assertCount(self::SIBLINGS + 1, $groups);
        self::assertSame([4, 2, '3.0'], [
            (int) $groups['v7']->getClicks(), (int) $groups['v7']->getClickOut(),
            number_format((float) $groups['v7']->getIncome(), 1),
        ]);
        self::assertSame(2 * (self::SIBLINGS + 2), (int) $form->getReportData()->getClicks());
    }

    /** @return array<string, string> one row as the server hands it back */
    private static function figures(string $c1): array
    {
        return ['c1' => $c1, 'c1_id' => '1', 'clicks' => '2', 'click_out' => '1', 'leads' => '0',
            'income' => '1.50', 'cost' => '0.50'];
    }
}
