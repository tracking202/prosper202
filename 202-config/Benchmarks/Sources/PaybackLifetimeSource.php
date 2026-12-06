<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Sources;

use Prosper202\Benchmarks\ContributionSource;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\PayloadBuilder;
use Prosper202\Benchmarks\SourceKinds;
use Prosper202\Benchmarks\ValueRefused;
use Prosper202\Database\Connection;
use Prosper202\Ltv\Payback\Learning\History;
use Prosper202\Ltv\Payback\Learning\PaybackHistory;
use Prosper202\Ltv\Payback\Learning\PaybackLearningRefresh;
use Prosper202\Ltv\Payback\Learning\PaybackLifetimeFigures;

/**
 * payback.lifetime's figures: the account's History, read as the payback
 * model reads it (PaybackHistory, the account's currency and zone), summed
 * by PaybackLifetimeFigures. Null when the account has no Customer LTV
 * history; a read that fails throws.
 *
 * When the figures are enough to send but the account's traffic-source
 * kinds do not tell its source_type, a ValueRefused names the source whose
 * kind is missing (NextContribution shows it). Below the minimum the figures
 * go back with source_type null, since nothing is sent then anyway.
 *
 * The last history read is kept, and a fit that has just read the same
 * history hands it over (prime()), so asking twice for one account and
 * moment (the preview, then the cell of a read) reads it once.
 */
final class PaybackLifetimeSource implements ContributionSource
{
    /** @var array{user: int, as_of: int, currency: string, history: History}|null */
    private ?array $primed = null;

    public function __construct(private readonly Connection $conn)
    {
    }

    public function prime(int $userId, History $history): void
    {
        $this->primed = ['user' => $userId, 'as_of' => $history->now, 'currency' => $history->currency, 'history' => $history];
    }

    public function windowStats(int $userId, int $asOf): ?array
    {
        [$currency, $zone] = (new PaybackLearningRefresh($this->conn))->account($userId);
        $p = $this->primed;
        $history = $p !== null && $p['user'] === $userId && $p['as_of'] === $asOf && $p['currency'] === $currency
            ? $p['history']
            : (new PaybackHistory($this->conn))->read($userId, $currency, $zone, $asOf);
        $this->prime($userId, $history);
        $answer = PaybackLifetimeFigures::of($history, (new SourceKinds($this->conn))->of($userId));
        $figures = $answer['figures'];
        if ($figures === null) {
            return null;
        }
        if ($figures['source_type'] === null && $answer['source_type_why'] !== null
            && PayloadBuilder::enough(new PaybackLifetime(), $figures)) {
            throw new ValueRefused('source_type', 'cannot be told: ' . $answer['source_type_why']);
        }

        return $figures;
    }
}
