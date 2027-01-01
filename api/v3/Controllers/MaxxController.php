<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\TooManyRequestsException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\CampaignFigures;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\TestPlanParams;
use Prosper202\Lpo\MaxxClient;
use Prosper202\Lpo\PairingRequestException;
use Prosper202\Stats\SplitTestAnalysis;

/**
 * /maxx/sites and /maxx/experiments: Maxx (the landing page optimizer) run
 * from this install. Every call is forwarded to Maxx's agent API
 * (/api/v1/mcp/lpo on Tracking202, the same API the hosted Maxx MCP server
 * proxies) with the install's Prosper202 customer API key, the user's own or
 * else the account owner's (CapabilitiesController::licenceKeyFor), so what a
 * key may do is Maxx's decision: Maxx Starter and up read; Maxx Pro, Scale,
 * Agency and Prosper202 Pro (which includes Maxx Starter) also write.
 *
 * Every write but the edit link previews with ?dry_run=1: nothing is sent to Maxx but reads,
 * and the answer says what would be sent and what the record holds now.
 * Experiment writes but pause and archive need the expected_version (the
 * config_version last read); a stale one is Maxx's 409 VERSION_CONFLICT with
 * what changed since. Maxx not reached (or down: its 503) is a 503 with
 * Retry-After, nothing done; a read's unusable answer a 502; a write sent
 * whose answer was lost or unusable a 500 write_committed, since it may
 * have been made; its rate limit a 429; a key Maxx refuses, a plan
 * that does not include the step and a step the record's state refuses are
 * 409s naming Maxx's reason; a field Maxx refuses is a 422 naming the field.
 */
final class MaxxController
{
    public const UPSTREAM = 'maxx';

    /** Maxx's longest attribution window, used when its prior setting is unavailable. */
    private const MAX_RESULTS_SETTLE_HOURS = 720;

    /** Maxx's site keys (p202_…) and experiment keys (exp_…), as path segments. */
    public const SITE_KEY = '/^[a-z0-9]{2,8}_[A-Za-z0-9]{8,64}$/';
    public const EXPERIMENT_KEY = '/^exp_[A-Za-z0-9]{8,64}$/';

    /** The experiment fields a create or an update forwards. */
    private const EXPERIMENT_FIELDS = ['name', 'url_rules', 'sections', 'segments', 'goal', 'attribution_window_hours', 'algorithm'];

    /** Maxx's codes for a refused field, and the field each names. */
    private const FIELD_CODES = [
        'INVALID_NAME' => 'name',
        'INVALID_SECTIONS' => 'sections',
        'INVALID_GOAL' => 'goal',
        'INVALID_SEGMENTS' => 'segments',
        'INVALID_URL_RULES' => 'url_rules',
        'INVALID_ALGORITHM' => 'algorithm',
        'INVALID_WARM_FROM' => 'segments_warm_from',
        'INVALID_ORIGINS' => 'allowed_origins',
        'INVALID_INSTALL_URL' => 'install_url',
        'SITE_NOT_FOUND' => 'site_key',
        'MISSING_EXPECTED_VERSION' => 'expected_version',
        'INVALID_STATUS' => 'status',
    ];

    /** Maxx's codes for a step the record's state or the plan refuses: not a field of the request. */
    private const STATE_CODES = ['CAP_EXCEEDED', 'INVALID_TRANSITION', 'NOT_READY', 'NO_DRAFT', 'NO_EDITABLE_URL', 'UPGRADE_REQUIRED', 'PERMISSION_DENIED'];

    private ?MaxxClient $client;

    /**
     * @param ?MaxxClient $client test seam; built from the install's customer key when omitted
     */
    public function __construct(private readonly \mysqli $db, private readonly int $userId, ?MaxxClient $client = null)
    {
        $this->client = $client;
    }

    // ── Sites ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $params */
    public function listSites(array $params): array
    {
        self::refuseParams($params, [], 'the site list');

        return ['data' => self::listIn($this->read('/sites'), 'sites')];
    }

    /** @param array<string, mixed> $payload */
    public function createSite(array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, ['name', 'primary_domain', 'allowed_origins'], 'a Maxx site');
        $errors = [];
        if (!is_string($payload['name'] ?? null) || trim($payload['name']) === '') {
            $errors['name'] = 'Required: what to call the site, as text.';
        }
        if (array_key_exists('primary_domain', $payload) && $payload['primary_domain'] !== null && !is_string($payload['primary_domain'])) {
            $errors['primary_domain'] = 'A domain, as text (example.com).';
        }
        if (array_key_exists('allowed_origins', $payload) && $payload['allowed_origins'] !== null && !self::isTextList($payload['allowed_origins'])) {
            $errors['allowed_origins'] = 'A list of origins, as text (https://example.com).';
        }
        if ($errors !== []) {
            throw new ValidationException('Validation failed', $errors);
        }
        if ($dryRun) {
            return ['data' => self::preview('create', 'POST', '/sites', $payload, null)];
        }

        $site = $this->write('/sites', $payload, 'a Maxx site')['site'] ?? null;
        if (!is_array($site)) {
            throw new WriteCommittedException('a Maxx site', null, 'Maxx created the site but its answer did not include it. Run p202 maxx site list to find it rather than creating it again.');
        }

        return ['data' => $site];
    }

    public function siteSeen(string $siteKey): array
    {
        return ['data' => $this->read('/sites/' . self::siteKey($siteKey) . '/seen')];
    }

    /**
     * rotate-ingest (a new postback token; the old one stops counting),
     * revoke (the snippet stops serving; Maxx has no un-revoke) and connect
     * (a Tier-0 link to this install, with its install_url).
     *
     * @param array<string, mixed> $payload
     */
    public function siteAction(string $siteKey, string $action, array $payload, bool $dryRun): array
    {
        $siteKey = self::siteKey($siteKey);
        $accepted = $action === 'connect' ? ['install_url'] : [];
        PayloadKeys::refuseUnknown($payload, $accepted, 'a site ' . $action);
        if ($action === 'connect') {
            $url = $payload['install_url'] ?? null;
            if (!is_string($url) || !preg_match('#^https?://[^/\s]+#i', $url)) {
                throw new ValidationException('Validation failed', ['install_url' => 'Required: this install\'s address, http(s)://… (the address p202 is configured with).']);
            }
        }
        $path = '/sites/' . $siteKey . '/' . ($action === 'connect' ? 'connect-p202' : $action);
        if ($dryRun) {
            return ['data' => self::preview($action, 'POST', $path, $payload, $this->findSite($siteKey))];
        }
        $answer = $this->write($path, $payload, 'Maxx site ' . $siteKey);

        return ['data' => $answer['site'] ?? $answer];
    }

    // ── Experiments ────────────────────────────────────────────────────────

    /** @param array<string, mixed> $params */
    public function listExperiments(array $params): array
    {
        self::refuseParams($params, [], 'the experiment list');

        return ['data' => self::listIn($this->read('/experiments'), 'experiments')];
    }

    public function getExperiment(string $key): array
    {
        return ['data' => $this->experiment(self::experimentKey($key))];
    }

    /** @param array<string, mixed> $payload */
    public function createExperiment(array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, array_merge(['site_key'], self::EXPERIMENT_FIELDS), 'a Maxx experiment');
        $errors = self::experimentFieldErrors($payload);
        if (!is_string($payload['site_key'] ?? null) || !preg_match(self::SITE_KEY, $payload['site_key'])) {
            $errors['site_key'] = 'Required: the site\'s key (p202_…); p202 maxx site list shows yours.';
        }
        if (!is_string($payload['name'] ?? null) || trim($payload['name']) === '') {
            $errors['name'] = 'Required: what to call the experiment, as text.';
        }
        if ($errors !== []) {
            throw new ValidationException('Validation failed', $errors);
        }
        if ($dryRun) {
            return ['data' => self::preview('create', 'POST', '/experiments', $payload, null)];
        }

        return ['data' => self::withWarnings($this->write('/experiments', $payload, 'a new Maxx experiment'))];
    }

    /** @param array<string, mixed> $payload */
    public function updateExperiment(string $key, array $payload, bool $dryRun): array
    {
        $key = self::experimentKey($key);
        PayloadKeys::refuseUnknown($payload, array_merge(['expected_version', 'site_key', 'segments_warm_from'], self::EXPERIMENT_FIELDS), 'an experiment update');
        $errors = self::experimentFieldErrors($payload);
        if (array_key_exists('site_key', $payload) && (!is_string($payload['site_key']) || !preg_match(self::SITE_KEY, $payload['site_key']))) {
            $errors['site_key'] = 'The key (p202_…) of the site to move it to; p202 maxx site list shows yours.';
        }
        if (array_key_exists('segments_warm_from', $payload) && $payload['segments_warm_from'] !== null
            && (!is_string($payload['segments_warm_from']) || !preg_match('/^[a-z0-9_:]{1,32}$/', $payload['segments_warm_from']))) {
            $errors['segments_warm_from'] = 'An insight\'s suggestion.warm_from (qp:utm_source, device, geo…), sent with the matching segments; null cancels it.';
        }
        $fields = array_diff(array_keys($payload), ['expected_version']);
        if ($fields === [] && $errors === []) {
            throw new ValidationException('Nothing to change', ['body' => 'Send at least one of: site_key, segments_warm_from, ' . implode(', ', self::EXPERIMENT_FIELDS) . '.']);
        }
        $errors += self::expectedVersionError($payload);
        if ($errors !== []) {
            throw new ValidationException('Validation failed', $errors);
        }

        return $this->experimentWrite($key, 'update', '', $payload, $dryRun);
    }

    /**
     * sections (replaced wholesale) or goal, with the expected_version.
     *
     * @param array<string, mixed> $payload
     */
    public function replacePart(string $key, string $part, array $payload, bool $dryRun): array
    {
        $key = self::experimentKey($key);
        PayloadKeys::refuseUnknown($payload, [$part, 'expected_version'], 'the experiment\'s ' . $part);
        $errors = self::expectedVersionError($payload);
        if ($part === 'sections' && !self::isList($payload['sections'] ?? null)) {
            $errors['sections'] = 'Required: the whole list of sections, each with its variants; it replaces what the experiment has.';
        } elseif ($part === 'goal' && !is_array($payload['goal'] ?? null)) {
            $errors['goal'] = 'Required: the goal, as an object ({"type": "conversion"}, {"type": "payout"} on Maxx Pro…).';
        }
        if ($errors !== []) {
            throw new ValidationException('Validation failed', $errors);
        }

        return $this->experimentWrite($key, 'set_' . $part, '/' . $part, $payload, $dryRun);
    }

    /**
     * publish (running: visitors start seeing variants), pause (visitors get
     * the control page) and archive. Publish needs the expected_version, so
     * it publishes what was read; pause and archive read the current one when
     * it is left out, since stopping is never stale.
     *
     * @param array<string, mixed> $payload
     */
    public function setStatus(string $key, string $action, array $payload, bool $dryRun): array
    {
        $key = self::experimentKey($key);
        PayloadKeys::refuseUnknown($payload, ['expected_version'], 'a ' . $action);
        $status = ['publish' => 'running', 'pause' => 'paused', 'archive' => 'archived'][$action];
        if ($action === 'publish' || array_key_exists('expected_version', $payload)) {
            $errors = self::expectedVersionError($payload);
            if ($errors !== []) {
                throw new ValidationException('Validation failed', $errors);
            }
        }
        $current = null;
        if (!array_key_exists('expected_version', $payload)) {
            $current = $this->experiment($key);
            $version = $current['version'] ?? $current['config_version'] ?? null;
            if (!is_int($version)) {
                throw new UpstreamUnavailableException('Maxx answered the experiment without its version; send expected_version (p202 maxx experiment get shows it).', null, ['upstream' => self::UPSTREAM, 'reason' => 'bad_response'], nothingDone: true);
            }
            $payload['expected_version'] = $version;
        }

        return $this->experimentWrite($key, $action, '/status', ['status' => $status] + $payload, $dryRun, $current);
    }

    /** @param array<string, mixed> $payload */
    public function deleteExperiment(string $key, array $payload, bool $dryRun): array
    {
        $key = self::experimentKey($key);
        PayloadKeys::refuseUnknown($payload, [], 'a delete');
        if ($dryRun) {
            return ['data' => self::preview('delete', 'POST', '/experiments/' . $key . '/delete', [], $this->experiment($key))];
        }
        $answer = $this->write('/experiments/' . $key . '/delete', [], 'Maxx experiment ' . $key);

        return ['data' => ['deleted' => true, 'experiment_key' => $key] + $answer];
    }

    /** @param array<string, mixed> $params */
    public function changes(string $key, array $params): array
    {
        $key = self::experimentKey($key);
        self::refuseParams($params, ['since_id', 'limit'], 'the change feed');
        $query = [
            'since_id' => (string) QueryInt::param($params, 'since_id', 0, 0, PHP_INT_MAX),
            'limit' => (string) QueryInt::param($params, 'limit', 200, 1, 500),
        ];

        return ['data' => $this->read('/experiments/' . $key . '/changes', $query)];
    }

    /** @param array<string, mixed> $params */
    public function stats(string $key, array $params): array
    {
        $key = self::experimentKey($key);
        self::refuseParams($params, ['days'], 'experiment stats');

        return ['data' => $this->read('/experiments/' . $key . '/stats', ['days' => (string) QueryInt::param($params, 'days', 30, 1, 180)])];
    }

    /**
     * A test plan for one section of an experiment (TestSizing, as
     * TestPlansController plans a split test, sized for a fixed-sample test
     * since Maxx calls with its own rule): its variants and their
     * visitors and conversions read from Maxx's daily stats over `days`
     * (180 unless asked, the most Maxx answers), the baseline the rate of all of them, the traffic the
     * section's visitors a day over the 7 whole days before today (over every
     * whole day, before a week; today's alone when it started today). Today
     * is still counting, so it counts toward the totals and not the rate,
     * whether Maxx lists it among the rows or apart under `today`.
     * Maxx shifts traffic toward the variants that convert, so the plan's
     * even split is the slowest case for the leaders and the fastest for the
     * variants it starves: `allocation` says so. A draft with no stats yet is
     * planned from the baseline and visitors_per_day given.
     *
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function testPlan(string $key, array $params, ?string $today = null): array
    {
        $key = self::experimentKey($key);
        self::refuseParams($params, [...TestPlanParams::PARAMS, 'section', 'days'], 'a test plan');
        $in = TestPlanParams::read($params, 'fixed');
        $days = QueryInt::param($params, 'days', 180, 1, 180, 'days of stats to read');
        $experiment = $this->experiment($key);

        $sections = [];
        foreach (['sections', 'sections_draft'] as $field) {
            if (self::isList($experiment[$field] ?? null) && $experiment[$field] !== []) {
                $sections = $experiment[$field];
                break;
            }
        }
        $keys = [];
        foreach ($sections as $section) {
            if (!is_array($section) || !is_string($section['key'] ?? null) || !self::isList($section['variants'] ?? null)) {
                throw new UpstreamUnavailableException('Maxx answered the experiment with a section it does not describe.', null, ['upstream' => self::UPSTREAM, 'reason' => 'bad_response']);
            }
            $keys[$section['key']] = $section;
        }
        if ($keys === []) {
            throw new ConflictException('Maxx experiment ' . $key . ' has no sections yet: add them (p202 maxx experiment set-sections) to plan its test.');
        }
        $wanted = $params['section'] ?? '';
        if ($wanted === '' || $wanted === null) {
            if (count($keys) > 1) {
                throw new ValidationException('Which section?', ['section' => 'Required: the experiment tests ' . count($keys) . ' sections; name one: ' . implode(', ', array_keys($keys))]);
            }
            $wanted = (string) array_key_first($keys);
        }
        if (!is_string($wanted) || !isset($keys[$wanted])) {
            throw new ValidationException('Unknown section', ['section' => 'Not a section of this experiment. Valid: ' . implode(', ', array_keys($keys))]);
        }
        $variants = [];
        foreach ($keys[$wanted]['variants'] as $variant) {
            if (!is_array($variant) || !is_string($variant['key'] ?? null)) {
                throw new UpstreamUnavailableException('Maxx answered the experiment with a variant it does not describe.', null, ['upstream' => self::UPSTREAM, 'reason' => 'bad_response']);
            }
            $variants[$variant['key']] = ['key' => $variant['key'], 'control' => ($variant['control'] ?? false) === true, 'visitors' => 0, 'conversions' => 0];
        }
        if (count($variants) < 2 || count($variants) > 10) {
            throw new ConflictException('Section ' . $wanted . ' has ' . count($variants) . ' variant' . (count($variants) === 1 ? '' : 's') . ': a plan covers 2 to 10.');
        }

        $today ??= gmdate('Y-m-d');
        $recentFrom = gmdate('Y-m-d', (int) strtotime($today . ' UTC') - 7 * 86400);
        $stats = $this->read('/experiments/' . $key . '/stats', ['days' => (string) $days]);
        $rows = self::listIn($stats, 'rows');
        if (array_key_exists('today', $stats)) {
            if (!is_array($stats['today'])) {
                throw new UpstreamUnavailableException('Maxx answered a today that is not an object.', null, ['upstream' => self::UPSTREAM, 'reason' => 'bad_response']);
            }
            $rows = [...$rows, ...self::listIn($stats['today'], 'rows')];
        }
        $first = null;
        $recent = 0;
        $whole = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['section_key'] ?? null) !== $wanted) {
                continue;
            }
            $date = $row['date'] ?? null;
            $variant = $row['variant_key'] ?? null;
            if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1 || !is_string($variant)
                || !is_int($row['assignments'] ?? null) || !is_int($row['conversions'] ?? null)) {
                throw new UpstreamUnavailableException('Maxx answered a stats row it does not describe.', null, ['upstream' => self::UPSTREAM, 'reason' => 'bad_response']);
            }
            if (!isset($variants[$variant]) || $row['assignments'] <= 0) {
                continue; // a variant since removed from the section
            }
            $variants[$variant]['visitors'] += $row['assignments'];
            $variants[$variant]['conversions'] += $row['conversions'];
            $first = $first === null || $date < $first ? $date : $first;
            if ($date < $today) {
                $whole += $row['assignments'];
                if ($date >= $recentFrom) {
                    $recent += $row['assignments'];
                }
            }
        }
        $visitors = array_sum(array_column($variants, 'visitors'));
        $conversions = array_sum(array_column($variants, 'conversions'));
        $ran = $first === null ? null : max(1, (int) ((strtotime($today . ' UTC') - strtotime($first . ' UTC')) / 86400) + 1);
        $wholeDays = $ran === null ? 0 : $ran - 1;
        $measuredDaily = match (true) {
            $ran === null => null,
            $wholeDays >= 7 => $recent / 7,
            $wholeDays >= 1 => $whole / $wholeDays,
            default => (float) $visitors,
        };
        $measuredRate = $visitors > 0 && $conversions > 0 ? $conversions / $visitors : null;

        $source = ['baseline' => isset($in['base']) ? 'given' : 'measured', 'visitors_per_day' => isset($in['daily']) ? 'given' : 'measured'];
        $missing = [];
        if (!isset($in['base'])) {
            if ($measuredRate === null) {
                $missing['baseline'] = 'Maxx has ' . ($visitors === 0 ? 'no visitors' : 'no conversions') . " for section $wanted in the last $days days to read a baseline from: give the conversion rate it starts from, a percent such as 3.2";
            } else {
                $in['base'] = $measuredRate;
            }
        }
        if (!isset($in['daily'])) {
            if ($measuredDaily === null || $measuredDaily <= 0) {
                $missing['visitors_per_day'] = "Maxx has no visitors for section $wanted " . ($first === null ? "in the last $days days" : 'in the last 7 days') . ' to measure its traffic: give the visitors a day it will get';
            } else {
                $in['daily'] = $measuredDaily;
            }
        }
        if ($missing !== []) {
            throw new ValidationException('Missing figures', $missing);
        }
        $in['today'] = $today;
        $in['start'] ??= $first ?? $today;
        $in['variants'] = count($variants);
        if ($visitors > 0) {
            $in['visitors_so_far'] = array_values(array_column($variants, 'visitors'));
        }

        return ['data' => [
            'test' => [
                'kind' => 'maxx_section',
                'experiment_key' => $key,
                'name' => is_string($experiment['name'] ?? null) ? $experiment['name'] : $key,
                'section' => $wanted,
                'status' => $experiment['status'] ?? null,
                'allocation' => 'adaptive',
            ],
            'versions' => array_values($variants),
            'measured' => [
                'first_day' => $first,
                'days' => $ran,
                'baseline_rate' => $measuredRate,
                'visitors_per_day' => $measuredDaily,
            ],
            'source' => $source,
            'plan' => TestPlanParams::plan($in),
            'notes' => ['Maxx moves traffic toward the variants that convert, so they reach their visitors sooner than planned and the others later; the plan assumes an even split. Its dates are Maxx\'s days (UTC).'],
        ]];
    }

    /**
     * Results per Prosper202 traffic source (account) over the last `days`:
     * per source, assignments, conversions and payout micros by section and
     * variant, named from the install's synced map.
     *
     * @param array<string, mixed> $params
     */
    public function sources(string $key, array $params): array
    {
        $key = self::experimentKey($key);
        self::refuseParams($params, ['days'], 'experiment results by traffic source');

        return ['data' => $this->read('/experiments/' . $key . '/sources', ['days' => (string) QueryInt::param($params, 'days', 30, 1, 180)])];
    }

    /**
     * The split test results of an experiment, per section: each variant's
     * chance of converting best, its expected loss and lift over the
     * section's control, and the days left, read the way an adaptive test
     * needs (SplitTestAnalysis's adaptive mode). Counts only the days Maxx
     * recorded after its variants, goal or attribution window last changed.
     *
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function results(string $key, array $params): array
    {
        $key = self::experimentKey($key);
        self::refuseParams($params, ['confidence', 'mde', 'days'], 'experiment results');
        $settings = SplitTestsController::settings($params);
        $days = QueryInt::param($params, 'days', 180, 1, 180, 'days of stats to read');
        $experiment = $this->experiment($key);
        $stats = $this->read('/experiments/' . $key . '/stats', ['days' => (string) $days]);

        return ['data' => self::resultsOf($key, $experiment, $stats, $settings, $days, time())];
    }

    /**
     * results() as a role reads it: without access_to_campaign_data, each
     * section's analysis as SplitTestAnalysis::masked() leaves it and no
     * visitors or conversions (CampaignFigures::SPLIT_TEST), as the landing
     * pages' split tests answer.
     *
     * @param array{data: array<string, mixed>} $answer
     * @return array{data: array<string, mixed>}
     */
    public static function resultsAsSeenBy(array $answer, bool $figures): array
    {
        if ($figures) {
            return $answer;
        }
        foreach ($answer['data']['sections'] as &$section) {
            if (is_array($section['analysis'])) {
                $section['analysis'] = SplitTestAnalysis::masked($section['analysis']);
            }
        }
        unset($section);

        /** @var array{data: array<string, mixed>} */
        return CampaignFigures::mask($answer, CampaignFigures::SPLIT_TEST);
    }

    /**
     * results() from the two answers it reads, at $now.
     *
     * A comparison needs Maxx to confirm that its rows are final and from
     * the current setup. Older answers can still supply descriptive counts
     * using the last change date and version when known.
     *
     * @param array<string, mixed> $experiment Maxx's /config experiment
     * @param array<string, mixed> $stats Maxx's /stats answer
     * @param array{confidence: float, mde: float} $settings
     * @return array<string, mixed>
     */
    public static function resultsOf(string $key, array $experiment, array $stats, array $settings, int $days, int $now): array
    {
        $bad = static fn (string $what): UpstreamUnavailableException => new UpstreamUnavailableException(
            'Maxx answered ' . $what . '.',
            null,
            ['upstream' => self::UPSTREAM, 'reason' => 'bad_response']
        );
        $sections = $experiment['sections'] ?? null;
        if ($sections === null || $sections === []) {
            throw new ConflictException('Maxx experiment ' . $key . ' has no published sections yet: its results come once it runs (p202 maxx experiment publish).');
        }
        if (!self::isList($sections)) {
            throw $bad('the experiment with sections it does not list');
        }
        $layout = [];
        foreach ($sections as $section) {
            $variants = is_array($section) ? ($section['variants'] ?? null) : null;
            if (!is_array($section) || !is_string($section['key'] ?? null) || !self::isList($variants) || $variants === []
                || isset($layout[$section['key']])) {
                throw $bad('a section without its key or variants');
            }
            $keys = [];
            $control = null;
            foreach ($variants as $variant) {
                if (!is_array($variant) || !is_string($variant['key'] ?? null) || in_array($variant['key'], $keys, true)) {
                    throw $bad('a variant without its own key in section ' . $section['key']);
                }
                $keys[] = $variant['key'];
                if (($variant['control'] ?? false) === true && $control === null) {
                    $control = $variant['key'];
                }
            }
            // The control first: every lift is read against it.
            $control ??= $keys[0];
            $layout[$section['key']] = array_values(array_unique([$control, ...$keys]));
        }

        $rows = self::listIn($stats, 'rows');
        $known = ($stats['results_version'] ?? null) !== null;
        $since = null;
        if ($known) {
            $changedAt = $stats['results_changed_at'] ?? null;
            $at = is_string($changedAt) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $changedAt, new \DateTimeZone('UTC')) : false;
            if (!is_int($stats['results_version']) || $at === false || $at->format('Y-m-d\TH:i:s\Z') !== $changedAt) {
                throw $bad('stats whose results_version or results_changed_at cannot be read');
            }
            $since = ['version' => $stats['results_version'], 'day' => $at->format('Y-m-d'), 'at' => $at->getTimestamp()];
        }

        $completeThrough = $stats['complete_through'] ?? null;
        if ($completeThrough !== null && !self::resultsDay($completeThrough)) {
            throw $bad('stats whose complete_through day cannot be read');
        }
        $warnings = [];
        $counts = [];
        $byDate = [];
        $counted = [];
        $leftOut = [];
        $collecting = [];
        $unknown = [];
        $unconfirmed = [];
        $hasFinality = $completeThrough !== null;
        foreach ($rows as $row) {
            $date = is_array($row) ? ($row['date'] ?? null) : null;
            $current = $row['current_setup'] ?? null;
            $readable = is_array($row)
                && self::resultsDay($date)
                && is_string($row['section_key'] ?? null) && is_string($row['variant_key'] ?? null)
                && is_int($row['assignments'] ?? null) && $row['assignments'] >= 0
                && is_int($row['conversions'] ?? null) && $row['conversions'] >= 0
                && ($current === null || is_bool($current))
                && (!array_key_exists('final', $row) || is_bool($row['final']))
                && (!$known || $current !== null || is_int($row['config_version'] ?? null));
            if (!$readable) {
                throw $bad('a stats row whose date, variant, counts or setup and settlement fields cannot be read');
            }
            $hasFinality = $hasFinality || array_key_exists('final', $row);
            $isCurrent = $current ?? ($since === null
                || ($date > $since['day'] && (int) $row['config_version'] >= (int) $since['version']));
            if (!$isCurrent) {
                $leftOut[$date] = true;
                continue;
            }
            if (($row['final'] ?? true) === false) {
                $collecting[$date] = true;
                continue;
            }
            [$sk, $vk] = [$row['section_key'], $row['variant_key']];
            if (!in_array($vk, $layout[$sk] ?? [], true)) {
                $unknown[$sk . "\n" . $vk] = true;
                continue;
            }
            if ($current !== true || ($row['final'] ?? null) !== true) {
                $unconfirmed[$sk] = true;
            }
            $counts[$sk][$vk]['visitors'] = ($counts[$sk][$vk]['visitors'] ?? 0) + $row['assignments'];
            $counts[$sk][$vk]['conversions'] = ($counts[$sk][$vk]['conversions'] ?? 0) + $row['conversions'];
            $byDate[$date][$sk][$vk] = ($byDate[$date][$sk][$vk] ?? 0) + $row['assignments'];
            $counted[$date] = true;
        }
        if (!$known) {
            $warnings[] = 'edits_unknown';
        }
        if ($unknown !== []) {
            $warnings[] = 'variants_not_in_config';
        }
        $window = null;
        if (array_key_exists('results_settle_hours', $stats)) {
            // Maxx uses its maximum window when the previous setup's window was not saved.
            $window = $stats['results_settle_hours'] ?? self::MAX_RESULTS_SETTLE_HOURS;
            if (!is_int($window) || $window < 0 || $window > self::MAX_RESULTS_SETTLE_HOURS) {
                throw $bad('stats whose results_settle_hours cannot be read');
            }
        }
        if ($since !== null && is_int($window) && $now - $since['at'] < $window * 3600) {
            $warnings[] = 'conversions_from_before_change';
        }
        if ($collecting !== []) {
            $warnings[] = 'days_still_collecting';
        }
        if ($unconfirmed !== []) {
            $warnings[] = 'comparison_unconfirmed';
        }

        // A partial or unconfirmed day contributes neither observations nor time toward a call.
        $firstDay = $counted === [] ? null : min(array_keys($counted));
        $ranUntil = $now;
        if ($hasFinality && $firstDay !== null) {
            $lastCounted = max(array_keys($counted));
            $completeThrough ??= $lastCounted;
            $ranUntil = min($now, strtotime(max($lastCounted, $completeThrough) . ' 00:00:00 UTC') + 86400);
        }
        $ran = $firstDay === null ? null : ($ranUntil - strtotime($firstDay . ' 00:00:00 UTC')) / 86400;
        $today = gmdate('Y-m-d', $now);
        $recent = [];
        for ($back = 7; $back >= 1; $back--) {
            $d = gmdate('Y-m-d', $now - $back * 86400);
            $complete = isset($counted[$d]) || (!isset($leftOut[$d]) && !isset($collecting[$d])
                && ($completeThrough === null || $d <= $completeThrough));
            if ($firstDay !== null && $d >= $firstDay && $d < $today && $complete) {
                $recent[] = $d;
            }
        }

        $out = [];
        foreach ($layout as $sectionKey => $variantKeys) {
            $versions = [];
            $rates = $recent === [] ? null : [];
            foreach ($variantKeys as $variantKey) {
                $cell = $counts[$sectionKey][$variantKey] ?? ['visitors' => 0, 'conversions' => 0];
                $versions[] = ['name' => $variantKey, 'visitors' => $cell['visitors'], 'conversions' => $cell['conversions']];
                if ($rates !== null) {
                    $sum = 0;
                    foreach ($recent as $d) {
                        $sum += $byDate[$d][$sectionKey][$variantKey] ?? 0;
                    }
                    $rates[] = $sum / count($recent);
                }
            }
            $result = isset($unconfirmed[$sectionKey])
                ? ['problems' => ['Maxx has not confirmed which measurements are final and from the current setup.']]
                : SplitTestAnalysis::analyze($versions, [
                    'confidence' => $settings['confidence'],
                    'mde' => $settings['mde'],
                    'adaptive' => true,
                    'days' => $ran !== null && $ran > 0 ? $ran : null,
                    'visitors_per_day_each' => $rates,
                ]);
            $out[] = [
                'section_key' => $sectionKey,
                'versions' => array_map(static fn (array $v): array => [
                    'variant_key' => $v['name'],
                    'control' => $v['name'] === $variantKeys[0],
                    'visitors' => $v['visitors'],
                    'conversions' => $v['conversions'],
                ], $versions),
                'analysis' => isset($result['problems']) ? null : $result,
                'problems' => $result['problems'] ?? [],
            ];
        }

        return [
            'experiment_key' => $key,
            'name' => is_string($experiment['name'] ?? null) ? $experiment['name'] : null,
            'status' => is_string($experiment['status'] ?? null) ? $experiment['status'] : null,
            'window_days' => $days,
            'counted_after' => $since === null ? null : $since['day'],
            'results_version' => $since === null ? null : $since['version'],
            'days_counted' => count($counted),
            'days_left_out' => count(array_diff_key($leftOut, $counted, $collecting)),
            'sections' => $out,
            'warnings' => $warnings,
        ];
    }

    private static function resultsDay(mixed $date): bool
    {
        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /** insights (segment discovery) and live (today's edge counters). */
    public function readPart(string $key, string $part): array
    {
        return ['data' => $this->read('/experiments/' . self::experimentKey($key) . '/' . $part)];
    }

    /**
     * A link that opens the experiment's page in Maxx's on-page editor. The
     * editor saves drafts only; publishing stays a write here.
     *
     * @param array<string, mixed> $payload
     */
    public function editLink(string $key, array $payload): array
    {
        $key = self::experimentKey($key);
        PayloadKeys::refuseUnknown($payload, [], 'an edit link');

        // A new link changes nothing on the experiment, so a lost answer is
        // just asked again: answered as a read.
        return ['data' => $this->answer(fn (MaxxClient $c): array => $c->post('/experiments/' . $key . '/edit-link', []))];
    }

    // ── Forwarding ─────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $body
     * @param ?array<string, mixed> $current the record, when already read
     */
    private function experimentWrite(string $key, string $action, string $suffix, array $body, bool $dryRun, ?array $current = null): array
    {
        $path = '/experiments/' . $key . $suffix;
        if ($dryRun) {
            return ['data' => self::preview($action, 'POST', $path, $body, $current ?? $this->experiment($key))];
        }

        return ['data' => self::withWarnings($this->write($path, $body, 'Maxx experiment ' . $key))];
    }

    /** @return array<string, mixed> */
    private function experiment(string $key): array
    {
        $experiment = $this->read('/experiments/' . $key . '/config')['experiment'] ?? null;
        if (!is_array($experiment)) {
            throw new UpstreamUnavailableException('Maxx answered without the experiment.', null, ['upstream' => self::UPSTREAM, 'reason' => 'bad_response'], nothingDone: true);
        }

        return $experiment;
    }

    /** @return ?array<string, mixed> */
    private function findSite(string $siteKey): ?array
    {
        foreach (self::listIn($this->read('/sites'), 'sites') as $site) {
            if (is_array($site) && ($site['site_key'] ?? null) === $siteKey) {
                return $site;
            }
        }
        throw new NotFoundException('Maxx site ' . $siteKey . ' not found; p202 maxx site list shows yours.');
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function read(string $path, array $query = []): array
    {
        return $this->answer(fn (MaxxClient $c): array => $c->get($path, $query));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function write(string $path, array $body, string $entity): array
    {
        return $this->answer(fn (MaxxClient $c): array => $c->post($path, $body), $entity);
    }

    /**
     * The list under $key in Maxx's answer; an answer without one is Maxx's
     * fault, never an empty list (which would read as "you have none").
     *
     * @param array<string, mixed> $data
     * @return list<mixed>
     */
    private static function listIn(array $data, string $key): array
    {
        $list = $data[$key] ?? null;
        if (!self::isList($list)) {
            throw new UpstreamUnavailableException('Maxx answered without the ' . $key . ' list.', null, ['upstream' => self::UPSTREAM, 'reason' => 'bad_response']);
        }

        return $list;
    }

    /**
     * Maxx's answer, mapped: its data on success, else the exception for it.
     *
     * A write whose answer was lost or unusable after Maxx may have received
     * it (a read timeout, a dropped connection, a 5xx but 503, a success that
     * cannot be read) is a WriteCommittedException: it may have been made, so
     * a staged apply closes as interrupted rather than going back to staged,
     * and the caller is told to look before sending it again. A 503 is Maxx
     * saying it did nothing, so it stays a retry.
     *
     * @param callable(MaxxClient): array{status: int, body: ?array<string, mixed>} $call
     * @param ?string $entity what a write changes, for its "may have been made"; null for a read
     * @return array<string, mixed>
     */
    private function answer(callable $call, ?string $entity = null): array
    {
        $client = $this->client();
        try {
            ['status' => $status, 'body' => $body] = $call($client);
        } catch (PairingRequestException $e) {
            if ($entity !== null && $e->mayHaveArrived()) {
                throw self::mayHaveBeenMade($entity, 'its answer did not arrive', $e);
            }
            throw new UpstreamUnavailableException('Maxx could not be reached from this server; check it can make outbound HTTPS connections, then try again.', UpstreamUnavailableException::RETRY_AFTER, ['upstream' => self::UPSTREAM, 'reason' => 'unreachable'], $e, nothingDone: true);
        }

        if ($status >= 200 && $status < 300 && is_array($body) && ($body['valid'] ?? false) === true) {
            if (!is_array($body['data'] ?? null)) {
                if ($entity !== null) {
                    throw self::mayHaveBeenMade($entity, 'its answer had no data', null);
                }
                throw new UpstreamUnavailableException('Maxx answered without data.', null, ['upstream' => self::UPSTREAM, 'reason' => 'bad_response'], nothingDone: true);
            }

            return $body['data'];
        }
        if ($entity !== null && ($body === null || $status < 400 || ($status >= 500 && $status !== 503))) {
            throw self::mayHaveBeenMade($entity, $body === null ? 'its answer (HTTP ' . $status . ') could not be read' : 'it answered HTTP ' . $status, null);
        }

        throw self::refusal($status, $body);
    }

    private static function mayHaveBeenMade(string $entity, string $what, ?\Throwable $previous): WriteCommittedException
    {
        return new WriteCommittedException($entity, $previous, sprintf(
            'The change to %s was sent to Maxx, but %s, so it may have been made. Look it up (p202 maxx site list, p202 maxx experiment get or changes) before sending it again, or it may be made twice.',
            $entity,
            $what
        ));
    }

    /** @param ?array<string, mixed> $body */
    public static function refusal(int $status, ?array $body): \Throwable
    {
        $code = is_string($body['code'] ?? null) ? $body['code'] : '';
        $message = is_string($body['message'] ?? null) && $body['message'] !== '' ? $body['message']
            : (is_string($body['error'] ?? null) && $body['error'] !== '' ? $body['error'] : 'Maxx refused the request.');
        $details = ['upstream' => self::UPSTREAM, 'reason' => $code !== '' ? strtolower($code) : 'http_' . $status];

        if ($body === null || $status >= 500 || $status < 400) {
            $retryAfter = $status === 503 ? UpstreamUnavailableException::RETRY_AFTER : null;

            return new UpstreamUnavailableException(
                $retryAfter !== null ? 'Maxx is unavailable just now; try again in a minute.' : 'Maxx answered with something this install cannot use (HTTP ' . $status . ').',
                $retryAfter,
                $details,
                // answer() has already taken out every write that may have been made.
                nothingDone: true
            );
        }
        if ($status === 429) {
            return new TooManyRequestsException('Maxx is limiting requests from this account; wait a minute, then try again.', UpstreamUnavailableException::RETRY_AFTER, ['details' => $details]);
        }
        if ($status === 404) {
            return new NotFoundException($message . ($code === 'SITE_NOT_FOUND' ? ' p202 maxx site list shows yours.' : ' p202 maxx experiment list shows yours.'));
        }
        if ($status === 401) {
            return new ConflictException(
                'Maxx refused this install\'s Prosper202 customer API key. Save a current key in Personal settings, then try again.',
                ['upstream' => self::UPSTREAM, 'reason' => 'key_refused']
            );
        }
        if ($status === 409) {
            foreach (['current_version', 'expected_version', 'changes_since'] as $field) {
                if (array_key_exists($field, $body)) {
                    $details[$field] = $body[$field];
                }
            }
            $hint = $code === 'VERSION_CONFLICT' ? ' Read the experiment again (p202 maxx experiment get), check changes_since, then retry with its version.' : '';

            return new ConflictException($message . $hint, $details);
        }
        if ($status === 403 || in_array($code, self::STATE_CODES, true)) {
            $hint = match ($code) {
                'UPGRADE_REQUIRED', 'PERMISSION_DENIED' => ' Your Maxx plan does not include this: Maxx Starter reads tests; Maxx Pro, Scale, Agency and Prosper202 Pro (which includes Maxx Starter) also create, change and publish them, and Maxx Pro adds the Pro controls.',
                default => '',
            };

            return new ConflictException($message . $hint, $details);
        }

        return new ValidationException($message, [self::FIELD_CODES[$code] ?? 'body' => $message]);
    }

    private function client(): MaxxClient
    {
        if ($this->client !== null) {
            return $this->client;
        }
        $key = CapabilitiesController::licenceKeyFor($this->db, $this->userId);
        if ($key === null) {
            throw new UpstreamUnavailableException('This install could not read its Prosper202 customer API key just now; try again.', UpstreamUnavailableException::RETRY_AFTER, ['upstream' => self::UPSTREAM, 'reason' => 'key_unreadable'], nothingDone: true);
        }
        if ($key === '') {
            throw new ConflictException(
                'Maxx needs this install\'s Prosper202 customer API key, and none is saved. Save it in Personal settings, then try again.',
                ['upstream' => self::UPSTREAM, 'reason' => 'no_customer_key']
            );
        }

        return $this->client = new MaxxClient($key);
    }

    // ── Checks ─────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $body
     * @param ?array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function preview(string $action, string $method, string $path, array $body, ?array $record): array
    {
        return [
            'dry_run' => true,
            'action' => $action,
            'record' => $record,
            'change' => ['method' => $method, 'path' => MaxxClient::PATH . $path, 'body' => $body === [] ? new \stdClass() : $body],
        ];
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function withWarnings(array $answer): array
    {
        $experiment = is_array($answer['experiment'] ?? null) ? $answer['experiment'] : $answer;
        $warnings = $answer['warnings'] ?? [];

        return $warnings === [] ? $experiment : $experiment + ['warnings' => $warnings];
    }

    /**
     * Shapes Maxx would refuse anyway, refused here by field so a caller
     * learns which one before a request leaves the install.
     *
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private static function experimentFieldErrors(array $payload): array
    {
        $errors = [];
        if (array_key_exists('name', $payload) && (!is_string($payload['name']) || trim($payload['name']) === '')) {
            $errors['name'] = 'What to call the experiment, as text.';
        }
        if (array_key_exists('url_rules', $payload) && !self::isList($payload['url_rules'])) {
            $errors['url_rules'] = 'A list of rules matching the pages the test runs on ([{"type": "exact", "value": "https://example.com/offer"}]).';
        }
        if (array_key_exists('sections', $payload) && !self::isList($payload['sections'])) {
            $errors['sections'] = 'A list of sections, each with its variants.';
        }
        if (array_key_exists('goal', $payload) && $payload['goal'] !== null && !is_array($payload['goal'])) {
            $errors['goal'] = 'The goal, as an object ({"type": "conversion"}).';
        }
        if (array_key_exists('segments', $payload) && $payload['segments'] !== null && !is_array($payload['segments'])) {
            $errors['segments'] = 'A segments definition, as an object; null clears segmentation.';
        }
        if (array_key_exists('attribution_window_hours', $payload)
            && (!is_int($payload['attribution_window_hours']) || $payload['attribution_window_hours'] < 1)) {
            $errors['attribution_window_hours'] = 'Whole hours, 1 or more (default 168, a week).';
        }
        if (array_key_exists('algorithm', $payload) && !in_array($payload['algorithm'], ['fast', 'auto', 'deep', 'contextual'], true)) {
            $errors['algorithm'] = 'One of: fast, auto, deep, contextual.';
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private static function expectedVersionError(array $payload): array
    {
        $version = $payload['expected_version'] ?? null;

        return is_int($version) && $version >= 0 ? [] : ['expected_version' => 'Required: the experiment\'s version as last read (p202 maxx experiment get shows it), so a change made since is not overwritten.'];
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $accepted
     */
    private static function refuseParams(array $params, array $accepted, string $what): void
    {
        $unknown = array_diff(array_keys($params), $accepted);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', [(string) reset($unknown) => 'Not a parameter of ' . $what . ($accepted === [] ? '; it takes none.' : '. Valid: ' . implode(', ', $accepted))]);
        }
    }

    private static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    private static function isTextList(mixed $value): bool
    {
        return self::isList($value) && array_filter($value, 'is_string') === $value;
    }

    private static function siteKey(string $key): string
    {
        if (!preg_match(self::SITE_KEY, $key)) {
            throw new NotFoundException('Maxx site ' . $key . ' not found: a site key looks like p202_…; p202 maxx site list shows yours.');
        }

        return $key;
    }

    private static function experimentKey(string $key): string
    {
        if (!preg_match(self::EXPERIMENT_KEY, $key)) {
            throw new NotFoundException('Maxx experiment ' . $key . ' not found: an experiment key looks like exp_…; p202 maxx experiment list shows yours.');
        }

        return $key;
    }
}
