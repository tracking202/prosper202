<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Database\Connection;

/**
 * Reads from the service: a tool's published benchmark for the account's
 * cell (/read), and the privacy settings releases are built with
 * (/accepted). Answers are kept a day per account and request in
 * 202_benchmark_reads; the request key is the SHA-256 of the request body
 * without its identity, so it names the contributor, tool, version and the
 * whole group, and a change of group asks again. The service's answers (a
 * benchmark, 403 contribute to read, 404 not enough data yet) are kept; a
 * transport failure or an answer that does not read is never kept
 * (CLAUDE.md #11). An acknowledged contribution or a confirmed delete clears
 * the tool's kept answers, since either can change them.
 */
final class BenchmarkReader
{
    public const KEEP_SECONDS = 86400;
    public const GROUP_LEVELS = ['cell', 'business_type', 'all'];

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
            return ReadResult::none(ReadResult::NOT_OPTED_IN, 'Benchmarks are read by accounts that share; switch a tool on to read.');
        }
        if ($store->group($userId) === null) {
            return ReadResult::none(ReadResult::NO_GROUP, 'Pick your business type and region first.');
        }
        $group = $this->cell($store, $definition, $userId, $now);
        if ($group === null) {
            return ReadResult::none(ReadResult::NO_GROUP,
                'There is no cell to read yet: the account has nothing to contribute to ' . $definition->title() . ', so its kind of traffic is not known.');
        }
        $request = PayloadBuilder::readRequest($definition, $contributorId, $group);
        $answer = $this->ask($store, $userId, $tool, 'read', $request, $now);
        if ($answer === null) {
            return ReadResult::none(ReadResult::UNREACHABLE, 'The account is not active.');
        }
        if ($answer['waiting'] !== null) {
            return ReadResult::none(ReadResult::REFUSED, $answer['waiting']);
        }
        if ($answer['status'] === null) {
            return ReadResult::none(ReadResult::UNREACHABLE, 'The benchmarks service could not be reached: ' . $answer['error'] . '.');
        }

        return $this->interpret($definition, $answer['status'], $answer['json'], $answer['kept']);
    }

    /**
     * The privacy settings the service builds releases with, from /accepted:
     * the strength per release (epsilon) and releases per year, or null with
     * the reason they are not known.
     *
     * @return array{privacy: ?array{epsilon_release: float, releases_per_year: int}, words: string}
     */
    public function privacy(int $userId, int $now): array
    {
        $store = new BenchmarkStore($this->conn, $this->registry);
        $answer = $this->ask($store, $userId, '', 'accepted', '{}', $now);
        if ($answer !== null && $answer['waiting'] !== null) {
            return ['privacy' => null, 'words' => $answer['waiting']];
        }
        if ($answer === null || $answer['status'] === null) {
            return ['privacy' => null, 'words' => 'The benchmarks service could not be reached'
                . ($answer === null ? ' (the account is not active)' : ': ' . $answer['error']) . '.'];
        }
        $privacy = $answer['json']['privacy'] ?? null;
        $epsilon = is_array($privacy) ? ($privacy['epsilon_release'] ?? null) : null;
        $releases = is_array($privacy) ? ($privacy['releases_per_year'] ?? null) : null;
        if (!$this->canKeep('', 'accepted', ServiceAnswer::answered($answer['status'], $answer['json']))) {
            return ['privacy' => null, 'words' => 'The benchmarks service did not say how releases are built (HTTP ' . $answer['status'] . ').'];
        }

        return [
            'privacy' => ['epsilon_release' => (float) $epsilon, 'releases_per_year' => (int) $releases], 'words' => '',
        ];
    }

    /**
     * The account's cell for a tool: the group of what it sends now
     * (NextContribution: the payload about to go, or the one the service
     * holds), else the group of its newest contribution the service held
     * this period or the last, else the group its figures name so far
     * (PayloadBuilder::groupOf()) when there is not enough to send yet.
     *
     * @return array<string, mixed>|null
     */
    private function cell(BenchmarkStore $store, Definition $definition, int $userId, int $now): ?array
    {
        $next = NextContribution::of($store, $this->registry, $userId, $definition->tool(), $now);
        $json = $next->json;
        if ($json === null) {
            $period = Period::current($now);
            foreach ([$period, Period::previous($period)] as $each) {
                $row = $store->acknowledgedInPeriod($userId, $definition->tool(), $definition->version(), $each);
                if ($row !== null) {
                    $json = (string) $row['payload'];
                    break;
                }
            }
        }
        if ($json === null) {
            // Nothing to send yet (too few days or customers): the cell its
            // own figures name so far, so a young account can start from it.
            $group = $store->group($userId);
            try {
                $figures = $this->registry->source($definition->tool())->windowStats($userId, $now);
                $own = $group === null || $figures === null ? null : PayloadBuilder::groupOf($definition, $figures);
            } catch (ValueRefused) {
                return null;
            }

            return $own === null ? null : [...$group->toArray(), ...$own];
        }
        $decoded = json_decode($json, true);
        $group = is_array($decoded) ? ($decoded['contribution']['group'] ?? null) : null;

        return is_array($group) ? $group : null;
    }

    /**
     * The kept answer to $request at $endpoint, or the service's.
     *
     * @return array{status: ?int, json: array<string, mixed>, error: string, kept: bool, waiting: ?string}|null null when the account has no identity
     */
    private function ask(BenchmarkStore $store, int $userId, string $tool, string $endpoint, string $request, int $now): ?array
    {
        $key = hash('sha256', $endpoint . "\n" . $request);
        $kept = $store->keptRead($userId, $key);
        if ($kept !== null && $kept['fetched_at'] > $now - self::KEEP_SECONDS && $kept['fetched_at'] <= $now) {
            $decoded = json_decode($kept['answer'], true);
            if (
                is_array($decoded) && is_int($decoded['status'] ?? null) && is_array($decoded['json'] ?? null)
                && $this->canKeep($tool, $endpoint, ServiceAnswer::answered($decoded['status'], $decoded['json']))
            ) {
                return ['status' => $decoded['status'], 'json' => $decoded['json'], 'error' => '', 'kept' => true, 'waiting' => null];
            }
        }
        $identity = BenchmarkIdentity::forUser($this->db, $userId);
        if ($identity === null) {
            return null;
        }
        // /read answers a 403 of its own (contribute to read), so only a coded
        // key refusal moves on to the install's next key.
        $answer = InstallRefusal::firstAccepted(BenchmarkIdentity::inTurn($this->db, $userId, $identity['install_hash']),
            function (array $each) use ($endpoint, $request): ServiceAnswer {
                try {
                    $client = ($this->client)();
                    $body = PayloadBuilder::body($each, $request);

                    return $endpoint === 'accepted' ? $client->accepted($body) : $client->read($body);
                } catch (\RuntimeException | \LengthException $e) {
                    return ServiceAnswer::unreachable($e->getMessage());
                }
            }, true);
        if ($answer->status === null || $answer->json === null) {
            return ['status' => null, 'json' => [], 'error' => $answer->error, 'kept' => false, 'waiting' => null];
        }
        $waiting = InstallRefusal::waitingError($answer, true);
        if ($waiting !== null || $answer->code() !== null) {
            // About the key or the install, not this account's read: never kept.
            return ['status' => null, 'json' => [], 'error' => $answer->error, 'kept' => false, 'waiting' => $waiting];
        }
        if ($this->canKeep($tool, $endpoint, $answer)) {
            $store->keepRead($userId, $key, $tool,
                json_encode(['status' => $answer->status, 'json' => $answer->json], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $now);
        }

        return ['status' => $answer->status, 'json' => $answer->json, 'error' => $answer->error, 'kept' => false, 'waiting' => null];
    }

    private function canKeep(string $tool, string $endpoint, ServiceAnswer $answer): bool
    {
        if ($answer->code() !== null) {
            return false;
        }
        if ($endpoint === 'read' && in_array($answer->status, [403, 404], true)) {
            return true;
        }
        if (!$answer->ok() || ($answer->json['ok'] ?? null) !== true) {
            return false;
        }
        if ($endpoint === 'read') {
            $benchmark = $answer->json['benchmark'] ?? null;

            return is_array($benchmark)
                && self::benchmarkProblem($this->registry->definition($tool), $benchmark) === null;
        }
        $privacy = $answer->json['privacy'] ?? null;
        $epsilon = is_array($privacy) ? ($privacy['epsilon_release'] ?? null) : null;
        $releases = is_array($privacy) ? ($privacy['releases_per_year'] ?? null) : null;

        return (is_int($epsilon) || is_float($epsilon)) && is_finite((float) $epsilon) && $epsilon > 0
            && is_int($releases) && $releases >= 1;
    }

    /** @param array<string, mixed> $json */
    private function interpret(Definition $definition, int $status, array $json, bool $kept): ReadResult
    {
        if ($status === 403) {
            return ReadResult::none(ReadResult::CONTRIBUTE_TO_READ,
                'Benchmarks are read by accounts that contributed to ' . $definition->title() . ' this half-year or the last.', $kept);
        }
        if ($status === 404) {
            return ReadResult::none(ReadResult::NOT_ENOUGH_DATA, 'Not enough businesses like yours have shared yet.', $kept);
        }
        if ($status !== 200) {
            return ReadResult::none(ReadResult::REFUSED, 'The service refused the read: HTTP ' . $status . '.');
        }
        $benchmark = $json['benchmark'] ?? null;
        $problem = is_array($benchmark) ? self::benchmarkProblem($definition, $benchmark) : 'there is no benchmark object';
        if ($problem !== null) {
            return ReadResult::none(ReadResult::UNREACHABLE,
                'The service\'s answer did not read as a ' . $definition->tool() . ' v' . $definition->version() . ' benchmark: ' . $problem . '.');
        }

        return new ReadResult($benchmark, null, 'Built for ' . Period::words((string) $benchmark['period'])
            . ' from ' . (string) $benchmark['owners_band'] . ' businesses.', $kept);
    }

    /** @param array<string, mixed> $b */
    private static function benchmarkProblem(Definition $definition, array $b): ?string
    {
        if (($b['tool'] ?? null) !== $definition->tool() || ($b['version'] ?? null) !== $definition->version()) {
            return 'another tool or version';
        }
        if (!Period::isPeriod($b['period'] ?? null)) {
            return 'period';
        }
        if (!in_array($b['group_level'] ?? null, self::GROUP_LEVELS, true) || !is_array($b['group'] ?? null)) {
            return 'group_level';
        }
        if (!is_string($b['owners_band'] ?? null) || preg_match('/^[0-9]+(?:-[0-9]+|\+)$/D', $b['owners_band']) !== 1) {
            return 'owners_band';
        }
        if (!is_string($b['built_at'] ?? null)) {
            return 'built_at';
        }
        $privacy = $b['privacy'] ?? null;
        if (!is_array($privacy) || !(is_int($privacy['epsilon'] ?? null) || is_float($privacy['epsilon'] ?? null))
            || !is_int($privacy['releases_per_year'] ?? null)) {
            return 'privacy';
        }
        $stats = $b['stats'] ?? null;
        $fields = PayloadBuilder::statFields($definition);
        $keys = is_array($stats) ? array_map('strval', array_keys($stats)) : [];
        sort($keys);
        sort($fields);
        if (!is_array($stats) || $keys !== $fields) {
            return 'stats must name ' . implode(', ', $fields);
        }
        foreach ($stats as $field => $stat) {
            if ($stat === null) {
                continue;
            }
            $p = is_array($stat) ? [$stat['p25'] ?? null, $stat['p50'] ?? null, $stat['p75'] ?? null] : [null];
            foreach ($p as $value) {
                if (!is_int($value) && !is_float($value)) {
                    return 'stats.' . $field;
                }
            }
            if (!($p[0] <= $p[1] && $p[1] <= $p[2]) || count($stat) !== 3) {
                return 'stats.' . $field;
            }
        }

        return null;
    }
}
