<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\Learning\FatigueLearner;
use Prosper202\Report\Fatigue\Learning\FatigueLearningStore;

final class FatigueLearningStoreTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function stored(?array $raw, array $forecasts): array
    {
        return ['version' => FatigueLearner::VERSION, 'basis' => 'default', 'secret' => 'their_ad',
            'observation' => ['raw' => $raw, 'forecasts' => $forecasts]];
    }

    private static function raw(): array
    {
        return ['samples' => 60, 'lphi' => [1.3, 0.002], 'tau2' => [0.0009, 1e-7],
            'weekday' => [array_fill(0, 7, 0.1), array_fill(0, 7, 0.001)], 'phi_weight' => 12.0];
    }

    public function testAnotherAccountsObservationIsReadAloneWithItsInfinities(): void
    {
        $json = (string) json_encode(self::stored(self::raw(), [[3.0, 'INF', 'INF'], [2, 4, 3]]), JSON_PRESERVE_ZERO_FRACTION);
        [$seen, $fault] = FatigueLearningStore::foreignObservation($json);
        self::assertNull($fault);
        self::assertSame(['raw', 'forecasts'], array_keys($seen));
        self::assertSame([3.0, INF, INF], $seen['forecasts'][0]);
        self::assertSame(self::raw(), $seen['raw']);
        // Too few samples to estimate: no raw, no forecasts.
        self::assertSame([['raw' => null, 'forecasts' => []], null],
            FatigueLearningStore::foreignObservation((string) json_encode(self::stored(null, []))));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function malformed(): array
    {
        $with = static function (string $key, mixed $value): string {
            $raw = self::raw();
            $raw[$key] = $value;

            return (string) json_encode(self::stored($raw, []));
        };

        return [
            'not JSON' => ['{not json', 'result'],
            'another version' => [(string) json_encode(['version' => FatigueLearner::VERSION + 1]), 'result'],
            'no observation' => [(string) json_encode(['version' => FatigueLearner::VERSION]), 'observation'],
            'raw missing' => [(string) json_encode(['version' => FatigueLearner::VERSION, 'observation' => ['forecasts' => []]]), 'observation.raw'],
            'samples a string' => [$with('samples', '60'), 'observation.raw.samples'],
            'lphi one number' => [$with('lphi', [1.3]), 'observation.raw.lphi'],
            'tau2 infinite' => [$with('tau2', ['INF', 0.1]), 'observation.raw.tau2'],
            'phi_weight missing' => [$with('phi_weight', null), 'observation.raw.phi_weight'],
            'weekday six days' => [$with('weekday', [array_fill(0, 6, 0.1), array_fill(0, 6, 0.1)]), 'observation.raw.weekday'],
            'forecasts an object' => [(string) json_encode(self::stored(null, ['a' => [1, 2, 3]])), 'observation.forecasts'],
            'a forecast of two' => [(string) json_encode(self::stored(null, [[1.0, 2.0]])), 'observation.forecasts'],
            'a forecast with a word' => [(string) json_encode(self::stored(null, [[1.0, 2.0, 'soon']])), 'observation.forecasts'],
        ];
    }

    /** @dataProvider malformed */
    public function testAMalformedRowNamesTheFirstFieldThatFailed(string $json, string $field): void
    {
        self::assertSame([null, $field], FatigueLearningStore::foreignObservation($json));
    }
}
