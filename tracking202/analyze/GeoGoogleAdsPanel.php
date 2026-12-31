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

    /** Render the submitted bid outcome independently of the current report window. */
    public static function render(
        array $gads,
        ?array $report,
        string $base,
        string $self,
        string $token,
        array $params
    ): void {
        if (!$gads['allowed']) {
            return;
        }
        $acting = ($report['judged'] ?? false) && array_filter(
            $report['data'],
            static fn (array $r): bool => in_array($r['class'], ['scale', 'pull', 'exclude'], true)
        );
        if (!$acting && $gads['preview'] === null && $gads['applied'] === null && $gads['error'] === null) {
            return;
        }
        $e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $query = array_diff_key($params, ['gads' => true]);
        $postTo = $self . ($query === [] ? '' : '?' . http_build_query($query));
        $campaignsLink = static fn (int $id): string => $self . '?' . http_build_query($query + ['gads' => (string) $id]) . '#geo-google-ads';
        ?>
        <div class="p202-panel mt-4" id="geo-google-ads">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Apply to Google Ads</h2></div>
            <div class="p202-panel__body">
                <?php if ($gads['error'] !== null) {
                    echo p202_flash('bad', $gads['error']);
                }
                if ($gads['applied'] !== null) {
                    $applied = $gads['applied'];
                    $done = $applied['applied'];
                    $campaignLabel = GeoGoogleAdsPanel::campaignLabel($applied);
                    echo p202_flash('ok', $done === []
                        ? 'Nothing needed changing in ' . $campaignLabel . '.'
                        : 'Applied ' . count($done) . (count($done) === 1 ? ' change' : ' changes') . ' to ' . $campaignLabel . '. Read back from Google Ads, the campaign shows each one.');
                    if ($done !== []) {
                        echo GeoGoogleAdsPanel::table($done, 'The changes applied to the campaign');
                    }
                } elseif ($gads['preview'] !== null) {
                    $preview = $gads['preview'];
                    $campaignLabel = GeoGoogleAdsPanel::campaignLabel($preview);
                    $changes = $preview['changes'];
                    $check = $preview['google_check'];
                    foreach ($preview['warnings'] as $warning) {
                        echo p202_flash('warn', (string) $warning);
                    }
                    if ($check['accepted'] === false) {
                        echo p202_flash('bad', 'Google Ads would refuse these changes: ' . (string) $check['message']);
                    } elseif ($check['accepted'] === null && $changes !== []) {
                        echo p202_flash('warn', 'Google Ads could not check these changes just now: ' . (string) $check['message']);
                    } ?>
                    <p class="mb-2"><?php echo $changes === []
                        ? 'No new changes are available for <strong>' . $e($campaignLabel) . '</strong>.'
                        : 'These ' . count($changes) . ' changes would be written to <strong>' . $e($campaignLabel) . '</strong>. Bid percentages apply once to the effective current bid.'; ?></p>
                    <?php if ($changes !== []) {
                        echo GeoGoogleAdsPanel::table($changes, 'The changes Apply would write to the campaign');
                    }
                    if ($preview['left_alone'] !== []) { ?>
                        <details class="p202-disclosure mb-3">
                            <summary><?php echo count($preview['left_alone']) . (count($preview['left_alone']) === 1 ? ' location left alone' : ' locations left alone'); ?></summary>
                            <div class="p202-disclosure__body">
                                <ul class="mb-0">
                                    <?php foreach ($preview['left_alone'] as $alone) { ?>
                                        <li><?php echo $e($alone['location']); ?>: <?php echo $e($alone['reason']); ?></li>
                                    <?php } ?>
                                </ul>
                            </div>
                        </details>
                    <?php }
                    if ($changes !== [] && $check['accepted'] !== false) { ?>
                        <form method="post" action="<?php echo $e($postTo); ?>#geo-google-ads">
                            <?php echo GeoGoogleAdsPanel::carried($token, (int) $gads['destination'], $gads['campaign'], $gads['report'], $gads['all_sources']); ?>
                            <input type="hidden" name="gads_action" value="apply">
                            <input type="hidden" name="gads_plan" value="<?php echo $e($preview['plan']); ?>">
                            <div class="p202-form-actions">
                                <button type="submit" class="btn btn-primary">Apply <?php echo count($changes) . (count($changes) === 1 ? ' change' : ' changes'); ?></button>
                                <a class="btn btn-secondary" href="<?php echo $e($campaignsLink((int) $gads['destination'])); ?>">Choose another campaign</a>
                            </div>
                            <div class="form-text mt-2">If the campaign or these figures change before you press Apply, nothing is written and you are asked to preview again.</div>
                        </form>
                    <?php } else { ?>
                        <?php if ($preview['verification_pending']) { ?>
                            <form method="post" action="<?php echo $e($postTo); ?>#geo-google-ads">
                                <?php echo GeoGoogleAdsPanel::carried($token, (int) $gads['destination'], $gads['campaign'], $gads['report'], $gads['all_sources']); ?>
                                <input type="hidden" name="gads_action" value="preview">
                                <button type="submit" class="btn btn-primary">Check Google Ads again</button>
                            </form>
                        <?php } ?>
                        <a class="btn btn-secondary" href="<?php echo $e($campaignsLink((int) $gads['destination'])); ?>">Choose another campaign</a>
                    <?php }
                } elseif ($gads['campaigns'] !== null) {
                    foreach ($gads['campaigns']['notes'] as $note) {
                        echo p202_flash('warn', (string) $note);
                    }
                    $options = [];
                    foreach ($gads['campaigns']['campaigns'] as $campaign) {
                        $options[(string) $campaign['id']] = (string) $campaign['name'] . ' (campaign ' . $campaign['id'] . ')' . ($campaign['status'] === 'PAUSED' ? ' (paused)' : '')
                            . ($campaign['note'] !== null ? ': ' . (string) $campaign['note'] : '');
                    }
                    $truncated = $gads['campaigns']['truncated'] ?? false;
                    if ($options === [] && !$truncated) {
                        echo '<p class="mb-0">This Google Ads account has no enabled or paused campaign.</p>';
                    } else { ?>
                        <form method="post" action="<?php echo $e($postTo); ?>#geo-google-ads">
                            <input type="hidden" name="token" value="<?php echo $e($token); ?>">
                            <input type="hidden" name="gads_action" value="preview">
                            <input type="hidden" name="gads_destination" value="<?php echo (int) $gads['destination']; ?>">
                            <?php echo GeoGoogleAdsPanel::reportField($gads['report']); ?>
                            <?php if ($truncated) { ?>
                                <label class="form-label" for="geo-gads-campaign">Campaign ID</label>
                                <input type="text" class="form-control mb-2" id="geo-gads-campaign" name="gads_campaign"
                                    list="geo-gads-options" inputmode="numeric" pattern="[1-9][0-9]{0,18}" required
                                    placeholder="Choose a suggestion or enter a campaign ID">
                                <datalist id="geo-gads-options">
                                    <?php foreach ($options as $id => $label) { ?>
                                        <option value="<?php echo $e($id); ?>" label="<?php echo $e($label); ?>"></option>
                                    <?php } ?>
                                </datalist>
                            <?php } else { ?>
                                <label class="form-label" for="geo-gads-campaign">Campaign</label>
                                <select class="form-select mb-2" id="geo-gads-campaign" name="gads_campaign" required>
                                    <option value="">Choose a campaign</option>
                                    <?php foreach ($options as $id => $label) { ?>
                                        <option value="<?php echo $e($id); ?>"><?php echo $e($label); ?></option>
                                    <?php } ?>
                                </select>
                            <?php } ?>
                            <?php if (!isset($gads['report']['ppc_account_id'])) {
                                echo p202_flash('warn', 'Pick the traffic source account Google sends above, so only Google\'s clicks decide this campaign\'s bids.');
                            } ?>
                            <details class="p202-disclosure mb-3">
                                <summary>Advanced</summary>
                                <div class="p202-disclosure__body">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="geo-gads-all" name="gads_all_sources" value="1">
                                        <label class="form-check-label" for="geo-gads-all">Judge on every traffic source's clicks</label>
                                        <div class="form-text">Off: the report must name Google's traffic source account, so another source's sales do not move Google's bids.</div>
                                    </div>
                                </div>
                            </details>
                            <div class="p202-form-actions"><button type="submit" class="btn btn-primary">Preview changes</button></div>
                        </form>
                    <?php }
                } elseif ($gads['destinations'] === []) { ?>
                    <p class="mb-0"><?php echo $gads['waiting'] > 0
                        ? 'Your Google Ads destination is not connected yet. Connect it on <a href="' . $e($base . '/tracking202/setup/destinations.php') . '">Setup › Destinations</a> to write these calls to a campaign.'
                        : 'Add a Google Ads destination on <a href="' . $e($base . '/tracking202/setup/destinations.php') . '">Setup › Destinations</a> to write these bids and exclusions to a campaign in one step.'; ?></p>
                <?php } else { ?>
                    <p class="mb-2">Write these calls to one Google Ads campaign: bid changes where it already shows, and exclusions that never cover a place it targets. You see every change before anything is sent.</p>
                    <div class="p202-form-actions">
                        <?php foreach ($gads['destinations'] as $id => $name) { ?>
                            <a class="btn btn-primary" href="<?php echo $e($campaignsLink($id)); ?>">Choose a campaign<?php echo count($gads['destinations']) > 1 ? ' in ' . $e($name) : ''; ?></a>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>
        </div>
        <?php
    }
}
