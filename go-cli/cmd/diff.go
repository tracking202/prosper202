package cmd

import (
	"bytes"
	"encoding/json"
	"fmt"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"p202/internal/api"
	configpkg "p202/internal/config"
	"p202/internal/metrics"

	"github.com/spf13/cobra"
)

type entityLookups struct {
	affNetworks    map[string]string
	affNetworkIDs  map[string]string
	ppcNetworks    map[string]string
	ppcNetworkIDs  map[string]string
	ppcAccounts    map[string]string
	ppcAccountIDs  map[string]string
	campaigns      map[string]string
	campaignIDs    map[string]string
	landingPages   map[string]string
	landingPageIDs map[string]string
	textAds        map[string]string
	textAdIDs      map[string]string
	rotators       map[string]string
	rotatorIDs     map[string]string
}

var diffCmd = &cobra.Command{
	Use:   "diff <entity|all>",
	Short: "Compare entities between two profiles",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		target := strings.TrimSpace(args[0])
		if target == "" {
			return validationError("entity is required (one of: all, %s)", strings.Join(sortedPortableEntities(), ", ")).WithHint("Pass the entity as the first argument, e.g. `p202 diff campaigns --from prod --to staging`; `all` compares every entity.")
		}
		if target != "all" {
			if _, ok := portableEntities[target]; !ok {
				return validationError("unsupported entity %q (supported: all, %s)", target, strings.Join(sortedPortableEntities(), ", ")).WithHint("Pass one of those as the first argument; `all` compares every entity.")
			}
		}

		fromProfile := firstFlag(cmd, "from", "source")
		toProfile := firstFlag(cmd, "to", "target")
		if fromProfile == "" || toProfile == "" {
			return validationError("--from and --to are required").WithHint("Pass profile names, e.g. --from prod --to staging; `p202 config list-profiles` shows them.")
		}

		// A pinned diff is bound as sync binds them, so it reads only the
		// installations and accounts a pinned sync would write between. A
		// diff only reads, so without a pin it discovers as whoami does,
		// agent mode included.
		pin, _ := api.TaskBinding()
		var fromClient, toClient *api.Client
		var err error
		if pin != "" {
			fromClient, toClient, _, _, err = syncEndpoints(fromProfile, toProfile)
		} else {
			fromClient, toClient, err = discoveryClients(fromProfile, toProfile)
		}
		if err != nil {
			return err
		}

		// The source's plan names neither end's account, so a pinned diff
		// compares on this machine through the bound clients. The plan is a
		// POST, which an agent without a pin may not send: it compares here
		// too, by reads alone.
		if _, bound := api.TaskBinding(); !bound {
			if handled, err := tryServerPlan(fromClient, target, fromProfile, toProfile); err != nil {
				return err
			} else if handled {
				return nil
			}
		}

		done := metrics.Timer("diff", target)
		fromData, err := fetchPortableEntityData(fromClient)
		if err != nil {
			done(false, err.Error())
			return fmt.Errorf("fetch source profile data: %w", err)
		}
		toData, err := fetchPortableEntityData(toClient)
		if err != nil {
			done(false, err.Error())
			return fmt.Errorf("fetch target profile data: %w", err)
		}

		fromLookups := buildEntityLookups(fromData)
		toLookups := buildEntityLookups(toData)

		if target == "all" {
			entities := sortedPortableEntities()
			results := map[string]interface{}{}
			overall := map[string]int{
				"only_in_source": 0,
				"only_in_target": 0,
				"changed":        0,
				"identical":      0,
			}
			for _, entity := range entities {
				result := diffEntity(entity, fromData[entity], toData[entity], fromLookups, toLookups)
				results[entity] = result
				overall["only_in_source"] += toInt(result["only_in_source_count"])
				overall["only_in_target"] += toInt(result["only_in_target_count"])
				overall["changed"] += toInt(result["changed_count"])
				overall["identical"] += toInt(result["identical_count"])
			}

			done(true, "")
			payload, err := json.Marshal(map[string]interface{}{
				"from":    fromProfile,
				"to":      toProfile,
				"summary": overall,
				"data":    results,
			})
			if err != nil {
				return fmt.Errorf("encoding output: %w", err)
			}
			return render(payload)
		}

		result := diffEntity(target, fromData[target], toData[target], fromLookups, toLookups)
		done(true, "")
		payload, err := json.Marshal(map[string]interface{}{
			"from": fromProfile,
			"to":   toProfile,
			"data": result,
		})
		if err != nil {
			return fmt.Errorf("encoding output: %w", err)
		}
		return render(payload)
	},
}

// tryServerPlan has the --from profile's install compute the diff (POST
// sync/plan). It answers false when that install cannot, and the caller
// diffs from this machine; a profile url the install will not call is the
// error instead.
func tryServerPlan(c *api.Client, entity, fromProfile, toProfile string) (bool, error) {
	if !c.SupportsCapability("sync_features", "sync_plan") {
		return false, nil
	}
	sourceConn, err := loadProfileConnection(fromProfile)
	if err != nil {
		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means the server-side plan is unavailable, so the caller diffs from this machine
	}
	targetConn, err := loadProfileConnection(toProfile)
	if err != nil {
		return false, nil //nolint:nilerr // probe-and-fall-back: a setup failure means the server-side plan is unavailable, so the caller diffs from this machine
	}
	resp, err := c.Post("sync/plan", map[string]interface{}{
		"entity": entity,
		"source": sourceConn,
		"target": targetConn,
	})
	if err != nil {
		// As for a sync job: a profile url the server will not call is its
		// answer, and diffing from this machine would make the calls it
		// refused with the refusal never shown.
		if refused := syncURLRefusal(err, fromProfile, toProfile); refused != nil {
			return true, refused
		}
		if api.IsTargetRefusal(err) {
			return true, err
		}
		return false, nil //nolint:nilerr // probe-and-fall-back: any other failure (a 404 or 405, a server error) leaves the diff to this machine
	}
	if err := render(resp); err != nil {
		return true, err
	}
	return true, nil
}

func fetchPortableEntityData(c *api.Client) (map[string][]map[string]interface{}, error) {
	out := map[string][]map[string]interface{}{}
	for _, entity := range sortedPortableEntities() {
		rows, err := fetchAllRows(c, portableEntities[entity])
		if err != nil {
			return nil, fmt.Errorf("%s: %w", entity, err)
		}
		if entity == "rotators" {
			rows, err = enrichRotatorsWithRules(c, rows)
			if err != nil {
				return nil, fmt.Errorf("%s: %w", entity, err)
			}
		}
		out[entity] = rows
	}
	return out, nil
}

func discoveryClients(from, to string) (*api.Client, *api.Client, error) {
	src, err := api.NewFromProfile(from)
	if err != nil {
		return nil, nil, err
	}
	dst, err := api.NewFromProfile(to)
	if err != nil {
		return nil, nil, err
	}
	return src, dst, nil
}

func enrichRotatorsWithRules(c *api.Client, rows []map[string]interface{}) ([]map[string]interface{}, error) {
	if len(rows) == 0 {
		return rows, nil
	}

	_, bound := api.TaskBinding()
	enriched := make([]map[string]interface{}, 0, len(rows))
	for _, row := range rows {
		copyRow := cloneMap(row)
		rotatorID := firstStringFromRow(row, "id")
		if rotatorID == "" {
			if bound {
				return nil, fmt.Errorf("rotator list returned a row without an id")
			}
			copyRow["rules"] = []interface{}{}
			enriched = append(enriched, copyRow)
			continue
		}

		raw, err := c.Get("rotators/"+rotatorID, nil)
		if err != nil {
			if bound || api.IsTargetRefusal(err) {
				return nil, fmt.Errorf("reading rotator %s: %w", rotatorID, err)
			}
			copyRow["rules"] = []interface{}{}
			enriched = append(enriched, copyRow)
			continue
		}

		detail, err := parseDataObject(raw)
		if err != nil {
			if bound {
				return nil, fmt.Errorf("reading rotator %s: %w", rotatorID, err)
			}
			copyRow["rules"] = []interface{}{}
			enriched = append(enriched, copyRow)
			continue
		}

		if bound {
			if _, ok := detail["rules"].([]interface{}); !ok {
				return nil, fmt.Errorf("rotator %s returned no readable rules", rotatorID)
			}
		}
		if rules, ok := detail["rules"]; ok {
			copyRow["rules"] = rules
		} else {
			copyRow["rules"] = []interface{}{}
		}
		enriched = append(enriched, copyRow)
	}
	return enriched, nil
}

func sortedPortableEntities() []string {
	entities := make([]string, 0, len(portableEntities))
	for name := range portableEntities {
		entities = append(entities, name)
	}
	sort.Strings(entities)
	return entities
}

func buildEntityLookups(data map[string][]map[string]interface{}) entityLookups {
	affByID, affByNatural := buildIDLookup(data["aff-networks"], "aff_network_id", "id", "aff_network_name")
	ppcNetByID, ppcNetByNatural := buildIDLookup(data["ppc-networks"], "ppc_network_id", "id", "ppc_network_name")
	ppcAccountByID, ppcAccountByNatural := buildIDLookup(data["ppc-accounts"], "ppc_account_id", "id", "ppc_account_name")
	campaignByID, campaignByNatural := buildIDLookup(data["campaigns"], "aff_campaign_id", "id", "aff_campaign_name")
	landingByID, landingByNatural := buildIDLookup(data["landing-pages"], "landing_page_id", "id", "landing_page_url")
	textAdByID, textAdByNatural := buildIDLookup(data["text-ads"], "text_ad_id", "id", "text_ad_name")
	rotatorByID, rotatorByNatural := buildIDLookup(data["rotators"], "id", "public_id")

	return entityLookups{
		affNetworks:    affByID,
		affNetworkIDs:  affByNatural,
		ppcNetworks:    ppcNetByID,
		ppcNetworkIDs:  ppcNetByNatural,
		ppcAccounts:    ppcAccountByID,
		ppcAccountIDs:  ppcAccountByNatural,
		campaigns:      campaignByID,
		campaignIDs:    campaignByNatural,
		landingPages:   landingByID,
		landingPageIDs: landingByNatural,
		textAds:        textAdByID,
		textAdIDs:      textAdByNatural,
		rotators:       rotatorByID,
		rotatorIDs:     rotatorByNatural,
	}
}

// bareHostURL is a host written without its scheme: a dotted host name or an
// IPv4 address, an optional port, then nothing or a path, query or fragment.
// The server's rule (Prosper202\Http\HttpUrlPrefix::BARE_HOST), held to it by
// testdata/http_url_prefix_cases.json, which the server's test reads too.
var bareHostURL = regexp.MustCompile(`(?is)^(//)?((?:(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]|(?:[0-9]{1,3}\.){3}[0-9]{1,3})(?::[0-9]{1,5})?(?:[/?#].*)?)$`)

// completeHTTPURL is url as the server stores a landing page's: with
// https:// before a host written without a scheme, and as given otherwise.
// Sync matches landing pages by this form on both sides, so a source that
// holds lp.example.com/x and a target that stored https://lp.example.com/x
// for it are one page.
func completeHTTPURL(url string) string {
	if strings.HasPrefix(url, "http://") || strings.HasPrefix(url, "https://") {
		return url
	}
	m := bareHostURL.FindStringSubmatch(url)
	if m == nil {
		return url
	}
	return "https://" + m[2]
}

func buildIDLookup(rows []map[string]interface{}, idFields ...string) (map[string]string, map[string]string) {
	if len(idFields) < 2 {
		return map[string]string{}, map[string]string{}
	}
	nameField := idFields[len(idFields)-1]
	keys := idFields[:len(idFields)-1]

	byID := map[string]string{}
	byNatural := map[string]string{}
	for _, row := range rows {
		id := firstStringFromRow(row, keys...)
		if id == "" {
			continue
		}
		name := scalarString(row[nameField])
		if nameField == "landing_page_url" {
			name = completeHTTPURL(name)
		}
		if name == "" {
			name = "id:" + id
		}
		byID[id] = name
		if _, exists := byNatural[name]; !exists {
			byNatural[name] = id
		}
	}
	return byID, byNatural
}

func diffEntity(entity string, sourceRows, targetRows []map[string]interface{}, sourceLookups, targetLookups entityLookups) map[string]interface{} {
	sourceIndex := map[string]map[string]interface{}{}
	targetIndex := map[string]map[string]interface{}{}
	sourceKeyOrder := make([]string, 0, len(sourceRows))
	targetKeyOrder := make([]string, 0, len(targetRows))

	for _, row := range sourceRows {
		key := naturalKeyForEntity(entity, row, sourceLookups)
		if key == "" {
			continue
		}
		if _, exists := sourceIndex[key]; !exists {
			sourceKeyOrder = append(sourceKeyOrder, key)
		}
		sourceIndex[key] = row
	}
	for _, row := range targetRows {
		key := naturalKeyForEntity(entity, row, targetLookups)
		if key == "" {
			continue
		}
		if _, exists := targetIndex[key]; !exists {
			targetKeyOrder = append(targetKeyOrder, key)
		}
		targetIndex[key] = row
	}

	sort.Strings(sourceKeyOrder)
	sort.Strings(targetKeyOrder)

	onlyInSource := make([]map[string]interface{}, 0)
	onlyInTarget := make([]map[string]interface{}, 0)
	changed := make([]map[string]interface{}, 0)
	identicalCount := 0

	seen := map[string]bool{}
	for _, key := range sourceKeyOrder {
		seen[key] = true
		sourceRow := sourceIndex[key]
		targetRow, exists := targetIndex[key]
		if !exists {
			onlyInSource = append(onlyInSource, map[string]interface{}{
				"key":    key,
				"record": normalizeComparableRecord(entity, sourceRow, sourceLookups),
			})
			continue
		}

		sourceComparable := normalizeComparableRecord(entity, sourceRow, sourceLookups)
		targetComparable := normalizeComparableRecord(entity, targetRow, targetLookups)
		if comparableEqual(sourceComparable, targetComparable) {
			identicalCount++
			continue
		}

		changed = append(changed, map[string]interface{}{
			"key":            key,
			"source":         sourceComparable,
			"target":         targetComparable,
			"changed_fields": changedFields(sourceComparable, targetComparable),
		})
	}

	for _, key := range targetKeyOrder {
		if seen[key] {
			continue
		}
		targetRow := targetIndex[key]
		onlyInTarget = append(onlyInTarget, map[string]interface{}{
			"key":    key,
			"record": normalizeComparableRecord(entity, targetRow, targetLookups),
		})
	}

	return map[string]interface{}{
		"entity":               entity,
		"only_in_source_count": len(onlyInSource),
		"only_in_target_count": len(onlyInTarget),
		"changed_count":        len(changed),
		"identical_count":      identicalCount,
		"only_in_source":       onlyInSource,
		"only_in_target":       onlyInTarget,
		"changed":              changed,
	}
}

func naturalKeyForEntity(entity string, row map[string]interface{}, lookups entityLookups) string {
	switch entity {
	case "aff-networks":
		return scalarString(row["aff_network_name"])
	case "ppc-networks":
		return scalarString(row["ppc_network_name"])
	case "ppc-accounts":
		return scalarString(row["ppc_account_name"])
	case "campaigns":
		return scalarString(row["aff_campaign_name"])
	case "landing-pages":
		return completeHTTPURL(scalarString(row["landing_page_url"]))
	case "text-ads":
		return scalarString(row["text_ad_name"])
	case "rotators":
		return "pub=" + scalarString(row["public_id"])
	case "trackers":
		return "pub=" + scalarString(row["tracker_id_public"])
	default:
		return scalarString(row["id"])
	}
}

func normalizeComparableRecord(entity string, row map[string]interface{}, lookups entityLookups) map[string]interface{} {
	base := stripImmutableFields(entity, row)
	out := map[string]interface{}{}
	for k, v := range base {
		out[k] = v
	}

	switch entity {
	case "ppc-accounts":
		out["ppc_network_id"] = remapForeignKey(row, "ppc_network_id", lookups.ppcNetworks)
	case "campaigns":
		out["aff_network_id"] = remapForeignKey(row, "aff_network_id", lookups.affNetworks)
	case "landing-pages":
		out["aff_campaign_id"] = remapForeignKey(row, "aff_campaign_id", lookups.campaigns)
		// The server stores a bare host with https:// (completeHTTPURL), so a
		// source row holding one is the target's completed row, not a change.
		for _, field := range []string{"landing_page_url", "leave_behind_page_url"} {
			if url, ok := out[field].(string); ok {
				out[field] = completeHTTPURL(url)
			}
		}
	case "text-ads":
		out["aff_campaign_id"] = remapForeignKey(row, "aff_campaign_id", lookups.campaigns)
		out["landing_page_id"] = remapForeignKey(row, "landing_page_id", lookups.landingPages)
	case "rotators":
		out["default_campaign"] = remapForeignKey(row, "default_campaign", lookups.campaigns)
		out["default_lp"] = remapForeignKey(row, "default_lp", lookups.landingPages)
		out["rules"] = normalizeRulesForComparison(row["rules"], lookups)
	case "trackers":
		out["aff_campaign_id"] = remapForeignKey(row, "aff_campaign_id", lookups.campaigns)
		out["ppc_account_id"] = remapForeignKey(row, "ppc_account_id", lookups.ppcAccounts)
		out["landing_page_id"] = remapForeignKey(row, "landing_page_id", lookups.landingPages)
		out["text_ad_id"] = remapForeignKey(row, "text_ad_id", lookups.textAds)
	}

	return out
}

func normalizeRulesForComparison(rawRules interface{}, lookups entityLookups) []interface{} {
	rulesSlice := toInterfaceSlice(rawRules)
	if len(rulesSlice) == 0 {
		return []interface{}{}
	}

	normalized := make([]map[string]interface{}, 0, len(rulesSlice))
	for _, item := range rulesSlice {
		rule, ok := item.(map[string]interface{})
		if !ok {
			continue
		}
		normalized = append(normalized, map[string]interface{}{
			"rule_name": scalarString(rule["rule_name"]),
			"splittest": scalarString(rule["splittest"]),
			"status":    scalarString(rule["status"]),
			"criteria":  normalizeCriteria(rule["criteria"]),
			"redirects": normalizeRedirects(rule["redirects"], lookups),
		})
	}

	sort.SliceStable(normalized, func(i, j int) bool {
		left := scalarString(normalized[i]["rule_name"]) + "|" + scalarString(normalized[i]["status"]) + "|" + scalarString(normalized[i]["splittest"])
		right := scalarString(normalized[j]["rule_name"]) + "|" + scalarString(normalized[j]["status"]) + "|" + scalarString(normalized[j]["splittest"])
		return left < right
	})

	out := make([]interface{}, len(normalized))
	for i, rule := range normalized {
		out[i] = rule
	}
	return out
}

func normalizeCriteria(raw interface{}) []interface{} {
	slice := toInterfaceSlice(raw)
	if len(slice) == 0 {
		// No criterion is every visitor, as the sync sends it: country is every visitor.
		return []interface{}{map[string]interface{}{"type": "country", "statement": "is", "value": criterionEveryone}}
	}

	result := make([]map[string]interface{}, 0, len(slice))
	for _, item := range slice {
		criterion, ok := item.(map[string]interface{})
		if !ok {
			continue
		}
		result = append(result, map[string]interface{}{
			"type":      scalarString(criterion["type"]),
			"statement": scalarString(criterion["statement"]),
			// As the redirects read it: "all" on one install is "ALL" on the other.
			"value": criterionNormalize(scalarString(criterion["value"])),
		})
	}

	sort.SliceStable(result, func(i, j int) bool {
		left := scalarString(result[i]["type"]) + "|" + scalarString(result[i]["statement"]) + "|" + scalarString(result[i]["value"])
		right := scalarString(result[j]["type"]) + "|" + scalarString(result[j]["statement"]) + "|" + scalarString(result[j]["value"])
		return left < right
	})

	out := make([]interface{}, len(result))
	for i, criterion := range result {
		out[i] = criterion
	}
	return out
}

func normalizeRedirects(raw interface{}, lookups entityLookups) []interface{} {
	slice := toInterfaceSlice(raw)
	if len(slice) == 0 {
		return []interface{}{}
	}

	result := make([]map[string]interface{}, 0, len(slice))
	for _, item := range slice {
		redirect, ok := item.(map[string]interface{})
		if !ok {
			continue
		}
		result = append(result, map[string]interface{}{
			"redirect_url":      scalarString(redirect["redirect_url"]),
			"redirect_campaign": remapForeignKeyValue(redirect["redirect_campaign"], lookups.campaigns),
			"redirect_lp":       remapForeignKeyValue(redirect["redirect_lp"], lookups.landingPages),
			"weight":            scalarString(redirect["weight"]),
			"name":              scalarString(redirect["name"]),
		})
	}

	sort.SliceStable(result, func(i, j int) bool {
		left := scalarString(result[i]["name"]) + "|" + scalarString(result[i]["weight"]) + "|" + scalarString(result[i]["redirect_url"])
		right := scalarString(result[j]["name"]) + "|" + scalarString(result[j]["weight"]) + "|" + scalarString(result[j]["redirect_url"])
		return left < right
	})

	out := make([]interface{}, len(result))
	for i, redirect := range result {
		out[i] = redirect
	}
	return out
}

func remapForeignKey(row map[string]interface{}, field string, lookup map[string]string) string {
	rawID := scalarString(row[field])
	if rawID == "" || rawID == "0" {
		return ""
	}
	if val, ok := lookup[rawID]; ok && val != "" {
		return val
	}
	return "id:" + rawID
}

func remapForeignKeyValue(raw interface{}, lookup map[string]string) string {
	rawID := scalarString(raw)
	if rawID == "" || rawID == "0" {
		return ""
	}
	if val, ok := lookup[rawID]; ok && val != "" {
		return val
	}
	return "id:" + rawID
}

func toInterfaceSlice(raw interface{}) []interface{} {
	switch v := raw.(type) {
	case []interface{}:
		return v
	case []map[string]interface{}:
		out := make([]interface{}, len(v))
		for i := range v {
			out[i] = v[i]
		}
		return out
	default:
		return nil
	}
}

func firstStringFromRow(row map[string]interface{}, keys ...string) string {
	for _, key := range keys {
		if val := scalarString(row[key]); val != "" {
			return val
		}
	}
	return ""
}

func scalarString(v interface{}) string {
	switch val := v.(type) {
	case nil:
		return ""
	case string:
		return strings.TrimSpace(val)
	case float64:
		if val == float64(int64(val)) {
			return strconv.FormatInt(int64(val), 10)
		}
		return strconv.FormatFloat(val, 'f', -1, 64)
	case int:
		return strconv.Itoa(val)
	case int64:
		return strconv.FormatInt(val, 10)
	case bool:
		if val {
			return "true"
		}
		return "false"
	default:
		return strings.TrimSpace(fmt.Sprintf("%v", val))
	}
}

// comparableEqual reports whether two records are identical. Both operands are
// marshalled and compared byte-wise, which is stable because encoding/json sorts
// map keys.
//
// An encoding failure must report "not equal", never "equal". Both failures
// yielded nil, and bytes.Equal(nil, nil) is true — so a record pair that could
// not be encoded was declared unchanged, and sync would silently skip a real
// difference. Erring toward "changed" makes the failure visible as a redundant
// update instead of missing data.
func comparableEqual(a, b map[string]interface{}) bool {
	aBytes, aErr := json.Marshal(a)
	bBytes, bErr := json.Marshal(b)
	if aErr != nil || bErr != nil {
		fmt.Fprintf(os.Stderr, "Warning: could not encode records for comparison (%v / %v); treating them as changed.\n", aErr, bErr)
		return false
	}
	return bytes.Equal(aBytes, bBytes)
}

func changedFields(a, b map[string]interface{}) []string {
	keys := map[string]bool{}
	for k := range a {
		keys[k] = true
	}
	for k := range b {
		keys[k] = true
	}

	out := make([]string, 0)
	sortedKeys := make([]string, 0, len(keys))
	for k := range keys {
		sortedKeys = append(sortedKeys, k)
	}
	sort.Strings(sortedKeys)

	for _, key := range sortedKeys {
		aRaw, aExists := a[key]
		bRaw, bExists := b[key]
		if !aExists || !bExists {
			out = append(out, key)
			continue
		}
		aBytes, aErr := json.Marshal(aRaw)
		bBytes, bErr := json.Marshal(bRaw)
		// As in comparableEqual: an encoding failure must not be reported as an
		// unchanged field, which would hide the difference from the sync.
		if aErr != nil || bErr != nil || !bytes.Equal(aBytes, bBytes) {
			out = append(out, key)
		}
	}
	return out
}

func toInt(v interface{}) int {
	switch val := v.(type) {
	case int:
		return val
	case float64:
		return int(val)
	default:
		return 0
	}
}

func loadProfileConnection(profileName string) (map[string]interface{}, error) {
	profile, resolvedName, err := configpkg.LoadProfileWithName(profileName)
	if err != nil {
		return nil, api.WrapExecProfile(err)
	}
	if err := profile.Validate(); err != nil {
		return nil, err
	}
	return map[string]interface{}{
		"name":    resolvedName,
		"url":     profile.URL,
		"api_key": profile.APIKey,
	}, nil
}

func init() {
	diffCmd.Flags().String("from", "", "Source profile name (alias: --source)")
	diffCmd.Flags().String("to", "", "Target profile name (alias: --target)")
	diffCmd.Flags().String("source", "", "Source profile (alias of --from)")
	diffCmd.Flags().String("target", "", "Target profile (alias of --to)")

	rootCmd.AddCommand(diffCmd)
}
