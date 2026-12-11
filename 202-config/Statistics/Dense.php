<?php

declare(strict_types=1);

namespace Prosper202\Statistics;

/** The little dense linear algebra the spline fit needs: Cholesky and its triangular solves. */
final class Dense
{
    /**
     * The lower triangle L with L Lᵀ = $a, or null when $a is not positive definite.
     *
     * @param list<list<float>> $a
     * @return ?list<list<float>>
     */
    public static function cholesky(array $a): ?array
    {
        $n = count($a);
        $l = array_fill(0, $n, array_fill(0, $n, 0.0));
        for ($i = 0; $i < $n; $i++) {
            $li = $l[$i];
            for ($j = 0; $j <= $i; $j++) {
                $lj = $j === $i ? $li : $l[$j];
                $s = $a[$i][$j];
                for ($k = 0; $k < $j; $k++) {
                    $s -= $li[$k] * $lj[$k];
                }
                if ($i === $j) {
                    if (!($s > 0.0)) {
                        return null;
                    }
                    $li[$i] = sqrt($s);
                } else {
                    $li[$j] = $s / $lj[$j];
                }
            }
            $l[$i] = $li;
        }

        return $l;
    }

    /**
     * x with L x = b.
     *
     * @param list<list<float>> $l
     * @param list<float> $b
     * @return list<float>
     */
    public static function solveLower(array $l, array $b): array
    {
        $x = [];
        foreach ($b as $i => $v) {
            for ($k = 0; $k < $i; $k++) {
                $v -= $l[$i][$k] * $x[$k];
            }
            $x[$i] = $v / $l[$i][$i];
        }

        return $x;
    }

    /**
     * x with Lᵀ x = b.
     *
     * @param list<list<float>> $l
     * @param list<float> $b
     * @return list<float>
     */
    public static function solveUpper(array $l, array $b): array
    {
        $n = count($b);
        $x = array_fill(0, $n, 0.0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $v = $b[$i];
            for ($k = $i + 1; $k < $n; $k++) {
                $v -= $l[$k][$i] * $x[$k];
            }
            $x[$i] = $v / $l[$i][$i];
        }

        return $x;
    }

    /**
     * ½ ln det(L Lᵀ).
     *
     * @param list<list<float>> $l
     */
    public static function halfLogDet(array $l): float
    {
        $s = 0.0;
        foreach ($l as $i => $row) {
            $s += log($row[$i]);
        }

        return $s;
    }
}
