<?php

declare(strict_types=1);

namespace Tests\Bids;

use PHPUnit\Framework\TestCase;
use Prosper202\Bids\CampaignEconomics;

final class CampaignEconomicsFormTest extends TestCase
{
    public function testPlatformSettingsRoundTripWithCommasAndPreciseRates(): void
    {
        $platforms = [
            ['name' => 'Search, "brand"', 'ctr_pct' => 0.000001, 'converts_pct' => 1.123456],
            ['name' => 'Retargeting', 'ctr_pct' => 1.123456, 'converts_pct' => 100.0],
        ];
        foreach ([$platforms, [], null] as $value) {
            $stored = array_replace(CampaignEconomics::none(), ['platforms' => $value]);
            $errors = [];
            self::assertSame($stored, CampaignEconomics::fromForm(CampaignEconomics::asForm($stored), $errors));
            self::assertSame([], $errors);
        }
    }

    public function testReadsACommaAsAThousandsSeparator(): void
    {
        $errors = [];
        $read = CampaignEconomics::fromForm(
            ['order_value' => '1,250.50', 'fixed_cost_per_customer' => '12,000'],
            $errors
        );

        self::assertSame([], $errors);
        self::assertSame(1250.5, $read['order_value']);
        self::assertSame(12000.0, $read['fixed_cost_per_customer']);
    }

    /** @return array<string, array{0: string}> */
    public static function misplacedCommas(): array
    {
        return [
            'one digit after' => ['1,2'],
            'two digits after' => ['12,34'],
            'four digits after' => ['1,2345'],
            'leading' => [',250'],
            'trailing' => ['250,'],
            'after the point' => ['1.250,5'],
        ];
    }

    /** @dataProvider misplacedCommas */
    public function testRefusesACommaThatIsNotOne(string $typed): void
    {
        $errors = [];
        CampaignEconomics::fromForm(['order_value' => $typed], $errors);

        self::assertArrayHasKey('order_value', $errors, $typed . ' is refused naming the field');
    }
}
