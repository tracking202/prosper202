package main

import (
	"encoding/json"
	"fmt"
	"math"
	"math/rand"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"p202modeleval/fakemodel"
)

const (
	discovery = "../fixtures/agent-eval/discovery"
	reserve   = discovery + "/reserve/reserve-1.json.gz"
	fakeKey   = "fake-key-not-to-be-seen"
)

var realP202 string

// The test binary is also the agent `p202 eval run` starts, as modeleval is.
func TestMain(m *testing.M) {
	if len(os.Args) == 3 && os.Args[1] == "agent" {
		os.Exit(runAgent(os.Args[2], os.Stdin, os.Stdout, os.Stderr))
	}
	dir, err := os.MkdirTemp("", "me-test-")
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	realP202 = filepath.Join(dir, "p202")
	build := exec.Command("go", "build", "-o", realP202, ".")
	build.Dir = "../../go-cli"
	if out, err := build.CombinedOutput(); err != nil {
		fmt.Fprintf(os.Stderr, "building p202: %v\n%s", err, out)
		os.Exit(1)
	}
	code := m.Run()
	_ = os.RemoveAll(dir)
	os.Exit(code)
}

var quick = Limits{Calls: 8, Attempt: 20 * time.Second, RetryWaits: []time.Duration{time.Millisecond, time.Millisecond}}

type outcome struct {
	code    int
	results *Results
	summary string
	log     string
	raw     string
}

// eval is `modeleval run` against the servers, with everything real between
// them and the p202 binary.
func eval(t *testing.T, anthropic, openai *fakemodel.Server, args ...string) outcome {
	t.Helper()
	env := map[string]string{}
	for prefix, s := range map[string]*fakemodel.Server{"MODEL_EVAL_ANTHROPIC_": anthropic, "MODEL_EVAL_OPENAI_": openai} {
		if s == nil {
			continue
		}
		s.Key = fakeKey
		server := httptest.NewServer(s)
		t.Cleanup(server.Close)
		env[prefix+"API_KEY"] = fakeKey
		env[prefix+"BASE_URL"] = server.URL
		if prefix == "MODEL_EVAL_OPENAI_" {
			env[prefix+"BASE_URL"] += "/v1"
		}
		// `p202` must not get these from this process either.
		t.Setenv(prefix+"API_KEY", fakeKey)
	}
	var log strings.Builder
	out := t.TempDir()
	base := []string{"--p202", realP202, "--tuning", discovery, "--out", out, "--budget", "5"}
	code := runWith(append(base, args...), func(k string) string { return env[k] }, quick,
		func(f string, a ...any) { fmt.Fprintf(&log, f+"\n", a...) })
	o := outcome{code: code, log: log.String()}
	if raw, err := os.ReadFile(filepath.Join(out, "results.json")); err == nil {
		o.raw = string(raw)
		if o.results, err = readResults(filepath.Join(out, "results.json")); err != nil {
			t.Fatal(err)
		}
		summary, err := os.ReadFile(filepath.Join(out, "summary.md"))
		if err != nil {
			t.Fatal(err)
		}
		o.summary = string(summary)
	}
	for name, text := range map[string]string{"results": o.raw, "summary": o.summary, "log": o.log} {
		if strings.Contains(text, fakeKey) {
			t.Errorf("the %s holds the key", name)
		}
	}
	for _, s := range []*fakemodel.Server{anthropic, openai} {
		if s != nil && len(s.Refused()) > 0 {
			t.Errorf("a real API would have refused: %v", s.Refused())
		}
	}
	return o
}

func searcher(fault map[int]fakemodel.Fault) *fakemodel.Server {
	return &fakemodel.Server{Script: func(turn fakemodel.Turn) fakemodel.Answer {
		a := fakemodel.Searcher(turn)
		if f, ok := fault[turn.N]; ok {
			a.Fault = f
		}
		return a
	}}
}

func TestBothFamiliesAreMeasuredAndTheHeldOutTasksStayUnread(t *testing.T) {
	a, o := searcher(nil), searcher(nil)
	got := eval(t, a, o, "--held-out", reserve, "--tuning-cases", "14", "--held-out-cases", "13", "--commit", "abc123")
	if got.code != 0 || !got.results.Finished {
		t.Fatalf("exit %d, not finished: %v\n%s", got.code, got.results.NotFinished, got.log)
	}
	for i, s := range []*fakemodel.Server{a, o} {
		f := got.results.Families[i]
		want := 0.0
		for _, b := range s.Billed() {
			want += f.pricesForTest().cost(Usage{Input: b.Input, CacheRead: b.CacheRead, CacheWrite: b.CacheWrite, Output: b.Output})
		}
		if math.Abs(f.SpentUSD-want) > 1e-9 || want == 0 {
			t.Errorf("%s: counted $%f, billed $%f", f.Family, f.SpentUSD, want)
		}
		if n := len(s.Billed()); n != 3*(14+13) {
			t.Errorf("%s: %d calls, want three a case", f.Family, n)
		}
		for split, n := range map[string]int{splitTuning: 14, splitHeldOut: 13} {
			totals := f.cell(armHelp, split).totals()
			if totals.Measured != n || totals.MeanCalls == nil || *totals.MeanCalls != 2 {
				t.Errorf("%s, %s: %+v", f.Family, split, totals)
			}
		}
	}
	heldOut, err := loadCases(reserve)
	if err != nil {
		t.Fatal(err)
	}
	for _, c := range heldOut {
		var body struct {
			Ask string `json:"ask"`
		}
		if err := json.Unmarshal(c.raw, &body); err != nil {
			t.Fatal(err)
		}
		for name, text := range map[string]string{"results": got.raw, "summary": got.summary, "log": got.log} {
			if strings.Contains(text, c.ID) || strings.Contains(text, body.Ask) {
				t.Errorf("the %s names a held-out task", name)
			}
		}
	}
	for _, f := range got.results.Families {
		for _, c := range f.cell(armHelp, splitHeldOut).Cases {
			for _, at := range c.Attempts {
				if c.ID != "" || at.Commands != nil || at.Failures != nil || at.Friction != nil || at.None != "" {
					t.Error("a held-out case has text in the results")
				}
			}
		}
	}
	if !strings.Contains(got.summary, "Friction notes** (14)") {
		t.Errorf("the friction notes of the tuning split are missing:\n%s", got.summary)
	}
}

// pricesForTest are the prices the run used for its model.
func (f FamilyResult) pricesForTest() Prices { return knownModels[f.Family][f.Model] }

func TestOneFamilyIsAResultThatNamesTheOther(t *testing.T) {
	got := eval(t, nil, searcher(nil), "--tuning-cases", "2")
	if got.code != 0 || !got.results.Finished {
		t.Fatalf("exit %d: %v", got.code, got.results.NotFinished)
	}
	if want := "MODEL_EVAL_ANTHROPIC_API_KEY is not set"; len(got.results.NotRun) != 1 || !strings.Contains(got.results.NotRun[0], want) {
		t.Errorf("not run: %q", got.results.NotRun)
	}
	if !strings.Contains(got.summary, "**Not run:** the anthropic family") {
		t.Error("the summary does not say which family did not run")
	}
}

func TestWithoutAKeyNothingIsMeasured(t *testing.T) {
	got := eval(t, nil, nil)
	if got.code != exitError || got.results != nil || !strings.Contains(got.log, "MODEL_EVAL_ANTHROPIC_API_KEY") || !strings.Contains(got.log, "MODEL_EVAL_OPENAI_API_KEY") {
		t.Errorf("exit %d, results %v, log %q", got.code, got.results, got.log)
	}
}

func TestWhatGoesWrongAtTheProvider(t *testing.T) {
	always := func(f fakemodel.Fault) map[int]fakemodel.Fault {
		m := map[int]fakemodel.Fault{}
		for i := range 200 {
			m[i] = f
		}
		return m
	}
	for name, tc := range map[string]struct {
		faults   map[int]fakemodel.Fault
		code     int
		requests int
		outcome  string // of the first attempt
		say      string
		unpriced int
	}{
		"a 429 is tried again":                      {map[int]fakemodel.Fault{1: fakemodel.RateLimited}, 0, 13, "", "", 0},
		"a 500 is tried again":                      {map[int]fakemodel.Fault{2: fakemodel.ServerError}, 0, 13, "", "", 0},
		"a lost connection is tried again, counted": {map[int]fakemodel.Fault{2: fakemodel.Dropped}, 0, 13, "", "without usage figures", 1},
		"an unreadable answer is tried again":       {map[int]fakemodel.Fault{1: fakemodel.Garbage}, 0, 13, "", "without usage figures", 1},
		"an outage stops the family":                {always(fakemodel.ServerError), exitNotFinished, 9, outcomeProvider, "three attempts in a row", 0},
		"a refused key stops it at once":            {always(fakemodel.BadKey), exitNotFinished, 1, outcomeProvider, "HTTP 401", 0},
		"a refusal is not a failure of the help":    {map[int]fakemodel.Fault{1: fakemodel.Refusal}, exitNotFinished, 10, outcomeRefusal, "refusal 1", 0},
		"an answer that is too long is a failure":   {map[int]fakemodel.Fault{1: fakemodel.TooLong}, 0, 10, outcomeTooLong, "", 0},
		"missing usage is counted at the most":      {map[int]fakemodel.Fault{1: fakemodel.NoUsage}, 0, 12, "", "1 call(s) came back without usage figures", 1},
	} {
		for _, family := range []string{"anthropic", "openai"} {
			t.Run(name+"/"+family, func(t *testing.T) {
				s := searcher(tc.faults)
				a, o := s, (*fakemodel.Server)(nil)
				if family == "openai" {
					a, o = nil, s
				}
				got := eval(t, a, o, "--tuning-cases", "4")
				if got.code != tc.code || got.results.Finished != (tc.code == 0) {
					t.Fatalf("exit %d, want %d; %v\n%s", got.code, tc.code, got.results.NotFinished, got.log)
				}
				if s.Requests() != tc.requests {
					t.Errorf("%d requests, want %d", s.Requests(), tc.requests)
				}
				f := got.results.Families[0]
				first := f.Cells[0].Cases[0].Attempts[0].Outcome
				if tc.outcome != "" && first != tc.outcome || tc.outcome == "" && first != "pass" && first != "fail" {
					t.Errorf("the first attempt is %q, want %q", first, tc.outcome)
				}
				if !strings.Contains(got.summary, tc.say) {
					t.Errorf("the summary does not say %q:\n%s", tc.say, got.summary)
				}
				if f.Unpriced != tc.unpriced {
					t.Errorf("%d calls without usage, want %d", f.Unpriced, tc.unpriced)
				}
				if tc.unpriced > 0 {
					if least := float64(maxOutputTokens) * f.pricesForTest().Output / 1e6; f.SpentUSD < least {
						t.Errorf("$%f counted, less than the unpriced call can have cost, $%f", f.SpentUSD, least)
					}
				}
			})
		}
	}
}

func TestTheCapIsNeverPassed(t *testing.T) {
	for family, limit := range map[string]float64{"anthropic": 0.25, "openai": 0.15} {
		t.Run(family, func(t *testing.T) {
			s := searcher(nil)
			a, o := s, (*fakemodel.Server)(nil)
			if family == "openai" {
				a, o = nil, s
			}
			got := eval(t, a, o, "--tuning-cases", "20", "--budget", fmt.Sprint(limit))
			f := got.results.Families[0]
			if got.code != exitNotFinished || f.Stopped != "the budget is spent" || !strings.Contains(got.summary, "NOT FINISHED") {
				t.Fatalf("exit %d, stopped %q", got.code, f.Stopped)
			}
			if got.results.SpentUSD > limit || f.SpentUSD == 0 || math.Abs(got.results.SpentUSD-f.SpentUSD) > 1e-9 {
				t.Errorf("spent $%f of $%f", f.SpentUSD, limit)
			}
			totals := f.Cells[0].totals()
			if totals.Planned != 20 || totals.Measured == 0 || totals.Unmeasured[outcomeBudget] != 1 ||
				totals.Unmeasured[outcomeNotRun] != 19-totals.Measured {
				t.Errorf("%+v", totals)
			}
		})
	}
}

// Two families race for one cap, and the calls in flight count.
func TestTheFamiliesShareOneCap(t *testing.T) {
	got := eval(t, searcher(nil), searcher(nil), "--tuning-cases", "20", "--budget", "0.40")
	sum := got.results.Families[0].SpentUSD + got.results.Families[1].SpentUSD
	if got.code != exitNotFinished || got.results.SpentUSD > 0.40 || math.Abs(sum-got.results.SpentUSD) > 1e-9 {
		t.Errorf("exit %d, spent $%f of $0.40, the families $%f", got.code, got.results.SpentUSD, sum)
	}
}

func TestTheRunTimeLimitIsNotAResult(t *testing.T) {
	b := newBroker(t.Context(), &Family{}, "")
	if end := b.outOfTime(); end.Outcome != outcomeTimeout || b.family.Stopped() != "" {
		t.Errorf("an attempt out of time: %+v, family stopped %q", end, b.family.Stopped())
	}
	slow := searcher(map[int]fakemodel.Fault{1: fakemodel.Slow})
	slow.Key = fakeKey
	server := httptest.NewServer(slow)
	defer server.Close()
	f := &Family{Name: "anthropic", Prices: Prices{1, 1, 1, 1}, Budget: &Budget{cap: 5}, Limits: Limits{Calls: 3, Attempt: 50 * time.Millisecond},
		Provider: newAnthropic(fakeKey, server.URL, "claude-opus-5-6", server.Client())}
	b = newBroker(t.Context(), f, "")
	if a := b.start("x"); a.Outcome != outcomeTimeout {
		t.Errorf("%+v", a)
	}
	if f.Budget.Spent() == 0 {
		t.Error("a request given up on may have been billed and is not counted")
	}
}

// What the model asks for reaches p202 as arguments, p202 refuses what the
// mode does not allow, and neither the key nor anything else of this
// process's environment is in p202's.
func TestTheModelHasOnlyP202sHelp(t *testing.T) {
	dir := t.TempDir()
	seen := filepath.Join(dir, "seen")
	wrapper := filepath.Join(dir, "p202")
	script := fmt.Sprintf("#!/bin/sh\n{ env; echo \"ARGS $*\"; } >> %s\nexec %s \"$@\"\n", shellQuote(seen), shellQuote(realP202))
	if err := os.WriteFile(wrapper, []byte(script), 0o700); err != nil {
		t.Fatal(err)
	}
	t.Setenv("GITHUB_TOKEN", "runner-token-not-to-be-seen")
	t.Setenv("ACTIONS_RUNTIME_TOKEN", "runner-token-not-to-be-seen")
	marker := filepath.Join(dir, "marker")
	var results []string
	s := &fakemodel.Server{Script: func(turn fakemodel.Turn) fakemodel.Answer {
		if len(turn.Results) == 0 {
			return fakemodel.Answer{Calls: [][]string{
				{"campaign", "delete", "1", "--force"},
				{"search", "$(touch " + marker + ")", ";", "touch", marker, "|", "env"},
				{"eval", "run", "--mode", "help-only", "--cases", "/etc", "--agent-cmd", "touch " + marker, "--p202-bin", "/bin/sh"},
				{"p202", "campaign", "--help"},
			}, Raw: []string{`{"args": "campaign --help"}`, `{"args": [`, `{"command": "env"}`}}
		}
		results = turn.Results
		return fakemodel.Answer{Text: "NONE: x"}
	}}
	got := eval(t, nil, s, "--p202", wrapper, "--tuning-cases", "1")
	if got.code != 0 {
		t.Fatalf("exit %d: %v", got.code, got.results.NotFinished)
	}
	if _, err := os.Stat(marker); err == nil {
		t.Error("something the model wrote was run by a shell")
	}
	for i, want := range []string{"exit status 64", "exit status 0", "exit status 64", "exit status 0", "Error: the arguments are not", "Error: the arguments are not", "Error: the arguments are not"} {
		if i >= len(results) || !strings.HasPrefix(results[i], want) {
			t.Fatalf("result %d: want %q, got %q", i, want, results)
		}
	}
	raw, err := os.ReadFile(seen)
	if err != nil {
		t.Fatal(err)
	}
	for _, never := range []string{fakeKey, "runner-token", "MODEL_EVAL", "GITHUB_", "ACTIONS_", "campaign delete", "agent-cmd touch"} {
		if strings.Contains(string(raw), never) {
			t.Errorf("p202 was given %q", never)
		}
	}
	if !strings.Contains(string(raw), "ARGS campaign --help") {
		t.Error("the allowed call did not reach p202")
	}
	a := got.results.Families[0].Cells[0]
	if at := a.Cases[0].Attempts[0]; at.Calls != 4 || at.Refused != 2 || a.BadCalls != 3 {
		t.Errorf("calls %d, refused %d, unusable %d", at.Calls, at.Refused, a.BadCalls)
	}
}

func TestAModelThatKeepsCallingIsStopped(t *testing.T) {
	s := &fakemodel.Server{Script: func(fakemodel.Turn) fakemodel.Answer {
		return fakemodel.Answer{Calls: [][]string{{"campaign", "--help"}, {"tracker", "--help"}}}
	}}
	got := eval(t, s, nil, "--tuning-cases", "1")
	if at := got.results.Families[0].Cells[0].Cases[0].Attempts[0]; at.Outcome != outcomeTooMany || at.Calls != quick.Calls {
		t.Errorf("%+v", at)
	}
	if s.Requests() != 6 { // 8 calls, the notice, and one chance to answer
		t.Errorf("%d requests", s.Requests())
	}
}

func TestWhatAModelWritesStaysTextInTheSummary(t *testing.T) {
	hostile := "::set-output name=x::y [click](https://evil.example) <img src=x> @octocat #1 | `a` **b** www.evil.example \u202e"
	s := &fakemodel.Server{Script: func(fakemodel.Turn) fakemodel.Answer {
		return fakemodel.Answer{Text: "::error::x\n::add-mask::y\nCOMMAND: p202 " + hostile + "\nNONE: " + hostile + "\nFRICTION: " + hostile + "\n"}
	}}
	got := eval(t, s, nil, "--tuning-cases", "1")
	if strings.Contains(got.log, "::") {
		t.Errorf("the log holds a workflow command: %s", got.log)
	}
	if !strings.Contains(got.summary, "Friction notes** (1)") {
		t.Fatal("the note is not in the summary")
	}
	for _, bad := range []string{"::", "](", "<img", "@octocat", "https:", "www.", "**b**", "\u202e", "`a`"} {
		if strings.Contains(got.summary, bad) {
			t.Errorf("the summary holds %q", bad)
		}
	}
}

func TestAnEditIsComparedInOneRun(t *testing.T) {
	// The arm with the docs is told apart by its system text.
	s := &fakemodel.Server{Script: func(turn fakemodel.Turn) fakemodel.Answer {
		if turn.System != "" && !strings.Contains(turn.System, `<file name="AGENTS.md">`) {
			t.Error("the system text is not the file")
		}
		return fakemodel.Searcher(turn)
	}}
	got := eval(t, s, nil, "--held-out", reserve, "--tuning-cases", "12", "--held-out-cases", "12", "--base-p202", realP202, "--docs", "../../AGENTS.md")
	if got.code != 0 {
		t.Fatalf("exit %d: %v", got.code, got.results.NotFinished)
	}
	// The same binary on both sides: no fall in calls to be found.
	if !strings.Contains(got.summary, "Keep the help edit? claude&#45;opus&#45;5&#45;6, REVERT") {
		t.Errorf("no verdict in:\n%s", got.summary)
	}
	if !strings.Contains(got.summary, "What the onboarding skill and AGENTS.md change") {
		t.Error("no comparison with the docs")
	}
}

func TestTheLastRunIsComparedWith(t *testing.T) {
	first := eval(t, searcher(nil), nil, "--tuning-cases", "13")
	file := filepath.Join(t.TempDir(), "previous.json")
	if err := os.WriteFile(file, []byte(first.raw), 0o600); err != nil {
		t.Fatal(err)
	}
	second := eval(t, searcher(nil), nil, "--tuning-cases", "13", "--previous", file)
	if !strings.Contains(second.summary, "| tuning | 13 | +0 (") {
		t.Errorf("no comparison in:\n%s", second.summary)
	}
	if err := os.WriteFile(file, []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	if third := eval(t, searcher(nil), nil, "--tuning-cases", "1", "--previous", file); third.code != 0 || !strings.Contains(third.summary, "could not be read") {
		t.Errorf("exit %d; an unreadable last run is not said", third.code)
	}
}

func TestParseToolCall(t *testing.T) {
	for input, want := range map[string]string{
		`{"args": ["campaign", "--help"]}`:         "campaign --help",
		`{"args": ["p202", "campaign", "--help"]}`: "campaign --help",
		`{"args": []}`:                    "",
		`{}`:                              "!",
		`{"args": null}`:                  "!",
		`{"args": [1]}`:                   "!",
		`{"args": ["a"], "cwd": "/"}`:     "!",
		`{"args": ["a"]} {"args": ["b"]}`: "!",
		`{"args": ["a\u0000b"]}`:          "!",
		`["campaign"]`:                    "!",
		``:                                "!",
		`{"args": ["` + strings.Repeat("a", 5000) + `"]}`:   "!",
		`{"args": [` + strings.Repeat(`"a",`, 64) + `"a"]}`: "!",
	} {
		c := parseToolCall("1", "p202", input)
		if (want == "!") != (c.Problem != "") || want != "!" && strings.Join(c.Args, " ") != want {
			t.Errorf("%.60s: %+v", input, c)
		}
	}
	if parseToolCall("1", "bash", `{"args": []}`).Problem == "" {
		t.Error("another tool was accepted")
	}
}

func TestLongOutputIsCut(t *testing.T) {
	b := &cutBuffer{limit: 5}
	for _, s := range []string{"abc", "dé", "f"} {
		if n, err := b.Write([]byte(s)); n != len(s) || err != nil {
			t.Fatal(n, err)
		}
	}
	if b.buf.String() != "abcd" || b.cut != 3 {
		t.Errorf("%q, %d cut", b.buf.String(), b.cut)
	}
}

func TestPricesAreRefusedWhenTheyCannotCap(t *testing.T) {
	for _, bad := range []string{"", "1,2,3", "1,2,3,x", "0,1,1,1", "1,1,1,-1", "NaN,1,1,1", "Inf,1,1,1", "1,2,3,4,5"} {
		if _, err := ParsePrices(bad); err == nil {
			t.Errorf("%q was taken", bad)
		}
	}
	env := func(kv map[string]string) func(string) string { return func(k string) string { return kv[k] } }
	for name, tc := range map[string]struct {
		env  map[string]string
		want string
	}{
		"an unknown model needs its price": {map[string]string{"MODEL_EVAL_ANTHROPIC_API_KEY": "k", "MODEL_EVAL_ANTHROPIC_MODEL": "claude-new"}, "MODEL_EVAL_ANTHROPIC_PRICES"},
		"the key is not sent in the clear": {map[string]string{"MODEL_EVAL_OPENAI_API_KEY": "k", "MODEL_EVAL_OPENAI_BASE_URL": "http://models.example/v1"}, "want an https address"},
	} {
		if _, _, err := configuredFamilies(env(tc.env), quick, http.DefaultClient); err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%s: %v", name, err)
		}
	}
	f, _, err := configuredFamilies(env(map[string]string{"MODEL_EVAL_OPENAI_API_KEY": "k", "MODEL_EVAL_OPENAI_BASE_URL": "https://models.example/v1",
		"MODEL_EVAL_OPENAI_MODEL": "other", "MODEL_EVAL_OPENAI_PRICES": "1, 2, 0.5, 1"}), quick, http.DefaultClient)
	if err != nil || len(f) != 1 || f[0].Prices != (Prices{1, 2, 0.5, 1}) || f[0].Provider.(*openaiProvider).effort != "" {
		t.Errorf("%v, %v", f, err)
	}
}

func TestOnlyAConnectionThatWasNeverMadeIsFree(t *testing.T) {
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	closed := "http://" + listener.Addr().String()
	if err := listener.Close(); err != nil {
		t.Fatal(err)
	}
	for _, p := range []Provider{newAnthropic("k", closed, "m", &http.Client{}), &openaiProvider{baseURL: closed, hc: &http.Client{}}} {
		_, err := p.Start("", "x").Next(t.Context(), nil)
		var e *APIError
		if !asAPIError(err, &e) || e.MayBill || !e.Retry() {
			t.Errorf("%v", err)
		}
	}
}

func asAPIError(err error, into **APIError) bool {
	e, ok := err.(*APIError) //nolint:errorlint // returned as it is
	*into = e
	return ok
}

func TestT95(t *testing.T) {
	for df, want := range map[float64]float64{11: 1.7959, 15: 1.7531, 23: 1.7139, 69: 1.6672, 1000: 1.6464} {
		if got := t95(df); math.Abs(got-want) > 0.001 {
			t.Errorf("t95(%v) = %.4f, want %.4f", df, got, want)
		}
	}
}

// cell makes one from passes and calls, an attempt a letter: p or f, then the calls.
func cell(cases ...[]Attempt) *Cell {
	c := &Cell{}
	for i, attempts := range cases {
		c.Cases = append(c.Cases, CaseResult{Key: fmt.Sprint(i), Attempts: attempts})
	}
	return c
}

func uniform(n int, a Attempt, repeat int) *Cell {
	var cases [][]Attempt
	for range n {
		cases = append(cases, slices.Repeat([]Attempt{a}, repeat))
	}
	return cell(cases...)
}

func TestTheKeepOrRevertRule(t *testing.T) {
	pass := func(calls int) Attempt { return Attempt{Outcome: "pass", Calls: calls} }
	fail := func(calls int) Attempt { return Attempt{Outcome: "fail", Calls: calls} }
	better := [2]*Cell{uniform(20, pass(4), 3), uniform(20, pass(3), 3)}
	noisy := func(shift int) *Cell {
		var cases [][]Attempt
		for i := range 14 {
			cases = append(cases, []Attempt{pass(3 + shift*(i%2)*5)})
		}
		return cell(cases...)
	}
	for name, tc := range map[string]struct {
		tuning, heldOut [2]*Cell
		want            string
	}{
		"fewer calls, no fall in passes, on both": {better, better, verdictKeep},
		"no change on the held-out split":         {better, [2]*Cell{uniform(20, pass(3), 3), uniform(20, pass(3), 3)}, verdictRevert},
		"fewer calls and fewer passes":            {better, [2]*Cell{uniform(20, pass(4), 3), uniform(20, fail(1), 3)}, verdictRevert},
		"more calls on the tuning split":          {[2]*Cell{better[1], better[0]}, better, verdictRevert},
		"too few cases":                           {better, [2]*Cell{uniform(11, pass(4), 3), uniform(11, pass(3), 3)}, verdictUnsure},
		"no held-out split":                       {better, [2]*Cell{nil, nil}, verdictUnsure},
		"one attempt a case cannot show it held":  {better, [2]*Cell{uniform(14, pass(4), 1), uniform(14, pass(3), 1)}, verdictUnsure},
		"a change in calls that the noise hides":  {better, [2]*Cell{noisy(1), noisy(0)}, verdictUnsure},
		"nothing measured":                        {better, [2]*Cell{uniform(20, Attempt{Outcome: outcomeRefusal}, 3), uniform(20, pass(1), 3)}, verdictUnsure},
	} {
		v := decide([]SplitComparison{compareCells(splitTuning, tc.tuning[0], tc.tuning[1]), compareCells(splitHeldOut, tc.heldOut[0], tc.heldOut[1])})
		if v.Verdict != tc.want {
			t.Errorf("%s: %s, want %s: %q", name, v.Verdict, tc.want, v.Reasons)
		}
	}
	f := FamilyResult{Cells: []Cell{*better[0], *better[1], *better[0], *better[1]}}
	for i, at := range [][2]string{{armBase, splitTuning}, {armHelp, splitTuning}, {armBase, splitHeldOut}, {armHelp, splitHeldOut}} {
		f.Cells[i].Arm, f.Cells[i].Split = at[0], at[1]
	}
	if v := editVerdict(true, f, armBase, f, armHelp); v.Verdict != verdictKeep {
		t.Errorf("%+v", v)
	}
	if v := editVerdict(false, f, armBase, f, armHelp); v.Verdict != verdictUnsure {
		t.Error("a run that did not finish decided")
	}
}

// An edit that changes nothing is kept no more often than the rule promises,
// and one that saves a call a task is found with the sample the README names.
func TestTheRulesErrorRates(t *testing.T) {
	rng := rand.New(rand.NewSource(1))
	draw := func(n, repeat int, rate, calls float64) *Cell {
		var cases [][]Attempt
		for i := range n {
			own := float64(i%4) - 1.5 // tasks differ in what they take
			var attempts []Attempt
			for range repeat {
				a := Attempt{Outcome: "fail", Calls: max(1, int(math.Round(calls+own+rng.NormFloat64()*1.2)))}
				if rng.Float64() < rate {
					a.Outcome = "pass"
				}
				attempts = append(attempts, a)
			}
			cases = append(cases, attempts)
		}
		return cell(cases...)
	}
	rateOf := func(verdict string, passAfter, callsAfter float64) float64 {
		hits := 0
		const trials = 1000
		for range trials {
			var splits []SplitComparison
			for _, split := range []string{splitTuning, splitHeldOut} {
				splits = append(splits, compareCells(split, draw(24, 3, 0.95, 4), draw(24, 3, passAfter, callsAfter)))
			}
			if decide(splits).Verdict == verdict {
				hits++
			}
		}
		return float64(hits) / trials
	}
	same, gone, saves := rateOf(verdictKeep, 0.95, 4), rateOf(verdictKeep, 0.85, 3), rateOf(verdictKeep, 0.95, 3)
	t.Logf("kept: no change %.3f, a call saved and 10 points lost %.3f, a call saved and none lost %.3f; half a call %.3f",
		same, gone, saves, rateOf(verdictKeep, 0.95, 3.5))
	if same > 0.02 || gone > 0.05 || saves < 0.5 {
		t.Error("the rule does not do what it says")
	}
}

func TestTwoRunsCanBeComparedLater(t *testing.T) {
	dir := t.TempDir()
	write := func(name string, calls int) string {
		r := &Results{Version: resultsVersion, Finished: true, Families: []FamilyResult{{Family: "openai", Model: "m"}}}
		for _, split := range []string{splitTuning, splitHeldOut} {
			c := *uniform(20, Attempt{Outcome: "pass", Calls: calls}, 3)
			c.Arm, c.Split = armHelp, split
			r.Families[0].Cells = append(r.Families[0].Cells, c)
		}
		if err := writeOut(filepath.Join(dir, name), r, ""); err != nil {
			t.Fatal(err)
		}
		return filepath.Join(dir, name, "results.json")
	}
	before, after := write("before", 4), write("after", 3)
	var out, errs strings.Builder
	if code := verdictMain([]string{"--before", before, "--after", after}, &out, &errs); code != 0 || !strings.HasPrefix(out.String(), "m: KEEP") {
		t.Errorf("exit %d: %s%s", code, out.String(), errs.String())
	}
	if code := verdictMain([]string{"--before", before, "--after", filepath.Join(dir, "none")}, &out, &errs); code != exitError {
		t.Errorf("a missing file: exit %d", code)
	}
}
