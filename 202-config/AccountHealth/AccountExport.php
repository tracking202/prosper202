<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * What ExportReader read from a Google Ads export: campaigns, ad groups,
 * keywords, negatives, ads and search terms, each a \stdClass with the
 * export's values (a missing number is NAN), and the account's totals.
 *
 * Campaign performance defines the account scope when supplied. Otherwise
 * keyword or search-term reports can supply each total (costFrom names the spend source).
 * total() works them out again after TrackedSales changes conversions.
 */
final class AccountExport
{
    public float $cost = NAN;
    public float $conv = NAN;
    public float $cpa = NAN;
    public bool $moneyScopesMatch = true;
    public string $costFrom = '';
    public bool $campStats = false;
    public bool $kwStats = false;
    public bool $termStats = false;
    /** @var list<string> the currency codes named by monetary headers or rows */
    public array $currencies = [];
    /** @var list<string> the account names an Account column gave */
    public array $accounts = [];
    /** @var list<string> the ids a Customer ID column gave, as written ("123-456-7890") */
    public array $customerIds = [];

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
                } elseif (($r->hasActivity ?? false) || Numbers::hasActivity($r->impr, $r->clicks, $r->cost, $r->conv)) {
                    // A row with known activity and an unavailable metric
                    // cannot silently reduce an account total.
                    return NAN;
                }
            }

            return $seen ? $t : NAN;
        };
        $this->campStats = false;
        $campaignCoverage = false;
        $campaignScopesMatch = true;
        foreach ($this->campaigns as $c) {
            $this->campStats = $this->campStats || $c->costColumn;
            $campaignScopesMatch = $campaignScopesMatch && $c->moneyScopesMatch;
            $campaignCoverage = $campaignCoverage || $c->costColumn || $c->convColumn
                || $c->clicksBlock !== null || $c->imprBlock !== null;
        }
        $this->kwStats = self::anyFinite($this->keywords, 'cost');
        $this->termStats = self::anyFinite($this->terms, 'cost');
        $this->costFrom = match (true) {
            $this->campStats => 'campaigns',
            $this->kwStats => 'keywords',
            $this->termStats => 'search terms',
            default => '',
        };
        $costRows = match (true) {
            $campaignCoverage => $this->campaigns,
            $this->kwStats => $this->keywords,
            default => $this->terms,
        };
        $conversionRows = match (true) {
            $campaignCoverage => $this->campaigns,
            $this->kwStats || self::anyFinite($this->keywords, 'conv') => $this->keywords,
            default => $this->terms,
        };
        $this->cost = $sum($costRows, 'cost');
        $this->conv = isset($this->has['conv']) ? $sum($conversionRows, 'conv') : NAN;
        // With no campaign totals, keyword counts and search-term spending can
        // be read from different populations even when both values are finite.
        $this->moneyScopesMatch = $campaignCoverage ? $campaignScopesMatch
            : ($this->kwStats || !self::anyFinite($this->keywords, 'conv'));
        $this->cpa = $this->moneyScopesMatch && is_finite($this->cost) && $this->conv > 0 ? $this->cost / $this->conv : NAN;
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
