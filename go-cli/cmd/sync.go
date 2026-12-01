package cmd

import (
	"crypto/sha1"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"sort"
	"strings"
	"time"

	"p202/internal/api"
	"p202/internal/metrics"
	"p202/internal/output"
	syncdata "p202/internal/sync"
	"p202/internal/syncstate"

	"github.com/spf13/cobra"
)

var syncDependencyOrder = []string{
	"aff-networks",
	"ppc-networks",
	"ppc-accounts",
	"campaigns",
	"landing-pages",
	"text-ads",
	"rotators",
	"trackers",
}

var syncEntityIDFields = map[string][]string{
	"aff-networks":  {"aff_network_id", "id"},
	"ppc-networks":  {"ppc_network_id", "id"},
	"ppc-accounts":  {"ppc_account_id", "id"},
	"campaigns":     {"aff_campaign_id", "id"},
	"landing-pages": {"landing_page_id", "id"},
	"text-ads":      {"text_ad_id", "id"},
	"rotators":      {"id"},
	"trackers":      {"tracker_id", "id"},
}

var syncFKDependencies = map[string]map[string]string{
	"ppc-accounts": {
		"ppc_network_id": "ppc-networks",
	},
	"campaigns": {
		"aff_network_id": "aff-networks",
	},
	"landing-pages": {
		"aff_campaign_id": "campaigns",
	},
	"text-ads": {
		"aff_campaign_id": "campaigns",
		"landing_page_id": "landing-pages",
	},
	"rotators": {
		"default_campaign": "campaigns",
		"default_lp":       "landing-pages",
	},
	"trackers": {
		"aff_campaign_id": "campaigns",
		"ppc_account_id":  "ppc-accounts",
		"landing_page_id": "landing-pages",
		"text_ad_id":      "text-ads",
		"rotator_id":      "rotators",
	},
}

type syncOptions struct {
	DryRun      bool
	SkipErrors  bool
	ForceUpdate bool
	Incremental bool
}

type syncRunOutput struct {
	Results     map[string]syncdata.EntityResult
	IDMap       *syncdata.IDMapping
	SourceNames map[string]map[string]string
	SourceHash  map[string]map[string]string
}

var syncCmd = &cobra.Command{
	Use:   "sync <entity|all>",
	Short: "Sync entities from one profile to another",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		opts, fromProfile, toProfile, err := readSyncFlags(cmd)
		if err != nil {
			return err
		}
		return executeSync(args[0], fromProfile, toProfile, opts)
	},
}

var syncStatusCmd = &cobra.Command{
	Use:   "status",
	Short: "Show sync status and drift summary between profiles",
	RunE: func(cmd *cobra.Command, args []string) error {
		fromProfile := firstFlag(cmd, "from", "source")
		toProfile := firstFlag(cmd, "to", "target")
		if fromProfile == "" || toProfile == "" {
			return validationError("--from and --to are required").WithHint("Pass profile names, e.g. --from prod --to staging; `p202 config list-profiles` shows them.")
		}
		if handled, err := tryServerSyncRead("sync/status", fromProfile, toProfile); err != nil {
			return err
		} else if handled {
			return nil
		}

		manifest, err := syncstate.LoadManifest(fromProfile, toProfile)
		if err != nil {
			return err
		}

		sourceClient, err := api.NewFromProfile(fromProfile)
		if err != nil {
			return err
		}
		targetClient, err := api.NewFromProfile(toProfile)
		if err != nil {
			return err
		}
		sourceData, err := fetchPortableEntityData(sourceClient)
		if err != nil {
			return err
		}
		targetData, err := fetchPortableEntityData(targetClient)
		if err != nil {
			return err
		}

		perEntity := map[string]map[string]interface{}{}
		for _, entity := range syncDependencyOrder {
			sourceIDs := collectEntityIDs(entity, sourceData[entity])
			targetIDs := collectEntityIDs(entity, targetData[entity])
			mappings := manifest.Mappings[entity]

			missingSource := 0
			missingTarget := 0
			for sourceID, entry := range mappings {
				if !sourceIDs[sourceID] {
					missingSource++
				}
				if !targetIDs[entry.TargetID] {
					missingTarget++
				}
			}

			newSource := 0
			for sourceID := range sourceIDs {
				if _, ok := mappings[sourceID]; !ok {
					newSource++
				}
			}

			perEntity[entity] = map[string]interface{}{
				"source_count":      len(sourceData[entity]),
				"target_count":      len(targetData[entity]),
				"mapping_count":     len(mappings),
				"new_source":        newSource,
				"missing_on_source": missingSource,
				"missing_on_target": missingTarget,
			}
		}

		payload, err := json.Marshal(map[string]interface{}{
			"source":    fromProfile,
			"target":    toProfile,
			"last_sync": manifest.LastSync,
			"data":      perEntity,
		})
		if err != nil {
			return fmt.Errorf("encoding output: %w", err)
		}
		return render(payload)
	},
}

var syncHistoryCmd = &cobra.Command{
	Use:   "history",
	Short: "Show sync history between profiles",
	RunE: func(cmd *cobra.Command, args []string) error {
		fromProfile := firstFlag(cmd, "from", "source")
		toProfile := firstFlag(cmd, "to", "target")
		if fromProfile == "" || toProfile == "" {
			return validationError("--from and --to are required").WithHint("Pass profile names, e.g. --from prod --to staging; `p202 config list-profiles` shows them.")
		}
		if handled, err := tryServerSyncRead("sync/history", fromProfile, toProfile); err != nil {
			return err
		} else if handled {
			return nil
		}

		manifest, err := syncstate.LoadManifest(fromProfile, toProfile)
		if err != nil {
			return err
		}

		payload, err := json.Marshal(map[string]interface{}{
			"source":    fromProfile,
			"target":    toProfile,
			"last_sync": manifest.LastSync,
			"data":      manifest.History,
		})
		if err != nil {
			return fmt.Errorf("encoding output: %w", err)
		}
		return render(payload)
	},
}

var reSyncCmd = &cobra.Command{
	Use:   "re-sync",
	Short: "Run incremental sync using stored sync manifest",
	RunE: func(cmd *cobra.Command, args []string) error {
		opts, fromProfile, toProfile, err := readSyncFlags(cmd)
		if err != nil {
			return err
		}
		opts.Incremental = true
		return executeSync("all", fromProfile, toProfile, opts)
	},
}

func executeSync(entityArg, fromProfile, toProfile string, opts syncOptions) error {
	// A sync resolves each entity's foreign keys from ids the preceding
	// creates returned. A staged create returns a proposal, not a record, so
	// those ids do not exist yet: the run would count proposals as synced,
	// then fail to resolve the dependents, leaving a half-usable proposal
	// queue and a sync history that never happened. The server-side path
	// refuses `staged=1` on sync/jobs already, but that rejection is
	// swallowed by the probe-and-fall-back below, so refuse here where it is
	// still one clear answer.
	if api.StagedMode() {
		return validationError("sync cannot be staged").
			WithHint("Sync needs the ids that staged creates do not have yet. Drop --staged; use `--dry-run` to see what a sync would change, or stage individual writes instead.")
	}

	done := metrics.Timer("sync", entityArg)
	if handled, err := tryServerSideSync(entityArg, fromProfile, toProfile, opts); err != nil {
		done(false, err.Error())
		return err
	} else if handled {
		done(true, "")
		return nil
	}

	entities, err := selectedSyncEntities(entityArg)
	if err != nil {
		done(false, err.Error())
		return err
	}

	var releaseLock func()
	if !opts.DryRun {
		releaseLock, err = syncstate.AcquireLock(fromProfile, toProfile)
		if err != nil {
			done(false, err.Error())
			return err
		}
		defer releaseLock()
	}

	var manifest *syncstate.Manifest
	if opts.Incremental || !opts.DryRun {
		manifest, err = syncstate.LoadManifest(fromProfile, toProfile)
		if err != nil {
			done(false, err.Error())
			return err
		}
	}

	runOutput, err := runSyncProfiles(entities, fromProfile, toProfile, opts, manifest)
	if err != nil {
		done(false, err.Error())
		return err
	}

	if !opts.DryRun {
		now := time.Now().UTC()
		for entity, mappings := range runOutput.IDMap.All() {
			for sourceID, targetID := range mappings {
				sourceName := runOutput.SourceNames[entity][sourceID]
				sourceHash := runOutput.SourceHash[entity][sourceID]
				manifest.SetMapping(entity, sourceID, targetID, sourceName, sourceHash, now)
			}
		}
		manifest.RecordHistory(runOutput.Results, opts.DryRun, now)
		if err := syncstate.SaveManifestAtomic(manifest); err != nil {
			done(false, err.Error())
			return err
		}
	}

	done(true, "")
	payload, err := json.Marshal(map[string]interface{}{
		"source":       fromProfile,
		"target":       toProfile,
		"dry_run":      opts.DryRun,
		"force_update": opts.ForceUpdate,
		"incremental":  opts.Incremental,
		"results":      runOutput.Results,
	})
	if err != nil {
		return fmt.Errorf("encoding output: %w", err)
	}
	if err := render(payload); err != nil {
		return err
	}
	// --skip-errors goes on past a failed record; it does not make the sync
	// a success. It exited 0 with records failed, which a script reads as
	// everything synced. The results list each failure.
	failed := 0
	for _, r := range runOutput.Results {
		failed += r.Failed
	}
	if failed > 0 {
		return partialFailureError("%d record(s) failed to sync; the results list each under errors", failed).
			WithHint("Fix the cause on the source (or the target) and run the same sync again: records already synced are found on the target by their natural key, not created twice.")
	}
	return nil
}

func runSyncProfiles(entities []string, fromProfile, toProfile string, opts syncOptions, manifest *syncstate.Manifest) (*syncRunOutput, error) {
	sourceClient, err := api.NewFromProfile(fromProfile)
	if err != nil {
		return nil, err
	}
	targetClient, err := api.NewFromProfile(toProfile)
	if err != nil {
		return nil, err
	}

	sourceData, err := fetchPortableEntityData(sourceClient)
	if err != nil {
		return nil, fmt.Errorf("fetch source profile data: %w", err)
	}
	targetData, err := fetchPortableEntityData(targetClient)
	if err != nil {
		return nil, fmt.Errorf("fetch target profile data: %w", err)
	}

	sourceLookups := buildEntityLookups(sourceData)
	targetLookups := buildEntityLookups(targetData)

	if dups := duplicatedNaturalKeys(entities, sourceData, targetData, sourceLookups, targetLookups); len(dups) > 0 {
		return nil, keysNotUniqueError(dups)
	}

	idMap := syncdata.NewIDMapping()
	sourceNames := map[string]map[string]string{}
	sourceHashes := map[string]map[string]string{}
	results := map[string]syncdata.EntityResult{}

	for _, currentEntity := range entities {
		result := syncdata.EntityResult{}
		targetIndex := buildEntityIndex(currentEntity, targetData[currentEntity], targetLookups)
		sourceRows := append([]map[string]interface{}(nil), sourceData[currentEntity]...)
		sort.SliceStable(sourceRows, func(i, j int) bool {
			return naturalKeyForEntity(currentEntity, sourceRows[i], sourceLookups) < naturalKeyForEntity(currentEntity, sourceRows[j], sourceLookups)
		})

		sourceNames[currentEntity] = map[string]string{}
		sourceHashes[currentEntity] = map[string]string{}

		for _, sourceRow := range sourceRows {
			key := naturalKeyForEntity(currentEntity, sourceRow, sourceLookups)
			sourceID := firstStringFromRow(sourceRow, syncEntityIDFields[currentEntity]...)
			if sourceID != "" {
				sourceNames[currentEntity][sourceID] = key
			}
			if key == "" {
				err := fmt.Errorf("source record has empty natural key")
				if !handleSyncRecordError(currentEntity, key, err, opts.SkipErrors, &result) {
					return nil, err
				}
				continue
			}

			sourceComparable := normalizeComparableRecord(currentEntity, sourceRow, sourceLookups)
			sourceHash := comparableHash(sourceComparable)
			if sourceID != "" {
				sourceHashes[currentEntity][sourceID] = sourceHash
			}

			if opts.Incremental && manifest != nil && sourceID != "" {
				if entry, exists := manifest.GetMapping(currentEntity, sourceID); exists {
					// "" means no fingerprint (see comparableHash); it must never
					// satisfy the unchanged-skip, else unencodable rows are
					// silently dropped from every incremental sync.
					if entry.SourceHash != "" && entry.SourceHash == sourceHash {
						result.Skipped++
						idMap.Set(currentEntity, sourceID, entry.TargetID)
						continue
					}
					if !opts.ForceUpdate {
						result.Skipped++
						continue
					}

					if rulesErr := rulesNotCarried(currentEntity, sourceRow); rulesErr != nil {
						if !handleSyncRecordError(currentEntity, key, rulesErr, opts.SkipErrors, &result) {
							return nil, rulesErr
						}
						continue
					}
					payload, payloadErr := buildSyncPayload(currentEntity, sourceRow, sourceLookups, targetLookups)
					if payloadErr != nil {
						if !handleSyncRecordError(currentEntity, key, payloadErr, opts.SkipErrors, &result) {
							return nil, payloadErr
						}
						continue
					}

					if !opts.DryRun {
						if _, err := targetClient.Put(portableEntities[currentEntity]+"/"+entry.TargetID, payload); err != nil {
							if !handleSyncRecordError(currentEntity, key, err, opts.SkipErrors, &result) {
								return nil, err
							}
							continue
						}
						updated := cloneMap(payload)
						updated[syncEntityIDFields[currentEntity][0]] = parseNumericOrString(entry.TargetID)
						targetData[currentEntity] = append(targetData[currentEntity], updated)
						targetLookups = buildEntityLookups(targetData)
					}

					idMap.Set(currentEntity, sourceID, entry.TargetID)
					result.Synced++
					continue
				}
			}

			targetRow, exists := targetIndex[key]
			payload, payloadErr := buildSyncPayload(currentEntity, sourceRow, sourceLookups, targetLookups)
			if payloadErr != nil {
				if !handleSyncRecordError(currentEntity, key, payloadErr, opts.SkipErrors, &result) {
					return nil, payloadErr
				}
				continue
			}

			if exists {
				targetComparable := normalizeComparableRecord(currentEntity, targetRow, targetLookups)
				if comparableEqual(sourceComparable, targetComparable) {
					result.Skipped++
					recordEntityMapping(currentEntity, sourceRow, targetRow, idMap)
					continue
				}
				if !opts.ForceUpdate {
					result.Skipped++
					continue
				}

				if rulesErr := rulesNotCarried(currentEntity, sourceRow); rulesErr != nil {
					if !handleSyncRecordError(currentEntity, key, rulesErr, opts.SkipErrors, &result) {
						return nil, rulesErr
					}
					continue
				}

				targetID := firstStringFromRow(targetRow, syncEntityIDFields[currentEntity]...)
				if targetID == "" {
					err := fmt.Errorf("target record missing ID for key %q", key)
					if !handleSyncRecordError(currentEntity, key, err, opts.SkipErrors, &result) {
						return nil, err
					}
					continue
				}

				if !opts.DryRun {
					if _, err := targetClient.Put(portableEntities[currentEntity]+"/"+targetID, payload); err != nil {
						if !handleSyncRecordError(currentEntity, key, err, opts.SkipErrors, &result) {
							return nil, err
						}
						continue
					}
					updated := cloneMap(payload)
					updated[syncEntityIDFields[currentEntity][0]] = parseNumericOrString(targetID)
					targetIndex[key] = updated
					replaceEntityRecord(targetData, currentEntity, key, updated, targetLookups)
					targetLookups = buildEntityLookups(targetData)
				}

				recordEntityMapping(currentEntity, sourceRow, targetRow, idMap)
				result.Synced++
				continue
			}

			if rulesErr := rulesNotCarried(currentEntity, sourceRow); rulesErr != nil {
				if !handleSyncRecordError(currentEntity, key, rulesErr, opts.SkipErrors, &result) {
					return nil, rulesErr
				}
				continue
			}

			if opts.DryRun {
				result.Synced++
				continue
			}

			resp, err := targetClient.Post(portableEntities[currentEntity], payload)
			if err != nil {
				if !handleSyncRecordError(currentEntity, key, err, opts.SkipErrors, &result) {
					return nil, err
				}
				continue
			}

			createdID := extractCreatedEntityID(currentEntity, resp)
			created := cloneMap(payload)
			if createdID != "" {
				created[syncEntityIDFields[currentEntity][0]] = parseNumericOrString(createdID)
			}
			targetData[currentEntity] = append(targetData[currentEntity], created)
			targetLookups = buildEntityLookups(targetData)
			targetIndex[naturalKeyForEntity(currentEntity, created, targetLookups)] = created
			recordEntityMappingByID(currentEntity, sourceRow, createdID, idMap)

			result.Synced++
		}

		results[currentEntity] = result
	}

	return &syncRunOutput{
		Results:     results,
		IDMap:       idMap,
		SourceNames: sourceNames,
		SourceHash:  sourceHashes,
	}, nil
}

func readSyncFlags(cmd *cobra.Command) (syncOptions, string, string, error) {
	fromProfile := firstFlag(cmd, "from", "source")
	toProfile := firstFlag(cmd, "to", "target")
	if fromProfile == "" || toProfile == "" {
		return syncOptions{}, "", "", validationError("--from and --to are required").WithHint("Pass profile names, e.g. --from prod --to staging; `p202 config list-profiles` shows them.")
	}

	dryRun, _ := cmd.Flags().GetBool("dry-run")
	skipErrors, _ := cmd.Flags().GetBool("skip-errors")
	forceUpdate, _ := cmd.Flags().GetBool("force-update")

	return syncOptions{
		DryRun:      dryRun,
		SkipErrors:  skipErrors,
		ForceUpdate: forceUpdate,
	}, fromProfile, toProfile, nil
}

func selectedSyncEntities(entity string) ([]string, error) {
	if entity == "all" {
		return append([]string(nil), syncDependencyOrder...), nil
	}
	if _, ok := portableEntities[entity]; !ok {
		return nil, validationError("unsupported entity %q (supported: all, %s)", entity, strings.Join(sortedPortableEntities(), ", ")).WithHint("Pass one of those as the first argument; `all` syncs every entity in dependency order.")
	}
	return []string{entity}, nil
}

func buildEntityIndex(entity string, rows []map[string]interface{}, lookups entityLookups) map[string]map[string]interface{} {
	index := map[string]map[string]interface{}{}
	for _, row := range rows {
		key := naturalKeyForEntity(entity, row, lookups)
		if key == "" {
			continue
		}
		index[key] = row
	}
	return index
}

func buildSyncPayload(entity string, sourceRow map[string]interface{}, sourceLookups, targetLookups entityLookups) (map[string]interface{}, error) {
	payload := stripImmutableFields(entity, sourceRow)
	deps := syncFKDependencies[entity]
	for fkField, refEntity := range deps {
		rawSourceID := scalarString(sourceRow[fkField])
		if rawSourceID == "" || rawSourceID == "0" {
			continue
		}

		sourceNatural := referenceNaturalByEntity(refEntity, rawSourceID, sourceLookups)
		if sourceNatural == "" {
			return nil, withHint(fmt.Errorf("unresolvable source foreign key %s=%s (entity %s)", fkField, rawSourceID, entity), "The source record references a %s that does not exist on the source; fix or remove the dangling reference there, or sync with --skip-errors to leave that record out.", fkField)
		}

		targetID := referenceIDByNatural(refEntity, sourceNatural, targetLookups)
		if targetID == "" {
			return nil, withHint(fmt.Errorf("unresolvable target foreign key %s via %s=%s", fkField, refEntity, sourceNatural), "The target has no %s matching the source's; sync that entity first (dependency order: aff-network/ppc-network -> ppc-account -> campaign -> landing-page -> text-ad -> rotator -> tracker) or run `p202 sync all`.", refEntity)
		}

		payload[fkField] = parseNumericOrString(targetID)
	}

	return payload, nil
}

func referenceNaturalByEntity(entity, sourceID string, lookups entityLookups) string {
	switch entity {
	case "aff-networks":
		return lookups.affNetworks[sourceID]
	case "ppc-networks":
		return lookups.ppcNetworks[sourceID]
	case "ppc-accounts":
		return lookups.ppcAccounts[sourceID]
	case "campaigns":
		return lookups.campaigns[sourceID]
	case "landing-pages":
		return lookups.landingPages[sourceID]
	case "text-ads":
		return lookups.textAds[sourceID]
	case "rotators":
		return lookups.rotators[sourceID]
	default:
		return ""
	}
}

func referenceIDByNatural(entity, natural string, lookups entityLookups) string {
	switch entity {
	case "aff-networks":
		return lookups.affNetworkIDs[natural]
	case "ppc-networks":
		return lookups.ppcNetworkIDs[natural]
	case "ppc-accounts":
		return lookups.ppcAccountIDs[natural]
	case "campaigns":
		return lookups.campaignIDs[natural]
	case "landing-pages":
		return lookups.landingPageIDs[natural]
	case "text-ads":
		return lookups.textAdIDs[natural]
	case "rotators":
		return lookups.rotatorIDs[natural]
	default:
		return ""
	}
}

func parseNumericOrString(raw string) interface{} {
	if raw == "" {
		return raw
	}
	return raw
}

func cloneMap(in map[string]interface{}) map[string]interface{} {
	out := map[string]interface{}{}
	for k, v := range in {
		out[k] = v
	}
	return out
}

func extractCreatedEntityID(entity string, resp []byte) string {
	obj, err := parseDataObject(resp)
	if err != nil {
		return ""
	}
	return firstStringFromRow(obj, syncEntityIDFields[entity]...)
}

func recordEntityMapping(entity string, sourceRow, targetRow map[string]interface{}, idMap *syncdata.IDMapping) {
	sourceID := firstStringFromRow(sourceRow, syncEntityIDFields[entity]...)
	targetID := firstStringFromRow(targetRow, syncEntityIDFields[entity]...)
	idMap.Set(entity, sourceID, targetID)
}

func recordEntityMappingByID(entity string, sourceRow map[string]interface{}, targetID string, idMap *syncdata.IDMapping) {
	sourceID := firstStringFromRow(sourceRow, syncEntityIDFields[entity]...)
	idMap.Set(entity, sourceID, targetID)
}

func replaceEntityRecord(targetData map[string][]map[string]interface{}, entity, key string, updated map[string]interface{}, lookups entityLookups) {
	rows := targetData[entity]
	for i, row := range rows {
		if naturalKeyForEntity(entity, row, lookups) == key {
			rows[i] = updated
			targetData[entity] = rows
			return
		}
	}
	targetData[entity] = append(targetData[entity], updated)
}

// handleSyncRecordError records a record's failure and says whether to go on.
// --skip-errors goes past a record's own failure, never past the key's: a 401
// or 403 fails every later record the same way, and so does a 429 until its
// window passes, so either stops the run.
func handleSyncRecordError(entity, key string, err error, skipErrors bool, result *syncdata.EntityResult) bool {
	result.Failed++
	msg := fmt.Sprintf("%s[%s]: %v", entity, key, err)
	result.Errors = append(result.Errors, msg)
	cat := api.ErrorCategory(err)
	return skipErrors && cat != "auth" && cat != "rate_limited"
}

// comparableHash fingerprints a record for incremental-sync change detection.
// A row that cannot be encoded returns "" — never a real hash — because hashing
// the nil bytes from a failed Marshal gave every unencodable row the SAME
// digest, so a changed record could match its stored hash and be skipped as
// unchanged. Callers must treat "" as "no fingerprint" (see the skip check in
// runSyncProfiles), which errs toward re-syncing.
func comparableHash(row map[string]interface{}) string {
	data, err := json.Marshal(row)
	if err != nil {
		return ""
	}
	sum := sha1.Sum(data)
	return hex.EncodeToString(sum[:])
}

func collectEntityIDs(entity string, rows []map[string]interface{}) map[string]bool {
	out := map[string]bool{}
	for _, row := range rows {
		id := firstStringFromRow(row, syncEntityIDFields[entity]...)
		if id != "" {
			out[id] = true
		}
	}
	return out
}

func addSyncFlags(cmd *cobra.Command) {
	cmd.Flags().String("from", "", "Source profile name (alias: --source)")
	cmd.Flags().String("to", "", "Target profile name (alias: --target)")
	cmd.Flags().String("source", "", "Source profile name (alias of --from)")
	cmd.Flags().String("target", "", "Target profile name (alias of --to)")
	cmd.Flags().Bool("dry-run", false, "Show sync actions without writing")
	cmd.Flags().Bool("skip-errors", false, "Continue processing after record-level failures; exits 5 when any record failed, and a 401 or 403 still stops it")
	cmd.Flags().Bool("force-update", false, "Update mismatched target records")
}

// firstFlag returns the first non-empty value among the given flag names, so a
// flag and its alias (e.g. --from / --source) resolve to one value.
func firstFlag(cmd *cobra.Command, names ...string) string {
	for _, n := range names {
		if v, _ := cmd.Flags().GetString(n); strings.TrimSpace(v) != "" {
			return strings.TrimSpace(v)
		}
	}
	return ""
}

// syncPollInterval is the wait between the polls of a server-side job.
var syncPollInterval = 250 * time.Millisecond

func tryServerSideSync(entityArg, fromProfile, toProfile string, opts syncOptions) (bool, error) {
	orchestrator, err := api.NewFromProfile(fromProfile)
	if err != nil {

		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}
	if !orchestrator.SupportsCapability("sync_features", "async_jobs") {

		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}

	sourceConn, err := loadProfileConnection(fromProfile)
	if err != nil {

		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}
	targetConn, err := loadProfileConnection(toProfile)
	if err != nil {

		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}

	payload := map[string]interface{}{
		"entity":       entityArg,
		"source":       sourceConn,
		"target":       targetConn,
		"dry_run":      opts.DryRun,
		"skip_errors":  opts.SkipErrors,
		"force_update": opts.ForceUpdate,
		"incremental":  opts.Incremental,
	}

	endpoint := "sync/jobs"
	if opts.Incremental {
		endpoint = "sync/re-sync"
	}
	resp, err := orchestrator.Post(endpoint, payload)
	if err != nil {
		// A profile url the server will not call is its answer, not "server
		// sync unavailable": falling back would run the sync from this
		// machine instead and the refusal would never be read.
		if refused := syncURLRefusal(err, fromProfile, toProfile); refused != nil {
			return true, refused
		}
		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}

	obj, parseErr := parseDataObject(resp)
	// A failed status poll is not a failed sync: the job already exists on the
	// server, so returning anything that makes the caller fall back would run
	// the whole sync a second time. But it must not vanish either — the
	// rendered response is then the job-creation reply, not its outcome.
	var pollErr error
	// kickErr is the last request to run the server's worker, when it
	// failed: with every kick failing, nothing in this run starts the job.
	var kickErr error
	var jobID, lastStatus string
	var lastJobResp []byte
	if parseErr == nil {
		jobID = scalarString(obj["job_id"])
		if jobID != "" {
			for attempt := 0; attempt < 20; attempt++ {
				_, kickErr = orchestrator.Post("sync/worker/run", map[string]interface{}{"limit": 10})
				jobResp, getErr := orchestrator.Get("sync/jobs/"+jobID, nil)
				if getErr != nil {
					pollErr = getErr
					break
				}
				jobObj, objErr := parseDataObject(jobResp)
				if objErr != nil {
					pollErr = objErr
					break
				}
				status := strings.ToLower(strings.TrimSpace(scalarString(jobObj["status"])))
				lastStatus, lastJobResp = status, jobResp
				if status == "succeeded" || status == "failed" || status == "partial" || status == "cancelled" {
					if err := render(jobResp); err != nil {
						return true, err
					}
					// The job's own outcome is the command's: a failed,
					// partial or cancelled job exited 0 here, read by a
					// script as a sync that happened.
					if status != "succeeded" {
						hint := syncJobErrorHint(scalarString(jobObj["error_code"]))
						if hint == "" {
							hint = "Fix the cause and run the same sync again: records already synced are found on the target by their natural key, not created twice. `p202 sync history` lists past runs."
						}
						return true, partialFailureError("sync job %s ended %s; the job above lists what failed", jobID, status).
							WithHint("%s", hint)
					}
					return true, nil // server-side sync ran; the caller must not fall back
				}
				time.Sleep(syncPollInterval)
			}
		}
	}

	if pollErr == nil && kickErr != nil {
		if lastStatus == "running" {
			output.Success(
				"Warning: the request to run sync job %s failed (%v), but the server is running the job. "+
					"The output below is the job as it stood, not its result — `p202 sync status` shows how it ended.",
				jobID, kickErr)
			if err := render(lastJobResp); err != nil {
				return true, err
			}
			return true, nil // the job is running server-side; falling back would run the sync twice
		}
		return true, withHint(
			fmt.Errorf("sync job %s is still queued: the last request to run the server's sync worker failed: %w", jobID, kickErr),
			"The job stays queued on the --from profile's install (`p202 sync status` lists it). A queued job runs only when that install's sync worker runs: "+
				"the next `p202 sync` from that install starts it, and so does `202-cronjobs/sync-worker.php` where the server's crontab runs it, which a default install's does not. "+
				"Fix the cause above, then run the same sync again: it runs this job too, and records already synced are found on the target by their natural key, not created twice.")
	}

	if pollErr != nil {
		output.Success(
			"Warning: the sync job was created but its status could not be read (%v). "+
				"The output below is the job as queued, not its result — check `p202 sync status`.",
			pollErr)
	}
	if err := render(resp); err != nil {
		return true, err
	}

	// nilerr is right that an error was seen and nil is returned; that is
	// deliberate here and the warning above says so.
	return true, nil //nolint:nilerr // the job exists server-side; falling back would run the sync twice
}

// syncURLHint is the next step for a profile url the server that runs the
// sync will not call (WebhookGuard::checkSync()).
func syncURLHint(profile string) string {
	point := "Point the profile the error names (--from or --to) at its install's public https:// URL: `p202 --profile <name> config set-url https://…`. "
	if profile != "" {
		point = fmt.Sprintf("Point profile %q at its install's public https:// URL: `p202 --profile %s config set-url https://…`. ", profile, profile)
	}
	return "The server that runs the sync (the --from profile's install) calls both profiles' urls, and only public https:// addresses. " +
		point +
		"For an install on that server's own machine or network, its operator can admit the address with " +
		"P202_WEBHOOK_ALLOW_NETWORKS in that install's 202-config.php (for example 127.0.0.1/32 for the same machine), " +
		"which also allows http:// there; link-local and cloud metadata addresses are never admitted."
}

// syncURLRefusal is the 422 a sync job or plan is refused with when a
// profile's url is one the server will not call, with its hint; nil for any
// other error. Every path that has the server call the profiles, and falls
// back to this machine, asks it first
// (TestEveryPathThatSendsTheProfilesIsHeldToTheRefusal).
func syncURLRefusal(err error, fromProfile, toProfile string) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) || apiErr.Status != 422 {
		return nil
	}
	if _, ok := apiErr.FieldErrors["source.url"]; ok {
		return withHint(err, "%s", syncURLHint(fromProfile))
	}
	if _, ok := apiErr.FieldErrors["target.url"]; ok {
		return withHint(err, "%s", syncURLHint(toProfile))
	}
	return nil
}

// syncJobErrorHint is the next step for a server-side job that stopped for
// one of the reasons it names by error_code (SyncException); "" for the rest.
func syncJobErrorHint(code string) string {
	switch code {
	case "sync_url_refused":
		return syncURLHint("")
	case "sync_url_unresolved":
		return "A profile's host does not resolve from the server that runs the sync; the job tries again by itself. " +
			"Check the name in `p202 config list-profiles`, and that the server can resolve it."
	case "sync_limit":
		return "A remote answered more, or more slowly, than a sync reads (the error names the cap and the remote): " +
			"a Prosper202 API does not, so check that install with `p202 --profile <name> system health` before running the same sync again."
	case "sync_key_unreadable":
		return "The job's stored API key could not be opened on the server. Run the same `p202 sync` again: it queues a new job with the profiles' keys."
	case "sync_record_unusable":
		return "The error names the record and what the sync needs changed on the source (a name it matches by, or a record it refers to that the target lacks). " +
			"Change it and run the same sync again, or add --skip-errors to sync the rest."
	case "sync_key_not_unique":
		return "The error names each key that more than one record holds, on which side, and their ids. The sync matches records by that key, so it wrote nothing: " +
			"rename (or delete) the extra records on that side so each key names one record, then run the same sync again."
	case "sync_worker_lost":
		return "The server process running the job ended before it finished, and the job is not tried again by itself; the job's `written` lists what it had written. " +
			"Run the same `p202 sync` with --dry-run to see what is left, then without it to finish."
	case "sync_internal":
		return "The sync stopped on an error inside the server, not an answer from either instance; the error names the server's error log entry. " +
			"Check that install's error log, then run the same sync again."
	}
	return ""
}

func tryServerSyncRead(path, fromProfile, toProfile string) (bool, error) {
	orchestrator, err := api.NewFromProfile(fromProfile)
	if err != nil {

		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}
	if !orchestrator.SupportsCapability("sync_features", "async_jobs") {

		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}

	sourceConn, err := loadProfileConnection(fromProfile)
	if err != nil {

		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}
	targetConn, err := loadProfileConnection(toProfile)
	if err != nil {

		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}

	// scalarString instead of type assertions: loadProfileConnection builds
	// string values today, but a bare .(string) here would panic at a distance
	// if that map's shape ever changed in diff.go.
	params := map[string]string{
		"source[name]": scalarString(sourceConn["name"]),
		"source[url]":  scalarString(sourceConn["url"]),
		"target[name]": scalarString(targetConn["name"]),
		"target[url]":  scalarString(targetConn["url"]),
	}
	resp, err := orchestrator.Get(path, params)
	if err != nil {

		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means server-side sync is unavailable, so the caller runs the client-side path
	}
	if err := render(resp); err != nil {
		return true, err
	}

	return true, nil // server-side sync ran; the caller must not fall back
}

func init() {
	addSyncFlags(syncCmd)
	addSyncFlags(syncStatusCmd)
	addSyncFlags(syncHistoryCmd)
	addSyncFlags(reSyncCmd)

	syncCmd.AddCommand(syncStatusCmd, syncHistoryCmd)
	rootCmd.AddCommand(syncCmd, reSyncCmd)
}

// naturalKeyFields is what naturalKeyForEntity matches each entity by, as an
// error names it (SyncEngine::NATURAL_KEY_FIELDS).
var naturalKeyFields = map[string]string{
	"aff-networks":  "aff_network_name",
	"ppc-networks":  "ppc_network_name",
	"ppc-accounts":  "ppc_account_name",
	"campaigns":     "aff_campaign_name",
	"landing-pages": "landing_page_url",
	"text-ads":      "text_ad_name",
	"rotators":      "public_id",
	"trackers":      "tracker_id_public (or, for a tracker with none, its campaign, ppc account, landing page, text ad, rotator, click_cpc, click_cpa and click_cloaking)",
}

// duplicatedKey is a key more than one record of one side holds.
type duplicatedKey struct {
	side, entity, key string
	ids               []string
}

// duplicatedNaturalKeys is every key more than one record of a side holds,
// among the entities a sync of entities matches: those and every entity
// their references are carried through by name (syncFKDependencies). A sync
// indexes each side by that key, so a second record of one key would be
// written over the first's target record, and a reference to either would
// resolve to whichever was listed first (ROTATOR-21; the server's
// SyncEngine::duplicatedKeys()).
func duplicatedNaturalKeys(entities []string, sourceData, targetData map[string][]map[string]interface{}, sourceLookups, targetLookups entityLookups) []duplicatedKey {
	matched := map[string]bool{}
	queue := append([]string(nil), entities...)
	for len(queue) > 0 {
		entity := queue[0]
		queue = queue[1:]
		if matched[entity] {
			continue
		}
		matched[entity] = true
		for _, ref := range syncFKDependencies[entity] {
			queue = append(queue, ref)
		}
	}

	var out []duplicatedKey
	for _, entity := range syncDependencyOrder {
		if !matched[entity] {
			continue
		}
		for _, side := range []struct {
			name    string
			rows    []map[string]interface{}
			lookups entityLookups
		}{{"source", sourceData[entity], sourceLookups}, {"target", targetData[entity], targetLookups}} {
			ids := map[string][]string{}
			var order []string
			for _, row := range side.rows {
				key := naturalKeyForEntity(entity, row, side.lookups)
				if key == "" {
					continue
				}
				if _, seen := ids[key]; !seen {
					order = append(order, key)
				}
				id := firstStringFromRow(row, syncEntityIDFields[entity]...)
				if id == "" {
					id = "none"
				}
				ids[key] = append(ids[key], id)
			}
			for _, key := range order {
				if len(ids[key]) > 1 {
					out = append(out, duplicatedKey{side: side.name, entity: entity, key: key, ids: ids[key]})
				}
			}
		}
	}
	return out
}

// keysNotUniqueError refuses a sync whose keys name more than one record,
// naming each (the server's SyncException::keyNotUnique()).
func keysNotUniqueError(dups []duplicatedKey) error {
	named := make([]string, 0, len(dups))
	for i, d := range dups {
		if i == 10 {
			named[len(named)-1] += fmt.Sprintf("; and %d more", len(dups)-10)
			break
		}
		named = append(named, fmt.Sprintf("the %s holds %d %s with %s %q (ids %s)",
			d.side, len(d.ids), d.entity, naturalKeyFields[d.entity], d.key, strings.Join(d.ids, ", ")))
	}
	return validationError("the sync matches each record with one on the other side by its key, and a key here names more than one record, so it cannot tell which is which: %s. Nothing was written", strings.Join(named, "; ")).
		WithHint("Give each of those records its own value (rename, or delete the extra one) on that side so each key names one record, then run the same sync again.")
}

// rulesNotCarried refuses writing a redirector that has rules from this
// machine's sync (ROTATOR-26): it writes a redirector's own fields only, so
// the target's copy sent every visitor to its default, and the run counted it
// synced. The server's sync (sync jobs) writes the rules with the redirector.
func rulesNotCarried(entity string, sourceRow map[string]interface{}) error {
	if entity != "rotators" || len(toInterfaceSlice(sourceRow["rules"])) == 0 {
		return nil
	}
	return validationError("redirector %s (public_id %s) has %d rule(s), and a sync run on this machine writes a redirector without its rules, so it was not written",
		firstStringFromRow(sourceRow, "id"), scalarString(sourceRow["public_id"]), len(toInterfaceSlice(sourceRow["rules"]))).
		WithHint("Run the sync from an install that runs sync jobs (the --from profile's server, 1.9.81 or later), which writes the rules with the redirector; or write them on the target with `p202 rotator set-rules`, then sync the rest with --skip-errors.")
}
