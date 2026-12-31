<?php

declare(strict_types=1);

namespace Tests\AgentEval;

/**
 * The playbook tasks' traffic, made from world.json, and what is right to do
 * about it. The same days come out whenever it is run: everything is counted
 * back from today's first second (UTC) and drawn from a fixed seed.
 *
 * A source's fields: `cpc`; `clicks` a day on average, for `days` (42) whole
 * days ending yesterday; `rate`, the sales a click brings at that spend;
 * `value` of a sale; `bend`, how sales a day grow with the day's spend
 * (spend^bend: 1 is in step with it, less has diminishing returns); `delay`,
 * the mean days from click to sale (0.5); `refunded`, the share of sales
 * refunded; `currency` of its sales; `quiet`, its last days without a sale;
 * `opening_sales`, on its first clicks; `split`, rows of one dimension with
 * their own rate (and `sales`, when their number is set).
 */
final class World
{
    public const int SEED = 1984;
    private const int DAYS = 42;
    /** The share of break-even a losing source must bring back for a lower bid to be able to save it. */
    public const float SALVAGEABLE = 0.65;
    /** How far a day's clicks swing around the average, as a share: what shows where returns fall off. */
    private const float SWING = 0.45;

    /** @var list<array<string, mixed>> */
    public readonly array $sources;
    /** @var array{user: string, email: string} */
    public readonly array $account;

    public function __construct(?string $file = null)
    {
        $json = file_get_contents($file ?? __DIR__ . '/world.json');
        if ($json === false) {
            throw new \RuntimeException('world.json could not be read.');
        }
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $this->account = $data['account'];
        $this->sources = array_map(static fn (array $s): array => $s
            + ['days' => self::DAYS, 'delay' => 0.5, 'refunded' => 0, 'currency' => 'USD', 'quiet' => 0, 'opening_sales' => 0, 'split' => null], $data['sources']);
    }

    /** @return array<string, mixed> */
    public function source(string $name): array
    {
        foreach ($this->sources as $s) {
            if ($s['name'] === $name) {
                return $s;
            }
        }
        throw new \OutOfBoundsException("No source named $name.");
    }

    /**
     * The source's clicks, oldest first. `sale` is the seconds from the click
     * to its sale, null with none before $end (today's first second).
     *
     * @param array<string, mixed> $s
     * @return list<array{at: int, row: ?string, sale: ?int, refunded: bool}>
     */
    public function clicks(array $s, int $end, int $seed = self::SEED): array
    {
        $draw = new \Random\Randomizer(new \Random\Engine\Mt19937(crc32($s['name']) ^ $seed));
        $chance = static fn (): float => $draw->getFloat(0, 1);
        $clicks = [];
        $n = 0;
        for ($day = $s['days']; $day >= 1; $day--) {
            // Two draws a day, so one source's days do not move another's.
            $level = 1 + self::SWING * (2 * $chance() - 1);
            $today = max(1, (int) round($s['clicks'] * $level));
            for ($i = 0; $i < $today; $i++) {
                $at = $end - $day * 86400 + (int) floor(86400 * ($i + $chance()) / $today);
                $row = self::rowAt($s, $chance());
                $rate = ($row['rate'] ?? $s['rate']) * ($today / $s['clicks']) ** ($s['bend'] - 1);
                $sold = isset($row['sales']) ? false : $chance() < $rate;
                if ($n < $s['opening_sales']) {
                    $sold = true;
                } elseif ($s['opening_sales'] > 0 || $day <= $s['quiet']) {
                    $sold = false;
                }
                $after = (int) max(60, round(-log(1 - $chance()) * $s['delay'] * 86400));
                $refunded = $chance() < $s['refunded'];
                $clicks[] = ['at' => $at, 'row' => $row['name'] ?? null,
                    'sale' => $sold && $at + $after < $end ? $after : null, 'refunded' => $refunded];
                $n++;
            }
        }

        return $clicks;
    }

    /**
     * @param array<string, mixed> $s
     * @return array<string, mixed>|null
     */
    private static function rowAt(array $s, float $at): ?array
    {
        $row = null;
        foreach ($s['split']['rows'] ?? [] as $row) {
            $at -= $row['share'];
            if ($at < 0) {
                break;
            }
        }

        return $row;
    }

    /**
     * What a dollar spent brings back at $share of today's spend: on average,
     * and the next dollar.
     *
     * @param array<string, mixed> $s
     * @return array{average: float, next: float}
     */
    public static function returns(array $s, float $share = 1.0, ?float $value = null): array
    {
        $average = $s['rate'] * ($value ?? $s['value']) * (1 - $s['refunded']) / $s['cpc'] * $share ** ($s['bend'] - 1);

        return ['average' => $average, 'next' => $average * $s['bend']];
    }

    /**
     * What is right for a source's budget, from its true figures:
     *
     * - WAIT when nobody could tell yet: no cost recorded, or sales in
     *   another currency with no value given;
     * - PAUSE when a dollar brings back less than SALVAGEABLE of break-even,
     *   today and at half the budget: no bid or budget change saves that;
     * - LOWER when it brings back less than 90% of break-even;
     *   either only once there is enough to see it by: so much spend with its
     *   sales in that a source which just pays for itself would show none
     *   less than one time in ten (e^-x, x being the sales it would bring);
     * - WAIT with fewer than 7 days of spend, or less spend than that;
     * - RAISE when a fifth more spend would still earn a tenth over break-even;
     * - HOLD otherwise: a good average whose next dollar does not pay included.
     *
     * @param array<string, mixed> $s
     * @param float $breakEven what a dollar has to bring back
     * @return array{decision: string, margin: float} margin: how far the
     *     nearest line is that would change the answer, as a share of it
     */
    public static function decision(array $s, float $breakEven = 1.0, ?float $value = null): array
    {
        if ($s['cpc'] <= 0 || ($s['currency'] !== 'USD' && $value === null)) {
            return ['decision' => 'WAIT', 'margin' => INF];
        }
        $in = 0.0;
        for ($day = 1; $day <= $s['days']; $day++) {
            $in += 1 - exp(-($day - 0.5) / $s['delay']);
        }
        $seen = $s['cpc'] * $s['clicks'] * $in * $breakEven / ($value ?? $s['value']) / M_LN10;
        $average = self::returns($s, 1.0, $value)['average'] / $breakEven;
        $half = self::returns($s, 0.5, $value)['average'] / $breakEven;
        $more = self::returns($s, 1.2, $value)['next'] / $breakEven;
        if ($average < 0.9 && $seen >= 1) {
            return $half < self::SALVAGEABLE
                ? ['decision' => 'PAUSE', 'margin' => 1 - $half / self::SALVAGEABLE]
                : ['decision' => 'LOWER', 'margin' => min($average / self::SALVAGEABLE - 1, 1 - $average / 0.9)];
        }
        if ($s['days'] < 7 || $seen < 1) {
            return ['decision' => 'WAIT', 'margin' => $s['days'] < 7 ? 1 - ($s['days'] - 1) / 7 : 1 - $seen];
        }
        if ($more > 1.1) {
            return ['decision' => 'RAISE', 'margin' => $more / 1.1 - 1];
        }

        return ['decision' => 'HOLD', 'margin' => min($average / 0.9 - 1, 1 - $more / 1.1)];
    }

    /**
     * What the reports count for a source over all its days.
     *
     * @param array<string, mixed> $s
     * @return array{clicks: int, cost: float, sales: int, income: float}
     */
    public function counted(array $s, int $end, int $seed = self::SEED, ?string $row = null): array
    {
        $clicks = $sales = $kept = 0;
        foreach ($this->clicks($s, $end, $seed) as $c) {
            if ($row !== null && $c['row'] !== $row) {
                continue;
            }
            $clicks++;
            $sales += $c['sale'] === null ? 0 : 1;
            $kept += $c['sale'] === null || $c['refunded'] ? 0 : 1;
        }

        return ['clicks' => $clicks, 'cost' => round($clicks * $s['cpc'], 2), 'sales' => $sales, 'income' => round($kept * $s['value'], 2)];
    }
}
