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
use Prosper202\Benchmarks\Rule\NullAs;
use Prosper202\Benchmarks\Rule\Rule;
use Prosper202\Benchmarks\Rule\Series;

/**
 * What the contract says is never sent, held over every registered
 * definition (Registry::definitions()), so a tool that plugs in later is
 * held too: names, labels or text of anything, domains, URLs, IPs, ids,
 * emails, exact money, exact counts above 9, dates finer than a month, the
 * account's currency and timezone.
 *
 * A definition fails when a field's payload name or its source figure's key
 * names one of those (by its words), when a figure whose key says it is an
 * amount or a count is not replaced by a band, when a count band above 9 is
 * one value wide, when a choice can be anything but a short lower-case word
 * or band label, or when a rule is not one of the bucketing rules. And a
 * built payload of each definition is walked leaf by leaf: every string is
 * one of its closed sets, every number a point of a grid.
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

    /** Words that say a figure is an amount of money or a count, which only a band may carry. */
    private const AMOUNT_WORDS = [
        'spend', 'cost', 'costs', 'revenue', 'income', 'profit', 'payout', 'amount', 'price', 'value', 'sales', 'budget',
        'count', 'number', 'total', 'ads', 'clicks', 'impressions', 'conversions', 'leads', 'customers', 'visitors', 'graded', 'orders',
    ];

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
            $payload = PayloadBuilder::contribution($definition, $samples[$definition->tool()], '2026-11', Group::of('other', 'global'), ContributorId::make());
            $values = json_decode($payload->json, true, 512, JSON_THROW_ON_ERROR)['contribution']['values'];
            foreach ($definition->fields() as $field) {
                $this->assertSame([], self::leafProblems($field->rule, $values[$field->name], $field->name), $definition->tool());
            }
            $this->assertSame(array_map(static fn (Field $f): string => $f->name, $definition->fields()), array_keys($values));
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
        yield 'an exact count' => [new Field('ads_band', 'ads_with_spend', new Grid(1, 0, 1e6), 'Ads')];
        yield 'a count band one value wide above 9' => [new Field('ads_band', 'ads_with_spend', new Band(['5-9' => 5, '10' => 10, '11+' => 11], Band::COUNT), 'Ads')];
        yield 'a ratio band over money' => [new Field('spend_band', 'spend', new Band(['low' => 0, 'high' => 1000], Band::RATIO), 'Spend')];
        yield 'a choice of a URL' => [new Field('landing', 'landing', new Choice(['https://shop.example/a']), 'Page')];
        yield 'a choice of a zone' => [new Field('where', 'where', new Choice(['Europe/Berlin']), 'Where')];
        yield 'the currency' => [new Field('currency', 'currency', new Choice(['usd', 'eur']), 'Currency')];
        yield 'a day' => [new Field('best_day', 'best_day', new Choice(['mon']), 'Best day')];
        yield 'an ip in a nested key' => [new Field('wear', 'wear', new Keyed(['ip' => new Grid(0.01, 0, 1), 'x' => new Grid(0.01, 0, 1)]), 'Wear')];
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
        $this->assertNotSame([], self::problems(self::plant([$field])), $field->name);
    }

    /**
     * @param list<Field> $fields
     */
    private static function plant(array $fields): Definition
    {
        return new class ($fields) implements Definition {
            /** @param list<Field> $fields */
            public function __construct(private array $fields)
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
        foreach ($definition->fields() as $field) {
            foreach (['payload field' => $field->name, 'source figure' => $field->from] as $what => $name) {
                foreach (self::words($name) as $word) {
                    if (in_array($word, self::FORBIDDEN_WORDS, true)) {
                        $problems[] = $definition->tool() . ': ' . $what . ' ' . $name . ' names "' . $word . '", which is never sent';
                    }
                }
            }
            $problems = [...$problems, ...self::ruleProblems($definition->tool() . ': ' . $field->name, $field->rule)];
            if (array_intersect(self::words($field->from), self::AMOUNT_WORDS) !== []) {
                $band = self::bandOf($field->rule);
                if ($band === null || !in_array($band->kind, [Band::MONEY, Band::COUNT], true)) {
                    $problems[] = $definition->tool() . ': ' . $field->name . ' is made from ' . $field->from
                        . ', an amount or count, and is not a money or count band';
                }
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function ruleProblems(string $where, Rule $rule): array
    {
        $problems = [];
        if ($rule instanceof Nullable || $rule instanceof NullAs) {
            if ($rule instanceof NullAs) {
                $problems = [...$problems, ...self::choiceProblems($where, [$rule->none])];
            }

            return [...$problems, ...self::ruleProblems($where, $rule->inner)];
        }
        if ($rule instanceof Keyed) {
            foreach ($rule->keys as $key => $inner) {
                foreach (self::words((string) $key) as $word) {
                    if (in_array($word, self::FORBIDDEN_WORDS, true)) {
                        $problems[] = $where . '.' . $key . ' names "' . $word . '", which is never sent';
                    }
                }
                $problems = [...$problems, ...self::ruleProblems($where . '.' . $key, $inner)];
            }

            return $problems;
        }
        if ($rule instanceof Series) {
            return $rule->count > 31 ? [$where . ' is a list of ' . $rule->count . ', longer than a month of days']
                : self::ruleProblems($where . '[]', $rule->each);
        }
        if ($rule instanceof Choice) {
            return self::choiceProblems($where, $rule->allowed);
        }
        if ($rule instanceof Band) {
            $problems = self::choiceProblems($where, array_map('strval', array_keys($rule->lowerBounds)));
            if ($rule->kind === Band::COUNT) {
                $bounds = array_values($rule->lowerBounds);
                for ($i = 0; $i < count($bounds) - 1; $i++) {
                    if ($bounds[$i] > 9 && $bounds[$i + 1] - $bounds[$i] < 2) {
                        $problems[] = $where . ': the count band from ' . $bounds[$i] . ' is one value wide, an exact count above 9';
                    }
                }
            }

            return $problems;
        }
        if ($rule instanceof Grid) {
            return is_finite($rule->min) && is_finite($rule->max) && $rule->max - $rule->min <= 10
                ? [] : [$where . ': a grid over ' . $rule->min . ' to ' . $rule->max . ' is not a ratio; amounts go in bands'];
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
        if ($rule instanceof NullAs) {
            return $value === $rule->none ? [] : self::leafProblems($rule->inner, $value, $path);
        }
        if ($rule instanceof Keyed) {
            $problems = [];
            foreach ($rule->keys as $key => $inner) {
                $problems = [...$problems, ...self::leafProblems($inner, $value[$key] ?? null, $path . '.' . $key)];
            }

            return array_diff(array_keys($value), array_keys($rule->keys)) === [] ? $problems : [...$problems, $path . ' has a key it does not declare'];
        }
        if ($rule instanceof Series) {
            $problems = [];
            foreach ($value as $i => $each) {
                $problems = [...$problems, ...self::leafProblems($rule->each, $each, $path . '.' . $i)];
            }

            return $problems;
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
        if ($rule instanceof Nullable || $rule instanceof NullAs) {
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
