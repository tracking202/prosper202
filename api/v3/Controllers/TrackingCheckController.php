<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TrackingBaseLookup;
use Api\V3\Support\TrackingCheckLimit;
use Prosper202\Conversion\ClickIdParameters;
use Prosper202\Database\Connection;
use Prosper202\Setup\TrackingCheck\CheckTurn;
use Prosper202\Setup\TrackingCheck\InstallRequests;
use Prosper202\Setup\TrackingCheck\TestUrl;
use Prosper202\Setup\TrackingCheck\TrackingCheck;
use Prosper202\Setup\TrackingCheck\TrackingHealth;

/**
 * "Is my tracking working?": GET /setup/tracking-check reads what the
 * account's records say (TrackingHealth); POST /setup/tracking-check runs a
 * test click, postback and conversion through this install's own public
 * endpoints (TrackingCheck), or through the postback or pixel URL in `url`.
 * A check that fails is an answer, not an error.
 */
final class TrackingCheckController
{
    use StatementHelpers;
    use TrackingBaseLookup;

    /** The API areas a check makes records in, its own first. */
    public const WRITTEN_AREAS = ['setup', 'aff-networks', 'campaigns', 'trackers', 'clicks', 'conversions'];

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?InstallRequests $requests = null,
    ) {
    }

    /**
     * @param array<string, mixed> $params the query
     * @return array{data: array<string, mixed>}
     */
    public function show(array $params = []): array
    {
        self::refuseQuery($params);

        return ['data' => TrackingHealth::read(
            new Connection($this->db),
            $this->userId,
            $this->trackingDomain(),
            $this->trackingBaseUrl(),
            time()
        )];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $params the query
     * @return array{data: array<string, mixed>}
     */
    public function run(array $payload, TrackingCheckLimit $limit, array $params = []): array
    {
        self::refuseQuery($params);
        PayloadKeys::refuseUnknown($payload, ['url'], 'a tracking check');
        $url = null;
        if (array_key_exists('url', $payload)) {
            $url = is_string($payload['url'])
                ? TestUrl::parse($payload['url'], ClickIdParameters::ofEveryAccount(new Connection($this->db))[$this->userId] ?? [], $this->trackingBaseUrl())
                : 'A postback or pixel URL, as text.';
            if (!$url instanceof TestUrl) {
                throw new ValidationException('The URL cannot be tested', ['url' => $url]);
            }
        }
        require_once dirname(__DIR__, 3) . '/202-config/version.php';
        $requests = $this->requests ?? new InstallRequests($this->trackingDomain(), $_SERVER, dirname(__DIR__, 3));
        $run = fn (): array => (new TrackingCheck($this->db, $requests, PROSPER202_VERSION))->run($this->userId, $url);
        try {
            // A URL no network could fill in is answered without a request or a record.
            $check = $url?->problem() !== null ? $run() : CheckTurn::take(new Connection($this->db), static function () use ($limit, $run): array {
                $limit->take();

                return $run();
            });
        } catch (\RangeException $e) {
            throw new ConflictException($e->getMessage());
        }
        if ($check === null) {
            throw new ConflictException('Another tracking check is running on this install, and they run one at a time.'
                . ' Nothing was recorded. Try again in a minute.');
        }

        return ['data' => $check];
    }

    /** @param array<string, mixed> $params */
    private static function refuseQuery(array $params): void
    {
        $unknown = array_diff_key($params, ['staged' => true, 'dry_run' => true]);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', array_fill_keys(
                array_map(strval(...), array_keys($unknown)),
                'A tracking check takes no parameters.'
            ));
        }
    }
}
