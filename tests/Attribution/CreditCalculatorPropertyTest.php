<?php

declare(strict_types=1);

namespace Tests\Attribution;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\CreditCalculator;
use Prosper202\Attribution\Journey;
use Prosper202\Attribution\Model;
use Prosper202\Attribution\ModelConfig;
use Prosper202\Attribution\ModelType;
use Prosper202\Attribution\Touch;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * What one conversion's credits must add up to, under every model and any
 * journey (documentation/invariants/rollup.md, ROLLUP-03 to ROLLUP-08).
 *
 * CreditCalculatorTest holds named cases; these are the rules over
 * generated journeys (any ages, in or out of the lookback, shuffled, equal,
 * after the conversion) and every config ModelConfig accepts, the edges
 * first: weights of 0, 1 and 1e-12, a half-life of a third of a second.
 */
final class CreditCalculatorPropertyTest extends TestCase
{
    private const CONV = 1_700_000_000;

    private const WEIGHTS = [0.0, 1.0, 1e-12, 0.999999999999, 0.5, 1 / 3, 0.4, 0.6, 1e-9, 0.1, 0.9, 0.3, 0.7];
    private const HALF_LIVES = [0.0001, 0.01, 1.0, 7.0, 48.0, 8760.0];
    private const AMOUNTS = [0, 1, 2, 3, 7, 99_999, 100_000, 733_333, 99_999_999_999, -300_000, -1, 12];

    /** @return array{model: Model, ages: list<int>, amount: int} */
    private static function generate(Randomizer $r): array
    {
        $type = ModelType::cases()[$r->getInt(0, count(ModelType::cases()) - 1)];
        $config = [];
        if ($type === ModelType::TIME_DECAY) {
            $config = ['half_life_hours' => $r->getInt(0, 2) > 0
                ? self::HALF_LIVES[$r->getInt(0, count(self::HALF_LIVES) - 1)]
                : $r->getInt(1, 876_000) / 100];
        }
        if ($type === ModelType::POSITION_BASED) {
            $pick = static fn (): float => $r->getInt(0, 2) > 0
                ? self::WEIGHTS[$r->getInt(0, count(self::WEIGHTS) - 1)]
                : $r->getInt(0, 1_000_000) / 1_000_000;
            $first = $pick();
            $last = $pick();
            if ($first + $last > 1.0) {
                $last = max(0.0, 1.0 - $first);
            }
            $config = ['first_weight' => $first, 'last_weight' => $last];
        }
        $lookback = [1, 7, 30, 365][$r->getInt(0, 3)];
        $window = $lookback * 86400;
        $n = $r->getInt(0, 3) > 0 ? $r->getInt(1, 5) : $r->getInt(1, Journey::MAX_TOUCHES);
        $ages = [];
        for ($i = 0; $i < $n; $i++) {
            $ages[] = [0, 1, 3600, 86400, $window, $window + 1, $window - 1, $r->getInt(0, 400 * 86400), -5][$r->getInt(0, 8)];
        }
        rsort($ages);
        if ($r->getInt(0, 5) === 0) {
            $ages = $r->shuffleArray($ages);
        }
        $amount = $r->getInt(0, 3) > 0 ? self::AMOUNTS[$r->getInt(0, count(self::AMOUNTS) - 1)] : $r->getInt(0, 2_000_000_000);

        return [
            'model' => new Model(1, 1, 'm', 'm', $type, ModelConfig::normalize($type, $config), $lookback, Model::STATUS_ACTIVE, false),
            'ages' => array_values($ages),
            'amount' => $amount,
        ];
    }

    /** @param list<int> $ages */
    private static function journey(array $ages): Journey
    {
        $touches = [];
        foreach ($ages as $i => $age) {
            $touches[] = new Touch($i, 100 + $i, self::CONV - $age);
        }

        return new Journey($touches, 365, false, true);
    }

    /**
     * ROLLUP-03, -04, -05: the credits are one conversion exactly, the
     * revenue the amount exactly, every row has credit, no revenue is
     * against the amount's sign, and no touch before the model's lookback is
     * credited but the converting click.
     */
    public function testCreditsAreOneConversionAndItsAmountWhateverTheJourney(): void
    {
        Property::forAll(
            'credits sum to 1, revenue to the amount, none outside the lookback',
            self::generate(...),
            static function (array $case): void {
                ['model' => $model, 'ages' => $ages, 'amount' => $amount] = $case;
                $journey = self::journey($ages);
                $credits = CreditCalculator::credits($model, $journey, self::CONV, $amount);

                $credit = 0;
                $revenue = 0;
                $positions = [];
                foreach ($credits as $c) {
                    $credit += $c->creditUnits;
                    $revenue += $c->revenueUnits;
                    $positions[] = $c->position;
                    self::assertGreaterThan(0, $c->creditUnits, 'a credit row has credit');
                    self::assertTrue($amount >= 0 ? $c->revenueUnits >= 0 : $c->revenueUnits <= 0, 'revenue against the amount\'s sign');
                    self::assertSame($journey->touches[$c->position]->clickId, $c->clickId);
                    if ($c->position !== count($ages) - 1) {
                        self::assertGreaterThanOrEqual(
                            self::CONV - $model->lookbackSeconds(),
                            $journey->touches[$c->position]->clickTime,
                            'a touch before the lookback has credit'
                        );
                    }
                }
                self::assertSame(CreditCalculator::CREDIT_SCALE, $credit);
                self::assertSame($amount, $revenue);
                $sorted = $positions;
                sort($sorted);
                self::assertSame($sorted, $positions, 'oldest first');
                self::assertSame(array_values(array_unique($positions)), $positions, 'one row a touch');

                // Recomputing is the same rows: the worker rewrites credits with these.
                self::assertEquals($credits, CreditCalculator::credits($model, $journey, self::CONV, $amount));
            },
            3000
        );
    }

    /**
     * ROLLUP-07: under time decay a touch never has less credit than an
     * older one, the remainder aside (it goes to the converting click, at
     * most one unit a touch).
     */
    public function testTimeDecayNeverCreditsAnOlderTouchMore(): void
    {
        Property::forAll(
            'time decay is monotone in age',
            static function (Randomizer $r): array {
                $n = $r->getInt(2, Journey::MAX_TOUCHES);
                $ages = [];
                for ($i = 0; $i < $n; $i++) {
                    $ages[] = $r->getInt(0, 30 * 86400);
                }
                rsort($ages);

                return ['ages' => $ages, 'half' => self::HALF_LIVES[$r->getInt(0, count(self::HALF_LIVES) - 1)]];
            },
            static function (array $case): void {
                $model = new Model(1, 1, 'm', 'm', ModelType::TIME_DECAY, ['half_life_hours' => $case['half']], 30, Model::STATUS_ACTIVE, false);
                $units = array_fill(0, count($case['ages']), 0);
                foreach (CreditCalculator::credits($model, self::journey($case['ages']), self::CONV, 0) as $c) {
                    $units[$c->position] = $c->creditUnits;
                }
                for ($i = 1, $n = count($units); $i < $n; $i++) {
                    self::assertGreaterThanOrEqual($units[$i - 1], $units[$i], "touch $i against the one before it");
                }
            },
            1000
        );
    }

    /**
     * ROLLUP-03 on a whole finite domain: linear, first and last touch over
     * every journey length the cap allows, and position-based over every
     * pair of weights on a grid of twentieths (231 pairs) at each length.
     * Every member is run; this is a proof for these, nothing wider.
     */
    public function testEveryLengthAndEveryGridWeightIsOneConversionExactly(): void
    {
        $domain = static function (): \Generator {
            for ($n = 1; $n <= Journey::MAX_TOUCHES; $n++) {
                foreach ([ModelType::LINEAR, ModelType::FIRST_TOUCH, ModelType::LAST_TOUCH] as $type) {
                    yield [$type, [], $n];
                }
                for ($f = 0; $f <= 20; $f++) {
                    for ($l = 0; $f + $l <= 20; $l++) {
                        yield [ModelType::POSITION_BASED, ['first_weight' => $f / 20, 'last_weight' => $l / 20], $n];
                    }
                }
            }
        };
        $checked = Property::exhaust('credits are one conversion and its amount', $domain(), static function (array $member): void {
            [$type, $config, $n] = $member;
            $model = new Model(1, 1, 'm', 'm', $type, ModelConfig::normalize($type, $config), 30, Model::STATUS_ACTIVE, false);
            $credits = CreditCalculator::credits($model, self::journey(range($n - 1, 0)), self::CONV, 733_333);
            self::assertSame(CreditCalculator::CREDIT_SCALE, array_sum(array_map(static fn ($c) => $c->creditUnits, $credits)));
            self::assertSame(733_333, array_sum(array_map(static fn ($c) => $c->revenueUnits, $credits)));
            foreach ($credits as $c) {
                self::assertGreaterThan(0, $c->creditUnits);
                self::assertGreaterThanOrEqual(0, $c->revenueUnits);
            }
            if ($type === ModelType::LINEAR) {
                self::assertCount($n, $credits);
                $share = intdiv(CreditCalculator::CREDIT_SCALE, $n);
                foreach ($credits as $i => $c) {
                    self::assertSame($share + ($i === $n - 1 ? CreditCalculator::CREDIT_SCALE - $share * $n : 0), $c->creditUnits);
                }
            }
        });
        self::assertSame(Journey::MAX_TOUCHES * (3 + 231), $checked);
    }

    /**
     * ROLLUP-06: mulDivFloor() against a reference that splits the other
     * operand (b at 1e4, where the code splits a), so the two share no
     * intermediate. tests/proofs/rollup/muldiv_floor.py proves the code's
     * own formula; this ties the proof's formula to the function.
     */
    public function testMulDivFloorAgreesWithASecondDecomposition(): void
    {
        $edges = [0, 1, 9_999, 10_000, 10_001, 49_999_999, 50_000_000, 99_999_999, 100_000_000];
        Property::forAll(
            'mulDivFloor is the exact quotient',
            static fn (Randomizer $r): array => [
                $r->getInt(0, 2) === 0 ? [0, 1, 9_999, 10_000, 99_999_999_999][$r->getInt(0, 4)] : $r->getInt(0, 99_999_999_999),
                $r->getInt(0, 2) === 0 ? $edges[$r->getInt(0, count($edges) - 1)] : $r->getInt(0, 100_000_000),
                $r->getInt(0, 1) === 1,
            ],
            static function (array $case): void {
                [$a, $b, $halfUp] = $case;
                $scale = CreditCalculator::CREDIT_SCALE;
                // a*b + half = (a*bh + half/1e4)*1e4 + a*bl, each term below 1e15.
                $high = $a * intdiv($b, 10_000) + ($halfUp ? intdiv($scale, 2 * 10_000) : 0);
                $expected = intdiv($high + intdiv($a * ($b % 10_000), 10_000), 10_000);
                self::assertSame($expected, CreditCalculator::mulDivFloor($a, $b, $scale, $halfUp));
            },
            5000
        );
    }

    /**
     * ROLLUP-08: split() hands out exactly the amount with no part against
     * its sign, for any credits apportion() can return (positive units
     * summing to the scale, zeros anywhere).
     */
    public function testSplitHandsOutExactlyTheAmount(): void
    {
        Property::forAll(
            'split parts sum to the amount, none negative',
            static function (Randomizer $r): array {
                $n = $r->getInt(1, Journey::MAX_TOUCHES);
                $weights = [];
                for ($i = 0; $i < $n; $i++) {
                    $weights[] = $r->getInt(0, 3) === 0 ? 0.0 : (float) $r->getInt(1, $r->getInt(0, 1) === 0 ? 3 : 1_000_000_000);
                }
                $amount = $r->getInt(0, 2) === 0 ? $r->getInt(0, 30) : $r->getInt(0, 99_999_999_999);

                return [$weights, $r->getInt(0, 4) === 0 ? -$amount : $amount];
            },
            static function (array $case): void {
                [$weights, $amount] = $case;
                $credits = CreditCalculator::apportion($weights, CreditCalculator::CREDIT_SCALE);
                self::assertSame(CreditCalculator::CREDIT_SCALE, array_sum($credits));
                self::assertGreaterThanOrEqual(0, min($credits));
                $parts = CreditCalculator::split($amount, $credits);
                self::assertSame($amount, array_sum($parts));
                foreach ($parts as $i => $p) {
                    self::assertTrue($amount >= 0 ? $p >= 0 : $p <= 0, 'a part against the amount\'s sign');
                    if ($credits[$i] === 0) {
                        self::assertSame(0, $p, 'revenue without credit');
                    }
                }
            },
            3000
        );
    }
}
