<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use PHPUnit\Framework\TestCase;
use Prosper202\Benchmarks\ContributorId;
use Prosper202\Benchmarks\Definition;
use Prosper202\Benchmarks\Definitions\FatigueWear;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\Field;
use Prosper202\Benchmarks\Group;
use Prosper202\Benchmarks\PayloadBuilder;
use Prosper202\Benchmarks\Registry;
use Prosper202\Benchmarks\Rule\Band;
use Prosper202\Benchmarks\Rule\Choice;
use Prosper202\Benchmarks\Rule\Grid;
use Prosper202\Benchmarks\Rule\Keyed;
use Prosper202\Benchmarks\Rule\Nullable;
use Prosper202\Benchmarks\Rule\Rule;

/**
 * What the contract (v2) says is never sent, held over every registered
 * definition (Registry::definitions()), so a tool that plugs in later is
 * held too: names, labels or text of anything, domains, URLs, IPs, ids,
 * emails, exact money, exact counts, dates finer than a month, the
 * account's currency and timezone, and any size band (spend, customers,
 * ads or any other count or total, even as a range).
 *
 * A definition fails when a group or value field's payload name or its
 * source figure's key names one of those (by its words), when a field is
 * made from a size, when a money figure is anything but a price band over a
 * per-unit figure, when a choice can be anything but a short lower-case word
 * or band label, when a grid is wider than a ratio's, when it publishes more
 * than the 5 numeric fields the contract has thresholds for, or when a rule
 * is not one of the bucketing rules. And a built payload of each definition
 * is walked leaf by leaf: every string is one of its closed sets, every
 * number a point of a grid, and no gate or source figure name appears.
 *
 * It reads words, so a figure named innocently that carries a name is not
 * seen here: Choice is the only rule that passes a string, and its values
 * are a closed list fixed in the definition, so no source can put text
 * through it (BucketingTest refuses an unknown value).
 */
final class NeverSentTest extends TestCase
{
    /** Words a field or figure may not carry. */
    private const FORBIDDEN_WORDS = [
        'name', 'names', 'label', 'labels', 'text', 'title', 'titles', 'description', 'note', 'notes', 'comment',
        'domain', 'domains', 'url', 'urls', 'uri', 'link', 'links', 'host', 'hostname', 'referer', 'referrer',
        'ip', 'ips', 'ipv4', 'ipv6', 'address', 'addresses',
        'id', 'ids', 'uuid', 'guid', 'key', 'keys', 'token', 'hash', 'subid', 'email', 'emails', 'mail', 'phone',
        'currency', 'timezone', 'tz', 'zone', 'date', 'dates', 'day', 'days', 'hour', 'hours', 'minute', 'time', 'timestamp', 'datetime',
        'keyword', 'keywords', 'country', 'city', 'region',
    ];

    /** Words that say a figure is a size: an amount of spend or business, or a count. Never sent, not even as a band. */
    private const SIZE_WORDS = [
        'spend', 'cost', 'costs', 'budget', 'sales', 'income', 'profit', 'payout', 'payouts', 'total', 'totals', 'amount', 'volume', 'size',
        'count', 'counts', 'number', 'ads', 'clicks', 'impressions', 'conversions', 'leads', 'customers', 'visitors', 'users',
        'orders', 'installs', 'campaigns', 'graded', 'flags',
    ];

    /** Words that say a figure is money: sent only as a price band over a figure per unit. */
    private const MONEY_WORDS = ['revenue', 'price', 'value', 'money', 'payment', 'payments', 'fee', 'fees'];

    /** Words that say a money figure is a ratio of two amounts, which is no amount. */
    private const RATIO_WORDS = ['kept', 'ratio', 'share', 'rate', 'change', 'churn', 'retention'];

    /** The contract publishes thresholds for up to this many numeric fields (F). */
    private const MAX_STAT_FIELDS = 5;

    public function testEveryRegisteredDefinitionSendsNothingNeverSent(): void
    {
        $definitions = Registry::definitions();
        $this->assertNotEmpty($definitions);
        foreach ($definitions as $definition) {
            $this->assertSame([], self::problems($definition), $definition->tool());
        }
    }

    public function testABuiltPayloadHoldsOnlyClosedWordsAndGridPoints(): void
    {
        $samples = [FatigueWear::TOOL => Figures::fatigue(), PaybackLifetime::TOOL => Figures::payback()];
        foreach (Registry::definitions() as $definition) {
            $this->assertArrayHasKey($definition->tool(), $samples, 'Give every registered definition sample figures here.');
            $payload = PayloadBuilder::contribution($definition, $samples[$definition->tool()], '2026-H2', Group::of('other', 'global'), ContributorId::make());
            $contribution = json_decode($payload->json, true, 512, JSON_THROW_ON_ERROR)['contribution'];
            foreach (['values' => $definition->fields(), 'group' => $definition->groupFields()] as $part => $fields) {
                foreach ($fields as $field) {
                    $this->assertSame([], self::leafProblems($field->rule, $contribution[$part][$field->name], $field->name), $definition->tool());
                }
            }
            $this->assertSame(array_map(static fn (Field $f): string => $f->name, $definition->fields()), array_keys($contribution['values']));
            $this->assertSame(['business_type', 'region', ...array_map(static fn (Field $f): string => $f->name, $definition->groupFields())], array_keys($contribution['group']));
            foreach ([...$definition->gates(), 'days_of_data'] as $gate) {
                $this->assertStringNotContainsString($gate, $payload->json, $definition->tool() . ' sends its gate ' . $gate);
            }
        }
    }

    public function testAPlantedCampaignNameIsCaught(): void
    {
        $planted = self::plant([new Field('campaign_name', 'campaign_name', new Choice(['spring_sale']), 'The campaign')]);
        $problems = self::problems($planted);
        $this->assertNotSame([], $problems);
        $this->assertStringContainsString('campaign_name', implode("\n", $problems));
    }

    /** @return iterable<string, array{Field}> */
    public static function plantedFields(): iterable
    {
        yield 'exact spend on a grid' => [new Field('spend', 'spend', new Grid(0.01, 0, 1e9), 'Spend')];
        yield 'an exact count' => [new Field('ads', 'ads_with_spend', new Grid(1, 0, 1e6), 'Ads')];
        yield 'a spend band' => [new Field('spend_band', 'spend', new Band(['<1k' => 0, '1k-5k' => 1000, '5k+' => 5000], Band::PRICE), 'Spend')];
        yield 'a customers band' => [new Field('customers_band', 'paying_customers', new Band(['20-49' => 20, '50+' => 50], Band::RATIO), 'Customers')];
        yield 'an ads band under an innocent name' => [new Field('scale', 'ads_with_spend', new Band(['5-9' => 5, '10+' => 10], Band::RATIO), 'Scale')];
        yield 'monthly revenue as a ratio' => [new Field('revenue', 'monthly_revenue', new Grid(0.05, 0, 3), 'Revenue')];
        yield 'a ratio band over revenue' => [new Field('revenue_band', 'monthly_revenue_per_customer', new Band(['low' => 0, 'high' => 1000], Band::RATIO), 'Revenue')];
        yield 'a price band over total revenue' => [new Field('price_band', 'monthly_revenue', new Band(['<50' => 0, '50+' => 50], Band::PRICE), 'Revenue')];
        yield 'revenue per customer on a grid' => [new Field('arpu', 'monthly_revenue_per_customer', new Grid(0.01, 0, 5), 'Revenue')];
        yield 'a choice of a URL' => [new Field('landing', 'landing', new Choice(['https://shop.example/a']), 'Page')];
        yield 'a choice of a zone' => [new Field('where', 'where', new Choice(['Europe/Berlin']), 'Where')];
        yield 'the currency' => [new Field('currency', 'currency', new Choice(['usd', 'eur']), 'Currency')];
        yield 'a day' => [new Field('best_day', 'best_day', new Choice(['mon']), 'Best day')];
        yield 'an ip in a nested key' => [new Field('wear', 'wear', new Keyed(['ip' => new Grid(0.01, 0, 1), 'x' => new Grid(0.01, 0, 1)]), 'Wear')];
        yield 'six numeric fields' => [new Field('wear', 'wear', new Keyed(array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f'], new Grid(0.01, 0, 1))), 'Wear')];
        yield 'a rule that passes anything' => [new Field('ratio', 'ratio', new class implements Rule {
            public function bucket(mixed $figure, string $path): mixed
            {
                return $figure;
            }

            public function leaves(): array
            {
                return [];
            }
        }, 'Anything')];
    }

    /** @dataProvider plantedFields */
    public function testEachPlantedShapeIsCaught(Field $field): void
    {
        $this->assertNotSame([], self::problems(self::plant([$field])), $field->name . ' as a value');
        $this->assertNotSame([], self::problems(self::plant([], [$field])), $field->name . ' as a group field');
    }

    /** The clean shapes the planted ones are variations of pass, so each plant is caught for what it plants. */
    public function testTheCleanShapesPass(): void
    {
        $this->assertSame([], self::problems(self::plant(
            [new Field('wear', 'wear', new Keyed(['a' => new Nullable(new Grid(0.02, -0.4, 0.2)), 'b' => new Grid(0.01, 0, 1)]), 'Wear')],
            [new Field('price_band', 'monthly_revenue_per_customer', new Band(['<50' => 0, '50+' => 50], Band::PRICE), 'Price'),
                new Field('source_type', 'source_type', new Choice(['search', 'other']), 'Source')]
        )));
    }

    /**
     * @param list<Field> $fields
     * @param list<Field> $groupFields
     */
    private static function plant(array $fields, array $groupFields = []): Definition
    {
        return new class ($fields, $groupFields) implements Definition {
            /**
             * @param list<Field> $fields
             * @param list<Field> $groupFields
             */
            public function __construct(private array $fields, private array $groupFields)
            {
            }

            public function tool(): string
            {
                return 'planted.tool';
            }

            public function version(): int
            {
                return 1;
            }

            public function title(): string
            {
                return 'Planted';
            }

            public function explanation(): string
            {
                return '';
            }

            public function fields(): array
            {
                return $this->fields;
            }

            public function groupFields(): array
            {
                return $this->groupFields;
            }

            public function gates(): array
            {
                return [];
            }

            public function meetsMinimum(array $figures): bool
            {
                return true;
            }

            public function minimumSentence(): string
            {
                return '';
            }

            public function refuseImpossible(array $values): void
            {
            }
        };
    }

    /** @return list<string> */
    public static function problems(Definition $definition): array
    {
        $problems = [];
        foreach ([...$definition->groupFields(), ...$definition->fields()] as $field) {
            foreach (['payload field' => $field->name, 'source figure' => $field->from] as $what => $name) {
                foreach (self::words($name) as $word) {
                    if (in_array($word, self::FORBIDDEN_WORDS, true)) {
                        $problems[] = $definition->tool() . ': ' . $what . ' ' . $name . ' names "' . $word . '", which is never sent';
                    }
                    if (in_array($word, self::SIZE_WORDS, true)) {
                        $problems[] = $definition->tool() . ': ' . $what . ' ' . $name . ' names "' . $word . '", a size, which is never sent, not even as a band';
                    }
                }
            }
            $problems = [...$problems, ...self::ruleProblems($definition->tool() . ': ' . $field->name, $field->rule)];
            $band = self::bandOf($field->rule);
            $isMoney = array_intersect(self::words($field->from), self::MONEY_WORDS) !== []
                && array_intersect(self::words($field->from), self::RATIO_WORDS) === [];
            $perUnit = in_array('per', self::words($field->from), true);
            if ($isMoney && ($band === null || $band->kind !== Band::PRICE || !$perUnit)) {
                $problems[] = $definition->tool() . ': ' . $field->name . ' is made from ' . $field->from
                    . ', money, and is not a price band over a figure per unit';
            }
            if ($band !== null && $band->kind === Band::PRICE && (!$isMoney || !$perUnit)) {
                $problems[] = $definition->tool() . ': ' . $field->name . ' is a price band over ' . $field->from
                    . ', which is not money per unit';
            }
        }
        foreach ($definition->groupFields() as $field) {
            if (!$field->rule instanceof Choice && !$field->rule instanceof Band) {
                $problems[] = $definition->tool() . ': group field ' . $field->name . ' is not a closed choice or a band';
            }
        }
        $statFields = PayloadBuilder::statFields($definition);
        if (count($statFields) > self::MAX_STAT_FIELDS) {
            $problems[] = $definition->tool() . ': ' . count($statFields) . ' numeric fields; the contract has thresholds for up to ' . self::MAX_STAT_FIELDS;
        }

        return $problems;
    }

    /** @return list<string> */
    private static function ruleProblems(string $where, Rule $rule): array
    {
        $problems = [];
        if ($rule instanceof Nullable) {
            return self::ruleProblems($where, $rule->inner);
        }
        if ($rule instanceof Keyed) {
            foreach ($rule->keys as $key => $inner) {
                foreach (self::words((string) $key) as $word) {
                    if (in_array($word, self::FORBIDDEN_WORDS, true) || in_array($word, self::SIZE_WORDS, true)) {
                        $problems[] = $where . '.' . $key . ' names "' . $word . '", which is never sent';
                    }
                }
                $problems = [...$problems, ...self::ruleProblems($where . '.' . $key, $inner)];
            }

            return $problems;
        }
        if ($rule instanceof Choice) {
            return self::choiceProblems($where, $rule->allowed);
        }
        if ($rule instanceof Band) {
            return self::choiceProblems($where, array_map('strval', array_keys($rule->lowerBounds)));
        }
        if ($rule instanceof Grid) {
            return is_finite($rule->min) && is_finite($rule->max) && $rule->max - $rule->min <= 10
                ? [] : [$where . ': a grid over ' . $rule->min . ' to ' . $rule->max . ' is not a ratio'];
        }

        return [$where . ': ' . get_class($rule) . ' is not one of the bucketing rules'];
    }

    /**
     * @param list<string> $allowed
     * @return list<string>
     */
    private static function choiceProblems(string $where, array $allowed): array
    {
        $problems = [];
        foreach ($allowed as $value) {
            // Lower-case words, or a band label of digits, signs and k.
            if (preg_match('/^(?:[a-z][a-z0-9_]{0,31}|[<>]?[-0-9.]+k?(?:%|\+)?(?:(?:-|\.\.)[-0-9.]+k?%?)?)$/D', $value) !== 1) {
                $problems[] = $where . ': "' . $value . '" is not a short word or a band label';
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function leafProblems(Rule $rule, mixed $value, string $path): array
    {
        if ($value === null) {
            return $rule instanceof Nullable ? [] : [$path . ' is null where its rule does not allow it'];
        }
        if ($rule instanceof Nullable) {
            return self::leafProblems($rule->inner, $value, $path);
        }
        if ($rule instanceof Keyed) {
            $problems = [];
            foreach ($rule->keys as $key => $inner) {
                $problems = [...$problems, ...self::leafProblems($inner, $value[$key] ?? null, $path . '.' . $key)];
            }

            return array_diff(array_keys($value), array_keys($rule->keys)) === [] ? $problems : [...$problems, $path . ' has a key it does not declare'];
        }
        if ($rule instanceof Choice) {
            return in_array($value, $rule->allowed, true) ? [] : [$path . ' is not one of its choices'];
        }
        if ($rule instanceof Band) {
            return array_key_exists($value, $rule->lowerBounds) ? [] : [$path . ' is not one of its bands'];
        }
        if ($rule instanceof Grid) {
            return (is_float($value) || is_int($value)) && $rule->holds((float) $value) ? [] : [$path . ' is not a point of its grid'];
        }

        return [$path . ' has no bucketing rule'];
    }

    private static function bandOf(Rule $rule): ?Band
    {
        if ($rule instanceof Nullable) {
            return self::bandOf($rule->inner);
        }

        return $rule instanceof Band ? $rule : null;
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $name))) ?: [];

        return array_values(array_filter($words, static fn (string $w): bool => $w !== ''));
    }
}
