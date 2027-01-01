<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

use Prosper202\Benchmarks\BenchmarkPriorSource;
use Prosper202\Benchmarks\BenchmarkReader;
use Prosper202\Benchmarks\BenchmarksClient;
use Prosper202\Benchmarks\BenchmarkStore;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\Registry;
use Prosper202\Benchmarks\Sources\PaybackLifetimeSource;
use Prosper202\Install\HeldFeatures;
use Prosper202\Database\Connection;

/**
 * The shared payback.lifetime benchmark a fit blends in
 * (PaybackBenchmarkPrior), read only for an account that switched the
 * payback tool's sharing on: an account that did not is fitted as before
 * and nothing is asked of the service. The read goes through the
 * benchmark reader (a day's answers kept, CLAUDE.md #11), with a short
 * timeout since it is inside the fit's budget, and the history the fit has
 * just read stands for the account's own figures (its cell).
 */
final class PaybackBenchmarkRead
{
    /** Seconds a read from inside a fit may take. */
    public const int TIMEOUT_SECONDS = 4;

    /** @var \Closure(): BenchmarksClient */
    private \Closure $client;

    /** @param (callable(): BenchmarksClient)|null $client */
    public function __construct(private readonly Connection $conn, ?callable $client = null)
    {
        $this->client = $client !== null ? \Closure::fromCallable($client)
            : static fn (): BenchmarksClient => new BenchmarksClient(null, self::TIMEOUT_SECONDS);
    }

    /**
     * The fit's benchmark option (null for none) and what the account is
     * told about it (null when sharing for the tool is off).
     *
     * @return array{benchmark: ?array{stats: array<string, mixed>, period: ?string, group_level: ?string},
     *     read: ?array{reason: ?string, words: string}}
     */
    public function forFit(int $userId, History $history, int $now): array
    {
        if (!HeldFeatures::isOpen(HeldFeatures::SHARED_BENCHMARKS)) {
            return ['benchmark' => null, 'read' => null];
        }
        $db = $this->conn->writeConnection();
        $registry = Registry::forDatabase($db);
        if (!(new BenchmarkStore($this->conn, $registry))->switches($userId)[PaybackLifetime::TOOL]) {
            return ['benchmark' => null, 'read' => null];
        }
        $source = $registry->source(PaybackLifetime::TOOL);
        if ($source instanceof PaybackLifetimeSource) {
            $source->prime($userId, $history);
        }
        $prior = (new BenchmarkPriorSource(new BenchmarkReader($this->conn, $db, $registry, $this->client)))
            ->prior($userId, PaybackLifetime::TOOL, $now);
        if ($prior['stats'] === null) {
            return ['benchmark' => null, 'read' => ['reason' => $prior['reason'], 'words' => $prior['words']]];
        }

        return [
            'benchmark' => ['stats' => $prior['stats'], 'period' => $prior['period'], 'group_level' => $prior['group_level']],
            'read' => ['reason' => null, 'words' => $prior['words']],
        ];
    }
}
