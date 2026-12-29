<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\PageRows;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\RequestFlag;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TrackingBaseLookup;
use Prosper202\Click\ClickDeletionConflict;
use Prosper202\Click\ClickDeletionRefused;
use Prosper202\Click\ClickId;
use Prosper202\Database\Connection;
use Prosper202\Privacy\PersonData;
use Prosper202\Privacy\PrivacyRequests;

/**
 * What the account holds about one person: POST /privacy/export answers it,
 * POST /privacy/delete deletes it, GET /privacy/requests lists what was
 * asked and done. A person is named by a visitor id, a click id, the SHA-256
 * of their email, or a request they sent from the tracking domain's privacy
 * page.
 */
final class PrivacyController
{
    use StatementHelpers;
    use TrackingBaseLookup;

    /** Keys a caller is likely to send, and what to do instead. */
    private const EXPLAIN = [
        'email' => 'send email_sha256: the SHA-256 of the trimmed, lower-case address, in hex',
        'dry_run' => 'goes in the query string, not the body: POST /privacy/delete?dry_run=1',
    ];

    private readonly Connection $conn;
    private readonly PersonData $people;
    private readonly PrivacyRequests $requests;

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly string $actor,
        int $max = PersonData::MAX_CLICKS
    ) {
        $this->conn = new Connection($db);
        $this->people = new PersonData($this->conn, $max);
        $this->requests = new PrivacyRequests($this->conn);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function export(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [...PersonData::KINDS, 'include_linked'], 'a privacy request', self::EXPLAIN);
        $linked = RequestFlag::param($payload, 'include_linked', false);
        unset($payload['include_linked']);
        [$kind, $value, $row] = $this->subject($payload);
        $request = $this->begin(PrivacyRequests::EXPORT, $kind, $value, $row);
        try {
            $person = $this->person($kind, $value, $linked);
            $data = $this->records($person);
            $counts = ['clicks' => count($data['clicks']), 'conversions' => count($data['conversions']), 'customers' => count($data['customers'])];
            $this->requests->finish($this->userId, $request, $person['complete'] ? PrivacyRequests::DONE : PrivacyRequests::PARTIAL, $counts, time());
        } catch (\Throwable $e) {
            $this->failed($request);
            throw $e instanceof \Api\V3\HttpException ? $e : new DatabaseException('Privacy export failed', $e);
        }

        return ['data' => ['request_id' => $request, 'subject' => $kind, 'exported_at' => time(), 'complete' => $person['complete']]
            + ['counts' => $counts, 'left_out' => $person['left_out']] + $data + ($person['complete'] ? [] : ['note' => self::more('are in this export')])];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function delete(array $payload, bool $dryRun): array
    {
        PayloadKeys::refuseUnknown($payload, [...PersonData::KINDS, 'include_linked'], 'a privacy request', self::EXPLAIN);
        $linked = RequestFlag::param($payload, 'include_linked', false);
        unset($payload['include_linked']);
        [$kind, $value, $row] = $this->subject($payload);
        $answer = ['dry_run' => $dryRun, 'subject' => $kind];
        if ($dryRun) {
            try {
                $person = $this->person($kind, $value, $linked);
                $preview = $this->people->preview($this->userId, $person);
            } catch (\Throwable $e) {
                throw new DatabaseException('Privacy deletion: reading the person failed', $e);
            }

            return ['data' => $answer + ['complete' => $person['complete'], 'would_delete' => $preview['delete'],
                'click_ids' => $person['clicks'], 'customer_ids' => $person['customers'], 'left_out' => $person['left_out'], 'kept' => $preview['kept'],
                'note' => $person['complete'] ? self::NOTE : self::more('go in one request')]];
        }

        $request = $this->begin(PrivacyRequests::DELETE, $kind, $value, $row);
        set_time_limit(0);
        $wrote = false;
        try {
            $person = $this->person($kind, $value, $linked);
            if ($this->people->recordWaiting($this->userId, $person['clicks'])) {
                $person = $this->person($kind, $value, $linked);
            }
            $this->requests->keep($this->userId, $request, $person);
            $wrote = $person['clicks'] !== [] || $person['customers'] !== [] || $person['signals'] !== [];
            $filed = $this->filedUnder($kind, $value, $person);
            $done = $this->people->delete($this->userId, $person, fn (int $id) => $this->requests->customerDone($this->userId, $filed, $id));
            $person['stripped'] = array_values(array_unique([...$person['stripped'], ...$done['stripped']]));
            $this->requests->keep($this->userId, $request, ['customers' => $person['complete'] ? [] : $person['customers']] + $person);
            // Only a read that finds nothing more says the person is gone.
            $left = $this->person($kind, $value, $linked);
            $complete = $left['complete'] && $left['clicks'] === [] && $left['customers'] === [];
            if ($complete) {
                $this->people->forgetSignals($this->userId, $left['signals']);
                $this->requests->personDone($this->userId, $this->filedUnder($kind, $value, $left), $this->actor, time());
            } else {
                $this->requests->keep($this->userId, $request, $left);
            }
            $this->requests->finish($this->userId, $request, $complete ? PrivacyRequests::DONE : PrivacyRequests::PARTIAL, $done['delete'], time());
        } catch (\Throwable $e) {
            $this->failed($request);
            if ($e instanceof ClickDeletionConflict || $e instanceof ClickDeletionRefused) {
                throw new ConflictException($e->getMessage() . ' Part of the person\'s data may be deleted already: send the same request'
                    . ' again to delete the rest.', ['request_id' => $request], $e);
            }
            if (!$wrote) {
                throw new DatabaseException('Privacy deletion failed before anything was deleted', $e);
            }
            throw new WriteCommittedException('privacy', $e, 'The deletion stopped part way. What it deleted stays deleted; send the same'
                . ' request again to delete the rest.', ['request_id' => $request]);
        }

        return ['data' => $answer + ['request_id' => $request, 'complete' => $complete, 'deleted' => $done['delete'],
            'left_out' => $person['left_out'], 'kept' => $done['kept'],
            'note' => $complete ? self::NOTE : 'Not all of this person is deleted yet: one request takes ' . PersonData::MAX_CLICKS
                . ' clicks, and customer records go with the last of them. Send the same request again.']];
    }

    /**
     * Turn down requests visitors sent, a flood of them for example.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function dismiss(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['request_ids'], 'a dismissal');
        $ids = $payload['request_ids'] ?? null;
        $errors = !is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > PrivacyRequests::MAX_WAITING
            ? ['request_ids' => 'must be a list of 1 to ' . PrivacyRequests::MAX_WAITING . ' request ids, from GET /privacy/requests?state=received'] : [];
        $asked = [];
        foreach ($errors === [] ? $ids : [] as $i => $id) {
            $asked[] = ClickId::parse($id) ?? $errors['request_ids.' . $i] = 'must be a positive whole number';
        }
        if ($errors !== []) {
            throw new ValidationException('Invalid dismissal', $errors);
        }
        $asked = array_values(array_unique($asked));
        try {
            $done = $this->conn->transaction(fn (): array => $this->requests->dismiss($this->userId, $asked, $this->actor, time()));
        } catch (\Throwable $e) {
            throw new DatabaseException('Dismissing the requests failed, so none was dismissed', $e);
        }

        return ['data' => ['dismissed' => $done, 'not_waiting' => array_values(array_diff($asked, $done)),
            'note' => 'Nothing was deleted. Whoever sent these is opted out already and may ask again. not_waiting names requests that are not in state received, or not this account\'s.']];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function requests(array $params): array
    {
        $unknown = array_diff(array_keys($params), ['state', 'limit', 'offset']);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', array_fill_keys($unknown, 'takes state, limit and offset'));
        }
        $state = $params['state'] ?? null;
        if ($state !== null && !in_array($state, PrivacyRequests::STATES, true)) {
            throw new ValidationException('Invalid state', ['state' => 'must be one of ' . implode(', ', PrivacyRequests::STATES)]);
        }
        $limit = QueryInt::param($params, 'limit', 50, 1, 500, 'rows per page');
        $offset = QueryInt::param($params, 'offset', 0, 0, PHP_INT_MAX, 'rows to skip');
        try {
            [$rows, $truncated] = PageRows::cut($this->requests->list($this->userId, $state, PageRows::fetchLimit($limit), $offset), $limit);
        } catch (\Throwable $e) {
            throw new DatabaseException('Privacy requests could not be read', $e);
        }
        foreach ($rows as &$row) {
            foreach (['request_id', 'clicks', 'conversions', 'customers', 'requested_at'] as $column) {
                $row[$column] = (int) $row[$column];
            }
            $row['finished_at'] = $row['finished_at'] === null ? null : (int) $row['finished_at'];
        }
        unset($row);

        return ['data' => $rows, 'truncated' => $truncated, 'limit' => $limit, 'offset' => $offset,
            'visitor_page' => $this->trackingBaseUrl() . 'tracking202/static/privacy.php'];
    }

    private const NOTE = 'A person is the clicks of one browser cookie or one proved customer id, and that customer. left_out says what else may be theirs.'
        . ' What ad platforms, webhooks and backups already received is not reached from here.';

    private static function more(string $what): string
    {
        return 'This person has more than ' . PersonData::MAX_CLICKS . ' clicks; ' . PersonData::MAX_CLICKS . ' of them ' . $what . '.';
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{string, string, ?array<string, mixed>} the kind, its value (canonical) and, for a request_id, its row
     */
    private function subject(array $payload): array
    {
        $given = array_keys(array_filter($payload, static fn (mixed $v): bool => $v !== null));
        if (count($given) !== 1) {
            throw new ValidationException('Invalid privacy request', array_fill_keys(
                $given === [] ? ['visitor_id'] : $given,
                'send exactly one of ' . implode(', ', PersonData::KINDS) . ': the one thing that names the person'
            ));
        }
        $kind = (string) $given[0];
        $value = $payload[$kind];
        if ($kind === PersonData::CLICK_ID || $kind === PersonData::REQUEST_ID) {
            $id = ClickId::parse($value);
            if ($id === null) {
                throw new ValidationException("Invalid $kind", [$kind => 'must be a positive whole number']);
            }
            if ($kind === PersonData::CLICK_ID) {
                return [$kind, (string) $id, null];
            }
            $row = $this->requests->get($this->userId, $id);
            if ($row === null || $row['subject_kind'] !== PersonData::VISITOR_ID) {
                throw new NotFoundException('No visitor\'s privacy request has this id: see GET /privacy/requests');
            }

            if ($row['state'] === PrivacyRequests::DISMISSED) {
                throw new ConflictException('This request was dismissed, and what it named is no longer kept. Name the person another way.');
            }

            return [$kind, (string) $row['subject_hash'], $row];
        }
        $length = $kind === PersonData::VISITOR_ID ? 32 : 64;
        if (!is_string($value) || preg_match('/^[0-9a-f]{' . $length . '}$/D', $value = strtolower(trim($value))) !== 1) {
            throw new ValidationException("Invalid $kind", [$kind => $kind === PersonData::VISITOR_ID
                ? 'must be the p202vid cookie: 32 hex characters, which the tracking domain\'s privacy page shows the visitor'
                : 'must be the SHA-256 of the trimmed, lower-case address: 64 hex characters']);
        }

        return [$kind, $value, null];
    }

    /** @param array<string, mixed>|null $row the visitor's own request, taken over when it asked for this */
    private function begin(string $action, string $kind, string $value, ?array $row): int
    {
        try {
            if ($row !== null && $row['action'] === $action && $row['source'] === 'visitor' && $row['state'] !== PrivacyRequests::DONE) {
                if (!$this->requests->take($this->userId, (int) $row['request_id'], $this->actor, time())) {
                    throw new ConflictException('This request is being carried out already. Read it with GET /privacy/requests.');
                }

                return (int) $row['request_id'];
            }
            return $this->requests->start(
                $this->userId,
                $action,
                'api',
                $this->actor,
                $row !== null ? PersonData::VISITOR_ID : $kind,
                $this->hashes($kind, $value)[0],
                time()
            );
        } catch (ConflictException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DatabaseException('The privacy request could not be recorded, so nothing was done', $e);
        }
    }

    /** @return non-empty-list<string> */
    private function hashes(string $kind, string $value): array
    {
        return $kind === PersonData::REQUEST_ID ? [$value] : $this->requests->subjectHashes($this->userId, $kind, $value);
    }

    /**
     * The hashes requests about this person are filed under: what was sent,
     * and the browser cookies found, which their own requests name.
     *
     * @param array{signals: list<string>} $person
     * @return non-empty-list<string>
     */
    private function filedUnder(string $kind, string $value, array $person): array
    {
        $hashes = $this->hashes($kind, $value);
        foreach ($person['signals'] as $signal) {
            if (str_starts_with($signal, 'vid:')) {
                $hashes[] = substr($signal, 4);
            }
        }

        return array_values(array_unique($hashes));
    }

    /**
     * The person, with what an earlier deletion left and what their own
     * request held before opting out took the links apart.
     *
     * @return array{clicks: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>, complete: bool, all: list<int>,
     *         left_out: list<array{what: string, count: int, ids: list<int>, why: string}>}
     */
    private function person(string $kind, string $value, bool $linked): array
    {
        $hashes = $this->hashes($kind, $value);
        do {
            $asked = $hashes;
            $known = $this->requests->kept($this->userId, $asked);
            $person = $this->people->find($this->userId, $kind, $value, $known, $linked);
            $hashes = $this->filedUnder($kind, $value, $person);
        } while (array_diff($hashes, $asked) !== []);
        if ($known['more'] > 0) {
            $person['left_out'][] = ['what' => 'clicks', 'count' => $known['more'], 'ids' => [],
                'why' => 'the visitor had more visits than their request could list, and opting out removed the link to the rest'];
        }

        return $person;
    }

    private function failed(int $request): void
    {
        try {
            $this->requests->finish($this->userId, $request, PrivacyRequests::FAILED, [], time());
        } catch (\Throwable $e) {
            error_log('p202 privacy: request ' . $request . ' failed and could not be marked so: ' . $e->getMessage());
        }
    }

    /**
     * @param array{clicks: list<int>, customers: list<int>} $person
     * @return array<string, list<array<string, mixed>>>
     */
    private function records(array $person): array
    {
        $data = array_fill_keys(
            ['clicks', 'conversions', 'hashed_contacts', 'consent', 'identity', 'app_installs', 'customers'],
            []
        );
        $clicks = new ClicksController($this->db, $this->userId);
        foreach ($person['clicks'] as $clickId) {
            $data['clicks'][] = $clicks->get($clickId)['data'];
        }
        if ($person['clicks'] !== []) {
            $in = implode(',', $person['clicks']);
            $data['conversions'] = $this->rows('SELECT conv_id, click_id, transaction_id, campaign_id, click_payout, currency, click_time, conv_time,'
                . " ip, user_agent, customer_id, source, event_name, consent_state, deleted FROM 202_conversion_logs WHERE user_id = ? AND click_id IN ($in) ORDER BY conv_id");
            $data['hashed_contacts'] = $this->rows('SELECT h.conv_id, h.kind, LOWER(HEX(h.digest)) AS sha256'
                . ' FROM 202_conversion_contact_hashes AS h'
                . ' JOIN 202_conversion_logs AS cl ON cl.conv_id = h.conv_id AND cl.user_id = h.user_id'
                . " WHERE h.user_id = ? AND cl.click_id IN ($in) ORDER BY h.conv_id, h.kind, h.position");
            $data['consent'] = $this->rows('SELECT click_id, choice, source, created_at FROM 202_consent_records'
                . " WHERE user_id = ? AND click_id IN ($in) ORDER BY consent_record_id");
            $data['identity'] = $this->rows('SELECT cv.click_id, cv.visitor_key, o.signal_type, o.observed_at FROM 202_clicks_visitor AS cv'
                . " LEFT JOIN 202_identity_observations AS o ON o.click_id = cv.click_id WHERE cv.user_id = ? AND cv.click_id IN ($in)"
                . ' ORDER BY cv.click_id, o.signal_type');
            $data['app_installs'] = $this->rows('SELECT install_uuid, click_id, store, app_version, os_version, first_open_at, received_at, remote_ip'
                . " FROM 202_app_installs WHERE user_id = ? AND click_id IN ($in) ORDER BY install_row_id");
        }
        $ltv = new LtvController($this->db, $this->userId);
        foreach ($person['customers'] as $id) {
            $data['customers'][] = $ltv->customerDetail($id)['data'] + [
                'revenue_events' => $this->rows('SELECT event_id, event_type, amount, currency, occurred_at, source, click_id, transaction_id'
                    . " FROM 202_revenue_events WHERE user_id = ? AND customer_id = $id ORDER BY event_id"),
                'engagement_events' => $this->rows('SELECT event_name, source, click_id, event_value, occurred_at'
                    . " FROM 202_engagement_events WHERE user_id = ? AND customer_id = $id ORDER BY engagement_id"),
            ];
        }

        return $data;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'i', [$this->userId]);

        return array_map(static fn (array $row): array => \Api\V3\Support\ResponseSanitizer::cleanRowFields($row, array_keys($row)), $this->conn->fetchAll($stmt));
    }
}
