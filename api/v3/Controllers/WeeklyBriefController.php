<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Auth;
use Api\V3\Exception\NothingToUpdateException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\RequestFlag;
use Prosper202\Alerts\AlertNotifier;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Brief\BriefSchedule;
use Prosper202\Brief\BriefText;
use Prosper202\Brief\WeeklyBrief;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;

/**
 * GET /reports/weekly-brief, the last whole week as the Monday brief says it,
 * and /users/{id}/weekly-brief, whether a user is sent one: what Account ›
 * Weekly brief shows and saves. Reading one sends, proposes and changes
 * nothing.
 */
final class WeeklyBriefController
{
    /** What GET answers beside `enabled`, accepted back unchanged by PUT. */
    private const READ_ONLY = ['next_at', 'sent_at', 'problem', 'sent_to'];

    private readonly Connection $conn;

    public function __construct(private readonly \mysqli $db)
    {
        $this->conn = new Connection($db);
    }

    /**
     * The caller's own account, as every report is.
     *
     * @param array<array-key, mixed> $params
     * @return array{data: array<string, mixed>, text: string}
     */
    public function brief(int $userId, Auth $auth, array $params, ?int $now = null): array
    {
        PayloadKeys::refuseUnknown($params, [], 'the weekly brief');
        $brief = (new WeeklyBrief($this->db, $userId, $auth))->read($now ?? time());

        return ['data' => $brief, 'text' => (new BriefText($brief))->plain()];
    }

    /** @return array{data: array<string, mixed>} */
    public function settings(int $userId): array
    {
        $settings = (new MysqlAlertStore($this->conn))->settings($userId);
        $contact = (new AlertNotifier($this->conn))->contact($userId);

        return ['data' => (new BriefSchedule($this->conn))->status($userId) + [
            // The alert settings' channels, those of them that are set up.
            'sent_to' => [
                'email' => $settings->notifyEmail && $contact['email'] !== '' ? $contact['email'] : null,
                'slack' => $settings->notifySlack && $contact['slack'] !== '',
                'telegram' => $settings->notifyTelegram && $contact['telegram'],
            ],
        ]];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function update(int $userId, array $payload, ?int $now = null): array
    {
        $enabled = $this->asked($userId, $payload);
        $zone = new \DateTimeZone(AccountZone::read($this->conn, $userId));
        (new BriefSchedule($this->conn))->save($userId, $enabled, $zone, $now ?? time());

        try {
            return $this->settings($userId);
        } catch (\Throwable $e) {
            throw new WriteCommittedException('weekly brief setting', $e);
        }
    }

    /**
     * What update() would store.
     *
     * @param array<array-key, mixed> $payload
     * @return array{enabled: bool}
     */
    public function planned(int $userId, array $payload): array
    {
        $enabled = $this->asked($userId, $payload);

        return ['enabled' => $enabled];
    }

    /** @param array<array-key, mixed> $payload */
    private function asked(int $userId, array $payload): bool
    {
        PayloadKeys::refuseUnknown($payload, ['enabled', ...self::READ_ONLY], 'the weekly brief setting');
        $current = $this->settings($userId)['data'];
        $errors = [];
        foreach (self::READ_ONLY as $key) {
            if (array_key_exists($key, $payload) && !PayloadKeys::same($payload[$key], $current[$key])) {
                $errors[$key] = $key === 'sent_to'
                    ? 'is read-only: PUT /users/{id}/alert-settings turns the channels on and off'
                    : 'is read-only';
            }
        }
        PayloadKeys::refuse($errors);
        if (!array_key_exists('enabled', $payload)) {
            throw new NothingToUpdateException('No setting to update: send enabled');
        }
        $enabled = RequestFlag::read($payload['enabled']);
        if ($enabled === null) {
            PayloadKeys::refuse(['enabled' => RequestFlag::ACCEPTED]);
        }
        if ($enabled && !WeeklyBrief::mayRead(Auth::forSignedInUser($userId, $this->db), $this->db)) {
            throw new ValidationException('This user cannot be sent the weekly brief', [
                'enabled' => 'every line of it is campaign figures, which this user\'s role may not see'
                    . ' (the access_to_campaign_data permission)',
            ]);
        }

        return (bool) $enabled;
    }
}
