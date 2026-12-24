<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TrackingBaseLookup;
use Prosper202\Database\Connection;
use Prosper202\Setup\SetupProgress;

/**
 * GET /setup/progress: how far the account is from its first conversion
 * (SetupProgress), the link to put in the ad, and what is already set for
 * it. Home's "Get started" shows the same answer.
 */
final class SetupProgressController
{
    use StatementHelpers;
    use TrackingBaseLookup;

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * @param array<string, mixed> $params the query
     * @return array{data: array<string, mixed>}
     */
    public function show(array $params = []): array
    {
        if ($params !== []) {
            throw new ValidationException('Unknown parameter', array_fill_keys(
                array_map(strval(...), array_keys($params)),
                'Setup progress takes no parameters.'
            ));
        }
        $conn = new Connection($this->db);
        $progress = SetupProgress::read($conn, $this->userId);
        foreach ($progress['steps'] as $i => $step) {
            if ($step['id'] === 'link') {
                $progress['steps'][$i]['url'] = $step['tracker_id'] === null ? null : $this->linkOf((int) $step['tracker_id']);
            }
        }
        $stmt = $conn->prepareWrite('SELECT user_timezone FROM 202_users WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$this->userId]);
        $timezone = (string) ($conn->fetchOne($stmt)['user_timezone'] ?? '');
        $base = $this->trackingBaseUrl();

        return ['data' => $progress + ['settings' => [
            'base_url' => $base,
            'tracking_domain_saved' => $this->trackingDomain() !== '',
            'https' => str_starts_with($base, 'https://'),
            'timezone' => $timezone === '' ? null : $timezone,
        ]]];
    }

    /** The tracker's link as Get Links hands it out; null when it was removed meanwhile. */
    private function linkOf(int $trackerId): ?string
    {
        try {
            return (new TrackersController($this->db, $this->userId))->getTrackingUrl($trackerId)['data']['direct_url'];
        } catch (NotFoundException) {
            return null;
        }
    }
}
