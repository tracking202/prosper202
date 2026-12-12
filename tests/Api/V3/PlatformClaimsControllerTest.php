<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\PlatformClaimsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * GET /reports/claims refuses what it cannot read, naming the parameter and
 * the entry, before it reads anything (CLAUDE.md #4): a claim dropped or
 * coerced would compare the wrong numbers and read as an answer. The
 * connection is never opened: every refusal comes before the first query.
 */
final class PlatformClaimsControllerTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>, string, string}> */
    public static function refusals(): iterable
    {
        yield 'no claims' => [[], 'claimed_conversions', 'Required'];
        yield 'blank claims' => [['claimed_conversions' => ' '], 'claimed_conversions', 'Required'];
        yield 'no colon' => [['claimed_conversions' => '3=480'], 'claimed_conversions', '"3=480" is not ID:NUMBER'];
        yield 'thousands separator' => [['claimed_conversions' => '3:1,480'], 'claimed_conversions', '"480" is not ID:NUMBER'];
        yield 'negative' => [['claimed_conversions' => '3:-4'], 'claimed_conversions', '"3:-4" is not ID:NUMBER'];
        yield 'id zero' => [['claimed_conversions' => '0:4'], 'claimed_conversions', '"0:4" is not ID:NUMBER'];
        yield 'none' => [['claimed_conversions' => 'none:4'], 'claimed_conversions', '"none:4" is not ID:NUMBER'];
        yield 'number with text' => [['claimed_conversions' => '3:12abc'], 'claimed_conversions', '"3:12abc" is not ID:NUMBER'];
        yield 'five decimals' => [['claimed_conversions' => '3:1.23456'], 'claimed_conversions', 'is not ID:NUMBER'];
        yield 'stray comma' => [['claimed_conversions' => '3:4,'], 'claimed_conversions', '"" is not ID:NUMBER'];
        yield 'too large' => [['claimed_conversions' => '3:2000000000000'], 'claimed_conversions', 'is above 1000000000000'];
        yield 'twice' => [['claimed_conversions' => '3:4,3:5'], 'claimed_conversions', 'Traffic source 3 is named twice'];
        yield 'too many' => [['claimed_conversions' => implode(',', array_map(static fn (int $i): string => "$i:1", range(1, 21)))], 'claimed_conversions', 'At most 20'];
        yield 'revenue for an unclaimed source' => [['claimed_conversions' => '3:4', 'claimed_revenue' => '5:100'], 'claimed_revenue', 'Names traffic source 5'];
        yield 'views for an unclaimed source' => [['claimed_conversions' => '3:4', 'claimed_view_through' => '5:1'], 'claimed_view_through', 'Names traffic source 5'];
        yield 'more views than conversions' => [['claimed_conversions' => '3:4', 'claimed_view_through' => '3:5'], 'claimed_view_through', 'view-through (5) is more than its claimed conversions (4)'];
        yield 'click only without views' => [['claimed_conversions' => '3:4', 'click_only' => '1'], 'click_only', 'needs claimed_view_through'];
        yield 'click only with partial views' => [
            ['claimed_conversions' => '3:4,5:7', 'claimed_view_through' => '3:1', 'click_only' => '1'],
            'click_only',
            'Missing: 5',
        ];
        yield 'click only unreadable' => [['claimed_conversions' => '3:4', 'claimed_view_through' => '3:1', 'click_only' => 'maybe'], 'click_only', ''];
        yield 'traffic source filter' => [['claimed_conversions' => '3:4', 'ppc_network_id' => '3'], 'ppc_network_id', 'the claims name the traffic sources'];
        yield 'unknown parameter' => [['claimed_conversions' => '3:4', 'claims' => '3:4'], 'claims', 'Not a parameter of this report'];
        yield 'counting unknown' => [['claimed_conversions' => '3:4', 'counting' => 'all'], 'counting', 'Valid values: every'];
        yield 'counting array' => [['claimed_conversions' => '3:4', 'counting' => ['one']], 'counting', ''];
        yield 'array' => [['claimed_conversions' => '3:4', 'claimed_revenue' => ['3:1']], 'claimed_revenue', ''];
    }

    /**
     * @dataProvider refusals
     * @param array<string, mixed> $params
     */
    public function testRefusesNamingTheParameter(array $params, string $field, string $says): void
    {
        $controller = new PlatformClaimsController(mysqli_init(), 1);
        try {
            $controller->claims($params);
            self::fail('accepted ' . json_encode($params));
        } catch (ValidationException $e) {
            $errors = $e->getFieldErrors();
            self::assertArrayHasKey($field, $errors, $e->getMessage());
            self::assertStringContainsString($says, $errors[$field]);
            self::assertSame(422, $e->getCode());
        }
    }

    public function testReadsEachList(): void
    {
        self::assertSame([3 => 480.0, 5 => 1250.5], PlatformClaimsController::claimList(['c' => '3:480, 5:1250.5'], 'c', true));
        self::assertSame([], PlatformClaimsController::claimList([], 'c', false));
        self::assertSame([7 => 0.0], PlatformClaimsController::claimList(['c' => '7:0'], 'c', true));
    }

    public function testTheTrafficSourceFilterIsNotAParameter(): void
    {
        self::assertNotContains('ppc_network_id', PlatformClaimsController::params());
        self::assertContains('ppc_account_id', PlatformClaimsController::params());
        self::assertContains('period', PlatformClaimsController::params());
        self::assertContains('claimed_conversions', PlatformClaimsController::params());
    }
}
