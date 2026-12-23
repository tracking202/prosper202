<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\PageRows;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\RequestFlag;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TimeBound;
use Prosper202\Agent\Journal;
use Prosper202\Database\Connection;

/** The agent journal (Prosper202\Agent\Journal), under /reports/journal. */
final class JournalController
{
    use AccountTimezone;
    use StatementHelpers;

    private const PARAMS = ['kind', 'status', 'time_from', 'time_to', 'q', 'tag', 'subject_type', 'subject_ref', 'agent', 'revenue_state', 'confirm_due', 'limit', 'offset'];
    private const EXPORT_PAGE = 1000;
    private const SUBJECT_TYPE = '/\A[a-z][a-z0-9_-]*\z/D';
    /** The most characters each text takes. */
    private const LENGTHS = [
        'title' => 200, 'body' => 16000, 'agent' => 64, 'subject_type' => 40, 'subject_ref' => 64,
        'hypothesis' => 4000, 'metric' => 64, 'expected' => 200, 'outcome' => 16000,
    ];
    private const NEVER_NULL = ['status', 'title', 'body', 'agent', 'tags', 'occurred_at'];
    private const EXPERIMENT_NEEDS = ['hypothesis', 'metric', 'expected', 'horizon_days'];

    private readonly Journal $journal;

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
        $this->journal = new Journal(new Connection($db));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function list(array $params): array
    {
        self::refuseUnknownParams($params, self::PARAMS);
        $filter = [];
        foreach (['kind', 'status', 'tag', 'subject_type', 'subject_ref', 'agent', 'revenue_state', 'q'] as $name) {
            if (array_key_exists($name, $params)) {
                if (!is_string($params[$name]) || trim($params[$name]) === '') {
                    throw new ValidationException('Invalid ' . $name, [$name => 'must be text, or left out']);
                }
                $filter[$name] = trim($params[$name]);
            }
        }
        $kinds = array_keys(Journal::STATUSES);
        self::oneOf($filter, 'kind', $kinds);
        self::oneOf($filter, 'status', isset($filter['kind']) ? Journal::STATUSES[$filter['kind']] : array_merge(...array_values(Journal::STATUSES)));
        if (isset($filter['subject_type']) && preg_match(self::SUBJECT_TYPE, $filter['subject_type']) !== 1) {
            throw new ValidationException('Invalid subject_type', ['subject_type' => 'must be a lower-case word, such as campaign']);
        }
        self::oneOf($filter, 'revenue_state', [Journal::PROVISIONAL, Journal::CONFIRMED]);
        [$from, $to] = TimeBound::window($params, fn (): string => $this->accountTimezone());
        $filter += array_filter(['from' => $from, 'to' => $to], static fn (?int $at): bool => $at !== null);
        if (RequestFlag::param($params, 'confirm_due', false)) {
            $filter['confirm_due'] = time();
        }
        if (isset($filter['q'])) {
            $words = preg_split('/\s+/u', $filter['q']);
            if ($words === false || count($words) > 10) {
                throw new ValidationException('Invalid q', ['q' => 'must be up to 10 words of valid text']);
            }
            $filter['words'] = $words;
            unset($filter['q']);
        }
        $limit = QueryInt::param($params, 'limit', 50, 1, 500, 'entries, the latest first');
        $offset = QueryInt::param($params, 'offset', 0, 0, 1000000, 'entries to pass over');
        [$page, $truncated] = PageRows::cut($this->journal->search($this->userId, $filter, PageRows::fetchLimit($limit), $offset), $limit);

        return ['data' => $page, 'truncated' => $truncated, 'pagination' => ['limit' => $limit, 'offset' => $offset]];
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        return ['data' => $this->found($id)];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['kind', ...array_keys(Journal::FIELDS)], 'a journal entry');
        $kind = $payload['kind'] ?? null;
        if (!is_string($kind) || !isset(Journal::STATUSES[$kind])) {
            throw new ValidationException('Invalid kind', ['kind' => 'must be one of ' . implode(', ', array_keys(Journal::STATUSES))]);
        }
        unset($payload['kind']);
        $now = time();
        $fields = $this->read($payload, $kind, null, $now) + [
            'status' => Journal::STATUSES[$kind][0], 'body' => '', 'agent' => '', 'tags' => '[]', 'occurred_at' => $now,
        ];
        $id = $this->journal->add($this->userId, $kind, $fields, $now);

        return ['data' => $this->found($id)];
    }

    /**
     * Change the fields sent and leave the rest.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(int $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, array_keys(Journal::FIELDS), 'a journal entry', ['kind' => 'cannot be changed: write a new entry with related_id']);
        $entry = $this->found($id);
        if ($payload === []) {
            throw new ValidationException('Nothing to change', ['status' => 'send at least one field to change']);
        }
        $now = time();
        $this->journal->change($this->userId, $id, $this->read($payload, (string) $entry['kind'], $entry, $now), $now);

        return ['data' => $this->found($id)];
    }

    /** @return array<string, mixed> */
    public function deletePreview(int $id): array
    {
        return ['data' => [
            'dry_run' => true, 'action' => 'delete', 'resource' => 'reports/journal', 'mode' => 'hard', 'record' => $this->found($id), 'cascade' => [],
        ]];
    }

    public function delete(int $id): void
    {
        if (!$this->journal->delete($this->userId, $id)) {
            throw new NotFoundException('No journal entry ' . $id . ' in this account');
        }
    }

    /**
     * The journal in the order it was written, a page at a time: next_after_id
     * is the after_id of the next page, null on the last.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function export(array $params): array
    {
        self::refuseUnknownParams($params, ['after_id']);
        $after = QueryInt::param($params, 'after_id', 0, 0, 4294967295, 'the last entry id you hold');
        $entries = $this->journal->export($this->userId, $after, self::EXPORT_PAGE + 1);
        $page = array_slice($entries, 0, self::EXPORT_PAGE);

        return ['data' => $page, 'export' => [
            'format' => 'prosper202-agent-journal', 'version' => 1,
            'next_after_id' => count($entries) > self::EXPORT_PAGE ? $page[self::EXPORT_PAGE - 1]['id'] : null,
        ]];
    }

    /**
     * The columns a body writes.
     *
     * @param array<array-key, mixed> $payload
     * @param array<string, mixed>|null $current null for a new entry
     * @return non-empty-array<string, int|string|null>
     */
    private function read(array $payload, string $kind, ?array $current, int $now): array
    {
        PayloadKeys::refuse(PayloadKeys::valueListErrors($payload, 'tags', 'tags', static fn (mixed $tag): ?string
            => is_string($tag) && preg_match('/\A[^\s"\\\\](?:[^"\\\\\p{Cc}]{0,38}[^\s"\\\\])?\z/u', $tag) === 1 ? null : 'must be text of 1 to 40 characters without quotes or backslashes'));
        $errors = [];
        if (is_string($payload['occurred_at'] ?? null)) {
            $payload['occurred_at'] = TimeBound::parse($payload, 'occurred_at', fn (): string => $this->accountTimezone());
        }
        if (count($payload['tags'] ?? []) > 20) {
            $errors['tags'] = 'must list at most 20';
        }
        foreach (self::LENGTHS as $field => $most) {
            $value = $payload[$field] ?? null;
            if ($value !== null && (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $most)) {
                $errors[$field] = 'must be text of at most ' . $most . ' characters';
            }
        }
        foreach (self::NEVER_NULL as $field) {
            if (array_key_exists($field, $payload) && $payload[$field] === null) {
                $errors[$field] = 'cannot be null';
            }
        }
        if (($current === null || array_key_exists('title', $payload)) && !isset($errors['title']) && trim((string) ($payload['title'] ?? '')) === '') {
            $errors['title'] = 'is required';
        }
        if (isset($payload['subject_type']) && !isset($errors['subject_type']) && preg_match(self::SUBJECT_TYPE, $payload['subject_type']) !== 1) {
            $errors['subject_type'] = 'must be a lower-case word, such as campaign';
        }
        if (isset($payload['status']) && !in_array($payload['status'], Journal::STATUSES[$kind], true)) {
            $errors['status'] = 'must be one of ' . implode(', ', Journal::STATUSES[$kind]) . ' for the kind ' . $kind;
        }
        foreach (['related_id' => [1, 4294967295], 'horizon_days' => [1, 365], 'occurred_at' => [1, $now + 86400]] as $field => [$least, $most]) {
            $value = $payload[$field] ?? null;
            if ($value !== null && (!is_int($value) || $value < $least || $value > $most)) {
                $errors[$field] = $field === 'occurred_at' ? 'must be a Unix time, not more than a day ahead' : "must be a whole number from $least to $most";
            }
        }
        if ($kind === 'experiment') {
            foreach (self::EXPERIMENT_NEEDS as $field) {
                if (($current === null || array_key_exists($field, $payload)) && in_array($payload[$field] ?? null, [null, ''], true)) {
                    $errors[$field] = 'is required for an experiment';
                }
            }
        }
        $errors += $this->revenueErrors($payload, $current, $now);
        if (
            isset($payload['related_id']) && !isset($errors['related_id'])
            && ($payload['related_id'] === ($current['id'] ?? null) || $this->journal->find($this->userId, $payload['related_id']) === null)
        ) {
            $errors['related_id'] = 'must be another entry of this account\'s journal';
        }
        PayloadKeys::refuse($errors);

        $fields = $payload;
        if (array_key_exists('tags', $payload)) {
            $fields['tags'] = Journal::tags(array_values(array_unique($payload['tags'])));
        }
        if (array_key_exists('revenue', $payload)) {
            $fields['revenue'] = $payload['revenue'] === null ? null : number_format((float) $payload['revenue'], 5, '.', '');
            // A new amount is provisional again until it is confirmed itself.
            $fields['revenue_state'] = $payload['revenue'] === null ? null : ($payload['revenue_state'] ?? Journal::PROVISIONAL);
            $fields['currency'] = $payload['revenue'] === null ? null : ($payload['currency'] ?? $current['currency'] ?? null);
        }

        return $fields;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @param array<string, mixed>|null $current
     * @return array<string, string>
     */
    private function revenueErrors(array $payload, ?array $current, int $now): array
    {
        $errors = [];
        $revenue = $payload['revenue'] ?? null;
        if ($revenue !== null && ((!is_int($revenue) && !is_float($revenue)) || abs($revenue) >= 1e12)) {
            $errors['revenue'] = 'must be a number';
        }
        $holds = array_key_exists('revenue', $payload) ? $revenue !== null : ($current['revenue'] ?? null) !== null;
        $currency = $payload['currency'] ?? null;
        if ($currency !== null && (!is_string($currency) || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1)) {
            $errors['currency'] = 'must be a three-letter currency code';
        } elseif ($holds && ($currency ?? $current['currency'] ?? null) === null) {
            $errors['currency'] = 'is required with revenue';
        } elseif (!$holds && $currency !== null) {
            $errors['currency'] = 'goes with revenue, and this entry has none';
        }
        if (!$holds) {
            return ($payload['revenue_state'] ?? null) === null ? $errors
                : $errors + ['revenue_state' => 'goes with revenue, and this entry has none'];
        }
        // What the entry will hold: a date moved later is held to the same wait.
        $state = $payload['revenue_state'] ?? (array_key_exists('revenue', $payload) ? Journal::PROVISIONAL : $current['revenue_state'] ?? null);
        if (
            (array_key_exists('revenue_state', $payload) && $payload['revenue_state'] === null)
            || !in_array($state, [Journal::PROVISIONAL, Journal::CONFIRMED], true)
        ) {
            $errors['revenue_state'] = 'must be provisional or confirmed while the entry has revenue';
        } elseif ($state === Journal::CONFIRMED) {
            $at = is_int($payload['occurred_at'] ?? null) ? $payload['occurred_at'] : (int) ($current['occurred_at'] ?? $now);
            $from = $at + Journal::CONFIRM_FROM * 86400;
            if ($now < $from) {
                $errors['revenue_state'] = 'can be confirmed ' . Journal::CONFIRM_FROM . ' days after the entry\'s date (on '
                    . gmdate('Y-m-d', $from) . '): until then a sale can still be reversed';
            }
        }

        return $errors;
    }

    /** @return array<string, mixed> */
    private function found(int $id): array
    {
        return $this->journal->find($this->userId, $id) ?? throw new NotFoundException('No journal entry ' . $id . ' in this account');
    }

    /**
     * @param array<string, mixed> $filter
     * @param list<string> $accepted
     */
    private static function oneOf(array $filter, string $name, array $accepted): void
    {
        if (isset($filter[$name]) && !in_array($filter[$name], $accepted, true)) {
            throw new ValidationException('Invalid ' . $name, [$name => 'must be one of ' . implode(', ', $accepted)]);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $accepted
     */
    private static function refuseUnknownParams(array $params, array $accepted): void
    {
        $errors = [];
        foreach (array_diff(array_map(strval(...), array_keys($params)), $accepted) as $key) {
            $errors[$key] = 'is not a parameter here. Accepted: ' . implode(', ', $accepted);
        }
        if ($errors !== []) {
            throw new ValidationException('Unknown parameter', $errors);
        }
    }
}
