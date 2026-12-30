<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use InvalidArgumentException;

/**
 * Paired losses on past units the candidate was not fitted on: unit i is
 * scored once with the expert default and once with the learned value, lower
 * is better. Units must be close to independent (whole weeks or cut-off dates
 * far enough apart), because the gate treats them as such.
 */
final class Backtest
{
    /** @var list<float> */
    public readonly array $lossDefault;
    /** @var list<float> */
    public readonly array $lossLearned;

    /**
     * @param list<int|float> $lossDefault
     * @param list<int|float> $lossLearned
     */
    public function __construct(
        array $lossDefault,
        array $lossLearned,
        public readonly string $unit,
        public readonly string $metric,
    ) {
        if (!array_is_list($lossDefault) || !array_is_list($lossLearned) || count($lossDefault) !== count($lossLearned)) {
            throw new InvalidArgumentException('Backtest needs two lists with one learned loss per default loss: '
                . count($lossDefault) . ' vs ' . count($lossLearned));
        }
        $this->lossDefault = self::finite($lossDefault, 'default');
        $this->lossLearned = self::finite($lossLearned, 'learned');
    }

    /**
     * @param list<mixed> $list
     * @return list<float>
     */
    private static function finite(array $list, string $which): array
    {
        $out = [];
        foreach ($list as $i => $v) {
            if ((!is_int($v) && !is_float($v)) || !is_finite((float) $v)) {
                throw new InvalidArgumentException("Backtest {$which} loss {$i} is not a finite number");
            }
            $out[] = (float) $v;
        }

        return $out;
    }

    public function units(): int
    {
        return count($this->lossDefault);
    }
}
