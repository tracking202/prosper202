<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Apps\Android\InstallTokenKey;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PageRows;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\ReportFilter;
use Prosper202\AdPlatforms\AdConnectionInputException;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\AdPlatforms\AdPlatformUnavailable;
use Prosper202\AdPlatforms\OpenAiAds\AdvertiserApi;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsConnections;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsTestEvent;
use Prosper202\Database\Connection;
use Prosper202\Destinations\Capi\HashMatch;
use Prosper202\Destinations\Capi\PayloadCheck;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\GoogleAdsAccounts;
use Prosper202\Destinations\GoogleAdsApi;
use Prosper202\Destinations\GoogleAdsGeoBids;
use Prosper202\Destinations\GoogleAdsGeoReceipts;
use Prosper202\Destinations\GoogleAdsPicker;
use Prosper202\Destinations\GoogleAdsOAuth;
use Prosper202\Destinations\OpenAiAdsDestination;
use Prosper202\Destinations\OpenAiStrategy\StrategyPreview;
use Prosper202\Destinations\OpenAiStrategy\StrategyRead;
use Prosper202\Destinations\OpenAiStrategy\StrategySettings;
use Api\V3\Support\QueryInt;

/**
 * /destinations: the ad platforms the account sends conversions to
 * (Prosper202\Destinations), a test fire, and each one's delivery log.
 * Credentials are taken and never served: a read says whether they are set.
 */
final class DestinationsController
{
    private readonly Connection $conn;
    private readonly DestinationStore $store;

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?GoogleAdsAccounts $google = null,
        private readonly ?GoogleAdsGeoBids $geoBids = null,
    ) {
        $this->conn = new Connection($db);
        $this->store = new DestinationStore($this->conn);
    }

    public function list(): array
    {
        return ['data' => $this->store->list($this->userId)];
    }

    public function get(int $id): array
    {
        return ['data' => $this->store->get($this->userId, $id) ?? throw self::notFound($id)];
    }

    /** @param array<string, mixed> $payload */
    public function create(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['type', 'name', 'settings', 'credentials'], 'a destination');
        $type = $this->refusing(fn () => $this->store->type(is_string($payload['type'] ?? null) ? $payload['type'] : ''));
        PayloadKeys::refuse([
            ...PayloadKeys::objectErrors($payload, 'settings', [...DestinationStore::COMMON_SETTINGS, ...$type->settingKeys()], 'destination settings'),
            ...PayloadKeys::objectErrors($payload, 'credentials', $type->credentialKeys(), 'destination credentials'),
        ]);
        if (!is_array($payload['settings'] ?? null) || !is_array($payload['credentials'] ?? null)) {
            throw new ValidationException('Validation failed', [is_array($payload['settings'] ?? null) ? 'credentials' : 'settings' => 'Required, an object.']);
        }

        return ['data' => $this->refusing(fn (): array => $this->store->create(
            $this->userId,
            (string) $payload['type'],
            is_string($payload['name'] ?? null) ? $payload['name'] : '',
            $payload['settings'],
            $payload['credentials'],
            time()
        ))];
    }

    /** @param array<string, mixed> $payload */
    public function update(int $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['name', 'enabled', 'settings', 'credentials'], 'a destination update');
        if ($payload === []) {
            throw new ValidationException('Nothing to update', ['body' => 'Send at least one of name, enabled, settings, credentials.']);
        }
        $current = $this->store->get($this->userId, $id) ?? throw self::notFound($id);
        $type = $this->refusing(fn () => $this->store->type((string) $current['type']));
        PayloadKeys::refuse([
            ...PayloadKeys::objectErrors($payload, 'settings', [...DestinationStore::COMMON_SETTINGS, ...$type->settingKeys()], 'destination settings'),
            ...PayloadKeys::objectErrors($payload, 'credentials', $type->credentialKeys(), 'destination credentials'),
        ]);

        return ['data' => $this->refusing(fn (): ?array => $this->store->update($this->userId, $id, $payload, time())) ?? throw self::notFound($id)];
    }

    public function delete(int $id): void
    {
        if (!$this->store->delete($this->userId, $id, time())) {
            throw self::notFound($id);
        }
    }

    public function deletePreview(int $id): array
    {
        $destination = $this->store->get($this->userId, $id) ?? throw self::notFound($id);
        $pending = $this->rows("SELECT COUNT(*) AS n FROM 202_destination_deliveries WHERE user_id = ? AND destination_id = ? AND status = 'pending'", 'ii', [$this->userId, $id]);

        return ['data' => [
            'dry_run' => true,
            'action' => 'delete',
            'resource' => 'destinations',
            'mode' => 'soft',
            'record' => $destination,
            'cascade' => [['resource' => 'pending-deliveries-cancelled', 'count' => (int) ($pending[0]['n'] ?? 0)]],
        ]];
    }

    /**
     * The optimization strategy's reads for a ChatGPT Ads destination
     * (StrategyRead): `parts` (comma separated, default all), `days` for the
     * ad group, goal count and attribution window (default 30, at most 90),
     * `breakeven` to judge ad groups by in place of the measured one, and
     * `campaign_ref` for one ChatGPT campaign's ad groups.
     *
     * @param array<string, mixed> $params
     */
    public function strategy(int $id, array $params): array
    {
        $unknown = array_diff(array_keys($params), ['parts', 'days', 'breakeven', 'campaign_ref']);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', [(string) reset($unknown) => 'Not a parameter of the strategy read. Valid: parts, days, breakeven, campaign_ref']);
        }
        $parts = StrategyRead::PARTS;
        if (array_key_exists('parts', $params)) {
            $given = is_string($params['parts']) ? array_map('trim', explode(',', $params['parts'])) : [];
            $bad = array_diff($given, StrategyRead::PARTS);
            if ($given === [] || $given === [''] || $bad !== []) {
                throw new ValidationException('Validation failed', ['parts' => 'Comma-separated, from: ' . implode(', ', StrategyRead::PARTS) . '.']);
            }
            $parts = array_values(array_unique($given));
        }
        $days = QueryInt::param($params, 'days', StrategyRead::DEFAULT_DAYS, 1, StrategyRead::MAX_DAYS, 'the window in days');
        $breakeven = null;
        if (array_key_exists('breakeven', $params)) {
            $raw = $params['breakeven'];
            if (!is_string($raw) || preg_match('/^\d{1,9}(\.\d{1,2})?$/', $raw) !== 1 || (float) $raw <= 0) {
                throw new ValidationException('Validation failed', ['breakeven' => 'A cost per goal event above 0 in the account currency, such as 42.50.']);
            }
            $breakeven = $raw;
        }
        $campaignRef = null;
        if (array_key_exists('campaign_ref', $params)) {
            if (!is_string($params['campaign_ref']) || $params['campaign_ref'] === '' || strlen($params['campaign_ref']) > 128) {
                throw new ValidationException('Validation failed', ['campaign_ref' => 'A ChatGPT Ads campaign id, such as cmpn_123 (p202 ad-campaign list).']);
            }
            $campaignRef = $params['campaign_ref'];
        }

        return ['data' => $this->refusing(fn (): ?array => (new StrategyRead($this->conn, $this->store))->read($this->userId, $id, $parts, $breakeven, $campaignRef, $days, time())) ?? throw self::notFound($id)];
    }

    /**
     * Set a ChatGPT Ads destination's optimization strategy, `{"optimize":
     * {...}}` (null takes it off), keeping the other settings. A dry run
     * changes nothing and shows the change and, when it switches the
     * strategy on, what the rules would have done with the last 30 days.
     *
     * @param array<string, mixed> $payload
     */
    public function setStrategy(int $id, array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, ['optimize', 'expected_optimize'], 'a strategy change');
        $guard = array_intersect_key($payload, ['expected_optimize' => true]);
        if (!array_key_exists('optimize', $payload)) {
            throw new ValidationException('Validation failed', ['optimize' => 'Required: the strategy as an object, or null to take it off.']);
        }
        $queue = new DestinationQueue($this->conn, $this->store);
        $destination = $this->refusing(fn (): ?array => $queue->forStrategy($this->userId, $id)) ?? throw self::notFound($id);
        $settings = $destination['settings'];
        $types = array_values(array_unique(array_filter([$settings['event_type'] ?? null, ...array_values(is_array($settings['event_types'] ?? null) ? $settings['event_types'] : [])], 'is_string')));
        $next = $this->refusing(fn (): ?array => StrategySettings::validate($payload['optimize'], $types));
        $was = is_array($settings['optimize'] ?? null) ? $settings['optimize'] : null;
        if ($dryRun) {
            // The write's own check, so a preview never promises what the save refuses.
            $to = ($this->refusing(fn (): ?array => $this->store->strategyPreview($this->userId, $id, $next, time(), $guard)) ?? throw self::notFound($id))['optimize'];
            $preview = null;
            if ($to !== null && ($to['enabled'] ?? false) === true) {
                $preview = (new StrategyPreview($this->conn, $queue))->read($destination, $to, time());
            }

            return ['data' => [
                'dry_run' => true,
                'action' => 'set_strategy',
                'resource' => 'destinations',
                'record' => $this->store->get($this->userId, $id) ?? throw self::notFound($id),
                'change' => ['optimize' => ['from' => $was, 'to' => $to]],
                'preview' => $preview,
            ]];
        }

        return ['data' => $this->refusing(fn (): ?array => $this->store->setStrategy($this->userId, $id, $next, time(), $guard)) ?? throw self::notFound($id)];
    }

    /**
     * A test fire the platform checks without saving; with `real` (ChatGPT Ads, reached by an ad connection) a
     * real event, then OpenAI's recent events read back to say whether it arrived.
     *
     * @param array<string, mixed> $payload
     */
    public function test(int $id, array $payload = []): array
    {
        PayloadKeys::refuseUnknown($payload, ['real', 'confirm_counted', 'check_sent_at'], 'a test');
        if (array_key_exists('check_sent_at', $payload)) {
            return $this->checkRealTest($id, $payload);
        }
        $real = $payload['real'] ?? false;
        if (!is_bool($real)) {
            throw new ValidationException('Validation failed', ['real' => 'true sends a real ChatGPT Ads event and reads it back; leave it out for a check that saves nothing.']);
        }
        // A real event is saved and counted by OpenAI: it is sent only when the request says it knows that.
        if ($real && ($payload['confirm_counted'] ?? null) !== true) {
            $counted = 'A real test event is saved by OpenAI and counted as a conversion of the pixel.'
                . ' Send "confirm_counted": true with "real": true to send it, or leave real out for a check'
                . ' that saves nothing.';
            throw new ValidationException('Validation failed', ['confirm_counted' => $counted]);
        }
        if (!$real && array_key_exists('confirm_counted', $payload)) {
            $alone = 'Goes with "real": true; leave both out for a check that saves nothing.';
            throw new ValidationException('Validation failed', ['confirm_counted' => $alone]);
        }
        if ($real) {
            try {
                $answer = (new OpenAiAdsTestEvent(
                    $this->conn,
                    new AdConnectionStore($this->conn),
                    $this->store,
                    AdvertiserApi::fromEnvironment(\Api\V3\Support\ServerStateStore::forInstall($this->conn->writeConnection())),
                    new OpenAiAdsDestination(AdvertiserApi::eventsSender())
                ))->send($this->userId, $id, time());
            } catch (AdConnectionInputException $e) {
                throw new ValidationException($e->getMessage(), ['real' => $e->getMessage()], $e);
            } catch (AdPlatformUnavailable $e) {
                throw UpstreamUnavailableException::forAdPlatform($e, OpenAiAdsConnections::PLATFORM);
            }

            return ['data' => $answer ?? throw self::notFound($id)];
        }

        return ['data' => $this->refusing(fn (): ?array => (new DestinationQueue($this->conn, $this->store))->testFire($this->userId, $id, time())) ?? throw self::notFound($id)];
    }

    /**
     * Read OpenAI's recent events again for a real test event already sent,
     * by the `sent_at` its answer gave. Only reads: nothing is sent, so no
     * `confirm_counted`, and it does not go with `real`.
     *
     * @param array<string, mixed> $payload
     */
    private function checkRealTest(int $id, array $payload): array
    {
        foreach (['real', 'confirm_counted'] as $other) {
            if (array_key_exists($other, $payload)) {
                $why = 'check_sent_at only reads the event already sent; it does not go with ' . $other . '.';
                throw new ValidationException('Validation failed', [$other => $why]);
            }
        }
        $sentAt = $payload['check_sent_at'];
        if (!is_int($sentAt) || $sentAt <= 0) {
            $why = 'A whole number of Unix seconds: the sent_at of the real test event\'s answer.';
            throw new ValidationException('Validation failed', ['check_sent_at' => $why]);
        }
        $state = \Api\V3\Support\ServerStateStore::forInstall($this->conn->writeConnection());
        try {
            $answer = (new OpenAiAdsTestEvent(
                $this->conn,
                new AdConnectionStore($this->conn),
                $this->store,
                AdvertiserApi::fromEnvironment($state),
                new OpenAiAdsDestination(AdvertiserApi::eventsSender())
            ))->check($this->userId, $id, $sentAt, time());
        } catch (AdConnectionInputException $e) {
            // The field the refusal is about: the time, the destination, or the connection's key.
            throw new ValidationException($e->getMessage(), [$e->field => $e->getMessage()], $e);
        } catch (AdPlatformUnavailable $e) {
            throw UpstreamUnavailableException::forAdPlatform($e, OpenAiAdsConnections::PLATFORM);
        }

        return ['data' => $answer ?? throw self::notFound($id)];
    }

    /**
     * Put failed or withheld conversions back in the queue with all their
     * tries: the one `delivery_id` names, or every one of `status`. With
     * `real_sale` the caller says the delivery held back because its click
     * looks like a bot is a real sale (BotHold), and it is sent.
     *
     * @param array<string, mixed> $payload
     */
    public function resend(int $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['delivery_id', 'status', 'real_sale'], 'a resend');
        $hasDelivery = array_key_exists('delivery_id', $payload);
        if ($hasDelivery === array_key_exists('status', $payload)) {
            throw new ValidationException('Validation failed', ['body' => 'Send delivery_id (one delivery) or status (every delivery of it: ' . implode(' or ', DestinationQueue::RESENDABLE) . '), not both.']);
        }
        $realSale = $payload['real_sale'] ?? false;
        if (!is_bool($realSale)) {
            throw new ValidationException('Validation failed', ['real_sale' => 'Must be true or false.']);
        }
        $deliveryId = null;
        if ($hasDelivery) {
            $deliveryId = $payload['delivery_id'];
            if (!is_int($deliveryId) || $deliveryId <= 0) {
                throw new ValidationException('Validation failed', ['delivery_id' => 'Must be a delivery id, a whole number greater than 0 (p202 destination deliveries).']);
            }
        } elseif (!is_string($payload['status']) || !in_array($payload['status'], DestinationQueue::RESENDABLE, true)) {
            throw new ValidationException('Validation failed', ['status' => 'Must be one of: ' . implode(', ', DestinationQueue::RESENDABLE)]);
        }
        $queue = new DestinationQueue($this->conn, $this->store);
        $result = $this->refusing(fn (): ?array => $queue->resend($this->userId, $id, $deliveryId, $hasDelivery ? '' : (string) $payload['status'], time(), $realSale))
            ?? throw self::notFound($id);
        if ($hasDelivery && $result['queued'] === 0) {
            throw new ValidationException('Nothing to send again', ['delivery_id' => 'Delivery ' . $deliveryId . ' is not a failed or withheld conversion of destination ' . $id . '.']);
        }

        return ['data' => $result];
    }

    /**
     * Queue the paid conversions of the last `days` this destination has no
     * delivery for (recorded before it existed, or while it was off).
     *
     * @param array<string, mixed> $payload
     */
    public function backfill(int $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['days'], 'a backfill');
        if (!is_int($payload['days'] ?? null)) {
            throw new ValidationException('Validation failed', ['days' => 'Required: how many days back, a whole number.']);
        }

        return ['data' => $this->refusing(fn (): ?array => (new DestinationQueue($this->conn, $this->store))->backfill($this->userId, $id, $payload['days'], time())) ?? throw self::notFound($id)];
    }

    /**
     * Where to send a browser to connect a Google Ads destination to the
     * operator's Google account. The callback is the Setup page on this
     * install, signed in as the same user.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public function oauthStart(int $id, array $server): array
    {
        return ['data' => $this->refusing(fn (): ?array => GoogleAdsOAuth::start($this->store, $this->userId, $id, GoogleAdsOAuth::redirectUri($server), time())) ?? throw self::notFound($id)];
    }

    /**
     * The Google Ads accounts a connected destination's Google user can
     * send conversions to, read from Google now.
     */
    public function googleAdsAccounts(int $id): array
    {
        return ['data' => $this->refusing(fn (): ?array => $this->picker()->accounts($this->userId, $id)) ?? throw self::notFound($id)];
    }

    /**
     * An account's conversion actions that take uploaded clicks: the
     * destination's own account, or the one customer_id names.
     *
     * @param array<string, mixed> $params
     */
    public function googleAdsConversionActions(int $id, array $params): array
    {
        $unknown = array_diff(array_keys($params), ['customer_id', 'login_customer_id']);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', [(string) reset($unknown) => 'Not a parameter of this list. Valid: customer_id, login_customer_id']);
        }
        $ids = [];
        foreach (['customer_id', 'login_customer_id'] as $key) {
            $value = $params[$key] ?? null;
            if ($value !== null && (!is_string($value) || $value === '')) {
                throw new ValidationException('Invalid parameter', [$key => 'A Google Ads customer ID, 10 digits (123-456-7890).']);
            }
            $ids[$key] = $value;
        }

        return ['data' => $this->refusing(fn (): ?array => $this->picker()->conversionActions($this->userId, $id, $ids['customer_id'], $ids['login_customer_id']))
            ?? throw self::notFound($id)];
    }

    /**
     * Set the destination's account and conversion action by name or ID,
     * from Google's lists.
     *
     * @param array<string, mixed> $payload
     */
    public function googleAdsPick(int $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['account', 'conversion_action'], 'a Google Ads pick');
        $choice = [];
        foreach (['account', 'conversion_action'] as $key) {
            $value = $payload[$key] ?? null;
            if ($value !== null && (!is_string($value) || trim($value) === '')) {
                throw new ValidationException('Validation failed', [$key => 'A name or an ID, as text; leave it out to keep or take the only one.']);
            }
            $choice[$key] = $value;
        }

        return ['data' => $this->refusing(fn (): ?array => $this->picker()->pick($this->userId, $id, $choice['account'], $choice['conversion_action'], time()))
            ?? throw self::notFound($id)];
    }

    private function picker(): GoogleAdsPicker
    {
        return new GoogleAdsPicker($this->store, $this->google ?? new GoogleAdsAccounts());
    }

    /** The geo report parameters a location bid change is judged on. */
    public const GEO_BID_REPORT_PARAMS = ['level', 'metric', 'target', 'max_increase'];

    /**
     * The campaigns of a connected Google Ads destination's account, with
     * whether location bids would be written to each.
     */
    public function googleAdsCampaigns(int $id): array
    {
        return ['data' => $this->answeringGoogle(function () use ($id): ?array {
            $destination = $this->picker()->connected($this->userId, $id, true);
            if ($destination === null) {
                return null;
            }
            [$customerId, $loginCustomerId] = self::googleAccount($destination['settings'], $id);

            return ['customer_id' => $customerId] + $this->geoBids()->campaigns($destination['credentials'], $customerId, $loginCustomerId);
        }) ?? throw self::notFound($id)];
    }

    /**
     * POST /destinations/{id}/google-ads/geo-bids: Geo Confidence's calls
     * (GET /reports/geo over `report`), written to one campaign of the
     * destination's Google Ads account as location bid adjustments and
     * excluded locations (GoogleAdsGeoBids, which never widens where the
     * campaign shows). `?dry_run=1` answers what would change, Google's own
     * check of it, and `plan`, the fingerprint of the changes; applying takes
     * that plan back and is refused with a 409 when the campaign or the
     * report no longer gives the same changes, so what is written is what
     * was previewed.
     *
     * The report must name a traffic source (ppc_account_id or
     * ppc_network_id), so only the clicks Google sent decide Google's bids;
     * all_traffic_sources: true requires neither filter to select a source.
     *
     * @param array<string, mixed> $payload
     */
    public function googleAdsGeoBids(int $id, array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, ['campaign_id', 'report', 'plan', 'all_traffic_sources'], 'a Google Ads location bid change');
        $errors = [];
        $campaignId = $payload['campaign_id'] ?? null;
        if (is_int($campaignId) && $campaignId > 0) {
            $campaignId = (string) $campaignId;
        }
        if (!is_string($campaignId) || preg_match('/\A[1-9][0-9]{0,18}\z/D', trim($campaignId)) !== 1) {
            $errors['campaign_id'] = 'required: a Google Ads campaign ID (GET /destinations/' . $id . '/google-ads/campaigns lists them)';
        }
        $plan = $payload['plan'] ?? null;
        if ($plan !== null && (!is_string($plan) || preg_match('/\A[0-9a-f]{16}\z/D', $plan) !== 1)) {
            $errors['plan'] = 'must be the plan a preview (?dry_run=1) answered';
        } elseif ($plan === null && !$dryRun) {
            $errors['plan'] = 'required to apply: preview first with ?dry_run=1 and send back the plan it answered, so what is written is what you saw';
        }
        $allSources = $payload['all_traffic_sources'] ?? false;
        if (!is_bool($allSources)) {
            $errors['all_traffic_sources'] = 'must be true or false';
        }
        $accepted = [...ReportFilter::params(), ...self::GEO_BID_REPORT_PARAMS];
        PayloadKeys::refuse(PayloadKeys::objectErrors($payload, 'report', $accepted, 'GET /reports/geo parameters', static function (array $report): array {
            $out = [];
            foreach ($report as $key => $value) {
                if (!is_string($value) && !is_int($value)) {
                    $out[(string) $key] = 'must be text or a whole number, as in the report\'s query string';
                }
            }

            return $out;
        }) + $errors);
        $report = array_map('strval', (array) ($payload['report'] ?? []));
        $sources = ReportFilter::trafficSourceSelection($report);
        if ($allSources && ($sources['named'] || $sources['includes_no_source'])) {
            throw new ValidationException('Invalid report', [
                'all_traffic_sources' => 'Remove the ppc_account_id and ppc_network_id filters to judge every traffic source, or omit all_traffic_sources to use a named source.',
            ]);
        }
        if (!$allSources && (!$sources['named'] || $sources['includes_no_source'])) {
            throw new ValidationException('Invalid report', [
                'report' => 'Name the traffic source whose clicks Google sent (ppc_account_id or ppc_network_id), without selecting clicks with no source.'
                    . ' To judge on every source\'s clicks, remove those filters and send all_traffic_sources: true.',
            ]);
        }
        $campaignId = trim((string) $campaignId);

        return ['data' => $this->answeringGoogle(function () use ($id, $campaignId, $report, $plan, $dryRun, $allSources, $sources): ?array {
            $destination = $this->picker()->connected($this->userId, $id, true);
            if ($destination === null) {
                return null;
            }
            [$customerId, $loginCustomerId] = self::googleAccount($destination['settings'], $id);
            $geo = $this->conn->transaction(fn (): array => (new ReportsController($this->db, $this->userId))->geo($report, includeObservations: true));
            if ($geo['judged'] !== true) {
                throw new ValidationException('Not judged', ['report' => 'The locations were not judged, so there is nothing to write: '
                    . (is_string($geo['not_judged_because'] ?? null) ? $geo['not_judged_because'] : 'see GET /reports/geo')]);
            }
            // The report's own lists are withheld when its figures pool several traffic source accounts' cost.
            $pooled = is_string($geo['exports_withheld_because'] ?? null) ? $geo['exports_withheld_because'] : null;
            if ($pooled !== null && !$allSources) {
                throw new ValidationException('Pooled figures', ['report' => $pooled
                    . ' Name one traffic source account (ppc_account_id), or remove the source filters and send all_traffic_sources: true to judge on every source\'s clicks.']);
            }
            $sourceScope = [$allSources, $sources['accounts'], $sources['networks'], $sources['includes_no_source'],
                $geo['cost_basis']['traffic_source_accounts'], $pooled !== null];
            $rows = [];
            $level = (string) $geo['level'];
            foreach ($geo['data'] as $row) {
                $rows[] = [
                    'location' => (string) $row['location'],
                    'name' => (string) $row['name'],
                    'country_code' => is_string($row['country_code']) ? $row['country_code'] : null,
                    'region_name' => is_string($row['region_name']) ? $row['region_name'] : null,
                    'class' => (string) $row['class'],
                    'bid_adjustment' => (float) $row['bid_adjustment'],
                    'ambiguous' => ($row['ambiguous'] ?? false) === true,
                    'observations' => $row['observations'],
                    'evidence' => hash('sha256', implode('', $row['observations'])),
                ];
            }
            $observations = [];
            foreach ($rows as $row) {
                $observations[] = [$row['location'], $row['country_code'], $row['region_name'], $row['evidence']];
            }
            sort($observations);
            // Two report names can resolve to one Google location. The whole report's
            // observations stop a fresh preview from picking its other name instead.
            $reportEvidence = hash('sha256', json_encode([$level, $observations], JSON_THROW_ON_ERROR));
            $receipts = new GoogleAdsGeoReceipts($this->conn, $this->userId, $customerId, $campaignId);
            $locked = $receipts->locked(function () use ($receipts, $destination, $customerId, $loginCustomerId, $campaignId, $level, $rows, $reportEvidence, $geo, $allSources, $pooled, $sourceScope, $plan, $dryRun, $id): array {
                $bids = $this->geoBids();
                $evidence = array_values(array_unique(array_merge([], ...array_column($rows, 'observations'))));
                $planned = $bids->plan($destination['credentials'], $customerId, $loginCustomerId, $campaignId, $level, $rows,
                    $receipts->pendingTargets(), $reportEvidence,
                    static fn (array $confirmed): array => $receipts->forPlan($evidence, $reportEvidence, $confirmed));
                $receipts->resolveTargets($planned['confirmed']);

                $key = InstallTokenKey::load($this->db) ?? throw new \RuntimeException('The installation approval key is unavailable.');
                $approval = json_encode([
                    $this->userId, $id, $planned['plan'], $reportEvidence, $geo['model']['metric'] ?? null, $geo['model']['target'] ?? null, $sourceScope,
                ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                $freshPlan = substr(hash_hmac('sha256', "google-ads-geo-approval\0" . $approval, $key), 0, 16);
                $answer = [
                    'dry_run' => $dryRun,
                    'destination_id' => $id,
                    'customer_id' => $customerId,
                    'campaign' => $planned['campaign'],
                    'report' => [
                        'level' => $geo['level'],
                        'metric' => $geo['model']['metric'] ?? null,
                        'target' => $geo['model']['target'] ?? null,
                        'all_traffic_sources' => $allSources,
                    ],
                    'changes' => $planned['changes'],
                    'left_alone' => $planned['left_alone'],
                    'verification_pending' => $planned['verification_pending'],
                    'warnings' => $pooled === null ? $planned['warnings']
                        : [...$planned['warnings'], 'These figures pool every traffic source account\'s cost, so other sources\' results move this campaign\'s bids.'],
                    'plan' => $freshPlan,
                ];
                if ($dryRun) {
                    return $answer + [
                        'plan_matches' => $plan === null ? null : $plan === $freshPlan,
                        'google_check' => $bids->check($destination['credentials'], $customerId, $loginCustomerId, $planned['operations']),
                    ];
                }
                if ($planned['verification_pending']) {
                    throw new ConflictException('Google Ads has not confirmed an earlier write in this campaign. Preview again to check it before sending more changes.', [
                        'reason' => 'pending_verification',
                    ]);
                }

                if ($plan === null || !hash_equals($freshPlan, $plan)) {
                    throw new ConflictException('The changes are no longer the ones previewed: the campaign, its locations or the report moved since. Nothing was changed; preview again.', [
                        'previewed' => $plan,
                    ]);
                }

                $claims = $planned['claims'];
                $receipts->reserve($claims);
                try {
                    $applied = $bids->apply($destination['credentials'], $customerId, $loginCustomerId, $campaignId, $planned);
                } catch (DestinationInputException | AdPlatformUnavailable $e) {
                    if (!$e instanceof AdPlatformUnavailable || $e->reason !== AdPlatformUnavailable::UNCONFIRMED) {
                        $receipts->resolve($claims, 'retryable');
                    }
                    throw $e;
                }
                $receipts->resolve($claims, 'applied');

                return $answer + ['applied' => $applied];
            });
            if ($locked === null) {
                throw new ConflictException('A Google Ads location bid request is already running for this campaign. Preview again after it completes.', [
                    'reason' => 'campaign_busy',
                ]);
            }

            return $locked['result'];
        }) ?? throw self::notFound($id)];
    }

    private function geoBids(): GoogleAdsGeoBids
    {
        return $this->geoBids ?? new GoogleAdsGeoBids(new GoogleAdsApi());
    }

    /**
     * The destination's account and the manager it is reached through.
     *
     * @param array<string, mixed> $settings
     * @return array{0: string, 1: ?string}
     */
    private static function googleAccount(array $settings, int $id): array
    {
        $customerId = $settings['customer_id'] ?? null;
        if (!is_string($customerId) || preg_match('/\A[0-9]{10}\z/D', $customerId) !== 1) {
            throw new DestinationInputException('customer_id', 'This destination has no Google Ads account yet: pick one first (POST /destinations/' . $id . '/google-ads/pick, or Setup › Destinations).');
        }
        $login = $settings['login_customer_id'] ?? null;
        if ($login !== null && $login !== '' && (!is_string($login) || preg_match('/\A[0-9]{10}\z/D', $login) !== 1)) {
            throw new DestinationInputException('login_customer_id', 'This destination\'s login customer ID is not 10 digits: pick its account again (POST /destinations/' . $id . '/google-ads/pick).');
        }

        return [$customerId, is_string($login) && $login !== '' ? $login : null];
    }

    /**
     * A call to Google Ads: a refusal of the request is a 422 naming its
     * field, Google not reached or not confirming a write the ad platforms'
     * upstream answers (503, 429, 502).
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function answeringGoogle(callable $call): mixed
    {
        try {
            return $this->refusing($call);
        } catch (AdPlatformUnavailable $e) {
            throw UpstreamUnavailableException::forAdPlatform($e, 'google_ads');
        }
    }

    /** @param array<string, mixed> $params */
    public function deliveries(int $id, array $params): array
    {
        if ($this->store->get($this->userId, $id) === null) {
            throw self::notFound($id);
        }
        $unknown = array_diff(array_keys($params), ['status', 'kind', 'conv_id', 'time_from', 'time_to', 'limit', 'offset']);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', [(string) reset($unknown) => 'Not a parameter of the delivery log. Valid: status, kind, conv_id, time_from, time_to, limit, offset']);
        }
        $limit = AppPostbacksController::boundedInt($params, 'limit', 50, 1, 500);
        $offset = AppPostbacksController::boundedInt($params, 'offset', 0, 0, PHP_INT_MAX);
        $where = ['user_id = ?', 'destination_id = ?'];
        $types = 'ii';
        $binds = [$this->userId, $id];
        foreach (['kind' => [DestinationQueue::KIND_CONVERSION, DestinationQueue::KIND_CORRECTION, DestinationQueue::KIND_TEST]] as $param => $allowed) {
            if (isset($params[$param]) && $params[$param] !== '') {
                if (!in_array($params[$param], $allowed, true)) {
                    throw new ValidationException('Invalid filter value', [$param => 'Must be one of: ' . implode(', ', $allowed)]);
                }
                $where[] = $param . ' = ?';
                $types .= 's';
                $binds[] = $params[$param];
            }
        }
        foreach (['conv_id' => 'conv_id = ?', 'time_from' => 'created_at >= ?', 'time_to' => 'created_at <= ?'] as $param => $condition) {
            if (isset($params[$param]) && $params[$param] !== '') {
                $where[] = $condition;
                $types .= 'i';
                $binds[] = AppPostbacksController::strictInt($params[$param], $param, 'Invalid filter value', 'Must be an integer');
            }
        }
        $summary = array_fill_keys(DestinationQueue::STATUSES, 0);
        foreach ($this->rows('SELECT status, COUNT(*) AS n FROM 202_destination_deliveries WHERE ' . implode(' AND ', $where) . ' GROUP BY status', $types, $binds) as $row) {
            $summary[(string) $row['status']] = (int) $row['n'];
        }
        if (isset($params['status']) && $params['status'] !== '') {
            if (!in_array($params['status'], DestinationQueue::STATUSES, true)) {
                throw new ValidationException('Invalid filter value', ['status' => 'Must be one of: ' . implode(', ', DestinationQueue::STATUSES)]);
            }
            $where[] = 'status = ?';
            $types .= 's';
            $binds[] = $params['status'];
        }
        $sql = ' FROM 202_destination_deliveries WHERE ' . implode(' AND ', $where);
        $total = (int) ($this->rows('SELECT COUNT(*) AS n' . $sql, $types, $binds)[0]['n'] ?? 0);
        $data = [];
        foreach (
            $this->rows('SELECT delivery_id, conv_id, kind, status, attempts, next_attempt_at, last_status_code, last_error, summary, created_at, sent_at'
            . $sql . ' ORDER BY delivery_id DESC LIMIT ? OFFSET ?', $types . 'ii', [...$binds, PageRows::fetchLimit($limit), $offset]) as $row
        ) {
            foreach (['delivery_id', 'conv_id', 'attempts', 'next_attempt_at', 'last_status_code', 'created_at', 'sent_at'] as $int) {
                $row[$int] = $row[$int] === null ? null : (int) $row[$int];
            }
            $row['summary'] = $row['summary'] === null ? null : json_decode((string) $row['summary'], true);
            $data[] = $row;
        }
        [$data, $truncated] = PageRows::cut($data, $limit);

        return ['data' => $data, 'truncated' => $truncated, 'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset], 'meta' => ['summary' => $summary]];
    }

    /**
     * A conversion payload someone sends an ad platform themselves (Meta,
     * TikTok, Google, Google Ads or LinkedIn), read the way the platform
     * would: what would get it rejected and what to fix. Nothing is stored
     * or sent. `payload` is the request body as text (a curl command or a
     * POST line before it is skipped) or as JSON.
     *
     * @param array<string, mixed> $payload
     */
    public function payloadCheck(array $payload, int $now): array
    {
        PayloadKeys::refuseUnknown($payload, ['payload'], 'a payload check');
        $value = $payload['payload'] ?? null;
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            if ($value === false) {
                throw new ValidationException('Validation failed', ['payload' => 'The payload could not be read back as JSON: ' . json_last_error_msg() . '.']);
            }
        }
        if (!is_string($value)) {
            throw new ValidationException('Validation failed', ['payload' => 'Required: the request body you send the platform, as text or as JSON.']);
        }
        if (strlen($value) > PayloadCheck::MAX_BYTES) {
            throw new ValidationException('Validation failed', ['payload' => 'At most ' . PayloadCheck::MAX_BYTES . ' bytes; send one request body.']);
        }

        return ['data' => PayloadCheck::report($value, (float) $now * 1000)];
    }

    /**
     * Which platform's clean-up of an email address or phone number gives a
     * SHA-256 hash someone sent, or with no hash each platform's version and
     * its hash. Nothing is stored or sent.
     *
     * @param array<string, mixed> $payload
     */
    public function hashMatch(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['value', 'hash', 'calling_code'], 'a hash match');
        $errors = [];
        foreach (['value' => true, 'hash' => false, 'calling_code' => false] as $key => $required) {
            if (array_key_exists($key, $payload) ? !is_string($payload[$key]) : $required) {
                $errors[$key] = match ($key) {
                    'value' => 'Required: the email address or phone number, as text.',
                    'hash' => 'The SHA-256 hash to compare, as text (64 characters, 0-9 and a-f), or leave it out to list each version.',
                    default => 'The calling code for a phone number written without one, as text ("1", "44"), or leave it out.',
                };
            }
        }
        $code = $payload['calling_code'] ?? '';
        if ($errors === [] && preg_match('/\A\+?[0-9]{0,4}\z/D', trim((string) $code)) !== 1) {
            $errors['calling_code'] = 'Digits, one to four ("1", "44"), with or without a +.';
        }
        if ($errors !== []) {
            throw new ValidationException('Validation failed', $errors);
        }
        if (strlen((string) $payload['value']) > 320) {
            $errors['value'] = 'One email address (at most 320 characters) or phone number.';
        }
        if (strlen((string) ($payload['hash'] ?? '')) > 200) {
            $errors['hash'] = 'One hash, at most 200 characters (a SHA-256 hash is 64).';
        }
        if ($errors !== []) {
            throw new ValidationException('Validation failed', $errors);
        }

        return ['data' => HashMatch::match((string) $payload['value'], (string) $code, (string) ($payload['hash'] ?? ''))];
    }

    /**
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private function refusing(callable $write): mixed
    {
        try {
            return $write();
        } catch (DestinationInputException $e) {
            throw new ValidationException($e->getMessage(), [$e->field => $e->getMessage()], $e);
        }
    }

    /**
     * @param list<mixed> $binds
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, string $types, array $binds): array
    {
        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, $types, $binds);

        return $this->conn->fetchAll($stmt);
    }

    private static function notFound(int $id): NotFoundException
    {
        return new NotFoundException('Destination ' . $id . ' not found; p202 destination list shows yours.');
    }
}
