<?php

declare(strict_types=1);

namespace Tracking202\Analyze;

use Api\V3\Controllers\DestinationsController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\TooManyRequestsException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\GoogleAdsDestination;

/**
 * Analyze › Geo Confidence's Apply to Google Ads: the calls written to one
 * campaign through POST /destinations/{id}/google-ads/geo-bids's own
 * controller, previewed first and applied with the preview's plan, so what
 * is written is what was shown.
 */
final class GeoGoogleAdsPanel
{
    private const ACTIONS = ['set_bid' => 'Change bid', 'add_bid' => 'Set bid', 'exclude' => 'Exclude'];

    private function __construct()
    {
    }

    /**
     * The account's Google Ads destinations that can be written to, id =>
     * name, and how many more are not connected yet; one switched off is
     * neither.
     *
     * @return array{0: array<int, string>, 1: int}
     */
    public static function destinations(DestinationStore $store, int $userId): array
    {
        $ready = [];
        $waiting = 0;
        foreach ($store->list($userId) as $destination) {
            if ($destination['type'] !== GoogleAdsDestination::TYPE || $destination['enabled'] !== true) {
                continue;
            }
            if (in_array($destination['status'], ['ready', 'needs_account'], true)) {
                $ready[(int) $destination['destination_id']] = (string) $destination['name'];
            } else {
                $waiting++;
            }
        }

        return [$ready, $waiting];
    }

    /**
     * Runs one of the controller's calls and answers its data, or the
     * sentence to show instead.
     *
     * @return array{data: ?array<string, mixed>, error: ?string}
     */
    public static function ask(callable $call, string $what): array
    {
        try {
            return ['data' => $call()['data'], 'error' => null];
        } catch (ValidationException $invalid) {
            $fields = $invalid->getFieldErrors();

            return ['data' => null, 'error' => $fields === [] ? $invalid->getMessage() : implode(' ', array_map(
                // A body field is named; a refusal about the destination or Google speaks for itself.
                static fn (string $field, string $message): string => (str_starts_with($field, 'report') || in_array($field, ['campaign_id', 'plan', 'all_traffic_sources'], true)
                    ? $field . ': ' : '') . rtrim($message, '.') . '.',
                array_map('strval', array_keys($fields)),
                array_map('strval', $fields)
            ))];
        } catch (ConflictException | NotFoundException | UpstreamUnavailableException | TooManyRequestsException $refused) {
            return ['data' => null, 'error' => $refused->getMessage()];
        } catch (\Throwable $failure) {
            error_log(p202UncaughtLogLine('Analyze geo confidence: ' . $what . ' failed', $failure));

            return ['data' => null, 'error' => $what . ' failed. Try again in a moment; if it keeps happening, the server log says why.'];
        }
    }

    /** @param array<string, mixed> $payload */
    public static function preview(DestinationsController $controller, int $destinationId, array $payload): array
    {
        return self::ask(static fn (): array => $controller->googleAdsGeoBids($destinationId, $payload, true), 'Reading the campaign');
    }

    /** @param array<string, mixed> $payload */
    public static function apply(DestinationsController $controller, int $destinationId, array $payload): array
    {
        return self::ask(static fn (): array => $controller->googleAdsGeoBids($destinationId, $payload, false), 'Applying the changes');
    }

    public static function campaigns(DestinationsController $controller, int $destinationId): array
    {
        return self::ask(static fn (): array => $controller->googleAdsCampaigns($destinationId), 'Reading the account\'s campaigns');
    }

    /** @param array<string, mixed> $data the controller’s preview or apply result */
    public static function campaignLabel(array $data): string
    {
        return $data['campaign']['name'] . ' (Google Ads customer ' . $data['customer_id']
            . ', campaign ' . $data['campaign']['id'] . ')';
    }

    /** A bid adjustment as Google Ads shows it: +25%, -10%, or none. */
    public static function bid(mixed $fraction): string
    {
        if (!is_int($fraction) && !is_float($fraction)) {
            return 'none';
        }
        $percent = (int) round((float) $fraction * 100);

        return $percent === 0 ? '0%' : ($percent > 0 ? '+' : '-') . abs($percent) . '%';
    }

    /**
     * The hidden fields that carry the report, the campaign and the choices
     * from the preview to the apply.
     *
     * @param array<string, string> $report
     */
    public static function carried(string $token, int $destinationId, string $campaignId, array $report, bool $allSources): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $out = '<input type="hidden" name="token" value="' . $e($token) . '">'
            . '<input type="hidden" name="gads_destination" value="' . $destinationId . '">'
            . '<input type="hidden" name="gads_campaign" value="' . $e($campaignId) . '">';
        $out .= self::reportField($report);

        return $out . ($allSources ? '<input type="hidden" name="gads_all_sources" value="1">' : '');
    }

    /**
     * The report's parameters as one hidden field, read back by report().
     *
     * @param array<string, string> $report
     */
    public static function reportField(array $report): string
    {
        $json = json_encode((object) $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return '<input type="hidden" name="gads_report" value="' . htmlspecialchars($json, ENT_QUOTES, 'UTF-8') . '">';
    }

    /**
     * The report's parameters reportField() carried, or null when what came
     * back is not an object of text values.
     *
     * @return array<string, string>|null
     */
    public static function report(mixed $posted): ?array
    {
        if (!is_string($posted)) {
            return null;
        }
        try {
            $report = json_decode($posted, false, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!$report instanceof \stdClass) {
            return null;
        }
        $out = [];
        foreach (get_object_vars($report) as $key => $value) {
            if (!is_string($value)) {
                return null;
            }
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * A list of changes as a table.
     *
     * @param list<array<string, mixed>> $changes
     */
    public static function table(array $changes, string $caption): string
    {
        $e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach ($changes as $change) {
            $google = is_array($change['google_location'] ?? null) ? (string) ($change['google_location']['name'] ?? '') : '';
            $action = self::ACTIONS[(string) $change['action']] ?? (string) $change['action'];
            $rows .= '<tr><td>' . $e($change['location'])
                . ($google !== '' && $google !== $change['location'] ? '<div class="form-text">Google Ads: ' . $e($google) . '</div>' : '')
                . '</td><td>' . $e($action)
                . (is_string($change['via'] ?? null) ? '<div class="form-text">inside ' . $e($change['via']) . '</div>' : '')
                . '</td><td class="num">' . ($change['action'] === 'exclude' ? '' : $e(self::bid($change['from'] ?? null)))
                . '</td><td class="num">' . ($change['action'] === 'exclude' ? 'excluded' : $e(self::bid($change['to'] ?? null))) . '</td></tr>';
        }

        return '<div class="p202-table-wrap"><table class="table p202-table"><caption class="visually-hidden">' . $e($caption) . '</caption>'
            . '<thead><tr><th scope="col">Location</th><th scope="col">Change</th><th scope="col" class="num">Bid now</th><th scope="col" class="num">Bid after</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table></div>';
    }
}
