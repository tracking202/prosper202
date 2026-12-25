package cmd

import (
	"encoding/json"
	"fmt"
	"math/big"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// attributionDefaultRows is the breakdown's page when no limit is asked for
// (AttributionController::breakdown).
const attributionDefaultRows = 100

// attributionModelRef is a --model or --compare-model value: a model's id, or
// a type standing for the account's active model of it.
type attributionModelRef struct {
	flag, param string
	id          string
	modelType   string
}

// attributionModelRefs reads --model and --compare-model, before any client
// is built. A type is resolved to an id by resolveAttributionModels.
func attributionModelRefs(cmd *cobra.Command) ([]*attributionModelRef, error) {
	var refs []*attributionModelRef
	for _, f := range [][2]string{{"model", "model_id"}, {"compare-model", "compare_model_id"}} {
		v, _ := cmd.Flags().GetString(f[0])
		if v == "" {
			continue
		}
		ref := &attributionModelRef{flag: f[0], param: f[1]}
		if modelType := strings.ReplaceAll(strings.ToLower(strings.TrimSpace(v)), "-", "_"); containsString(attributionModelTypes, modelType) {
			ref.modelType = modelType
		} else if _, err := strconv.ParseInt(v, 10, 64); err == nil && positiveIntPattern.MatchString(v) {
			ref.id = v
		} else {
			return nil, validationError("invalid --%s %q: a model id or a model type (%s)", f[0], v, strings.Join(attributionModelTypes, ", ")).
				WithHint("Run `p202 attribution model list` to find model ids.")
		}
		refs = append(refs, ref)
	}
	if len(refs) == 2 && refs[0].id == refs[1].id && refs[0].modelType == refs[1].modelType {
		return nil, validationError("--compare-model must differ from --model")
	}
	return refs, nil
}

// resolveAttributionModels turns each type into the id of the account's first
// active model of it. The note names the model a type stood for when the
// account has several, or when its credits are still being computed.
func resolveAttributionModels(c *api.Client, refs []*attributionModelRef) (note string, err error) {
	var notes []string
	for _, ref := range refs {
		if ref.modelType == "" {
			continue
		}
		data, err := c.Get("attribution/models", map[string]string{"type": ref.modelType})
		if err != nil {
			return "", fmt.Errorf("finding the %s model for --%s: %w", ref.modelType, ref.flag, err)
		}
		var resp struct {
			Data []struct {
				ID      json.Number `json:"model_id"`
				Name    string      `json:"model_name"`
				Type    string      `json:"model_type"`
				Status  string      `json:"status"`
				Pending bool        `json:"recompute_pending"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &resp); err != nil {
			return "", &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("finding the %s model for --%s: the server's model list isn't valid JSON (%v)", ref.modelType, ref.flag, err),
				Hint:    fmt.Sprintf("Pass a model id instead: --%s <id>, from `p202 attribution model list`.", ref.flag)}
		}
		chosen, inactive := -1, ""
		var active []string
		for i, m := range resp.Data {
			if m.Type != ref.modelType {
				continue
			}
			if m.Status != "active" {
				if inactive == "" {
					inactive = m.ID.String()
				}
				continue
			}
			active = append(active, m.ID.String())
			// One whose credits are current before one still being computed.
			if chosen < 0 || (resp.Data[chosen].Pending && !m.Pending) {
				chosen = i
			}
		}
		if chosen < 0 {
			refusal := validationError("--%s %s: this account has no active %s model", ref.flag, ref.modelType, ref.modelType)
			create := fmt.Sprintf("`p202 attribution model create --model-name %q --model-type %s`", modelTypeName(ref.modelType), ref.modelType)
			if inactive != "" {
				return "", refusal.WithHint("Model %s is one but is not active: `p202 attribution model update %s --status active`. Or add another with %s.", inactive, inactive, create)
			}
			return "", refusal.WithHint("Add one with %s; its credits are computed within a few minutes.", create)
		}
		m := resp.Data[chosen]
		ref.id = m.ID.String()
		if len(active) > 1 {
			notes = append(notes, fmt.Sprintf("--%s %s is model %s (%s), one of %d active %s models (ids %s); pass an id to pick another.",
				ref.flag, ref.modelType, ref.id, m.Name, len(active), ref.modelType, strings.Join(active, ", ")))
		}
		if m.Pending {
			notes = append(notes, fmt.Sprintf("Model %s (%s) is still being recomputed, so its credits are not all in yet.", ref.id, m.Name))
		}
	}
	if len(refs) == 2 && refs[0].id == refs[1].id {
		return "", validationError("--compare-model must differ from --model: both are model %s", refs[0].id).
			WithHint("Run `p202 attribution model list` to find another model.")
	}
	return strings.Join(notes, " "), nil
}

// modelTypeName is a model type as a person would name the model: "First touch".
func modelTypeName(modelType string) string {
	return capitalize(strings.ReplaceAll(modelType, "_", " "))
}

// renderNoted prints data with a note: under --json in the answer's note
// field, else on stderr, so stdout holds only rows.
func renderNoted(cmd *cobra.Command, data []byte, note string) error {
	if note != "" && jsonOutput && !ndjsonOutput {
		noted, err := answerWithNote(data, note)
		if err != nil {
			return err
		}
		return render(noted)
	}
	if err := render(data); err != nil {
		return err
	}
	if note != "" {
		fmt.Fprintln(cmd.ErrOrStderr(), "Note: "+note)
	}
	return nil
}

// Report range values: unix seconds, a date in the account's timezone or a
// time with its offset (Api\V3\Support\TimeBound, which reads them).
var (
	unixTimePattern   = regexp.MustCompile(`^[0-9]{1,10}$`)
	offsetTimePattern = regexp.MustCompile(`^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?(Z|[+-][0-9]{2}:[0-9]{2})$`)
)

// isRangeBound reports whether v is a range value the server can read.
func isRangeBound(v string) bool {
	if unixTimePattern.MatchString(v) {
		return true
	}
	if _, err := time.Parse("2006-01-02", v); err == nil {
		return true
	}
	if !offsetTimePattern.MatchString(v) {
		return false
	}
	_, err := time.Parse(time.RFC3339, v)
	if err != nil {
		_, err = time.Parse("2006-01-02T15:04Z07:00", v)
	}
	return err == nil
}

// attributionSorts are the fields of a breakdown row --sort takes; the
// compare_ ones need --compare-model.
var attributionSorts = []string{"attributed_revenue", "attributed_conversions", "clicks", "cost", "roi", "assisted_conversions", "name", "key",
	"compare_attributed_revenue", "compare_attributed_conversions", "compare_roi"}

// attributionSort is how --sort orders the rows, and the page of them to show.
type attributionSort struct {
	field         string
	asc           bool
	limit, offset int
}

// attributionSortFlags reads --sort and --sort-dir against the request's
// params. The server's order is fixed, so the largest page is read and the
// rows asked for are cut from it after sorting.
func attributionSortFlags(cmd *cobra.Command, params map[string]string) (*attributionSort, error) {
	field, dir := enumValue(cmd, "sort"), enumValue(cmd, "sort-dir")
	if field == "" {
		if dir != "" {
			return nil, validationError("--sort-dir needs --sort: rows come back by attributed revenue, highest first").
				WithHint("Name the field too, e.g. --sort cost --sort-dir %s.", dir)
		}
		return nil, nil
	}
	if strings.HasPrefix(field, "compare_") && params["compare_model_id"] == "" {
		return nil, validationError("--sort %s needs --compare-model: only a comparison's rows have it", field).
			WithHint("Add --compare-model <id or type>, e.g. --compare-model first_touch.")
	}
	s := &attributionSort{field: field, asc: dir == "ASC" || (dir == "" && (field == "name" || field == "key")), limit: attributionDefaultRows}
	var err error
	if v := params["limit"]; v != "" {
		if s.limit, err = strconv.Atoi(v); err != nil {
			return nil, validationError("invalid --limit %q; 1 to 1000", v)
		}
	}
	if v := params["offset"]; v != "" {
		if s.offset, err = strconv.Atoi(v); err != nil {
			return nil, validationError("invalid --offset %q: too large", v)
		}
	}
	delete(params, "offset")
	params["limit"] = strconv.Itoa(attributionPage)
	return s, nil
}

// reorder sorts the answer's rows and cuts the page asked for. The note says
// when the report has rows the sort never saw.
func (s *attributionSort) reorder(data []byte) (sorted []byte, note string, err error) {
	var top map[string]json.RawMessage
	var rows []json.RawMessage
	var meta map[string]json.RawMessage
	err = json.Unmarshal(data, &top)
	if err == nil {
		err = json.Unmarshal(top["data"], &rows)
	}
	if err == nil && len(top["meta"]) > 0 {
		err = json.Unmarshal(top["meta"], &meta)
	}
	if err != nil {
		return nil, "", &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("sorting the breakdown: the server's answer isn't a breakdown (%v)", err),
			Hint:    "Run it without --sort to see the answer, and `p202 system health` to check the server."}
	}
	type sortable struct {
		raw  json.RawMessage
		text string
		num  *big.Rat
	}
	values := make([]sortable, len(rows))
	for i, raw := range rows {
		var row map[string]interface{}
		dec := json.NewDecoder(strings.NewReader(string(raw)))
		dec.UseNumber()
		if err := dec.Decode(&row); err != nil {
			return nil, "", fmt.Errorf("sorting the breakdown: %w", err)
		}
		values[i] = sortable{raw: raw}
		if v := row[s.field]; v != nil {
			values[i].text = strings.ToLower(fmt.Sprint(v))
			values[i].num, _ = new(big.Rat).SetString(fmt.Sprint(v))
		}
	}
	textual := s.field == "name" || s.field == "key"
	// Stable: ties keep the server's order. A row with no value (no name, no
	// ROI without cost) comes last either way.
	sort.SliceStable(values, func(i, j int) bool {
		a, b := values[i], values[j]
		if textual {
			if a.text == "" || b.text == "" {
				return a.text != "" && b.text == ""
			}
			order := strings.Compare(a.text, b.text)
			if s.field == "key" && a.num != nil && b.num != nil {
				order = a.num.Cmp(b.num)
			}
			return (order < 0) == s.asc && order != 0
		}
		if a.num == nil || b.num == nil {
			return a.num != nil && b.num == nil
		}
		order := a.num.Cmp(b.num)
		return (order < 0) == s.asc && order != 0
	})

	// Rows the server has past the page the sort was given.
	unseen := string(top["truncated"]) == "true"
	groups, groupsErr := strconv.Atoi(string(meta["groups"]))
	if groupsErr == nil && groups > len(rows) {
		unseen = true
	}
	from := min(s.offset, len(values))
	to := min(from+s.limit, len(values))
	page := make([]json.RawMessage, 0, to-from)
	for _, v := range values[from:to] {
		page = append(page, v.raw)
	}
	dir := "DESC"
	if s.asc {
		dir = "ASC"
	}
	out := map[string]interface{}{}
	for k, v := range top {
		out[k] = v
	}
	out["data"], out["truncated"] = page, unseen || to < len(values)
	if meta != nil {
		paged := map[string]interface{}{}
		for k, v := range meta {
			paged[k] = v
		}
		paged["limit"], paged["offset"], paged["sort"], paged["sort_dir"] = s.limit, s.offset, s.field, dir
		out["meta"] = paged
	}
	if sorted, err = json.Marshal(out); err != nil {
		return nil, "", fmt.Errorf("encoding output: %w", err)
	}
	if unseen {
		of := "more"
		if groupsErr == nil {
			of = strconv.Itoa(groups)
		}
		note = fmt.Sprintf("only the %d rows with the most attributed revenue were sorted, of %s; a row past them is not here even if its %s would put it first.", len(rows), of, s.field)
	}
	return sorted, note, nil
}
