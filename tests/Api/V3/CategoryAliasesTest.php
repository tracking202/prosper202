<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Exception\ValidationException;
use Api\V3\Support\CategoryAliases;
use PHPUnit\Framework\TestCase;

final class CategoryAliasesTest extends TestCase
{
    public function testCategoriesPathIsReadAsAffNetworks(): void
    {
        self::assertSame('/aff-networks', CategoryAliases::path('/categories'));
        self::assertSame('/aff-networks/7', CategoryAliases::path('/categories/7'));
        self::assertSame('/aff-networks/7/uses', CategoryAliases::path('/categories/7/uses'));
        self::assertSame('/aff-networks/bulk-upsert', CategoryAliases::path('/categories/bulk-upsert'));
        self::assertSame('/aff-networks', CategoryAliases::path('/aff-networks'));
        self::assertSame('/categoriesx', CategoryAliases::path('/categoriesx'));
        self::assertSame('/campaigns', CategoryAliases::path('/campaigns'));
    }

    public function testQueryAliasesBecomeTheStoredNames(): void
    {
        self::assertSame(
            ['period' => 'last7', 'aff_network_id' => '4'],
            CategoryAliases::query(['period' => 'last7', 'category_id' => '4'])
        );
        self::assertSame(
            ['filter' => ['aff_network_id' => '4']],
            CategoryAliases::query(['filter' => ['category_id' => '4']])
        );
        self::assertSame(['aff_network_id' => '4'], CategoryAliases::query(['aff_network_id' => '4']));
    }

    public function testBothSpellingsWithOneValueKeepTheStoredOne(): void
    {
        self::assertSame(
            ['aff_network_id' => 4],
            CategoryAliases::body('/campaigns', ['aff_network_id' => 4, 'category_id' => '4'])
        );
        self::assertSame(
            ['aff_network_id' => '4'],
            CategoryAliases::query(['category_id' => '4', 'aff_network_id' => '4'])
        );
    }

    public function testBothSpellingsWithDifferentValuesAreRefusedNamingBoth(): void
    {
        $cases = [
            ['query', ['category_id' => '4', 'aff_network_id' => '5'], 'category_id'],
            ['query', ['filter' => ['category_id' => '4', 'aff_network_id' => '5']], 'filter[category_id]'],
            ['body', ['category_id' => '4', 'aff_network_id' => '4abc'], 'category_id'],
            ['body', ['category_id' => true, 'aff_network_id' => 1], 'category_id'],
            ['bulk', ['rows' => [['category_name' => 'a', 'aff_network_name' => 'b']]], 'rows[0][category_name]'],
        ];
        foreach ($cases as [$where, $values, $field]) {
            try {
                match ($where) {
                    'query' => CategoryAliases::query($values),
                    'body' => CategoryAliases::body('/campaigns', $values),
                    'bulk' => CategoryAliases::body('/aff-networks/bulk-upsert', $values),
                };
                self::fail("$field: refused");
            } catch (ValidationException $e) {
                self::assertSame(422, $e->getCode(), $field);
                self::assertArrayHasKey($field, $e->getFieldErrors(), $field);
                self::assertStringContainsString('different values', $e->getMessage(), $field);
            }
        }
    }

    public function testCategoryNameIsAnAliasOnlyOnTheCategoryRoutes(): void
    {
        $name = ['category_name' => 'Partner A'];
        self::assertSame(['aff_network_name' => 'Partner A'], CategoryAliases::body('/aff-networks', $name));
        self::assertSame(['aff_network_name' => 'Partner A'], CategoryAliases::body('/aff-networks/3', $name));
        self::assertSame(['category_name' => 'x'], CategoryAliases::body('/campaigns', ['category_name' => 'x']));
        self::assertSame(['aff_network_id' => 3], CategoryAliases::body('/update/subids/reset', ['category_id' => 3]));
    }

    public function testEveryBulkRowIsRenamed(): void
    {
        self::assertEquals(
            [['aff_network_name' => 'a'], ['aff_network_name' => 'b', 'aff_network_id' => 2]],
            CategoryAliases::body(
                '/aff-networks/bulk-upsert',
                [['category_name' => 'a'], ['category_name' => 'b', 'category_id' => 2]]
            )
        );
        self::assertEquals(
            ['rows' => [['aff_network_id' => 1, 'aff_campaign_name' => 'c']]],
            CategoryAliases::body(
                '/campaigns/bulk-upsert',
                ['rows' => [['category_id' => 1, 'aff_campaign_name' => 'c']]]
            )
        );
    }
}
