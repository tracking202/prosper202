package cmd

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"math/big"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"p202/internal/api"
	"p202/internal/atomicfile"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// migrateStateFile, in the directory the files are read from, holds what was made of each record,
// so running the command again goes on where it stopped.
const migrateStateFile = "p202-migrate.json"

type migrateState struct {
	Tool    string                       `json:"tool"`
	Server  string                       `json:"server"`
	UserID  int                          `json:"user_id"`
	Records map[string]migrateStateEntry `json:"records"`
	// Names are the names chosen before anything was sent.
	Names map[string]string `json:"names"`
	path  string
}

type migrateStateEntry struct {
	Kind string `json:"kind"`
	ID   string `json:"id"`
	// Again counts the times the record was gone from the account and made anew: it is part of the
	// create's key, or the server would answer with the one that is gone.
	Again int `json:"again,omitempty"`
}

func readMigrateState(dir, tool string, who principal) (*migrateState, error) {
	st := &migrateState{Tool: tool, Server: who.TargetID, UserID: who.UserID, Records: map[string]migrateStateEntry{}, Names: map[string]string{}, path: filepath.Join(dir, migrateStateFile)}
	data, err := os.ReadFile(st.path)
	if errors.Is(err, fs.ErrNotExist) {
		return st, nil
	}
	if err != nil {
		return nil, validationError("cannot read %s: %v", st.path, err).WithHint("It says what was already made. Check its permissions.")
	}
	var had migrateState
	if err := decodeOneJSON(data, &had); err != nil || had.Records == nil {
		return nil, validationError("%s does not read, so what was already made is not known", st.path).
			WithHint("Restore the file. Without it everything would be made a second time.")
	}
	if had.Tool != tool {
		return nil, validationError("%s holds a move from %s", dir, had.Tool).WithHint("Keep each tracker's files in a directory of their own.")
	}
	if had.Server != who.TargetID || had.UserID != who.UserID {
		return nil, validationError("%s was moved over from %s into another account or install", dir, had.Tool).
			WithHint("Use the profile it was moved into (--profile), or copy the files without %s into a new directory to move them into this one too.", migrateStateFile)
	}
	st.Records = had.Records
	if had.Names != nil {
		st.Names = had.Names
	}
	return st, nil
}

func (st *migrateState) save() error {
	data, err := json.MarshalIndent(st, "", "  ")
	if err != nil {
		return fmt.Errorf("encoding %s: %w", migrateStateFile, err)
	}
	if err := atomicfile.Write(st.path, append(data, '\n'), 0o600); err != nil {
		return withHint(fmt.Errorf("writing %s: %w", st.path, err), "What was made is kept there, so the command needs to write in that directory.")
	}
	return nil
}

type migrateTool struct {
	name string
	read func(*migrateFiles, map[string]string) (*foreignSetup, error)
}

var migrateTools = map[string]migrateTool{
	"voluum":   {"Voluum", readVoluum},
	"redtrack": {"RedTrack", readRedtrack},
	"binom":    {"Binom", readBinom},
}

// migrateReport is the command's answer.
type migrateReport struct {
	Tool      string            `json:"tool"`
	Directory string            `json:"directory"`
	DryRun    bool              `json:"dry_run"`
	Counts    []migrateCount    `json:"counts"`
	Records   []migrateRecord   `json:"records"`
	Links     []migrateLinkRow  `json:"tracking_links"`
	Pages     []migratePageRow  `json:"landing_pages"`
	Postbacks []migratePostback `json:"postbacks"`
	LeftOut   []migrateNote     `json:"left_out"`
	ByHand    []migrateNote     `json:"notes"`
}

type migrateCount struct {
	Kind string `json:"kind"`
	New  int    `json:"new"`
	Had  int    `json:"already_there"`
}

// Statuses of a migrateRecord.
const (
	migrateNew    = "to_create"
	migrateMade   = "created"
	migrateHad    = "already_there"
	migrateFailed = "failed"
	migrateUnsent = "not_sent"
)

type migrateRecord struct {
	Kind   string `json:"kind"`
	Name   string `json:"name"`
	From   string `json:"from,omitempty"`
	ID     string `json:"id,omitempty"`
	Status string `json:"status"`
	Error  string `json:"error,omitempty"`
}

type migrateLinkRow struct {
	Campaign string `json:"campaign"`
	ID       string `json:"tracker_id,omitempty"`
	URL      string `json:"url,omitempty"`
}

type migratePageRow struct {
	Name    string `json:"name"`
	URL     string `json:"url"`
	ID      string `json:"landing_page_id,omitempty"`
	Command string `json:"command,omitempty"`
}

var migrateRatePattern = regexp.MustCompile(`^[0-9]{1,9}(\.[0-9]{1,12})?$`)

func migrateRates(cmd *cobra.Command) (map[string]*big.Rat, error) {
	given, _ := cmd.Flags().GetStringArray("rate")
	out := map[string]*big.Rat{}
	for _, g := range given {
		code, value, ok := strings.Cut(g, "=")
		code, value = strings.ToUpper(strings.TrimSpace(code)), strings.TrimSpace(value)
		rate, read := new(big.Rat), false
		if migrateRatePattern.MatchString(value) {
			rate, read = rate.SetString(value)
		}
		if !ok || !read || rate.Sign() <= 0 || !reconcileCurrencyPattern.MatchString(code) {
			return nil, validationError("--rate %q is not <currency>=<rate>", g).
				WithHint("What one unit of the currency is worth in your account's, e.g. --rate EUR=1.08.")
		}
		if _, twice := out[code]; twice {
			return nil, validationError("--rate gives %s twice", code).WithHint("Keep one.")
		}
		out[code] = rate
	}
	return out, nil
}

func migrateFieldNames(cmd *cobra.Command) (map[string]string, error) {
	given, _ := cmd.Flags().GetStringArray("field")
	out := map[string]string{}
	for _, g := range given {
		ours, theirs, ok := strings.Cut(g, "=")
		ours, theirs = strings.TrimSpace(ours), strings.TrimSpace(theirs)
		base, field, dotted := strings.Cut(ours, ".")
		known := false
		var names []string
		for _, f := range binomFields[base] {
			known = known || f.name == field
			names = append(names, base+"."+f.name)
		}
		if !ok || !dotted || theirs == "" || !known {
			if names == nil {
				for b := range binomFields {
					names = append(names, b+".<field>")
				}
				sort.Strings(names)
			}
			return nil, validationError("--field %q is not <list>.<field>=<name in the file>", g).WithHint("The ones there are: %s.", strings.Join(names, ", "))
		}
		if _, twice := out[ours]; twice {
			return nil, validationError("--field gives %s twice", ours).WithHint("Keep one.")
		}
		if (field == "id" || field == "name") && theirs == "none" {
			return nil, validationError("--field %s=none: a record cannot go without its %s", ours, field).WithHint("Name the field that holds it.")
		}
		out[ours] = theirs
	}
	return out, nil
}

func runMigrate(cmd *cobra.Command, toolKey, dir string) error {
	tool := migrateTools[toolKey]
	if stagedWrites {
		return validationError("--staged cannot apply to `migrate`: each record needs the id of the one made before it, and a proposal has none").
			WithHint("Use --dry-run to see everything it would make, then run it without --staged.")
	}
	dryRun, _ := cmd.Flags().GetBool("dry-run")
	force, _ := cmd.Flags().GetBool("force")
	acc := migrateAccount{categories: map[string]string{}, taken: map[string]map[string]bool{}}
	var err error
	if acc.rates, err = migrateRates(cmd); err != nil {
		return err
	}
	fields := map[string]string{}
	if cmd.Flags().Lookup("field") != nil {
		if fields, err = migrateFieldNames(cmd); err != nil {
			return err
		}
	}
	if cmd.Flags().Lookup("fallback-url") != nil {
		acc.fallback = strings.TrimSpace(mustString(cmd, "fallback-url"))
		if acc.fallback != "" {
			if why := webLinkProblem(acc.fallback, migrateOfferMax); why != "" {
				return validationError("--fallback-url: %s", why).WithHint("Give the whole address, e.g. --fallback-url https://example.com/.")
			}
		}
	}
	files, err := openMigrateDir(dir, tool.name)
	if err != nil {
		return err
	}
	setup, err := tool.read(files, fields)
	if err != nil {
		return err
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	who, err := fetchPrincipal(c)
	if err != nil {
		return err
	}
	account, err := fetchReconcileAccount(c)
	if err != nil {
		return err
	}
	state, err := readMigrateState(dir, tool.name, who)
	if err != nil {
		return err
	}
	acc.userID, acc.currency, acc.given = who.UserID, account.Currency, state.Names
	have, err := readMigrateAccount(c, state, &acc)
	if err != nil {
		return err
	}
	plan, err := planMigration(setup, acc)
	if err != nil {
		return err
	}
	if len(plan.steps) == 0 {
		return validationError("nothing in %s can be moved over: %s", dir, firstReason(plan.left)).
			WithHint("Fix what is named, or save the lists again. `p202 migrate %s --help` says how.", toolKey)
	}
	run := &migrateRun{c: c, plan: plan, state: state, have: have, ids: map[string]string{}}
	todo := run.settle()
	if dryRun {
		return printMigration(run.report(dir, true), nil)
	}
	if todo > 0 {
		if err := state.save(); err != nil {
			return err
		}
	}
	if todo > 0 && !force {
		ok, err := confirmAction(cmd, "Make %d record(s) from %s in this account? (--dry-run lists them)", todo, tool.name)
		if err != nil {
			return err
		}
		if !ok {
			fmt.Fprintln(os.Stderr, "Cancelled; nothing was made.")
			return nil
		}
	}
	failure := run.makeAll()
	run.links()
	return printMigration(run.report(dir, false), failure)
}

func firstReason(left []migrateNote) string {
	if len(left) == 0 {
		return "the files hold no records that are not deleted"
	}
	return fmt.Sprintf("%s %q: %s", left[0].Kind, left[0].Record, left[0].Note)
}

// migrateLists is where each kind is read back from, and the field its name is in.
var migrateLists = map[string]struct{ path, id, name string }{
	kindCategory: {"aff-networks", "aff_network_id", "aff_network_name"},
	kindSource:   {"ppc-networks", "ppc_network_id", "ppc_network_name"},
	kindAccount:  {"ppc-accounts", "ppc_account_id", "ppc_account_name"},
	kindOffer:    {"campaigns", "aff_campaign_id", "aff_campaign_name"},
	kindPage:     {"landing-pages", "landing_page_id", ""},
	kindRotator:  {"rotators", "id", ""},
	kindTracker:  {"trackers", "tracker_id", ""},
}

// readMigrateAccount reads what the account has: the names a new record must keep clear of, and
// whether what was made before is still there.
func readMigrateAccount(c *api.Client, state *migrateState, acc *migrateAccount) (map[string]map[string]bool, error) {
	made := map[string]bool{}
	for _, r := range state.Records {
		made[r.Kind] = true
	}
	have := map[string]map[string]bool{}
	for kind, list := range migrateLists {
		if list.name == "" && !made[kind] {
			continue
		}
		rows, err := fetchAllRowsPaged(c, list.path, nil, 500)
		if err != nil {
			return nil, fmt.Errorf("reading the account's %s: %w", list.path, err)
		}
		have[kind], acc.taken[kind] = map[string]bool{}, map[string]bool{}
		for _, row := range rows {
			id := firstStringFromRow(row, list.id)
			have[kind][id] = true
			if name := strings.ToLower(firstStringFromRow(row, list.name)); list.name != "" {
				acc.taken[kind][name] = true
				if kind == kindCategory && acc.categories[name] == "" {
					acc.categories[name] = id
				}
			}
		}
	}
	return have, nil
}

type migrateRun struct {
	c     *api.Client
	plan  *migratePlan
	state *migrateState
	have  map[string]map[string]bool
	ids   map[string]string
	rows  []migrateRecord
	urls  map[string]string
}

// settle marks what the account already has, and returns how many are left to make.
func (r *migrateRun) settle() int {
	todo := 0
	for _, s := range r.plan.steps {
		row := migrateRecord{Kind: s.kind, Name: s.name, From: s.theirs, Status: migrateNew}
		entry, made := r.state.Records[s.key]
		switch {
		case made && s.kind == kindVariable && r.ids[string(s.parent)] != "":
			row.Status, row.ID = migrateHad, entry.ID
		case made && r.have[s.kind][entry.ID]:
			row.Status, row.ID = migrateHad, entry.ID
		case made:
			// Someone removed it, and what follows needs it.
			entry.Again++
			entry.ID = ""
			r.state.Records[s.key] = entry
			todo++
		case s.reuse != "":
			row.Status, row.ID = migrateHad, s.reuse
		default:
			todo++
		}
		if row.ID != "" {
			r.ids[s.key] = row.ID
		}
		r.rows = append(r.rows, row)
	}
	return todo
}

// fill puts the ids of the records a body names in it; missing is the first one that was not made.
func (r *migrateRun) fill(v interface{}) (out interface{}, missing string) {
	switch t := v.(type) {
	case migrateRef:
		id := r.ids[string(t)]
		n, err := strconv.ParseInt(id, 10, 64)
		if err != nil {
			return nil, string(t)
		}
		return n, ""
	case map[string]interface{}:
		m := make(map[string]interface{}, len(t))
		for k, inner := range t {
			if m[k], missing = r.fill(inner); missing != "" {
				return nil, missing
			}
		}
		return m, ""
	case []interface{}:
		list := make([]interface{}, len(t))
		for i, inner := range t {
			if list[i], missing = r.fill(inner); missing != "" {
				return nil, missing
			}
		}
		return list, ""
	}
	return v, ""
}

// makeAll makes what is left, in order. One that is refused takes those that need it along; a failure
// every later request would share ends the run.
func (r *migrateRun) makeAll() error {
	failed, unsent := 0, 0
	var first error
	var stop error
	for i, s := range r.plan.steps {
		row := &r.rows[i]
		if row.Status != migrateNew {
			continue
		}
		body, missing := r.fill(s.body)
		path := s.path
		if s.parent != "" && missing == "" {
			if r.ids[string(s.parent)] == "" {
				missing = string(s.parent)
			}
			path = strings.Replace(path, "{}", r.ids[string(s.parent)], 1)
		}
		if missing != "" || stop != nil {
			row.Status = migrateUnsent
			unsent++
			if missing != "" && stop == nil {
				row.Error = fmt.Sprintf("the %s %q it needs was not made", r.plan.byKey[missing].kind, r.plan.byKey[missing].name)
			}
			continue
		}
		id, err := r.create(s, path, body)
		if err != nil {
			row.Status, row.Error = migrateFailed, oneLine(err)
			failed++
			if first == nil {
				first = err
			}
			var write *migrateStateError
			if abortsImport(err) || errors.As(err, &write) {
				stop = err
			}
			if id == "" {
				continue
			}
		} else {
			row.Status = migrateMade
		}
		row.ID, r.ids[s.key] = id, id
	}
	if failed == 0 {
		return nil
	}
	if stop != nil {
		return fmt.Errorf("the move stopped with %d record(s) not made: %w", failed+unsent, stop)
	}
	return partialFailureError("%d record(s) were refused and %d that need them were not sent; the first: %s", failed, unsent, oneLine(first)).
		WithHint("Fix what the server names, in the files or the account, then run the same command again: what was made is in %s and is not made twice.", r.state.path)
}

// migrateStateError: the record is made and the file that remembers it could not be written.
type migrateStateError struct{ err error }

func (e *migrateStateError) Error() string { return e.err.Error() }
func (e *migrateStateError) Unwrap() error { return e.err }

func (r *migrateRun) create(s *migrateStep, path string, body interface{}) (string, error) {
	raw, err := json.Marshal(body)
	if err != nil {
		return "", fmt.Errorf("encoding the %s %q: %w", s.kind, s.name, err)
	}
	again := r.state.Records[s.key].Again
	sum := sha256.Sum256([]byte(fmt.Sprintf("%s\n%s\n%d\n%s\n%s", r.plan.tool, s.key, again, path, raw)))
	data, err := r.c.PostIdempotent(path, body, "p202-migrate-"+hex.EncodeToString(sum[:16]))
	if err != nil {
		return "", err
	}
	made, err := parseDataObject(data)
	if err != nil {
		return "", fmt.Errorf("reading what the server answered for the %s %q: %w", s.kind, s.name, err)
	}
	id := firstStringFromRow(made, s.id)
	if id == "" {
		return "", &CLIError{Category: "server", ExitCode: ExitServer, Message: fmt.Sprintf("the server's answer for the %s %q has no %s", s.kind, s.name, s.id),
			Hint: "Check the server's version with `p202 system version`, and whether the record is in its list."}
	}
	r.state.Records[s.key] = migrateStateEntry{Kind: s.kind, ID: id, Again: again}
	if err := r.state.save(); err != nil {
		return id, &migrateStateError{err}
	}
	return id, nil
}

// links reads the address of each tracking link. One that cannot be read is left empty: the link
// is made, and `p202 tracker get-url` prints it.
func (r *migrateRun) links() {
	r.urls = map[string]string{}
	for _, l := range r.plan.links {
		id := r.ids[l.tracker]
		if id == "" {
			continue
		}
		data, err := r.c.Get("trackers/"+id+"/url", nil)
		if err != nil {
			if abortsImport(err) {
				return
			}
			continue
		}
		if made, err := parseDataObject(data); err == nil {
			r.urls[l.tracker] = firstStringFromRow(made, "direct_url")
		}
	}
}

func (r *migrateRun) report(dir string, dryRun bool) *migrateReport {
	rep := &migrateReport{Tool: r.plan.tool, Directory: dir, DryRun: dryRun, Records: r.rows, Counts: []migrateCount{}, Links: []migrateLinkRow{},
		Pages: []migratePageRow{}, Postbacks: r.plan.postbacks, LeftOut: r.plan.left, ByHand: r.plan.notes}
	for _, kind := range []string{kindCategory, kindSource, kindVariable, kindAccount, kindOffer, kindPage, kindRotator, kindTracker} {
		n := migrateCount{Kind: kind}
		for _, row := range r.rows {
			if row.Kind != kind {
				continue
			}
			switch row.Status {
			case migrateNew, migrateMade:
				n.New++
			case migrateHad:
				n.Had++
			}
		}
		rep.Counts = append(rep.Counts, n)
	}
	for _, l := range r.plan.links {
		rep.Links = append(rep.Links, migrateLinkRow{l.campaign, r.ids[l.tracker], r.urls[l.tracker]})
	}
	for _, s := range r.plan.steps {
		if s.kind != kindPage {
			continue
		}
		page := r.plan.pages[strings.TrimPrefix(s.key, "page:")]
		row := migratePageRow{Name: page.name, URL: page.link, ID: r.ids[s.key]}
		if row.ID != "" {
			row.Command = "p202 landing-page code " + row.ID
			if page.simple == "" {
				var outs []string
				for _, o := range page.outs {
					if id := r.ids[o]; id != "" {
						outs = append(outs, map[bool]string{true: "rotator:", false: "campaign:"}[strings.HasPrefix(o, "split:")]+id)
					}
				}
				if len(outs) > 0 {
					row.Command += " --offer " + strings.Join(outs, ",")
				}
			}
		}
		rep.Pages = append(rep.Pages, row)
	}
	if rep.Postbacks == nil {
		rep.Postbacks = []migratePostback{}
	}
	if rep.LeftOut == nil {
		rep.LeftOut = []migrateNote{}
	}
	if rep.ByHand == nil {
		rep.ByHand = []migrateNote{}
	}
	return rep
}

var migratePlurals = map[string]string{kindCategory: "categories", kindSource: "traffic sources", kindVariable: "variables",
	kindAccount: "traffic source accounts", kindOffer: "campaigns", kindPage: "landing pages", kindRotator: "redirectors", kindTracker: "tracking links"}

func printMigration(rep *migrateReport, failure error) error {
	if quietOutput {
		for _, l := range rep.Links {
			if l.ID != "" {
				fmt.Println(l.ID)
			}
		}
		return failure
	}
	if jsonOutput || ndjsonOutput || csvOutput || fieldsFlag != "" {
		var answer interface{} = rep
		if !jsonOutput && !ndjsonOutput {
			answer = rep.Records
		}
		data, err := json.Marshal(map[string]interface{}{"data": answer})
		if err != nil {
			return fmt.Errorf("encoding the report: %w", err)
		}
		if err := render(data); err != nil {
			return err
		}
		return failure
	}
	verb := "Made"
	if rep.DryRun {
		verb = "Would make"
	}
	fmt.Printf("%s from %s:\n", verb, rep.Tool)
	for _, n := range rep.Counts {
		if n.New+n.Had == 0 {
			continue
		}
		had := ""
		if n.Had > 0 {
			had = fmt.Sprintf("  (%d already there)", n.Had)
		}
		fmt.Printf("  %5d %s%s\n", n.New, migratePlurals[n.Kind], had)
	}
	for _, row := range rep.Records {
		if row.Status == migrateFailed {
			fmt.Printf("  %s %q was refused: %s\n", row.Kind, row.Name, row.Error)
		}
	}
	printMigrateNotes("Left out", rep.LeftOut)
	printMigrateNotes("To know or to do", rep.ByHand)
	if len(rep.Pages) > 0 && !rep.DryRun {
		fmt.Println("\nPut the new code on each landing page:")
		for _, p := range rep.Pages {
			if p.Command != "" {
				fmt.Printf("  %s\n    %s\n", p.URL, p.Command)
			}
		}
	}
	if len(rep.Postbacks) > 0 {
		fmt.Println("\nGive each network its new postback URL:")
		for _, p := range rep.Postbacks {
			fmt.Printf("  %s: %s\n", p.Network, p.Command)
		}
	}
	if len(rep.Links) > 0 && !rep.DryRun {
		fmt.Println("\nPut the new links in your ads:")
		for _, l := range rep.Links {
			switch {
			case l.URL != "":
				fmt.Printf("  %s\n    %s\n", l.Campaign, l.URL)
			case l.ID != "":
				fmt.Printf("  %s\n    p202 tracker get-url %s\n", l.Campaign, l.ID)
			}
		}
	}
	if failure != nil {
		return failure
	}
	if rep.DryRun {
		fmt.Println("\nNothing was made. Run it without --dry-run to make them.")
		return nil
	}
	fmt.Println()
	output.Success("Moved over from %s. Clicks and sales up to now stay in %s; new ones are counted here once the links are swapped.", rep.Tool, rep.Tool)
	return nil
}

func printMigrateNotes(title string, notes []migrateNote) {
	if len(notes) == 0 {
		return
	}
	fmt.Printf("\n%s:\n", title)
	for _, n := range notes {
		fmt.Printf("  %s %q: %s\n", n.Kind, n.Record, n.Note)
	}
}

const migrateMakes = `What it makes
  each network                a category, with a command that prints its new postback URL
  each traffic source         a traffic source with its variables, and an account on it
  each offer                  a campaign, its link's tokens written as Prosper202's
  each lander                 a landing page, with a command that prints its code
  each campaign               a tracking link; a redirector as well when it splits its visitors
                              or has rules by country or device

What cannot be carried over is listed and never guessed at: rules by anything but country and
device, caps, weights the tracker moves by itself, and the clicks and sales so far, which stay where
they are. Deleted records are skipped.

--dry-run lists everything and makes nothing. Running the command again goes on where it stopped:
what was made is kept in ` + migrateStateFile + ` beside the files, and is not made twice.`

func newMigrateToolCmd(key, short, files, example string) *cobra.Command {
	tool := migrateTools[key]
	cmd := &cobra.Command{
		Use:     key + " <directory>",
		Short:   short,
		Long:    short + ".\n\n" + files + "\n\n" + migrateMakes,
		Example: example,
		Args: func(cmd *cobra.Command, args []string) error {
			if len(args) != 1 {
				return validationError("migrate %s takes one directory, got %d argument(s)", key, len(args)).
					WithHint("Save the files `p202 migrate %s --help` lists in a directory and name it.", key)
			}
			return nil
		},
		RunE: func(cmd *cobra.Command, args []string) error { return runMigrate(cmd, key, args[0]) },
	}
	cmd.Flags().Bool("dry-run", false, "List what would be made, and make nothing")
	cmd.Flags().BoolP("force", "f", false, "Skip the confirmation prompt")
	cmd.Flags().StringArray("rate", nil, "What one unit of a currency offers are paid in is worth in your account's, e.g. EUR=1.08 (repeat the flag)")
	switch tool.name {
	case "RedTrack":
		cmd.Flags().String("fallback-url", "", "Where visitors go whom none of a campaign's filtered funnels takes: RedTrack's fallback URL")
		emptyHint(cmd, "fallback-url", "Omit --fallback-url, or give the whole address.")
	case "Binom":
		cmd.Flags().StringArray("field", nil, "The name the files have for a field, e.g. offers.network=affiliate_network_id, or =none to go without (repeat the flag)")
	}
	return cmd
}

func init() {
	migrateCmd := &cobra.Command{
		Use:   "migrate",
		Short: "Move your campaigns over from Voluum, RedTrack or Binom",
		Long: "Reads the lists you saved from another tracker and makes the same setup here: networks,\n" +
			"traffic sources, offers, landing pages, campaigns with their splits, and tracking links.\n\n" +
			"No password or key of the other tracker is asked for: you save the files, this reads them.",
	}
	migrateCmd.AddCommand(
		newMigrateToolCmd("voluum", "Move your campaigns over from Voluum", `Save these from Voluum's API in one directory. The first request takes an access key of your
Voluum account and answers a session token, which the others send:

  curl -s -X POST https://api.voluum.com/auth/access/session -H 'Content-Type: application/json' \
    -d '{"accessId":"<id>","accessKey":"<key>"}'
  curl -s -H 'cwauth-token: <token>' https://api.voluum.com/offer             > offers.json
  curl -s -H 'cwauth-token: <token>' https://api.voluum.com/lander            > landers.json
  curl -s -H 'cwauth-token: <token>' https://api.voluum.com/campaign          > campaigns.json
  curl -s -H 'cwauth-token: <token>' https://api.voluum.com/flow              > flows.json
  curl -s -H 'cwauth-token: <token>' https://api.voluum.com/affiliate-network > affiliate-networks.json
  curl -s -H 'cwauth-token: <token>' https://api.voluum.com/traffic-source    > traffic-sources.json

Without API access, the CSV files of Voluum's bulk edit do for offers and landers (offers.csv,
landers.csv). They name no networks, and campaigns.csv does not say where a campaign sends its
visitors unless flows.json is there too.`,
			"  p202 migrate voluum ./voluum --dry-run\n  p202 migrate voluum ./voluum\n  p202 migrate voluum ./voluum --rate EUR=1.08 --force --json"),
		newMigrateToolCmd("redtrack", "Move your campaigns over from RedTrack", `Save these from RedTrack's API in one directory, with your RedTrack API key:

  curl -s 'https://api.redtrack.io/offers?api_key=<key>&status=1,2&total=true&per=1000'    > offers.json
  curl -s 'https://api.redtrack.io/landings?api_key=<key>&total=true&per=1000'             > landings.json
  curl -s 'https://api.redtrack.io/networks?api_key=<key>&total=true&per=1000'             > networks.json
  curl -s 'https://api.redtrack.io/sources?api_key=<key>&total=true&per=1000'              > sources.json
  curl -s 'https://api.redtrack.io/campaigns?api_key=<key>&status=1,2&total=true&per=1000' > campaigns.json

With more than 1000 of one, add page=2 and save it as offers-2.json, and so on.`,
			"  p202 migrate redtrack ./redtrack --dry-run\n  p202 migrate redtrack ./redtrack --fallback-url https://example.com/\n  p202 migrate redtrack ./redtrack --rate EUR=1.08 --force --json"),
		newMigrateToolCmd("binom", "Move your campaigns over from Binom", `Save these from your Binom tracker's API in one directory, with its API key:

  curl -s 'https://<tracker>/<api file>?api_key=<key>&action=offer@get_all'                          > offers.json
  curl -s 'https://<tracker>/<api file>?api_key=<key>&action=landing@get_all'                        > landings.json
  curl -s 'https://<tracker>/<api file>?api_key=<key>&action=affiliate_network@get_all'              > networks.json
  curl -s 'https://<tracker>/<api file>?api_key=<key>&action=traffic_source@get_all&tokensInclude=1' > sources.json
  curl -s 'https://<tracker>/<api file>?api_key=<key>&action=campaign@get_full&id=<id>'              > campaigns-1.json

with a campaigns-<n>.json for each campaign. Binom does not document what its API answers, and it
differs between versions. A field that is not where Binom's API takes it is named with the fields
the file does have; say which one holds it with --field. Its rules number their conditions, so they
are listed for you to add by hand.`,
			"  p202 migrate binom ./binom --dry-run\n  p202 migrate binom ./binom --field offers.network=aff_network_id\n  p202 migrate binom ./binom --force --json"),
	)
	rootCmd.AddCommand(migrateCmd)
}
