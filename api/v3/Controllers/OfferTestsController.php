<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Prosper202\Database\Connection;
use Prosper202\Database\InstallId;
use Prosper202\Goals\MysqlGoalRepository;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Install\HeldFeatures;
use Prosper202\Lpo\ClickContext;
use Prosper202\Ltv\MysqlOfferPoolRepository;
use Prosper202\Ltv\MysqlRecommendationRepository;
use Prosper202\Ltv\OfferExperimentReport;
use Prosper202\Ltv\OfferPoolEngine;
use Prosper202\Ltv\OfferPoolPolicy;
use Prosper202\Ltv\RecordNotFoundException;

/** One immutable mapping per launched comparison. The Worker alone chooses a variant. */
final class OfferTestsController
{
    private const ROLES = ['interest', 'qualification', 'progress', 'conversion', 'retention', 'negative', 'exclusion'];
    private readonly Connection $conn;
    private readonly MysqlOfferPoolRepository $pools;
    private readonly MaxxController $maxx;

    public function __construct(private readonly \mysqli $db, private readonly int $userId, ?MaxxController $maxx = null)
    {
        $this->conn = new Connection($db);
        $this->pools = new MysqlOfferPoolRepository($this->conn);
        $this->maxx = $maxx ?? new MaxxController($db, $userId);
    }

    private function rows(string $sql, string $types = '', array $args = []): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'i' . $types, [$this->userId, ...$args]);
        return $this->conn->fetchAll($stmt);
    }

    private static function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new ValidationException($message, ['offer_test' => $message]);
        }
    }

    private static function canonical(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        if (!array_is_list($v)) {
            ksort($v, SORT_STRING);
        }
        return array_map(self::canonical(...), $v);
    }

    /** A test already published can still be read and paused; nothing new starts (HeldFeatures). */
    public static function requireOpen(): void
    {
        if (!HeldFeatures::isOpen(HeldFeatures::OFFER_TESTS)) {
            throw new NotFoundException('Offer tests are not available yet: they need a Maxx page that reports which version it showed.');
        }
    }

    private function account(): string
    {
        return hash_hmac('sha256', 'offer-test-v1/' . $this->userId, InstallId::of($this->db));
    }

    private function pairing(): array
    {
        $pref = $this->rows('SELECT lpo_status, lpo_site_key, lpo_bridge_config FROM 202_users_pref WHERE user_id = ?')[0] ?? [];
        return [$pref['lpo_site_key'] ?? '', ClickContext::keyOf($pref)];
    }

    private function goals(int $campaign, bool $lock): array
    {
        return $this->rows(
            "SELECT g.goal_id, g.name, g.current_version AS version
             FROM 202_goals g WHERE g.user_id = ? AND g.archived_at IS NULL
               AND ((g.scope = 'campaign' AND g.scope_id = ?) OR
                    (g.scope = 'account' AND g.every_campaign_since IS NOT NULL) OR EXISTS (
                        SELECT 1 FROM 202_campaign_goals cg WHERE cg.user_id = g.user_id
                            AND cg.goal_id = g.goal_id AND cg.campaign_id = ?
                    ))
             ORDER BY g.goal_id" . ($lock ? ' LOCK IN SHARE MODE' : ''),
            'ii', [$campaign, $campaign]
        );
    }

    private function test(mixed $approval, bool $lock = false): array
    {
        self::check(is_string($approval) && preg_match('/^[a-f0-9]{64}$/D', $approval) === 1, 'Use the full approval from preview.');
        $row = $this->rows('SELECT approval, active, published_at, paused_at, revision, snapshot
            FROM 202_offer_tests WHERE user_id = ? AND approval = ?' . ($lock ? ' FOR UPDATE' : ''), 's', [$approval])[0] ?? null;
        if (!$row) {
            throw new NotFoundException('Unknown offer test.');
        }
        $row['snapshot'] = json_decode($row['snapshot'], true, 32, JSON_THROW_ON_ERROR);
        if (!hash_equals($row['snapshot']['account'], $this->account())) {
            throw new ConflictException('The offer test belongs to another installation.');
        }
        $row['active'] = (bool) $row['active'];
        return $row;
    }

    public function discover(array $query): array
    {
        PayloadKeys::refuseUnknown($query, ['campaign', 'after'], 'offer test discovery');
        $campaign = QueryInt::param($query, 'campaign', 0, 1, PHP_INT_MAX);
        $sql = 'SELECT approval, pool, campaign_id, experiment, revision, published_at, paused_at
                FROM 202_offer_tests WHERE user_id = ?';
        $args = [];
        if (array_key_exists('after', $query)) {
            $after = $query['after'];
            $hint = 'Pass the next_after approval from the previous page or omit after to restart.';
            self::check(is_string($after) && preg_match('/^[a-f0-9]{64}$/D', $after) === 1, $hint);
            $cursor = $this->rows(
                'SELECT published_at FROM 202_offer_tests WHERE user_id = ? AND approval = ?',
                's',
                [$after]
            )[0] ?? null;
            self::check($cursor !== null, $hint);
            $sql .= ' AND (published_at < ? OR (published_at = ? AND approval > ?))';
            $args = [$cursor['published_at'], $cursor['published_at'], $after];
        }
        $tests = $this->rows($sql . ' ORDER BY published_at DESC, approval LIMIT 101', $args ? 'iis' : '', $args);
        [$site, $key] = $this->pairing();
        return ['data' => [
            'account' => $this->account(), 'user_id' => $this->userId, 'site' => $site,
            'paired' => $key !== null, 'roles' => self::ROLES, 'primary' => ['paid_orders', 'net_revenue'],
            'offer_pools' => $this->pools->current($this->userId),
            'goals' => $campaign ? $this->goals($campaign, false) : [],
            'tests' => array_slice($tests, 0, 100),
            'next_after' => count($tests) > 100 ? $tests[99]['approval'] : null,
        ]];
    }

    private const PLAN_FIELDS = ['account', 'pool', 'pool_revision', 'campaign', 'site', 'experiment', 'version', 'section',
            'primary', 'attribution_hours', 'observation_days', 'goals'];

    private function validateLocal(array $plan, bool $lock, bool $delivering = false): array
    {
        $expected = self::PLAN_FIELDS;
        PayloadKeys::refuseUnknown($plan, $expected, 'an offer test');
        self::check(!array_diff($expected, array_keys($plan)) && !in_array(null, $plan, true), 'Supply every field of the plan.');
        foreach (['pool_revision', 'campaign', 'version', 'attribution_hours', 'observation_days'] as $field) {
            self::check(is_int($plan[$field]) && $plan[$field] > 0, "Use a positive integer for $field.");
        }
        foreach (['account', 'pool', 'site', 'experiment', 'section', 'primary'] as $field) {
            self::check(is_string($plan[$field]) && $plan[$field] !== '', "Give a nonempty $field.");
        }
        // Lock before the first consistent read so a publisher waiting for
        // another transaction cannot validate an older policy snapshot.
        if ($lock) {
            $row = $this->rows('SELECT revision FROM 202_offer_pools WHERE user_id = ? FOR UPDATE')[0] ?? null;
            if ((int) ($row['revision'] ?? 0) !== $plan['pool_revision']) {
                throw new ConflictException('Pool revision changed. Review the current rules.');
            }
        }
        [$site, $key] = $this->pairing();
        self::check($plan['account'] === $this->account() && $plan['site'] === $site && $key !== null,
            'Use this installation, account and active paired site.');
        self::check(in_array($plan['primary'], ['paid_orders', 'net_revenue'], true)
            && $plan['observation_days'] <= 365 && $plan['attribution_hours'] <= $plan['observation_days'] * 24,
            'Choose a primary measure and an observation period of up to 365 days covering the attribution period.');
        $current = $this->pools->current($this->userId);
        if (!$current || $current['revision'] !== $plan['pool_revision']) {
            throw new ConflictException('Pool revision changed. Review the current rules.');
        }
        $policy = $current['policy'];
        $campaign = $plan['campaign'];
        $catalog = $this->pools->catalog($this->userId);
        $pool = array_column($policy['pools'], null, 'id')[$plan['pool']] ?? null;
        $rule = array_column($policy['offers'], null, 'campaign')[$campaign] ?? null;
        $url = $catalog['campaigns'][$campaign]['url'] ?? '';
        $host = OfferPoolPolicy::host($url);
        $engine = new OfferPoolEngine($policy, $catalog['campaigns']);
        self::check($pool && !$pool['paused'] && $rule && $rule['kind'] !== 'context' && $host !== ''
            && !in_array($campaign, $pool['exclude'], true)
            && $engine->landingPool($campaign, $host, $host) === $plan['pool'],
            'Choose a live, unambiguous campaign in this business.');
        self::check(is_array($plan['goals']) && array_is_list($plan['goals']) && count($plan['goals']) <= 64,
            'Supply up to 64 goal role mappings.');
        $catalogGoals = array_column($this->goals($campaign, $lock || $delivering), 'version', 'goal_id');
        $seen = [];
        foreach ($plan['goals'] as $mapping) {
            self::check(is_array($mapping) && count($mapping) === 3 && is_int($mapping['id'] ?? null)
                && is_int($mapping['version'] ?? null) && in_array($mapping['role'] ?? null, self::ROLES, true)
                && ($catalogGoals[$mapping['id']] ?? 0) > 0
                && (int) $catalogGoals[$mapping['id']] === $mapping['version']
                && !isset($seen[$mapping['role']][$mapping['id']]), 'Choose unique roles and current campaign goal versions.');
            $seen[$mapping['role']][$mapping['id']] = true;
        }
        self::check(isset($seen['conversion']), 'Map a conversion goal before launch.');
        return ['policy' => $policy, 'offer' => $rule, 'url' => $url,
            'prerequisites' => $this->prerequisites($plan['goals'], $lock || $delivering)];
    }

    /**
     * Include every indirect dependency in the reviewed snapshot, even if
     * the campaign does not explicitly list it. At publish time a locking
     * read sees the current rule and holds it through the approval check.
     *
     * @return list<array{id: int, version: int}>
     */
    private function prerequisites(array $goals, bool $lock): array
    {
        $mapped = array_column($goals, 'version', 'id');
        $pending = array_keys($mapped);
        $seen = [];
        while ($pending !== []) {
            $marks = implode(',', array_fill(0, count($pending), '?'));
            $rows = $this->rows("SELECT g.goal_id, g.current_version, v.definition
                FROM 202_goals g JOIN 202_goal_versions v
                  ON v.goal_id = g.goal_id AND v.version = g.current_version
                WHERE g.user_id = ? AND g.archived_at IS NULL AND g.goal_id IN ($marks)
                ORDER BY g.goal_id" . ($lock ? ' LOCK IN SHARE MODE' : ''), str_repeat('i', count($pending)), $pending);
            self::check(count($rows) === count($pending), 'Choose active goals with available prerequisites.');
            $next = [];
            foreach ($rows as $row) {
                $id = (int) $row['goal_id'];
                $version = (int) $row['current_version'];
                self::check(!isset($mapped[$id]) || $mapped[$id] === $version, 'Review the current campaign goal versions.');
                $seen[$id] = ['id' => $id, 'version' => $version];
                foreach (MysqlGoalRepository::afterOf($row['definition']) as $parent) {
                    $next[$parent] = true;
                }
            }
            $pending = array_keys(array_diff_key($next, $seen));
        }
        ksort($seen, SORT_NUMERIC);
        return array_values(array_diff_key($seen, $mapped));
    }

    private function page(array $plan, string $url): array
    {
        $exp = $this->maxx->getExperiment($plan['experiment'])['data'];
        self::check(($exp['site_key'] ?? null) === $plan['site'] && ($exp['key'] ?? null) === $plan['experiment']
            && ($exp['version'] ?? null) === $plan['version'], 'Read the paired Maxx experiment and current version.');
        $goal = $exp['goal'] ?? [];
        self::check(($goal['type'] ?? null) === 'p202_conversion'
            && ($goal['params']['purchase_campaign_id'] ?? null) === $plan['campaign']
            && ($exp['attribution_window_hours'] ?? null) === $plan['attribution_hours'],
            'Use the same purchase campaign and attribution window in Maxx.');
        $matched = false;
        $rules = $exp['url_rules'] ?? [];
        self::check(is_array($rules), 'Read the URL rules from the paired Maxx experiment.');
        foreach ($rules as $rule) {
            // CLI and MCP use value. A compiled Maxx rule uses pattern.
            self::check(is_array($rule) && (!array_key_exists('pattern', $rule)
                || !array_key_exists('value', $rule) || $rule['pattern'] === $rule['value']),
                'Use one unambiguous URL per Maxx rule.');
            $pattern = $rule['pattern'] ?? $rule['value'] ?? '';
            $type = $rule['type'] ?? null;
            if (is_string($pattern) && OfferPoolPolicy::host($pattern) === OfferPoolPolicy::host($url)
                && (($type === 'exact' && $url === $pattern)
                    || ($type === 'prefix' && str_starts_with($url, $pattern)))) {
                $matched = true;
            }
        }
        self::check($matched, 'An exact or prefix rule must cover this offer URL.');
        $sections = ($exp['sections'] ?? null) ?: ($exp['sections_draft'] ?? []);
        $section = array_column($sections, null, 'key')[$plan['section']] ?? null;
        $variants = $section['variants'] ?? [];
        self::check(is_array($variants) && array_is_list($variants) && count($variants) >= 2,
            'Select a section with a control and at least one alternative.');
        $ids = $controls = [];
        foreach ($variants as $v) {
            $id = $v['key'] ?? null;
            self::check(is_string($id) && $id !== '' && strlen($id) <= 191 && !in_array($id, $ids, true),
                'Variant keys must be unique names.');
            $ids[] = $id;
            if (($v['control'] ?? false) === true) {
                $controls[] = $id;
            }
        }
        self::check(count($controls) <= 1, 'Use a single control.');
        return ['status' => $exp['status'], 'control' => $controls[0] ?? $ids[0],
            'variants' => $ids, 'section_config' => $section];
    }

    private function review(array $plan, array $local, array $page): array
    {
        $prev = $this->rows('SELECT revision, active FROM 202_offer_tests WHERE user_id = ?
            AND pool = ? AND campaign_id = ? ORDER BY revision DESC LIMIT 1', 'si', [$plan['pool'], $plan['campaign']])[0] ?? null;
        // Revision numbers belong to a pool and campaign, but one live
        // experiment can have only one owner across the account.
        $owner = $this->rows('SELECT approval FROM 202_offer_tests
            WHERE user_id = ? AND experiment = ? AND active = 1', 's', [$plan['experiment']]);
        $snapshot = $plan + ['prerequisites' => $local['prerequisites'], 'page' => $page, 'offer' => $local['offer'], 'url' => $local['url'],
            'revision' => (int) ($prev['revision'] ?? 0) + 1];
        return ['snapshot' => $snapshot, 'approval' => hash('sha256', json_encode(self::canonical($snapshot), JSON_THROW_ON_ERROR)),
            'publishable' => !$owner && empty($prev['active']) && $page['status'] === 'running'];
    }

    private function eligibility(array $plan, array $policy, int $customer, int $at, bool $assigned = false): array
    {
        // A purchase in the assignment second is an outcome, never prior
        // ownership. Pool history uses an inclusive upper time bound.
        $decisions = $this->pools->decisions(
            $this->userId, $customer, $policy, $at, $plan['pool'], beforeAssignment: $assigned
        );
        $decision = reset($decisions);
        if (($decision['offer']['campaign_id'] ?? null) !== $plan['campaign']) {
            return ['eligible' => false, 'reason' => 'The pool selected a different offer or none.', 'decision' => $decision];
        }
        $signals = (new OfferExperimentReport($this->conn, $this->userId))->signals($plan, $customer, $at, $assigned);
        return $signals + ['decision' => $decision];
    }

    public function preview(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['plan', 'customer_id'], 'an offer test preview');
        $plan = $payload['plan'] ?? null;
        self::check(is_array($plan), 'Supply a plan.');
        $local = $this->validateLocal($plan, false);
        $review = $this->review($plan, $local, $this->page($plan, $local['url']));
        if (array_key_exists('customer_id', $payload)) {
            self::check(is_int($payload['customer_id']) && $payload['customer_id'] > 0, 'Supply a customer ID.');
            try {
                $review['example'] = $this->eligibility($plan, $local['policy'], $payload['customer_id'], time());
            } catch (RecordNotFoundException $e) {
                throw new NotFoundException($e->getMessage());
            }
        }
        return ['data' => $review];
    }

    private function publishedPlan(string $approval, array $plan, bool $lock): ?array
    {
        try {
            $published = $this->test($approval, $lock);
        } catch (NotFoundException) {
            return null;
        }
        $original = array_intersect_key($published['snapshot'], array_flip(self::PLAN_FIELDS));
        if (self::canonical($original) !== self::canonical($plan)) {
            throw new ConflictException('Approval belongs to a different plan.');
        }
        return $published;
    }

    public function publish(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['plan', 'approval'], 'an offer test publication');
        $plan = $payload['plan'] ?? null;
        $approval = $payload['approval'] ?? null;
        self::check(is_array($plan) && is_string($approval) && preg_match('/^[a-f0-9]{64}$/D', $approval) === 1, 'Approve a preview first.');
        // A retry only reads an existing account-bound mapping. It must
        // still work after the paired page or the pool policy has changed.
        $existing = $this->publishedPlan($approval, $plan, false);
        if ($existing !== null) {
            return ['data' => $existing + ['unchanged' => true]];
        }
        $current = $this->validateLocal($plan, false);
        $page = $this->page($plan, $current['url']);
        try {
            return $this->conn->transaction(function () use ($plan, $page, $approval): array {
                $local = $this->validateLocal($plan, true);
                $published = $this->publishedPlan($approval, $plan, true);
                if ($published !== null) {
                    return ['data' => $published + ['unchanged' => true]];
                }
                $review = $this->review($plan, $local, $page);
                if (!$review['publishable'] || !hash_equals($review['approval'], $approval)) {
                    throw new ConflictException('Check goal prerequisites, start the reviewed Maxx version and pause any prior mapping, then preview again.');
                }
                $stmt = $this->conn->prepareWrite('INSERT INTO 202_offer_tests
                    (user_id, approval, pool, campaign_id, experiment, revision, active, snapshot, published_at)
                    VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)');
                $this->conn->bind($stmt, 'issisisi', [$this->userId, $approval, $plan['pool'], $plan['campaign'],
                    $plan['experiment'], $review['snapshot']['revision'], json_encode($review['snapshot'], JSON_THROW_ON_ERROR), time()]);
                $this->conn->executeUpdate($stmt);
                return ['data' => $this->test($approval)];
            });
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1062, 'Duplicate entry')) {
                throw new ConflictException('A different offer test owns the experiment or slot.');
            }
            throw $e;
        }
    }

    public function pause(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['approval'], 'a pause');
        $row = $this->test($payload['approval'] ?? null);
        $stmt = $this->conn->prepareWrite('UPDATE 202_offer_tests SET active = NULL, paused_at = ?
            WHERE user_id = ? AND approval = ? AND active = 1');
        $this->conn->bind($stmt, 'iis', [time(), $this->userId, $row['approval']]);
        $this->conn->executeUpdate($stmt);
        $activeOwner = $this->rows('SELECT approval FROM 202_offer_tests
            WHERE user_id = ? AND experiment = ? AND active = 1', 's', [$row['snapshot']['experiment']]);
        $action = $activeOwner
            ? 'Another active offer test uses this Maxx experiment. Leave page traffic unchanged.'
            : 'Pause page traffic with maxx experiment pause.';
        return ['data' => $this->test($row['approval']) + ['maxx_action' => $action]];
    }

    public function report(array $query): array
    {
        PayloadKeys::refuseUnknown($query, ['approval', 'decision', 'after', 'limit'], 'an offer report');
        $row = $this->test($query['approval'] ?? null);
        $decision = $query['decision'] ?? null;
        self::check($decision === null || (is_string($decision) && preg_match('/^[a-f0-9]{32}$/D', $decision) === 1),
            'Use the opaque decision ID returned on delivery.');
        $report = new OfferExperimentReport($this->conn, $this->userId);
        return ['data' => $row + $report->page($row, $decision, QueryInt::param($query, 'after', 0, 0, PHP_INT_MAX),
            QueryInt::param($query, 'limit', 50, 1, 100))];
    }


    private function receipt(mixed $token, array $plan): array
    {
        [$site, $key] = $this->pairing();
        self::check($site === $plan['site'] && $key !== null && is_string($token) && strlen($token) < 8192
            && preg_match('/^([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]{43})$/D', $token, $parts) === 1,
            'Use a signed assignment from the paired Maxx page.');
        $mac = hash_hmac('sha256', 'offer-assignment-v1.' . $parts[1], $key, true);
        self::check(hash_equals(rtrim(strtr(base64_encode($mac), '+/', '-_'), '='), $parts[2]), 'Invalid assignment signature.');
        $raw = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $a = json_decode((string) $raw, true, 12);
        self::check(is_array($a) && ($a['site'] ?? null) === $site && ($a['campaign'] ?? null) === $plan['campaign']
            && ($a['experiment'] ?? null) === $plan['experiment'] && ($a['version'] ?? null) === $plan['version']
            && is_string($a['aid'] ?? null) && $a['aid'] !== '' && is_int($a['at'] ?? null)
            && is_string($a['click'] ?? null) && preg_match('/^[1-9][0-9]{0,17}$/D', $a['click']) === 1
            && is_array($a['sections'] ?? null) && is_array($a['variants'] ?? null), 'Assignment does not match the plan.');
        $i = array_search($plan['section'], $a['sections'], true);
        self::check($i !== false && in_array($a['variants'][$i] ?? null, $plan['page']['variants'], true),
            'The assigned page was not approved.');
        return ['assignment' => hash('sha256', json_encode([$site, $a['experiment'], $a['aid']], JSON_THROW_ON_ERROR)),
            'variant' => $a['variants'][$i], 'click' => (int) $a['click'], 'at' => $a['at']];
    }

    public function shown(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['approval', 'customer_id', 'consent', 'receipt', 'rendered'], 'a shown offer');
        if (($payload['consent'] ?? false) !== true || !isset($payload['receipt']) || $payload['receipt'] === '') {
            return ['data' => ['attributed' => false, 'reason' => 'No consent or no verified Maxx assignment.']];
        }
        $id = $payload['customer_id'] ?? null;
        self::check(is_int($id) && $id > 0 && is_bool($payload['rendered'] ?? null), 'Provide the customer ID and page render result.');
        $test = $this->test($payload['approval'] ?? null);
        $plan = $test['snapshot'];
        $a = $this->receipt($payload['receipt'], $plan);
        $rec = new MysqlRecommendationRepository($this->conn);
        $send = function () use ($test, $rec, $plan, $a, $id, $payload): array {
            $approval = $test['approval'];
            $click = $a['click'];
            $campaign = $plan['campaign'];
            $now = time();
            $active = $this->test($approval, true)['active'];
            $owner = $this->rows('SELECT DISTINCT ct.customer_id, c.click_time FROM ' . \Prosper202\Click\LatestVisit::of((string) $click) . ' c
                JOIN 202_clicks_tracking ct ON ct.click_id = c.click_id
                WHERE c.user_id = ? AND c.aff_campaign_id = ?
                  AND c.click_filtered = 0', 'i', [$campaign]);
            if (count($owner) !== 1 || (int) $owner[0]['customer_id'] !== $id
                || ConsentRefusal::hasRefusalForDispatch($this->conn, $click)) {
                return ['data' => ['attributed' => false, 'reason' => 'No unique permitted visit for this customer.']];
            }
            $previous = $this->rows('SELECT decision, approval, assignment, variant, customer_id, click_id, campaign_id FROM 202_offer_decisions
                WHERE user_id = ? AND (assignment = ? OR (click_id = ? AND campaign_id = ?)
                    OR (customer_id = ? AND approval = ?)) FOR UPDATE', 'siiis', [$a['assignment'], $click, $campaign, $id, $approval]);
            // A CRM merge can bring multiple enrollments under one customer.
            // The assignment and visit remain unique across the account.
            foreach ($previous as $old) {
                if ($old['assignment'] === $a['assignment'] && $old['approval'] === $approval
                    && (int) $old['customer_id'] === $id && (int) $old['click_id'] === $click
                    && (int) $old['campaign_id'] === $campaign && $old['variant'] === $a['variant']) {
                    return ['data' => ['decision' => $old['decision'], 'variant' => $old['variant'], 'recorded' => false]];
                }
            }
            // Later visits cannot invalidate the original delivery. Only a
            // new enrollment needs a visit close to the signed assignment.
            if ((int) $owner[0]['click_time'] > $a['at'] + 60) {
                return ['data' => ['attributed' => false, 'reason' => 'No unique permitted visit for this customer.']];
            }
            if ($previous) {
                throw new ConflictException('Ambiguous assignment. The original decision is unchanged.');
            }
            if (!$active || $a['at'] < (int) $test['published_at'] || $a['at'] < $now - 900 || $a['at'] > $now + 60) {
                throw new ConflictException('Test paused or assignment outside the active period.');
            }
            if ($a['at'] > $now) {
                throw new ConflictException('Assignment has not started. Retry at ' . $a['at'] . ' (Unix time) with the same receipt.');
            }
            $input = array_intersect_key($plan, array_flip(self::PLAN_FIELDS));
            // Delivery already holds the pool's shared lock. Hold the
            // reviewed goal versions through the new assignment as well.
            $current = $this->validateLocal($input, false, true);
            if ($current['prerequisites'] !== ($plan['prerequisites'] ?? [])) {
                throw new ConflictException('A prerequisite changed. Review the mapping.');
            }
            if ($current['url'] !== $plan['url']) {
                throw new ConflictException('Campaign URL changed. Review the mapping.');
            }
            $shownAt = $a['at'];
            $eligibility = $this->eligibility($plan, $current['policy'], $id, $shownAt, true);
            if (!$eligibility['eligible']) {
                return ['data' => ['attributed' => false, 'reason' => $eligibility['reason']]];
            }
            $decision = bin2hex(random_bytes(16));
            $stmt = $this->conn->prepareWrite('INSERT INTO 202_offer_decisions
                (user_id, decision, approval, assignment, customer_id, click_id, campaign_id, variant, rendered, shown_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $this->conn->bind($stmt, 'isssiiisii', [$this->userId, $decision, $approval, $a['assignment'], $id, $click,
                $campaign, $a['variant'], (int) $payload['rendered'], $shownAt]);
            $this->conn->executeUpdate($stmt);
            // Keep only a count on the approval. Retention and erasure
            // may remove decisions, but must never make a partial cohort win.
            $count = $this->conn->prepareWrite('UPDATE 202_offer_tests SET recorded_count = recorded_count + 1
                WHERE user_id = ? AND approval = ?');
            $this->conn->bind($count, 'is', [$this->userId, $approval]);
            $this->conn->executeUpdate($count);
            $rec->recordImpression($this->userId, $id, $campaign, 'api', 'maxx', $shownAt, $plan['pool']);
            return ['data' => ['decision' => $decision, 'variant' => $a['variant'], 'recorded' => true]];
        };
        try {
            return ConsentRefusal::whileLocked($this->conn, $a['click'], fn() => $rec->deliver($this->userId, $id, $send));
        } catch (RecordNotFoundException $e) {
            throw new NotFoundException($e->getMessage());
        }
    }
}
