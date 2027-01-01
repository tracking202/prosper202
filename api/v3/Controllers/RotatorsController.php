<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ListQuery;
use Api\V3\Support\PageRows;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\SplitTestWinner;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\QueryInt;
use Prosper202\Database\Connection;
use Prosper202\Rotator\Criterion;
use Prosper202\Rotator\IpCriterion;
use Prosper202\Rotator\NeverMatches;
use Prosper202\Rotator\RuleOrder;
use Prosper202\Rotator\RuleSplitTime;

class RotatorsController
{
    use StatementHelpers;

    /**
     * The criterion values this request's write stored in another form than
     * sent (Criterion::rewritten()), each by its place in the answer.
     *
     * @var list<array{field: string, sent: string, stored: string}>
     */
    private array $rewritten = [];

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * A redirector as get() answers it, with `meta.warnings` when a rule of
     * it sends no visitor anywhere (NeverMatches).
     */
    public function read(int $id): array
    {
        $rotator = $this->get($id);

        return $rotator + $this->ruleMeta($rotator['data']['rules'], $this->account());
    }

    /**
     * What a write of rules has to say beside its data: `normalized`, the
     * values stored in another form than sent, and `warnings`, the rules
     * and criteria that match no visitor. Each names its place among
     * $rules, the redirector's rules in the order they are tried; [] when
     * there is nothing to say.
     *
     * A write reads $account before its transaction: a read that fails
     * after it would answer a 500 for rules already written.
     *
     * @param list<array<string, mixed>> $rules
     * @param array{ipqs_key: bool, privacy_all: bool, isp: bool} $account account()
     * @return array{meta?: array<string, list<array<string, string>>>}
     */
    private function ruleMeta(array $rules, array $account): array
    {
        $meta = [];
        if ($this->rewritten !== []) {
            $meta['normalized'] = $this->rewritten;
        }
        foreach (NeverMatches::rules($rules, $account) as $warning) {
            $meta['warnings'][] = [
                'field' => 'rules.' . $warning['rule'] . ($warning['criterion'] === null ? '' : '.criteria.' . $warning['criterion']),
                'message' => $warning['message'],
            ];
        }

        return $meta === [] ? [] : ['meta' => $meta];
    }

    /** @return array{ipqs_key: bool, privacy_all: bool, isp: bool} */
    private function account(): array
    {
        return NeverMatches::account(new \Prosper202\Database\Connection($this->db), $this->userId);
    }

    /** What a rotator list may be filtered by, as Controller::list() reads filters. */
    private const array LIST_FIELDS = [
        'id'               => ['type' => 'i'],
        'public_id'        => ['type' => 'i'],
        'name'             => ['type' => 's'],
        'default_url'      => ['type' => 's'],
        'default_campaign' => ['type' => 'i'],
        'default_lp'       => ['type' => 'i'],
        'auto_monetizer'   => ['type' => 's'],
    ];

    /** What `sort=` may name, each its own column. */
    private const array LIST_SORTS = ['id' => 'id', 'name' => 'name', 'public_id' => 'public_id'];

    public function list(array $params): array
    {
        $limit = QueryInt::param($params, 'limit', 50, 1, 500, 'rows per page');
        $offset = QueryInt::param($params, 'offset', 0, 0, PHP_INT_MAX, 'rows to skip');

        $where = ['user_id = ?'];
        $binds = [$this->userId];
        $types = 'i';
        foreach (ListQuery::filters($params, self::LIST_FIELDS) as $field => $values) {
            [$sql, $filterBinds, $filterTypes] = ListQuery::anyOf($field, $values, self::LIST_FIELDS[$field]['type']);
            $where[] = $sql;
            array_push($binds, ...$filterBinds);
            $types .= $filterTypes;
        }
        $search = ListQuery::searchPattern($params);
        if ($search !== null) {
            [$sql, $searchBinds, $searchTypes] = ListQuery::searchCondition(['name'], $search);
            $where[] = $sql;
            array_push($binds, ...$searchBinds);
            $types .= $searchTypes;
        }
        $orderBy = ListQuery::orderBy($params, self::LIST_SORTS, 'id') ?? 'id DESC';
        $whereClause = implode(' AND ', $where);

        $stmt = $this->prepare("SELECT COUNT(*) as total FROM 202_rotators WHERE $whereClause");
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Count query failed');
        $total = (int)$this->resultOf($stmt, 'Count query failed')->fetch_assoc()['total'];
        $stmt->close();

        $stmt = $this->prepare(
            'SELECT id, public_id, user_id, name, default_url, default_campaign, default_lp, auto_monetizer'
            . " FROM 202_rotators WHERE $whereClause ORDER BY $orderBy LIMIT ? OFFSET ?"
        );
        $this->bind($stmt, $types . 'ii', ...[...$binds, PageRows::fetchLimit($limit), $offset]);
        $this->execute($stmt, 'List query failed');
        $result = $this->resultOf($stmt, 'List query failed');
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        [$rows, $truncated] = PageRows::cut($rows, $limit);

        return ['data' => $rows, 'truncated' => $truncated, 'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset]];
    }

    public function get(int $id): array
    {
        $stmt = $this->prepare('SELECT id, public_id, user_id, name, default_url, default_campaign, default_lp, auto_monetizer FROM 202_rotators WHERE id = ? AND user_id = ? LIMIT 1');
        $this->bind($stmt, 'ii', $id, $this->userId);
        $this->execute($stmt, 'Query failed');
        $row = $this->resultOf($stmt, 'Query failed')->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new NotFoundException('Rotator not found');
        }

        // Batch-fetch rules, criteria, and redirects; the rules in the order
        // the redirects try them.
        $stmt = $this->prepare('SELECT ru.id, ru.rotator_id, ru.rule_name, ru.splittest, ru.status FROM 202_rotator_rules AS ru'
            . ' WHERE ru.rotator_id = ? ' . RuleOrder::orderBy('ru'));
        $this->bind($stmt, 'i', $id);
        $this->execute($stmt, 'Query failed');
        $rules = [];
        $ruleIds = [];
        $result = $this->resultOf($stmt, 'Query failed');
        while ($r = $result->fetch_assoc()) {
            $r['criteria'] = [];
            $r['redirects'] = [];
            $rules[$r['id']] = $r;
            $ruleIds[] = $r['id'];
        }
        $stmt->close();

        if (!empty($ruleIds)) {
            $placeholders = implode(',', array_fill(0, count($ruleIds), '?'));
            $types = str_repeat('i', count($ruleIds));

            $cStmt = $this->prepare("SELECT id, rotator_id, rule_id, type, statement, value FROM 202_rotator_rules_criteria WHERE rule_id IN ($placeholders) ORDER BY id");
            $this->bind($cStmt, $types, ...$ruleIds);
            $this->execute($cStmt, 'Query failed');
            $cr = $this->resultOf($cStmt, 'Query failed');
            while ($c = $cr->fetch_assoc()) {
                $rules[$c['rule_id']]['criteria'][] = $c;
            }
            $cStmt->close();

            $rStmt = $this->prepare("SELECT id, rule_id, redirect_url, redirect_campaign, redirect_lp, auto_monetizer, weight, name FROM 202_rotator_rules_redirects WHERE rule_id IN ($placeholders) ORDER BY id");
            $this->bind($rStmt, $types, ...$ruleIds);
            $this->execute($rStmt, 'Query failed');
            $rr = $this->resultOf($rStmt, 'Query failed');
            while ($rd = $rr->fetch_assoc()) {
                $rules[$rd['rule_id']]['redirects'][] = $rd;
            }
            $rStmt->close();
        }

        $row['rules'] = array_values($rules);
        return ['data' => $row];
    }

    /**
     * Pick an unused public_id. 202_rotators has no UNIQUE key on the column,
     * so this is best-effort: it removes deliberate collisions and makes random
     * ones vanishingly unlikely.
     */
    private function publicIdIsFree(int $candidate): bool
    {
        $stmt = $this->prepare('SELECT id FROM 202_rotators WHERE public_id = ? LIMIT 1');
        $this->bind($stmt, 'i', $candidate);
        $this->execute($stmt, 'Public id lookup failed');
        $taken = $this->resultOf($stmt, 'Public id lookup failed')->fetch_assoc();
        $stmt->close();

        return $taken === null || $taken === false;
    }

    private function generatePublicId(): int
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = random_int(100_000, 9_999_999);
            if ($this->publicIdIsFree($candidate)) {
                return $candidate;
            }
        }

        throw new DatabaseException('Unable to allocate a unique rotator public id');
    }

    /**
     * The keys a rotator is written with. public_id is honoured on create
     * when free (see create()), and fixed after.
     */
    private const ROTATOR_FIELDS = ['name', 'default_url', 'default_campaign', 'default_lp'];

    /**
     * What GET answers that no write here sets: rules are written through
     * /rotators/{id}/rules, the auto-monetizer by the Setup page. Accepted
     * on an update only with the values the rotator holds, so a GET body can
     * be sent back; refused on a create.
     */
    private const READ_ONLY = ['id', 'user_id', 'auto_monetizer', 'rules'];

    /** A rule's keys, on create and update alike. */
    private const RULE_FIELDS = ['rule_name', 'splittest', 'status', 'criteria', 'redirects'];

    /**
     * What GET answers for a rule, and for each of its criteria and
     * redirects, that no write sets. As for every resource, a body read with
     * GET can be sent back whole: on an update each is accepted only with
     * the value the rule holds, and refused with any other; on a create,
     * each is refused. A criterion's or redirect's `id` must be one of this
     * rule's own: an entry sent with one is that entry, updated in place.
     */
    private const RULE_READ_ONLY = ['id', 'rotator_id'];
    private const CRITERION_FIELDS = ['type', 'statement', 'value'];
    private const CRITERION_READ_ONLY = ['id', 'rotator_id', 'rule_id'];
    private const REDIRECT_FIELDS = ['redirect_url', 'redirect_campaign', 'redirect_lp', 'weight', 'name'];
    private const REDIRECT_READ_ONLY = ['id', 'rule_id', 'auto_monetizer'];

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $current the rotator an update changes
     * @param list<string> $readOnly
     */
    private static function refuseChangedReadOnly(array $payload, ?array $current, array $readOnly): void
    {
        $errors = \Api\V3\Support\PayloadKeys::changedReadOnly($payload, $readOnly, $current);
        if ($errors !== []) {
            throw new ValidationException('Read-only field', $errors);
        }
    }

    /**
     * A new redirector. With `rules` (a set, as PUT /rotators/{id}/rules
     * takes it, each rule without an id) the redirector and its rules are
     * written in one transaction: a rule refused leaves no redirector.
     */
    public function create(array $payload): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, [...self::ROTATOR_FIELDS, 'public_id', ...self::READ_ONLY], 'a redirector');
        if (!array_key_exists('rules', $payload)) {
            $id = $this->insertRotator($payload);
        } else {
            $sent = $this->sentRules(null, $payload, true);
            $fields = $payload;
            unset($fields['rules']);
            $id = $this->transaction(function () use ($fields, $sent): int {
                $id = $this->insertRotator($fields);
                // The row was just written for this account; the lock is the
                // owner check every write of rules runs after.
                $this->lockRotator($id);
                $plan = $this->planRuleSet($id, $sent, static function (): void {
                });
                $this->markSplitSet($id, ...$this->writeRuleSet($id, $plan));

                return $id;
            });
        }

        // The rotator row exists; only the read-back can still fail.
        try {
            return $this->get($id);
        } catch (\Throwable $e) {
            throw new WriteCommittedException('rotator', $e);
        }
    }

    /** @param array<string, mixed> $payload */
    private function insertRotator(array $payload): int
    {
        self::refuseChangedReadOnly($payload, null, self::READ_ONLY);
        $name = self::ruleOrRotatorName($payload, 'name', true);
        $default = $this->destination($payload, self::DEFAULT_KEYS, false);
        // public_id is the handle offrtr.php/rtr.php resolve for ANY visitor with
        // no user scoping, and 202_rotators has no unique key on it — so a
        // caller-chosen value that is ALREADY TAKEN would route another user's
        // clicks to this rotator (the lookup is then memcached). An integrity
        // bug within the install, not cross-install.
        //
        // The danger is collision, not caller choice, so honour a supplied
        // public_id when it is free and fall back to a generated one otherwise.
        // Rejecting it outright broke `p202 sync`: rotators are matched between
        // installs by public_id, so a server-assigned value meant the target
        // never matched the source — every run re-created every rotator, and
        // remapping trackers' rotator_id failed outright with "unresolvable
        // target foreign key".
        $publicId = 0;
        if (isset($payload['public_id']) && $payload['public_id'] !== '') {
            // A value that is not one is refused; a taken one is replaced.
            $requested = QueryInt::param($payload, 'public_id', 0, 1, 2147483647, "the rotator's public id; leave it out and one is chosen");
            if ($this->publicIdIsFree($requested)) {
                $publicId = $requested;
            }
        }
        if ($publicId === 0) {
            $publicId = $this->generatePublicId();
        }

        $stmt = $this->prepare('INSERT INTO 202_rotators (public_id, user_id, name, default_url, default_campaign, default_lp) VALUES (?, ?, ?, ?, ?, ?)');
        $this->bind($stmt, 'iissii', $publicId, $this->userId, $name, $default['url'], $default['campaign'], $default['lp']);
        $this->execute($stmt, 'Create failed');
        $id = (int) $stmt->insert_id;
        $stmt->close();

        return $id;
    }

    public function update(int $id, array $payload): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, [...self::ROTATOR_FIELDS, 'public_id', ...self::READ_ONLY], 'a redirector');
        // public_id is what the redirects resolve: it was ignored here, so a
        // caller who sent a new one believed the links had moved.
        $current = (array) $this->get($id)['data'];
        $planned = $this->plannedFields($payload, $current);
        if ($planned['values'] === []) {
            if (array_intersect_key($payload, array_flip(self::DEFAULT_KEYS)) !== []) {
                return $this->get($id); // the default restated, nothing else named
            }
            throw new ValidationException('No fields to update');
        }
        $this->writeFields($id, $planned);

        return $this->get($id);
    }

    /**
     * What create() ($id null) or update() would store, nothing written. A
     * public id that is taken is not in it: another is made at the write. Nor
     * is what an update empties unasked (StagedChangeReview::cleared()).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function planned(array $payload, ?int $id = null): array
    {
        PayloadKeys::refuseUnknown($payload, [...self::ROTATOR_FIELDS, 'public_id', ...self::READ_ONLY], 'a redirector');
        if ($id !== null) {
            return array_intersect_key($this->plannedFields($payload, (array) $this->get($id)['data'])['values'], $payload);
        }
        self::refuseChangedReadOnly(array_diff_key($payload, ['rules' => 0]), null, self::READ_ONLY);
        $default = $this->destination($payload, self::DEFAULT_KEYS, false);
        $planned = ['name' => self::ruleOrRotatorName($payload, 'name', true), 'default_url' => $default['url'],
            'default_campaign' => $default['campaign'], 'default_lp' => $default['lp']];
        if (isset($payload['public_id']) && $payload['public_id'] !== '') {
            $asked = QueryInt::param($payload, 'public_id', 0, 1, 2147483647, "the rotator's public id; leave it out and one is chosen");
            $planned += $this->publicIdIsFree($asked) ? ['public_id' => $asked] : [];
        }
        if (array_key_exists('rules', $payload)) {
            $rules = [];
            foreach ($this->sentRules(null, $payload, true) as $i => $rule) {
                $rules[] = $this->planRule(0, $rule, null, $i + 1);
            }
            $planned['rules'] = self::withoutMadeIds(self::plannedRules(0, $rules));
        }

        return $planned;
    }

    /**
     * What createRule() ($ruleId null) or updateRule() would leave the rule as, nothing written.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function plannedRule(int $rotatorId, ?int $ruleId, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [...self::RULE_FIELDS, ...self::RULE_READ_ONLY], 'a redirector rule');
        $held = null;
        foreach ($this->get($rotatorId)['data']['rules'] as $index => $rule) {
            if ((int) $rule['id'] === $ruleId) {
                $held = $rule + ['position' => $index + 1];
            }
        }
        if ($ruleId !== null && $held === null) {
            throw new NotFoundException('Rule not found for rotator');
        }
        self::refuseChangedReadOnly($payload, $held, self::RULE_READ_ONLY);
        $planned = $this->planRule($rotatorId, $payload, $held, (int) ($held['position'] ?? 1), $held === null);
        $rule = self::withoutMadeIds(self::plannedRules($rotatorId, [$planned]))[0];
        unset($rule['id'], $rule['rotator_id']);

        return $rule;
    }

    /**
     * What setRules() would store, from its dry run's answer.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function plannedRuleSet(array $data): array
    {
        $planned = ['rules' => self::withoutMadeIds($data['rules'])];

        return $planned + array_intersect_key($data['rotator'] ?? [], array_flip(['name', 'auto_monetizer', ...array_values(self::DEFAULT_KEYS)]));
    }

    /**
     * Planned rules without the ids their new parts have yet to be given.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<array<string, mixed>>
     */
    private static function withoutMadeIds(array $rules): array
    {
        $made = static fn (mixed $value, string $key): bool => ($value !== null && $value !== 0) || !in_array($key, ['id', 'rule_id', 'rotator_id'], true);
        foreach ($rules as $i => $rule) {
            foreach (['criteria', 'redirects'] as $list) {
                $rule[$list] = array_map(static fn (array $entry): array => array_filter($entry, $made, ARRAY_FILTER_USE_BOTH), $rule[$list]);
            }
            $rules[$i] = array_filter($rule, $made, ARRAY_FILTER_USE_BOTH);
        }

        return $rules;
    }

    /**
     * What an update's body changes on the redirector $current holds (as
     * get() answers it), checked: its read-only keys held to $current's
     * values, a name, a default (plannedDefault()). `values` holds the
     * columns it writes, empty when it writes none.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $current
     * @return array{values: array<string, mixed>}
     */
    private function plannedFields(array $payload, array $current): array
    {
        self::refuseChangedReadOnly($payload, $current, [...self::READ_ONLY, 'public_id']);
        $values = [];
        if (array_key_exists('name', $payload)) {
            $values['name'] = self::ruleOrRotatorName($payload, 'name', true);
        }
        $default = $this->plannedDefault($payload, $current);
        if ($default !== null) {
            $values += ['default_url' => $default['url'], 'default_campaign' => $default['campaign'],
                'default_lp' => $default['lp'], 'auto_monetizer' => null];
        }

        return ['values' => $values];
    }

    /** @param array{values: array<string, mixed>} $planned plannedFields()'s */
    private function writeFields(int $id, array $planned): void
    {
        $values = $planned['values'];
        if ($values === []) {
            return;
        }
        $sets = [];
        $binds = [];
        $types = '';
        if (array_key_exists('name', $values)) {
            $sets[] = 'name = ?';
            $binds[] = $values['name'];
            $types .= 's';
        }
        if (array_key_exists('default_url', $values)) {
            $sets[] = 'default_url = ?, default_campaign = ?, default_lp = ?, auto_monetizer = NULL';
            array_push($binds, $values['default_url'], $values['default_campaign'], $values['default_lp']);
            $types .= 'sii';
        }
        array_push($binds, $id, $this->userId);
        $types .= 'ii';

        $stmt = $this->prepare('UPDATE 202_rotators SET ' . implode(', ', $sets) . ' WHERE id = ? AND user_id = ?');
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Update failed');
        $stmt->close();
    }

    /**
     * The default a payload names, checked, or null when it names none or
     * restates the one $current (the rotator as get() answers it) holds.
     *
     * The default is one destination, as Setup > Redirectors sets it:
     * naming any part of it replaces the whole default and clears the
     * rest, the auto-monetizer included. Setting only default_url left a
     * default campaign in place, and rtr.php, which prefers the campaign,
     * went on sending clicks there.
     *
     * A body that restates the default the rotator holds -- a GET body
     * sent back with a new name -- changes nothing. It rewrote the
     * default, so a rotator whose default is the auto-monetizer (which
     * GET shows as auto_monetizer, every default_* null) lost it on a
     * rename, answered 200 (measured), and one whose default campaign was
     * deleted since could not be renamed at all.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $current
     * @return array{url: ?string, campaign: ?int, lp: ?int}|null
     */
    private function plannedDefault(array $payload, array $current): ?array
    {
        $namesDefault = array_intersect_key($payload, array_flip(self::DEFAULT_KEYS)) !== [];
        $heldDefault = ['url' => $current['default_url'] ?? null, 'campaign' => $current['default_campaign'] ?? null, 'lp' => $current['default_lp'] ?? null];
        if (!$namesDefault || self::restates($payload, self::DEFAULT_KEYS, $heldDefault)) {
            return null;
        }

        return $this->destination($payload, self::DEFAULT_KEYS, false, '', $heldDefault);
    }

    /**
     * Whether every part of a destination the payload names is the part the
     * record holds, "none" (null, '', 0, '0') matching "none".
     *
     * @param array<string, mixed> $payload
     * @param array{url: string, campaign: string, lp: string} $keys
     * @param array{url: mixed, campaign: mixed, lp: mixed} $held
     */
    private static function restates(array $payload, array $keys, array $held): bool
    {
        $none = static fn (mixed $v): mixed => ($v === null || $v === '' || $v === 0 || $v === '0') ? null : $v;
        foreach ($keys as $kind => $key) {
            if (array_key_exists($key, $payload) && !PayloadKeys::same($none($payload[$key]), $none($held[$kind]))) {
                return false;
            }
        }

        return true;
    }

    /** The payload keys of a rotator's default, in the order destination() reads them. */
    private const DEFAULT_KEYS = ['url' => 'default_url', 'campaign' => 'default_campaign', 'lp' => 'default_lp'];

    /** The payload keys of a rule redirect. */
    private const REDIRECT_KEYS = ['url' => 'redirect_url', 'campaign' => 'redirect_campaign', 'lp' => 'redirect_lp'];

    /** The criteria rtr.php and offrtr.php evaluate (CriterionMatcher::TYPES); any other type never matches. */
    private const CRITERIA_TYPES = [
        'country', 'region', 'eu', 'city', 'isp', 'fraud', 'ip', 'iprange', 'browser', 'platform', 'device', 'visitor',
        'c1', 'c2', 'c3', 'c4', 't202kw', 'referer', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
    ];

    /**
     * One destination — a rotator's default or a rule redirect — read from
     * the raw request (CLAUDE.md #18), as Setup > Redirectors takes it: a URL,
     * one of the caller's live campaigns, or one of the caller's live landing
     * pages (the page's own ownership check), and at most one of them.
     *
     * The parts not chosen are NULL. The API stored 0 and '' there, and the
     * redirects tell a destination's kind by `redirect_campaign != null`:
     * '0' != null is true, so a URL redirect read as a campaign with no
     * campaign and the click was sent to an empty Location.
     *
     * Empty (null, '', 0, '0') means "not this kind".
     *
     * A part the record already holds ($held) is taken as it is, unchecked,
     * as the base Controller's assertLinksOwned() takes an unchanged link: a
     * campaign deleted since it was chosen must not make the rest of the
     * record unwritable.
     *
     * @param array<string, mixed> $raw
     * @param array{url: string, campaign: string, lp: string} $keys
     * @param array<string, mixed> $held the parts the record holds, by kind
     * @return array{url: ?string, campaign: ?int, lp: ?int}
     */
    private function destination(array $raw, array $keys, bool $required, string $where = '', array $held = []): array
    {
        $out = ['url' => null, 'campaign' => null, 'lp' => null];
        $errors = [];
        foreach ($keys as $kind => $key) {
            $value = $raw[$key] ?? null;
            if ($value === null || $value === '' || $value === 0 || $value === '0') {
                continue;
            }
            $field = $where . $key;
            if (isset($held[$kind]) && PayloadKeys::same($value, $held[$kind])) {
                $out[$kind] = $kind === 'url' ? (string) $value : (int) $value;
                continue;
            }
            if ($kind === 'url') {
                $url = is_string($value) ? trim($value) : '';
                $parts = $url !== '' ? parse_url($url) : false;
                if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) || ($parts['host'] ?? '') === '' || strlen($url) > 2048) {
                    $errors[$field] = 'Must be an http:// or https:// URL of at most 2048 characters';
                    continue;
                }
                $out['url'] = $url;
                continue;
            }
            $text = is_int($value) ? (string)$value : (is_string($value) ? $value : '');
            $table = $kind === 'campaign'
                ? 'SELECT 1 FROM 202_aff_campaigns WHERE aff_campaign_id = ? AND user_id = ? AND COALESCE(aff_campaign_deleted, 0) = 0 LIMIT 1'
                : 'SELECT 1 FROM 202_landing_pages WHERE landing_page_id = ? AND user_id = ? AND COALESCE(landing_page_deleted, 0) = 0 LIMIT 1';
            $list = $kind === 'campaign' ? '`p202 campaign list`' : '`p202 landing-page list`';
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $text) !== 1 || (int)$text > 2147483647 || !$this->exists($table, (int)$text)) {
                $errors[$field] = 'Must be the id of one of your ' . ($kind === 'campaign' ? 'campaigns' : 'landing pages') . " ($list)";
                continue;
            }
            $out[$kind] = (int)$text;
        }
        if ($errors !== []) {
            throw new ValidationException('Invalid destination', $errors);
        }
        $chosen = count(array_filter($out, static fn ($v): bool => $v !== null));
        if ($chosen > 1) {
            throw new ValidationException('A destination is one URL, campaign or landing page', [
                $where . $keys['url'] => 'Send one of ' . implode(', ', $keys) . '; this names ' . $chosen,
            ]);
        }
        if ($required && $chosen === 0) {
            throw new ValidationException('A redirect needs a destination', [
                rtrim($where, '.') ?: $keys['url'] => 'Send one of ' . implode(', ', $keys),
            ]);
        }

        return $out;
    }

    private function exists(string $sql, int $id): bool
    {
        $stmt = $this->prepare($sql);
        $this->bind($stmt, 'ii', $id, $this->userId);
        $this->execute($stmt, 'Ownership lookup failed');
        $result = $stmt->get_result();
        if ($result === false) {
            // "Not found" would refuse a valid id for a database failure.
            $stmt->close();
            throw new DatabaseException('Ownership lookup failed');
        }
        $found = $result->fetch_row() !== null;
        $stmt->close();

        return $found;
    }

    /** @param array<string, mixed> $payload */
    private static function ruleOrRotatorName(array $payload, string $key, bool $required): string
    {
        $value = $payload[$key] ?? '';
        $name = is_string($value) || is_int($value) ? trim((string)$value) : null;
        if ($name === null || ($required && $name === '') || mb_strlen($name) > 255) {
            throw new ValidationException("Invalid $key", [$key => 'Must be text of 1 to 255 characters']);
        }

        return $name;
    }

    /**
     * A 0/1 switch (splittest, status), read raw: '1.5' is not 1.
     *
     * @param array<string, mixed> $payload
     */
    private static function flag(array $payload, string $key, int $default): int
    {
        $value = $payload[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        if (!in_array($value, [0, 1, '0', '1'], true)) {
            throw new ValidationException("Invalid $key", [$key => 'Must be 0 or 1']);
        }

        return (int)$value;
    }

    /**
     * The keys of each criterion and redirect, refused by name (field key
     * `redirects.0.weigth`, the form ruleParts() names an entry's fields
     * in). Only the top-level body was checked, so a typo inside an entry
     * was dropped and the rule written without it: `"weigth": 40` stored the
     * default weight of 100 and answered 200 (CLAUDE.md #4). Every entry's
     * keys are checked before any entry is read, and all refusals are
     * reported together.
     *
     * The read-only keys GET answers are held to the rule's own values
     * ($current: the rule as get() answers it; null on a create, where each
     * is refused). An entry whose shape is wrong (not a list, not an object)
     * is left to ruleParts(), which refuses it. An entry's `id` names one
     * entry: listed twice, the second write of it would replace the first in
     * silence. planRule() reports these with the rule's other problems.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $current
     * @return array<string, string>
     */
    private static function nestedKeyErrors(array $payload, ?array $current): array
    {
        $lists = [
            'criteria' => [self::CRITERION_FIELDS, self::CRITERION_READ_ONLY, 'a rule criterion'],
            'redirects' => [self::REDIRECT_FIELDS, self::REDIRECT_READ_ONLY, 'a rule redirect'],
        ];
        $errors = [];
        foreach ($lists as $list => [$fields, $readOnly, $what]) {
            $entries = $payload[$list] ?? null;
            if (!is_array($entries) || !array_is_list($entries)) {
                continue;
            }
            $held = [];
            foreach ((array) ($current[$list] ?? []) as $entry) {
                if (is_array($entry) && isset($entry['id'])) {
                    $held[(string) $entry['id']] = $entry;
                }
            }
            $named = [];
            foreach ($entries as $i => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $at = "$list.$i.";
                $writable = array_diff_key($entry, array_flip($readOnly));
                foreach (PayloadKeys::unknown($writable, $fields, $what) as $key => $message) {
                    $errors[$at . $key] = $message;
                }
                foreach ($readOnly as $key) {
                    if (!array_key_exists($key, $entry)) {
                        continue;
                    }
                    if ($current === null) {
                        $errors[$at . $key] = 'is set by the server: omit it when creating';
                        continue;
                    }
                    if (!self::holds($key, $entry, $current, $held)) {
                        $which = $key === 'id' ? "as the id of one of this rule's $list" : 'with the value the rule holds';
                        $errors[$at . $key] = "is read-only: send it only $which (as GET returns it), or omit it";
                    }
                }
                $heldId = self::heldEntry($entry, $held)['id'] ?? null;
                if ($heldId !== null) {
                    $first = $named[(string) $heldId] ?? null;
                    if ($first !== null) {
                        $errors[$at . 'id'] = "names the entry $list.$first names: list each once";
                    }
                    $named[(string) $heldId] ??= $i;
                }
            }
        }

        return $errors;
    }

    /**
     * Whether an entry's read-only $key holds what the rule holds: `id` one
     * of the rule's own entries, `rotator_id`/`rule_id` the rule's, and a
     * redirect's `auto_monetizer` what the redirect with that id holds (null
     * for a redirect with no id: one the API writes is never the monetizer).
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $rule
     * @param array<string, array<string, mixed>> $held the rule's entries by id
     */
    private static function holds(string $key, array $entry, array $rule, array $held): bool
    {
        $value = $entry[$key];
        return match ($key) {
            'id' => self::heldEntry($entry, $held) !== null,
            'rotator_id' => PayloadKeys::same($value, $rule['rotator_id'] ?? null),
            'rule_id' => PayloadKeys::same($value, $rule['id'] ?? null),
            'auto_monetizer' => PayloadKeys::same($value, self::heldEntry($entry, $held)['auto_monetizer'] ?? null),
            default => false,
        };
    }

    /**
     * The rule's own entry an entry names by `id`, or null.
     *
     * @param array<string, mixed> $entry
     * @param array<string, array<string, mixed>> $held
     * @return array<string, mixed>|null
     */
    private static function heldEntry(array $entry, array $held): ?array
    {
        $id = $entry['id'] ?? null;
        if (!is_scalar($id)) {
            return null;
        }
        foreach ($held as $heldId => $heldEntry) {
            if (PayloadKeys::same($id, (string) $heldId)) {
                return $heldEntry;
            }
        }

        return null;
    }

    /**
     * A rule's criteria and redirects, checked whole before anything is
     * written. Each entry must be an object: an update that skipped a
     * malformed entry wrote the rest and said nothing (CLAUDE.md #4).
     *
     * A criterion's values are stored as Criterion::stored() writes them,
     * as Setup › Redirectors stores them: split on commas, each trimmed,
     * the empty ones dropped, every visitor as `ALL` in whatever case it
     * was sent, a country as Name(CC) and a device in lower case (what
     * that changed is answered in `meta.normalized`). The redirects compared each value whole, so
     * `United States(US), Canada(CA)` stored as sent never matched Canada.
     *
     * A redirect read with GET from one the Setup page made the
     * auto-monetizer carries `auto_monetizer` (nestedKeyErrors() holds it
     * to that redirect's own value) and no destination; sent back, it is
     * kept as the auto-monetizer rather than refused for wanting one. A
     * redirect sent with the id of one of $rule's keeps the weight and the
     * name it holds when they are sent as held, as destination() keeps a
     * held destination: the page stores weights above 100, and names that
     * repeat a URL.
     *
     * Each entry carries the id of the entry of $rule it names, or null.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $rule the rule an update changes, as get() answers it
     * @return array{criteria: ?list<array{id: ?int, type: string, statement: string, value: string}>, redirects: ?list<array{id: ?int, url: ?string, campaign: ?int, lp: ?int, monetizer: ?string, weight: string, name: string}>}
     */
    private function ruleParts(array $payload, ?array $rule = null): array
    {
        $heldCriteria = [];
        foreach ((array) ($rule['criteria'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['id'])) {
                $heldCriteria[(string) $entry['id']] = $entry;
            }
        }
        $heldRedirects = [];
        foreach ((array) ($rule['redirects'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['id'])) {
                $heldRedirects[(string) $entry['id']] = $entry;
            }
        }
        // Every entry's problems, each field's, before any is refused.
        $errors = [];
        $messages = [];
        $refuse = static function (string $message, array $fields) use (&$errors, &$messages): void {
            $messages[] = $message;
            $errors += $fields;
        };
        $out = ['criteria' => null, 'redirects' => null];
        if (array_key_exists('criteria', $payload) && $payload['criteria'] !== null) {
            if (!is_array($payload['criteria']) || !array_is_list($payload['criteria'])) {
                $refuse('criteria must be an array', ['criteria' => 'Expected an array of objects']);
            } else {
                $out['criteria'] = [];
                foreach ($payload['criteria'] as $i => $c) {
                    $at = "criteria.$i";
                    if (!is_array($c)) {
                        $refuse('Each criterion must be an object', [$at => 'Expected {"type", "statement", "value"}']);
                        continue;
                    }
                    $before = count($errors);
                    $criterion = self::criterion($c, $at, $refuse);
                    if ($criterion !== null && count($errors) === $before) {
                        foreach (Criterion::rewritten($criterion['type'], (string) $c['value']) as [$typed, $stored]) {
                            $this->rewritten[] = ['field' => "$at.value", 'sent' => $typed, 'stored' => $stored];
                        }
                        $heldCriterion = self::heldEntry($c, $heldCriteria);
                        $out['criteria'][] = ['id' => $heldCriterion === null ? null : (int) $heldCriterion['id']] + $criterion;
                    }
                }
            }
        }
        if (array_key_exists('redirects', $payload) && $payload['redirects'] !== null) {
            if (!is_array($payload['redirects']) || !array_is_list($payload['redirects'])) {
                $refuse('redirects must be an array', ['redirects' => 'Expected an array of objects']);
            } else {
                $out['redirects'] = [];
                foreach ($payload['redirects'] as $i => $r) {
                    $at = "redirects.$i";
                    if (!is_array($r)) {
                        $refuse('Each redirect must be an object', [$at => 'Expected {"redirect_url"|"redirect_campaign"|"redirect_lp", "weight", "name"}']);
                        continue;
                    }
                    $before = count($errors);
                    $heldEntry = self::heldEntry($r, $heldRedirects);
                    $redirect = $this->redirect($r, $at, $heldEntry, $refuse);
                    if ($redirect !== null && count($errors) === $before) {
                        $out['redirects'][] = ['id' => $heldEntry === null ? null : (int) $heldEntry['id']] + $redirect;
                    }
                }
            }
        }
        if ($errors !== []) {
            if (count($messages) === 1) {
                throw new ValidationException($messages[0], $errors);
            }
            PayloadKeys::refuse($errors);
        }

        return $out;
    }

    /**
     * One criterion of a rule, its problems handed to $refuse field by field
     * (null when its type or values cannot be read).
     *
     * @param array<string, mixed> $c
     * @param callable(string, array<string, string>): void $refuse
     * @return array{type: string, statement: string, value: string}|null
     */
    private static function criterion(array $c, string $at, callable $refuse): ?array
    {
        $type = $c['type'] ?? null;
        $statement = $c['statement'] ?? 'is';
        $value = $c['value'] ?? null;
        $typed = is_string($type) && in_array($type, self::CRITERIA_TYPES, true);
        if (!$typed) {
            $refuse('Unknown criterion type', ["$at.type" => 'One of ' . implode(', ', self::CRITERIA_TYPES) . '; the redirects ignore any other, so the rule would never match']);
        }
        $stated = is_string($statement) && in_array($statement, ['is', 'is_not'], true);
        if (!$stated) {
            $refuse('Unknown criterion statement', ["$at.statement" => 'is or is_not']);
        }
        $values = (is_string($value) || is_int($value)) ? Criterion::values(Criterion::normalize((string) $value)) : [];
        if ($values === []) {
            $refuse('A criterion needs a value', ["$at.value" => 'Comma-separated values, e.g. "United States(US)" or "US" for a country, or ALL for every visitor']);
            return null;
        }
        if (!$typed) {
            return null;
        }
        // ALL matches every visitor whatever the type, so the type's own form
        // is not asked of a value holding it: an IP criterion of ALL, which
        // the redirects read as every visitor, was refused as no address.
        if (Criterion::matchesEveryone($values)) {
            return $stated ? ['type' => $type, 'statement' => $statement, 'value' => implode(',', $values)] : null;
        }
        $value = implode(',', $values);
        // An IP criterion is a list of single addresses, stored in canonical
        // form; one that is not an address (a typo, a range) would never
        // match, so it is refused by name.
        if ($type === 'ip') {
            $refused = IpCriterion::refusal($value);
            if ($refused !== null) {
                $refuse('An IP criterion lists single addresses', ["$at.value" => $refused]);
                return null;
            }
            $value = IpCriterion::normalize($value)['value'];
        } elseif (($refused = Criterion::refusal($type, $value)) !== null) {
            // An IP range or a fixed set's value that would never match.
            $refuse('A ' . $type . ' criterion cannot hold this value', ["$at.value" => $refused]);
            return null;
        }

        // A country typed as a code or a name is stored as Name(CC), a
        // device in lower case: the forms the redirects have always matched.
        return $stated ? ['type' => $type, 'statement' => $statement, 'value' => Criterion::stored($type, $value)] : null;
    }

    /**
     * One redirect of a rule, its problems handed to $refuse field by field
     * (null when its destination cannot be read). $heldEntry is the
     * rule's own redirect it names by id, or null.
     *
     * @param array<string, mixed> $r
     * @param array<string, mixed>|null $heldEntry
     * @param callable(string, array<string, string>): void $refuse
     * @return array{url: ?string, campaign: ?int, lp: ?int, monetizer: ?string, weight: string, name: string}|null
     */
    private function redirect(array $r, string $at, ?array $heldEntry, callable $refuse): ?array
    {
        $destination = null;
        $monetizer = $r['auto_monetizer'] ?? null;
        try {
            if ($monetizer !== null) {
                $parts = $this->destination($r, self::REDIRECT_KEYS, false, "$at.");
                if (array_filter($parts, static fn ($v): bool => $v !== null) !== []) {
                    $refuse('A redirect is the auto-monetizer or a destination', [
                        "$at.auto_monetizer" => 'This redirect is the auto-monetizer (set on Setup > Redirectors): '
                            . 'send it without a destination to keep it, or without auto_monetizer to give it one',
                    ]);
                } else {
                    $destination = $parts + ['monetizer' => (string) $monetizer];
                }
            } else {
                // A redirect sent back as GET showed it keeps what it holds, a
                // campaign deleted since included.
                $held = $heldEntry === null ? [] : [
                    'url' => $heldEntry['redirect_url'] ?? null,
                    'campaign' => $heldEntry['redirect_campaign'] ?? null,
                    'lp' => $heldEntry['redirect_lp'] ?? null,
                ];
                $destination = $this->destination($r, self::REDIRECT_KEYS, true, "$at.", $held) + ['monetizer' => null];
            }
        } catch (ValidationException $e) {
            $refuse($e->getMessage(), $e->getFieldErrors() === [] ? [$at => $e->getMessage()] : $e->getFieldErrors());
        }
        $weight = $r['weight'] ?? 100;
        $heldWeight = $heldEntry['weight'] ?? null;
        if ($heldWeight !== null && PayloadKeys::same($weight, $heldWeight)) {
            $weight = (string) $heldWeight;
        } elseif ((!is_int($weight) && !is_string($weight)) || preg_match('/^(?:100|[1-9]?[0-9])$/D', (string)$weight) !== 1) {
            $refuse('Invalid weight', ["$at.weight" => 'A whole number from 0 to 100']);
        }
        $name = $r['name'] ?? '';
        $heldName = $heldEntry['name'] ?? null;
        if ($heldName !== null && PayloadKeys::same($name, $heldName)) {
            $name = (string) $heldName;
        } elseif ((!is_string($name) && !is_int($name)) || mb_strlen((string)$name) > 255) {
            $refuse('Invalid redirect name', ["$at.name" => 'Text of at most 255 characters']);
        }

        return $destination === null ? null : $destination + ['weight' => (string) $weight, 'name' => (string) $name];
    }

    /** @param list<array{id: ?int, type: string, statement: string, value: string}> $criteria */
    private function insertCriteria(int $rotatorId, int $ruleId, array $criteria): void
    {
        if ($criteria === []) {
            return;
        }
        $insert = $this->prepare('INSERT INTO 202_rotator_rules_criteria (rotator_id, rule_id, type, statement, value) VALUES (?, ?, ?, ?, ?)');
        foreach ($criteria as $c) {
            $this->bind($insert, 'iisss', $rotatorId, $ruleId, $c['type'], $c['statement'], $c['value']);
            $this->execute($insert, 'Failed to insert criterion');
        }
        $insert->close();
    }

    /** @param list<array{id: ?int, url: ?string, campaign: ?int, lp: ?int, monetizer: ?string, weight: string, name: string}> $redirects */
    private function insertRedirects(int $ruleId, array $redirects): void
    {
        if ($redirects === []) {
            return;
        }
        $insert = $this->prepare(
            'INSERT INTO 202_rotator_rules_redirects'
            . ' (rule_id, redirect_url, redirect_campaign, redirect_lp, auto_monetizer, weight, name)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($redirects as $r) {
            $this->bind(
                $insert,
                'isiisss',
                $ruleId,
                $r['url'],
                $r['campaign'],
                $r['lp'],
                $r['monetizer'],
                $r['weight'],
                $r['name']
            );
            $this->execute($insert, 'Failed to insert redirect');
        }
        $insert->close();
    }

    /**
     * Read-only preview of delete() for `?dry_run=1`: the rotator plus the
     * counts of the rule/criteria/redirect rows the cascade would remove.
     */
    public function deletePreview(int $id): array
    {
        $rotator = $this->get($id)['data'];
        $criteriaCount = 0;
        $redirectCount = 0;
        foreach ($rotator['rules'] as $rule) {
            $criteriaCount += count($rule['criteria']);
            $redirectCount += count($rule['redirects']);
        }

        return ['data' => [
            'dry_run' => true,
            'action' => 'delete',
            'resource' => 'rotators',
            'mode' => 'hard',
            'record' => $rotator,
            'cascade' => [
                ['resource' => 'rotator-rules', 'count' => count($rotator['rules'])],
                ['resource' => 'rotator-rule-criteria', 'count' => $criteriaCount],
                ['resource' => 'rotator-rule-redirects', 'count' => $redirectCount],
            ],
        ]];
    }

    public function delete(int $id): void
    {
        // lockRotator() is the read: a redirector that is not the caller's,
        // or one removed while this waited, is a 404 with nothing deleted.
        $this->transaction(function () use ($id): void {
            $this->lockRotator($id);
            $stmt = $this->prepare('DELETE FROM 202_rotator_rules_criteria WHERE rotator_id = ?');
            $this->bind($stmt, 'i', $id);
            $this->execute($stmt, 'Delete criteria failed');
            $stmt->close();

            $stmt = $this->prepare('DELETE FROM 202_rotator_rules_redirects WHERE rule_id IN (SELECT id FROM 202_rotator_rules WHERE rotator_id = ?)');
            $this->bind($stmt, 'i', $id);
            $this->execute($stmt, 'Delete redirects failed');
            $stmt->close();

            $stmt = $this->prepare('DELETE FROM 202_rotator_rules WHERE rotator_id = ?');
            $this->bind($stmt, 'i', $id);
            $this->execute($stmt, 'Delete rules failed');
            $stmt->close();

            $stmt = $this->prepare('DELETE FROM 202_rotators WHERE id = ? AND user_id = ?');
            $this->bind($stmt, 'ii', $id, $this->userId);
            $this->execute($stmt, 'Delete rotator failed');
            $stmt->close();
        });
    }

    public function listRules(int $rotatorId): array
    {
        $rotator = $this->get($rotatorId);
        return ['data' => $rotator['data']['rules']];
    }

    /** The most rules a set takes, and criteria or destinations a rule. */
    private const MAX_RULES = 200;
    private const MAX_ENTRIES = 100;

    /**
     * Replace the redirector's rule set with the one sent, in one
     * transaction, as Setup › Redirectors saves the set: every rule is
     * written as sent, or nothing is. The body is {"rules": [...]}, each rule
     * as GET /rotators/{id}/rules answers it, in the order the redirects are
     * to try them (the first active rule whose criteria all match sends the
     * visitor).
     *
     * A rule sent with the id of one of the redirector's rules is that rule,
     * changed to what is sent: it keeps its id, so its report rows stay its
     * own, and so do its criteria and destinations sent with their ids. A
     * rule sent without an id is added. A rule of the redirector the set
     * leaves out is removed, which needs remove_rotator_rule, as on the page
     * ($mayRemoveRules). A kept rule's splittest and status, when not sent,
     * stay what they are; a new rule's are 0 and 1.
     *
     * Each rule needs a name, a criterion and a destination, as on the page,
     * and each destination of a rule with more than one a weight, at least
     * one above 0. Every problem in the set is refused in one 422, before
     * anything is written.
     *
     * With $dryRun nothing is written: the answer is the set as it would be
     * stored, with what would change.
     *
     * An empty set ({"rules": []}) removes every rule, so every visitor goes
     * to the default. The body may also carry the redirector's own fields,
     * as PUT /rotators/{id} takes them (name, default_*, and the read-only
     * keys GET answers, held to their values): they are written in the same
     * transaction, so the redirector and its rules change together or not
     * at all, with the fields' problems and the rules' refused in one 422.
     * The answer then carries the redirector as written (`rotator`, without
     * its rules).
     *
     * @param array<string, mixed> $payload
     * @param callable(): void $mayRemoveRules refuses a caller who may not remove a rule
     */
    public function setRules(int $rotatorId, array $payload, bool $dryRun, callable $mayRemoveRules): array
    {
        PayloadKeys::refuseUnknown($payload, ['rules', ...self::ROTATOR_FIELDS, 'public_id', ...self::READ_ONLY], 'a redirector rule set');
        $sent = $this->sentRules($rotatorId, $payload, true);
        $fields = $payload;
        unset($fields['rules']);

        $account = $this->account();

        if ($dryRun) {
            [$current, $planned, $fieldErrors] = $this->plannedFieldsOf($rotatorId, $fields);
            $plan = $this->planRuleSet($rotatorId, $sent, $mayRemoveRules, $fieldErrors);
            $rules = self::plannedRules($rotatorId, $plan['rules']);
            $data = ['dry_run' => true, 'rotator_id' => $rotatorId, 'rules' => $rules, 'changes' => $plan['changes']];
            if ($planned !== null) {
                $rotator = $current;
                unset($rotator['rules']);
                $data['rotator'] = $planned['values'] + $rotator;
            }

            return ['data' => $data] + $this->ruleMeta($rules, $account);
        }

        $answer = $this->transaction(function () use ($mayRemoveRules, $rotatorId, $sent, $fields): array {
            // Before the first plain read, so the set is planned from the
            // rules as the last writer left them.
            $this->lockRotator($rotatorId);
            [, $planned, $fieldErrors] = $this->plannedFieldsOf($rotatorId, $fields);
            $plan = $this->planRuleSet($rotatorId, $sent, $mayRemoveRules, $fieldErrors);
            if ($planned !== null) {
                $this->writeFields($rotatorId, $planned);
            }
            $split = $this->writeRuleSet($rotatorId, $plan);
            // Read back under the lock: once it is let go, a writer waiting on
            // it can write before this answers, and the answer would pair that
            // writer's rules with this set's changes.
            $rotator = (array) $this->get($rotatorId)['data'];
            $data = ['dry_run' => false, 'rotator_id' => $rotatorId, 'rules' => $rotator['rules'], 'changes' => $plan['changes']];
            if ($planned !== null) {
                unset($rotator['rules']);
                $data['rotator'] = $rotator;
            }
            $this->markSplitSet($rotatorId, ...$split);

            return ['data' => $data];
        });

        return $answer + $this->ruleMeta($answer['data']['rules'], $account);
    }

    /**
     * A set's body's redirector fields planned: the redirector as it is,
     * what the fields change (null when the body sends none), and their
     * problems, which planRuleSet() refuses with the rules'.
     *
     * @param array<string, mixed> $fields
     * @return array{0: array<string, mixed>, 1: array{values: array<string, mixed>}|null, 2: array<string, string>}
     */
    private function plannedFieldsOf(int $rotatorId, array $fields): array
    {
        $current = (array) $this->get($rotatorId)['data'];
        if ($fields === []) {
            return [$current, null, []];
        }
        try {
            return [$current, $this->plannedFields($fields, $current), []];
        } catch (ValidationException $e) {
            return [$current, null, $e->getFieldErrors() === [] ? ['rotator' => $e->getMessage()] : $e->getFieldErrors()];
        }
    }

    /**
     * The rules a set's body sends, its shape checked before anything is
     * read. $mayBeEmpty is the API's set, where an empty one removes every
     * rule; Setup › Redirectors' save always has one. $rotatorId is null for
     * a redirector being created.
     *
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private function sentRules(?int $rotatorId, array $payload, bool $mayBeEmpty = false): array
    {
        PayloadKeys::refuse(PayloadKeys::listErrors($payload, 'rules', [...self::RULE_FIELDS, ...self::RULE_READ_ONLY], 'a redirector rule'));
        $sent = $payload['rules'] ?? null;
        if (!is_array($sent) || (!$mayBeEmpty && $sent === [])) {
            $stored = $rotatorId === null ? '' : ' (GET /rotators/' . $rotatorId . '/rules answers the set as stored)';
            throw new ValidationException('A rule set needs its rules', [
                'rules' => $mayBeEmpty
                    ? 'Send every rule the redirector is to have, as a list, in the order they are tried' . $stored
                        . '; an empty list, [], removes every rule'
                    : 'Send every rule the redirector is to have, in the order they are tried' . $stored
                        . '. A set has at least one rule, as on Setup › Redirectors: to send every visitor to the '
                        . 'default, set each rule\'s status to 0',
            ]);
        }
        if (count($sent) > self::MAX_RULES) {
            throw new ValidationException('Too many rules', ['rules' => 'At most ' . self::MAX_RULES . ' rules']);
        }

        return array_values($sent);
    }

    /**
     * Setup › Redirectors' save: setRules()'s body plus update()'s default_*, written in one transaction under the lock.
     * Answers the redirector as the lock found it (`before`) and as written (`rotator`).
     *
     * @param array<string, mixed> $payload
     * @param callable(): void $mayRemoveRules refuses a caller who may not remove a rule
     * `meta.normalized` lists the values stored in another form than sent.
     *
     * @return array{data: array{rotator_id: int, before: array<string, mixed>, rotator: array<string, mixed>, changes: array<string, mixed>}, meta: array{normalized: list<array{field: string, sent: string, stored: string}>}}
     */
    public function setDefaultAndRules(int $rotatorId, array $payload, callable $mayRemoveRules): array
    {
        PayloadKeys::refuseUnknown($payload, [...array_values(self::DEFAULT_KEYS), 'rules'], "a redirector's default and rule set");
        $sent = $this->sentRules($rotatorId, $payload);

        $answer = $this->transaction(function () use ($mayRemoveRules, $payload, $rotatorId, $sent): array {
            $this->lockRotator($rotatorId);
            $before = (array) $this->get($rotatorId)['data'];
            $default = $this->plannedDefault($payload, $before);
            $plan = $this->planRuleSet($rotatorId, $sent, $mayRemoveRules);
            if ($default !== null) {
                $stmt = $this->prepare('UPDATE 202_rotators SET default_url = ?, default_campaign = ?, default_lp = ?,'
                    . ' auto_monetizer = NULL WHERE id = ? AND user_id = ?');
                $this->bind($stmt, 'siiii', $default['url'], $default['campaign'], $default['lp'], $rotatorId, $this->userId);
                $this->execute($stmt, 'Failed to update the default');
                $stmt->close();
            }
            $split = $this->writeRuleSet($rotatorId, $plan);
            $after = (array) $this->get($rotatorId)['data'];
            $this->markSplitSet($rotatorId, ...$split);

            return ['data' => ['rotator_id' => $rotatorId, 'before' => $before, 'rotator' => $after, 'changes' => $plan['changes']]];
        });

        return $answer + ['meta' => ['normalized' => $this->rewritten]];
    }

    /**
     * What a proposed rule set carries for the person approving it: what it
     * changes, rule by rule, and the ids of the rules it removes.
     *
     * @param array<string, mixed> $dryRun setRules()'s answer to a dry run
     * @return array{changes: array<string, mixed>, removes: list<int>}
     */
    public static function ruleSetPreview(array $dryRun): array
    {
        $changes = $dryRun['data']['changes'];
        $removed = array_filter($changes['rules'], static fn (array $rule): bool => $rule['action'] === 'remove');

        return ['changes' => $changes, 'removes' => array_values(array_column($removed, 'id'))];
    }

    /**
     * Hold the redirector's row until the transaction ends, so the writes of
     * its rules (a set, Setup › Redirectors' save, one rule, the
     * redirector's removal) run one after another.
     */
    private function lockRotator(int $rotatorId): void
    {
        $stmt = $this->prepare('SELECT id FROM 202_rotators WHERE id = ? AND user_id = ? FOR UPDATE');
        $this->bind($stmt, 'ii', $rotatorId, $this->userId);
        $this->execute($stmt, 'Rotator lock failed');
        $row = $this->resultOf($stmt, 'Rotator lock failed')->fetch_assoc();
        $stmt->close();
        if (!$row) {
            throw new NotFoundException('Rotator not found');
        }
    }

    /**
     * The set sent, checked rule by rule against the redirector's rules, and
     * what it changes. Every rule's refusal is reported with the rule's
     * place in front of it (`rules.1.redirects.0.redirect_campaign`), with
     * $alsoRefused, the problems of what the body sends beside the set.
     *
     * @param list<array<string, mixed>> $sent
     * @param callable(): void $mayRemoveRules
     * @param array<string, string> $alsoRefused
     * @return array{rules: list<array<string, mixed>>, removed: list<array<string, mixed>>, changes: array<string, mixed>}
     */
    private function planRuleSet(int $rotatorId, array $sent, callable $mayRemoveRules, array $alsoRefused = []): array
    {
        $this->rewritten = [];
        $current = $this->get($rotatorId)['data']['rules'];
        $errors = $alsoRefused;
        $planned = [];
        $kept = [];
        foreach ($sent as $i => $rule) {
            $at = "rules.$i";
            $held = null;
            if (($rule['id'] ?? null) !== null) {
                foreach ($current as $index => $candidate) {
                    if (PayloadKeys::same($rule['id'], $candidate['id'])) {
                        $held = $candidate + ['position' => $index + 1];
                    }
                }
                if ($held === null) {
                    $errors["$at.id"] = "is not the id of one of this redirector's rules (GET /rotators/$rotatorId/rules"
                        . ' lists them): leave it out to add the rule as a new one';
                    continue;
                }
                $first = $kept[(string) $held['id']] ?? null;
                if ($first !== null) {
                    $errors["$at.id"] = "names the rule rules.$first names: list each rule once";
                    continue;
                }
                $kept[(string) $held['id']] = $i;
            }
            try {
                $noted = count($this->rewritten);
                $planned[] = $this->planRule($rotatorId, $rule, $held, $i + 1);
                for ($n = $noted; $n < count($this->rewritten); $n++) {
                    $this->rewritten[$n]['field'] = "$at." . $this->rewritten[$n]['field'];
                }
            } catch (ValidationException $e) {
                $fieldErrors = $e->getFieldErrors();
                if ($fieldErrors === []) {
                    $errors[$at] = $e->getMessage();
                }
                foreach ($fieldErrors as $field => $message) {
                    $errors["$at.$field"] = $message;
                }
            }
        }
        PayloadKeys::refuse($errors);

        $removed = [];
        foreach ($current as $rule) {
            if (!isset($kept[(string) $rule['id']])) {
                $removed[] = $rule;
            }
        }
        if ($removed !== []) {
            $mayRemoveRules(array_map(static fn (array $rule): int => (int) $rule['id'], $removed));
        }

        return ['rules' => $planned, 'removed' => $removed, 'changes' => self::ruleSetChanges($planned, $removed)];
    }

    /**
     * One rule, checked before it is written, as Setup › Redirectors checks
     * one: by a set (planRuleSet()), by POST /rotators/{id}/rules and by PUT
     * /rotators/{id}/rules/{ruleId}, so the three refuse the same rules in
     * the same words. The single-rule writes checked only the entries sent,
     * so a rule with no criterion, which the redirects read as every
     * visitor, was written by one call and took all of a redirector's
     * traffic. $held is the redirector's rule it is, with its place in the
     * set as stored, or null for a new rule.
     *
     * With $whole false (PUT of one rule), a key the body leaves out keeps
     * what $held holds: its name, switches, criteria and destinations, as
     * stored and unchecked, as destination() keeps a held destination. What
     * is asked of the rule as a whole (a criterion, a destination, a weight
     * on each destination of a rule with more than one) is asked of the rule
     * the write would leave, kept parts included.
     *
     * @param array<string, mixed> $rule
     * @param array<string, mixed>|null $held
     * @return array<string, mixed>
     */
    private function planRule(int $rotatorId, array $rule, ?array $held, int $position, bool $whole = true): array
    {
        $errors = [];
        if (array_key_exists('rotator_id', $rule) && !PayloadKeys::same($rule['rotator_id'], $rotatorId)) {
            $errors['rotator_id'] = "is read-only: send this redirector's id ($rotatorId), as GET returns it, or omit it";
        }
        $errors += self::nestedKeyErrors($rule, $held);
        $kept = [];
        if (!$whole && $held !== null) {
            foreach (['criteria', 'redirects'] as $list) {
                if (!array_key_exists($list, $rule)) {
                    $kept[$list] = (array) $held[$list];
                }
            }
        }
        foreach (['criteria', 'redirects'] as $list) {
            $entries = array_key_exists($list, $kept) ? $kept[$list] : ($rule[$list] ?? null);
            if (!is_array($entries) || !array_is_list($entries) || $entries === []) {
                $errors[$list] = self::missingEntriesMessage($list, $held);
            } elseif (!array_key_exists($list, $kept) && count($entries) > self::MAX_ENTRIES) {
                $errors[$list] = 'At most ' . self::MAX_ENTRIES . ' entries';
            }
        }

        // Every check runs, and every problem is refused together: two bad
        // criteria in one rule are two field errors in one 422.
        $name = '';
        if (!$whole && $held !== null && !array_key_exists('rule_name', $rule)) {
            $name = (string) $held['rule_name'];
        } else {
            try {
                $name = self::ruleOrRotatorName($rule, 'rule_name', true);
            } catch (ValidationException $e) {
                $errors += $e->getFieldErrors();
            }
        }
        $splittest = null;
        try {
            $splittest = ($rule['splittest'] ?? null) === null
                ? (int) ($held['splittest'] ?? 0)
                : self::flag($rule, 'splittest', 0);
        } catch (ValidationException $e) {
            $errors += $e->getFieldErrors();
        }
        $status = null;
        if (($rule['status'] ?? null) !== null) {
            try {
                $status = self::flag($rule, 'status', 1);
            } catch (ValidationException $e) {
                $errors += $e->getFieldErrors();
            }
        } else {
            // A rule a pre-1.9 install stored with no status is not active
            // (the redirects try status 1): kept as it is.
            $status = $held === null ? 1 : ($held['status'] === null ? null : (int) $held['status']);
        }
        $parts = ['criteria' => null, 'redirects' => null];
        try {
            $parts = $this->ruleParts($rule, $held);
        } catch (ValidationException $e) {
            // A list's own shape is already refused above, in this method's words.
            $errors += $e->getFieldErrors();
        }
        foreach ($kept as $list => $entries) {
            $parts[$list] = self::heldEntries($list, $entries);
        }

        // The redirects (rtr.php, offrtr.php) never read splittest: a rule
        // with one destination sends every visitor it matches there, and one
        // with more splits them by weight (getSplitTestValue()), the first
        // taking them all when every weight is 0. So whatever splittest says
        // (Setup › Redirectors' switch), more than one destination needs
        // their weights.
        $sent = array_key_exists('redirects', $kept) ? $kept['redirects'] : ($rule['redirects'] ?? null);
        if (is_array($sent) && array_is_list($sent) && count($sent) > 1) {
            $zero = true;
            foreach ($sent as $j => $entry) {
                $weight = is_array($entry) ? ($entry['weight'] ?? null) : null;
                if ($weight === null) {
                    $errors["redirects.$j.weight"] ??= 'A rule with more than one destination needs a weight on each: a '
                        . 'whole number from 0 to 100. The redirects split the visitors it matches by weight, each '
                        . 'destination taking its weight over the total, whether or not splittest is 1';
                }
                $zero = $zero && in_array($weight, [0, '0'], true);
            }
            if ($zero) {
                $errors['redirects'] ??= 'Every weight is 0, which sends every visitor to the first destination: give '
                    . 'the destinations to split between a weight above 0';
            }
        }
        PayloadKeys::refuse($errors);
        $criteria = self::inStoredOrder($parts['criteria'] ?? []);
        $redirects = self::inStoredOrder($parts['redirects'] ?? []);

        return [
            'id' => $held === null ? null : (int) $held['id'],
            'rule_name' => $name,
            'splittest' => $splittest,
            'status' => $status,
            'position' => $position,
            'criteria' => $criteria,
            'redirects' => $redirects,
            'held' => $held,
        ];
    }

    /**
     * Why a rule with no criteria or no destinations is refused. A rule
     * stored with no criterion (the single-rule writes took one before
     * 1.9.79) is still read by the redirects as matching every visitor, so
     * its refusal says so.
     *
     * @param 'criteria'|'redirects' $list
     * @param array<string, mixed>|null $held
     */
    private static function missingEntriesMessage(string $list, ?array $held): string
    {
        if ($list === 'redirects') {
            return 'A rule needs at least one destination: '
                . 'a list of {"redirect_url" | "redirect_campaign" | "redirect_lp", "weight", "name"}';
        }
        $criteria = 'a list of {"type", "statement", "value"} (the value ALL matches every visitor)';
        if ($held !== null && $held['criteria'] === []) {
            return 'This rule has no criterion, which the redirects read as every visitor; a rule needs at least one, '
                . 'as on Setup › Redirectors: send its criteria, ' . $criteria . ', or remove the rule';
        }

        return 'A rule needs at least one criterion, as on Setup › Redirectors: ' . $criteria;
    }

    /**
     * A rule's criteria or destinations as stored (GET's shape), in the shape
     * a planned rule carries them, for a PUT of one rule that leaves them out.
     *
     * @param 'criteria'|'redirects' $list
     * @param array<array-key, mixed> $entries
     * @return list<array<string, mixed>>
     */
    private static function heldEntries(string $list, array $entries): array
    {
        $text = static fn (mixed $v): ?string => $v === null ? null : (string) $v;
        $number = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        $out = [];
        foreach ($entries as $e) {
            $e = (array) $e;
            $out[] = $list === 'criteria'
                ? [
                    'id' => (int) $e['id'], 'type' => (string) $e['type'],
                    'statement' => (string) $e['statement'], 'value' => (string) $e['value'],
                ]
                : [
                    'id' => (int) $e['id'], 'url' => $text($e['redirect_url']),
                    'campaign' => $number($e['redirect_campaign']), 'lp' => $number($e['redirect_lp']),
                    'monetizer' => $text($e['auto_monetizer']), 'weight' => $text($e['weight']),
                    'name' => (string) $e['name'],
                ];
        }

        return $out;
    }

    /**
     * A rule's criteria or destinations in the order GET reads them back: the
     * kept ones by id, then the new ones as sent, each insert taking a higher
     * id. Their order in a body means nothing to the redirects (every
     * criterion has to match, and a destination is drawn by weight), so it is
     * not kept, and a dry run answers the order the write will read back.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private static function inStoredOrder(array $entries): array
    {
        $kept = array_values(array_filter($entries, static fn (array $e): bool => $e['id'] !== null));
        usort($kept, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return [...$kept, ...array_values(array_filter($entries, static fn (array $e): bool => $e['id'] === null))];
    }

    /**
     * What a planned set changes, rule by rule in the order the redirects
     * would try them, then the rules it removes. `position` is a rule's
     * place in the set, from 1; a kept rule's `changed` names what is
     * different (rule_name, splittest, status, position, criteria,
     * redirects).
     *
     * @param list<array<string, mixed>> $planned
     * @param list<array<string, mixed>> $removed
     * @return array<string, mixed>
     */
    private static function ruleSetChanges(array $planned, array $removed): array
    {
        $counts = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => count($removed)];
        $rules = [];
        foreach ($planned as $rule) {
            $entry = ['id' => $rule['id'], 'rule_name' => $rule['rule_name'], 'position' => $rule['position']];
            if ($rule['held'] === null) {
                $counts['added']++;
                $rules[] = ['action' => 'add'] + $entry;
                continue;
            }
            $changed = self::changedParts($rule, $rule['held']);
            if ($changed === []) {
                $counts['unchanged']++;
                $rules[] = ['action' => 'keep'] + $entry;
                continue;
            }
            $counts['updated']++;
            $rules[] = ['action' => 'update'] + $entry + ['changed' => $changed];
        }
        foreach ($removed as $rule) {
            $rules[] = ['action' => 'remove', 'id' => (int) $rule['id'], 'rule_name' => (string) $rule['rule_name'], 'position' => null];
        }

        return $counts + ['rules' => $rules];
    }

    /**
     * The parts of a planned rule that differ from the rule it keeps.
     *
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $held
     * @return list<string>
     */
    private static function changedParts(array $rule, array $held): array
    {
        $changed = [];
        if ($rule['rule_name'] !== (string) $held['rule_name']) {
            $changed[] = 'rule_name';
        }
        if ($rule['splittest'] !== (int) $held['splittest']) {
            $changed[] = 'splittest';
        }
        if ($rule['status'] !== ($held['status'] === null ? null : (int) $held['status'])) {
            $changed[] = 'status';
        }
        if ($rule['position'] !== $held['position']) {
            $changed[] = 'position';
        }
        if (self::criteriaChanged($rule['criteria'], $held['criteria'])) {
            $changed[] = 'criteria';
        }
        if (self::redirectsChanged($rule['redirects'], $held['redirects'])) {
            $changed[] = 'redirects';
        }

        return $changed;
    }

    /**
     * @param list<array<string, mixed>> $planned
     * @param list<array<string, mixed>> $held
     */
    private static function criteriaChanged(array $planned, array $held): bool
    {
        $row = static fn (array $c): string => serialize([
            $c['id'] === null ? null : (int) $c['id'], (string) $c['type'], (string) $c['statement'], (string) $c['value'],
        ]);

        return self::entriesDiffer(array_map($row, $planned), array_map($row, $held));
    }

    /**
     * @param list<array<string, mixed>> $planned
     * @param list<array<string, mixed>> $held
     */
    private static function redirectsChanged(array $planned, array $held): bool
    {
        $text = static fn (mixed $v): ?string => $v === null ? null : (string) $v;
        $number = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        $plannedRows = array_map(static fn (array $r): string => serialize([
            $r['id'], $r['url'], $r['campaign'], $r['lp'], $r['monetizer'], $r['weight'], $r['name'],
        ]), $planned);
        $heldRows = array_map(static fn (array $r): string => serialize([
            (int) $r['id'], $text($r['redirect_url']), $number($r['redirect_campaign']), $number($r['redirect_lp']),
            $text($r['auto_monetizer']), $text($r['weight']), (string) $r['name'],
        ]), $held);

        return self::entriesDiffer($plannedRows, $heldRows);
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function entriesDiffer(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a !== $b;
    }

    /**
     * A planned set as GET would answer it once written: a new rule, and a
     * new criterion or destination, has no id yet.
     *
     * @param list<array<string, mixed>> $planned
     * @return list<array<string, mixed>>
     */
    private static function plannedRules(int $rotatorId, array $planned): array
    {
        $out = [];
        foreach ($planned as $rule) {
            $criteria = [];
            foreach ($rule['criteria'] as $c) {
                $criteria[] = ['id' => $c['id'], 'rotator_id' => $rotatorId, 'rule_id' => $rule['id'],
                    'type' => $c['type'], 'statement' => $c['statement'], 'value' => $c['value']];
            }
            $redirects = [];
            foreach ($rule['redirects'] as $r) {
                $redirects[] = ['id' => $r['id'], 'rule_id' => $rule['id'], 'redirect_url' => $r['url'],
                    'redirect_campaign' => $r['campaign'], 'redirect_lp' => $r['lp'], 'auto_monetizer' => $r['monetizer'],
                    'weight' => $r['weight'], 'name' => $r['name']];
            }
            $out[] = ['id' => $rule['id'], 'rotator_id' => $rotatorId, 'rule_name' => $rule['rule_name'],
                'splittest' => $rule['splittest'], 'status' => $rule['status'],
                'criteria' => $criteria, 'redirects' => $redirects];
        }

        return $out;
    }

    /**
     * Write a planned set: the rules it removes go with their criteria and
     * destinations; each rule it keeps is rewritten with its place, and its
     * criteria and destinations where they changed (an entry sent with its
     * id is updated in place, keeping the id a click's report row names);
     * each new rule is inserted. Run inside the set's transaction.
     *
     * @param array{rules: list<array<string, mixed>>, removed: list<array<string, mixed>>, changes: array<string, mixed>} $plan
     * @return list<int> the rules whose split it set, for its caller's markSplitSet()
     */
    private function writeRuleSet(int $rotatorId, array $plan): array
    {
        if ($plan['removed'] !== []) {
            $ids = array_map(static fn (array $rule): int => (int) $rule['id'], $plan['removed']);
            $in = implode(', ', array_fill(0, count($ids), '?'));
            $deletes = [
                "DELETE FROM 202_rotator_rules_criteria WHERE rule_id IN ($in)" => 'Failed to remove criteria',
                "DELETE FROM 202_rotator_rules_redirects WHERE rule_id IN ($in)" => 'Failed to remove redirects',
            ];
            foreach ($deletes as $sql => $failed) {
                $stmt = $this->prepare($sql);
                $this->bind($stmt, str_repeat('i', count($ids)), ...$ids);
                $this->execute($stmt, $failed);
                $stmt->close();
            }
            $stmt = $this->prepare("DELETE FROM 202_rotator_rules WHERE rotator_id = ? AND id IN ($in)");
            $this->bind($stmt, 'i' . str_repeat('i', count($ids)), $rotatorId, ...$ids);
            $this->execute($stmt, 'Failed to remove rules');
            $stmt->close();
        }

        $split = [];
        foreach ($plan['rules'] as $rule) {
            if ($rule['id'] === null) {
                $split[] = $this->insertRule($rotatorId, $rule);
                continue;
            }
            // Every kept rule takes its place, whatever else changed: a rule
            // an older install stored at 0 would otherwise be tried first.
            $stmt = $this->prepare('UPDATE 202_rotator_rules SET rule_name = ?, splittest = ?, status = ?, position = ? WHERE id = ? AND rotator_id = ?');
            $this->bind($stmt, 'siiiii', $rule['rule_name'], $rule['splittest'], $rule['status'], $rule['position'], $rule['id'], $rotatorId);
            $this->execute($stmt, 'Failed to update rule');
            $stmt->close();
            $this->writeKeptEntries($rotatorId, $rule);
            if (RuleSplitTime::changed($rule, $rule['held'])) {
                $split[] = (int) $rule['id'];
            }
        }

        return $split;
    }

    /**
     * Record that the split of these rules is set now (RuleSplitTime). The
     * last statement of the transaction, after the answer is read back, so
     * what is left between the time and the commit is the commit itself.
     */
    private function markSplitSet(int $rotatorId, int ...$ruleIds): void
    {
        if ($ruleIds === []) {
            return;
        }
        $conn = new Connection($this->db);
        try {
            $stmt = $conn->prepareWrite('UPDATE 202_rotator_rules SET split_set_at = ? WHERE id = ? AND rotator_id = ?');
        } catch (\RuntimeException $e) {
            if (RuleSplitTime::notAddedYet($e)) {
                return;
            }
            throw $e;
        }
        $now = time();
        foreach ($ruleIds as $ruleId) {
            $conn->bind($stmt, 'iii', [$now, $ruleId, $rotatorId]);
            $conn->execute($stmt);
        }
        $stmt->close();
    }

    /**
     * A new rule with its criteria and destinations; its caller records when
     * its split was set (markSplitSet()).
     *
     * @param array<string, mixed> $rule a rule planRule() planned
     */
    private function insertRule(int $rotatorId, array $rule): int
    {
        $stmt = $this->prepare('INSERT INTO 202_rotator_rules (rotator_id, rule_name, splittest, status, position) VALUES (?, ?, ?, ?, ?)');
        $this->bind($stmt, 'isiii', $rotatorId, $rule['rule_name'], $rule['splittest'], $rule['status'], $rule['position']);
        $this->execute($stmt, 'Failed to create rule');
        $ruleId = (int) $stmt->insert_id;
        $stmt->close();
        $this->insertCriteria($rotatorId, $ruleId, $rule['criteria']);
        $this->insertRedirects($ruleId, $rule['redirects']);

        return $ruleId;
    }

    /**
     * A kept rule's criteria and destinations, where they changed from what
     * it holds, as a set and a PUT of one rule both write them.
     *
     * @param array<string, mixed> $rule a rule planRule() planned with the rule it keeps
     */
    private function writeKeptEntries(int $rotatorId, array $rule): void
    {
        if (self::criteriaChanged($rule['criteria'], $rule['held']['criteria'])) {
            $this->writeCriteria($rotatorId, $rule['id'], $rule['criteria']);
        }
        if (self::redirectsChanged($rule['redirects'], $rule['held']['redirects'])) {
            $this->writeRedirects($rule['id'], $rule['redirects']);
        }
    }

    /**
     * A kept rule's criteria: each sent with its id updated in place, the
     * rule's others removed, the new ones inserted.
     *
     * @param list<array{id: ?int, type: string, statement: string, value: string}> $criteria
     */
    private function writeCriteria(int $rotatorId, int $ruleId, array $criteria): void
    {
        $kept = [];
        $new = [];
        $update = null;
        foreach ($criteria as $c) {
            if ($c['id'] === null) {
                $new[] = $c;
                continue;
            }
            $update ??= $this->prepare('UPDATE 202_rotator_rules_criteria SET type = ?, statement = ?, value = ? WHERE id = ? AND rule_id = ?');
            $this->bind($update, 'sssii', $c['type'], $c['statement'], $c['value'], $c['id'], $ruleId);
            $this->execute($update, 'Failed to update criterion');
            $kept[] = $c['id'];
        }
        $update?->close();
        $this->removeEntriesBut('criteria', $ruleId, $kept, 'Failed to remove criteria');
        $this->insertCriteria($rotatorId, $ruleId, $new);
    }

    /**
     * A kept rule's destinations, as writeCriteria() writes its criteria.
     *
     * @param list<array{id: ?int, url: ?string, campaign: ?int, lp: ?int, monetizer: ?string, weight: string, name: string}> $redirects
     */
    private function writeRedirects(int $ruleId, array $redirects): void
    {
        $kept = [];
        $new = [];
        $update = null;
        foreach ($redirects as $r) {
            if ($r['id'] === null) {
                $new[] = $r;
                continue;
            }
            $update ??= $this->prepare(
                'UPDATE 202_rotator_rules_redirects SET redirect_url = ?, redirect_campaign = ?, redirect_lp = ?,'
                . ' auto_monetizer = ?, weight = ?, name = ? WHERE id = ? AND rule_id = ?'
            );
            $this->bind($update, 'siisssii', $r['url'], $r['campaign'], $r['lp'], $r['monetizer'], $r['weight'], $r['name'], $r['id'], $ruleId);
            $this->execute($update, 'Failed to update redirect');
            $kept[] = $r['id'];
        }
        $update?->close();
        $this->removeEntriesBut('redirects', $ruleId, $kept, 'Failed to remove redirects');
        $this->insertRedirects($ruleId, $new);
    }

    /**
     * Remove a rule's criteria or destinations, all but $kept.
     *
     * @param 'criteria'|'redirects' $list
     * @param list<int> $kept
     */
    private function removeEntriesBut(string $list, int $ruleId, array $kept, string $failed): void
    {
        $sql = ($list === 'criteria'
                ? 'DELETE FROM 202_rotator_rules_criteria WHERE rule_id = ?'
                : 'DELETE FROM 202_rotator_rules_redirects WHERE rule_id = ?')
            . ($kept === [] ? '' : ' AND id NOT IN (' . implode(', ', array_fill(0, count($kept), '?')) . ')');
        $stmt = $this->prepare($sql);
        $this->bind($stmt, 'i' . str_repeat('i', count($kept)), $ruleId, ...$kept);
        $this->execute($stmt, $failed);
        $stmt->close();
    }

    public function createRule(int $rotatorId, array $payload): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown(
            $payload,
            [...self::RULE_FIELDS, ...self::RULE_READ_ONLY],
            'a redirector rule'
        );
        self::refuseChangedReadOnly($payload, null, self::RULE_READ_ONLY);
        $account = $this->account();

        $answer = $this->transaction(function () use ($payload, $rotatorId): array {
            $this->rewritten = [];
            $this->lockRotator($rotatorId);
            // A rule added on its own is tried after the others.
            $stmt = $this->prepare('SELECT COALESCE(MAX(position), 0) + 1 AS next FROM 202_rotator_rules WHERE rotator_id = ?');
            $this->bind($stmt, 'i', $rotatorId);
            $this->execute($stmt, 'Rule position lookup failed');
            $position = (int) ($this->resultOf($stmt, 'Rule position lookup failed')->fetch_assoc()['next'] ?? 1);
            $stmt->close();
            $rule = $this->planRule($rotatorId, $payload, null, $position);
            $ruleId = $this->insertRule($rotatorId, $rule);
            $this->placeRewritten(count($this->get($rotatorId)['data']['rules']) - 1);
            // Read back under the lock, as setRules() does.
            $answer = $this->get($rotatorId);
            $this->markSplitSet($rotatorId, $ruleId);

            return $answer;
        });

        return $answer + $this->ruleMeta($answer['data']['rules'], $account);
    }

    /** Name each noted rewrite of a single rule's write by the rule's place in the answer. */
    private function placeRewritten(int $ruleIndex): void
    {
        foreach ($this->rewritten as $n => $note) {
            $this->rewritten[$n]['field'] = "rules.$ruleIndex." . $note['field'];
        }
    }

    public function updateRule(int $rotatorId, int $ruleId, array $payload): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown(
            $payload,
            [...self::RULE_FIELDS, ...self::RULE_READ_ONLY],
            'a redirector rule'
        );
        $account = $this->account();

        $answer = $this->transaction(function () use ($payload, $rotatorId, $ruleId): array {
            $this->rewritten = [];
            // The locks before the first read (CLAUDE.md #36), so the rule is
            // read as the last writer left it: a set that removed it while
            // this waited leaves nothing to update, and the call is a 404.
            $this->lockRotator($rotatorId);
            $this->lockRule($rotatorId, $ruleId);

            // The rule as stored is what the read-only keys of a GET body sent
            // back, and the ids of its entries, are held to.
            $rule = null;
            foreach ($this->get($rotatorId)['data']['rules'] as $index => $candidate) {
                if ((int) $candidate['id'] === $ruleId) {
                    $rule = $candidate + ['position' => $index + 1];
                }
            }
            if ($rule === null) {
                throw new NotFoundException('Rule not found for rotator');
            }
            self::refuseChangedReadOnly($payload, $rule, self::RULE_READ_ONLY);
            if (array_intersect_key($payload, array_flip(self::RULE_FIELDS)) === []) {
                throw new ValidationException('No fields to update');
            }
            // The rule as this write would leave it, checked as a set checks
            // one, before the first write.
            $planned = $this->planRule($rotatorId, $payload, $rule, (int) $rule['position'], false);
            $this->placeRewritten((int) $rule['position'] - 1);

            if (array_intersect_key($payload, array_flip(['rule_name', 'splittest', 'status'])) !== []) {
                $update = $this->prepare(
                    'UPDATE 202_rotator_rules SET rule_name = ?, splittest = ?, status = ? WHERE id = ? AND rotator_id = ?'
                );
                $this->bind(
                    $update,
                    'siiii',
                    $planned['rule_name'],
                    $planned['splittest'],
                    $planned['status'],
                    $ruleId,
                    $rotatorId
                );
                $this->execute($update, 'Failed to update rule');
                $changed = $update->affected_rows;
                $update->close();
                // 0 is a rule that matched and kept its values, or no rule:
                // a current read of it tells which.
                if ($changed === 0) {
                    $this->lockRule($rotatorId, $ruleId);
                }
            }

            // As a set writes a rule it keeps: an entry sent with its id keeps
            // the id, which its clicks and their report rows name.
            $this->writeKeptEntries($rotatorId, $planned);
            // Read back under the locks, as setRules() does.
            $answer = $this->get($rotatorId);
            if (RuleSplitTime::changed($planned, $rule)) {
                $this->markSplitSet($rotatorId, $ruleId);
            }

            return $answer;
        });

        return $answer + $this->ruleMeta($answer['data']['rules'], $account);
    }

    /**
     * Send every visitor of a rule to one of its destinations: its weight
     * becomes SplitTestWinner::WINNER_WEIGHT and the others' 0. Nothing is
     * removed, so setting the weights again undoes it. $check is handed the
     * rule as the locks found it and when its split was set, and throws to
     * refuse. Each row is written by its primary key, so no other rule's is
     * locked.
     *
     * @param callable(array<string, mixed>, ?int): void $check
     */
    public function sendRuleTo(int $rotatorId, int $ruleId, int $destinationId, callable $check): void
    {
        $this->transaction(function () use ($rotatorId, $ruleId, $destinationId, $check): void {
            $this->lockRotator($rotatorId);
            $this->lockRule($rotatorId, $ruleId);
            foreach ($this->get($rotatorId)['data']['rules'] as $rule) {
                if ((int) $rule['id'] !== $ruleId) {
                    continue;
                }
                $check($rule, RuleSplitTime::of(new Connection($this->db), $rotatorId, $ruleId));
                $ids = array_map('intval', array_column($rule['redirects'], 'id'));
                if (!in_array($destinationId, $ids, true)) {
                    throw new NotFoundException('Destination not found for rule');
                }
                $stmt = $this->prepare('UPDATE 202_rotator_rules_redirects SET weight = ? WHERE id = ? AND rule_id = ?');
                foreach ($ids as $id) {
                    $this->bind($stmt, 'iii', $id === $destinationId ? SplitTestWinner::WINNER_WEIGHT : 0, $id, $ruleId);
                    $this->execute($stmt, 'Failed to update the rule\'s weights');
                }
                $stmt->close();
                $this->markSplitSet($rotatorId, $ruleId);

                return;
            }
            throw new NotFoundException('Rule not found for rotator');
        });
    }

    /**
     * Hold one of the redirector's rules until the transaction ends, once
     * lockRotator() holds the redirector. A rule removed while the write
     * waited, by a set or by Setup › Redirectors' save, is not found.
     */
    private function lockRule(int $rotatorId, int $ruleId): void
    {
        $stmt = $this->prepare('SELECT id FROM 202_rotator_rules WHERE id = ? AND rotator_id = ? FOR UPDATE');
        $this->bind($stmt, 'ii', $ruleId, $rotatorId);
        $this->execute($stmt, 'Rule lock failed');
        $row = $this->resultOf($stmt, 'Rule lock failed')->fetch_assoc();
        $stmt->close();
        if (!$row) {
            throw new NotFoundException('Rule not found for rotator');
        }
    }

    /**
     * Read-only preview of deleteRule() for `?dry_run=1`: the rule plus the
     * criteria/redirect rows its deletion would cascade to.
     */
    public function deleteRulePreview(int $rotatorId, int $ruleId): array
    {
        $rotator = $this->get($rotatorId)['data'];
        $target = null;
        foreach ($rotator['rules'] as $rule) {
            if ((int)$rule['id'] === $ruleId) {
                $target = $rule;
                break;
            }
        }
        if ($target === null) {
            throw new NotFoundException('Rule not found for rotator');
        }

        return ['data' => [
            'dry_run' => true,
            'action' => 'delete',
            'resource' => 'rotator-rules',
            'mode' => 'hard',
            'record' => $target,
            'cascade' => [
                ['resource' => 'rotator-rule-criteria', 'count' => count($target['criteria'])],
                ['resource' => 'rotator-rule-redirects', 'count' => count($target['redirects'])],
            ],
        ]];
    }

    public function deleteRule(int $rotatorId, int $ruleId): void
    {
        $this->transaction(function () use ($rotatorId, $ruleId): void {
            // The rule is checked under the locks, before its criteria and
            // redirects (deleted by rule_id alone) are touched: one of
            // another redirector, or one a set removed while this waited, is
            // a 404 with nothing deleted.
            $this->lockRotator($rotatorId);
            $this->lockRule($rotatorId, $ruleId);

            $stmt = $this->prepare('DELETE FROM 202_rotator_rules_criteria WHERE rule_id = ?');
            $this->bind($stmt, 'i', $ruleId);
            $this->execute($stmt, 'Delete criteria failed');
            $stmt->close();

            $stmt = $this->prepare('DELETE FROM 202_rotator_rules_redirects WHERE rule_id = ?');
            $this->bind($stmt, 'i', $ruleId);
            $this->execute($stmt, 'Delete redirects failed');
            $stmt->close();

            $stmt = $this->prepare('DELETE FROM 202_rotator_rules WHERE id = ? AND rotator_id = ?');
            $this->bind($stmt, 'ii', $ruleId, $rotatorId);
            $this->execute($stmt, 'Delete rule failed');
            $deleted = $stmt->affected_rows;
            $stmt->close();
            if ($deleted !== 1) {
                throw new NotFoundException('Rule not found for rotator');
            }
        });
    }
}
