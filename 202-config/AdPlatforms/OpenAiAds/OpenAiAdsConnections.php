<?php

declare(strict_types=1);

namespace Prosper202\AdPlatforms\OpenAiAds;

use Prosper202\AdPlatforms\AdConnectionInputException;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\AdPlatforms\AdPlatformUnavailable;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\DestinationStore;

/**
 * A ChatGPT Ads (OpenAI Ads) connection: one Advertiser API key, verified
 * with GET /ad_account, and the setup that key can do for the operator,
 * each step shown and skippable:
 *
 * 1. pixel: find the account's web pixel (GET /conversions/pixels) or
 *    create one;
 * 2. conversions_key: create a Conversions API key;
 * 3. destination: an `openai_ads` destination with both, when this version
 *    of Prosper202 has that destination type;
 * 4. event_settings: one event setting per event type, 30-day click window,
 *    tied to the pixel's source.
 *
 * Pixel and key creation can be off for an account: OpenAI then answers 404
 * there, and the step asks for the pixel id or key from Ads Manager and says
 * why. A step that ran before is kept, so setup can be run again; a run that
 * names another pixel or key than the last one moves the destination to it.
 *
 * Nothing here holds a database lock across a request to OpenAI.
 */
final class OpenAiAdsConnections
{
    public const PLATFORM = 'openai_ads';
    /** The destination type this setup creates; registered by the ChatGPT Ads destination. */
    public const DESTINATION_TYPE = 'openai_ads';
    public const STEPS = ['pixel', 'conversions_key', 'destination', 'event_settings'];
    /** OpenAI's standard event types an event setting can be made for here (custom ones are made in Ads Manager). */
    public const EVENT_TYPES = [
        'order_created', 'lead_created', 'registration_completed', 'subscription_created', 'trial_started',
        'appointment_scheduled', 'checkout_started', 'items_added', 'contents_viewed', 'page_viewed',
    ];
    public const DEFAULT_EVENT_TYPE = 'order_created';
    public const ATTRIBUTION_WINDOW_DAYS = 30;
    public const PIXEL_NAME = 'Prosper202';
    public const KEY_NAME = 'Prosper202 server events';
    private const MAX_PAGES = 10;
    /** A step with one of these outcomes got a usable answer from OpenAI or stored what it was given. */
    private const DONE_OUTCOMES = ['created', 'found', 'given', 'changed'];
    private const NOT_ENABLED = 'OpenAI answered 404 Not found: %s is not switched on for this ad account. Ask your OpenAI partner representative to enable it, or %s';

    /** @var list<string> the kinds of the answers a setup run did not get from OpenAI (an outage, its limit) */
    private array $unreached = [];
    /** @var list<string> why OpenAI's answers in a setup run could not be used (not about the key, not an outage) */
    private array $unusable = [];
    /** What OpenAI said when it refused the stored key during a setup run, or null. */
    private ?string $keyRefused = null;

    public function __construct(
        private readonly AdConnectionStore $store,
        private readonly AdvertiserApi $api,
        private readonly DestinationStore $destinations,
        private readonly string $installId,
    ) {
    }

    /**
     * Verify the key with GET /ad_account and store the connection. Nothing is stored for a key OpenAI refuses or
     * could not be asked about.
     *
     * @return array<string, mixed> the connection as AdConnectionStore::get() shapes it
     * @throws AdConnectionInputException for a key OpenAI refuses
     * @throws AdPlatformUnavailable when OpenAI could not be asked: that says nothing about the key
     */
    public function connect(int $userId, #[\SensitiveParameter] string $key, ?int $ppcAccountId, int $now): array
    {
        $key = self::advertiserKey($key);
        $account = $this->account($key);
        if (is_string($account)) {
            throw new AdConnectionInputException('api_key', $account);
        }

        return $this->store->create($userId, self::PLATFORM, $ppcAccountId, $account, ['advertiser_api_key' => $key], $now);
    }

    /**
     * Read the account again: name, currency and time zone are refreshed; a refused key marks the connection. Null
     * when the account has no such connection.
     *
     * @return array<string, mixed>|null
     * @throws AdPlatformUnavailable when OpenAI could not be asked: the check is recorded (last_error, checked_at),
     *         the status stays as it was, and the connection is in the exception's context
     */
    public function check(int $userId, int $connectionId, int $now): ?array
    {
        $connection = $this->store->forCalling($userId, $connectionId);
        if ($connection === null) {
            return null;
        }
        $key = $connection['credentials']['advertiser_api_key'] ?? '';
        $answer = $this->api->get($key, 'ad_account');
        $account = $answer->isOk() ? self::accountOf($answer) : null;
        if ($answer->kind === AdvertiserAnswer::KEY_REFUSED) {
            // Only a refusal says the key is bad; an outage says nothing about it (CLAUDE.md #11).
            $refused = AdConnectionStore::STATUS_KEY_REFUSED;
            $this->store->recordCheck($userId, $connectionId, null, $refused, (string) $answer->error, $now);
        } elseif (!is_array($account)) {
            // The check is recorded with the status left as it was, and the caller is told it was not made.
            $why = $account ?? (string) $answer->error;
            $status = $this->statusOf($userId, $connectionId);
            $this->store->recordCheck($userId, $connectionId, null, $status, $why, $now);

            throw new AdPlatformUnavailable(
                self::reasonOf($answer),
                self::notAsked($answer, 'the check was not made and the connection is as it was') . ': ' . $why,
                ['connection' => $this->store->get($userId, $connectionId)]
            );
        } elseif ($account['ref'] !== $connection['account_ref']) {
            $this->store->recordCheck($userId, $connectionId, null, AdConnectionStore::STATUS_KEY_REFUSED, 'The stored key now reaches ad account ' . $account['ref'] . ', not ' . $connection['account_ref'] . '; replace it with this account\'s key.', $now);
        } else {
            $this->store->recordCheck($userId, $connectionId, $account, AdConnectionStore::STATUS_CONNECTED, null, $now);
        }

        return $this->store->get($userId, $connectionId);
    }

    /**
     * Replace the Advertiser API key with one that reaches the same ad account. Null when the account has no such
     * connection.
     *
     * @return array<string, mixed>|null
     */
    public function replaceKey(int $userId, int $connectionId, #[\SensitiveParameter] string $key, int $now): ?array
    {
        $connection = $this->store->get($userId, $connectionId);
        if ($connection === null) {
            return null;
        }
        $key = self::advertiserKey($key);
        $account = $this->account($key);
        if (is_string($account)) {
            throw new AdConnectionInputException('api_key', $account);
        }
        if ($account['ref'] !== $connection['account']['id']) {
            throw new AdConnectionInputException('api_key', 'That key reaches ad account ' . $account['ref'] . ', not ' . $connection['account']['id'] . ', which this connection is for; connect it as a new connection instead.');
        }
        $this->store->putCredential($userId, $connectionId, 'advertiser_api_key', $key, $now);
        $this->store->recordCheck($userId, $connectionId, $account, AdConnectionStore::STATUS_CONNECTED, null, $now);

        return $this->store->get($userId, $connectionId);
    }

    /**
     * Run the setup steps. $options: skip (step names), pixel_source_id (which existing pixel), pixel_id with
     * source_id (one from Ads Manager), conversions_api_key (one from Ads Manager), event_types. Null when the
     * account has no such connection.
     *
     * @param array<string, mixed> $options
     * @return array{connection: array<string, mixed>, steps: list<array<string, mixed>>}|null
     */
    public function setup(int $userId, int $connectionId, #[\SensitiveParameter] array $options, int $now): ?array
    {
        $options = self::options($options);
        $connection = $this->store->forCalling($userId, $connectionId);
        if ($connection === null) {
            return null;
        }
        $key = $connection['credentials']['advertiser_api_key'] ?? '';
        $steps = [];
        $this->unreached = [];
        $this->unusable = [];
        $this->keyRefused = null;
        $skip = static fn (string $step): bool => in_array($step, $options['skip'], true);

        $reread = fn (): array => $this->store->forCalling($userId, $connectionId) ?? throw new \RuntimeException('ad connection ' . $connectionId . ' was deleted during its setup');

        $steps[] = $pixelRun = $skip('pixel') ? self::step('pixel', 'skipped', 'Skipped: no pixel was looked for or made.') : $this->pixelStep($userId, $connection, $key, $options, $now);
        $setup = $reread()['setup'];
        $pixel = is_array($setup['pixel'] ?? null) ? $setup['pixel'] : [];
        // Only a pixel this run was asked for moves a destination: one its owner pointed elsewhere stays there.
        $chosen = ($options['pixel_id'] ?? $options['pixel_source_id']) !== null && in_array($pixelRun['outcome'], self::DONE_OUTCOMES, true);

        $steps[] = $skip('conversions_key') ? self::step('conversions_key', 'skipped', 'Skipped: no Conversions API key was made.') : $this->keyStep($userId, $connection, $key, $options, $now);
        $conversionsKey = $reread()['credentials']['conversions_api_key'] ?? null;

        $steps[] = $skip('destination') ? self::step('destination', 'skipped', 'Skipped: no destination was made.') : $this->destinationStep($userId, $connection, $pixel, $chosen, $conversionsKey, $options, $now);

        $steps[] = $skip('event_settings') ? self::step('event_settings', 'skipped', 'Skipped: no event settings were made.') : $this->eventSettingsStep($userId, $connection, $key, $setup, $pixel, $options, $now);

        $gone = 'ad connection ' . $connectionId . ' was deleted during its setup';
        if ($this->keyRefused !== null) {
            // A refusal is a fact about the stored key, as a check records it.
            $refused = 'OpenAI refused the stored key during setup (' . $this->keyRefused . '); replace it.';
            $kept = AdConnectionStore::STATUS_KEY_REFUSED;
            $this->store->recordCheck($userId, $connectionId, null, $kept, $refused, $now);
        }
        $stands = $this->store->get($userId, $connectionId) ?? throw new \RuntimeException($gone);
        $ran = ['connection' => $stands, 'steps' => $steps];
        // A run in which some call to OpenAI failed and no step made, found or took anything set nothing up
        // (steps that only kept what an earlier run made do not count): that is a failure of the run, not an
        // answer with its steps failed in it. A refused key is the caller's to mend, an outage or the rate limit
        // is for later, and an answer that cannot be used is OpenAI's.
        $made = static fn (array $step): bool => in_array($step['outcome'], self::DONE_OUTCOMES, true)
            || ($step['step'] === 'event_settings' && ($step['event_settings'] ?? []) !== []);
        $did = array_filter($steps, $made) !== [];
        if (!$did && $this->keyRefused !== null) {
            throw new AdConnectionInputException('api_key', 'OpenAI refused the stored Advertiser API key ('
                . $this->keyRefused . '), so setup made nothing. Replace it with a key for ad account '
                . $connection['account_ref'] . ' (p202 ad-connection update --api-key-file), then run setup again.');
        }
        if (!$did && $this->unreached === [] && $this->unusable !== []) {
            throw new AdPlatformUnavailable(
                AdPlatformUnavailable::UNREADABLE,
                'OpenAI\'s answers could not be used, so setup made nothing: ' . $this->unusable[0] . '.',
                $ran
            );
        }
        if (!$did && $this->unreached !== []) {
            $limited = array_unique($this->unreached) === [AdvertiserAnswer::RATE_LIMITED];

            throw new AdPlatformUnavailable(
                $limited ? AdPlatformUnavailable::RATE_LIMITED : AdPlatformUnavailable::UNREACHABLE,
                ($limited ? 'OpenAI is limiting requests' : 'OpenAI could not be reached')
                    . ', so setup made nothing. Try again in a minute: what a step makes is made once.',
                $ran
            );
        }

        return $ran;
    }

    /**
     * What a setup run asked of OpenAI: an answer it did not get (an outage, the limit), a refused key and a
     * refusal of the request itself are counted for the run.
     */
    private function heard(AdvertiserAnswer $answer): AdvertiserAnswer
    {
        if ($answer->kind === AdvertiserAnswer::UNAVAILABLE || $answer->kind === AdvertiserAnswer::RATE_LIMITED) {
            $this->unreached[] = $answer->kind;
        } elseif ($answer->kind === AdvertiserAnswer::KEY_REFUSED) {
            $this->keyRefused ??= (string) $answer->error;
        } elseif ($answer->kind === AdvertiserAnswer::REFUSED) {
            $this->unusable[] = (string) $answer->error;
        }

        return $answer;
    }

    /** An answer OpenAI gave that is not what its API documents, counted for the run; the sentence back. */
    private function unusable(string $why): string
    {
        $this->unusable[] = $why;

        return $why;
    }

    private static function reasonOf(AdvertiserAnswer $answer): string
    {
        return match ($answer->kind) {
            AdvertiserAnswer::RATE_LIMITED => AdPlatformUnavailable::RATE_LIMITED,
            AdvertiserAnswer::UNAVAILABLE => AdPlatformUnavailable::UNREACHABLE,
            default => AdPlatformUnavailable::UNREADABLE,
        };
    }

    /** The opening of the sentence for an answer that was not got or cannot be used; $so says what follows from it. */
    private static function notAsked(AdvertiserAnswer $answer, string $so): string
    {
        return match (self::reasonOf($answer)) {
            AdPlatformUnavailable::RATE_LIMITED => 'OpenAI is limiting requests, so ' . $so,
            AdPlatformUnavailable::UNREACHABLE => 'OpenAI could not be reached, so ' . $so,
            default => 'OpenAI\'s answer about the ad account cannot be used, so ' . $so,
        };
    }

    /**
     * @param array<string, mixed> $connection
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function pixelStep(int $userId, array $connection, #[\SensitiveParameter] string $key, array $options, int $now): array
    {
        $id = (int) $connection['connection_id'];
        $stored = is_array($connection['setup']['pixel'] ?? null) ? $connection['setup']['pixel'] : null;
        if ($options['pixel_id'] !== null) {
            $pixel = ['source_id' => $options['source_id'], 'pixel_id' => $options['pixel_id'], 'name' => null, 'how' => 'given'];
            $this->store->mergeSetup($userId, $id, ['pixel' => $pixel], $now);

            return self::step('pixel', 'given', 'Using pixel ' . $options['pixel_id'] . ' from Ads Manager.' . ($options['source_id'] === null ? ' Without its source id (clidsrc_…) no event setting can be made here.' : ''), ['pixel' => $pixel]);
        }
        if ($stored !== null && $options['pixel_source_id'] === null) {
            return self::step('pixel', 'kept', 'Using pixel ' . (string) ($stored['pixel_id'] ?? '') . ', set up before.', ['pixel' => $stored]);
        }
        $listed = $this->pages($key, 'conversions/pixels');
        if (is_string($listed)) {
            return self::step('pixel', 'failed', 'The pixels were not read: ' . $listed);
        }
        if ($listed === null) {
            return self::step('pixel', 'needs_input', sprintf(self::NOT_ENABLED, 'pixel management', 'create the pixel in Ads Manager and give its pixel id and source id (clidsrc_…) here.'));
        }
        $web = [];
        foreach ($listed as $row) {
            $pixel = self::pixelOf($row);
            if ($pixel !== null && ($row['client_type'] ?? null) === 'web') {
                $web[$pixel['source_id']] = $pixel;
            }
        }
        if ($options['pixel_source_id'] !== null) {
            $chosen = $web[$options['pixel_source_id']] ?? null;
            if ($chosen === null) {
                return self::step('pixel', 'needs_input', 'This ad account has no web pixel ' . $options['pixel_source_id'] . '. Its web pixels: ' . self::pixelList($web) . '.', ['pixels' => array_values($web)]);
            }
            $web = [$chosen['source_id'] => $chosen];
        }
        if (count($web) > 1) {
            $ours = array_values(array_filter($web, static fn (array $p): bool => $p['name'] === self::PIXEL_NAME));
            if (count($ours) !== 1) {
                return self::step('pixel', 'needs_input', 'This ad account has ' . count($web) . ' web pixels; say which one: ' . self::pixelList($web) . '.', ['pixels' => array_values($web)]);
            }
            $web = [$ours[0]['source_id'] => $ours[0]];
        }
        if ($web !== []) {
            $pixel = reset($web) + ['how' => 'found'];
            $this->store->mergeSetup($userId, $id, ['pixel' => $pixel], $now);

            return self::step('pixel', 'found', 'Using the account\'s web pixel ' . $pixel['name'] . ' (' . $pixel['pixel_id'] . ').', ['pixel' => $pixel]);
        }
        $pixelBody = ['name' => self::PIXEL_NAME, 'client_type' => 'web'];
        $once = $this->idempotencyKey($connection, 'pixel');
        $created = $this->heard($this->api->post($key, 'conversions/pixels', $pixelBody, $once));
        if ($created->kind === AdvertiserAnswer::NOT_FOUND) {
            return self::step('pixel', 'needs_input', sprintf(self::NOT_ENABLED, 'pixel creation', 'create the pixel in Ads Manager and give its pixel id and source id (clidsrc_…) here.'));
        }
        $pixel = $created->isOk() ? self::pixelOf($created->json) : null;
        if ($pixel === null) {
            $why = $created->error ?? $this->unusable('OpenAI\'s answer names no pixel id');

            return self::step('pixel', 'failed', 'The pixel was not created: ' . $why);
        }
        $pixel += ['how' => 'created'];
        $this->store->mergeSetup($userId, $id, ['pixel' => $pixel], $now);

        return self::step('pixel', 'created', 'Created the web pixel ' . $pixel['name'] . ' (' . $pixel['pixel_id'] . ').', ['pixel' => $pixel]);
    }

    /**
     * @param array<string, mixed> $connection
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function keyStep(int $userId, array $connection, #[\SensitiveParameter] string $key, array $options, int $now): array
    {
        $id = (int) $connection['connection_id'];
        if ($options['conversions_api_key'] !== null) {
            $this->store->putCredential($userId, $id, 'conversions_api_key', $options['conversions_api_key'], $now);

            return self::step('conversions_key', 'given', 'Stored the Conversions API key from Ads Manager (encrypted, never shown again).');
        }
        if (($connection['credentials']['conversions_api_key'] ?? '') !== '') {
            return self::step('conversions_key', 'kept', 'Using the Conversions API key made before.');
        }
        $once = $this->idempotencyKey($connection, 'conversions_key');
        $created = $this->heard($this->api->post($key, 'conversions/api_keys', ['name' => self::KEY_NAME], $once));
        if ($created->kind === AdvertiserAnswer::NOT_FOUND) {
            return self::step('conversions_key', 'needs_input', sprintf(self::NOT_ENABLED, 'Conversions API key creation', 'make a Conversions API key in Ads Manager and give it here.'));
        }
        $made = $created->json['api_key'] ?? null;
        if (!$created->isOk() || !is_string($made) || $made === '' || preg_match('/[\x00-\x20\x7f]/', $made) === 1) {
            $why = $created->error ?? $this->unusable('OpenAI\'s answer holds no key');

            return self::step('conversions_key', 'failed', 'No Conversions API key was made: ' . $why);
        }
        $this->store->putCredential($userId, $id, 'conversions_api_key', $made, $now);

        return self::step('conversions_key', 'created', 'Created a Conversions API key named ' . self::KEY_NAME . ' and stored it (encrypted, never shown).');
    }

    /**
     * @param array<string, mixed> $connection
     * @param array<string, mixed> $pixel
     * @param bool $chosen whether this run was asked for $pixel, rather than keeping the one it had
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function destinationStep(int $userId, array $connection, array $pixel, bool $chosen, #[\SensitiveParameter] ?string $conversionsKey, array $options, int $now): array
    {
        $id = (int) $connection['connection_id'];
        if (!isset($this->destinations->types()[self::DESTINATION_TYPE])) {
            return self::step('destination', 'unavailable', 'This version of Prosper202 has no ChatGPT Ads destination yet, so none was made. The pixel and Conversions API key are kept on this connection for it.');
        }
        $pixelId = is_string($pixel['pixel_id'] ?? null) ? $pixel['pixel_id'] : null;
        $name = mb_substr('ChatGPT Ads ' . (string) $connection['name'], 0, 100);
        $eventType = $options['event_types'][0] ?? self::DEFAULT_EVENT_TYPE;
        $keyGiven = $options['conversions_api_key'] !== null && $conversionsKey !== null && $conversionsKey !== '';
        $haveKey = $conversionsKey !== null && $conversionsKey !== '';
        // The setup read before the earlier steps' calls to OpenAI is stale by now: whether a destination was made
        // is read again under the connection's row lock, and the one made here is recorded in that transaction, so
        // two setups at once, or a retry after a failure, make one destination.
        $work = function (array $stored) use (
            $userId,
            $pixelId,
            $chosen,
            $conversionsKey,
            $keyGiven,
            $haveKey,
            $name,
            $eventType,
            $now
        ): array {
            $sendsWith = fn (int $destinationId) => $this->destinations->update(
                $userId,
                $destinationId,
                ['credentials' => ['conversions_api_key' => $conversionsKey]],
                $now,
                true
            );
            $recorded = $stored['destination_id'] ?? null;
            $existing = is_int($recorded) ? $this->destinations->get($userId, $recorded) : null;
            $existingId = (int) ($existing['destination_id'] ?? 0);
            $settings = is_array($existing['settings'] ?? null) ? $existing['settings'] : [];
            $sendsTo = is_string($settings['pixel_id'] ?? null) ? $settings['pixel_id'] : '';
            $moves = $existing !== null && $chosen && $pixelId !== null && $sendsTo !== $pixelId;
            $stays = !$moves ? '' : ' Destination ' . $existingId . ' (' . $existing['name'] . ') still sends to pixel ' . $sendsTo . '.';
            $again = !$moves ? '' : $stays . ' Give pixel ' . $pixelId . ' again on the run that should move it.';
            if ($existing !== null && !$moves) {
                $said = 'Conversions go to destination ' . $existingId . ' (' . $existing['name'] . '), set up before.';
                if ($pixelId !== null && $sendsTo !== '' && $sendsTo !== $pixelId) {
                    $said .= ' It sends to pixel ' . $sendsTo . ', not to this connection\'s pixel ' . $pixelId
                        . '; give that pixel to a setup run to change it.';
                }
                if ($keyGiven) {
                    // The key given this run is the one the destination sends with, not only the connection's copy.
                    $sendsWith($existingId);
                    $said .= ' It now sends with the Conversions API key given here.';
                }

                return [self::step('destination', 'kept', $said, ['destination_id' => $existingId]), []];
            }
            if ($pixelId === null || !$haveKey) {
                $missing = $pixelId === null ? 'there is no pixel yet' : 'there is no Conversions API key yet';
                $said = 'A destination needs the pixel id and a Conversions API key; ' . $missing
                    . '. Run the step above, or give them from Ads Manager.' . $again;

                return [self::step('destination', 'needs_input', $said), []];
            }
            // An enabled destination of this account that already sends to this pixel (one an earlier connection
            // of the ad account made, since deleted) is taken over, with this connection's key: a second one would
            // send every conversion twice. One switched off is its owner's decision: it is neither changed nor
            // doubled.
            $switchedOff = null;
            foreach ($this->destinations->list($userId) as $destination) {
                $samePixel = ($destination['type'] ?? null) === self::DESTINATION_TYPE
                    && ($destination['settings']['pixel_id'] ?? null) === $pixelId;
                if (!$samePixel) {
                    continue;
                }
                if (($destination['enabled'] ?? null) !== true) {
                    $switchedOff ??= $destination;
                    continue;
                }
                $foundId = (int) $destination['destination_id'];
                $sendsWith($foundId);
                $said = 'Destination ' . $foundId . ' (' . $destination['name'] . ') already sends to this pixel, so'
                    . ' no second one was made. Its Conversions API key was replaced with this connection\'s.' . $stays
                    . ($moves ? ' Switch that one off or delete it if it should send no more.' : '');

                $record = ['destination_id' => $foundId];

                return [self::step('destination', 'kept', $said, $record), $record];
            }
            if ($switchedOff !== null) {
                $offId = (int) $switchedOff['destination_id'];
                $said = 'Destination ' . $offId . ' (' . $switchedOff['name'] . ') is for this pixel and is switched'
                    . ' off, so it was left as it is and no second one was made. Switch it on (Setup › Destinations,'
                    . ' or p202 destination update ' . $offId . ' --enable), or delete it, then run setup again.' . $again;

                return [self::step('destination', 'needs_input', $said), []];
            }
            if ($moves) {
                // The pixel and its key change in one write, so no conversion goes to one with the other's.
                $patch = ['settings' => ['pixel_id' => $pixelId], 'credentials' => ['conversions_api_key' => $conversionsKey]];
                $this->destinations->update($userId, $existingId, $patch, $now, true, true);
                $queued = $this->destinations->queued($userId, $existingId);
                $said = 'Destination ' . $existingId . ' (' . $existing['name'] . ') now sends to pixel ' . $pixelId
                    . ($sendsTo === '' ? '' : ' instead of pixel ' . $sendsTo) . ', with '
                    . ($keyGiven ? 'the Conversions API key given here' : 'this connection\'s Conversions API key') . '; '
                    . match ($queued) {
                        0 => 'nothing was waiting to be sent.',
                        1 => '1 conversion was waiting to be sent and goes to pixel ' . $pixelId . '.',
                        default => $queued . ' conversions were waiting to be sent and go to pixel ' . $pixelId . '.',
                    }
                    . ' What was sent before is not sent again.'
                    . ($existing['enabled'] === true ? '' : ' It is switched off, so it sends nothing until you switch it on.');

                return [self::step('destination', 'changed', $said, ['destination_id' => $existingId]), []];
            }
            try {
                $settings = ['pixel_id' => $pixelId, 'event_type' => $eventType];
                $credentials = ['conversions_api_key' => $conversionsKey];
                $made = $this->destinations->create($userId, self::DESTINATION_TYPE, $name, $settings, $credentials, $now);
            } catch (DestinationInputException $e) {
                return [self::step('destination', 'failed', 'No destination was made: ' . $e->getMessage()), []];
            }
            $madeId = (int) $made['destination_id'];
            $said = 'Created destination ' . $madeId . ' (' . $made['name'] . '): new conversions are sent to ChatGPT Ads.';
            $record = ['destination_id' => $madeId];

            return [self::step('destination', 'created', $said, $record), $record];
        };

        try {
            return $this->store->withSetupLocked($userId, $id, $work, $now)
                ?? throw new \RuntimeException('ad connection ' . $id . ' was deleted during its setup');
        } catch (DestinationInputException $e) {
            // Rolled back whole: the destination has the pixel and key it had.
            return self::step('destination', 'failed', 'The destination was not changed: ' . $e->getMessage()
                . ' Mend it under Setup › Destinations, then run setup again with the same pixel or key.');
        }
    }

    /**
     * @param array<string, mixed> $connection
     * @param array<string, mixed> $setup
     * @param array<string, mixed> $pixel
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function eventSettingsStep(int $userId, array $connection, #[\SensitiveParameter] string $key, array $setup, array $pixel, array $options, int $now): array
    {
        $sourceId = is_string($pixel['source_id'] ?? null) ? $pixel['source_id'] : null;
        if ($sourceId === null) {
            return self::step('event_settings', 'needs_input', 'An event setting is tied to the pixel\'s source id (clidsrc_…), and there is none: run the pixel step, give the source id with the pixel id, or make the event settings in Ads Manager.');
        }
        $types = $options['event_types'] !== [] ? $options['event_types'] : $this->mappedEventTypes($userId, $setup);
        $listed = $this->pages($key, 'conversions/event_settings');
        if (is_string($listed)) {
            return self::step('event_settings', 'failed', 'The event settings were not read: ' . $listed);
        }
        $found = [];
        foreach ($listed ?? [] as $row) {
            $type = $row['event_type'] ?? null;
            $id = $row['id'] ?? null;
            if (is_string($type) && is_string($id) && ($row['archived'] ?? false) !== true && in_array($sourceId, (array) ($row['source_ids'] ?? []), true)) {
                $found[$type] ??= ['id' => $id, 'name' => is_string($row['name'] ?? null) ? $row['name'] : ''];
            }
        }
        $made = [];
        $said = [];
        $failed = false;
        foreach ($types as $type) {
            if (isset($found[$type])) {
                $made[$type] = $found[$type] + ['how' => 'found'];
                $said[] = $type . ': found ' . $found[$type]['id'];
                continue;
            }
            $created = $this->heard($this->api->post($key, 'conversions/event_settings', [
                'name' => 'Prosper202 ' . str_replace('_', ' ', $type),
                'event_type' => $type,
                'attribution_window_days' => self::ATTRIBUTION_WINDOW_DAYS,
                'source_ids' => [$sourceId],
            ], $this->idempotencyKey($connection, 'event_setting|' . $sourceId . '|' . $type)));
            $id = $created->json['id'] ?? null;
            if (!$created->isOk() || !is_string($id) || $id === '') {
                $failed = true;
                $why = $created->error ?? $this->unusable('OpenAI\'s answer names no event setting');
                $said[] = $type . ': not made (' . $why . ')';
                continue;
            }
            $made[$type] = ['id' => $id, 'name' => is_string($created->json['name'] ?? null) ? $created->json['name'] : '', 'how' => 'created'];
            $said[] = $type . ': created ' . $id;
        }
        if ($made !== []) {
            $this->store->mergeSetup($userId, (int) $connection['connection_id'], ['event_settings' => $made], $now);
        }
        $outcome = $failed ? 'failed' : (array_filter($made, static fn (array $m): bool => $m['how'] === 'created') !== [] ? 'created' : 'found');

        return self::step('event_settings', $outcome, implode('; ', $said) . '. Each counts clicks for ' . self::ATTRIBUTION_WINDOW_DAYS . ' days.', ['event_settings' => $made]);
    }

    /**
     * The event types the connection's destination sends (its event_type and per-campaign event_types), else the
     * default.
     *
     * @param array<string, mixed> $setup
     * @return list<string>
     */
    private function mappedEventTypes(int $userId, array $setup): array
    {
        $destination = is_int($setup['destination_id'] ?? null) ? $this->destinations->get($userId, $setup['destination_id']) : null;
        $settings = is_array($destination['settings'] ?? null) ? $destination['settings'] : [];
        $types = [];
        foreach ([$settings['event_type'] ?? null, ...array_values(is_array($settings['event_types'] ?? null) ? $settings['event_types'] : [])] as $type) {
            if (is_string($type) && in_array($type, self::EVENT_TYPES, true)) {
                $types[$type] = $type;
            }
        }

        return $types === [] ? [self::DEFAULT_EVENT_TYPE] : array_values($types);
    }

    /**
     * Every row of a list endpoint, page by page; null when OpenAI answers 404 (the feature is off), a string when it
     * could not be read.
     *
     * @return list<array<string, mixed>>|string|null
     */
    private function pages(#[\SensitiveParameter] string $key, string $path): array|string|null
    {
        $rows = [];
        $after = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $query = ['limit' => 500] + ($after === null ? [] : ['after' => $after]);
            $answer = $this->heard($this->api->get($key, $path, $query));
            if ($answer->kind === AdvertiserAnswer::NOT_FOUND) {
                return null;
            }
            if (!$answer->isOk()) {
                return (string) $answer->error;
            }
            $data = $answer->json['data'] ?? null;
            if (!is_array($data) || !array_is_list($data)) {
                return $this->unusable('OpenAI\'s answer has no list of data');
            }
            foreach ($data as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            $last = $answer->json['last_id'] ?? null;
            if (($answer->json['has_more'] ?? false) !== true || !is_string($last) || $last === '' || $last === $after) {
                return $rows;
            }
            $after = $last;
        }

        return 'there are more than ' . (self::MAX_PAGES * 500) . ' of them; make this one in Ads Manager';
    }

    /**
     * The account the key reaches, or the sentence for a key OpenAI refused.
     *
     * @throws AdPlatformUnavailable when OpenAI was not reached or its answer cannot be used
     *
     * @return array{ref: string, name: string, currency: string, timezone: string}|string
     */
    private function account(#[\SensitiveParameter] string $key): array|string
    {
        $answer = $this->api->get($key, 'ad_account');
        if ($answer->kind === AdvertiserAnswer::KEY_REFUSED) {
            return 'OpenAI refused that key (' . $answer->error . '). Use an Advertiser API key from Ads Manager › Settings for the ad account you mean.';
        }
        $account = $answer->isOk() ? self::accountOf($answer) : (string) $answer->error;
        if (is_string($account)) {
            // Not a word about the key: it was not judged (CLAUDE.md #11).
            $said = self::notAsked($answer, 'the key was not checked and nothing was saved') . ': ' . $account;

            throw new AdPlatformUnavailable(self::reasonOf($answer), $said);
        }

        return $account;
    }

    /** @return array{ref: string, name: string, currency: string, timezone: string}|string */
    private static function accountOf(AdvertiserAnswer $answer): array|string
    {
        $json = $answer->json;
        foreach (['id', 'name', 'currency_code', 'timezone'] as $field) {
            if (!is_string($json[$field] ?? null) || ($field !== 'name' && $json[$field] === '')) {
                return 'OpenAI\'s description of the ad account has no ' . $field . ', so nothing was saved.';
            }
        }
        $readable = preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $json['id']) === 1 && preg_match('/\A[A-Z]{3}\z/D', $json['currency_code']) === 1
            && preg_match('#\A[A-Za-z0-9_+/-]{1,64}\z#D', $json['timezone']) === 1;
        if (!$readable) {
            return 'OpenAI\'s description of the ad account has an id, currency or time zone this cannot read, so nothing was saved.';
        }

        return ['ref' => $json['id'], 'name' => $json['name'], 'currency' => $json['currency_code'], 'timezone' => $json['timezone']];
    }

    private function statusOf(int $userId, int $connectionId): string
    {
        $status = $this->store->get($userId, $connectionId)['status'] ?? AdConnectionStore::STATUS_CONNECTED;

        return $status === AdConnectionStore::STATUS_UNREADABLE ? AdConnectionStore::STATUS_CONNECTED : (string) $status;
    }

    /**
     * Same install, connection, account and thing made: same key. Where OpenAI honours it a retry after a lost
     * answer returns what the first request made; it documents that for campaigns, ad groups and ads only, so the
     * steps here do not rest on it (pixels and event settings are looked for first; a Conversions API key whose
     * answer was lost is made again and the first is left unused in Ads Manager). Fields are length-prefixed, so
     * no two inputs give one key (CLAUDE.md #17).
     *
     * @param array<string, mixed> $connection
     */
    private function idempotencyKey(array $connection, string $what): string
    {
        $parts = [$this->installId, (string) $connection['connection_id'], (string) $connection['account_ref'], $what];

        return 'p202-' . substr(hash('sha256', implode('', array_map(static fn (string $p): string => strlen($p) . ':' . $p, $parts))), 0, 40);
    }

    /** @return array{source_id: string, pixel_id: string, name: string}|null */
    private static function pixelOf(mixed $row): ?array
    {
        if (!is_array($row) || !is_string($row['id'] ?? null) || !is_string($row['pixel_id'] ?? null) || $row['id'] === '' || $row['pixel_id'] === '') {
            return null;
        }

        return ['source_id' => $row['id'], 'pixel_id' => $row['pixel_id'], 'name' => is_string($row['name'] ?? null) ? $row['name'] : ''];
    }

    /** @param array<string, array{source_id: string, pixel_id: string, name: string}> $pixels */
    private static function pixelList(array $pixels): string
    {
        return $pixels === [] ? 'none' : implode(', ', array_map(static fn (array $p): string => $p['name'] . ' (' . $p['source_id'] . ')', $pixels));
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function step(string $step, string $outcome, string $detail, array $extra = []): array
    {
        return ['step' => $step, 'outcome' => $outcome, 'detail' => $detail] + $extra;
    }

    public static function advertiserKey(#[\SensitiveParameter] mixed $key): string
    {
        if (!is_string($key) || preg_match('/\A[\x21-\x7e]{8,512}\z/D', trim($key)) !== 1) {
            throw new AdConnectionInputException('api_key', 'api_key is required: the Advertiser API key from Ads Manager › Settings, 8 to 512 characters with no spaces.');
        }

        return trim($key);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{skip: list<string>, pixel_source_id: ?string, pixel_id: ?string, source_id: ?string, conversions_api_key: ?string, event_types: list<string>}
     */
    public static function options(#[\SensitiveParameter] array $options): array
    {
        $known = ['skip', 'pixel_source_id', 'pixel_id', 'source_id', 'conversions_api_key', 'event_types'];
        foreach (array_keys($options) as $name) {
            if (!in_array($name, $known, true)) {
                throw new AdConnectionInputException((string) $name, $name . ' is not a setup option; the options are ' . implode(', ', $known) . '.');
            }
        }
        $skip = $options['skip'] ?? [];
        if (!is_array($skip) || !array_is_list($skip) || count(array_filter($skip, 'is_string')) !== count($skip) || array_diff($skip, self::STEPS) !== []) {
            throw new AdConnectionInputException('skip', 'skip must be a list of steps, each one of: ' . implode(', ', self::STEPS) . '.');
        }
        $id = static function (string $name, string $pattern, string $what) use ($options): ?string {
            if (!array_key_exists($name, $options) || $options[$name] === null) {
                return null;
            }
            if (!is_string($options[$name]) || preg_match($pattern, trim($options[$name])) !== 1) {
                throw new AdConnectionInputException($name, $name . ' must be ' . $what . '.');
            }

            return trim($options[$name]);
        };
        $sourcePattern = '/\A[A-Za-z0-9_-]{1,64}\z/D';
        $parsed = [
            'skip' => array_values(array_unique($skip)),
            'pixel_source_id' => $id('pixel_source_id', $sourcePattern, 'a pixel\'s source id (clidsrc_…) from this ad account'),
            'pixel_id' => $id('pixel_id', $sourcePattern, 'the pixel id Ads Manager shows, up to 64 letters, digits, _ or -'),
            'source_id' => $id('source_id', $sourcePattern, 'the pixel\'s source id (clidsrc_…)'),
            'conversions_api_key' => $id('conversions_api_key', '/\A[\x21-\x7e]{16,512}\z/D', 'a Conversions API key, 16 to 512 characters with no spaces'),
            'event_types' => [],
        ];
        if ($parsed['source_id'] !== null && $parsed['pixel_id'] === null) {
            throw new AdConnectionInputException('source_id', 'source_id goes with pixel_id: give both from Ads Manager, or leave both out to find or make the pixel here.');
        }
        if ($parsed['pixel_id'] !== null && $parsed['pixel_source_id'] !== null) {
            throw new AdConnectionInputException('pixel_source_id', 'Give pixel_source_id (a pixel this account lists) or pixel_id (one from Ads Manager), not both.');
        }
        $types = $options['event_types'] ?? [];
        if (!is_array($types) || !array_is_list($types) || count($types) > count(self::EVENT_TYPES)) {
            throw new AdConnectionInputException('event_types', 'event_types must be a list of event types, each one of: ' . implode(', ', self::EVENT_TYPES) . '.');
        }
        foreach ($types as $type) {
            if (!is_string($type) || !in_array($type, self::EVENT_TYPES, true)) {
                throw new AdConnectionInputException('event_types', 'event_types must hold event types, each one of: ' . implode(', ', self::EVENT_TYPES) . ' (a custom event setting is made in Ads Manager).');
            }
            $parsed['event_types'][] = $type;
        }
        $parsed['event_types'] = array_values(array_unique($parsed['event_types']));

        return $parsed;
    }
}
