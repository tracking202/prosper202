<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\PayloadKeys;
use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Cron\AutoCronAnswer;
use Prosper202\Cron\AutoCronClient;
use Prosper202\Cron\AutoCronKeyUnreadable;
use Prosper202\Cron\AutoCronService;
use Prosper202\Cron\AutoCronSwitch;
use Prosper202\Database\Connection;
use Prosper202\Security\MalformedSecretKey;
use Prosper202\User\SettingsSaveBusy;
use Prosper202\User\ShownSettings;

/**
 * GET and PUT /system/autocron: Account › Settings › AutoCron, the caller's
 * own switch (202_users_pref.auto_cron) as on the page.
 *
 * The switch is two steps, in the page's order: the hosted service registers
 * or deregisters this install's address, and only when it says it did is the
 * setting saved here. Each way that can stop half-way has its own answer, and
 * every refusal says what the setting still is.
 */
final class AutoCronController
{
    private const SERVICE = 'autocron';

    private const CRON_RAN_RECENTLY = 'A cron job ran on this install in the last five minutes, so AutoCron may not'
        . ' be needed and was left off. Anyone can open this install\'s cron address, so that run may not be your'
        . ' own cron job\'s: if you have none, send no_own_cron_job true with enabled true.';

    private const ADDRESS_UNREADABLE = 'This install\'s address could not be read just now, so AutoCron was not'
        . ' changed. Try again in a few minutes.';

    private readonly Connection $conn;
    private readonly AutoCronClient $client;
    /** @var \Closure(): string the owner's stored tracking domain; throws when it cannot be read */
    private readonly \Closure $ownerDomain;

    /** @param (\Closure(): string)|null $ownerDomain */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        ?AutoCronClient $client = null,
        ?\Closure $ownerDomain = null,
    ) {
        $this->conn = new Connection($db);
        $this->client = $client ?? AutoCronService::client($db);
        $this->ownerDomain = $ownerDomain ?? static fn (): string => p202StoredTrackingDomain(1);
    }

    /** @return array{data: array<string, mixed>} */
    public function show(): array
    {
        [$enabled, $lastRun] = $this->read();

        return ['data' => self::state($enabled, $lastRun, time())];
    }

    /**
     * @param array<string, mixed> $payload {enabled: bool, no_own_cron_job?: bool}
     * @param array<string, mixed>|null $server the request ($_SERVER)
     * @return array{data: array<string, mixed>}
     */
    public function set(array $payload, ?array $server = null): array
    {
        PayloadKeys::refuseUnknown($payload, ['enabled', 'no_own_cron_job'], 'the AutoCron setting', [
            'dry_run' => 'is not taken: this setting has no preview (?dry_run=1 is refused too); send the request'
                . ' without it to change the setting, and GET it to read the current value',
        ]);
        [$enable, $noOwnJob] = self::flags($payload);
        $this->holdSettings();
        [$enabled, $lastRun] = $this->read();
        $now = time();

        if ($enable && !$noOwnJob && AutoCronSwitch::ownCronJobRanRecently($lastRun, $enabled, $now)) {
            throw new ConflictException(
                self::CRON_RAN_RECENTLY,
                ['reason' => 'cron_ran_recently'] + self::state($enabled, $lastRun, $now)
            );
        }

        $call = $this->ask($enable ? 'register' : 'deregister', $enabled, $server ?? $_SERVER, $now);

        // The service has switched: from here a failure leaves the two halves apart, and says so.
        try {
            $stmt = $this->conn->prepareWrite('UPDATE 202_users_pref SET auto_cron = ? WHERE user_id = ?');
            $this->conn->bind($stmt, 'ii', [$enable ? 1 : 0, $this->userId]);
            $this->conn->executeUpdate($stmt);
        } catch (\Throwable $e) {
            throw new WriteCommittedException('AutoCron', $e, sprintf(
                'The AutoCron service switched AutoCron %s for this install, but the setting could not be saved'
                    . ' here and still reads %s. Send the same request again: the service takes a repeat.%s',
                self::word($enable),
                self::word($enabled),
                $call->warning === null ? '' : ' ' . $call->warning
            ));
        }

        return ['data' => self::state($enable, $lastRun, $now, $enabled) + ['warning' => $call->warning]];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: bool, 1: bool} enabled, no_own_cron_job
     */
    private static function flags(array $payload): array
    {
        if (!array_key_exists('enabled', $payload) || !is_bool($payload['enabled'])) {
            throw new ValidationException('enabled is required', [
                'enabled' => 'must be true (AutoCron on) or false',
            ]);
        }
        if (!array_key_exists('no_own_cron_job', $payload)) {
            return [$payload['enabled'], false];
        }
        if (!is_bool($payload['no_own_cron_job'])) {
            throw new ValidationException('Invalid no_own_cron_job', ['no_own_cron_job' => 'must be true or false']);
        }
        if ($payload['enabled'] === false) {
            throw new ValidationException('no_own_cron_job goes with enabled true', [
                'no_own_cron_job' => 'is only read when AutoCron is turned on; leave it out to turn AutoCron off',
            ]);
        }

        return [true, $payload['no_own_cron_job']];
    }

    /** The page's lock: a switch here and one there never cross between the service and the setting. */
    private function holdSettings(): void
    {
        try {
            ShownSettings::hold($this->db, $this->userId);
        } catch (SettingsSaveBusy $e) {
            throw new ConflictException(
                'Another save of these settings is still running, so AutoCron was not changed. Try again in a moment.',
                ['reason' => 'settings_busy'],
                $e
            );
        } catch (\Throwable $e) {
            throw new DatabaseException('AutoCron: ' . $e->getMessage(), $e);
        }
    }

    /**
     * @return array{0: bool, 1: ?int} the switch, and when a scheduler (a cron job or AutoCron, never a page's
     *     ping: CronRun) last ran the cron, null for never
     */
    private function read(): array
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT auto_cron FROM 202_users_pref WHERE user_id = ? LIMIT 1');
            $this->conn->bind($stmt, 'i', [$this->userId]);
            $pref = $this->conn->fetchOne($stmt);
            $run = $this->conn->fetchOne(
                $this->conn->prepareWrite('SELECT last_execution_time FROM 202_cronjob_logs WHERE id = 1')
            );
        } catch (\Throwable $e) {
            throw new DatabaseException('AutoCron: ' . $e->getMessage(), $e);
        }
        if ($pref === null) {
            throw new DatabaseException('AutoCron: user ' . $this->userId . ' has no 202_users_pref row');
        }

        return [(int) $pref['auto_cron'] !== 0, $run === null ? null : (int) $run['last_execution_time']];
    }

    /** @return array<string, mixed> */
    private static function state(bool $enabled, ?int $lastRun, int $now, bool $wasOn = false): array
    {
        return [
            'enabled' => $enabled,
            'cron_last_ran_at' => $lastRun,
            'cron_last_ran_seconds_ago' => $lastRun === null ? null : max(0, $now - $lastRun),
            // With AutoCron on, or on until now, the run recorded may be AutoCron's: not known, which is not false.
            'own_cron_job_ran_recently' => $enabled || $wasOn
                ? null
                : AutoCronSwitch::ownCronJobRanRecently($lastRun, false, $now),
        ];
    }

    /**
     * The register or deregister call; returns only when the service said it
     * switched.
     *
     * @param array<string, mixed> $server
     */
    private function ask(string $endpoint, bool $enabled, array $server, int $now): \Prosper202\Cron\AutoCronCall
    {
        $here = static fn (string $reason): array => ['reason' => $reason, 'enabled' => $enabled];
        $service = static fn (string $reason): array => ['upstream' => self::SERVICE] + $here($reason);
        try {
            // Sent to the service, so the owner's stored address, as p202TrackingBaseUrl() (CLAUDE.md #16).
            $address = TrackingBaseUrl::build(($this->ownerDomain)(), $server, dirname(__DIR__, 3));
        } catch (\Throwable $e) {
            throw new UpstreamUnavailableException(
                self::ADDRESS_UNREADABLE,
                UpstreamUnavailableException::RETRY_AFTER,
                $here('address_unreadable'),
                $e
            );
        }
        try {
            $call = $this->client->call($endpoint, AutoCronService::url($endpoint, $address), $now);
        } catch (AutoCronKeyUnreadable $e) {
            if ($e->getPrevious() instanceof MalformedSecretKey) {
                throw new ConflictException($e->getMessage(), $here('switch_off_key_damaged'), $e);
            }
            throw new UpstreamUnavailableException(
                $e->getMessage(),
                UpstreamUnavailableException::RETRY_AFTER,
                $here('switch_off_key_unreadable'),
                $e
            );
        }

        $refusal = AutoCronAnswer::refusal($call->answer);
        if ($refusal === null) {
            return $call;
        }
        if ($refusal === AutoCronAnswer::REFUSED_ADDRESS) {
            throw new ConflictException($refusal, $service('address_refused'));
        }
        if ($refusal === AutoCronAnswer::TOKEN_REFUSED) {
            throw new ConflictException($refusal, $service('switch_off_key_refused'));
        }
        if ($refusal === AutoCronAnswer::UNREACHABLE) {
            // No answer is not "did nothing": the request may have been taken and its answer lost.
            throw new UpstreamUnavailableException(
                $refusal . ' If the service took the change before its answer was lost, sending the same request'
                    . ' again brings the two into line.',
                UpstreamUnavailableException::RETRY_AFTER,
                $service('no_answer')
            );
        }
        throw new UpstreamUnavailableException(
            $refusal,
            UpstreamUnavailableException::RETRY_AFTER,
            $service('turned_away')
        );
    }

    private static function word(bool $on): string
    {
        return $on ? 'on' : 'off';
    }
}
