package cmd

import (
	"crypto/sha1"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"slices"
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

		sourceClient, targetClient, fromKey, toKey, err := syncEndpoints(fromProfile, toProfile)
		if err != nil {
			return err
		}
		manifest, err := syncstate.LoadManifest(fromKey, toKey)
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
		// Resolve both profiles before anything else: the local manifest is
		// read by name, and resolution is where an exec child refuses a
		// profile other than its own (the server read swallows that).
		_, _, fromKey, toKey, err := syncEndpoints(fromProfile, toProfile)
		if err != nil {
			return err
		}
		if handled, err := tryServerSyncRead("sync/history", fromProfile, toProfile); err != nil {
			return err
		} else if handled {
			return nil
		}

		manifest, err := syncstate.LoadManifest(fromKey, toKey)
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

	sourceClient, targetClient, fromKey, toKey, err := syncEndpoints(fromProfile, toProfile)
	if err != nil {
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
	_, bound := api.TaskBinding()
	if bound || opts.Incremental || !opts.DryRun {
		manifest, err = syncstate.LoadManifest(fromKey, toKey)
		if err != nil {
			done(false, err.Error())
			return err
		}
	}

	runOutput, err := runSyncProfiles(entities, sourceClient, targetClient, opts, manifest)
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

// A profile name is mutable. Use one client snapshot for discovery and
// transfer, and isolate incremental IDs from legacy or repointed profiles.
func syncEndpoints(from, to string) (*api.Client, *api.Client, string, string, error) {
	src, err := api.NewFromProfile(from)
	if err != nil {
		return nil, nil, "", "", err
	}
	dst, err := api.NewFromProfile(to)
	if err != nil {
		return nil, nil, "", "", err
	}
	if _, bound := api.TaskBinding(); !bound {
		return src, dst, from, to, nil
	}
	target, err := dst.BindSyncEndpoint(true)
	if err != nil {
		return nil, nil, "", "", err
	}
	source, err := src.BindSyncEndpoint(false)
	if err != nil {
		return nil, nil, "", "", err
	}
	key := func(profile, id string) string {
		return fmt.Sprintf("pinned_%x", sha256.Sum256([]byte(profile+"\x00"+id)))
	}
	return src, dst, key(from, source), key(to, target), nil
}

// Check the complete mapping before a name match can take another row's ID.
// Restore mapped names first so even an alphabetically earlier new name is free.
func prepareBoundSync(entity string, sources, targets []map[string]interface{}, src, dst entityLookups, manifest *syncstate.Manifest) (map[string]int, error) {
	idOf := func(row map[string]interface{}) string {
		return firstStringFromRow(row, syncEntityIDFields[entity]...)
	}
	sourceNames, sourceIDs := map[string]string{}, map[string]bool{}
	for _, row := range sources {
		id, key := idOf(row), naturalKeyForEntity(entity, row, src)
		if id == "" || sourceIDs[id] || sourceNames[key] != "" {
			return nil, validationError("ambiguous source %s[%s]", entity, key)
		}
		sourceIDs[id], sourceNames[key] = true, id
	}

	index := make(map[string]int, len(targets))
	targetNames := map[string]string{}
	for i, row := range targets {
		id, key := idOf(row), naturalKeyForEntity(entity, row, dst)
		if _, exists := index[id]; exists || id == "" {
			return nil, validationError("ambiguous destination %s[%s]", entity, key)
		}
		index[id] = i
		if sourceNames[key] != "" {
			if targetNames[key] != "" {
				return nil, validationError("ambiguous destination %s[%s]", entity, key)
			}
			targetNames[key] = id
		}
	}
	reserved := map[string]string{}
	for id, entry := range manifest.Mappings[entity] {
		if reserved[entry.TargetID] != "" || entry.TargetID == "" {
			return nil, validationError("ambiguous mapped destination %s[%s]", entity, entry.TargetID)
		}
		reserved[entry.TargetID] = id
	}
	for _, row := range sources {
		id, key := idOf(row), naturalKeyForEntity(entity, row, src)
		if entry, mapped := manifest.GetMapping(entity, id); mapped {
			if _, exists := index[entry.TargetID]; !exists {
				return nil, validationError("mapped destination %s[%s] is missing", entity, entry.TargetID)
			}
			if other := targetNames[key]; other != "" && other != entry.TargetID {
				return nil, validationError("another destination already uses %s[%s]", entity, key)
			}
		}
	}
	for key := range sourceNames {
		if owner := reserved[targetNames[key]]; owner != "" && !sourceIDs[owner] {
			return nil, validationError("destination %s[%s] belongs to an absent source", entity, key)
		}
	}
	sort.SliceStable(sources, func(i, j int) bool {
		_, left := manifest.GetMapping(entity, idOf(sources[i]))
		_, right := manifest.GetMapping(entity, idOf(sources[j]))
		return left && !right
	})
	return index, nil
}

// boundSyncKeys collects the natural keys of selected source records and the
// source records they reference, including their ancestors.
func boundSyncKeys(entities []string, sourceData map[string][]map[string]interface{}, lookups entityLookups) map[string]map[string]bool {
	selected := map[string]bool{}
	for _, entity := range entities {
		selected[entity] = true
	}
	referencedIDs := map[string]map[string]bool{}
	keys := map[string]map[string]bool{}
	// Walk dependents first so all their references are known when a parent
	// type is visited.
	for index := len(syncDependencyOrder) - 1; index >= 0; index-- {
		entity := syncDependencyOrder[index]
		ids := referencedIDs[entity]
		if !selected[entity] && len(ids) == 0 {
			continue
		}
		entityKeys := map[string]bool{}
		for _, row := range sourceData[entity] {
			if !selected[entity] && !ids[firstStringFromRow(row, syncEntityIDFields[entity]...)] {
				continue
			}
			if key := naturalKeyForEntity(entity, row, lookups); key != "" {
				entityKeys[key] = true
			}
			for fkField, parent := range syncFKDependencies[entity] {
				id := scalarString(row[fkField])
				if id == "" || id == "0" {
					continue
				}
				if referencedIDs[parent] == nil {
					referencedIDs[parent] = map[string]bool{}
				}
				referencedIDs[parent][id] = true
			}
		}
		keys[entity] = entityKeys
	}
	return keys
}

// Refuse a shared name before writing when sync can match that name. Any row
// on either install with the same key is relevant, even if another row with
// that key is the one the selected records reference.
func refuseAmbiguousBoundKeys(entities []string, sourceData, targetData map[string][]map[string]interface{}, src, dst entityLookups) error {
	selectedKeys := boundSyncKeys(entities, sourceData, src)
	for _, entity := range syncDependencyOrder {
		entityKeys := selectedKeys[entity]
		if len(entityKeys) == 0 {
			continue
		}
		count := func(rows []map[string]interface{}, lookups entityLookups) map[string]int {
			seen := map[string]int{}
			for _, row := range rows {
				if key := naturalKeyForEntity(entity, row, lookups); entityKeys[key] {
					seen[key]++
				}
			}
			return seen
		}
		sourceKeys, targetKeys := count(sourceData[entity], src), count(targetData[entity], dst)
		keys := make([]string, 0, len(entityKeys))
		for key := range entityKeys {
			keys = append(keys, key)
		}
		sort.Strings(keys)
		for _, key := range keys {
			side := ""
			if sourceKeys[key] > 1 {
				side = "source"
			} else if targetKeys[key] > 1 {
				side = "destination"
			}
			if side != "" {
				return validationError("task-bound sync cannot match %s[%s]: %d records on the %s share that name", entity, key, max(sourceKeys[key], targetKeys[key]), side).
					WithHint("Rename all but one of them so each name is unique on both installs, then run the sync again; nothing was written.")
			}
		}
	}
	return nil
}

// otherBoundOwner names a source other than sourceID that targetID is, or is
// now being, mapped to, or "" when targetID is free for sourceID.
func otherBoundOwner(entity, sourceID, targetID string, manifest *syncstate.Manifest, idMap *syncdata.IDMapping) string {
	if entry, ok := manifest.GetMapping(entity, sourceID); ok && entry.TargetID != targetID {
		return sourceID + " (mapped to " + entry.TargetID + ")"
	}
	if current, ok := idMap.Get(entity, sourceID); ok && current != targetID {
		return sourceID + " (mapped to " + current + ")"
	}
	for id, entry := range manifest.Mappings[entity] {
		if entry.TargetID == targetID && id != sourceID {
			return id
		}
	}
	for id, current := range idMap.All()[entity] {
		if current == targetID && id != sourceID {
			return id
		}
	}
	return ""
}

// A parent resolved by name must be the one this source's parent is mapped to.
func verifyBoundReferences(entity string, sourceRow, payload map[string]interface{}, manifest *syncstate.Manifest, idMap *syncdata.IDMapping) error {
	for fkField, refEntity := range syncFKDependencies[entity] {
		rawSourceID := scalarString(sourceRow[fkField])
		if rawSourceID == "" || rawSourceID == "0" {
			continue
		}
		targetID := scalarString(payload[fkField])
		if owner := otherBoundOwner(refEntity, rawSourceID, targetID, manifest, idMap); owner != "" {
			return validationError("%s %s would point at destination %s[%s], which is mapped to source %s, not %s", entity, fkField, refEntity, targetID, owner, rawSourceID).
				WithHint("Run `p202 re-sync --force-update` so the mapped parent is restored first; nothing was written for this record.")
		}
	}
	return nil
}

func runSyncProfiles(entities []string, sourceClient, targetClient *api.Client, opts syncOptions, manifest *syncstate.Manifest) (*syncRunOutput, error) {
	sourceData, err := fetchPortableEntityData(sourceClient)
	if err != nil {
		return nil, fmt.Errorf("fetch source profile data: %w", err)
	}
	_, bound := api.TaskBinding()
	if bound && slices.Contains(entities, "aff-networks") {
		for _, row := range sourceData["aff-networks"] {
			if dni := scalarString(row["dni_network_id"]); dni != "" && dni != "0" {
				return nil, validationError("task-bound sync cannot copy category %s's dni_network_id", firstStringFromRow(row, syncEntityIDFields["aff-networks"]...)).
					WithHint("Copy the category and link the integration explicitly on the destination, or sync an entity that does not carry this local ID. Nothing was written.")
			}
		}
	}
	if bound {
		for _, entity := range entities {
			if (entity == "rotators" || entity == "trackers") && len(sourceData[entity]) > 0 {
				return nil, validationError("task-bound sync cannot copy %s completely", entity).
					WithHint("Select a supported entity. Direct sync cannot preserve all redirector rules or public tracker identifiers.")
			}
			if entity != "campaigns" {
				continue
			}
			for _, row := range sourceData[entity] {
				for _, field := range []string{"app_registration_id", "attribution_model_id"} {
					if v := scalarString(row[field]); v != "" && v != "0" {
						return nil, validationError("task-bound sync cannot copy campaign %s's %s", firstStringFromRow(row, syncEntityIDFields[entity]...), field).
							WithHint("Unlink the app registration and attribution model on the source campaign, or copy that campaign by hand: their IDs name different records on another install.")
					}
				}
			}
		}
	}

	targetData, err := fetchPortableEntityData(targetClient)
	if err != nil {
		return nil, fmt.Errorf("fetch target profile data: %w", err)
	}

	if bound {
		if err := refuseAmbiguousBoundKeys(entities, sourceData, targetData, buildEntityLookups(sourceData), buildEntityLookups(targetData)); err != nil {
			return nil, err
		}
		if !opts.DryRun {
			// Match the execution order and simulate known creates and renames
			// before dispatch. A late mapping conflict must not strand an
			// earlier write without its manifest entry.
			preview := opts
			preview.DryRun = true
			plannedTarget := make(map[string][]map[string]interface{}, len(targetData))
			for entity, rows := range targetData {
				plannedTarget[entity] = slices.Clone(rows)
			}
			if _, err := syncProfileRows(entities, nil, preview, manifest, sourceData, plannedTarget, bound); err != nil {
				return nil, err
			}
		}
	}

	return syncProfileRows(entities, targetClient, opts, manifest, sourceData, targetData, bound)
}

// Omit installation-specific links from bound comparisons and writes. Even
// a null source link would explicitly unlink a destination override on PUT.
func omitLocalSyncLinks(entity string, record map[string]any) {
	switch entity {
	case "aff-networks":
		delete(record, "dni_network_id")
	case "campaigns":
		delete(record, "app_registration_id")
		delete(record, "attribution_model_id")
	}
}

func syncProfileRows(entities []string, targetClient *api.Client, opts syncOptions, manifest *syncstate.Manifest, sourceData, targetData map[string][]map[string]interface{}, bound bool) (*syncRunOutput, error) {
	sourceLookups := buildEntityLookups(sourceData)
	targetLookups := buildEntityLookups(targetData)
	idMap := syncdata.NewIDMapping()
	sourceNames := map[string]map[string]string{}
	sourceHashes := map[string]map[string]string{}
	results := map[string]syncdata.EntityResult{}
	completed := 0

	for _, currentEntity := range entities {
		result := syncdata.EntityResult{}
		targetIndex := buildEntityIndex(currentEntity, targetData[currentEntity], targetLookups)
		sourceRows := append([]map[string]interface{}(nil), sourceData[currentEntity]...)
		sort.SliceStable(sourceRows, func(i, j int) bool {
			return naturalKeyForEntity(currentEntity, sourceRows[i], sourceLookups) < naturalKeyForEntity(currentEntity, sourceRows[j], sourceLookups)
		})

		var targetByID map[string]int
		if bound && opts.Incremental && manifest != nil {
			var err error
			targetByID, err = prepareBoundSync(currentEntity, sourceRows, targetData[currentEntity], sourceLookups, targetLookups, manifest)
			if err != nil {
				return nil, err
			}
		}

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
			if bound {
				omitLocalSyncLinks(currentEntity, sourceComparable)
			}
			sourceHash := comparableHash(sourceComparable)
			if sourceID != "" {
				sourceHashes[currentEntity][sourceID] = sourceHash
			}

			targetRow, exists := targetIndex[key]
			legacyMapped, boundMapped := false, false
			if opts.Incremental && manifest != nil && sourceID != "" {
				if entry, mapped := manifest.GetMapping(currentEntity, sourceID); mapped {
					sourceUnchanged := entry.SourceHash != "" && entry.SourceHash == sourceHash
					if !opts.ForceUpdate || (!bound && sourceUnchanged) {
						result.Skipped++
						if sourceUnchanged {
							idMap.Set(currentEntity, sourceID, entry.TargetID)
						}
						continue
					}
					if !bound {
						// Legacy incremental sync writes to the saved ID without a discovery check.
						targetRow = map[string]interface{}{syncEntityIDFields[currentEntity][0]: entry.TargetID}
						exists, legacyMapped = true, true
					} else {
						// The source hash does not capture changes to the mapped destination.
						targetRow = targetData[currentEntity][targetByID[entry.TargetID]]
						exists, boundMapped = true, true
					}
				}
			}
			payload, payloadErr := buildSyncPayload(currentEntity, sourceRow, sourceLookups, targetLookups)
			if payloadErr != nil {
				if !handleSyncRecordError(currentEntity, key, payloadErr, opts.SkipErrors, &result) {
					return nil, payloadErr
				}
				continue
			}
			if bound {
				omitLocalSyncLinks(currentEntity, payload)
			}
			if bound && manifest != nil {
				if err := verifyBoundReferences(currentEntity, sourceRow, payload, manifest, idMap); err != nil {
					return nil, err
				}
			}

			if exists {
				if bound && manifest != nil && !boundMapped {
					targetID := firstStringFromRow(targetRow, syncEntityIDFields[currentEntity]...)
					if owner := otherBoundOwner(currentEntity, sourceID, targetID, manifest, idMap); owner != "" {
						return nil, validationError("destination %s[%s] named %q is mapped to source %s, not %s", currentEntity, targetID, key, owner, sourceID).
							WithHint("Run `p202 re-sync --force-update` to restore the mapped record's name first; nothing was written for this record.")
					}
				}
				targetComparable := normalizeComparableRecord(currentEntity, targetRow, targetLookups)
				if bound {
					omitLocalSyncLinks(currentEntity, targetComparable)
				}
				if !legacyMapped && comparableEqual(sourceComparable, targetComparable) {
					result.Skipped++
					recordEntityMapping(currentEntity, sourceRow, targetRow, idMap)
					continue
				}
				if !opts.ForceUpdate {
					result.Skipped++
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

				// Creates omit the default for older servers. An update must
				// explicitly clear a platform that drifted on the destination.
				if bound && currentEntity == "ppc-networks" && sourceRow["ppc_network_platform"] == "" && scalarString(targetRow["ppc_network_platform"]) != "" {
					payload["ppc_network_platform"] = ""
				}
				var etag string
				if bound {
					etag, _ = targetRow["etag"].(string)
					if etag == "" || etag == "*" || etag != strings.TrimSpace(etag) || strings.ContainsAny(etag, "\r\n,") {
						return nil, validationError("destination %s[%s] did not supply a usable version", currentEntity, targetID).
							WithHint("Refresh the destination and check its API version before forcing a write.")
					}
				}
				if !opts.DryRun {
					if _, err := targetClient.PutIfMatch(portableEntities[currentEntity]+"/"+targetID, payload, etag); err != nil {
						if api.IsTargetRefusal(err) {
							return nil, syncWriteFailure(err, currentEntity, targetID, completed+result.Synced)
						}
						var remote *api.APIError
						if bound && errors.As(err, &remote) && (refusalStatus(remote) == 409 || remote.Status == 412) {
							return nil, fmt.Errorf("destination changed at %s[%s] after %d confirmed writes, no new manifest saved: %w", currentEntity, key, completed+result.Synced, err)
						}
						if targetByID != nil && naturalKeyForEntity(currentEntity, targetRow, targetLookups) != key {
							return nil, fmt.Errorf("cannot release the old name of %s[%s]: %w", currentEntity, targetID, err)
						}
						if !handleSyncRecordError(currentEntity, key, err, opts.SkipErrors, &result) {
							return nil, syncWriteFailure(err, currentEntity, key, completed+result.Synced)
						}
						continue
					}
				}
				if !opts.DryRun || bound {
					updated := cloneMap(payload)
					updated[syncEntityIDFields[currentEntity][0]] = parseNumericOrString(targetID)
					if targetByID != nil {
						delete(targetIndex, naturalKeyForEntity(currentEntity, targetRow, targetLookups))
						targetData[currentEntity][targetByID[targetID]] = updated
						targetIndex[key] = updated
					} else if legacyMapped {
						targetData[currentEntity] = append(targetData[currentEntity], updated)
					} else {
						targetIndex[key] = updated
						replaceEntityRecord(targetData, currentEntity, key, updated, targetLookups)
					}
					targetLookups = buildEntityLookups(targetData)
				}

				recordEntityMapping(currentEntity, sourceRow, targetRow, idMap)
				result.Synced++
				continue
			}

			if bound && manifest != nil && sourceID != "" {
				if entry, mapped := manifest.GetMapping(currentEntity, sourceID); mapped {
					for _, row := range targetData[currentEntity] {
						if firstStringFromRow(row, syncEntityIDFields[currentEntity]...) == entry.TargetID {
							return nil, validationError("source %s[%s] is mapped to destination %s, which now has another name", currentEntity, key, entry.TargetID).
								WithHint("Run `p202 re-sync --force-update` to restore the mapped record instead of creating a second one; nothing was written for this record.")
						}
					}
				}
			}
			if opts.DryRun {
				if bound {
					// Let dependents in the preview resolve a parent it would create.
					planned := cloneMap(payload)
					plannedID := "planned:" + currentEntity + ":" + sourceID
					planned[syncEntityIDFields[currentEntity][0]] = plannedID
					targetData[currentEntity] = append(targetData[currentEntity], planned)
					targetLookups = buildEntityLookups(targetData)
					targetIndex[key] = planned
					recordEntityMappingByID(currentEntity, sourceRow, plannedID, idMap)
				}
				result.Synced++
				continue
			}

			resp, err := targetClient.Post(portableEntities[currentEntity], payload)
			if err != nil {
				if !handleSyncRecordError(currentEntity, key, err, opts.SkipErrors, &result) {
					return nil, syncWriteFailure(err, currentEntity, key, completed+result.Synced)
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
		completed += result.Synced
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

func syncWriteFailure(err error, entity, key string, completed int) error {
	if !api.IsTargetRefusal(err) {
		return err
	}
	return fmt.Errorf("sync stopped at %s[%s] after %d confirmed writes; no new manifest was saved: %w", entity, key, completed, err)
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
	return skipErrors && !api.IsTargetRefusal(err) && cat != "auth" && cat != "rate_limited"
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
	// A queue submission authenticates to the source. Only direct sync
	// can recheck the destination on every write, including on re-sync.
	if _, bound := api.TaskBinding(); bound {
		return false, nil
	}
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
	// Refused when sent (a private address, a redirect, a pin that did not
	// hold): the message names the remote, as a job's error_code does.
	if apiErr.Code == "sync_url_refused" {
		return withHint(err, "%s", syncURLHint(""))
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
	if _, bound := api.TaskBinding(); bound {
		return false, nil // task-bound sync keeps its history and status locally
	}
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
