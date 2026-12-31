<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use PHPUnit\Framework\TestCase;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\PayloadBuilder;
use Prosper202\Benchmarks\SourceKinds;

/**
 * A tool's source_type is the kind its largest share came from, told only
 * when the account's picks decide it; and the cell a young account reads is
 * its group fields alone.
 */
final class SourceKindsTest extends TestCase
{
    private static function sources(?string $a, ?string $b, ?string $c = null): array
    {
        return [
            1 => ['name' => 'Alpha', 'removed' => false, 'kind' => $a],
            2 => ['name' => 'Beta', 'removed' => false, 'kind' => $b],
            3 => ['name' => 'Gamma', 'removed' => true, 'kind' => $c],
        ];
    }

    public function testThePickedKindWithTheMostIsTheSourceType(): void
    {
        self::assertSame(['kind' => 'social', 'why' => null], SourceKinds::largest([1 => 10, 2 => 30, 3 => 5], self::sources('search', 'social', 'search'), 'customers'));
        // Kinds add up across sources, removed ones included.
        self::assertSame('search', SourceKinds::largest([1 => 20, 2 => 30, 3 => 15], self::sources('search', 'social', 'search'), 'customers')['kind']);
        // No source (id 0) counts toward no kind.
        self::assertSame('search', SourceKinds::largest([0 => 500, 1 => 2, 2 => 1], self::sources('search', 'social'), 'customers')['kind']);
    }

    public function testAnUnpickedSourceHoldsTheAnswerOnlyWhenItCouldChangeIt(): void
    {
        self::assertSame('social', SourceKinds::largest([1 => 5, 2 => 30, 3 => 0], self::sources(null, 'social'), 'customers')['kind'],
            'Alpha (5) cannot overturn Social (30 against 0).');
        $held = SourceKinds::largest([1 => 30, 2 => 30], self::sources(null, 'social'), 'customers');
        self::assertNull($held['kind']);
        self::assertStringContainsString('"Alpha"', (string) $held['why']);
        self::assertStringContainsString('Kinds of traffic', (string) $held['why']);
        // Exactly the margin is not enough: the unpicked one could tie.
        self::assertNull(SourceKinds::largest([1 => 10, 2 => 30, 3 => 20], self::sources('search', 'social', null), 'customers')['kind']);
        self::assertSame('social', SourceKinds::largest([1 => 10, 2 => 31, 3 => 20], self::sources('search', 'social', null), 'customers')['kind']);
    }

    public function testATieAmongPickedKindsGoesToTheFirstListedAndNothingAtAllSaysSo(): void
    {
        self::assertSame('search', SourceKinds::largest([1 => 30, 2 => 30], self::sources('social', 'search'), 'customers')['kind']);
        $none = SourceKinds::largest([0 => 40], self::sources('search', 'social'), 'customers');
        self::assertNull($none['kind']);
        self::assertStringContainsString('came from a traffic source', (string) $none['why']);
    }

    public function testAYoungAccountsCellIsItsGroupFieldsAloneAndNothingWhenOneIsMissing(): void
    {
        $definition = new PaybackLifetime();
        $figures = ['source_type' => 'search', 'monthly_revenue_per_customer' => 75.0, 'churn' => ['1' => null, '2-3' => null, '4-12' => null],
            'revenue_kept_12' => null, 'paying_customers' => 3, 'days_of_data' => 12];
        self::assertFalse(PayloadBuilder::enough($definition, $figures), 'Too young to contribute.');
        self::assertSame(['source_type' => 'search', 'price_band' => '50-200'], PayloadBuilder::groupOf($definition, $figures));
        self::assertNull(PayloadBuilder::groupOf($definition, ['source_type' => null] + $figures));
        self::assertNull(PayloadBuilder::groupOf($definition, ['monthly_revenue_per_customer' => null] + $figures));
    }
}
