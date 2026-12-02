<?php

declare(strict_types=1);

namespace Tests\Skills;

use PHPUnit\Framework\TestCase;
use Prosper202\Skills\InvalidSkillSettings;
use Prosper202\Skills\SkillSettings;

/** A bad setting is refused by name, never defaulted or coerced (CLAUDE.md #4). */
final class SkillSettingsTest extends TestCase
{
    public function testDefaultsComeFromTheBusinessAndTheAccount(): void
    {
        $s = SkillSettings::read([], 'eur');
        self::assertSame(['business' => 'leads', 'target' => null, 'currency' => 'EUR', 'conversion' => 'lead', 'late_days' => 3, 'week_start' => 'mon'], $s->toArray());
        self::assertSame([], $s->asQuery('EUR'));

        $store = SkillSettings::read(['business' => 'store', 'target' => '2.50', 'currency' => 'gbp', 'late_days' => '0', 'week_start' => 'sun', 'target ' => null] + [], 'USD', ['target ']);
        self::assertSame('2.5', $store->target);
        self::assertSame('purchase', $store->conversion);
        self::assertSame(['business' => 'store', 'target' => '2.5', 'currency' => 'GBP', 'late_days' => '0', 'week_start' => 'sun'], $store->asQuery('USD'));
    }

    public function testAnEmptyFormFieldMeansNotSet(): void
    {
        $s = SkillSettings::read(['business' => '', 'target' => '', 'currency' => '', 'conversion' => '', 'late_days' => '', 'week_start' => ''], 'USD');
        self::assertSame(SkillSettings::read([], 'USD')->toArray(), $s->toArray());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badProvider(): iterable
    {
        yield 'unknown key' => [['budget' => '10'], 'budget'];
        yield 'unknown business' => [['business' => 'charity'], 'business'];
        yield 'business in capitals' => [['business' => 'STORE'], 'business'];
        yield 'target with letters' => [['target' => '12abc'], 'target'];
        yield 'zero target' => [['target' => '0'], 'target'];
        yield 'negative target' => [['target' => '-5'], 'target'];
        yield 'target with a comma' => [['target' => '1,000'], 'target'];
        yield 'target with 5 decimals' => [['target' => '1.00001'], 'target'];
        yield 'target as a list' => [['target' => ['5']], 'target'];
        yield 'target as a number' => [['target' => 5], 'target'];
        yield 'two-letter currency' => [['currency' => 'US'], 'currency'];
        yield 'currency with a digit' => [['currency' => 'US1'], 'currency'];
        yield 'conversion with a tag' => [['conversion' => '<b>lead</b>'], 'conversion'];
        yield 'conversion too long' => [['conversion' => str_repeat('a', 41)], 'conversion'];
        yield 'late days over 90' => [['late_days' => '91'], 'late_days'];
        yield 'late days with a fraction' => [['late_days' => '1.5'], 'late_days'];
        yield 'late days negative' => [['late_days' => '-1'], 'late_days'];
        yield 'week on wednesday' => [['week_start' => 'wed'], 'week_start'];
    }

    /**
     * @dataProvider badProvider
     * @param array<string, mixed> $input
     */
    public function testABadValueIsRefusedByName(array $input, string $field): void
    {
        try {
            SkillSettings::read($input, 'USD');
            self::fail('Read ' . json_encode($input));
        } catch (InvalidSkillSettings $e) {
            self::assertArrayHasKey($field, $e->errors);
            self::assertCount(1, $e->errors);
        }
    }

    public function testEveryBadFieldIsNamedAtOnce(): void
    {
        try {
            SkillSettings::read(['target' => 'x', 'week_start' => 'x', 'currency' => 'x'], 'USD');
            self::fail('Read bad settings');
        } catch (InvalidSkillSettings $e) {
            self::assertSame(['target', 'currency', 'week_start'], array_keys($e->errors));
        }
    }

    public function testAnAccountCurrencyThatIsNotACodeIsAnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SkillSettings::read([], '');
    }
}
