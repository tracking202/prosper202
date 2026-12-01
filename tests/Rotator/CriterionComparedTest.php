<?php

declare(strict_types=1);

namespace Tests\Rotator;

use PHPUnit\Framework\TestCase;
use Prosper202\Rotator\CountryNames;
use Prosper202\Rotator\Criterion;
use Prosper202\Rotator\CriterionMatcher;
use Prosper202\Rotator\VisitorFacts;
use Random\Randomizer;
use Tests\Support\Property;
use Tests\Support\SourceScan;

/**
 * A criterion's value in its three forms, as typed, as the writers store
 * it (Criterion::stored()) and as two installs' rules are compared
 * (Criterion::compared()), all send the same visitors the same way
 * (documentation/invariants/rotator.md, ROTATOR-05 to ROTATOR-09).
 *
 * A sync compared a value as typed, so a rule stored before the writers
 * normalized values read as changed after every sync. compared() is what
 * replaced that, and go-cli's criterionCompared() holds to the same pairs
 * (tests/fixtures/rotator-criterion-values.json).
 */
final class CriterionComparedTest extends TestCase
{
    private const VECTORS = 'tests/fixtures/rotator-criterion-values.json';

    /** Every type whose visitor the test can state without a lookup. */
    private const TYPES = ['country', 'device', 'ip', 'browser', 'platform', 'c1', 'utm_source', 't202kw', 'eu'];

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function pairs(): iterable
    {
        $json = file_get_contents(SourceScan::repoRoot() . '/' . self::VECTORS);
        self::assertIsString($json, self::VECTORS . ' was not read');
        $pairs = json_decode($json, true, 16, JSON_THROW_ON_ERROR)['compared'];
        self::assertGreaterThanOrEqual(20, count($pairs));
        foreach ($pairs as $pair) {
            yield $pair['type'] . ' ' . json_encode($pair['a']) . ' and ' . json_encode($pair['b']) . ': ' . $pair['why']
                => [$pair['type'], $pair['a'], $pair['b'], $pair['same']];
        }
    }

    /** @dataProvider pairs */
    public function testTwoValuesCompareAsOneWhenTheVectorsSaySo(string $type, string $a, string $b, bool $same): void
    {
        self::assertSame($same, Criterion::compared($type, $a) === Criterion::compared($type, $b));
    }

    /** @return list<VisitorFacts> visitors that between them tell the test's values apart */
    private static function visitors(): array
    {
        $visitors = [];
        $never = static fn (): ?bool => null;
        foreach ([['United States', 'US'], ['Germany', 'DE'], ['', '']] as [$country, $code]) {
            foreach ([['mobile', '203.0.113.5', 'Chrome', 'Android', 'a'], ['Desktop', '2001:db8::77', 'firefox', 'Windows', 'B']] as $v) {
                $visitors[] = new VisitorFacts(
                    $v[1],
                    ['country' => $country, 'country_code' => $code, 'is_european_union' => $code === 'DE'],
                    null,
                    $v[3],
                    $v[0],
                    $v[2],
                    ['c1' => $v[4], 'utm_source' => $v[4]],
                    $v[4],
                    null,
                    $never,
                    $never,
                );
            }
        }

        return $visitors;
    }

    /** A value of a type, from the spellings writers have stored and people type. */
    private static function value(Randomizer $r, string $type): string
    {
        $from = [
            'country' => ['US', 'us', 'United States(US)', 'USA(US)', 'DE', 'Germany(DE)', 'de', 'Germany', 'germany', 'uk',
                'Deutschland(DE)', 'XX', 'France(FR)', '()', 'ALL', 'all', '', 'Germany?', 'usa', 'Narnia', 'uk(UK)', 'Germany()'],
            'device' => ['mobile', 'Mobile', 'MOBILE', 'desktop', 'Desktop', 'bot', 'tablet', 'ALL', 'All', ''],
            'ip' => ['203.0.113.5', ' 203.0.113.5', '2001:DB8::77', '2001:db8:0:0::77', '2001:db8::77', '198.51.100.1',
                '::ffff:203.0.113.5', 'ALL', 'all', ''],
            'eu' => ['true', 'TRUE', 'false', 'Unknown', 'ALL', ''],
        ][$type] ?? ['a', 'A', 'B', 'b', 'Chrome', 'chrome', 'firefox', 'Android', 'Windows', 'ALL', 'aLL', '', ' a '];
        $values = [];
        for ($n = $r->getInt(1, 3), $i = 0; $i < $n; $i++) {
            $values[] = $from[$r->getInt(0, count($from) - 1)];
        }

        return implode([',', ', ', ' ,'][$r->getInt(0, 2)], $values);
    }

    /** @return list<bool> what each visitor meets under is, then under is_not */
    private static function verdicts(string $type, string $value): array
    {
        $out = [];
        foreach (self::visitors() as $visitor) {
            $out[] = CriterionMatcher::criterion($type, 'is', $value, $visitor);
            $out[] = CriterionMatcher::criterion($type, 'is_not', $value, $visitor);
        }

        return $out;
    }

    public function testStoringAValueTwiceStoresItOnceAndComparingItTwiceComparesItOnce(): void
    {
        Property::forAll(
            'stored() and compared() are canonical forms: applied to their own answer they change nothing',
            static function (Randomizer $r): array {
                $type = self::TYPES[$r->getInt(0, count(self::TYPES) - 1)];

                return [$type, self::value($r, $type)];
            },
            static function (array $input): void {
                [$type, $value] = $input;
                $stored = Criterion::stored($type, $value);
                self::assertSame($stored, Criterion::stored($type, $stored));
                $compared = Criterion::compared($type, $value);
                self::assertSame($compared, Criterion::compared($type, $compared));
            },
            2000
        );
    }

    public function testValuesThatCompareAsOneSendEveryVisitorTheSameWay(): void
    {
        Property::forAll(
            'two values with one compared form match the same visitors, under is and under is_not',
            static function (Randomizer $r): array {
                $type = self::TYPES[$r->getInt(0, count(self::TYPES) - 1)];

                return [$type, self::value($r, $type), self::value($r, $type)];
            },
            static function (array $input): void {
                [$type, $a, $b] = $input;
                self::assertSame(self::verdicts($type, $a), self::verdicts($type, Criterion::compared($type, $a)));
                if (Criterion::compared($type, $a) === Criterion::compared($type, $b)) {
                    self::assertSame(self::verdicts($type, $a), self::verdicts($type, $b));
                }
            },
            4000
        );
    }

    public function testAStoredValueComparesAsTheValueTypedUnlessStoringItRenamedACountry(): void
    {
        Property::forAll(
            'compared(stored(v)) is compared(v), so a rule a sync wrote compares as its source',
            static function (Randomizer $r): array {
                $type = self::TYPES[$r->getInt(0, count(self::TYPES) - 1)];

                return [$type, self::value($r, $type)];
            },
            static function (array $input): void {
                [$type, $value] = $input;
                if (Criterion::refusal($type, $value) !== null) {
                    return;
                }
                $values = Criterion::values($value);
                $renamed = $type === 'country' && !Criterion::matchesEveryone($values) && array_filter(
                    $values,
                    static fn (string $v): bool => Criterion::countryCode($v) !== Criterion::countryCode(Criterion::stored('country', $v))
                ) !== [];
                if ($renamed) {
                    // "Germany" is stored as Germany(DE) and "uk" as United Kingdom(GB): the
                    // redirects match the typed ones to nobody (ROTATOR-09).
                    return;
                }
                self::assertSame(Criterion::compared($type, $value), Criterion::compared($type, Criterion::stored($type, $value)));
            },
            4000
        );
    }

    public function testASyncedValueIsStoredAsWhatItsSourceMatches(): void
    {
        Property::forAll(
            'stored(synced(v)) matches the visitors v matches and compares as v, so a sync converges and moves no visitor (ROTATOR-09)',
            static function (Randomizer $r): array {
                $type = self::TYPES[$r->getInt(0, count(self::TYPES) - 1)];

                return [$type, self::value($r, $type)];
            },
            static function (array $input): void {
                [$type, $value] = $input;
                if (Criterion::refusal($type, $value) !== null) {
                    return;
                }
                $stored = Criterion::stored($type, Criterion::synced($type, $value));
                self::assertSame(Criterion::compared($type, $value), Criterion::compared($type, $stored));
                self::assertSame(self::verdicts($type, $value), self::verdicts($type, $stored));
                self::assertSame($stored, Criterion::stored($type, $stored), 'and a second sync stores it again unchanged');
            },
            4000
        );
    }

    /**
     * Every country typed without its code that the writers would name: each
     * name of CountryNames in three cases, and each other name people type
     * (CountryNames::ALSO) in two. The redirects match each to nobody; a sync
     * sends it in a form the target keeps and that matches nobody of the
     * 250 countries, and the page and the API say which country it meant.
     */
    public function testEveryCountryTypedWithoutItsCodeIsSyncedAsNobodyAndNamedAsMeant(): void
    {
        $also = (new \ReflectionClassConstant(CountryNames::class, 'ALSO'))->getValue();
        $never = static fn (): ?bool => null;
        $visitors = [];
        foreach (CountryNames::BY_CODE as $code => $name) {
            $visitors[] = new VisitorFacts('203.0.113.5', ['country' => $name, 'country_code' => $code], null, '', 'desktop', '', [], '', null, $never, $never);
        }
        $forms = static function () use ($also): iterable {
            foreach (CountryNames::BY_CODE as $code => $name) {
                foreach ([$name, mb_strtoupper($name), mb_strtolower($name)] as $form) {
                    yield [$code, $form];
                }
            }
            foreach ($also as $typed => $code) {
                foreach ([$typed, strtolower($typed)] as $form) {
                    yield [$code, $form];
                }
            }
        };

        $checked = Property::exhaust(
            'a country typed without its code matches nobody, before a sync and after it, and is named as meant',
            $forms(),
            static function (array $input) use ($visitors): void {
                [$code, $typed] = $input;
                $sent = Criterion::synced('country', $typed);
                $stored = Criterion::stored('country', $sent);
                self::assertSame($sent, $stored, 'the target keeps the form a sync sends');
                self::assertSame(Criterion::compared('country', $typed), Criterion::compared('country', $stored));
                self::assertSame(CountryNames::value($code), Criterion::meantCountry($typed));
                self::assertSame(CountryNames::value($code), Criterion::meantCountry($stored));
                foreach ($visitors as $visitor) {
                    self::assertFalse(CriterionMatcher::criterion('country', 'is', $typed, $visitor));
                    self::assertFalse(CriterionMatcher::criterion('country', 'is', $stored, $visitor));
                }
            }
        );

        self::assertSame(250 * 3 + count($also) * 2, $checked);
    }

    public function testEveryCountryInEveryFormThatNamesItsCodeIsOneCountry(): void
    {
        $forms = static function (): iterable {
            foreach (CountryNames::BY_CODE as $code => $name) {
                foreach ([$code, strtolower($code), ucfirst(strtolower($code)), "$name($code)", "$name(" . strtolower($code) . ')', "x($code)"] as $form) {
                    yield [$code, $form];
                }
            }
        };

        $checked = Property::exhaust(
            'a country value that names a code is stored as Name(CC) or kept, and compares as the code',
            $forms(),
            static function (array $input): void {
                [$code, $form] = $input;
                self::assertSame($code, Criterion::compared('country', $form));
                $stored = Criterion::stored('country', $form);
                self::assertSame($code, Criterion::countryCode($stored));
                self::assertSame($code, Criterion::compared('country', $stored));
                self::assertSame($stored, Criterion::stored('country', $stored));
            }
        );

        self::assertSame(250 * 6, $checked);
    }

    public function testIsAndIsNotSplitTheVisitorsBetweenThem(): void
    {
        // Every type the visitor here has a fact for: is and is_not each
        // take the visitors the other leaves, unless the value is ALL.
        Property::forAll(
            'a visitor meets exactly one of "is v" and "is_not v", and both when v holds ALL',
            static function (Randomizer $r): array {
                $type = self::TYPES[$r->getInt(0, count(self::TYPES) - 1)];

                return [$type, self::value($r, $type)];
            },
            static function (array $input): void {
                [$type, $value] = $input;
                $everyone = Criterion::matchesEveryone(Criterion::values($value));
                foreach (array_chunk(self::verdicts($type, $value), 2) as [$is, $isNot]) {
                    self::assertSame($everyone ? [true, true] : [true], array_values(array_filter([$is, $isNot])));
                }
            },
            4000
        );
    }
}
