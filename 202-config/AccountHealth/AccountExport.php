<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * What ExportReader read from a Google Ads export: campaigns, ad groups,
 * keywords, negatives, ads and search terms, each a \stdClass with the
 * export's values (a missing number is NAN), and the account's totals.
 *
 * Totals come from the campaigns when the export has campaign stats, else
 * from the keywords, else from the search terms (costFrom says which).
 * total() works them out again after TrackedSales changes conversions.
 */
final class AccountExport
{
    public float $cost = NAN;
    public float $conv = NAN;
    public float $cpa = NAN;
    public string $costFrom = '';
    public bool $campStats = false;
    public bool $kwStats = false;
    public bool $termStats = false;
    /** @var list<string> the currency codes named by monetary headers or rows */
    public array $currencies = [];

    /**
     * @param array<string, int> $read rows sorted into each kind
     * @param array<string, int> $skipped what was skipped, and how often
     * @param array{from: string, to: string, days: int}|null $range the dates a report's title gave
     * @param array<string, bool> $has the columns any block carried
     * @param list<\stdClass> $campaigns
     * @param list<\stdClass> $groups
     * @param list<\stdClass> $keywords
     * @param list<\stdClass> $negatives
     * @param list<\stdClass> $ads
     * @param list<\stdClass> $terms
     */
    public function __construct(
        public readonly int $blocks,
        public readonly array $read,
        public readonly array $skipped,
        public readonly ?array $range,
        public array $has,
        public readonly array $campaigns,
        public readonly array $groups,
        public readonly array $keywords,
        public readonly array $negatives,
        public readonly array $ads,
        public readonly array $terms
    ) {
    }

    public function total(): void
    {
        $sum = static function (array $rows, string $field): float {
            $t = 0.0;
            $seen = false;
            foreach ($rows as $r) {
                if (is_finite($r->$field)) {
                    $t += $r->$field;
                    $seen = true;
                } elseif ($r->clicks > 0 || $r->cost > 0 || $r->conv > 0) {
                    // A row with known activity and an unavailable metric
                    // cannot silently reduce an account total.
                    return NAN;
                }
            }

            return $seen ? $t : NAN;
        };
        $this->campStats = false;
        foreach ($this->campaigns as $c) {
            if ($c->costBlock !== null) {
                $this->campStats = true;
                break;
            }
        }
        $this->kwStats = self::anyFinite($this->keywords, 'cost');
        $this->termStats = self::anyFinite($this->terms, 'cost');
        $hasConv = isset($this->has['conv']);
        [$rows, $from] = match (true) {
            $this->campStats => [$this->campaigns, 'campaigns'],
            $this->kwStats => [$this->keywords, 'keywords'],
            $this->termStats => [$this->terms, 'search terms'],
            default => [null, ''],
        };
        $this->costFrom = $from;
        $this->cost = $rows === null ? NAN : $sum($rows, 'cost');
        $this->conv = $rows === null || !$hasConv ? NAN : $sum($rows, 'conv');
        $this->cpa = is_finite($this->cost) && $this->conv > 0 ? $this->cost / $this->conv : NAN;
    }

    /** @param list<\stdClass> $rows */
    private static function anyFinite(array $rows, string $field): bool
    {
        foreach ($rows as $r) {
            if (is_finite($r->$field)) {
                return true;
            }
        }

        return false;
    }
}
