<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Database\Connection;

/**
 * Reads a tool's benchmark for the account's group from /read. The
 * service's answer (a benchmark, 403 contribute to read, 404 not enough
 * data yet) is kept a day per account, tool, version and group in
 * 202_benchmark_reads, so the key names whose answer it is and a change of
 * group asks again; a transport failure or an answer that does not read is
 * never kept (CLAUDE.md #11). An acknowledged contribution or a confirmed
 * delete clears the tool's kept answers, since either can change them.
 */
final class BenchmarkReader
{
    public const KEEP_SECONDS = 86400;

    /** @var \Closure(): BenchmarksClient */
    private \Closure $client;

    /** @param (callable(): BenchmarksClient)|null $client */
    public function __construct(
        private readonly Connection $conn,
        private readonly \mysqli $db,
        private readonly Registry $registry,
        ?callable $client = null
    ) {
        $this->client = $client !== null ? \Closure::fromCallable($client) : static fn (): BenchmarksClient => new BenchmarksClient();
    }

    public function read(int $userId, string $tool, int $now): ReadResult
    {
        $definition = $this->registry->definition($tool);
        $store = new BenchmarkStore($this->conn, $this->registry);
        $contributorId = $store->settings($userId)['contributor_id'];
        if ($contributorId === null) {
            return ReadResult::none(ReadResult::NOT_OPTED_IN, 'Benchmarks are read for accounts that share; switch a tool on to read.');
        }
        $group = $store->group($userId);
        if ($group === null) {
            return ReadResult::none(ReadResult::NO_GROUP, 'Pick your business type and region first.');
        }
        $kept = $store->keptRead($userId, $tool, $definition->version(), $group);
        if ($kept !== null && $kept['fetched_at'] > $now - self::KEEP_SECONDS && $kept['fetched_at'] <= $now) {
            $decoded = json_decode($kept['answer'], true);
            if (is_array($decoded) && is_int($decoded['status'] ?? null) && is_array($decoded['json'] ?? null)) {
                $result = $this->interpret($definition, $decoded['status'], $decoded['json']);
                if ($result->reason !== ReadResult::UNREACHABLE) {
                    return new ReadResult($result->benchmark, $result->reason, $result->words, true);
                }
            }
        }

        $identity = BenchmarkIdentity::forUser($this->db, $userId);
        if ($identity === null) {
            return ReadResult::none(ReadResult::UNREACHABLE, 'The account is not active.');
        }
        $body = PayloadBuilder::body($identity, json_encode([
            'contributor_id' => $contributorId,
            'tool' => $tool,
            'version' => $definition->version(),
            'group' => $group->toArray(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        try {
            $answer = ($this->client)()->read($body);
        } catch (\RuntimeException $e) {
            return ReadResult::none(ReadResult::UNREACHABLE, $e->getMessage());
        }
        if ($answer->status === null || $answer->json === null) {
            return ReadResult::none(ReadResult::UNREACHABLE, 'The benchmarks service could not be reached: ' . $answer->error . '.');
        }
        $result = $this->interpret($definition, $answer->status, $answer->json);
        if (in_array($result->reason, [null, ReadResult::CONTRIBUTE_TO_READ, ReadResult::NOT_ENOUGH_DATA], true)) {
            $store->keepRead($userId, $tool, $definition->version(), $group,
                json_encode(['status' => $answer->status, 'json' => $answer->json], JSON_THROW_ON_ERROR), $now);
        }

        return $result;
    }

    /** @param array<string, mixed> $json */
    private function interpret(Definition $definition, int $status, array $json): ReadResult
    {
        if ($status === 403) {
            return ReadResult::none(ReadResult::CONTRIBUTE_TO_READ, 'Benchmarks are read by accounts that contributed in the last two months.');
        }
        if ($status === 404) {
            return ReadResult::none(ReadResult::NOT_ENOUGH_DATA, 'Not enough businesses like yours have shared yet.');
        }
        if ($status !== 200) {
            return ReadResult::none(ReadResult::REFUSED, 'The service refused the read: HTTP ' . $status . '.');
        }
        $benchmark = $json['benchmark'] ?? null;
        if (!is_array($benchmark) || ($benchmark['tool'] ?? null) !== $definition->tool()
            || ($benchmark['version'] ?? null) !== $definition->version() || !is_array($benchmark['stats'] ?? null)
            || !in_array($benchmark['group_level'] ?? null, ['business_type+region', 'business_type', 'all'], true)) {
            return ReadResult::none(ReadResult::UNREACHABLE, 'The service\'s benchmark did not read as ' . $definition->tool() . ' v' . $definition->version() . '.');
        }
        return new ReadResult($benchmark, null, 'Built from ' . (string) ($benchmark['installs_band'] ?? '?') . ' installs.');
    }
}
