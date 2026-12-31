<?php

declare(strict_types=1);

namespace Tests\Install;

use Api\V3\Controllers\OfferTestsController;
use Api\V3\Exception\NotFoundException;
use PHPUnit\Framework\TestCase;
use Prosper202\Install\HeldFeatures;
use Prosper202\Privacy\OutboundFlows;

final class HeldFeaturesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    protected function tearDown(): void
    {
        putenv('P202_OPEN_FEATURES');
    }

    public function testAFeatureIsHeldUntilItsOwnNameOpensIt(): void
    {
        putenv('P202_OPEN_FEATURES');
        self::assertFalse(HeldFeatures::isOpen(HeldFeatures::SHARED_BENCHMARKS));
        self::assertFalse(HeldFeatures::isOpen(HeldFeatures::OFFER_TESTS));

        foreach (['', '1', 'all', 'offer', 'offer-tests-2', 'Offer-Tests'] as $value) {
            putenv('P202_OPEN_FEATURES=' . $value);
            self::assertFalse(HeldFeatures::isOpen(HeldFeatures::OFFER_TESTS), 'opened by ' . $value);
        }

        putenv('P202_OPEN_FEATURES=offer-tests');
        self::assertTrue(HeldFeatures::isOpen(HeldFeatures::OFFER_TESTS));
        self::assertFalse(HeldFeatures::isOpen(HeldFeatures::SHARED_BENCHMARKS));

        putenv('P202_OPEN_FEATURES=shared-benchmarks, offer-tests');
        self::assertTrue(HeldFeatures::isOpen(HeldFeatures::OFFER_TESTS));
        self::assertTrue(HeldFeatures::isOpen(HeldFeatures::SHARED_BENCHMARKS));
    }

    public function testAnUnknownNameIsAnErrorNotAnOpenFeature(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HeldFeatures::isOpen('shared-benchmark');
    }

    public function testTheListOfWhatIsSentNamesTheBenchmarksOnlyWhenTheyAreOpen(): void
    {
        self::assertArrayNotHasKey('benchmarks', OutboundFlows::all());
        self::assertArrayNotHasKey('benchmarks', OutboundFlows::of(OutboundFlows::WHEN_ON));

        putenv('P202_OPEN_FEATURES=shared-benchmarks');
        self::assertArrayHasKey('benchmarks', OutboundFlows::of(OutboundFlows::WHEN_ON));
    }

    public function testAHeldOfferTestIsNotFoundInItsOwnWords(): void
    {
        putenv('P202_OPEN_FEATURES=offer-tests');
        OfferTestsController::requireOpen();

        putenv('P202_OPEN_FEATURES');
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Offer tests are not available yet');
        OfferTestsController::requireOpen();
    }

    /** Every offer test route is held but the two that end or read what an earlier build started. */
    public function testEveryOfferTestRouteButTheReportAndThePauseIsHeld(): void
    {
        $source = (string) file_get_contents(self::ROOT . '/api/v3/index.php');
        self::assertSame(6, preg_match_all('~->(?:get|post|put|patch|delete)\(\'(/offer-tests[^\']*)\', fn\(\) => \$tests\((true)?\)~', $source, $routes, PREG_SET_ORDER));
        self::assertSame(6, substr_count($source, "('/offer-tests"));
        $open = [];
        foreach ($routes as $route) {
            if (($route[2] ?? '') !== 'true') {
                $open[] = $route[1];
            }
        }
        self::assertSame(['/offer-tests/report', '/offer-tests/pause'], $open);
    }

    /** Each file that shows, sends or reads the benchmarks for an account asks first. */
    public function testEveryWayToTheBenchmarksAsksFirst(): void
    {
        $asks = 'HeldFeatures::isOpen(' ;
        foreach ([
            '202-account/benchmarks.php' => 1,
            '202-config/template.php' => 1,
            '202-cronjobs/index.php' => 2,
            '202-config/Ltv/Payback/Learning/PaybackBenchmarkRead.php' => 1,
        ] as $file => $times) {
            self::assertSame($times, substr_count((string) file_get_contents(self::ROOT . '/' . $file), $asks), $file);
        }
    }
}
