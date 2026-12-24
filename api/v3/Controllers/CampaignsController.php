<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Controller;

class CampaignsController extends Controller
{
    protected function tableName(): string { return '202_aff_campaigns'; }
    protected function primaryKey(): string { return 'aff_campaign_id'; }

    #[\Override]
    protected function libraryResource(): ?string
    {
        return 'campaigns';
    }

    #[\Override]
    protected function listSearchColumns(): array
    {
        return ['aff_campaign_name'];
    }

    #[\Override]
    protected function listSortFields(): array
    {
        return [
            'aff_campaign_id' => 'aff_campaign_id',
            'aff_campaign_name' => 'aff_campaign_name',
            'aff_campaign_payout' => 'aff_campaign_payout',
            'aff_network_id' => 'aff_network_id',
        ];
    }

    protected function deletedColumn(): ?string { return 'aff_campaign_deleted'; }

    /** What the overview takes from the list, and from the reports. */
    private const array OVERVIEW_PARAMS = ['q', 'filter', 'sort', 'sort_dir', 'limit', 'offset', 'time_from', 'time_to', 'period', 'show'];

    /**
     * GET /campaigns/overview: the campaigns the list answers for the same
     * `q` and `filter[...]`, each with its figures for the window as the
     * campaign breakdown computes them, all 0 for one with no clicks in it.
     * It sorts by the list's fields and by any figure.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function overview(array $params): array
    {
        // filter[...] is a list, which rejectUnknown() refuses; listConditions() reads it.
        \Api\V3\Support\ReportFilter::rejectUnknown(array_diff_key($params, ['filter' => 1]), self::OVERVIEW_PARAMS);
        $limit = \Api\V3\Support\QueryInt::param($params, 'limit', 50, 1, 500, 'rows per page');
        $offset = \Api\V3\Support\QueryInt::param($params, 'offset', 0, 0, PHP_INT_MAX, 'rows to skip');
        [$where, $binds, $types] = $this->listConditions($params);
        $sortable = $this->listSortFields();
        foreach (ReportsController::metricFields() as $metric) {
            // A campaign with no clicks has no row of figures: it sorts as the 0 it answers.
            $sortable[$metric] = "COALESCE($metric, 0)";
        }
        $orderBy = \Api\V3\Support\ListQuery::orderBy($params, $sortable, $this->primaryKey()) ?? $this->listOrderBy();

        $figures = (new ReportsController($this->db, $this->userId))
            ->campaignFigures(array_intersect_key($params, array_flip(['time_from', 'time_to', 'period', 'show'])));
        $this->beforeListRead();

        $whereClause = implode(' AND ', $where);
        $stmt = $this->prepare("SELECT COUNT(*) AS total FROM 202_aff_campaigns WHERE $whereClause");
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Campaign count failed');
        $total = (int) ($this->resultOf($stmt, 'Campaign count failed')->fetch_assoc()['total']
            ?? throw new \Api\V3\Exception\DatabaseException('Campaign count returned no row'));
        $stmt->close();

        $columns = implode(', ', $this->selectColumns());
        $stmt = $this->prepare("SELECT $columns, " . implode(', ', ReportsController::metricFields()) . "
            FROM 202_aff_campaigns
            LEFT JOIN ({$figures['sql']}) figures ON figures.figures_campaign_id = aff_campaign_id
            WHERE $whereClause
            ORDER BY $orderBy
            LIMIT ? OFFSET ?");
        $this->bind($stmt, $figures['types'] . $types . 'ii', ...[...$figures['binds'], ...$binds, \Api\V3\Support\PageRows::fetchLimit($limit), $offset]);
        $this->execute($stmt, 'Campaign overview failed');
        $result = $this->resultOf($stmt, 'Campaign overview failed');
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $metrics = ReportsController::typedMetrics($row);
            $rows[] = $this->withVersionMetadata(array_diff_key($row, $metrics)) + $metrics;
        }
        $stmt->close();
        [$rows, $truncated] = \Api\V3\Support\PageRows::cut($rows, $limit);

        return [
            'data' => $rows,
            'truncated' => $truncated,
            'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset],
        ] + $figures['answer'];
    }

    protected function fields(): array
    {
        return [
            'aff_campaign_name'            => ['type' => 's', 'required' => true, 'max_length' => 50],
            'aff_campaign_url'             => ['type' => 's', 'required' => true, 'max_length' => 2048],
            'aff_campaign_url_2'           => ['type' => 's', 'nullable' => true, 'max_length' => 2048],
            'aff_campaign_url_3'           => ['type' => 's', 'nullable' => true, 'max_length' => 2048],
            'aff_campaign_url_4'           => ['type' => 's', 'nullable' => true, 'max_length' => 2048],
            'aff_campaign_url_5'           => ['type' => 's', 'nullable' => true, 'max_length' => 2048],
            'aff_campaign_payout'          => ['type' => 'd', 'required' => true, 'range' => [-999999.99, 999999.99]],
            'aff_campaign_currency'        => ['type' => 's', 'max_length' => 3],
            'aff_campaign_foreign_payout'  => ['type' => 'd', 'default' => 0, 'range' => [-999999.99, 999999.99]],
            'aff_network_id'               => ['type' => 'i', 'required' => true, 'range' => self::MEDIUMINT_UNSIGNED],
            'aff_campaign_cloaking'        => ['type' => 'i', 'range' => self::TINYINT],
            'aff_campaign_rotate'          => ['type' => 'i', 'range' => self::TINYINT],
            // How a click's conversions roll up into its value: the latest
            // one's payout (replace) or their sum (accumulate).
            'payout_mode'                  => ['type' => 's', 'allowed' => ['replace', 'accumulate']],
            // Whether this campaign's clicks carry identity signals (the
            // p202vid cookie, p202lpid, signed customer ids). Compared as the
            // exact string before any cast, so 1.5 or "1e0" is refused rather
            // than read as 1 (CLAUDE.md #18).
            'identity_signals'             => ['type' => 's', 'allowed' => ['0', '1']],
            // The Android app this campaign's store links install (plan
            // §5.4): an install of another app on its click is
            // foreign_click. Written only through create()/update() below,
            // which read the raw value; null or 0 unlinks.
            'app_registration_id'          => ['type' => 'i', 'readonly' => true],
            // The campaign's attribution model, overriding the account's
            // default (Setup > Campaigns > Attribution model): one of the
            // caller's own models, or null/0 for the default. Written, like
            // the app link, only through create()/update() below.
            'attribution_model_id'         => ['type' => 'i', 'readonly' => true],
            // The id advanced landing-page code and go.php carry (acip=…),
            // set by afterCreate() the way the setup page sets it.
            'aff_campaign_id_public'       => ['type' => 'i', 'readonly' => true],
        ];
    }

    #[\Override]
    protected function handledKeys(): array
    {
        return ['app_registration_id', 'attribution_model_id'];
    }

    /**
     * The validated links a create or an update is carrying to
     * beforeCreate()/beforeUpdate(): column => id, or null to unlink.
     *
     * @var array<string, ?int>
     */
    private array $pendingLinks = [];

    /**
     * The links in a payload, each read from its raw value and checked.
     *
     * @param array<string, mixed> $payload
     * @return array<string, ?int>
     */
    private function linksIn(array $payload): array
    {
        $links = [];
        if (array_key_exists('app_registration_id', $payload)) {
            $links['app_registration_id'] = $this->registrationLink($payload['app_registration_id']);
        }
        if (array_key_exists('attribution_model_id', $payload)) {
            $links['attribution_model_id'] = $this->attributionModelLink($payload['attribution_model_id']);
        }

        return $links;
    }

    #[\Override]
    public function create(array $payload): array
    {
        return $this->withLinksPending($payload, parent::create(...));
    }

    #[\Override]
    protected function createPreview(array $payload): array
    {
        $record = $this->withLinksPending($payload, parent::createPreview(...));
        // A TINYINT column a body writes as '0' or '1': the record answers a number.
        if (isset($record['identity_signals'])) {
            $record['identity_signals'] = (int) $record['identity_signals'];
        }

        return $record;
    }

    /**
     * The links are read here and written through beforeCreate(); $create
     * sees only the fields the base writes, so it refuses any other key (a
     * read-only one included) rather than this controller having to.
     *
     * @param array<string, mixed> $payload
     * @param callable(array<string, mixed>): array<string, mixed> $create
     * @return array<string, mixed>
     */
    private function withLinksPending(array $payload, callable $create): array
    {
        $this->pendingLinks = $this->linksIn($payload);
        try {
            return $create(array_diff_key($payload, $this->pendingLinks));
        } finally {
            $this->pendingLinks = [];
        }
    }

    /** What a clone's name ends with when the request gives none. */
    private const string CLONE_SUFFIX = ' (Clone)';

    private const array CLONE_KEYS = ['aff_campaign_name', 'source_version'];

    /**
     * POST /campaigns/{id}/clone: a new campaign with every setting of
     * this one that a create can write, under the name in the body or the
     * source's name with " (Clone)" after it, cut to fit the name's limit.
     * The clicks, trackers, landing pages, goals and unit economics stay
     * with the source. The source is read and the clone written in one
     * transaction. A body with the source_version of a preview is a clone of
     * that version, and a 409 once the source has another.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function cloneCampaign(int $id, array $payload, bool $dryRun): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, self::CLONE_KEYS, 'a campaign clone');
        self::refuseUnreadableVersion($payload);
        if ($dryRun) {
            $source = $this->cloneSource($id);

            return ['data' => [
                'dry_run' => true,
                'action' => 'clone',
                'resource' => 'campaigns',
                'source_id' => $id,
                'source_version' => $source['version'],
                'record' => $this->createPreview($this->clonePayload($source, $payload)),
            ]];
        }

        // The repair is an UPDATE over every campaign of the account; in the
        // transaction it would wait on, and deadlock with, another clone's row.
        $this->publicIdsRepaired = true;
        try {
            return $this->allOrNothing(fn (): array => $this->create($this->clonePayload($this->cloneSource($id), $payload)));
        } finally {
            $this->publicIdsRepaired = false;
        }
    }

    /**
     * A clone's body as a proposal keeps it: naming the version of the
     * source it was made from, so that applying it later copies what was
     * proposed or nothing. A version the body already names is kept.
     *
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    public function pinnedClone(int $id, array $payload): array
    {
        \Api\V3\Support\PayloadKeys::refuseUnknown($payload, self::CLONE_KEYS, 'a campaign clone');
        self::refuseUnreadableVersion($payload);

        return $payload + ['source_version' => $this->cloneSource($id)['version']];
    }

    /** @param array<array-key, mixed> $payload */
    private static function refuseUnreadableVersion(array $payload): void
    {
        if (
            array_key_exists('source_version', $payload)
            && (!is_string($payload['source_version']) || preg_match('/^[0-9a-f]{40}$/D', $payload['source_version']) !== 1)
        ) {
            throw new \Api\V3\Exception\ValidationException('Validation failed', [
                'source_version' => "Field 'source_version' must be the campaign's version as GET /campaigns/{id} or the dry run answers it;"
                    . ' omit it to copy the campaign as it is now',
            ]);
        }
    }

    /**
     * The campaign a clone is made from, with its version. Read as GET reads
     * it: a public id given by a later GET would change the version.
     *
     * @return array<string, mixed>
     */
    private function cloneSource(int $id): array
    {
        try {
            return (array) $this->get($id)['data'];
        } catch (\Api\V3\Exception\NotFoundException) {
            // Named, so a client can tell it from a server without this route.
            throw new \Api\V3\Exception\NotFoundException("Campaign $id not found");
        }
    }

    /**
     * The create body of $source's clone.
     *
     * @param array<string, mixed> $source
     * @param array<array-key, mixed> $payload the request's body
     * @return array<string, mixed>
     */
    private function clonePayload(array $source, array $payload): array
    {
        if (array_key_exists('source_version', $payload) && $payload['source_version'] !== $source['version']) {
            throw (new \Api\V3\Exception\ConflictException(
                "Campaign {$source['aff_campaign_id']} changed after this clone was previewed; nothing was created",
                [
                    'campaign_id' => (int) $source['aff_campaign_id'],
                    'source_version' => $payload['source_version'],
                    'current_version' => $source['version'],
                    'diff_hint' => 'Preview the clone again (dry_run=1) and send that source_version, or stage it again.',
                ]
            ))->coded(\Api\V3\ErrorCode::VERSION_CONFLICT);
        }
        $copied = [...array_keys($this->fields()), ...$this->handledKeys()];
        $body = array_intersect_key($source, array_flip(array_diff($copied, array_diff($this->readOnlyKeys(), $this->handledKeys()))));
        if (array_key_exists('aff_campaign_name', $payload)) {
            if ($payload['aff_campaign_name'] === '') {
                throw new \Api\V3\Exception\ValidationException('Validation failed', [
                    'aff_campaign_name' => "Field 'aff_campaign_name' cannot be empty: send the clone's name, or omit it for the source's name with \""
                        . self::CLONE_SUFFIX . '" after it',
                ]);
            }
            $body['aff_campaign_name'] = $payload['aff_campaign_name'];
        } else {
            $room = $this->fields()['aff_campaign_name']['max_length'] - mb_strlen(self::CLONE_SUFFIX);
            $body['aff_campaign_name'] = rtrim(mb_substr((string) $source['aff_campaign_name'], 0, $room)) . self::CLONE_SUFFIX;
        }

        return $body;
    }

    /** Set while a clone's transaction is open: the reads in it leave the account's other campaigns alone. */
    private bool $publicIdsRepaired = false;

    #[\Override]
    protected function beforeCreate(array $payload): array
    {
        $extras = [
            'aff_campaign_time'      => ['type' => 'i', 'value' => time()],
        ];
        // A campaign is in the account's currency unless the request says
        // another: the column's default (USD) is no account's choice
        // (CampaignCurrency::paidIn()).
        if (!array_key_exists('aff_campaign_currency', $payload) || $payload['aff_campaign_currency'] === null || $payload['aff_campaign_currency'] === '') {
            $account = \Prosper202\Conversion\Ledger\RowCurrency::ofAccount(new \Prosper202\Database\Connection($this->db), $this->userId);
            if ($account !== \Prosper202\Conversion\Ledger\RowCurrency::UNKNOWN) {
                $extras['aff_campaign_currency'] = ['type' => 's', 'value' => $account];
            }
        }
        foreach ($this->pendingLinks as $column => $value) {
            $extras[$column] = ['type' => 'i', 'value' => $value];
        }

        return $extras;
    }

    /**
     * The public id: the setup page's rand-id-rand, unique by construction.
     * It was a random 8-digit number, which go.php resolves across every
     * account, so two campaigns could share one.
     */
    #[\Override]
    protected function afterCreate(int $insertId, array $payload): void
    {
        $this->assignPublicId('aff_campaign_id_public', $insertId);
    }

    /** A list repairs the account's id-less rows once its request has been checked. */
    #[\Override]
    protected function beforeListRead(): void
    {
        $this->repairMissingPublicIds();
    }

    #[\Override]
    public function get(int|string $id): array
    {
        $this->repairMissingPublicIds();
        return parent::get($id);
    }

    /**
     * A campaign with no public id cannot be tracked: go.php and the
     * advanced landing-page code carry acip=<public id>, and the offer
     * redirects resolve the campaign by it. The setup page gives a new
     * campaign one with an UPDATE after its INSERT (aff_campaigns.php), so a
     * campaign whose UPDATE failed, or one from before the column was
     * filled, has none — NULL, or 0, which is no id either: 0 is not a
     * rand-id-rand, and every campaign holding it would answer acip=0.
     *
     * The landing-page code endpoint gave such a campaign one when it named
     * it (SetupCodeController), and the API's own reads did not, so the
     * campaign the API listed had no id to put in a link. Like
     * LandingPagesController::repairMissingPublicIds(), every read here gives
     * this account's id-less campaigns the setup page's form first (a random
     * digit, the row id, a random digit — unique by construction — with a
     * leading digit that keeps it inside INT UNSIGNED): one indexed UPDATE, a
     * no-op once every campaign has one. A campaign that has an id is never
     * touched.
     *
     * Public for the landing-page code (SetupCodeController), which writes
     * the campaign's public id into every outbound link it builds.
     */
    public function repairMissingPublicIds(): void
    {
        if ($this->publicIdsRepaired) {
            return;
        }
        $stmt = $this->prepare(
            'UPDATE 202_aff_campaigns
             SET aff_campaign_id_public = CAST(CONCAT(
                 FLOOR(1 + RAND() * IF(aff_campaign_id >= 10000000, 4, 9)), aff_campaign_id, FLOOR(1 + RAND() * 9)
             ) AS UNSIGNED)
             WHERE user_id = ? AND (aff_campaign_id_public IS NULL OR aff_campaign_id_public = 0)'
        );
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Campaign public id repair failed');
        $stmt->close();
    }

    #[\Override]
    public function update(int|string $id, array $payload): array
    {
        $before = $this->categoryOf($this->get($id));
        $links = $this->linksIn($payload);
        if ($links === []) {
            return $this->queueRollupIfMoved($id, $before, parent::update($id, $payload));
        }
        foreach (array_keys($links) as $column) {
            unset($payload[$column]);
        }

        if ($payload !== []) {
            // One UPDATE: the other fields and the links together, through
            // beforeUpdate(). The base records the change after it, so the
            // change feed's record carries the links as written — a separate
            // link UPDATE after parent::update() left the feed holding the
            // old link for good. A payload the base refuses changes nothing.
            $this->pendingLinks = $links;
            try {
                return $this->queueRollupIfMoved($id, $before, parent::update($id, $payload));
            } catch (\Api\V3\Exception\NothingToUpdateException) {
                // The rest of the body is read-only values the campaign
                // already holds (a GET body sent back with a new link), which
                // the base checked: the links are the whole write.
            } finally {
                $this->pendingLinks = [];
            }
        }

        // The links alone: the base refuses a payload with no writable field,
        // so they are their own UPDATE — with the base's preconditions
        // (ownership, If-Match) and its change record. No transaction of its
        // own: bulk-upsert already wraps this call in one, inside which
        // Connection::transaction() refuses to begin (a nested begin commits
        // the outer, CLAUDE.md #13).
        $current = $this->get($id);
        $this->assertIfMatchSatisfied((array)$current['data']);
        // The column names come from linksIn(), never from the request.
        $sets = implode(', ', array_map(static fn (string $column): string => "$column = ?", array_keys($links)));
        $stmt = $this->prepare("UPDATE 202_aff_campaigns SET $sets WHERE aff_campaign_id = ? AND user_id = ?");
        $campaignId = (int)$id;
        $this->bind($stmt, str_repeat('i', count($links)) . 'ii', ...[...array_values($links), $campaignId, $this->userId]);
        $this->execute($stmt, 'Campaign link failed');
        $stmt->close();

        // As in the base update(): the write has landed, so a later failure
        // must not read as "the update did not happen".
        try {
            $updated = $this->get($id);
            $this->recordChange('update', (array)$updated['data']);
        } catch (\Throwable $e) {
            throw new \Api\V3\Exception\WriteCommittedException('campaign', $e);
        }

        return $this->queueRollupIfMoved($id, $before, $updated);
    }

    /** @param array<string, mixed> $record a get() answer */
    private function categoryOf(array $record): int
    {
        return (int) (((array) $record['data'])['aff_network_id'] ?? 0);
    }

    /**
     * A campaign moved to another category queues its clicks' report rows
     * for the cron job to roll up again: the rows keep the category they
     * were rolled up under, and the readers filter and group by it
     * (Prosper202\DataEngine\RollupRefresh). The update has landed, so a
     * queue that fails is reported as landed (CLAUDE.md #13).
     *
     * @param array<string, mixed> $updated
     * @return array<string, mixed>
     */
    private function queueRollupIfMoved(int|string $id, int $before, array $updated): array
    {
        if ($this->categoryOf($updated) === $before) {
            return $updated;
        }
        try {
            $conn = new \Prosper202\Database\Connection($this->db);
            \Prosper202\DataEngine\RollupRefresh::campaign($conn, $this->userId, (int) $id, time());
        } catch (\Throwable $e) {
            throw new \Api\V3\Exception\WriteCommittedException('campaign', $e);
        }

        return $updated;
    }

    #[\Override]
    protected function beforeUpdate(int|string $id, array $payload): array
    {
        $extras = [];
        foreach ($this->pendingLinks as $column => $value) {
            $extras[$column] = ['type' => 'i', 'value' => $value];
        }

        return $extras;
    }

    /**
     * Put each campaign's current state in the change feed, for a write that
     * changed it from outside this controller: a registration delete and a
     * user purge unlink every campaign linked to the registrations they
     * remove, with an UPDATE of their own. Call it after that write has
     * committed. A campaign that is deleted, or no longer this user's, is
     * not in the feed and is skipped.
     *
     * @param list<int> $campaignIds
     */
    public function recordLinkChanges(array $campaignIds): void
    {
        foreach ($campaignIds as $campaignId) {
            try {
                $record = (array)$this->get($campaignId)['data'];
            } catch (\Api\V3\Exception\NotFoundException) {
                continue;
            }
            $this->recordChange('update', $record);
        }
    }

    /**
     * The attribution model a campaign may name, read from the RAW value as
     * the setup page reads it: null, 0 or '' is the account's default model;
     * otherwise a canonical positive id naming one of the caller's own
     * models (ModelRepository::row, which the page uses). Anything else is a
     * 422, never a cast to some other id.
     */
    private function attributionModelLink(mixed $raw): ?int
    {
        if ($raw === null || $raw === 0 || $raw === '0' || $raw === '') {
            return null;
        }
        $text = is_int($raw) ? (string)$raw : (is_string($raw) ? $raw : null);
        if ($text === null || preg_match('/^[1-9][0-9]{0,9}$/D', $text) !== 1 || (int)$text > 2147483647) {
            throw new \Api\V3\Exception\ValidationException('Invalid attribution_model_id', [
                'attribution_model_id' => 'must be one of your attribution model ids (GET /attribution/models), or null for the account default',
            ]);
        }
        $modelId = (int)$text;
        $model = (new \Prosper202\Attribution\ModelRepository(new \Prosper202\Database\Connection($this->db)))->row($this->userId, $modelId);
        if ($model === null) {
            throw new \Api\V3\Exception\ValidationException('Unknown attribution model', [
                'attribution_model_id' => 'model ' . $modelId . ' is not one of yours (GET /attribution/models lists them)',
            ]);
        }

        return $modelId;
    }

    /**
     * The registration a campaign may be linked to, read from the RAW value
     * before anything casts it (CLAUDE.md #18): null or 0 unlinks; otherwise
     * a canonical positive id (a JSON integer or its digits) naming one of
     * the caller's own ANDROID registrations. Anything else is a 422, never
     * a cast to some other id.
     */
    private function registrationLink(mixed $raw): ?int
    {
        if ($raw === null || $raw === 0 || $raw === '0') {
            return null;
        }
        $text = is_int($raw) ? (string)$raw : (is_string($raw) ? $raw : null);
        if ($text === null || preg_match('/^[1-9][0-9]{0,9}$/D', $text) !== 1 || (int)$text > 4294967295) {
            throw new \Api\V3\Exception\ValidationException('Invalid app_registration_id', [
                'app_registration_id' => 'must be an Android registration id from GET /apps?platform=android, or null to unlink',
            ]);
        }
        $registrationId = (int)$text;
        $stmt = $this->prepare('SELECT platform FROM 202_app_registrations WHERE registration_id = ? AND user_id = ? LIMIT 1');
        $this->bind($stmt, 'ii', $registrationId, $this->userId);
        $this->execute($stmt, 'Registration lookup failed');
        $result = $stmt->get_result();
        if ($result === false) {
            $stmt->close();
            throw new \Api\V3\Exception\DatabaseException('Registration lookup failed');
        }
        $row = $result->fetch_assoc();
        $stmt->close();
        if (!is_array($row)) {
            throw new \Api\V3\Exception\ValidationException('Unknown app registration', [
                'app_registration_id' => 'registration ' . $registrationId . ' is not one of yours (GET /apps lists them)',
            ]);
        }
        if ((string)$row['platform'] !== \Api\V3\Apps\AppIdentity::ANDROID) {
            throw new \Api\V3\Exception\ValidationException('Not an Android app', [
                'app_registration_id' => 'registration ' . $registrationId . ' is an iOS app; a campaign links the Android app its store links install',
            ]);
        }

        return $registrationId;
    }
}
