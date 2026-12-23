<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Prosper202\Database\Connection;

/**
 * The hourly health checks of the extensions in use, longest unchecked first,
 * until the deadline. A failing one is shown as failing and is not turned
 * off: its publisher may be fixing it.
 */
final class HealthSweep
{
    public const int RUN_SECONDS = 60;
    private const int BATCH = 200;
    /** Under an hour, so that a run a little early still finds them due. */
    private const int DUE_AFTER = 3000;

    private readonly ExtensionStore $store;

    public function __construct(Connection $conn, private readonly ExtensionCaller $caller = new ExtensionCaller())
    {
        $this->store = new ExtensionStore($conn);
    }

    /** @return array{ok: int, failing: int, unknown: int} */
    public function run(int $deadline): array
    {
        $report = ['ok' => 0, 'failing' => 0, 'unknown' => 0];
        foreach ($this->store->healthDue(time() - self::DUE_AFTER, self::BATCH) as $row) {
            if (time() >= $deadline) {
                break;
            }
            [$status, $message] = $this->check((string) $row['manifest']);
            $this->store->setHealth((int) $row['user_id'], (int) $row['installation_id'], $status, $message, time());
            $report[$status]++;
        }

        return $report;
    }

    /** @return array{'ok'|'failing'|'unknown', string} */
    private function check(string $manifest): array
    {
        try {
            $url = Manifest::parse($manifest)->url('health_path');
        } catch (ExtensionProblem) {
            return ['unknown', 'this version of Prosper202 cannot read its manifest'];
        }
        if ($url === null) {
            return ['unknown', 'the extension declares no health path'];
        }
        $failure = $this->caller->health($url);

        return $failure === null ? ['ok', 'the service answered'] : ['failing', $failure];
    }
}
