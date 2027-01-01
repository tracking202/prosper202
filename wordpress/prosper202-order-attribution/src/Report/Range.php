<?php

namespace Prosper202\OrderAttribution\Report;

defined('ABSPATH') || exit;

/** A span of whole days on the store's own calendar. */
final class Range
{
    const DEFAULT_PRESET = '30days';

    /** @var string */
    public $preset;
    /** @var string first day, YYYY-MM-DD */
    public $from;
    /** @var string last day, included */
    public $to;

    private function __construct(string $preset, string $from, string $to)
    {
        $this->preset = $preset;
        $this->from = $from;
        $this->to = $to;
    }

    /** @return array<string, string> */
    public static function presets(): array
    {
        return array(
            'today' => __('Today', 'prosper202-order-attribution'),
            'yesterday' => __('Yesterday', 'prosper202-order-attribution'),
            '7days' => __('Last 7 days', 'prosper202-order-attribution'),
            '30days' => __('Last 30 days', 'prosper202-order-attribution'),
            '90days' => __('Last 90 days', 'prosper202-order-attribution'),
            'month' => __('This month', 'prosper202-order-attribution'),
            'last_month' => __('Last month', 'prosper202-order-attribution'),
            'year' => __('This year', 'prosper202-order-attribution'),
        );
    }

    /** @throws \InvalidArgumentException when there is no such preset */
    public static function preset(string $preset, \DateTimeImmutable $now): self
    {
        $to = $now;
        switch ($preset) {
            case 'today':
                $from = $now;
                break;
            case 'yesterday':
                $from = $to = $now->modify('-1 day');
                break;
            case '7days':
                $from = $now->modify('-6 days');
                break;
            case '30days':
                $from = $now->modify('-29 days');
                break;
            case '90days':
                $from = $now->modify('-89 days');
                break;
            case 'month':
                $from = $now->modify('first day of this month');
                break;
            case 'last_month':
                $from = $now->modify('first day of last month');
                $to = $now->modify('last day of last month');
                break;
            case 'year':
                $from = $now->setDate((int) $now->format('Y'), 1, 1);
                break;
            default:
                throw new \InvalidArgumentException('no such date range: ' . $preset); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- for the log, never a page.
        }
        return new self($preset, $from->format('Y-m-d'), $to->format('Y-m-d'));
    }

    /** @return self|null null when either is not a day, they are the wrong way round, or over ten years apart */
    public static function custom(string $from, string $to): ?self
    {
        if (!self::isDay($from) || !self::isDay($to) || $from > $to) {
            return null;
        }
        $range = new self('custom', $from, $to);
        return $range->days() <= 3660 ? $range : null;
    }

    public static function isDay(string $text): bool
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, new \DateTimeZone('UTC'));
        return $day !== false && $day->format('Y-m-d') === $text;
    }

    /**
     * The moments a span of store days begins and ends, as the tables hold them.
     *
     * @return array{0: string, 1: string} UTC, the second one not included
     */
    public static function bounds(string $from, string $to, \DateTimeZone $zone): array
    {
        $utc = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable($from . ' 00:00:00', $zone);
        $end = (new \DateTimeImmutable($to, $utc))->modify('+1 day')->format('Y-m-d');
        $end = new \DateTimeImmutable($end . ' 00:00:00', $zone);
        return array($start->setTimezone($utc)->format('Y-m-d H:i:s'), $end->setTimezone($utc)->format('Y-m-d H:i:s'));
    }

    public function days(): int
    {
        $utc = new \DateTimeZone('UTC');
        return (int) (new \DateTimeImmutable($this->from, $utc))->diff(new \DateTimeImmutable($this->to, $utc))->days + 1;
    }

    /** "1 Dec 2026 to 30 Dec 2026", in the store's date format. */
    public function words(): string
    {
        $utc = new \DateTimeZone('UTC');
        $day = static function (string $day) use ($utc) {
            return wp_date(get_option('date_format'), (new \DateTimeImmutable($day, $utc))->getTimestamp(), $utc);
        };
        if ($this->from === $this->to) {
            return $day($this->from);
        }
        /* translators: 1: first day, 2: last day */
        return sprintf(__('%1$s to %2$s', 'prosper202-order-attribution'), $day($this->from), $day($this->to));
    }

    /**
     * How a chart of this span is cut: by day, by week or by month, whichever leaves few enough bars to read.
     *
     * @return array<string, string> each store day (YYYY-MM-DD) to the first day of its bar
     */
    public function bars(int $weekStartsOn = 1): array
    {
        $utc = new \DateTimeZone('UTC');
        $count = $this->days();
        $bars = array();
        $day = new \DateTimeImmutable($this->from, $utc);
        for ($i = 0; $i < $count; $i++) {
            $name = $day->format('Y-m-d');
            if ($count <= 92) {
                $bar = $name;
            } elseif ($count <= 400) {
                $bar = $day->modify('-' . (((int) $day->format('w') - $weekStartsOn + 7) % 7) . ' days')->format('Y-m-d');
            } else {
                $bar = $day->format('Y-m-01');
            }
            $bars[$name] = max($bar, $this->from);
            $day = $day->modify('+1 day');
        }
        return $bars;
    }

    /** @return string 'day', 'week' or 'month' */
    public function barSize(): string
    {
        $count = $this->days();
        return $count <= 92 ? 'day' : ($count <= 400 ? 'week' : 'month');
    }
}
