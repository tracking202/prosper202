package cmd

import (
	"encoding/json"
	"fmt"
	"io"
	"math/big"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"reflect"
	"strconv"
	"strings"
	"testing"
)

// migrateServer keeps what is created in it, answers a repeated Idempotency-Key with the record it
// made, and can refuse or drop one create.
type migrateServer struct {
	target  string
	user    int
	records map[string][]map[string]interface{} // by path, in order
	byKey   map[string][]byte
	next    int
	posts   []string
	bodies  []map[string]interface{}
	keys    []string
	refuse  func(path string, body map[string]interface{}) (int, string)
	lose    int // the create after which the answer is lost, from 1
	gone    int // the create from which the server is not there, from 1
	old     bool
}

var migrateIDs = map[string]string{"aff-networks": "aff_network_id", "ppc-networks": "ppc_network_id", "variables": "ppc_variable_id", "ppc-accounts": "ppc_account_id",
	"campaigns": "aff_campaign_id", "landing-pages": "landing_page_id", "rotators": "id", "trackers": "tracker_id"}

func (s *migrateServer) start(t *testing.T) {
	t.Helper()
	s.records, s.byKey = map[string][]map[string]interface{}{}, map[string][]byte{}
	if s.target == "" {
		s.target, s.user = "install-a", 1
	}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		path := r.URL.Path[strings.Index(r.URL.Path, "/v3/")+4:]
		reply := func(status int, v interface{}) {
			w.WriteHeader(status)
			_ = json.NewEncoder(w).Encode(v)
		}
		parts := strings.Split(path, "/")
		switch {
		case path == "capabilities":
			reply(200, map[string]interface{}{"data": map[string]interface{}{"principal": map[string]interface{}{"user_id": s.user, "username": "u", "target_id": s.target, "roles": []string{}, "scopes": []string{"*"}}}})
		case path == "me" && !s.old:
			reply(200, map[string]interface{}{"data": map[string]interface{}{"account": map[string]string{"timezone": "UTC", "currency": "USD"}}})
		case r.Method == http.MethodGet && len(parts) == 3 && parts[0] == "trackers" && parts[2] == "url":
			reply(200, map[string]interface{}{"data": map[string]string{"direct_url": "https://t.example/?t202id=" + parts[1]}})
		case r.Method == http.MethodGet && len(parts) == 1 && migrateIDs[path] != "":
			q := r.URL.Query()
			limit, _ := strconv.Atoi(q.Get("limit"))
			offset, _ := strconv.Atoi(q.Get("offset"))
			rows := s.records[path]
			total := len(rows)
			rows = rows[min(offset, total):min(offset+limit, total)]
			reply(200, map[string]interface{}{"data": append([]map[string]interface{}{}, rows...), "pagination": map[string]int{"total": total}})
		case r.Method == http.MethodPost && migrateIDs[parts[len(parts)-1]] != "":
			s.create(t, w, r, path, migrateIDs[parts[len(parts)-1]], reply)
		default:
			reply(404, map[string]interface{}{"error": true, "message": "Not found", "status": 404})
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
}

func (s *migrateServer) create(t *testing.T, w http.ResponseWriter, r *http.Request, path, id string, reply func(int, interface{})) {
	raw, _ := io.ReadAll(r.Body)
	var body map[string]interface{}
	if err := json.Unmarshal(raw, &body); err != nil {
		t.Errorf("POST %s: %v", path, err)
	}
	key := r.Header.Get("Idempotency-Key")
	s.posts, s.bodies, s.keys = append(s.posts, path), append(s.bodies, body), append(s.keys, key)
	n := len(s.posts)
	drop := func() {
		conn, _, err := w.(http.Hijacker).Hijack()
		if err == nil {
			_ = conn.Close()
		}
	}
	if s.gone > 0 && n >= s.gone {
		drop()
		return
	}
	if had, ok := s.byKey[key]; ok {
		w.WriteHeader(201)
		_, _ = w.Write(had)
		return
	}
	if s.refuse != nil {
		if status, message := s.refuse(path, body); status != 0 {
			reply(status, map[string]interface{}{"error": true, "message": message, "status": status})
			return
		}
	}
	s.next++
	row := map[string]interface{}{id: 100 + s.next}
	for k, v := range body {
		row[k] = v
	}
	s.records[path] = append(s.records[path], row)
	answer, _ := json.Marshal(map[string]interface{}{"data": row})
	s.byKey[key] = answer
	if s.lose == n {
		drop()
		return
	}
	w.WriteHeader(201)
	_, _ = w.Write(answer)
}

// row is the record of path whose field has a value.
func (s *migrateServer) row(t *testing.T, path, field string, value interface{}) map[string]interface{} {
	t.Helper()
	for _, r := range s.records[path] {
		if reflect.DeepEqual(r[field], value) {
			return r
		}
	}
	t.Fatalf("no %s with %s = %v in %v", path, field, value, s.records[path])
	return nil
}

func migrateDir(t *testing.T, fixture string) string {
	t.Helper()
	dir := t.TempDir()
	files, err := filepath.Glob(filepath.Join("testdata", "migrate", fixture, "*"))
	if err != nil || len(files) == 0 {
		t.Fatalf("no fixture %s: %v", fixture, err)
	}
	for _, f := range files {
		data, err := os.ReadFile(f)
		if err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(dir, filepath.Base(f)), data, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return dir
}

func putMigrateFile(t *testing.T, dir, name, content string) {
	t.Helper()
	if err := os.WriteFile(filepath.Join(dir, name), []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
}

// swapInFile changes a text a file holds.
func swapInFile(t *testing.T, dir, name, old, new string) {
	t.Helper()
	data, err := os.ReadFile(filepath.Join(dir, name))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(data), old) {
		t.Fatalf("%s does not hold %s", name, old)
	}
	putMigrateFile(t, dir, name, strings.ReplaceAll(string(data), old, new))
}

func runMigration(t *testing.T, args ...string) *migrateReport {
	t.Helper()
	out, stderr, err := executeCommand(append(append([]string{"migrate"}, args...), "--json")...)
	if err != nil {
		t.Fatalf("migrate %v: %v (%s)\n%s", args, err, hintFor(err), stderr)
	}
	return readReport(t, out)
}

func readReport(t *testing.T, out string) *migrateReport {
	t.Helper()
	var got struct{ Data migrateReport }
	if err := json.Unmarshal([]byte(out), &got); err != nil {
		t.Fatalf("%v in %s", err, out)
	}
	return &got.Data
}

func migrateRefusal(t *testing.T, want, hint string, args ...string) {
	t.Helper()
	out, _, err := executeCommand(append(append([]string{"migrate"}, args...), "--json")...)
	if err == nil {
		t.Fatalf("migrate %v was not refused:\n%s", args, out)
	}
	if exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), want) || !strings.Contains(hintFor(err), hint) {
		t.Fatalf("migrate %v: exit %d, %q, hint %q; want %q and %q", args, exitCodeForError(err), err, hintFor(err), want, hint)
	}
	if strings.TrimSpace(out) != "" {
		t.Fatalf("a refusal printed on stdout: %s", out)
	}
}

func noteText(notes []migrateNote) string {
	var b strings.Builder
	for _, n := range notes {
		fmt.Fprintf(&b, "%s|%s|%s\n", n.Kind, n.Record, n.Note)
	}
	return b.String()
}

func holds(t *testing.T, text string, wants ...string) {
	t.Helper()
	for _, w := range wants {
		if !strings.Contains(text, w) {
			t.Errorf("missing %q in\n%s", w, text)
		}
	}
}

// ways is a rule's redirects as "field:id*weight".
func ways(rule interface{}) string {
	var out []string
	for _, r := range rule.(map[string]interface{})["redirects"].([]interface{}) {
		m := r.(map[string]interface{})
		for _, f := range []string{"redirect_campaign", "redirect_lp", "redirect_url"} {
			if m[f] != nil {
				out = append(out, fmt.Sprintf("%s:%v*%v", f, m[f], m["weight"]))
			}
		}
	}
	return strings.Join(out, " ")
}

func when(rule interface{}) string {
	var out []string
	for _, c := range rule.(map[string]interface{})["criteria"].([]interface{}) {
		m := c.(map[string]interface{})
		out = append(out, fmt.Sprintf("%v %v %v", m["type"], m["statement"], m["value"]))
	}
	return strings.Join(out, "; ")
}

func TestMigrateVoluum(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "voluum")
	rep := runMigration(t, "voluum", dir, "--force")

	want := map[string]int{"aff-networks": 1, "ppc-networks": 2, "ppc-accounts": 2, "campaigns": 3, "landing-pages": 2, "rotators": 2, "trackers": 3}
	for path, n := range want {
		if len(s.records[path]) != n {
			t.Errorf("%s: %d made, want %d: %v", path, len(s.records[path]), n, s.records[path])
		}
	}
	a := s.row(t, "campaigns", "aff_campaign_name", "Keto A")
	if a["aff_campaign_url"] != "https://offers.example/keto?a=1&s2=[[subid]]&zone=[[c2]]&os=" || a["aff_campaign_payout"] != 12.5 ||
		a["aff_network_id"] != float64(s.records["aff-networks"][0]["aff_network_id"].(int)) || a["aff_campaign_currency"] != nil {
		t.Errorf("Keto A: %v", a)
	}
	// The network appends the click id itself, before the fragment.
	b := s.row(t, "campaigns", "aff_campaign_name", "Keto B")
	if b["aff_campaign_url"] != "https://offers.example/keto-b?a=1&s2=[[subid]]#top" || b["aff_campaign_payout"] != 0.0 {
		t.Errorf("Keto B: %v", b)
	}
	skin := s.row(t, "campaigns", "aff_campaign_name", "Skin")
	quiz := s.row(t, "landing-pages", "landing_page_nickname", "Quiz")
	article := s.row(t, "landing-pages", "landing_page_nickname", "Article")
	if quiz["landing_page_url"] != "https://pages.example/quiz?lang=en" || quiz["landing_page_type"] != 0.0 || quiz["aff_campaign_id"] != float64(a["aff_campaign_id"].(int)) {
		t.Errorf("Quiz: %v", quiz)
	}
	if article["landing_page_type"] != 1.0 || article["aff_campaign_id"] != 0.0 {
		t.Errorf("Article: %v", article)
	}
	push := s.row(t, "rotators", "name", "Keto push")
	rules := push["rules"].([]interface{})
	if len(rules) != 2 || when(rules[0]) != "country is US,CA; device is mobile" || ways(rules[0]) != fmt.Sprintf("redirect_campaign:%v*1", skin["aff_campaign_id"]) ||
		when(rules[1]) != "country is ALL" || ways(rules[1]) != fmt.Sprintf("redirect_lp:%v*7 redirect_campaign:%v*3", quiz["landing_page_id"], b["aff_campaign_id"]) ||
		push["default_lp"] != float64(quiz["landing_page_id"].(int)) {
		t.Errorf("Keto push: %v", push)
	}
	split := s.row(t, "rotators", "name", "Article search offers")
	if got := ways(split["rules"].([]interface{})[0]); got != fmt.Sprintf("redirect_campaign:%v*3 redirect_campaign:%v*2", a["aff_campaign_id"], b["aff_campaign_id"]) {
		t.Errorf("Article search offers: %s", got)
	}
	propeller := s.row(t, "ppc-networks", "ppc_network_name", "PropellerAds")
	path := fmt.Sprintf("ppc-networks/%v/variables", propeller["ppc_network_id"])
	var vars []string
	for _, v := range s.records[path] {
		vars = append(vars, fmt.Sprintf("%v=%v", v["parameter"], v["placeholder"]))
	}
	if got := strings.Join(vars, " "); got != "c1=${SUBID} t202b={cost} c2={zoneid} c3={campaignid} browser={browser}" {
		t.Errorf("PropellerAds sends %s", got)
	}
	google := s.row(t, "ppc-networks", "ppc_network_name", "Google Ads")
	vars = nil
	for _, v := range s.records[fmt.Sprintf("ppc-networks/%v/variables", google["ppc_network_id"])] {
		vars = append(vars, fmt.Sprintf("%v=%v", v["parameter"], v["placeholder"]))
	}
	if got := strings.Join(vars, " "); got != "c1={gclid} gclid={gclid} c2={keyword} t202kw={keyword}" {
		t.Errorf("Google Ads sends %s", got)
	}
	first := s.row(t, "trackers", "rotator_id", float64(push["id"].(int)))
	if first["click_cpc"] != 0.035 || first["aff_campaign_id"] != 0.0 {
		t.Errorf("the link of Keto push: %v", first)
	}
	if direct := s.row(t, "trackers", "aff_campaign_id", float64(skin["aff_campaign_id"].(int))); direct["rotator_id"] != nil || direct["landing_page_id"] != nil {
		t.Errorf("the link of Skin direct: %v", direct)
	}
	if page := s.row(t, "trackers", "landing_page_id", float64(article["landing_page_id"].(int))); page["rotator_id"] != nil {
		t.Errorf("the link of Article search: %v", page)
	}

	holds(t, noteText(rep.LeftOut), "campaign|Dead offer|it sends visitors to the offer 00000000-0000-4000-8000-000000000024")
	holds(t, noteText(rep.ByHand), "campaign|Keto push|The rule \"iPhone\" was left out: it goes by operatingSystem", "`p202 user prefs update 1 --user-pref-dynamic-bid 1`",
		"visitor_id=[[c1]]&payout=[[payout]]", "offer|Keto A|Nothing here fills {os}", "offer|Skin|{network_macro} in its link is no token of Voluum", "landing page|Quiz|Voluum filled geo in its address")
	if strings.Contains(noteText(rep.ByHand), "Dead offer") {
		t.Errorf("a campaign that was not made has notes: %s", noteText(rep.ByHand))
	}
	if len(rep.Links) != 3 || rep.Links[0].Campaign != "Keto push" || rep.Links[0].URL != "https://t.example/?t202id="+rep.Links[0].ID {
		t.Errorf("links: %+v", rep.Links)
	}
	if len(rep.Pages) != 2 || rep.Pages[0].Command != fmt.Sprintf("p202 landing-page code %v", quiz["landing_page_id"]) ||
		rep.Pages[1].Command != fmt.Sprintf("p202 landing-page code %v --offer rotator:%v", article["landing_page_id"], split["id"]) {
		t.Errorf("pages: %+v", rep.Pages)
	}
	if len(rep.Postbacks) != 1 || rep.Postbacks[0] != (migratePostback{"MaxBounty", "p202 conversion postback-url --subid '#S2#' --amount '#RATE#'"}) {
		t.Errorf("postbacks: %+v", rep.Postbacks)
	}

	before := len(s.posts)
	again := runMigration(t, "voluum", dir, "--force")
	if len(s.posts) != before {
		t.Errorf("a second run made %v", s.posts[before:])
	}
	for _, r := range again.Records {
		if r.Status != migrateHad || r.ID == "" {
			t.Errorf("a second run says %+v", r)
		}
	}
	if !reflect.DeepEqual(again.Links, rep.Links) || !reflect.DeepEqual(again.Pages, rep.Pages) {
		t.Errorf("a second run says other links or pages: %+v %+v", again.Links, again.Pages)
	}
}

func TestMigrateRedtrack(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "redtrack")
	migrateRefusal(t, "offers are paid in EUR and your account counts in USD", "--rate EUR=<rate>", "redtrack", dir, "--force")
	if len(s.posts) != 0 {
		t.Fatalf("a refused run made %v", s.posts)
	}
	rep := runMigration(t, "redtrack", dir, "--rate", "eur=1.10", "--force")
	holds(t, noteText(rep.LeftOut), "campaign|Loans by country|each of its funnels is only for some visitors")
	if len(s.records["rotators"]) != 2 {
		t.Errorf("rotators: %v", s.records["rotators"])
	}

	// The fallback page is given: what was made stays, and the one left out is made.
	made := len(s.posts)
	rep = runMigration(t, "redtrack", dir, "--rate", "EUR=1.10", "--fallback-url", "https://example.com/", "--force")
	if got := strings.Join(s.posts[made:], " "); got != "rotators trackers" {
		t.Errorf("the second run made %s", got)
	}
	de := s.row(t, "campaigns", "aff_campaign_name", "Loan DE")
	at := s.row(t, "campaigns", "aff_campaign_name", "Loan AT")
	if de["aff_campaign_payout"] != 22.0 || de["aff_campaign_foreign_payout"] != 20.0 || de["aff_campaign_currency"] != "EUR" || at["aff_campaign_payout"] != 17.05 {
		t.Errorf("payouts: %v %v", de, at)
	}
	split := s.row(t, "rotators", "name", "Loans split")
	page := s.records["landing-pages"][0]
	if got := ways(split["rules"].([]interface{})[0]); got != fmt.Sprintf("redirect_lp:%v*1 redirect_campaign:%v*1", page["landing_page_id"], at["aff_campaign_id"]) {
		t.Errorf("Loans split goes to %s", got)
	}
	// Germans meet both funnels and are split; the rule for Germany alone would never be reached.
	country := s.row(t, "rotators", "name", "Loans by country")
	rules := country["rules"].([]interface{})
	if len(rules) != 2 || when(rules[0]) != "country is DE" || ways(rules[0]) != fmt.Sprintf("redirect_campaign:%v*1 redirect_campaign:%v*1", de["aff_campaign_id"], at["aff_campaign_id"]) ||
		when(rules[1]) != "country is AT,DE" || ways(rules[1]) != fmt.Sprintf("redirect_campaign:%v*1", at["aff_campaign_id"]) || country["default_url"] != "https://example.com/" {
		t.Errorf("Loans by country: %v", country)
	}
	mixed := s.row(t, "rotators", "name", "Loans mixed")
	if rules := mixed["rules"].([]interface{}); len(rules) != 1 || when(rules[0]) != "country is DE" || mixed["default_campaign"] != float64(at["aff_campaign_id"].(int)) {
		t.Errorf("Loans mixed: %v", mixed)
	}
	holds(t, noteText(rep.ByHand), "campaign|Loans split|RedTrack moves the weights of the funnel \"B\" by itself", "campaign|Loans split|The offer \"Paused\" is paused in RedTrack", "campaign|Loans mixed|Its cost model in RedTrack is CPA")
}

func TestMigrateBinom(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "binom")
	rep := runMigration(t, "binom", dir, "--force")
	hair := s.row(t, "campaigns", "aff_campaign_name", "Hair CO")
	page := s.records["landing-pages"][0]
	if hair["aff_campaign_url"] != "https://a.example/hair?subacc=[[subid]]&site=[[c2]]&d=" || len(s.records["campaigns"]) != 2 {
		t.Errorf("offers: %v", s.records["campaigns"])
	}
	pop := s.row(t, "rotators", "name", "Hair pop")
	if got := ways(pop["rules"].([]interface{})[0]); got != fmt.Sprintf("redirect_campaign:%v*1 redirect_lp:%v*3", hair["aff_campaign_id"], page["landing_page_id"]) &&
		got != fmt.Sprintf("redirect_lp:%v*3 redirect_campaign:%v*1", page["landing_page_id"], hair["aff_campaign_id"]) {
		t.Errorf("Hair pop goes to %s", got)
	}
	if link := s.row(t, "trackers", "rotator_id", float64(pop["id"].(int))); link["click_cpc"] != 0.0015 {
		t.Errorf("the link of Hair pop: %v", link)
	}
	holds(t, noteText(rep.ByHand), "campaign|Hair pop|The rule \"Mexico\" was left out", "offer|Hair MX|Binom takes its payout from the postback")

	// Another version's names: the refusal lists what the file has, and --field answers it.
	other := migrateDir(t, "binom")
	swapInFile(t, other, "offers.json", `"network"`, `"aff_id"`)
	migrateRefusal(t, "aff_id", "--field offers.network=", "binom", other, "--dry-run")
	s2 := &migrateServer{}
	s2.start(t)
	runMigration(t, "binom", other, "--field", "offers.network=aff_id", "--force")
	if got := s2.row(t, "campaigns", "aff_campaign_name", "Hair CO"); got["aff_network_id"] != float64(s2.row(t, "aff-networks", "aff_network_name", "Adcombo")["aff_network_id"].(int)) {
		t.Errorf("Hair CO: %v", got)
	}
	migrateRefusal(t, `--field "offers.nope=x"`, "offers.network", "binom", other, "--field", "offers.nope=x")
	migrateRefusal(t, `--field "x"`, "offers.<field>", "binom", other, "--field", "x")
	migrateRefusal(t, "cannot go without its id", "Name the field", "binom", other, "--field", "offers.id=none")
	migrateRefusal(t, "gives offers.network twice", "Keep one", "binom", other, "--field", "offers.network=a", "--field", "offers.network=b")
}

func TestMigrateVoluumCSV(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "voluum-csv")
	rep := runMigration(t, "voluum", dir, "--force")
	keto := s.row(t, "campaigns", "aff_campaign_name", "Keto; A")
	if keto["aff_campaign_url"] != "https://offers.example/keto?s2=[[subid]]" || keto["aff_campaign_payout"] != 12.5 {
		t.Errorf("%v", keto)
	}
	holds(t, noteText(rep.LeftOut), "Keto push|the CSV file gives it no flow", "Article search|it uses a flow and there is no flows.json")
	holds(t, noteText(rep.ByHand), "Its link carries no click id", "It has a conversion cap in Voluum", `"Voluum network 00000000"`)

	both := migrateDir(t, "voluum-csv")
	putMigrateFile(t, both, "offers.json", `{"offers":[]}`)
	migrateRefusal(t, "offers.csv", "", "voluum", both, "--dry-run")
}

func TestMigrateDryRunMakesNothing(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "voluum")
	rep := runMigration(t, "voluum", dir, "--dry-run")
	if len(s.posts) != 0 {
		t.Fatalf("--dry-run sent %v", s.posts)
	}
	if _, err := os.Stat(filepath.Join(dir, migrateStateFile)); !os.IsNotExist(err) {
		t.Fatalf("--dry-run left %s behind (%v)", migrateStateFile, err)
	}
	if !rep.DryRun || len(rep.Records) != 24 {
		t.Fatalf("%d records, dry_run %t", len(rep.Records), rep.DryRun)
	}
	for _, r := range rep.Records {
		if r.Status != migrateNew || r.ID != "" {
			t.Errorf("%+v", r)
		}
	}
}

func TestMigrateAsksFirst(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "voluum")
	_, _, err := executeCommand("migrate", "voluum", dir, "--json")
	if err == nil || len(s.posts) != 0 || !strings.Contains(err.Error()+hintFor(err), "--force") {
		t.Fatalf("without --force and a terminal: %v, sent %v", err, s.posts)
	}
}

// The answer to a create is lost after the server made the record. The next run sends the same
// body under the same key, and nothing is made twice.
func TestMigrateGoesOnAfterALostAnswer(t *testing.T) {
	whole := &migrateServer{}
	whole.start(t)
	runMigration(t, "voluum", migrateDir(t, "voluum"), "--force")
	total := len(whole.posts)
	for _, at := range []int{1, 2, 5, 12, 15, 17, 19, total} {
		t.Run(strconv.Itoa(at), func(t *testing.T) {
			s := &migrateServer{lose: at, gone: at + 1}
			s.start(t)
			dir := migrateDir(t, "voluum")
			out, _, err := executeCommand("migrate", "voluum", dir, "--force", "--json")
			if exitCodeForError(err) != ExitNetwork {
				t.Fatalf("exit %d: %v", exitCodeForError(err), err)
			}
			unsent, failed := 0, 0
			for _, r := range readReport(t, out).Records {
				switch r.Status {
				case migrateUnsent:
					unsent++
				case migrateFailed:
					failed++
				}
			}
			if failed != 1 || unsent != total-at || !strings.Contains(err.Error(), fmt.Sprintf("%d record(s) not made", failed+unsent)) {
				t.Errorf("%d failed, %d not sent, %v", failed, unsent, err)
			}
			s.lose, s.gone = 0, 0
			runMigration(t, "voluum", dir, "--force")
			for path, rows := range whole.records {
				if strings.Contains(path, "/") {
					continue
				}
				if len(s.records[path]) != len(rows) {
					t.Errorf("%s: %d made, want %d: %v", path, len(s.records[path]), len(rows), s.records[path])
				}
			}
			for _, c := range s.records["campaigns"] {
				if strings.Contains(c["aff_campaign_name"].(string), "(Voluum") {
					t.Errorf("a record that landed unseen was taken for someone else's: %v", c)
				}
			}
		})
	}
}

// One record is refused: those that need it are not sent, the rest are made.
func TestMigrateSkipsWhatNeedsARefusedRecord(t *testing.T) {
	s := &migrateServer{refuse: func(path string, body map[string]interface{}) (int, string) {
		if path == "campaigns" && body["aff_campaign_name"] == "Keto B" {
			return 422, "aff_campaign_url is not allowed"
		}
		return 0, ""
	}}
	s.start(t)
	dir := migrateDir(t, "voluum")
	out, _, err := executeCommand("migrate", "voluum", dir, "--force", "--json")
	if exitCodeForError(err) != ExitPartialFailure || !strings.Contains(err.Error(), "aff_campaign_url is not allowed") || !strings.Contains(hintFor(err), "run the same command again") {
		t.Fatalf("exit %d, %v, hint %s", exitCodeForError(err), err, hintFor(err))
	}
	status := map[string]string{}
	for _, r := range readReport(t, out).Records {
		status[r.Kind+" "+r.Name] = r.Status + " " + r.Error
	}
	for name, want := range map[string]string{
		"campaign Keto B":                  migrateFailed + " ",
		"redirector Keto push":             migrateUnsent + ` the campaign "Keto B" it needs was not made`,
		"redirector Article search offers": migrateUnsent + ` the campaign "Keto B" it needs was not made`,
		"tracking link Keto push":          migrateUnsent + ` the redirector "Keto push" it needs was not made`,
		"tracking link Article search":     migrateMade + " ",
		"tracking link Skin direct":        migrateMade + " ",
	} {
		if !strings.HasPrefix(status[name], want) {
			t.Errorf("%s: %q, want %q", name, status[name], want)
		}
	}
	s.refuse = nil
	rep := runMigration(t, "voluum", dir, "--force")
	if len(s.records["campaigns"]) != 3 || len(s.records["trackers"]) != 3 || len(rep.Links) != 3 || rep.Pages[1].Command == "" {
		t.Errorf("after the cause is gone: %v %v", s.records["campaigns"], s.records["trackers"])
	}
}

func TestMigrateStopsAtAFailureEveryRequestShares(t *testing.T) {
	s := &migrateServer{refuse: func(path string, _ map[string]interface{}) (int, string) {
		if path == "campaigns" {
			return 403, "This API key may not write campaigns"
		}
		return 0, ""
	}}
	s.start(t)
	_, _, err := executeCommand("migrate", "voluum", migrateDir(t, "voluum"), "--force", "--json")
	if exitCodeForError(err) != ExitAuth || s.posts[len(s.posts)-1] != "campaigns" || len(s.records["campaigns"]) != 0 {
		t.Fatalf("exit %d: %v; sent %v", exitCodeForError(err), err, s.posts)
	}
}

// A record someone removed is made again under a new key, and so is what is made of it.
func TestMigrateMakesAgainWhatIsGone(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "voluum")
	runMigration(t, "voluum", dir, "--force")
	s.records["trackers"] = s.records["trackers"][1:]
	made := len(s.posts)
	rep := runMigration(t, "voluum", dir, "--force")
	if got := strings.Join(s.posts[made:], " "); got != "trackers" || len(s.records["trackers"]) != 3 {
		t.Fatalf("made %s: %v", got, s.records["trackers"])
	}
	if s.keys[len(s.keys)-1] == s.keys[made-3] || rep.Links[0].ID != fmt.Sprint(s.records["trackers"][2]["tracker_id"]) {
		t.Errorf("the new link is the one that is gone: %+v", rep.Links)
	}
	s.records["ppc-networks"] = s.records["ppc-networks"][1:]
	made = len(s.posts)
	runMigration(t, "voluum", dir, "--force")
	if got := strings.Join(s.posts[made:], " "); strings.Count(got, "/variables") != 5 || !strings.HasPrefix(got, "ppc-networks ") {
		t.Errorf("a source that was gone was made with %s", got)
	}
}

func TestMigrateKeepsToOneAccount(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "voluum")
	runMigration(t, "voluum", dir, "--force")
	for _, other := range []*migrateServer{{target: "install-b", user: 1}, {target: "install-a", user: 2}} {
		other.start(t)
		migrateRefusal(t, "into another account or install", "--profile", "voluum", dir, "--force")
		if len(other.posts) != 0 {
			t.Errorf("made %v", other.posts)
		}
	}
	mixed := migrateDir(t, "binom")
	state, err := os.ReadFile(filepath.Join(dir, migrateStateFile))
	if err != nil {
		t.Fatal(err)
	}
	putMigrateFile(t, mixed, migrateStateFile, string(state))
	s.start(t)
	migrateRefusal(t, "holds a move from Voluum", "a directory of their own", "binom", mixed, "--force")
	putMigrateFile(t, dir, migrateStateFile, `{"tool":"Voluum"`)
	migrateRefusal(t, "does not read", "Restore the file", "voluum", dir, "--force")
}

// What is made has to be written down, so that is tried before anything is made.
func TestMigrateMakesNothingItCannotWriteDown(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Skip("root writes in a read-only directory")
	}
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "voluum")
	if err := os.Chmod(dir, 0o500); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.Chmod(dir, 0o700) })
	_, _, err := executeCommand("migrate", "voluum", dir, "--force", "--json")
	if err == nil || !strings.Contains(err.Error(), migrateStateFile) || len(s.posts) != 0 {
		t.Fatalf("%v; sent %v", err, s.posts)
	}
}

func TestMigrateStaysClearOfWhatTheAccountHas(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	s.records["aff-networks"] = []map[string]interface{}{{"aff_network_id": 7, "aff_network_name": "maxbounty"}}
	s.records["ppc-networks"] = []map[string]interface{}{{"ppc_network_id": 8, "ppc_network_name": "Google Ads"}}
	s.records["ppc-accounts"] = []map[string]interface{}{{"ppc_account_id": 9, "ppc_account_name": "PropellerAds"}}
	s.records["campaigns"] = []map[string]interface{}{{"aff_campaign_id": 10, "aff_campaign_name": "Skin"}, {"aff_campaign_id": 11, "aff_campaign_name": "skin (voluum)"}}
	runMigration(t, "voluum", migrateDir(t, "voluum"), "--force")
	if len(s.records["aff-networks"]) != 1 {
		t.Errorf("a category of that name was there: %v", s.records["aff-networks"])
	}
	if got := s.row(t, "campaigns", "aff_campaign_name", "Skin (Voluum 2)"); got["aff_network_id"] != 7.0 {
		t.Errorf("%v", got)
	}
	other := &migrateServer{}
	other.start(t)
	other.records["campaigns"] = []map[string]interface{}{{"aff_campaign_id": 10, "aff_campaign_name": "MaxBounty"}}
	runMigration(t, "voluum", migrateDir(t, "voluum"), "--force")
	other.row(t, "aff-networks", "aff_network_name", "MaxBounty")
	s.row(t, "ppc-networks", "ppc_network_name", "Google Ads (Voluum)")
	s.row(t, "ppc-accounts", "ppc_account_name", "PropellerAds (Voluum)")
}

func TestMigrateRefusals(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "voluum")
	migrateRefusal(t, "takes one directory, got 0", "--help", "voluum")
	migrateRefusal(t, "takes one directory, got 2", "--help", "voluum", dir, dir)
	migrateRefusal(t, "no such file or directory", "Name the directory", "voluum", filepath.Join(dir, "none"))
	migrateRefusal(t, "--staged cannot apply", "--dry-run", "voluum", dir, "--staged")
	for _, rate := range []string{"EUR", "EUR=0", "EUR=-1", "EUR=1,1", "EURO=1", "EUR=1/2", "EUR=1e3", "=1"} {
		migrateRefusal(t, "is not <currency>=<rate>", "--rate EUR=1.08", "voluum", dir, "--rate", rate)
	}
	migrateRefusal(t, "gives EUR twice", "Keep one", "voluum", dir, "--rate", "EUR=1", "--rate", "eur=2")
	migrateRefusal(t, "--fallback-url", "https://example.com/", "redtrack", migrateDir(t, "redtrack"), "--fallback-url", "example.com")

	broken := func(name, content, want string) {
		t.Helper()
		d := migrateDir(t, "voluum")
		putMigrateFile(t, d, name, content)
		migrateRefusal(t, want, "", "voluum", d, "--force")
	}
	broken("offers.json", `<html>Sign in</html>`, "offers.json")
	broken("offers.json", `{"error":{"code":"UNAUTHORIZED"}}`, "offers.json is not Voluum's answer: it has no \"offers\" list")
	broken("offers.json", `{"offers":[{"id":"1","name":"a","url":"https://a.example/","deleted":false}],"nextId":"zz"}`, "next")
	broken("offers-2.json", `{"offers":[{"id":"00000000-0000-4000-8000-000000000021","name":"a","url":"https://a.example/","deleted":false}]}`, "twice")
	if len(s.posts) != 0 {
		t.Fatalf("a refused run made %v", s.posts)
	}

	short := migrateDir(t, "redtrack")
	swapInFile(t, short, "offers.json", `"total": 3`, `"total": 300`)
	migrateRefusal(t, "300", "", "redtrack", short, "--rate", "EUR=1")

	empty := t.TempDir()
	migrateRefusal(t, "offers", "--help", "voluum", empty)
}

func TestMigrateNeedsAServerThatNamesTheAccountsCurrency(t *testing.T) {
	s := &migrateServer{old: true}
	s.start(t)
	_, _, err := executeCommand("migrate", "voluum", migrateDir(t, "voluum"), "--force", "--json")
	if err == nil || !strings.Contains(hintFor(err), "Prosper202 1.9.80 or later") || len(s.posts) != 0 {
		t.Fatalf("%v, hint %q, sent %v", err, hintFor(err), s.posts)
	}
}

func TestMigrateQuietPrintsTheLinksIds(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	out, _, err := executeCommand("migrate", "voluum", migrateDir(t, "voluum"), "--force", "-q")
	if err != nil {
		t.Fatal(err)
	}
	var want []string
	for _, r := range s.records["trackers"] {
		want = append(want, fmt.Sprint(r["tracker_id"]))
	}
	if strings.TrimSpace(out) != strings.Join(want, "\n") {
		t.Errorf("%q, want %v", out, want)
	}
}

func TestWholeWeightsKeepTheProportions(t *testing.T) {
	r := func(v ...string) []*big.Rat {
		var out []*big.Rat
		for _, s := range v {
			n, _ := new(big.Rat).SetString(s)
			out = append(out, n)
		}
		return out
	}
	for _, c := range []struct {
		in    []*big.Rat
		out   []int
		exact bool
	}{
		{r("50", "50"), []int{1, 1}, true},
		{r("70", "30"), []int{7, 3}, true},
		{r("0.5", "0.25", "0.25"), []int{2, 1, 1}, true},
		{r("100"), []int{1}, true},
		{r("1000", "1"), []int{100, 1}, false},
		{r("60", "0"), []int{1, 0}, true},
	} {
		got, exact := wholeWeights(c.in)
		if !reflect.DeepEqual(got, c.out) || exact != c.exact {
			t.Errorf("%v: %v %t, want %v %t", c.in, got, exact, c.out, c.exact)
		}
	}
}

// Every visitor of a small world goes to the funnels RedTrack would choose among for them.
func TestCombinedFunnelsTakeTheVisitorsTheirFiltersTake(t *testing.T) {
	countries, devices := []string{"DE", "AT", "US"}, []string{"desktop", "mobile"}
	country := func(not bool, v ...string) foreignCriterion { return foreignCriterion{"country", not, v} }
	device := func(not bool, v ...string) foreignCriterion { return foreignCriterion{"device", not, v} }
	meets := func(list []foreignCriterion, c, d string) bool {
		for _, cr := range list {
			v := map[string]string{"country": c, "device": d}[cr.kind]
			if contains(cr.values, v) == cr.not {
				return false
			}
		}
		return true
	}
	sets := [][][]foreignCriterion{
		{{country(false, "DE")}, {country(false, "DE", "AT")}},
		{{country(false, "DE")}, {device(false, "mobile")}},
		{{country(true, "DE")}, {device(true, "mobile")}, {country(false, "DE", "US"), device(false, "desktop")}},
		{{country(false, "DE")}, {country(true, "DE")}},
		{{country(true, "DE")}, {country(true, "DE", "AT")}, {country(false, "AT")}},
		{{device(false, "desktop")}, {device(false, "desktop")}},
	}
	for i, set := range sets {
		var list []foreignRule
		for n, criteria := range set {
			list = append(list, foreignRule{name: fmt.Sprint(n), criteria: criteria, paths: []foreignPath{{weight: big.NewRat(int64(n+1), 1), offers: []foreignShare{{id: fmt.Sprint(n), weight: ratOne()}}}}})
		}
		for _, withRest := range []bool{false, true} {
			var rest []foreignPath
			if withRest {
				rest = []foreignPath{{weight: ratOne(), offers: []foreignShare{{id: "rest", weight: ratOne()}}}}
			}
			rules := combineFiltered(list, rest)
			for _, c := range countries {
				for _, d := range devices {
					var want, got []string
					for n, criteria := range set {
						if meets(criteria, c, d) {
							want = append(want, fmt.Sprint(n))
						}
					}
					if withRest && len(want) > 0 {
						want = append([]string{"rest"}, want...)
					}
					for _, r := range rules {
						if meets(r.criteria, c, d) {
							for _, p := range r.paths {
								got = append(got, p.offers[0].id)
							}
							break
						}
					}
					if strings.Join(got, ",") != strings.Join(want, ",") {
						t.Errorf("set %d, rest %t, %s on %s: %v, want %v", i, withRest, c, d, got, want)
					}
				}
			}
			for n, r := range rules {
				reached := false
				for _, c := range countries {
					for _, d := range devices {
						first := meets(r.criteria, c, d)
						for _, before := range rules[:n] {
							first = first && !meets(before.criteria, c, d)
						}
						reached = reached || first
					}
				}
				if !reached && len(set) == 2 {
					t.Errorf("set %d: nobody reaches the rule %q", i, r.name)
				}
			}
		}
	}
}

// What the files hold that has no place here is said, and nothing is made of a guess.
func TestMigrateSaysWhatItCannotCarryOver(t *testing.T) {
	plan := func(t *testing.T, fixture string, change func(dir string), args ...string) string {
		t.Helper()
		s := &migrateServer{}
		s.start(t)
		dir := migrateDir(t, fixture)
		change(dir)
		tool, _, _ := strings.Cut(fixture, "-")
		rep := runMigration(t, append([]string{tool, dir, "--dry-run"}, args...)...)
		return noteText(rep.LeftOut) + noteText(rep.ByHand)
	}
	const lander31 = "00000000-0000-4000-8000-000000000031"
	for name, c := range map[string]struct {
		fixture, file, old, new, want string
	}{
		"flow missing":      {"voluum", "flows.json", `00000000-0000-4000-8000-000000000041`, "other", "Article search|it uses the flow 00000000-0000-4000-8000-000000000041, which flows.json does not have"},
		"listicle":          {"voluum", "campaigns.json", `"listicle": false`, `"listicle": true`, "is a listicle, which has no counterpart here"},
		"several pages":     {"voluum", "campaigns.json", `"sublanders": []`, `"sublanders": [{"id":"x"}]`, "leads through more than one page before the offer"},
		"weight":            {"voluum", "campaigns.json", `"weight": 70`, `"weight": -70`, `the path Quiz has no weight that reads ("-70")`},
		"unknown predicate": {"voluum", "campaigns.json", `"predicate": "MUST_BE"`, `"predicate": "MAYBE"`, `its country condition says "MAYBE"`},
		"unknown country":   {"voluum", "campaigns.json", `"code": "CA"`, `"code": "CAN"`, `the country "CAN" is not a two-letter code`},
		"unknown device":    {"voluum", "campaigns.json", `"MOBILE"`, `"TV"`, `the device "TV" is not one a redirector knows`},
		"cost":              {"voluum", "campaigns.json", `"value": 0.035`, `"value": 350`, "Its cost of 350 is not one a link can have"},
		"cost empty":        {"voluum", "campaigns.json", `"value": 0.035`, `"value": null`, "The files name its cost model and no amount"},
		"no destination":    {"voluum", "campaigns.json", `"redirectTarget"`, `"target"`, "the file does not say where it sends visitors"},
		"source missing":    {"voluum", "traffic-sources.json", "00000000-0000-4000-8000-000000000011", "other", "The files do not have its traffic source"},
		"rounded weights":   {"voluum", "campaigns.json", `"weight": 70`, `"weight": 70.01`, "its split was rounded to them"},
		"moving weights":    {"voluum", "campaigns.json", `"defaultPathsSmartRotation": false`, `"defaultPathsSmartRotation": true`, "Voluum moves its weights by itself"},
		"page link":         {"voluum", "landers.json", "https://pages.example/quiz", "https://pages.example/{country}/quiz", "its address has {country} outside its parameters"},
		"page not a link":   {"voluum", "landers.json", "https://pages.example/quiz", "javascript:alert(1)//", "Keto push|its landing page " + lander31 + " cannot be made: its link is not an http or https address"},
		"ways out":          {"voluum", "landers.json", `"numberOfOffers": 1`, `"numberOfOffers": 3`, "It has 3 ways out in Voluum"},
		"offer link":        {"voluum", "offers.json", "https://offers.example/keto?", "ftp://offers.example/keto?", "Keto push|it sends visitors to the offer Keto A, which was not made"},
		"payout":            {"voluum", "offers.json", `"value": 12.5`, `"value": 12.345`, "Its payout is 12.345, and a campaign's has two decimals: 12.35 was stored"},
		"payout too large":  {"voluum", "offers.json", `"value": 12.5`, `"value": 1000000`, "its payout is not an amount a campaign can have"},
		"geo payouts":       {"voluum", "offers.json", `"type": "MANUAL",`, `"type": "MANUAL", "geoPayouts": [{}],`, "It pays differently by country"},
		"variable":          {"voluum", "traffic-sources.json", `"{zoneid}"`, `"{zone id}"`, "Its variable c2={zone id} was left out: what fills it has a space"},
		"shared page":       {"voluum", "flows.json", "00000000-0000-4000-8000-000000000032", lander31, "send visitors through this page to different offers"},
		"rt prelanding":     {"redtrack", "campaigns.json", `"prelandings": []`, `"prelandings": [{"id":"x"}]`, "leads through more than one page before the offer"},
		"rt landing weight": {"redtrack", "campaigns.json", `"weight": 100,`, `"weight": 0,`, "has no offer that gets visitors"},
		"rt no funnels":     {"redtrack", "campaigns.json", `"streams": [`, `"streams": null, "was": [`, "it has no funnels"},
		"rt banned":         {"redtrack", "campaigns.json", `"status": 1`, `"status": 4`, "RedTrack has banned it"},
		"rt cap":            {"redtrack", "offers.json", `"cap": 0`, `"cap": 5`, "It has a cap in RedTrack"},
		"rt parts of names": {"redtrack", "campaigns.json", `"comparison_type": ""`, `"comparison_type": "CONTAINS"`, "its country filter matches parts of names"},
		"binom paths":       {"binom", "campaigns-1.json", `"paths"`, `"ways"`, "its routing is not in the form Binom's API takes it"},
		"binom landing":     {"binom", "campaigns-1.json", `"LANDING"`, `"LAYER"`, `has a landing page of the kind "LAYER"`},
		"binom offer":       {"binom", "campaigns-1.json", `"OFFER"`, `"CAMPAIGN"`, `has an offer of the kind "CAMPAIGN"`},
		"binom paused":      {"binom", "campaigns-1.json", `"status": 1,`, `"status": 0,`, "it has no path that gets visitors"},
		"binom cpm":         {"binom", "campaigns-1.json", `"is_cpm": "0"`, `"is_cpm": "1"`, "It costs per thousand views or per conversion in Binom"},
	} {
		t.Run(name, func(t *testing.T) {
			got := plan(t, c.fixture, func(dir string) { swapInFile(t, dir, c.file, c.old, c.new) }, map[bool][]string{true: {"--rate", "EUR=1"}}[c.fixture == "redtrack"]...)
			if !strings.Contains(got, c.want) {
				t.Errorf("missing %q in\n%s", c.want, got)
			}
		})
	}
}

// One change in the files, and what it changes in the records made.
func TestMigrateFollowsTheFiles(t *testing.T) {
	type rows = map[string]interface{}
	firstRule := func(t *testing.T, s *migrateServer, name string) rows {
		return s.row(t, "rotators", "name", name)["rules"].([]interface{})[0].(rows)
	}
	id := func(r rows, field string) float64 { return float64(r[field].(int)) }
	for name, c := range map[string]struct {
		file, old, new string
		check          func(t *testing.T, s *migrateServer)
	}{
		"nothing": {"campaigns.json", "Keto push", "Keto push", func(t *testing.T, s *migrateServer) {
			push := s.row(t, "rotators", "name", "Keto push")
			rules := push["rules"].([]interface{})
			if one, two := rules[0].(rows)["splittest"], rules[1].(rows)["splittest"]; one != 0.0 || two != 1.0 {
				t.Errorf("splittest = %v and %v, want it on for the rule with two destinations only", one, two)
			}
			link := s.row(t, "trackers", "rotator_id", id(push, "id"))
			if account := s.row(t, "ppc-accounts", "ppc_account_name", "PropellerAds"); link["ppc_account_id"] != id(account, "ppc_account_id") {
				t.Errorf("the link is account %v's, want %v's", link["ppc_account_id"], account)
			}
		}},
		"UK": {"campaigns.json", `"code": "CA"`, `"code": "uk"`, func(t *testing.T, s *migrateServer) {
			if got := when(firstRule(t, s, "Keto push")); !strings.HasPrefix(got, "country is US,GB;") {
				t.Errorf("the rule is for %s", got)
			}
		}},
		"everywhere but": {"campaigns.json", `"predicate": "MUST_BE"`, `"predicate": "MUST_NOT_BE"`, func(t *testing.T, s *migrateServer) {
			if got := when(firstRule(t, s, "Keto push")); !strings.Contains(got, "is_not") {
				t.Errorf("the rule is for %s", got)
			}
		}},
		"a switched-off rule": {"campaigns.json", "\"name\": \"US phones\",\n       \"active\": true", "\"name\": \"US phones\",\n       \"active\": false", func(t *testing.T, s *migrateServer) {
			if got := when(firstRule(t, s, "Keto push")); got != "country is ALL" {
				t.Errorf("the first rule is for %s", got)
			}
		}},
		"the larger share is the default": {"campaigns.json", `"weight": 70`, `"weight": 10`, func(t *testing.T, s *migrateServer) {
			b := s.row(t, "campaigns", "aff_campaign_name", "Keto B")
			if push := s.row(t, "rotators", "name", "Keto push"); push["default_campaign"] != id(b, "aff_campaign_id") || push["default_lp"] != nil {
				t.Errorf("the default is %v", push)
			}
		}},
		"one name twice": {"offers.json", `"namePostfix": "Keto B"`, `"namePostfix": "Keto A"`, func(t *testing.T, s *migrateServer) {
			s.row(t, "campaigns", "aff_campaign_name", "Keto A")
			s.row(t, "campaigns", "aff_campaign_name", "Keto A (Voluum)")
		}},
		"a page with several ways out": {"landers.json", `"numberOfOffers": 1`, `"numberOfOffers": 3`, func(t *testing.T, s *migrateServer) {
			if quiz := s.row(t, "landing-pages", "landing_page_nickname", "Quiz"); quiz["landing_page_type"] != 1.0 || quiz["aff_campaign_id"] != 0.0 {
				t.Errorf("Quiz: %v", quiz)
			}
		}},
		"a keyword under another name": {"traffic-sources.json", `"name": "Keyword"`, `"name": "Term"`, func(t *testing.T, s *migrateServer) {
			google := s.row(t, "ppc-networks", "ppc_network_name", "Google Ads")
			s.row(t, fmt.Sprintf("ppc-networks/%v/variables", google["ppc_network_id"]), "parameter", "t202kw")
		}},
		"a payout the network sets": {"offers.json", `"type": "MANUAL",`, `"type": "AUTO",`, func(t *testing.T, s *migrateServer) {
			if a := s.row(t, "campaigns", "aff_campaign_name", "Keto A"); a["aff_campaign_payout"] != 0.0 {
				t.Errorf("Keto A pays %v, want what each postback says", a["aff_campaign_payout"])
			}
		}},
	} {
		t.Run(name, func(t *testing.T) {
			s := &migrateServer{}
			s.start(t)
			dir := migrateDir(t, "voluum")
			swapInFile(t, dir, c.file, c.old, c.new)
			runMigration(t, "voluum", dir, "--force")
			c.check(t, s)
		})
	}
}

func TestMigrateAddsUpTwoWaysToOnePlace(t *testing.T) {
	p := &migratePlan{byKey: map[string]*migrateStep{"offer:a": {}, "offer:b": {}}}
	way := func(id string, weight int64) foreignPath {
		return foreignPath{weight: big.NewRat(weight, 1), offers: []foreignShare{{id: id, weight: ratOne()}}}
	}
	got := p.destinations(&foreignSetup{}, []foreignPath{way("a", 1), way("b", 2), way("a", 5)})
	if len(got) != 2 || got[0].share.Cmp(big.NewRat(6, 8)) != 0 || got[1].share.Cmp(big.NewRat(2, 8)) != 0 {
		t.Errorf("destinations = %+v, want a with 6 of 8 and b with 2", got)
	}
}

// editRecord changes one record of a list in a file.
func editRecord(t *testing.T, dir, name, list, id string, edit func(map[string]interface{})) {
	t.Helper()
	data, err := os.ReadFile(filepath.Join(dir, name))
	if err != nil {
		t.Fatal(err)
	}
	var file map[string]interface{}
	if err := json.Unmarshal(data, &file); err != nil {
		t.Fatal(err)
	}
	for _, row := range file[list].([]interface{}) {
		if r := row.(map[string]interface{}); r["id"] == id {
			edit(r)
			if data, err = json.Marshal(file); err != nil {
				t.Fatal(err)
			}
			putMigrateFile(t, dir, name, string(data))
			return
		}
	}
	t.Fatalf("%s has no %s", name, id)
}

func TestMigrateFollowsRedtracksFiles(t *testing.T) {
	const byCountry, loanAT = "65f000000000000000000034", "65f000000000000000000016"
	stream := func(campaign map[string]interface{}, n int) map[string]interface{} {
		s := campaign["streams"].([]interface{})[n].(map[string]interface{})
		return s["stream"].(map[string]interface{})
	}
	country := func(s map[string]interface{}) map[string]interface{} {
		return s["filters"].(map[string]interface{})["country"].(map[string]interface{})
	}
	run := func(t *testing.T, edit func(dir string)) (*migrateServer, *migrateReport) {
		s := &migrateServer{}
		s.start(t)
		dir := migrateDir(t, "redtrack")
		edit(dir)
		return s, runMigration(t, "redtrack", dir, "--rate", "EUR=1.10", "--fallback-url", "https://example.com/", "--force")
	}

	s, rep := run(t, func(dir string) {
		editRecord(t, dir, "campaigns.json", "items", byCountry, func(c map[string]interface{}) { c["status"] = 3 })
	})
	for _, r := range s.records["rotators"] {
		if r["name"] == "Loans by country" {
			t.Error("a campaign deleted in RedTrack was made")
		}
	}
	if strings.Contains(noteText(rep.LeftOut)+noteText(rep.ByHand), "Loans by country") {
		t.Error("a campaign deleted in RedTrack is talked about")
	}

	s, _ = run(t, func(dir string) {
		editRecord(t, dir, "offers.json", "items", loanAT, func(o map[string]interface{}) { o["status"] = 3 })
	})
	for _, r := range s.records["campaigns"] {
		if r["aff_campaign_name"] == "Loan AT" {
			t.Error("an offer deleted in RedTrack was made")
		}
	}

	s, _ = run(t, func(dir string) {
		editRecord(t, dir, "campaigns.json", "items", byCountry, func(c map[string]interface{}) {
			c["streams"] = c["streams"].([]interface{})[:1]
			country(stream(c, 0))["exclude"] = true
		})
	})
	if got := s.row(t, "rotators", "name", "Loans by country")["rules"].([]interface{}); when(got[0]) != "country is_not DE" {
		t.Errorf("everyone but Germany became %s", when(got[0]))
	}

	_, rep = run(t, func(dir string) {
		editRecord(t, dir, "campaigns.json", "items", byCountry, func(c map[string]interface{}) {
			for len(c["streams"].([]interface{})) <= maxFilteredPaths {
				c["streams"] = append(c["streams"].([]interface{}), c["streams"].([]interface{})[0])
			}
		})
	})
	holds(t, noteText(rep.LeftOut), fmt.Sprintf("Loans by country|it has %d funnels with filters, and up to %d", maxFilteredPaths+1, maxFilteredPaths))

	_, rep = run(t, func(dir string) {
		editRecord(t, dir, "campaigns.json", "items", byCountry, func(c map[string]interface{}) {
			offer := stream(c, 0)["offers"].([]interface{})[0].(map[string]interface{})
			offer["filters"] = map[string]interface{}{"country": country(stream(c, 0))}
		})
	})
	holds(t, noteText(rep.LeftOut), "campaign|Loans by country|", "has filters of its own")

	// A hundred networks and no total: the list may be the first page of a longer one.
	dir := migrateDir(t, "redtrack")
	row := `{"id":"n%d","title":"N%d","currency":"USD","status":"active"}`
	rows := make([]string, 100)
	for i := range rows {
		rows[i] = fmt.Sprintf(row, i, i)
	}
	putMigrateFile(t, dir, "networks.json", "["+strings.Join(rows, ",")+"]")
	migrateRefusal(t, "networks.json holds exactly 100 networks", "total=true", "redtrack", dir, "--force")
}

func TestMigrateReadsBinomsNones(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "binom")
	swapInFile(t, dir, "campaigns-2.json", `"cpc": "0"`, `"cpc": "0.02"`)
	rep := runMigration(t, "binom", dir, "--force")
	none := s.row(t, "aff-networks", "aff_network_name", "Binom offers")
	if mx := s.row(t, "campaigns", "aff_campaign_name", "Hair MX"); mx["aff_network_id"] != float64(none["aff_network_id"].(int)) || strings.Contains(noteText(rep.ByHand), "do not name this network") {
		t.Errorf("network 0 is no network: %v\n%s", mx, noteText(rep.ByHand))
	}
	// The source sends the cost, so the link has none of its own.
	direct := s.row(t, "trackers", "aff_campaign_id", float64(s.row(t, "campaigns", "aff_campaign_name", "Hair MX")["aff_campaign_id"].(int)))
	if _, set := direct["click_cpc"]; set {
		t.Errorf("the link of Hair MX direct has a cost of its own: %v", direct)
	}
}

// A deleted network or source a live record still names is made under its name.
func TestMigrateKeepsADeletedNetworkThatIsStillUsed(t *testing.T) {
	for _, c := range []struct{ tool, file, old, new, path, field, name string }{
		{"voluum", "affiliate-networks.json", `"deleted": false`, `"deleted": true`, "aff-networks", "aff_network_name", "MaxBounty"},
		{"voluum", "traffic-sources.json", `"deleted": false`, `"deleted": true`, "ppc-networks", "ppc_network_name", "PropellerAds"},
		{"redtrack", "networks.json", `"active"`, `"inactive"`, "aff-networks", "aff_network_name", "ClickDealer"},
		{"redtrack", "sources.json", `"active"`, `"inactive"`, "ppc-networks", "ppc_network_name", "Taboola"},
		{"binom", "networks.json", `"status": "1"`, `"status": "0"`, "aff-networks", "aff_network_name", "Adcombo"},
		{"binom", "sources.json", `"status": "1"`, `"status": "0"`, "ppc-networks", "ppc_network_name", "PopAds"},
	} {
		s := &migrateServer{}
		s.start(t)
		dir := migrateDir(t, c.tool)
		swapInFile(t, dir, c.file, c.old, c.new)
		args := []string{c.tool, dir, "--force"}
		if c.tool == "redtrack" {
			args = append(args, "--rate", "EUR=1")
		}
		runMigration(t, args...)
		s.row(t, c.path, c.field, c.name)
		if c.tool == "voluum" && len(s.records["aff-networks"]) != 1 {
			t.Errorf("a deleted network nothing uses was made: %v", s.records["aff-networks"])
		}
	}
}

func TestMigratePrintsWhatToDoNext(t *testing.T) {
	s := &migrateServer{}
	s.start(t)
	dir := migrateDir(t, "voluum")
	dry, _, err := executeCommand("migrate", "voluum", dir, "--dry-run", "--table")
	if err != nil {
		t.Fatal(err)
	}
	holds(t, dry, "Would make from Voluum:", "3 tracking links", "Left out:\n  campaign \"Dead offer\"", "To know or to do:", "Nothing was made. Run it without --dry-run")
	if strings.Contains(dry, "landing-page code") || strings.Contains(dry, "new code") || strings.Contains(dry, "new links") {
		t.Errorf("a dry run names records that are not there:\n%s", dry)
	}
	out, said, err := executeCommand("migrate", "voluum", dir, "--force", "--table")
	if err != nil {
		t.Fatal(err)
	}
	holds(t, out, "Made from Voluum:", "Put the new code on each landing page:\n  https://pages.example/quiz?lang=en\n    p202 landing-page code ", "MaxBounty: p202 conversion postback-url --subid '#S2#'",
		"Put the new links in your ads:\n  Keto push\n    https://t.example/?t202id=")
	holds(t, said, "Moved over from Voluum.")
	s.refuse = func(path string, _ map[string]interface{}) (int, string) { return 422, "no more" }
	s.records["trackers"] = nil
	out, said, err = executeCommand("migrate", "voluum", dir, "--force", "--table")
	if exitCodeForError(err) != ExitPartialFailure || strings.Contains(said, "Moved over") {
		t.Errorf("exit %d\n%s", exitCodeForError(err), out)
	}
	holds(t, out, `tracking link "Keto push" was refused: `, "no more")
}

func TestMigrateReadsPagesInTheirOrder(t *testing.T) {
	dir := t.TempDir()
	for _, name := range []string{"offers-10.json", "offers-2.json", "offers.json", "offers-3.csv", "offers-old.json"} {
		putMigrateFile(t, dir, name, "\xef\xbb\xbf"+`"`+name+`"`+"\n")
	}
	d := &migrateFiles{dir: dir, used: map[string]bool{}}
	files, err := d.read("offers", "json")
	if err != nil {
		t.Fatal(err)
	}
	var got []string
	for _, f := range files {
		got = append(got, string(f.data))
	}
	if want := []string{`"offers.json"`, `"offers-2.json"`, `"offers-10.json"`}; !reflect.DeepEqual(got, want) {
		t.Errorf("read %v, want %v", got, want)
	}
	putMigrateFile(t, dir, "offers-2.json", " \n")
	if _, err := d.read("offers", "json"); err == nil || !strings.Contains(err.Error(), "offers-2.json is empty") {
		t.Errorf("an empty file: %v", err)
	}
}

func TestMigrateLanderLinkDropsOnlyWhatTheTrackerFilled(t *testing.T) {
	tokens := foreignTokens{known: map[string]string{"country": ""}}
	for link, want := range map[string]string{
		"https://p.example/a?lang=en&geo={country}#buy": "https://p.example/a?lang=en#buy",
		"https://p.example/a?geo={country}#buy":         "https://p.example/a#buy",
		"https://p.example/a?lang={other}&x=1#buy":      "https://p.example/a?lang={other}&x=1#buy",
		"https://p.example/a#{country}":                 "https://p.example/a#{country}",
	} {
		if got, _ := tokens.landerLink(link); got != want {
			t.Errorf("landerLink(%s) = %s, want %s", link, got, want)
		}
	}
}
