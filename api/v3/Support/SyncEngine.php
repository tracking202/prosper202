<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\RemoteApiException;
use Api\V3\Exception\SyncException;
use Api\V3\Exception\SyncRecordException;
use Api\V3\Exception\ValidationException;
use Prosper202\Http\HttpUrlPrefix;
use Prosper202\Rotator\Criterion;

class SyncEngine
{
    /** The criterion the redirects read as every visitor, as a rule with none is read. */
    private const array EVERY_VISITOR = ['type' => 'country', 'statement' => 'is', 'value' => 'ALL'];

    private const array ENTITY_ENDPOINTS = [
        'aff-networks' => 'aff-networks',
        'ppc-networks' => 'ppc-networks',
        'ppc-accounts' => 'ppc-accounts',
        'campaigns' => 'campaigns',
        'landing-pages' => 'landing-pages',
        'text-ads' => 'text-ads',
        'rotators' => 'rotators',
        'trackers' => 'trackers',
    ];

    /** Why a sync takes no updated_since, said by the job request's 422 and by a queued job that carries one. */
    public const string UPDATED_SINCE_REFUSAL = 'A sync cannot be limited by update time: the records it carries keep none, so no list can be filtered by one. '
        . 'Send "incremental": true instead, which skips the records unchanged since the last sync of this pair.';

    private const array DEPENDENCY_ORDER = [
        'aff-networks',
        'ppc-networks',
        'ppc-accounts',
        'campaigns',
        'landing-pages',
        'text-ads',
        'rotators',
        'trackers',
    ];

    private const array ENTITY_ID_FIELDS = [
        'aff-networks' => ['aff_network_id', 'id'],
        'ppc-networks' => ['ppc_network_id', 'id'],
        'ppc-accounts' => ['ppc_account_id', 'id'],
        'campaigns' => ['aff_campaign_id', 'id'],
        'landing-pages' => ['landing_page_id', 'id'],
        'text-ads' => ['text_ad_id', 'id'],
        'rotators' => ['id'],
        'trackers' => ['tracker_id', 'id'],
    ];

    /** What naturalKeyForEntity() matches each entity by, as an error names it. */
    private const array NATURAL_KEY_FIELDS = [
        'aff-networks' => 'aff_network_name',
        'ppc-networks' => 'ppc_network_name',
        'ppc-accounts' => 'ppc_account_name',
        'campaigns' => 'aff_campaign_name',
        'landing-pages' => 'landing_page_url',
        'text-ads' => 'text_ad_name',
        'rotators' => 'public_id',
        'trackers' => 'tracker_id_public (or, for a tracker with none, its campaign, ppc account, landing page, text ad, rotator, click_cpc, click_cpa and click_cloaking)',
    ];

    private const array FK_DEPENDENCIES = [
        'ppc-accounts' => [
            'ppc_network_id' => 'ppc-networks',
        ],
        'campaigns' => [
            'aff_network_id' => 'aff-networks',
        ],
        'landing-pages' => [
            'aff_campaign_id' => 'campaigns',
        ],
        'text-ads' => [
            'aff_campaign_id' => 'campaigns',
            'landing_page_id' => 'landing-pages',
        ],
        'rotators' => [
            'default_campaign' => 'campaigns',
            'default_lp' => 'landing-pages',
        ],
        'trackers' => [
            'aff_campaign_id' => 'campaigns',
            'ppc_account_id' => 'ppc-accounts',
            'landing_page_id' => 'landing-pages',
            'text_ad_id' => 'text-ads',
            'rotator_id' => 'rotators',
        ],
    ];

    /**
     * The fields of a source record that a write to the target must not
     * carry: its ids and owner, what the server assigns (public ids, times),
     * and the version/etag every GET adds. The target refuses a read-only
     * field on a create, and on an update unless it holds the target record's
     * own value (Controller::validatePayload()), so they are left out. A
     * rotator's rules go through /rotators/{id}/rules (syncRotatorRules()) and
     * its auto-monetizer is the Setup page's, so neither travels in the
     * rotator's own body. Compared records drop them too.
     */
    private const array IMMUTABLE_FIELDS = [
        'campaigns' => ['id', 'user_id', 'aff_campaign_id', 'aff_campaign_time', 'aff_campaign_id_public', 'aff_campaign_deleted', 'version', 'etag'],
        'aff-networks' => ['id', 'user_id', 'aff_network_id', 'aff_network_deleted', 'version', 'etag'],
        'ppc-networks' => ['id', 'user_id', 'ppc_network_id', 'ppc_network_deleted', 'version', 'etag'],
        'ppc-accounts' => ['id', 'user_id', 'ppc_account_id', 'ppc_account_deleted', 'version', 'etag'],
        'rotators' => ['id', 'user_id', 'auto_monetizer', 'rules'],
        'trackers' => ['id', 'user_id', 'tracker_id', 'tracker_time', 'version', 'etag'],
        'landing-pages' => ['id', 'user_id', 'landing_page_id', 'landing_page_id_public', 'landing_page_deleted', 'version', 'etag'],
        'text-ads' => ['id', 'user_id', 'text_ad_id', 'text_ad_deleted', 'version', 'etag'],
    ];

    /**
     * One entity's counts in a run. `conflicted` is the part of `failed` the
     * target refused with a 409, each named in `conflicts`
     * (recordSyncError()); a job never retries those by itself.
     */
    private const array ENTITY_RESULT = [
        'synced' => 0,
        'skipped' => 0,
        'failed' => 0,
        'pruned' => 0,
        'created' => 0,
        'updated' => 0,
        'conflicted' => 0,
        'errors' => [],
        'conflicts' => [],
    ];

    public function __construct(private readonly ServerStateStore $store)
    {
    }

    public static function supportedEntities(): array
    {
        return array_keys(self::ENTITY_ENDPOINTS);
    }

    /**
     * @return array{0: array<string, array<int, array<string, mixed>>>, 1: array<string, array<int, array<string, mixed>>>}
     */
    protected function loadDataSets(array $sourceProfile, array $targetProfile, array $query = []): array
    {
        [$sourceClient, $targetClient] = $this->buildClients($sourceProfile, $targetProfile);
        return [
            $this->fetchPortableData($sourceClient, $query),
            $this->fetchPortableData($targetClient, $query),
        ];
    }

    public function buildPlan(array $sourceProfile, array $targetProfile, string $entityArg = 'all', array $options = []): array
    {
        $planSpan = $this->startTraceSpan('sync.plan', [
            'entity' => $entityArg,
            'source' => $this->profileLabel($sourceProfile),
            'target' => $this->profileLabel($targetProfile),
        ]);
        $traceStatus = 'ok';
        $traceMeta = [];

        try {
            $entities = $this->selectedEntities($entityArg);

            [$sourceData, $targetData] = $this->loadDataSets($sourceProfile, $targetProfile);

            $sourceLookups = $this->buildEntityLookups($sourceData);
            $targetLookups = $this->buildEntityLookups($targetData);

            $results = [];
            $summary = [
                'only_in_source' => 0,
                'only_in_target' => 0,
                'changed' => 0,
                'identical' => 0,
            ];
            $warnings = 0;

            foreach ($entities as $entity) {
                $entitySpan = $this->startTraceSpan('sync.plan.entity', ['entity' => $entity]);
                try {
                    $result = $this->diffEntity($entity, $sourceData[$entity], $targetData[$entity], $sourceLookups, $targetLookups);
                    $results[$entity] = $result;
                    $summary['only_in_source'] += $result['only_in_source_count'];
                    $summary['only_in_target'] += $result['only_in_target_count'];
                    $summary['changed'] += $result['changed_count'];
                    $summary['identical'] += $result['identical_count'];
                    $warnings += count($result['warnings'] ?? []);
                } finally {
                    $this->endTraceSpan($entitySpan, 'ok');
                }
            }

            // A run refuses these (execute()); collision_mode manual makes the plan say so the same way.
            $duplicates = $this->duplicatedKeys($entities, $sourceData, $targetData, $sourceLookups, $targetLookups);
            if (!empty($options['fail_on_collision']) && $duplicates !== []) {
                throw self::notUnique($duplicates);
            }

            $pairKey = $this->pairKey($sourceProfile, $targetProfile);
            $pruneToken = null;
            if (!empty($options['prune_preview']) || !empty($options['prune'])) {
                $pruneToken = $this->store->issuePruneToken($pairKey);
            }

            $traceMeta = [
                'entities' => count($entities),
                'warnings' => $warnings,
            ];
            $this->store->incrementMetric('diff_entities_scanned', count($entities));
            $this->store->incrementMetric('diff_changed_records', (int)$summary['changed']);
            $this->store->incrementMetric('diff_only_in_source_records', (int)$summary['only_in_source']);
            $this->store->incrementMetric('diff_only_in_target_records', (int)$summary['only_in_target']);
            return [
                'source' => $this->profileLabel($sourceProfile),
                'target' => $this->profileLabel($targetProfile),
                'entity' => $entityArg,
                'summary' => $summary,
                'data' => $results,
                'pair_key' => $pairKey,
                'prune_confirmation_token' => $pruneToken,
                'generated_at' => gmdate('c'),
            ];
        } catch (\Throwable $e) {
            $traceStatus = 'error';
            $traceMeta = ['error' => $e->getMessage()];
            throw $e;
        } finally {
            $this->endTraceSpan($planSpan, $traceStatus, $traceMeta);
        }
    }

    public function execute(array $sourceProfile, array $targetProfile, string $entityArg = 'all', array $options = [], ?callable $eventLogger = null): array
    {
        $execSpan = $this->startTraceSpan('sync.execute', [
            'entity' => $entityArg,
            'source' => $this->profileLabel($sourceProfile),
            'target' => $this->profileLabel($targetProfile),
        ]);
        $traceStatus = 'ok';
        $traceMeta = [];

        try {
            [$sourceClient, $targetClient] = $this->buildClients($sourceProfile, $targetProfile);
            $entities = $this->selectedEntities($entityArg);
            $manifest = is_array($options['manifest'] ?? null)
                ? $options['manifest']
                : ['mappings' => [], 'source_hashes' => []];

            // The source is read whole. The records a sync carries keep no
            // update time, so a list cannot be filtered by one: the source's
            // lists answered `updated_since` with a 500 (a column probe no
            // server prepares), and now refuse it. An incremental sync sent
            // the manifest's last_sync_epoch as updated_since, so every
            // re-sync after the first failed -- measured live, "500 from GET
            // aff-networks". It skips what has not changed by the manifest's
            // hashes instead (`incremental`, below), which needs no time. A
            // job that still carries an explicit updated_since (queued before
            // SyncController refused one) fails saying so, rather than
            // syncing more than it asked for.
            if (isset($options['updated_since']) && (string) $options['updated_since'] !== '') {
                throw new ValidationException('updated_since cannot limit a sync', [
                    'updated_since' => self::UPDATED_SINCE_REFUSAL,
                ]);
            }
            try {
                $sourceData = $this->fetchPortableData($sourceClient);
                $targetData = $this->fetchPortableData($targetClient);
            } catch (SyncException $e) {
                throw $e->beforeAnyWrite();
            }

            $sourceLookups = $this->buildEntityLookups($sourceData);
            $targetLookups = $this->buildEntityLookups($targetData);

            $duplicates = $this->duplicatedKeys($entities, $sourceData, $targetData, $sourceLookups, $targetLookups);
            if ($duplicates !== []) {
                throw self::notUnique($duplicates)->beforeAnyWrite();
            }

            $dryRun = (bool)($options['dry_run'] ?? false);
            $skipErrors = (bool)($options['skip_errors'] ?? false);
            $forceUpdate = (bool)($options['force_update'] ?? false);
            $prune = (bool)($options['prune'] ?? false);
            $prunePreview = (bool)($options['prune_preview'] ?? false);

            $results = [];
            $mappings = [];
            $sourceHashes = [];
            $deleteCandidates = [];

            foreach ($entities as $entity) {
                $entitySpan = $this->startTraceSpan('sync.execute.entity', ['entity' => $entity]);
                $remapSpan = $this->startTraceSpan('sync.execute.remap', ['entity' => $entity]);
                $remapOps = 0;
                try {
            $result = self::ENTITY_RESULT;

            $sourceRows = $sourceData[$entity];
            usort($sourceRows, function (array $a, array $b) use ($entity, $sourceLookups): int {
                return strcmp(
                    $this->naturalKeyForEntity($entity, $a, $sourceLookups),
                    $this->naturalKeyForEntity($entity, $b, $sourceLookups)
                );
            });

            $targetIndex = $this->buildEntityIndex($entity, $targetData[$entity], $targetLookups);
            $sourceKeys = [];

            foreach ($sourceRows as $sourceRow) {
                $remapOps++;
                $key = $this->naturalKeyForEntity($entity, $sourceRow, $sourceLookups);
                if ($key === '') {
                    $unmatched = self::unmatchable($entity);
                    $sourceId = $this->firstStringFromRow($sourceRow, ...self::ENTITY_ID_FIELDS[$entity]);
                    $label = 'source id ' . ($sourceId !== '' ? $sourceId : 'none');
                    if (!$this->recordSyncError($result, $entity, $label, $unmatched, $skipErrors, 'match')) {
                        throw $this->stopped($results, $dryRun, $result, $entity, $label, 'match', $unmatched);
                    }
                    continue;
                }
                $sourceKeys[$key] = true;

                $sourceComparable = $this->normalizeComparableRecord($entity, $sourceRow, $sourceLookups);
                $sourceId = $this->firstStringFromRow($sourceRow, ...self::ENTITY_ID_FIELDS[$entity]);
                $sourceHash = $this->comparableHash($sourceComparable);
                if ($sourceId !== '') {
                    if (!isset($sourceHashes[$entity])) {
                        $sourceHashes[$entity] = [];
                    }
                    $sourceHashes[$entity][$sourceId] = $sourceHash;
                }

                if (
                    !empty($options['incremental'])
                    && !$forceUpdate
                    && $sourceId !== ''
                    && isset($manifest['mappings'][$entity][$sourceId], $manifest['source_hashes'][$entity][$sourceId])
                    && (string)$manifest['source_hashes'][$entity][$sourceId] === $sourceHash
                ) {
                    $result['skipped']++;
                    if (!isset($mappings[$entity])) {
                        $mappings[$entity] = [];
                    }
                    $mappings[$entity][$sourceId] = (string)$manifest['mappings'][$entity][$sourceId];
                    continue;
                }

                $targetRow = $targetIndex[$key] ?? null;

                if ($targetRow !== null) {
                    $targetComparable = $this->normalizeComparableRecord($entity, $targetRow, $targetLookups);
                    if ($this->comparableEqual($sourceComparable, $targetComparable)) {
                        $result['skipped']++;
                        $this->recordMapping($mappings, $entity, $sourceRow, $targetRow);
                        continue;
                    }

                    if (!$forceUpdate) {
                        $result['skipped']++;
                        continue;
                    }

                    try {
                        $payload = $this->buildSyncPayload($entity, $sourceRow, $sourceLookups, $targetLookups);
                    } catch (\Throwable $e) {
                        if (!$this->recordSyncError($result, $entity, $key, $e, $skipErrors, 'update')) {
                            throw $this->stopped($results, $dryRun, $result, $entity, $key, 'update', $e);
                        }
                        continue;
                    }
                    $targetId = $this->firstStringFromRow($targetRow, ...self::ENTITY_ID_FIELDS[$entity]);
                    if ($targetId === '') {
                        $noId = SyncException::recordUnusable('the target listed its matching record without an id ('
                            . implode(' or ', self::ENTITY_ID_FIELDS[$entity]) . '), so it cannot be updated');
                        if (!$this->recordSyncError($result, $entity, $key, $noId, $skipErrors, 'update')) {
                            throw $this->stopped($results, $dryRun, $result, $entity, $key, 'update', $noId);
                        }
                        continue;
                    }

                    if (!$dryRun) {
                        $putLanded = false; // a failure after it (a rotator's rules) is not the PUT's refusal
                        try {
                            $extraHeaders = [];
                            if (!empty($targetRow['etag'])) {
                                $extraHeaders['If-Match'] = (string)$targetRow['etag'];
                            }
                            $withRules = $entity === 'rotators'
                                && $sourceId !== ''
                                && $this->envFlagEnabled('SYNC_ROTATOR_RULE_RESYNC_ENABLED', true);
                            if ($withRules && $this->writesRotatorWithRules($targetClient)) {
                                // One write: the redirector and its rules land together, or neither does.
                                $rules = $this->targetRuleSet($sourceClient, $targetClient, $sourceId, $targetId, $sourceLookups, $targetLookups);
                                try {
                                    $targetClient->put('rotators/' . $targetId . '/rules', $payload + ['rules' => $rules['set']], $extraHeaders);
                                } catch (RemoteApiException $e) {
                                    throw self::namingSourceRules($e, $rules['source']);
                                }
                                $putLanded = true;
                                $this->store->incrementMetric('rotator_rule_resync', 1);
                                $withRules = false;
                            } else {
                                $targetClient->put(self::ENTITY_ENDPOINTS[$entity] . '/' . $targetId, $payload, $extraHeaders);
                                $putLanded = true;
                            }
                            if ($withRules) {
                                $this->resyncRotatorRules(
                                    $sourceClient,
                                    $targetClient,
                                    $sourceId,
                                    $targetId,
                                    $sourceLookups,
                                    $targetLookups
                                );
                                $this->store->incrementMetric('rotator_rule_resync', 1);
                            }
                        } catch (\Throwable $e) {
                            if ($entity === 'rotators') {
                                $this->store->incrementMetric('rotator_rule_resync_failed', 1);
                            }
                            $op = $putLanded ? 'update (applied; its rules then failed)' : 'update';
                            $refused = !$putLanded;
                            if (!$this->recordSyncError($result, $entity, $key, $e, $skipErrors, $op, $targetId, $refused)) {
                                throw $this->stopped($results, $dryRun, $result, $entity, $key, $op, $e, $putLanded);
                            }
                            continue;
                        }
                    }

                    $result['synced']++;
                    $result['updated']++;
                    $this->recordMapping($mappings, $entity, $sourceRow, $targetRow);
                    if ($eventLogger !== null) {
                        $eventLogger('info', 'Updated target record', ['entity' => $entity, 'key' => $key]);
                    }
                    continue;
                }

                try {
                    $payload = $this->buildSyncPayload($entity, $sourceRow, $sourceLookups, $targetLookups);
                } catch (\Throwable $e) {
                    if (!$this->recordSyncError($result, $entity, $key, $e, $skipErrors, 'create')) {
                        throw $this->stopped($results, $dryRun, $result, $entity, $key, 'create', $e);
                    }
                    continue;
                }

                if ($dryRun) {
                    $result['synced']++;
                    continue;
                }

                $sourceId = $this->firstStringFromRow($sourceRow, ...self::ENTITY_ID_FIELDS[$entity]);
                $rulesWritten = false;
                try {
                    if ($entity === 'rotators' && $sourceId !== '' && $this->writesRotatorWithRules($targetClient)) {
                        // One write: the redirector is created with its rules, or not at all.
                        $sourceRules = $this->fetchSourceRotatorRules($sourceClient, $sourceId);
                        $set = [];
                        foreach ($sourceRules as $rule) {
                            $set[] = $this->rotatorRulePayload($rule, $sourceLookups, $targetLookups);
                        }
                        try {
                            $created = $targetClient->post(self::ENTITY_ENDPOINTS[$entity], $payload + ['rules' => $set]);
                        } catch (RemoteApiException $e) {
                            throw self::namingSourceRules($e, $sourceRules);
                        }
                        $rulesWritten = true;
                    } else {
                        $created = $targetClient->post(self::ENTITY_ENDPOINTS[$entity], $payload);
                    }
                } catch (\Throwable $e) {
                    if (!$this->recordSyncError($result, $entity, $key, $e, $skipErrors, 'create', '', true)) {
                        throw $this->stopped($results, $dryRun, $result, $entity, $key, 'create', $e);
                    }
                    continue;
                }

                $createdObj = is_array($created['data'] ?? null) ? $created['data'] : [];
                $createdId = $this->firstStringFromRow($createdObj, ...self::ENTITY_ID_FIELDS[$entity]);
                if ($createdId !== '') {
                    $this->recordMappingById($mappings, $entity, $sourceRow, $createdId);
                }

                $result['synced']++;
                $result['created']++;
                $targetData[$entity][] = $createdObj ?: $payload;
                $targetLookups = $this->buildEntityLookups($targetData);
                $targetIndex = $this->buildEntityIndex($entity, $targetData[$entity], $targetLookups);

                if ($entity === 'rotators' && $createdId !== '' && !$rulesWritten) {
                    if ($sourceId !== '') {
                        try {
                            $this->syncRotatorRules($sourceClient, $targetClient, $sourceId, $createdId, $sourceLookups, $targetLookups);
                        } catch (\Throwable $e) {
                            $op = 'create (applied; its rules then failed)';
                            if (!$this->recordSyncError($result, $entity, $key, $e, $skipErrors, $op, $createdId)) {
                                throw $this->stopped($results, $dryRun, $result, $entity, $key, $op, $e);
                            }
                        }
                    }
                }

                if ($eventLogger !== null) {
                    $eventLogger('info', 'Created target record', ['entity' => $entity, 'key' => $key]);
                }
            }

            $this->endTraceSpan($remapSpan, 'ok', ['operations' => $remapOps]);
            $remapSpan = null;
            $writeSpan = $this->startTraceSpan('sync.execute.write', ['entity' => $entity]);
            $this->endTraceSpan($writeSpan, 'ok', [
                'created' => (int)($result['created'] ?? 0),
                'updated' => (int)($result['updated'] ?? 0),
                'dry_run' => $dryRun,
            ]);

            if ($prune || $prunePreview) {
                $pruneSpan = $this->startTraceSpan('sync.execute.prune', ['entity' => $entity]);
                $allow = $this->normalizeEntitySet($options['prune_allowlist'] ?? []);
                $deny = $this->normalizeEntitySet($options['prune_denylist'] ?? []);
                // Every source record, the skipped-as-unchanged included: the
                // source is read whole, so nothing it holds is "only in target".
                $knownSourceKeys = $sourceKeys;

                foreach ($targetData[$entity] as $targetRow) {
                    $targetKey = $this->naturalKeyForEntity($entity, $targetRow, $targetLookups);
                    if ($targetKey === '' || isset($knownSourceKeys[$targetKey])) {
                        continue;
                    }

                    if (!empty($allow) && !isset($allow[$entity])) {
                        continue;
                    }
                    if (isset($deny[$entity])) {
                        continue;
                    }

                    $deleteCandidates[$entity][] = [
                        'key' => $targetKey,
                        'record' => $this->normalizeComparableRecord($entity, $targetRow, $targetLookups),
                    ];

                    if ($prunePreview || $dryRun) {
                        continue;
                    }

                    $targetId = $this->firstStringFromRow($targetRow, ...self::ENTITY_ID_FIELDS[$entity]);
                    if ($targetId === '') {
                        continue;
                    }

                    try {
                        $targetClient->delete(self::ENTITY_ENDPOINTS[$entity] . '/' . $targetId);
                        $result['pruned']++;
                        if ($eventLogger !== null) {
                            $eventLogger('info', 'Deleted target record', ['entity' => $entity, 'key' => $targetKey]);
                        }
                    } catch (\Throwable $e) {
                        $recorded = $this->recordSyncError($result, $entity, $targetKey, $e, $skipErrors, 'delete', $targetId, true);
                        if (!$recorded) {
                            throw $this->stopped($results, $dryRun, $result, $entity, $targetKey, 'delete', $e);
                        }
                    }
                }
                $this->endTraceSpan($pruneSpan, 'ok', [
                    'candidates' => count($deleteCandidates[$entity] ?? []),
                    'pruned' => (int)($result['pruned'] ?? 0),
                    'dry_run' => ($prunePreview || $dryRun),
                ]);
            }

            $results[$entity] = $result;
            $this->store->incrementMetric('sync_rows_seen', count($sourceRows));
            $this->store->incrementMetric('rows_created', (int)($result['created'] ?? 0));
            $this->store->incrementMetric('rows_updated', (int)($result['updated'] ?? 0));
            $this->store->incrementMetric('rows_deleted', (int)($result['pruned'] ?? 0));
            $this->store->incrementMetric('sync_entity_failed', (int)($result['failed'] ?? 0));
                $this->endTraceSpan($entitySpan, 'ok', [
                    'synced' => (int)($result['synced'] ?? 0),
                    'failed' => (int)($result['failed'] ?? 0),
                ]);
                $entitySpan = null;
                } finally {
                    // On the success path both are null; a thrown error must
                    // not leave spans stuck in 'running' forever.
                    $this->endTraceSpan($remapSpan, 'error');
                    $this->endTraceSpan($entitySpan, 'error');
                }
        }

            $traceMeta = ['entities' => count($entities)];
            return [
                'source' => $this->profileLabel($sourceProfile),
                'target' => $this->profileLabel($targetProfile),
                'entity' => $entityArg,
                'dry_run' => $dryRun,
                'force_update' => $forceUpdate,
                'prune' => $prune,
                'prune_preview' => $prunePreview,
                'results' => $results,
                'mappings' => $mappings,
                'source_hashes' => $sourceHashes,
                'delete_candidates' => $deleteCandidates,
            ];
        } catch (\Throwable $e) {
            $traceStatus = 'error';
            $traceMeta = ['error' => $e->getMessage()];
            throw $e;
        } finally {
            $this->endTraceSpan($execSpan, $traceStatus, $traceMeta);
        }
    }

    private function startTraceSpan(string $name, array $meta = []): ?string
    {
        try {
            return $this->store->startSpan($name, $meta);
        } catch (\Throwable) {
            return null;
        }
    }

    private function endTraceSpan(?string $spanId, string $status = 'ok', array $meta = []): void
    {
        if ($spanId === null || $spanId === '') {
            return;
        }
        try {
            $this->store->endSpan($spanId, $status, $meta);
        } catch (\Throwable) {
            // Tracing is best-effort and must not affect sync execution.
        }
    }

    private function syncRotatorRules(
        RemoteApiClient $sourceClient,
        RemoteApiClient $targetClient,
        string $sourceRotatorId,
        string $targetRotatorId,
        array $sourceLookups,
        array $targetLookups
    ): void {
        $rules = $this->fetchSourceRotatorRules($sourceClient, $sourceRotatorId);
        $this->writeRotatorRules($targetClient, $targetRotatorId, $rules, $sourceLookups, $targetLookups);
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceRotatorRules(RemoteApiClient $sourceClient, string $sourceRotatorId): array
    {
        $sourceRotator = $sourceClient->get('rotators/' . $sourceRotatorId);
        $rules = $sourceRotator['data']['rules'] ?? [];
        return is_array($rules) ? $rules : [];
    }

    /**
     * The source's rules written on the target's redirector in place of its
     * own, as one set (PUT /rotators/{id}/rules), which the target takes
     * whole or refuses with nothing written. Removing the target's rules and
     * posting the source's one at a time left the target with only the rules
     * before one it refused. A source rule stored before 1.9.79 with no
     * criterion is sent as country is ALL (rotatorRulePayload). A source
     * with more rules than the target takes in a set is refused whole, with
     * the count named, rather than written in part. An install without
     * the set's route (before 1.9.79) answers it 404, and is written to one
     * rule at a time; so is a source redirector with no rules, which a set
     * cannot be.
     *
     * The set carries the target's own ids where it keeps a rule or a
     * destination (withTargetIds()), so the target's clicks keep naming them.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    private function writeRotatorRules(
        RemoteApiClient $targetClient,
        string $targetRotatorId,
        array $rules,
        array $sourceLookups,
        array $targetLookups
    ): void {
        $payloads = [];
        foreach ($rules as $rule) {
            $payloads[] = $this->rotatorRulePayload($rule, $sourceLookups, $targetLookups);
        }
        if ($payloads !== []) {
            $targetRules = $this->fetchTargetRotatorRules($targetClient, $targetRotatorId);
            try {
                $targetClient->put('rotators/' . $targetRotatorId . '/rules', ['rules' => self::withTargetIds($payloads, $targetRules)]);
                return;
            } catch (RemoteApiException $e) {
                if ($e->remoteStatus !== 404) {
                    throw self::namingSourceRules($e, $rules);
                }
            }
        }
        $this->replaceRotatorRulesOneByOne($targetClient, $targetRotatorId, $payloads);
    }

    /**
     * The source redirector's rules as the target is to be sent them, with
     * the target's ids on what it keeps (`set`), and the source's rules they
     * were built from (`source`), for naming a refusal. Both are read before
     * anything is written.
     *
     * @return array{set: list<array<string, mixed>>, source: array<int, array<string, mixed>>}
     */
    private function targetRuleSet(
        RemoteApiClient $sourceClient,
        RemoteApiClient $targetClient,
        string $sourceRotatorId,
        string $targetRotatorId,
        array $sourceLookups,
        array $targetLookups
    ): array {
        $sourceRules = $this->fetchSourceRotatorRules($sourceClient, $sourceRotatorId);
        $set = [];
        foreach ($sourceRules as $rule) {
            $set[] = $this->rotatorRulePayload($rule, $sourceLookups, $targetLookups);
        }
        if ($set !== []) {
            $set = self::withTargetIds($set, $this->fetchTargetRotatorRules($targetClient, $targetRotatorId));
        }

        return ['set' => $set, 'source' => $sourceRules];
    }

    /**
     * Whether the target writes a redirector and its rules in one request
     * (features.rotator_with_rules: an empty set, the redirector's fields
     * beside its set, a create with its set), asked once per target. A
     * target that does not answer the question stops the write: read as
     * "no", it would be written in two steps that can part.
     */
    private function writesRotatorWithRules(RemoteApiClient $targetClient): bool
    {
        $this->rotatorWithRules ??= new \WeakMap();
        if (!isset($this->rotatorWithRules[$targetClient])) {
            $answer = $targetClient->get('capabilities');
            $features = is_array($answer['data'] ?? null) ? ($answer['data']['features'] ?? null) : null;
            if (!is_array($features)) {
                throw new DatabaseException('The target answered GET /capabilities without its features');
            }
            $this->rotatorWithRules[$targetClient] = ($features['rotator_with_rules'] ?? false) === true;
        }

        return $this->rotatorWithRules[$targetClient];
    }

    /** @var \WeakMap<RemoteApiClient, bool>|null */
    private ?\WeakMap $rotatorWithRules = null;

    /**
     * The target redirector's rules, read before the set is written. An
     * answer that is not a list of rules with ids is refused: read as no
     * rules, it would cost every target rule its id.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchTargetRotatorRules(RemoteApiClient $targetClient, string $targetRotatorId): array
    {
        $answer = $targetClient->get('rotators/' . $targetRotatorId);
        $data = $answer['data'] ?? null;
        $rules = is_array($data) && array_key_exists('rules', $data) ? $data['rules'] : null;
        if (!is_array($rules) || !array_is_list($rules)) {
            throw new DatabaseException('The target redirector ' . $targetRotatorId . ' answered no list of rules');
        }
        foreach ($rules as $rule) {
            if (!is_array($rule) || !is_scalar($rule['id'] ?? null)) {
                throw new DatabaseException('The target redirector ' . $targetRotatorId . ' answered a rule with no id');
            }
        }

        return $rules;
    }

    /**
     * The set with the target's ids on what it keeps; the source's ids mean
     * nothing on the target. A source rule is the target's rule of the same
     * name (the first not yet taken, so repeated names pair in order), or,
     * when none is left, the first target rule no name took with the same
     * criteria and destinations: a rule renamed on the source keeps its id.
     * A rule paired neither way is added, and a target rule left unpaired
     * is removed. Rules are not paired by position: a rule inserted on the
     * source would hand each target rule's id, and the clicks that name it,
     * to its neighbour. Within a kept rule a destination is the
     * target's with the same URL, campaign or landing page, and a criterion
     * the target's with the same type and statement, each paired in order.
     * A destination with none of the three (the auto-monetizer) is not
     * paired. The target refuses an id that is not one of this redirector's.
     *
     * @param list<array<string, mixed>> $set the rules rotatorRulePayload() built
     * @param list<array<string, mixed>> $targetRules
     * @return list<array<string, mixed>>
     */
    private static function withTargetIds(array $set, array $targetRules): array
    {
        $text = static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '';
        $number = static fn (mixed $v): string => is_scalar($v) && (string) $v !== '' ? (string) (int) $v : '0';
        $ruleKey = static fn (array $r): string => $text($r['rule_name'] ?? null);
        $criterionKey = static fn (array $c): string
            => json_encode([$text($c['type'] ?? null), $text($c['statement'] ?? null)], JSON_THROW_ON_ERROR);
        $redirectKey = static function (array $r) use ($text, $number): ?string {
            $parts = [$text($r['redirect_url'] ?? null), $number($r['redirect_campaign'] ?? null), $number($r['redirect_lp'] ?? null)];

            return $parts === ['', '0', '0'] ? null : json_encode($parts, JSON_THROW_ON_ERROR);
        };

        $contentKey = static function (array $r) use ($text, $redirectKey): string {
            $criteria = [];
            foreach (is_array($r['criteria'] ?? null) ? $r['criteria'] : [] as $c) {
                $criteria[] = is_array($c) ? [$text($c['type'] ?? null), $text($c['statement'] ?? null), $text($c['value'] ?? null)] : null;
            }
            $redirects = [];
            foreach (is_array($r['redirects'] ?? null) ? $r['redirects'] : [] as $d) {
                $redirects[] = is_array($d) ? $redirectKey($d) : null;
            }
            sort($criteria);
            sort($redirects);

            return json_encode([$criteria, $redirects], JSON_THROW_ON_ERROR);
        };

        // By name first; then a rule still unpaired takes an unpaired target
        // rule with the same criteria and destinations (a renamed rule).
        $takenRules = [];
        $pairs = [];
        foreach ($set as $i => $rule) {
            $pairs[$i] = self::firstUntaken($targetRules, $ruleKey($rule), $ruleKey, $takenRules);
        }
        foreach ($set as $i => $rule) {
            $pairs[$i] ??= self::firstUntaken($targetRules, $contentKey($rule), $contentKey, $takenRules);
        }
        foreach ($set as $i => $rule) {
            $held = $pairs[$i];
            if ($held === null) {
                continue;
            }
            $rule = ['id' => $held['id']] + $rule;
            $rule['criteria'] = self::withHeldIds($rule['criteria'] ?? [], $held['criteria'] ?? null, $criterionKey);
            if (array_key_exists('redirects', $rule)) {
                $rule['redirects'] = self::withHeldIds($rule['redirects'], $held['redirects'] ?? null, $redirectKey);
            }
            $set[$i] = $rule;
        }

        return $set;
    }

    /**
     * A kept rule's criteria or destinations, each with the id of the held
     * entry it pairs with (withTargetIds()).
     *
     * @param mixed $entries as rotatorRulePayload() built them
     * @param mixed $held the target rule's, as it answered them
     * @param callable(array<string, mixed>): ?string $key
     * @return list<mixed>
     */
    private static function withHeldIds(mixed $entries, mixed $held, callable $key): array
    {
        $heldEntries = is_array($held) ? array_values(array_filter($held, 'is_array')) : [];
        $taken = [];
        $out = [];
        foreach (is_array($entries) ? array_values($entries) : [] as $entry) {
            $match = is_array($entry) ? $key($entry) : null;
            $heldEntry = $match === null ? null : self::firstUntaken($heldEntries, $match, $key, $taken);
            $out[] = $heldEntry !== null && is_scalar($heldEntry['id'] ?? null) ? ['id' => $heldEntry['id']] + $entry : $entry;
        }

        return $out;
    }

    /**
     * The first of $candidates not yet in $taken whose key is $match, added
     * to $taken.
     *
     * @param list<array<string, mixed>> $candidates
     * @param callable(array<string, mixed>): ?string $key
     * @param array<int, true> $taken
     * @return array<string, mixed>|null
     */
    private static function firstUntaken(array $candidates, string $match, callable $key, array &$taken): ?array
    {
        foreach ($candidates as $at => $candidate) {
            if (!isset($taken[$at]) && $key($candidate) === $match) {
                $taken[$at] = true;

                return $candidate;
            }
        }

        return null;
    }

    /**
     * A refusal of the set with each field error naming the source rule it
     * is about: `rules.1` is the source redirector's second rule, which the
     * operator finds by its name.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    private static function namingSourceRules(RemoteApiException $e, array $rules): RemoteApiException
    {
        $errors = [];
        foreach ($e->fieldErrors as $field => $error) {
            $at = preg_match('/^rules\.(\d+)(?:\.|$)/', (string) $field, $m) === 1 ? $rules[(int) $m[1]] ?? null : null;
            $errors[$field] = $at === null ? $error : 'the source rule "' . self::ruleName($at) . '": ' . $error;
        }
        if (isset($errors['rules']) && is_string($errors['rules'])) {
            $errors['rules'] .= '; the source redirector has ' . count($rules) . ', and none was written';
        }

        return new RemoteApiException($e->remoteStatus, $e->remoteMessage, $errors, $e->method, $e->path);
    }

    /** @param array<string, mixed> $rule */
    private static function ruleName(array $rule): string
    {
        $name = $rule['rule_name'] ?? '';

        return is_scalar($name) ? (string) $name : '';
    }

    /**
     * The target's rules removed and the source's posted one at a time, for
     * an install without PUT /rotators/{id}/rules (before 1.9.79, which
     * stores any rule it is sent) and for a source redirector with no rules.
     *
     * @param list<array<string, mixed>> $payloads
     */
    private function replaceRotatorRulesOneByOne(
        RemoteApiClient $targetClient,
        string $targetRotatorId,
        array $payloads
    ): void {
        $targetRotator = $targetClient->get('rotators/' . $targetRotatorId);
        $targetRules = $targetRotator['data']['rules'] ?? [];
        if (!is_array($targetRules)) {
            $targetRules = [];
        }
        foreach ($targetRules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $ruleId = $this->scalarString($rule['id'] ?? null);
            if ($ruleId === '') {
                continue;
            }
            $targetClient->delete('rotators/' . $targetRotatorId . '/rules/' . $ruleId);
        }
        foreach ($payloads as $payload) {
            $targetClient->post('rotators/' . $targetRotatorId . '/rules', $payload);
        }
    }

    /**
     * One source rule as the target is sent it: its destinations' campaigns
     * and landing pages by the target's ids.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function rotatorRulePayload(array $rule, array $sourceLookups, array $targetLookups): array
    {
        $rulePayload = [
            'rule_name' => $rule['rule_name'] ?? '',
            'splittest' => $rule['splittest'] ?? 0,
            // Active only as the redirects read it (status '1'); a NULL status
            // is inactive, and a create sent NULL would store it active
            'status' => $this->scalarString($rule['status'] ?? null) === '1' ? 1 : 0,
        ];

        // A rule stored before 1.9.79 with no criterion is read by the redirects
        // as every visitor; sent as country is ALL, which they read the same way.
        $rulePayload['criteria'] = [self::EVERY_VISITOR];
        if (!empty($rule['criteria']) && is_array($rule['criteria'])) {
            $rulePayload['criteria'] = [];
            foreach ($rule['criteria'] as $c) {
                $type = $c['type'] ?? '';
                $value = $c['value'] ?? '';
                $rulePayload['criteria'][] = [
                    'type' => $type,
                    'statement' => $c['statement'] ?? '',
                    // In the form the target stores as what the source's row matches (Criterion::synced()).
                    'value' => is_string($type) && is_string($value) ? Criterion::synced($type, $value) : $value,
                ];
            }
        }

        if (!empty($rule['redirects']) && is_array($rule['redirects'])) {
            $rulePayload['redirects'] = [];
            foreach ($rule['redirects'] as $r) {
                $redirect = [
                    'redirect_url' => $r['redirect_url'] ?? '',
                    // A destination stored with no weight takes no share of a split
                    // (getSplitTestValue()); sent as 100, the API's default, it took most of it.
                    'weight' => $this->scalarString($r['weight'] ?? null) === '' ? 0 : $r['weight'],
                    'name' => $r['name'] ?? '',
                    'redirect_campaign' => 0,
                    'redirect_lp' => 0,
                ];

                $rawCampaign = $this->scalarString($r['redirect_campaign'] ?? null);
                if ($rawCampaign !== '' && $rawCampaign !== '0') {
                    $natural = $sourceLookups['campaigns']['by_id'][$rawCampaign] ?? '';
                    if ($natural !== '') {
                        $targetId = $targetLookups['campaigns']['by_natural'][$natural] ?? '';
                        if ($targetId !== '') {
                            $redirect['redirect_campaign'] = (int)$targetId;
                        }
                    }
                }

                $rawLp = $this->scalarString($r['redirect_lp'] ?? null);
                if ($rawLp !== '' && $rawLp !== '0') {
                    $natural = $sourceLookups['landing_pages']['by_id'][$rawLp] ?? '';
                    if ($natural !== '') {
                        $targetId = $targetLookups['landing_pages']['by_natural'][$natural] ?? '';
                        if ($targetId !== '') {
                            $redirect['redirect_lp'] = (int)$targetId;
                        }
                    }
                }

                $rulePayload['redirects'][] = $redirect;
            }
        }

        return $rulePayload;
    }

    private function resyncRotatorRules(
        RemoteApiClient $sourceClient,
        RemoteApiClient $targetClient,
        string $sourceRotatorId,
        string $targetRotatorId,
        array $sourceLookups,
        array $targetLookups
    ): void {
        // The source's rules are read before anything on the target is
        // written: a failed read leaves the target's rules as they are.
        $sourceRules = $this->fetchSourceRotatorRules($sourceClient, $sourceRotatorId);
        $this->writeRotatorRules($targetClient, $targetRotatorId, $sourceRules, $sourceLookups, $targetLookups);
    }

    /** The two remotes of one sync, sharing its deadline (RemoteApiClient::MAX_SECONDS). */
    protected function buildClients(array $sourceProfile, array $targetProfile): array
    {
        $deadline = microtime(true) + RemoteApiClient::MAX_SECONDS;
        $client = static fn (array $profile, string $side): RemoteApiClient => new RemoteApiClient(
            (string)($profile['url'] ?? ''),
            (string)($profile['api_key'] ?? ''),
            $deadline,
            $side
        );
        $source = $client($sourceProfile, 'source');
        $target = $client($targetProfile, 'target');

        return [$source, $target];
    }

    private function selectedEntities(string $entity): array
    {
        $entity = trim($entity);
        if ($entity === '' || $entity === 'all') {
            return self::DEPENDENCY_ORDER;
        }
        if (!isset(self::ENTITY_ENDPOINTS[$entity])) {
            throw new ValidationException('Unsupported entity', ['entity' => 'Valid values: all, ' . implode(', ', self::supportedEntities())]);
        }
        return [$entity];
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    protected function fetchPortableData(RemoteApiClient $client, array $query = []): array
    {
        $out = [];
        foreach (self::DEPENDENCY_ORDER as $entity) {
            $rows = $client->fetchAllRows(self::ENTITY_ENDPOINTS[$entity], $query);
            if ($entity === 'rotators' && !empty($rows)) {
                $enriched = [];
                foreach ($rows as $row) {
                    $row = is_array($row) ? $row : [];
                    $rotatorId = $this->firstStringFromRow($row, ...self::ENTITY_ID_FIELDS['rotators']);
                    if ($rotatorId === '') {
                        $row['rules'] = [];
                        $enriched[] = $row;
                        continue;
                    }

                    try {
                        $detail = $client->get('rotators/' . $rotatorId);
                        $detailData = is_array($detail['data'] ?? null) ? $detail['data'] : [];
                        $rules = $detailData['rules'] ?? [];
                        $row['rules'] = is_array($rules) ? $rules : [];
                    } catch (SyncException $e) {
                        throw $e;
                    } catch (\Throwable $e) {
                        // Do not map a failed detail fetch to "no rules": the
                        // diff would see a rule-less rotator and a force_update
                        // run would delete every rule on the other side.
                        throw SyncException::remoteFailed(
                            'Failed to fetch rotator ' . $rotatorId . ' detail: '
                                . SyncFailure::report($e, self::where('rotators', (string) $rotatorId, 'read'))
                        );
                    }
                    $enriched[] = $row;
                }
                $rows = $enriched;
            }
            $out[$entity] = $rows;
            $this->store->incrementMetric('portable_rows_fetched', count($rows));
        }
        return $out;
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $data
     * @return array<string, array<string, array<string, string>>>
     */
    private function buildEntityLookups(array $data): array
    {
        [$affById, $affByNatural] = $this->buildIdLookup($data['aff-networks'] ?? [], ['aff_network_id', 'id'], 'aff_network_name');
        [$ppcNetById, $ppcNetByNatural] = $this->buildIdLookup($data['ppc-networks'] ?? [], ['ppc_network_id', 'id'], 'ppc_network_name');
        [$ppcAccById, $ppcAccByNatural] = $this->buildIdLookup($data['ppc-accounts'] ?? [], ['ppc_account_id', 'id'], 'ppc_account_name');
        [$campaignById, $campaignByNatural] = $this->buildIdLookup($data['campaigns'] ?? [], ['aff_campaign_id', 'id'], 'aff_campaign_name');
        [$landingById, $landingByNatural] = $this->buildIdLookup($data['landing-pages'] ?? [], ['landing_page_id', 'id'], 'landing_page_url');
        [$textAdById, $textAdByNatural] = $this->buildIdLookup($data['text-ads'] ?? [], ['text_ad_id', 'id'], 'text_ad_name');
        [$rotatorById, $rotatorByNatural] = $this->buildIdLookup($data['rotators'] ?? [], ['id'], 'public_id');

        return [
            'aff_networks' => ['by_id' => $affById, 'by_natural' => $affByNatural],
            'ppc_networks' => ['by_id' => $ppcNetById, 'by_natural' => $ppcNetByNatural],
            'ppc_accounts' => ['by_id' => $ppcAccById, 'by_natural' => $ppcAccByNatural],
            'campaigns' => ['by_id' => $campaignById, 'by_natural' => $campaignByNatural],
            'landing_pages' => ['by_id' => $landingById, 'by_natural' => $landingByNatural],
            'text_ads' => ['by_id' => $textAdById, 'by_natural' => $textAdByNatural],
            'rotators' => ['by_id' => $rotatorById, 'by_natural' => $rotatorByNatural],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, string> $idFields
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function buildIdLookup(array $rows, array $idFields, string $naturalField): array
    {
        $byId = [];
        $byNatural = [];

        foreach ($rows as $row) {
            $id = $this->firstStringFromRow($row, ...$idFields);
            if ($id === '') {
                continue;
            }
            $natural = $this->scalarString($row[$naturalField] ?? null);
            if ($naturalField === 'landing_page_url') {
                // As the target stores it: a bare host takes https:// (HttpUrlPrefix), so a source
                // row holding one and the target's completed row are one page.
                $natural = HttpUrlPrefix::complete($natural);
            }
            if ($natural === '') {
                $natural = 'id:' . $id;
            }

            $byId[$id] = $natural;
            if (!isset($byNatural[$natural])) {
                $byNatural[$natural] = $id;
            }
        }

        return [$byId, $byNatural];
    }

    /**
     * @param array<int, array<string, mixed>> $sourceRows
     * @param array<int, array<string, mixed>> $targetRows
     * @param array<string, array<string, array<string, string>>> $sourceLookups
     * @param array<string, array<string, array<string, string>>> $targetLookups
     */
    private function diffEntity(string $entity, array $sourceRows, array $targetRows, array $sourceLookups, array $targetLookups): array
    {
        $sourceIndex = [];
        $targetIndex = [];
        $warnings = [];

        foreach (['source' => [$sourceRows, $sourceLookups], 'target' => [$targetRows, $targetLookups]] as $side => [$rows, $lookups]) {
            foreach ($this->recordsByKey($entity, $rows, $lookups) as $key => $held) {
                if (count($held) > 1) {
                    $warnings[] = [
                        'type' => 'natural_key_collision',
                        'side' => $side,
                        'entity' => $entity,
                        'key' => (string) $key,
                        'records' => array_map(fn (array $row): string => $this->recordId($entity, $row), $held),
                        'message' => 'A sync refuses to run while this key names more than one record.',
                    ];
                }
                if ($side === 'source') {
                    $sourceIndex[$key] = $held[count($held) - 1];
                } else {
                    $targetIndex[$key] = $held[count($held) - 1];
                }
            }
        }

        $sourceKeys = array_keys($sourceIndex);
        $targetKeys = array_keys($targetIndex);
        sort($sourceKeys, SORT_STRING);
        sort($targetKeys, SORT_STRING);

        $onlyInSource = [];
        $onlyInTarget = [];
        $changed = [];
        $identicalCount = 0;
        $seen = [];

        foreach ($sourceKeys as $key) {
            $seen[$key] = true;
            $sourceRow = $sourceIndex[$key];
            $targetRow = $targetIndex[$key] ?? null;

            if ($targetRow === null) {
                $comparable = $this->normalizeComparableRecord($entity, $sourceRow, $sourceLookups);
                $onlyInSource[] = [
                    'key' => $key,
                    'record' => $comparable,
                    'checksum' => $this->comparableHash($comparable),
                ];
                continue;
            }

            $sourceComparable = $this->normalizeComparableRecord($entity, $sourceRow, $sourceLookups);
            $targetComparable = $this->normalizeComparableRecord($entity, $targetRow, $targetLookups);

            if ($this->comparableEqual($sourceComparable, $targetComparable)) {
                $identicalCount++;
                continue;
            }

            $changed[] = [
                'key' => $key,
                'source' => $sourceComparable,
                'target' => $targetComparable,
                'source_checksum' => $this->comparableHash($sourceComparable),
                'target_checksum' => $this->comparableHash($targetComparable),
                'changed_fields' => $this->changedFields($sourceComparable, $targetComparable),
            ];
        }

        foreach ($targetKeys as $key) {
            if (isset($seen[$key])) {
                continue;
            }
            $comparable = $this->normalizeComparableRecord($entity, $targetIndex[$key], $targetLookups);
            $onlyInTarget[] = [
                'key' => $key,
                'record' => $comparable,
                'checksum' => $this->comparableHash($comparable),
            ];
        }

        return [
            'entity' => $entity,
            'only_in_source_count' => count($onlyInSource),
            'only_in_target_count' => count($onlyInTarget),
            'changed_count' => count($changed),
            'identical_count' => $identicalCount,
            'only_in_source' => $onlyInSource,
            'only_in_target' => $onlyInTarget,
            'changed' => $changed,
            'warnings' => $warnings,
        ];
    }

    /**
     * A side's records grouped by the key a sync matches them by, in the
     * order listed; a record with no key is left out (unmatchable()).
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, array<string, array<string, string>>> $lookups
     * @return array<string, list<array<string, mixed>>>
     */
    private function recordsByKey(string $entity, array $rows, array $lookups): array
    {
        $out = [];
        foreach ($rows as $row) {
            $key = $this->naturalKeyForEntity($entity, $row, $lookups);
            if ($key !== '') {
                $out[$key][] = $row;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private function recordId(string $entity, array $row): string
    {
        $id = $this->firstStringFromRow($row, ...self::ENTITY_ID_FIELDS[$entity]);

        return $id !== '' ? $id : 'none';
    }

    /**
     * Every key that more than one record of a side holds, among the
     * entities a sync of $entities matches: those and every entity their
     * references are carried through by name (FK_DEPENDENCIES). A sync
     * indexes each side by that key, so a second record of one key was
     * written over the first's target record, and a reference to either
     * resolved to whichever was listed first (ROTATOR-21).
     *
     * @param list<string> $entities
     * @return list<array{side: string, entity: string, key: string, ids: list<string>}>
     */
    private function duplicatedKeys(array $entities, array $sourceData, array $targetData, array $sourceLookups, array $targetLookups): array
    {
        $matched = [];
        $queue = $entities;
        while ($queue !== []) {
            $entity = array_shift($queue);
            if (isset($matched[$entity])) {
                continue;
            }
            $matched[$entity] = true;
            foreach (self::FK_DEPENDENCIES[$entity] ?? [] as $referenced) {
                $queue[] = $referenced;
            }
        }

        $out = [];
        foreach (self::DEPENDENCY_ORDER as $entity) {
            if (!isset($matched[$entity])) {
                continue;
            }
            foreach (['source' => [$sourceData, $sourceLookups], 'target' => [$targetData, $targetLookups]] as $side => [$data, $lookups]) {
                foreach ($this->recordsByKey($entity, $data[$entity] ?? [], $lookups) as $key => $held) {
                    if (count($held) > 1) {
                        $out[] = [
                            'side' => $side,
                            'entity' => $entity,
                            'key' => (string) $key,
                            'ids' => array_map(fn (array $row): string => $this->recordId($entity, $row), $held),
                        ];
                    }
                }
            }
        }

        return $out;
    }

    /** @param non-empty-list<array{side: string, entity: string, key: string, ids: list<string>}> $duplicates */
    private static function notUnique(array $duplicates): SyncException
    {
        $named = [];
        foreach (array_slice($duplicates, 0, 10) as $d) {
            $named[] = sprintf(
                'the %s holds %d %s with %s %s (ids %s)',
                $d['side'],
                count($d['ids']),
                $d['entity'],
                self::NATURAL_KEY_FIELDS[$d['entity']] ?? 'the key',
                json_encode($d['key'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                implode(', ', $d['ids'])
            );
        }
        $more = count($duplicates) > 10 ? sprintf('; and %d more', count($duplicates) - 10) : '';

        return SyncException::keyNotUnique(
            'The sync matches each record with one on the other side by its key, and a key here names more than one '
            . 'record, so it cannot tell which is which: ' . implode('; ', $named) . $more
            . '. Give each of those records its own value (rename, or delete the extra one) on that side and sync again.'
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, array<string, array<string, string>>> $lookups
     * @return array<string, array<string, mixed>>
     */
    private function buildEntityIndex(string $entity, array $rows, array $lookups): array
    {
        $out = [];
        foreach ($rows as $row) {
            $key = $this->naturalKeyForEntity($entity, $row, $lookups);
            if ($key !== '') {
                $out[$key] = $row;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $sourceRow
     * @param array<string, array<string, array<string, string>>> $sourceLookups
     * @param array<string, array<string, array<string, string>>> $targetLookups
     * @return array<string, mixed>
     */
    private function buildSyncPayload(string $entity, array $sourceRow, array $sourceLookups, array $targetLookups): array
    {
        $payload = $this->stripImmutableFields($entity, $sourceRow);

        foreach ((self::FK_DEPENDENCIES[$entity] ?? []) as $fkField => $refEntity) {
            $rawSourceId = $this->scalarString($sourceRow[$fkField] ?? null);
            if ($rawSourceId === '' || $rawSourceId === '0') {
                continue;
            }

            $sourceNatural = $this->referenceNaturalByEntity($refEntity, $rawSourceId, $sourceLookups);
            if ($sourceNatural === '') {
                throw SyncException::recordUnusable(
                    "its {$fkField} {$rawSourceId} names a {$refEntity} record the source did not list, so the "
                    . 'sync cannot tell which record on the target it means'
                );
            }

            $targetId = $this->referenceIdByNatural($refEntity, $sourceNatural, $targetLookups);
            if ($targetId === '') {
                throw SyncException::recordUnusable(
                    "its {$fkField} names the {$refEntity} record {$sourceNatural}, which the target does not have; "
                    . "sync {$refEntity} first (entity all syncs them in order)"
                );
            }

            $payload[$fkField] = $targetId;
        }

        return $payload;
    }

    /**
     * Why a source record has no natural key: the field the sync matches
     * records by is empty, so it cannot tell which target record is this one.
     */
    private static function unmatchable(string $entity): SyncException
    {
        $field = self::NATURAL_KEY_FIELDS[$entity] ?? 'natural key';

        return SyncException::recordUnusable(
            "its {$field} is empty on the source, and that is what the sync matches {$entity} by, so it cannot "
            . "be matched with a record on the target; give it a {$field} on the source"
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array<string, array<string, string>>> $lookups
     */
    private function naturalKeyForEntity(string $entity, array $row, array $lookups): string
    {
        switch ($entity) {
            case 'aff-networks':
                return $this->scalarString($row['aff_network_name'] ?? null);
            case 'ppc-networks':
                return $this->scalarString($row['ppc_network_name'] ?? null);
            case 'ppc-accounts':
                return $this->scalarString($row['ppc_account_name'] ?? null);
            case 'campaigns':
                return $this->scalarString($row['aff_campaign_name'] ?? null);
            case 'landing-pages':
                return HttpUrlPrefix::complete($this->scalarString($row['landing_page_url'] ?? null));
            case 'text-ads':
                return $this->scalarString($row['text_ad_name'] ?? null);
            case 'rotators':
                return 'pub=' . $this->scalarString($row['public_id'] ?? null);
            case 'trackers':
                // The public id is what a tracker's links resolve by, so it is the
                // tracker; a change of cost or reference is a change to it. Only a
                // tracker with none is keyed by what it holds.
                $public = $this->scalarString($row['tracker_id_public'] ?? null);
                if ($public !== '' && $public !== '0') {
                    return 'pub=' . $public;
                }
                $campaign = $this->remapForeignKey($row, 'aff_campaign_id', $lookups['campaigns']['by_id'] ?? []);
                $account = $this->remapForeignKey($row, 'ppc_account_id', $lookups['ppc_accounts']['by_id'] ?? []);
                $landing = $this->remapForeignKey($row, 'landing_page_id', $lookups['landing_pages']['by_id'] ?? []);
                $textAd = $this->remapForeignKey($row, 'text_ad_id', $lookups['text_ads']['by_id'] ?? []);
                $rotator = $this->remapForeignKey($row, 'rotator_id', $lookups['rotators']['by_id'] ?? []);

                return implode('|', [
                    'pub=',
                    'campaign=' . $campaign,
                    'ppc_account=' . $account,
                    'landing_page=' . $landing,
                    'text_ad=' . $textAd,
                    'rotator=' . $rotator,
                    'click_cpc=' . $this->scalarString($row['click_cpc'] ?? null),
                    'click_cpa=' . $this->scalarString($row['click_cpa'] ?? null),
                    'click_cloaking=' . $this->scalarString($row['click_cloaking'] ?? null),
                ]);
            default:
                return $this->scalarString($row['id'] ?? null);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array<string, array<string, string>>> $lookups
     * @return array<string, mixed>
     */
    private function normalizeComparableRecord(string $entity, array $row, array $lookups): array
    {
        $out = $this->stripImmutableFields($entity, $row);
        unset($out['etag'], $out['version']);

        switch ($entity) {
            case 'ppc-accounts':
                $out['ppc_network_id'] = $this->remapForeignKey($row, 'ppc_network_id', $lookups['ppc_networks']['by_id'] ?? []);
                break;
            case 'campaigns':
                $out['aff_network_id'] = $this->remapForeignKey($row, 'aff_network_id', $lookups['aff_networks']['by_id'] ?? []);
                break;
            case 'landing-pages':
                $out['aff_campaign_id'] = $this->remapForeignKey($row, 'aff_campaign_id', $lookups['campaigns']['by_id'] ?? []);
                // Compared as stored: the target completes a bare host, so it is no change.
                foreach (['landing_page_url', 'leave_behind_page_url'] as $urlField) {
                    if (is_string($out[$urlField] ?? null)) {
                        $out[$urlField] = HttpUrlPrefix::complete($out[$urlField]);
                    }
                }
                break;
            case 'text-ads':
                $out['aff_campaign_id'] = $this->remapForeignKey($row, 'aff_campaign_id', $lookups['campaigns']['by_id'] ?? []);
                $out['landing_page_id'] = $this->remapForeignKey($row, 'landing_page_id', $lookups['landing_pages']['by_id'] ?? []);
                break;
            case 'rotators':
                $out['default_campaign'] = $this->remapForeignKey($row, 'default_campaign', $lookups['campaigns']['by_id'] ?? []);
                $out['default_lp'] = $this->remapForeignKey($row, 'default_lp', $lookups['landing_pages']['by_id'] ?? []);
                $out['rules'] = $this->normalizeRulesForComparison($row['rules'] ?? [], $lookups);
                break;
            case 'trackers':
                $out['aff_campaign_id'] = $this->remapForeignKey($row, 'aff_campaign_id', $lookups['campaigns']['by_id'] ?? []);
                $out['ppc_account_id'] = $this->remapForeignKey($row, 'ppc_account_id', $lookups['ppc_accounts']['by_id'] ?? []);
                $out['landing_page_id'] = $this->remapForeignKey($row, 'landing_page_id', $lookups['landing_pages']['by_id'] ?? []);
                $out['text_ad_id'] = $this->remapForeignKey($row, 'text_ad_id', $lookups['text_ads']['by_id'] ?? []);
                break;
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private function stripImmutableFields(string $entity, array $row): array
    {
        $skip = array_flip(self::IMMUTABLE_FIELDS[$entity] ?? []);
        $out = [];
        foreach ($row as $k => $v) {
            if (isset($skip[$k])) {
                continue;
            }
            $out[$k] = $v;
        }
        // A source on no platform is every source a target before 1.9.80
        // has, which would refuse the field it does not know; '' is the
        // field's default, so leaving it out loses nothing.
        if ($entity === 'ppc-networks' && ($out['ppc_network_platform'] ?? null) === '') {
            unset($out['ppc_network_platform']);
        }
        return $out;
    }

    /** @param array<string, string> $lookup */
    private function remapForeignKey(array $row, string $field, array $lookup): string
    {
        $rawId = $this->scalarString($row[$field] ?? null);
        if ($rawId === '' || $rawId === '0') {
            return '';
        }
        if (isset($lookup[$rawId]) && $lookup[$rawId] !== '') {
            return $lookup[$rawId];
        }
        return 'id:' . $rawId;
    }

    /**
     * A redirector's rules as two installs' are compared: in the order the
     * redirects try them, which is part of what the set says (RuleOrder), so
     * the same rules tried in another order are a difference. Each rule is
     * compared by what the redirects do with it: active or not (status 1; a
     * NULL status is inactive, and the sync writes it as 0), and its
     * criteria and destinations whatever order they are listed in.
     */
    private function normalizeRulesForComparison(mixed $rawRules, array $lookups): array
    {
        if (!is_array($rawRules) || count($rawRules) === 0) {
            return [];
        }

        $normalized = [];
        foreach ($rawRules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $normalized[] = [
                'rule_name' => $this->scalarString($rule['rule_name'] ?? null),
                'splittest' => $this->scalarString($rule['splittest'] ?? null),
                'status' => $this->scalarString($rule['status'] ?? null) === '1' ? '1' : '0',
                'criteria' => $this->normalizeRuleCriteria($rule['criteria'] ?? []),
                'redirects' => $this->normalizeRuleRedirects($rule['redirects'] ?? [], $lookups),
            ];
        }

        return $normalized;
    }

    private function normalizeRuleCriteria(mixed $rawCriteria): array
    {
        if (!is_array($rawCriteria) || count($rawCriteria) === 0) {
            // No criterion is every visitor, as the sync sends it
            return [self::EVERY_VISITOR];
        }

        $normalized = [];
        foreach ($rawCriteria as $criterion) {
            if (!is_array($criterion)) {
                continue;
            }
            $type = $this->scalarString($criterion['type'] ?? null);
            $normalized[] = [
                'type' => $type,
                'statement' => $this->scalarString($criterion['statement'] ?? null),
                // As the redirects read it: the target stores a value in its own form.
                'value' => Criterion::compared($type, $this->scalarString($criterion['value'] ?? null)),
            ];
        }

        return self::inOneOrder($normalized);
    }

    private function normalizeRuleRedirects(mixed $rawRedirects, array $lookups): array
    {
        if (!is_array($rawRedirects) || count($rawRedirects) === 0) {
            return [];
        }

        $normalized = [];
        foreach ($rawRedirects as $redirect) {
            if (!is_array($redirect)) {
                continue;
            }
            $normalized[] = [
                'redirect_url' => $this->scalarString($redirect['redirect_url'] ?? null),
                'redirect_campaign' => $this->remapForeignKey($redirect, 'redirect_campaign', $lookups['campaigns']['by_id'] ?? []),
                'redirect_lp' => $this->remapForeignKey($redirect, 'redirect_lp', $lookups['landing_pages']['by_id'] ?? []),
                'weight' => self::comparedWeight($this->scalarString($redirect['weight'] ?? null)),
                'name' => $this->scalarString($redirect['name'] ?? null),
            ];
        }

        return self::inOneOrder($normalized);
    }

    /** A destination's weight as compared: none is 0, which is the share the redirects give it and what the sync sends. */
    private static function comparedWeight(string $weight): string
    {
        return $weight === '' ? '0' : $weight;
    }

    /**
     * Entries whose order means nothing, in one order whatever order they
     * were listed in: by every field. A key of some fields left two entries
     * that differ in another in the order listed, and the same entries
     * listed in another order compared as changed.
     *
     * @param list<array<string, string>> $entries
     * @return list<array<string, string>>
     */
    private static function inOneOrder(array $entries): array
    {
        $key = static fn (array $entry): string => json_encode(array_values($entry), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        usort($entries, static fn (array $left, array $right): int => strcmp($key($left), $key($right)));

        return $entries;
    }

    /** @param array<string, array<string, array<string, string>>> $lookups */
    private function referenceNaturalByEntity(string $entity, string $sourceId, array $lookups): string
    {
        return match ($entity) {
            'aff-networks' => $lookups['aff_networks']['by_id'][$sourceId] ?? '',
            'ppc-networks' => $lookups['ppc_networks']['by_id'][$sourceId] ?? '',
            'ppc-accounts' => $lookups['ppc_accounts']['by_id'][$sourceId] ?? '',
            'campaigns' => $lookups['campaigns']['by_id'][$sourceId] ?? '',
            'landing-pages' => $lookups['landing_pages']['by_id'][$sourceId] ?? '',
            'text-ads' => $lookups['text_ads']['by_id'][$sourceId] ?? '',
            'rotators' => $lookups['rotators']['by_id'][$sourceId] ?? '',
            default => '',
        };
    }

    /** @param array<string, array<string, array<string, string>>> $lookups */
    private function referenceIdByNatural(string $entity, string $natural, array $lookups): string
    {
        return match ($entity) {
            'aff-networks' => $lookups['aff_networks']['by_natural'][$natural] ?? '',
            'ppc-networks' => $lookups['ppc_networks']['by_natural'][$natural] ?? '',
            'ppc-accounts' => $lookups['ppc_accounts']['by_natural'][$natural] ?? '',
            'campaigns' => $lookups['campaigns']['by_natural'][$natural] ?? '',
            'landing-pages' => $lookups['landing_pages']['by_natural'][$natural] ?? '',
            'text-ads' => $lookups['text_ads']['by_natural'][$natural] ?? '',
            'rotators' => $lookups['rotators']['by_natural'][$natural] ?? '',
            default => '',
        };
    }

    /**
     * Count a record that failed and say why, by name: a remote refusal is
     * described with the status and message the other instance answered
     * (RemoteApiException). This recorded $error->getMessage(), and a
     * remote refusal's message was "Internal server error" - a 409 from a
     * force-update whose target changed after the sync read it read exactly
     * like an outage, and the conflict metric (which matched "version
     * mismatch" in that text) never counted one.
     *
     * A 409 to a write this sync made ($refusedWrite: the request was the
     * write itself, not a step after it) is a conflict: the target refused
     * it, so nothing was written, and the record is listed in `conflicts`
     * with what to do. It is not retried here or by the job: re-sending it
     * after a re-read would force the source over whatever change the 409
     * protected (CLAUDE.md #13); re-running the sync is the caller's call.
     *
     * A failure that stops the whole sync (SyncException: a URL refused, a
     * cap reached) stops it with skip_errors too: the next record would meet
     * it again.
     *
     * @param array<string, mixed> $result
     * @return bool whether to go on (skip_errors)
     */
    private function recordSyncError(
        array &$result,
        string $entity,
        string $key,
        \Throwable $error,
        bool $skipErrors,
        string $operation = '',
        string $targetId = '',
        bool $refusedWrite = false
    ): bool {
        $result['failed']++;
        $what = SyncFailure::report($error, self::where($entity, $key, $operation));
        $result['errors'][] = sprintf('%s[%s]: %s%s', $entity, $key, $operation !== '' ? $operation . ': ' : '', $what);
        if ($refusedWrite && $error instanceof RemoteApiException && $error->isConflict()) {
            $this->store->incrementMetric('conflicts', 1);
            $result['conflicted'] = (int)($result['conflicted'] ?? 0) + 1;
            $result['conflicts'][] = [
                'entity' => $entity,
                'key' => $key,
                'operation' => $operation,
                'target_id' => $targetId !== '' ? $targetId : null,
                'status' => $error->remoteStatus,
                'reason' => $error->remoteMessage,
                'written' => false,
                'next_step' => 'The target refused this write: the record changed after this sync read it, or a '
                    . 'matching one already exists. Nothing was written, and it is not retried by itself. Re-run '
                    . 'the sync to compare against the target as it is now (plan first to see the difference).',
            ];
        }
        if (SyncException::in($error)?->stopsSync === true) {
            return false;
        }
        return $skipErrors;
    }

    /** How a record's failure is named in the job and in the server's error log. */
    private static function where(string $entity, string $key, string $operation): string
    {
        return sprintf('%s[%s] %s', $entity, $key, $operation !== '' ? $operation : 'sync');
    }

    /**
     * What a run stops with: the record and operation named, the cause
     * described, the conflict record when the cause is one (the job runner
     * does not retry a conflict), and what the run had written by then
     * (CLAUDE.md #13): the entities finished, and this one so far.
     *
     * @param array<string, array<string, mixed>> $results the entities finished
     * @param array<string, mixed> $result this entity's, after recordSyncError()
     * @param bool $updated whether this record's own update landed before what failed after it
     */
    private function stopped(
        array $results,
        bool $dryRun,
        array $result,
        string $entity,
        string $key,
        string $operation,
        \Throwable $error,
        bool $updated = false
    ): SyncRecordException {
        $conflicts = is_array($result['conflicts'] ?? null) ? $result['conflicts'] : [];
        $last = $conflicts !== [] ? $conflicts[array_key_last($conflicts)] : null;
        $conflict = is_array($last) && ($last['key'] ?? null) === $key && ($last['operation'] ?? null) === $operation
            && $error instanceof RemoteApiException && $error->isConflict() ? $last : null;

        $written = [];
        if (!$dryRun) {
            $result['updated'] = (int) ($result['updated'] ?? 0) + ($updated ? 1 : 0);
            foreach ($results + [$entity => $result] as $name => $counts) {
                $done = array_filter([
                    'created' => (int) ($counts['created'] ?? 0),
                    'updated' => (int) ($counts['updated'] ?? 0),
                    'pruned' => (int) ($counts['pruned'] ?? 0),
                ]);
                if ($done !== []) {
                    $written[$name] = $done;
                }
            }
        }

        // recordSyncError() logged it, under the same name.
        $what = SyncFailure::describe($error, self::where($entity, $key, $operation));

        return new SyncRecordException($entity, $key, $operation, $what, $conflict, $error, $written);
    }

    /** @param array<string, array<string, string>> $mappings */
    private function recordMapping(array &$mappings, string $entity, array $sourceRow, array $targetRow): void
    {
        $sourceId = $this->firstStringFromRow($sourceRow, ...self::ENTITY_ID_FIELDS[$entity]);
        $targetId = $this->firstStringFromRow($targetRow, ...self::ENTITY_ID_FIELDS[$entity]);
        if ($sourceId === '' || $targetId === '') {
            return;
        }
        if (!isset($mappings[$entity])) {
            $mappings[$entity] = [];
        }
        $mappings[$entity][$sourceId] = $targetId;
    }

    /** @param array<string, array<string, string>> $mappings */
    private function recordMappingById(array &$mappings, string $entity, array $sourceRow, string $targetId): void
    {
        $sourceId = $this->firstStringFromRow($sourceRow, ...self::ENTITY_ID_FIELDS[$entity]);
        if ($sourceId === '' || $targetId === '') {
            return;
        }
        if (!isset($mappings[$entity])) {
            $mappings[$entity] = [];
        }
        $mappings[$entity][$sourceId] = $targetId;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function comparableEqual(array $a, array $b): bool
    {
        $left = $a;
        $right = $b;
        $this->sortRecursive($left);
        $this->sortRecursive($right);

        $leftJson = json_encode($left, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $rightJson = json_encode($right, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Two records that cannot be encoded are both false, which is not "equal" (CLAUDE.md #1).
        return $leftJson !== false && $rightJson !== false && $leftJson === $rightJson;
    }

    /** @param array<string, mixed> $row */
    private function comparableHash(array $row): string
    {
        $copy = $row;
        $this->sortRecursive($copy);
        $json = json_encode($copy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            // A random fallback would silently defeat incremental-sync
            // hash matching (every run re-syncs every record, forever).
            throw SyncException::recordUnusable('a record could not be read for comparison: ' . json_last_error_msg());
        }
        return sha1($json);
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array<int, string>
     */
    private function changedFields(array $a, array $b): array
    {
        $keys = [];
        foreach ($a as $k => $_) {
            $keys[$k] = true;
        }
        foreach ($b as $k => $_) {
            $keys[$k] = true;
        }

        $sorted = array_keys($keys);
        sort($sorted, SORT_STRING);

        $out = [];
        foreach ($sorted as $key) {
            // As comparableEqual() compares the records: a field read another
            // way (NULL and '' as one) left a changed record naming no field.
            if (
                array_key_exists($key, $a) !== array_key_exists($key, $b)
                || !$this->comparableEqual(['value' => $a[$key] ?? null], ['value' => $b[$key] ?? null])
            ) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $arr */
    private function sortRecursive(array &$arr): void
    {
        foreach ($arr as &$value) {
            if (is_array($value)) {
                $this->sortRecursive($value);
            }
        }
        ksort($arr);
    }

    private function firstStringFromRow(array $row, string ...$keys): string
    {
        foreach ($keys as $key) {
            $val = $this->scalarString($row[$key] ?? null);
            if ($val !== '') {
                return $val;
            }
        }
        return '';
    }

    private function scalarString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return trim($value);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        return trim((string)$value);
    }

    /** @param mixed $raw */
    private function normalizeEntitySet(mixed $raw): array
    {
        $out = [];
        if (!is_array($raw)) {
            return $out;
        }
        foreach ($raw as $value) {
            $entity = trim((string)$value);
            if ($entity !== '') {
                $out[$entity] = true;
            }
        }
        return $out;
    }

    private function envFlagEnabled(string $name, bool $default): bool
    {
        $raw = getenv($name);
        if (!is_string($raw)) {
            return $default;
        }

        $value = strtolower(trim($raw));
        if ($value === '') {
            return $default;
        }

        return !in_array($value, ['0', 'false', 'no', 'off', 'disabled'], true);
    }

    /**
     * Single source of truth for the source/target pair key. Prune tokens,
     * manifests, and audit records must all agree on this formula — an
     * independent copy that drifts silently breaks token validation and
     * incremental manifests.
     */
    public static function pairKeyFor(array $sourceProfile, array $targetProfile): string
    {
        return sha1(
            strtolower((string)($sourceProfile['url'] ?? '')) . '|' . strtolower((string)($targetProfile['url'] ?? ''))
        );
    }

    private function pairKey(array $sourceProfile, array $targetProfile): string
    {
        return self::pairKeyFor($sourceProfile, $targetProfile);
    }

    private function profileLabel(array $profile): string
    {
        $name = trim((string)($profile['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        return (string)($profile['url'] ?? 'unknown');
    }
}
