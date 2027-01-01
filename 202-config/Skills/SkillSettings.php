<?php

declare(strict_types=1);

namespace Prosper202\Skills;

/**
 * What a skill is tailored to: the kind of business, the target, the
 * currency, the conversion that counts, how late sales arrive and the day a
 * week starts. Every value is read strictly; a bad one is refused by name
 * (InvalidSkillSettings), never defaulted (CLAUDE.md #4).
 */
final class SkillSettings
{
    public const KEYS = ['business', 'target', 'currency', 'conversion', 'late_days', 'week_start'];

    /** label, how results are judged (cpa or roas), the conversion's default word */
    public const BUSINESSES = [
        'leads' => ['label' => 'Lead generation', 'metric' => 'cpa', 'conversion' => 'lead'],
        'store' => ['label' => 'Online store', 'metric' => 'roas', 'conversion' => 'purchase'],
        'saas' => ['label' => 'SaaS sign-ups', 'metric' => 'cpa', 'conversion' => 'trial'],
        'app' => ['label' => 'App installs', 'metric' => 'cpa', 'conversion' => 'install'],
    ];

    public const DEFAULT_BUSINESS = 'leads';
    public const DEFAULT_LATE_DAYS = 3;
    public const MAX_LATE_DAYS = 90;
    public const WEEK_STARTS = ['mon', 'sun'];

    private function __construct(
        public readonly string $business,
        public readonly ?string $target,
        public readonly string $currency,
        public readonly string $conversion,
        public readonly int $lateDays,
        public readonly string $weekStart,
    ) {
    }

    /**
     * Settings from a request's or a form's values. Absent or '' takes the
     * default; the currency's default is the account's.
     *
     * @param array<string, mixed> $input
     * @param list<string> $alsoAccepted other keys the caller reads itself
     * @throws InvalidSkillSettings naming every bad field
     */
    public static function read(array $input, string $accountCurrency, array $alsoAccepted = []): self
    {
        $errors = [];
        foreach (array_keys($input) as $key) {
            if (!in_array($key, self::KEYS, true) && !in_array($key, $alsoAccepted, true)) {
                $errors[(string) $key] = 'Not a skill setting. The settings are ' . implode(', ', self::KEYS) . '.';
            }
        }
        $text = static function (string $key) use ($input, &$errors): ?string {
            if (!array_key_exists($key, $input) || $input[$key] === null || $input[$key] === '') {
                return null;
            }
            if (!is_string($input[$key])) {
                $errors[$key] = 'Must be text.';
                return null;
            }
            return trim($input[$key]);
        };

        $business = $text('business') ?? self::DEFAULT_BUSINESS;
        if (!isset(self::BUSINESSES[$business])) {
            $errors['business'] ??= 'One of ' . implode(', ', array_keys(self::BUSINESSES)) . '.';
            $business = self::DEFAULT_BUSINESS;
        }

        $target = $text('target');
        if ($target !== null) {
            $unit = self::BUSINESSES[$business]['metric'] === 'roas'
                ? 'the return on ad spend to reach, as a multiple (2.5 for 2.5x)'
                : 'the cost per conversion to stay under, in the currency';
            if (preg_match('/^(0|[1-9][0-9]{0,8})(\.[0-9]{1,4})?$/D', $target) !== 1 || (float) $target <= 0) {
                $errors['target'] ??= 'A number above 0 with at most 4 decimals: ' . $unit . '.';
                $target = null;
            } elseif (str_contains($target, '.')) {
                $target = rtrim(rtrim($target, '0'), '.');
            }
        }

        $currency = $text('currency');
        if ($currency === null) {
            $currency = strtoupper(trim($accountCurrency));
            if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
                throw new \InvalidArgumentException('The account currency is not a 3-letter code.');
            }
        } elseif (preg_match('/^[A-Za-z]{3}$/D', $currency) !== 1) {
            $errors['currency'] ??= 'A 3-letter currency code, such as USD or EUR.';
        } else {
            $currency = strtoupper($currency);
        }

        $conversion = $text('conversion');
        if ($conversion === null) {
            $conversion = self::BUSINESSES[$business]['conversion'];
        } elseif (preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} '-]{0,39}$/Du", $conversion) !== 1) {
            $errors['conversion'] ??= 'The word for the conversion that counts (lead, purchase, booked call): '
                . 'up to 40 letters, numbers, spaces, hyphens or apostrophes.';
        }

        $lateDays = self::DEFAULT_LATE_DAYS;
        $late = $text('late_days');
        if ($late !== null) {
            if (preg_match('/^[0-9]{1,2}$/D', $late) !== 1 || (int) $late > self::MAX_LATE_DAYS) {
                $errors['late_days'] ??= 'A whole number of days, 0 to ' . self::MAX_LATE_DAYS . ': how long after the click sales can still arrive.';
            } else {
                $lateDays = (int) $late;
            }
        }

        $weekStart = $text('week_start') ?? 'mon';
        if (!in_array($weekStart, self::WEEK_STARTS, true)) {
            $errors['week_start'] ??= 'mon or sun.';
        }

        if ($errors !== []) {
            throw new InvalidSkillSettings($errors);
        }

        return new self($business, $target, $currency, $conversion, $lateDays, $weekStart);
    }

    /** @return array{business: string, target: float|null, currency: string, conversion: string, late_days: int, week_start: string} */
    public function toArray(): array
    {
        return [
            'business' => $this->business,
            'target' => $this->target === null ? null : (float) $this->target,
            'currency' => $this->currency,
            'conversion' => $this->conversion,
            'late_days' => $this->lateDays,
            'week_start' => $this->weekStart,
        ];
    }

    /** The settings as a form or query sends them back (only those that differ from a default). */
    public function asQuery(string $accountCurrency): array
    {
        $q = [];
        if ($this->business !== self::DEFAULT_BUSINESS) {
            $q['business'] = $this->business;
        }
        if ($this->target !== null) {
            $q['target'] = $this->target;
        }
        if ($this->currency !== strtoupper($accountCurrency)) {
            $q['currency'] = $this->currency;
        }
        if ($this->conversion !== self::BUSINESSES[$this->business]['conversion']) {
            $q['conversion'] = $this->conversion;
        }
        if ($this->lateDays !== self::DEFAULT_LATE_DAYS) {
            $q['late_days'] = (string) $this->lateDays;
        }
        if ($this->weekStart !== 'mon') {
            $q['week_start'] = $this->weekStart;
        }
        return $q;
    }

    /** The "Account defaults" section every skill opens with. */
    public function accountDefaults(): string
    {
        $b = self::BUSINESSES[$this->business];
        $conv = $this->conversion;
        $roas = $b['metric'] === 'roas';
        $notSet = ' not set. Ask the user once; if they don\'t know, judge each segment against the account\'s own '
            . ($roas ? 'return' : 'average') . ' for the period.';
        $lines = [
            '## Account defaults',
            '',
            '- Business: ' . strtolower($b['label']) . '. Judge results by '
                . ($roas ? 'return on ad spend (conversion value ÷ spend).' : 'cost per ' . $conv . '.'),
            '- The conversion that counts: ' . $conv . '. When the data has several conversion columns, use this one and say which column you used.',
            $roas
                ? '- Target return on ad spend:' . ($this->target !== null ? ' ' . $this->target . 'x.' : $notSet)
                    . ' Where a step needs a target cost per conversion, use the average order value ÷ the target return.'
                : '- Target cost per ' . $conv . ':' . ($this->target !== null ? ' ' . $this->money($this->target) . '.' : $notSet),
            '- Currency: ' . $this->currency . '. Weeks run ' . ($this->weekStart === 'sun' ? 'Sunday to Saturday.' : 'Monday to Sunday.'),
        ];
        $n = $this->lateDays;
        $lines[] = $n === 0
            ? '- Conversions are recorded on the day of the click, so recent days can be judged like any other.'
            : '- Conversions can arrive up to ' . $n . ' day' . ($n === 1 ? '' : 's') . ' after the click. Treat the most recent '
                . ($n === 1 ? 'day as incomplete: report it, but never cut anything because of it.' : $n . ' days as incomplete: report them, but never cut anything because of them.');

        return implode("\n", $lines);
    }

    public function metric(): string
    {
        return self::BUSINESSES[$this->business]['metric'];
    }

    private function money(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        return number_format((float) $whole) . ($fraction !== '' ? '.' . $fraction : '') . ' ' . $this->currency;
    }
}
