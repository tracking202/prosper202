<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Prosper202\Database\Connection;

/** How the extensions of every account do on this version, for whoever upgraded it. Counts only. */
final class ExtensionUpkeep
{
    /**
     * `failing` are those this version put in quarantine and those whose
     * service did not answer its last hourly check.
     *
     * @return array{enabled: int, failing: int}
     */
    public static function after(Connection $conn, int $now): array
    {
        $swept = CompatibilitySweep::forInstall($conn)->run($now);
        if ($swept['failed'] > 0) {
            throw new \RuntimeException($swept['failed'] . ' could not be checked against this version');
        }
        $stmt = $conn->prepareWrite(
            "SELECT COUNT(*) AS enabled,
                COUNT(CASE WHEN status = 'quarantined' OR health_status = 'failing' THEN 1 END) AS failing
             FROM 202_extensions WHERE status IN ('active', 'quarantined')"
        );
        $row = $conn->fetchOne($stmt) ?? throw new \RuntimeException('they could not be counted');

        return ['enabled' => (int) $row['enabled'], 'failing' => (int) $row['failing']];
    }
}
