package cmd

import (
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"

	"p202/internal/api"
	"p202/internal/syncstate"
)

const fixtureTargetID = "1234567890abcdef1234567890abcdef1234567890abcdef1234567890abcdef"

func pinFixture(t *testing.T, url string) {
	t.Helper()
	t.Setenv("P202_TASK_TARGET", fmt.Sprintf("v1.1.%x", sha256.Sum256([]byte(url+"\x00"+fixtureTargetID))))
}

func TestTaskTargetAcrossProfilesAndReconnects(t *testing.T) {
	tmp := t.TempDir()
	setTestHome(t, tmp)
	t.Setenv("AI_AGENT", "1")
	t.Cleanup(resetCommandState)
	var counts [2]atomic.Int32
	var account atomic.Int32
	account.Store(1)
	var legacy atomic.Bool
	var redirect atomic.Bool
	servers := [2]*httptest.Server{}
	profiles := map[string]map[string]interface{}{}
	for i, profile := range []string{"one", "two"} {
		// Simulate even a cloned installation id behind another address.
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			switch r.URL.Path {
			case "/api/versions":
				fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
			case "/api/v3/capabilities":
				if legacy.Load() {
					fmt.Fprint(w, `{"data":{"principal":{"user_id":1},"features":{"staged_writes":true}}}`)
					return
				}
				fmt.Fprintf(w, `{"data":{"principal":{"user_id":%d,"target_id":"%s"},"features":{"staged_writes":true}}}`, account.Load(), fixtureTargetID)
			default:
				if r.Method != "GET" {
					if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						t.Error("missing server precondition")
					}
					if redirect.Load() && i == 0 {
						http.Redirect(w, r, servers[1].URL+r.URL.Path, http.StatusTemporaryRedirect)
						return
					}
					counts[i].Add(1)
				}
				fmt.Fprint(w, `{"data":{"user_name":"owner","aff_campaign_id":1,"aff_campaign_name":"Same"}}`)
			}
		}))
		t.Cleanup(srv.Close)
		servers[i] = srv
		profiles[profile] = map[string]interface{}{"url": srv.URL, "api_key": "test-key-123456"}
	}
	writeTestConfigWithProfiles(t, tmp, "one", profiles)
	cli := []string{"campaign", "delete", "1", "--force"}
	call := func(profile, target string) []string {
		input := map[string]string{"id": "1"}
		if target != "" {
			input["task_target"] = target
		}
		b, _ := json.Marshal(input)
		return []string{"--profile", profile, "mcp", "call", "campaign_delete", "--input", string(b)}
	}
	refuse := func(op string, args ...string) {
		t.Helper()
		_, _, err := executeCommand(args...)
		if err == nil || !strings.Contains(err.Error(), op) {
			t.Fatalf("%v got %v, want %s", args, err, op)
		}
	}
	refuse("task_target_required", cli...)
	refuse("task_target_required", call("two", "")...)
	read := func(args ...string) string {
		t.Helper()
		out, _, err := executeCommand(args...)
		var r struct {
			Data struct {
				Target string `json:"task_target"`
			} `json:"data"`
		}
		if err != nil || json.Unmarshal([]byte(out), &r) != nil || r.Data.Target == "" {
			t.Fatalf("%v: %s %v", args, out, err)
		}
		return r.Data.Target
	}
	target := read("whoami")
	if target != read("mcp", "call", "whoami", "--input", "{}") {
		t.Fatal("the same installation should match")
	}
	other := read("--profile", "two", "whoami")
	if other == target {
		t.Fatal("two addresses matched")
	}
	refuse("task_target_mismatch", call("two", target)...)
	refuse("task_target_mismatch", append([]string{"--task-target", other}, cli...)...)
	if counts[0].Load()+counts[1].Load() != 0 {
		t.Fatal("a write landed before target selection")
	}
	for _, args := range [][]string{append([]string{"--task-target", target}, cli...), call("one", target)} {
		if _, _, err := executeCommand(args...); err != nil {
			t.Fatalf("verified call: %v", err)
		}
	}
	resetCommandState()
	taskTarget = target
	if _, err := executeShellCommand("campaign delete 1 --force --profile two --task-target " + other); err == nil || !strings.Contains(err.Error(), "differs") {
		t.Fatalf("task pin was overridden by a shell command: %v", err)
	}
	if _, err := executeShellCommand("campaign delete 1 --force"); err != nil {
		t.Fatalf("session lost its approved target: %v", err)
	}
	account.Store(2)
	if _, err := executeShellCommand("campaign delete 1 --force"); err == nil || !strings.Contains(err.Error(), "task_target_mismatch") {
		t.Fatalf("shell reused a stale principal: %v", err)
	}
	refuse("task_target_mismatch", call("one", target)...)
	account.Store(1)
	legacy.Store(true)
	refuse("task_target_unsupported", call("one", target)...)
	legacy.Store(false)
	redirect.Store(true)
	refuse("redirect", call("one", target)...)
	t.Setenv("P202_TASK_TARGET", target)
	refuse("differs", call("two", other)...)
	refuse("task_target_mismatch", call("two", "")...)
	if counts[0].Load() != 3 || counts[1].Load() != 0 {
		t.Fatalf("writes = %d, %d", counts[0].Load(), counts[1].Load())
	}
}

func TestTaskTargetDirectSyncAndExecChildren(t *testing.T) {
	tmp := t.TempDir()
	setTestHome(t, tmp)
	t.Cleanup(resetCommandState)
	var jobs, writes atomic.Int32
	install := func(isSource bool) *httptest.Server {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			switch {
			case r.URL.Path == "/api/versions":
				fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
			case r.URL.Path == "/api/v3/capabilities":
				fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"},"sync_features":{"async_jobs":true}}}`, fixtureTargetID)
			case r.Method != "GET":
				if isSource || strings.Contains(r.URL.Path, "/sync/") {
					jobs.Add(1)
				} else {
					writes.Add(1)
				}
				if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
					t.Error("write not bound")
				}
				fmt.Fprint(w, `{"data":{"aff_network_id":88,"aff_network_name":"Net A"}}`)
			case isSource && r.URL.Path == "/api/v3/aff-networks":
				fmt.Fprint(w, `{"data":[{"aff_network_id":1,"aff_network_name":"Net A"}],"pagination":{"total":1,"limit":50,"offset":0}}`)
			default:
				fmt.Fprint(w, `{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`)
			}
		}))
		t.Cleanup(srv.Close)
		return srv
	}
	source, target := install(true), install(false)
	writeTestConfigWithProfiles(t, tmp, "source", map[string]map[string]interface{}{
		"source": {"url": source.URL, "api_key": "source-key-123456"},
		"target": {"url": target.URL, "api_key": "target-key-123456"},
	})
	pin := func(server *httptest.Server) string {
		return fmt.Sprintf("v1.1.%x", sha256.Sum256([]byte(server.URL+"\x00"+fixtureTargetID)))
	}
	syncArgs := []string{"sync", "aff-networks", "--from", "source", "--to", "target", "--skip-errors"}
	if _, _, err := executeCommand(append([]string{"--task-target", pin(source)}, syncArgs...)...); err == nil || !strings.Contains(err.Error(), "task_target_mismatch") {
		t.Fatalf("source approval must not authorize a destination: %v", err)
	}
	if jobs.Load() != 0 || writes.Load() != 0 {
		t.Fatal("a server job or direct write escaped")
	}
	if _, _, err := executeCommand(append([]string{"--task-target", pin(target)}, syncArgs...)...); err != nil {
		t.Fatal(err)
	}
	if jobs.Load() != 0 || writes.Load() != 1 {
		t.Fatalf("jobs %d, writes %d", jobs.Load(), writes.Load())
	}
	t.Setenv(mcpTestChildEnv, "1")
	for _, tc := range []struct {
		profile  string
		override bool
		wantErr  bool
	}{
		{"source", false, true}, {"source", true, true}, {"target", false, false},
	} {
		args := []string{"--task-target", pin(target), "exec", "--profiles", tc.profile, "--", "category", "create", "--aff-network-name", "Net A"}
		if tc.override {
			args = append(args, "--task-target", pin(source))
		}
		out, _, err := executeCommand(args...)
		if (err != nil) != tc.wantErr {
			t.Fatalf("exec %+v: %s %v", tc, out, err)
		}
	}
	if jobs.Load() != 0 || writes.Load() != 2 {
		t.Fatalf("jobs %d, writes %d", jobs.Load(), writes.Load())
	}
}

func TestTaskTargetSyncScopesIncrementalIDsAndChecksEqualReads(t *testing.T) {
	home := t.TempDir()
	setTestHome(t, home)
	t.Cleanup(resetCommandState)
	var changed, refuseDetail, drift, conflict atomic.Bool
	var updates atomic.Int32
	var writes atomic.Int32
	install := func(source bool) *httptest.Server {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			id := fixtureTargetID
			if !source && changed.Load() {
				id = strings.Repeat("c", 64)
			}
			switch r.URL.Path {
			case "/api/versions":
				fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
			case "/api/v3/capabilities":
				fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, id)
			case "/api/v3/rotators":
				if refuseDetail.Load() {
					fmt.Fprint(w, `{"data":[{"id":77,"name":"Test"}],"pagination":{"total":1,"limit":50,"offset":0}}`)
				} else {
					fmt.Fprint(w, `{"data":[]}`)
				}
			case "/api/v3/rotators/77":
				w.WriteHeader(409)
				fmt.Fprint(w, `{"message":"Task target changed"}`)
			case "/api/v3/aff-networks/9":
				if source || r.Method != "PUT" || r.Header.Get("If-Match") != `"destination-v2"` || r.Header.Get("X-P202-Task-Target") != id {
					t.Errorf("destination update lost a precondition")
				}
				updates.Add(1)
				if conflict.Load() {
					w.WriteHeader(409)
					fmt.Fprint(w, `{"message":"Version mismatch"}`)
					return
				}
				fmt.Fprint(w, `{"data":{"aff_network_id":9,"aff_network_name":"Shared"}}`)
			case "/api/v3/aff-networks":
				if r.Header.Get("X-P202-Task-Target") != id {
					t.Error("unbound read or write")
				}
				if r.Method == "POST" {
					writes.Add(1)
					fmt.Fprint(w, `{"data":{"aff_network_id":7,"aff_network_name":"Fresh"}}`)
				} else if source {
					name := "Shared"
					if changed.Load() {
						name = "Fresh"
					}
					fmt.Fprintf(w, `{"data":[{"aff_network_id":1,"aff_network_name":"%s"}],"pagination":{"total":1,"limit":50,"offset":0}}`, name)
				} else {
					name := "Shared"
					if changed.Load() {
						name = "Unrelated"
					}
					if drift.Load() {
						name = "Edited"
					}
					fmt.Fprintf(w, `{"data":[{"aff_network_id":9,"aff_network_name":"%s","etag":"\"destination-v2\""}],"pagination":{"total":1,"limit":50,"offset":0}}`, name)
				}
			default:
				if r.Method != "GET" {
					t.Errorf("unexpected %s %s", r.Method, r.URL.Path)
				}
				fmt.Fprint(w, `{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`)
			}
		}))
		t.Cleanup(srv.Close)
		return srv
	}
	src, dst := install(true), install(false)
	writeTestConfigWithProfiles(t, home, "source", map[string]map[string]interface{}{
		"source": {"url": src.URL, "api_key": "source-key-123456"},
		"target": {"url": dst.URL, "api_key": "target-key-123456"},
	})
	runSync := func(pin string, args ...string) error {
		target := fmt.Sprintf("v1.1.%x", sha256.Sum256([]byte(dst.URL+"\x00"+pin)))
		args = append(args, "--from", "source", "--to", "target", "--task-target", target)
		_, _, err := executeCommand(args...)
		return err
	}
	if err := runSync(strings.Repeat("c", 64), "sync", "aff-networks"); err == nil {
		t.Fatal("approved wrong equal destination")
	}
	refuseDetail.Store(true)
	if err := runSync(fixtureTargetID, "sync", "rotators", "--skip-errors"); err == nil || !strings.Contains(err.Error(), "Task target changed") {
		t.Fatalf("rotator refusal swallowed: %v", err)
	}
	refuseDetail.Store(false)
	if err := runSync(fixtureTargetID, "sync", "aff-networks"); err != nil {
		t.Fatal(err)
	}
	if err := runSync(fixtureTargetID, "re-sync", "--force-update"); err != nil || updates.Load() != 0 {
		t.Fatalf("equal rows: %v, writes %d", err, updates.Load())
	}
	drift.Store(true)
	if err := runSync(fixtureTargetID, "re-sync", "--force-update", "--dry-run"); err != nil || updates.Load() != 0 {
		t.Fatalf("preview: %v", err)
	}
	conflict.Store(true)
	if err := runSync(fixtureTargetID, "re-sync", "--force-update", "--skip-errors"); err == nil || updates.Load() != 1 {
		t.Fatalf("stale write: %v writes %d", err, updates.Load())
	}
	conflict.Store(false)
	if err := runSync(fixtureTargetID, "re-sync", "--force-update"); err != nil || updates.Load() != 2 {
		t.Fatalf("changed destination: %v", err)
	}
	drift.Store(false)
	changed.Store(true)
	if err := runSync(strings.Repeat("c", 64), "re-sync", "--force-update"); err != nil {
		t.Fatal(err)
	}
	if writes.Load() != 1 {
		t.Fatalf("writes %d", writes.Load())
	}
}

func TestTaskTargetForceSyncUsesDiscoveredDestinationVersion(t *testing.T) {
	for _, tc := range []struct {
		name, etag      string
		incremental     bool
		redirect        int
		destinationEdit bool
		missingRow      bool
		unbound         bool
		unchangedSource bool
		wantCode        string
		wantError       string
	}{
		{name: "natural key succeeds", etag: `"listed"`},
		{name: "307 without Location", etag: `"listed"`, redirect: 307, wantError: "outcome is unknown"},
		{name: "300 on existing mapping", etag: `"listed"`, incremental: true, redirect: 300, wantError: "outcome is unknown"},
		{name: "manifest id succeeds", etag: `"listed"`, incremental: true},
		{name: "natural key conflict", etag: `"listed"`, destinationEdit: true, wantCode: "version_conflict", wantError: "Version mismatch"},
		{name: "manifest id conflict", etag: `"listed"`, incremental: true, destinationEdit: true, wantCode: "version_conflict", wantError: "Version mismatch"},
		{name: "natural key with no tag", wantError: "did not supply a usable version"},
		{name: "manifest id with no tag", incremental: true, wantError: "did not supply a usable version"},
		{name: "natural key with a blank tag", etag: " \t", wantError: "did not supply a usable version"},
		{name: "manifest id with a padded tag", etag: ` "listed" `, incremental: true, wantError: "did not supply a usable version"},
		{name: "natural key without task target", etag: `"listed"`, unbound: true},
		{name: "manifest id without task target or discovery row", incremental: true, missingRow: true, unbound: true},
		{name: "manifest id without task target and unchanged source", incremental: true, unbound: true, unchangedSource: true},
		{name: "manifest id missing from discovery", incremental: true, missingRow: true, wantError: "mapped destination ppc-networks[9] is missing"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			t.Cleanup(resetCommandState)
			var started atomic.Bool
			var puts, updates atomic.Int32
			fixture := func(source bool) *httptest.Server {
				srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
					switch {
					case r.URL.Path == "/api/versions":
						fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
					case r.URL.Path == "/api/v3/capabilities":
						fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, fixtureTargetID)
					case r.URL.Path == "/api/v3/ppc-networks" && r.Method == http.MethodGet:
						switch {
						case source && tc.incremental && !tc.unchangedSource && started.Load():
							fmt.Fprint(w, `{"data":[{"ppc_network_id":1,"ppc_network_name":"Renamed","ppc_network_platform":"chatgpt_ads","etag":"\"source\""}]}`)
						case source:
							fmt.Fprint(w, `{"data":[{"ppc_network_id":1,"ppc_network_name":"Shared","ppc_network_platform":"chatgpt_ads","etag":"\"source\""}]}`)
						case tc.incremental && !started.Load():
							fmt.Fprint(w, `{"data":[{"ppc_network_id":9,"ppc_network_name":"Shared","ppc_network_platform":"chatgpt_ads"}]}`)
						case tc.missingRow:
							fmt.Fprint(w, `{"data":[{"ppc_network_id":10,"ppc_network_name":"Renamed","ppc_network_platform":"chatgpt_ads","etag":"\"other\""}]}`)
						default:
							row := map[string]interface{}{"ppc_network_id": 9, "ppc_network_name": "Shared", "ppc_network_platform": ""}
							if tc.etag != "" {
								row["etag"] = tc.etag
							}
							if err := json.NewEncoder(w).Encode(map[string]interface{}{"data": []interface{}{row}}); err != nil {
								t.Error(err)
							}
						}
					case !source && r.URL.Path == "/api/v3/ppc-networks/9" && r.Method == http.MethodPut:
						puts.Add(1)
						wantName := "Shared"
						if tc.incremental {
							wantName = "Renamed"
						}
						var payload map[string]any
						if err := json.NewDecoder(r.Body).Decode(&payload); err != nil || payload["ppc_network_name"] != wantName || payload["ppc_network_platform"] != "chatgpt_ads" {
							t.Errorf("nonportable or unexpected update payload %v: %v", payload, err)
						}
						tag := r.Header.Get("If-Match")
						wantTag, wantTarget := tc.etag, fixtureTargetID
						if tc.unbound {
							wantTag, wantTarget = "", ""
						}
						if tag != wantTag || r.Header.Get("X-P202-Task-Target") != wantTarget {
							t.Errorf("PUT sent If-Match %q and task target %q, wanted %q and %q", tag,
								r.Header.Get("X-P202-Task-Target"), wantTag, wantTarget)
						}
						if tc.redirect != 0 {
							if tc.redirect == 300 {
								w.Header().Set("Location", "/unserved")
							}
							w.WriteHeader(tc.redirect)
							return
						}
						// The fake destination checks the version it has at update time.
						if tc.destinationEdit && tag != "" {
							w.WriteHeader(http.StatusConflict)
							fmt.Fprint(w, `{"message":"Version mismatch","code":"version_conflict","status":409}`)
							return
						}
						updates.Add(1)
						fmt.Fprint(w, `{"data":{"ppc_network_id":9}}`)
					default:
						if r.Method != http.MethodGet {
							t.Errorf("unexpected %s %s", r.Method, r.URL.Path)
						}
						fmt.Fprint(w, `{"data":[]}`)
					}
				}))
				t.Cleanup(srv.Close)
				return srv
			}
			source, dest := fixture(true), fixture(false)
			syncProfiles(t, source.URL, dest.URL)
			if !tc.unbound {
				pinFixture(t, dest.URL)
			}
			run := func(command string, flags ...string) error {
				args := []string{command}
				if command == "sync" {
					args = append(args, "ppc-networks")
				}
				args = append(args, "--from", "source", "--to", "target")
				_, _, err := executeCommand(append(args, flags...)...)
				return err
			}
			readMapping := func() (syncstate.MappingEntry, bool) {
				files, err := filepath.Glob(filepath.Join(syncstate.Dir(), "*.json"))
				if err != nil {
					t.Fatal(err)
				}
				if len(files) == 0 {
					return syncstate.MappingEntry{}, false
				}
				if len(files) != 1 {
					t.Fatalf("unexpected manifest files: %v", files)
				}
				raw, err := os.ReadFile(files[0])
				if err != nil {
					t.Fatal(err)
				}
				var manifest syncstate.Manifest
				if err := json.Unmarshal(raw, &manifest); err != nil {
					t.Fatal(err)
				}
				return manifest.GetMapping("ppc-networks", "1")
			}
			command := "sync"
			if tc.incremental {
				if err := run("sync"); err != nil {
					t.Fatal(err)
				}
				command = "re-sync"
			}
			before, existed := readMapping()
			if existed != tc.incremental {
				t.Fatalf("unexpected initial manifest state: %+v, exists=%t", before, existed)
			}
			started.Store(true)
			err := run(command, "--force-update")
			switch {
			case tc.wantError == "" && err != nil:
				t.Fatal(err)
			case tc.wantError != "" && (err == nil || !strings.Contains(err.Error(), tc.wantError)):
				t.Fatalf("wanted %q, got %v", tc.wantError, err)
			}
			if tc.wantCode != "" {
				var conflict *api.APIError
				if !errors.As(err, &conflict) || conflict.Code != tc.wantCode {
					t.Fatalf("wanted API error code %q, got %v", tc.wantCode, err)
				}
			}
			after, recorded := readMapping()
			switch {
			case tc.unchangedSource:
				if puts.Load() != 0 || !recorded || after.SourceHash != before.SourceHash {
					t.Fatalf("unchanged source should keep its mapping without updating: %+v, PUTs %d", after, puts.Load())
				}
			case tc.wantError == "":
				if puts.Load() != 1 || updates.Load() != 1 || !recorded || after.TargetID != "9" || after.SourceHash == before.SourceHash {
					t.Fatalf("wanted one confirmed update and refreshed mapping: %+v, PUTs %d, updates %d", after, puts.Load(), updates.Load())
				}
			case tc.destinationEdit || tc.redirect != 0:
				if tc.redirect != 0 && !api.IsTargetWriteUnconfirmed(err) {
					t.Fatal(err)
				}
				if puts.Load() != 1 || updates.Load() != 0 || after != before || recorded != existed {
					t.Fatalf("version conflict changed the destination or manifest: %+v, PUTs %d, updates %d", after, puts.Load(), updates.Load())
				}
			default:
				if puts.Load() != 0 || after != before || recorded != existed {
					t.Fatalf("missing destination evidence sent a PUT or changed the manifest: %+v, PUTs %d", after, puts.Load())
				}
			}
		})
	}
}

func TestTaskTargetNeverRecordsUnboundTrackerActivity(t *testing.T) {
	home := t.TempDir()
	setTestHome(t, home)
	t.Cleanup(resetCommandState)
	var calls atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/api/versions" {
			fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
			return
		}
		calls.Add(1)
	}))
	defer srv.Close()
	writeTestConfigWithProfiles(t, home, "one", map[string]map[string]interface{}{"one": {"url": srv.URL, "api_key": "sample-key-123456"}})
	pinFixture(t, srv.URL)
	for _, args := range [][]string{{"conversion", "simulate", "--tracker", "1"}, {"tracker", "test", "1"}, {"tracker", "check"}, {"tracker", "check", "1"}} {
		if _, _, err := executeCommand(args...); err == nil || !strings.Contains(err.Error(), "cannot verify the approved task target") {
			t.Errorf("%v: %v", args, err)
		}
	}
	if calls.Load() != 0 {
		t.Fatal("made live request")
	}
}

func TestTaskTargetMCPInShellRestoresHumanMode(t *testing.T) {
	home := t.TempDir()
	setTestHome(t, home)
	resetCommandState()
	t.Cleanup(resetCommandState)
	fake := &mcpFakeInstall{}
	srv := fake.server(t)
	writeTestConfig(t, home, srv.URL, "key-123456789")
	if _, err := executeShellCommand("mcp tools"); err != nil {
		t.Fatal(err)
	}
	if _, err := executeShellCommand("category create --aff-network-name Ordinary"); err != nil {
		t.Fatal(err)
	}
	if _, err := executeShellCommand(`mcp call category_create --input '{"aff_network_name":"Bound"}'`); err == nil {
		t.Fatal("MCP request succeeded without a target")
	}
	if _, err := executeShellCommand("category create --aff-network-name Again"); err != nil {
		t.Fatal(err)
	}
}

func TestBoundDirectSyncStopsBeforeAnIncompleteTransfer(t *testing.T) {
	for _, tc := range []struct {
		name       string
		entity     string
		detailCode int
		detail     string
		want       string
	}{
		{"rotator copy", "rotators", http.StatusOK, `{"data":{"rules":[{"id":1}]}}`, "cannot copy rotators completely"},
		{"tracker copy", "trackers", http.StatusOK, `{"data":{"rules":[]}}`, "cannot copy trackers completely"},
		{"refused details", "aff-networks", http.StatusForbidden, `{"message":"fixture cannot read rotator"}`, "fixture cannot read rotator"},
		{"missing details", "aff-networks", http.StatusOK, `{"data":{}}`, "no readable rules"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			t.Cleanup(resetCommandState)
			var writes atomic.Int32
			fixture := func(source bool) *httptest.Server {
				return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
					if r.Method != http.MethodGet {
						writes.Add(1)
						http.Error(w, "unexpected fixture write", http.StatusBadRequest)
						return
					}
					switch {
					case r.URL.Path == "/api/versions":
						fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
					case r.URL.Path == "/api/v3/capabilities":
						fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, fixtureTargetID)
					case source && r.URL.Path == "/api/v3/rotators":
						fmt.Fprint(w, `{"data":[{"id":1,"name":"Fixture"}],"pagination":{"total":1,"limit":50,"offset":0}}`)
					case source && r.URL.Path == "/api/v3/rotators/1":
						w.WriteHeader(tc.detailCode)
						fmt.Fprint(w, tc.detail)
					case source && r.URL.Path == "/api/v3/trackers":
						fmt.Fprint(w, `{"data":[{"tracker_id":1,"tracker_id_public":"fixture"}],"pagination":{"total":1,"limit":50,"offset":0}}`)
					default:
						fmt.Fprint(w, `{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`)
					}
				}))
			}
			source, target := fixture(true), fixture(false)
			t.Cleanup(source.Close)
			t.Cleanup(target.Close)
			syncProfiles(t, source.URL, target.URL)
			pinFixture(t, target.URL)
			for _, flags := range [][]string{nil, {"--skip-errors"}} {
				args := append([]string{"sync", tc.entity, "--from", "source", "--to", "target"}, flags...)
				if _, _, err := executeCommand(args...); err == nil || !strings.Contains(err.Error(), tc.want) {
					t.Fatalf("wanted %q before transfer: %v", tc.want, err)
				}
			}
			if writes.Load() != 0 {
				t.Fatalf("incomplete discovery sent %d writes", writes.Load())
			}
		})
	}
}

func TestTaskTargetMismatchHintWinsOverCommandRetryHint(t *testing.T) {
	err := withHint(&api.APIError{Status: http.StatusConflict, Code: "task_target_mismatch"}, "Retry the advertiser update.")
	err = syncWriteFailure(err, "campaigns", "fixture", 2)
	if !strings.Contains(err.Error(), "campaigns[fixture] after 2 confirmed writes") {
		t.Fatalf("expected the stopped record and confirmed progress, got %v", err)
	}
	if hint := api.HintFor(err); !strings.Contains(hint, "Restore the approved profile") {
		t.Fatalf("expected the target recovery hint, got %q", hint)
	}
}

func TestTaskTargetMappedNetworkDoesNotCaptureANewAccount(t *testing.T) {
	for _, original := range []string{"Alpha", "Zulu"} {
		t.Run(original, func(t *testing.T) {
			t.Cleanup(resetCommandState)
			var drift, fixed, created, assigned atomic.Bool
			fixture := func(source bool) *httptest.Server {
				srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
					var payload map[string]any
					if r.Method != http.MethodGet {
						if source || r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
							t.Errorf("unexpected target %s", r.URL.Path)
						}
						if err := json.NewDecoder(r.Body).Decode(&payload); err != nil {
							t.Error(err)
						}
					}
					switch r.URL.Path {
					case "/api/versions":
						fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
					case "/api/v3/capabilities":
						fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, fixtureTargetID)
					case "/api/v3/ppc-networks/9":
						if r.Method != "PUT" || r.Header.Get("If-Match") != `"v2"` || payload["ppc_network_name"] != original || payload["ppc_network_platform"] != "" || fixed.Swap(true) {
							t.Errorf("unexpected repair %v", payload)
						}
						fmt.Fprint(w, `{"data":{"ppc_network_id":9}}`)
					case "/api/v3/ppc-networks":
						if r.Method == "POST" {
							if !fixed.Load() || created.Swap(true) || payload["ppc_network_name"] != "Beta" || payload["ppc_network_platform"] != nil {
								t.Errorf("unexpected create %v", payload)
							}
							fmt.Fprint(w, `{"data":{"ppc_network_id":10}}`)
							return
						}
						id, name, platform, second := 9, original, "", 10
						if source {
							id, second = 1, 2
						} else if drift.Load() && !fixed.Load() {
							name, platform = "Beta", "chatgpt_ads"
						}
						fmt.Fprintf(w, `{"data":[{"ppc_network_id":%d,"ppc_network_name":"%s","ppc_network_platform":"%s","etag":"\"v2\""}`, id, name, platform)
						if (source && drift.Load()) || (!source && created.Load()) {
							fmt.Fprintf(w, `,{"ppc_network_id":%d,"ppc_network_name":"Beta","ppc_network_platform":""}`, second)
						}
						fmt.Fprint(w, `]}`)
					case "/api/v3/ppc-accounts":
						switch {
						case r.Method == "POST":
							if scalarString(payload["ppc_network_id"]) != "10" || assigned.Swap(true) {
								t.Errorf("wrong or repeated assignment %v", payload)
							}
							fmt.Fprint(w, `{"data":{"ppc_account_id":30}}`)
						case source && drift.Load():
							fmt.Fprint(w, `{"data":[{"ppc_account_id":3,"ppc_network_id":2,"ppc_account_name":"New"}]}`)
						case !source && assigned.Load():
							fmt.Fprint(w, `{"data":[{"ppc_account_id":30,"ppc_network_id":10,"ppc_account_name":"New"}]}`)
						default:
							fmt.Fprint(w, `{"data":[]}`)
						}
					default:
						if r.Method != "GET" {
							t.Errorf("unexpected write %s", r.URL.Path)
						}
						fmt.Fprint(w, `{"data":[]}`)
					}
				}))
				t.Cleanup(srv.Close)
				return srv
			}
			src, dst := fixture(true), fixture(false)
			syncProfiles(t, src.URL, dst.URL)
			pinFixture(t, dst.URL)
			run := func(args ...string) {
				_, _, err := executeCommand(append(args, "--from", "source", "--to", "target")...)
				if err != nil {
					t.Fatal(err)
				}
			}
			run("sync", "all")
			drift.Store(true)
			run("re-sync", "--force-update")
			run("re-sync", "--force-update")
			if !fixed.Load() || !created.Load() || !assigned.Load() {
				t.Fatal("missing repair, new network or dependent account")
			}
			files, err := filepath.Glob(filepath.Join(syncstate.Dir(), "*.json"))
			if err != nil || len(files) != 1 {
				t.Fatalf("manifest %v: %v", files, err)
			}
			raw, err := os.ReadFile(files[0])
			if err != nil {
				t.Fatal(err)
			}
			var manifest syncstate.Manifest
			if err := json.Unmarshal(raw, &manifest); err != nil {
				t.Fatal(err)
			}
			for src, want := range map[string]string{"1": "9", "2": "10"} {
				if entry, ok := manifest.GetMapping("ppc-networks", src); !ok || entry.TargetID != want {
					t.Errorf("mapping %s: %+v", src, entry)
				}
			}
		})
	}
}

// A rename alone on the destination: a plain re-sync must not give the new
// source the mapped row, and the forced preview must resolve its planned parent.
func TestTaskTargetPlainResyncDoesNotCaptureARenamedMapping(t *testing.T) {
	for _, original := range []string{"Alpha", "Zulu"} {
		t.Run(original, func(t *testing.T) {
			t.Cleanup(resetCommandState)
			var drift, fixed, created, assigned, early, earlierEntity, missingVersion atomic.Bool
			fixture := func(source bool) *httptest.Server {
				srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
					var payload map[string]any
					if r.Method != http.MethodGet {
						if source || r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
							t.Errorf("unexpected target %s", r.URL.Path)
						}
						if err := json.NewDecoder(r.Body).Decode(&payload); err != nil {
							t.Error(err)
						}
					}
					switch r.URL.Path {
					case "/api/versions":
						fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
					case "/api/v3/capabilities":
						fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, fixtureTargetID)
					case "/api/v3/aff-networks":
						switch {
						case r.Method == "POST":
							if earlierEntity.Swap(true) || payload["aff_network_name"] != "Earlier category" {
								t.Errorf("unexpected earlier category %v", payload)
							}
							fmt.Fprint(w, `{"data":{"aff_network_id":401}}`)
						case source && drift.Load():
							fmt.Fprint(w, `{"data":[{"aff_network_id":400,"aff_network_name":"Earlier category"}]}`)
						case !source && earlierEntity.Load():
							fmt.Fprint(w, `{"data":[{"aff_network_id":401,"aff_network_name":"Earlier category"}]}`)
						default:
							fmt.Fprint(w, `{"data":[]}`)
						}
					case "/api/v3/ppc-networks/9":
						if r.Method != "PUT" || r.Header.Get("If-Match") != `"v2"` || payload["ppc_network_name"] != original || fixed.Swap(true) {
							t.Errorf("unexpected repair %v", payload)
						}
						fmt.Fprint(w, `{"data":{"ppc_network_id":9}}`)
					case "/api/v3/ppc-networks":
						if r.Method == "POST" {
							if payload["ppc_network_name"] == "Aardvark" {
								if !fixed.Load() || early.Swap(true) {
									t.Errorf("unexpected early create %v", payload)
								}
								fmt.Fprint(w, `{"data":{"ppc_network_id":11}}`)
								return
							}
							if !fixed.Load() || created.Swap(true) || payload["ppc_network_name"] != "Beta" {
								t.Errorf("unexpected create %v", payload)
							}
							fmt.Fprint(w, `{"data":{"ppc_network_id":10}}`)
							return
						}
						id, name, second, etag := 9, original, 10, `"v2"`
						if source {
							id, second = 1, 2
						} else if drift.Load() && !fixed.Load() {
							name = "Beta"
							if missingVersion.Load() {
								etag = ""
							}
						}
						fmt.Fprintf(w, `{"data":[{"ppc_network_id":%d,"ppc_network_name":"%s","ppc_network_platform":"","etag":%q}`, id, name, etag)
						if (source && drift.Load()) || (!source && created.Load()) {
							fmt.Fprintf(w, `,{"ppc_network_id":%d,"ppc_network_name":"Beta","ppc_network_platform":"","etag":"\"v1\""}`, second)
						}
						if source && drift.Load() {
							fmt.Fprint(w, `,{"ppc_network_id":4,"ppc_network_name":"Aardvark","ppc_network_platform":""}`)
						} else if !source && early.Load() {
							fmt.Fprint(w, `,{"ppc_network_id":11,"ppc_network_name":"Aardvark","ppc_network_platform":""}`)
						}
						fmt.Fprint(w, `]}`)
					case "/api/v3/ppc-accounts":
						switch {
						case r.Method == "POST":
							if scalarString(payload["ppc_network_id"]) != "10" || assigned.Swap(true) {
								t.Errorf("wrong or repeated assignment %v", payload)
							}
							fmt.Fprint(w, `{"data":{"ppc_account_id":30}}`)
						case source && drift.Load():
							fmt.Fprint(w, `{"data":[{"ppc_account_id":3,"ppc_network_id":2,"ppc_account_name":"New"}]}`)
						case !source && assigned.Load():
							fmt.Fprint(w, `{"data":[{"ppc_account_id":30,"ppc_network_id":10,"ppc_account_name":"New","etag":"\"v1\""}]}`)
						default:
							fmt.Fprint(w, `{"data":[]}`)
						}
					default:
						if r.Method != "GET" {
							t.Errorf("unexpected write %s", r.URL.Path)
						}
						fmt.Fprint(w, `{"data":[]}`)
					}
				}))
				t.Cleanup(srv.Close)
				return srv
			}
			src, dst := fixture(true), fixture(false)
			syncProfiles(t, src.URL, dst.URL)
			pinFixture(t, dst.URL)
			run := func(args ...string) error {
				_, _, err := executeCommand(append(args, "--from", "source", "--to", "target")...)
				return err
			}
			if err := run("sync", "all"); err != nil {
				t.Fatal(err)
			}
			files, err := filepath.Glob(filepath.Join(syncstate.Dir(), "*.json"))
			if err != nil || len(files) != 1 {
				t.Fatalf("manifest %v: %v", files, err)
			}
			before, err := os.ReadFile(files[0])
			if err != nil {
				t.Fatal(err)
			}
			assertUntouched := func() {
				t.Helper()
				if fixed.Load() || created.Load() || assigned.Load() || early.Load() || earlierEntity.Load() {
					t.Fatal("refusal or preview wrote to the destination")
				}
				after, err := os.ReadFile(files[0])
				if err != nil || string(after) != string(before) {
					t.Fatalf("refusal or preview changed the manifest: %v", err)
				}
			}
			drift.Store(true)
			if err := run("sync", "all"); err == nil || !strings.Contains(err.Error(), "which now has another name") && !strings.Contains(err.Error(), "is mapped to source 1, not 2") {
				t.Fatalf("plain sync all: %v", err)
			}
			assertUntouched()
			if err := run("sync", "all", "--force-update"); err == nil {
				t.Fatal("plain forced sync missed occupied mapping")
			}
			assertUntouched()
			if err := run("sync", "ppc-accounts"); err == nil || !strings.Contains(err.Error(), "which is mapped to source 1") {
				t.Fatalf("dependent-only sync: %v", err)
			}
			err = run("re-sync")
			if err == nil || !strings.Contains(err.Error(), `named "Beta" is mapped to source 1, not 2`) {
				t.Fatalf("plain re-sync: %v", err)
			}
			assertUntouched()
			missingVersion.Store(true)
			if err := run("re-sync", "--force-update"); err == nil || !strings.Contains(err.Error(), "did not supply a usable version") {
				t.Fatalf("force without a verified version: %v", err)
			}
			assertUntouched()
			missingVersion.Store(false)
			if err := run("re-sync", "--force-update", "--dry-run"); err != nil {
				t.Fatalf("forced preview: %v", err)
			}
			assertUntouched()
			for _, args := range [][]string{{"re-sync", "--force-update"}, {"re-sync", "--force-update"}, {"re-sync"}} {
				if err := run(args...); err != nil {
					t.Fatalf("%v: %v", args, err)
				}
			}
			if !fixed.Load() || !created.Load() || !assigned.Load() || !early.Load() || !earlierEntity.Load() {
				t.Fatal("missing repair, new network or dependent account")
			}
			raw, err := os.ReadFile(files[0])
			if err != nil {
				t.Fatal(err)
			}
			var manifest syncstate.Manifest
			if err := json.Unmarshal(raw, &manifest); err != nil {
				t.Fatal(err)
			}
			for src, want := range map[string]string{"1": "9", "2": "10", "4": "11"} {
				if entry, ok := manifest.GetMapping("ppc-networks", src); !ok || entry.TargetID != want {
					t.Errorf("mapping %s: %+v", src, entry)
				}
			}
			if entry, ok := manifest.GetMapping("ppc-accounts", "3"); !ok || entry.TargetID != "30" {
				t.Errorf("account mapping: %+v", entry)
			}
		})
	}
}

func TestTaskTargetSyncRefusesACampaignWithInstallLocalLinks(t *testing.T) {
	for _, field := range []string{"app_registration_id", "attribution_model_id"} {
		t.Run(field, func(t *testing.T) {
			t.Cleanup(resetCommandState)
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				if r.Method != http.MethodGet {
					t.Errorf("unexpected write %s %s", r.Method, r.URL.Path)
				}
				switch r.URL.Path {
				case "/api/versions":
					fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
				case "/api/v3/capabilities":
					fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, fixtureTargetID)
				case "/api/v3/campaigns":
					fmt.Fprintf(w, `{"data":[{"aff_campaign_id":5,"aff_campaign_name":"Trial","%s":7}]}`, field)
				default:
					fmt.Fprint(w, `{"data":[]}`)
				}
			}))
			t.Cleanup(srv.Close)
			syncProfiles(t, srv.URL, srv.URL)
			pinFixture(t, srv.URL)
			_, _, err := executeCommand("sync", "campaigns", "--from", "source", "--to", "target")
			if err == nil || !strings.Contains(err.Error(), field) {
				t.Fatalf("want a refusal naming %s, got %v", field, err)
			}
			_, _, err = executeCommand("sync", "campaigns", "--dry-run", "--from", "source", "--to", "target")
			if err == nil || !strings.Contains(err.Error(), field) {
				t.Errorf("preview should refuse campaign link %s, got %v", field, err)
			}
		})
	}
}

func TestTaskTargetImportStopsOnRefusalEvenWithSkipErrors(t *testing.T) {
	for _, mode := range []string{"server", "account changed", "staged refusal", "unconfirmed"} {
		t.Run(mode, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var posts, checks atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/versions":
					fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
				case "/api/v3/capabilities":
					account := 1
					if r.Header.Get("Cache-Control") == "no-cache" && checks.Add(1) == 2 && mode == "account changed" {
						account = 2
					}
					taskBatchReply(w, account)
				case "/api/v3/aff-networks":
					if r.Method != "POST" || r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						t.Errorf("unexpected import request %s", r.Method)
					}
					if posts.Add(1) == 2 && mode != "account changed" {
						if mode == "unconfirmed" {
							w.WriteHeader(307)
							return
						}
						w.WriteHeader(http.StatusConflict)
						fmt.Fprint(w, `{"status":409,"error":true,"code":"task_target_mismatch","message":"Task target changed"}`)
						return
					}
					if mode == "staged refusal" {
						w.WriteHeader(202)
						fmt.Fprint(w, `{"data":{"change_id":"chg_confirmed","status":"pending"}}`)
						return
					}
					fmt.Fprint(w, `{"data":{"aff_network_id":11}}`)
				default:
					t.Errorf("unexpected path %s", r.URL.Path)
				}
			}))
			t.Cleanup(srv.Close)
			writeTestConfig(t, tmp, srv.URL, "fixture-import-key")
			pinFixture(t, srv.URL)
			file := filepath.Join(tmp, "rows.json")
			if err := os.WriteFile(file, []byte(`[{"aff_network_name":"First"},{"aff_network_name":"Second"},{"aff_network_name":"Third"}]`), 0600); err != nil {
				t.Fatal(err)
			}
			args := []string{"import", "aff-networks", file, "--skip-errors", "--json"}
			if mode == "staged refusal" {
				args = append([]string{"--staged"}, args...)
			}
			_, _, err := executeCommand(args...)
			if mode == "staged refusal" && (err == nil || !strings.Contains(err.Error(), "chg_confirmed")) {
				t.Fatalf("missing proposal: %v", err)
			}
			wantPosts := int32(2)
			if mode == "account changed" {
				wantPosts = 1
			}
			if checks.Load() != 2 || posts.Load() != wantPosts || !api.IsTargetRefusal(err) || !strings.Contains(err.Error(), "record 2 of 3") {
				t.Fatalf("expected stop at second record, got checks=%d posts=%d err=%v", checks.Load(), posts.Load(), err)
			}
			hint := api.HintFor(err)
			if !strings.Contains(hint, "records 2 to 3") || (mode == "unconfirmed" && !strings.Contains(hint, "Verify whether record 2")) {
				t.Fatalf("lost import progress: %s", hint)
			}
			if exitCodeForError(err) != ExitValidation || !strings.Contains(hint, "Restore") || !strings.Contains(hint, "profile") || !strings.Contains(hint, "whoami") {
				t.Errorf("lost target refusal: exit=%d hint=%q", exitCodeForError(err), api.HintFor(err))
			}
		})
	}
}

func TestTaskTargetSyncPreservesCampaignLinks(t *testing.T) {
	for _, command := range []string{"sync", "re-sync"} {
		t.Run(command, func(t *testing.T) {
			t.Cleanup(resetCommandState)
			var edit atomic.Bool
			var writes atomic.Int32
			fixture := func(source bool) *httptest.Server {
				srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
					switch r.URL.Path {
					case "/api/versions":
						fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
					case "/api/v3/capabilities":
						fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, fixtureTargetID)
					case "/api/v3/campaigns":
						row := map[string]any{"aff_campaign_id": 5, "aff_campaign_name": "Trial", "aff_campaign_url": "https://shop.example.com/trial", "etag": "v1", "app_registration_id": nil, "attribution_model_id": nil}
						if !source {
							row["aff_campaign_id"], row["app_registration_id"], row["attribution_model_id"] = 8, 16, 17
						} else if edit.Load() {
							row["aff_campaign_url"] = "https://shop.example.com/new"
						}
						json.NewEncoder(w).Encode(map[string]any{"data": []any{row}})
					case "/api/v3/campaigns/8":
						writes.Add(1)
						var body map[string]any
						if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
							t.Error(err)
						}
						if source || r.Method != "PUT" || r.Header.Get("If-Match") != "v1" || body["aff_campaign_url"] != "https://shop.example.com/new" {
							t.Errorf("unexpected campaign update %v", body)
						}
						for _, field := range []string{"app_registration_id", "attribution_model_id"} {
							if _, found := body[field]; found {
								t.Errorf("campaign update included destination link %s", field)
							}
						}
						fmt.Fprint(w, `{"data":{"aff_campaign_id":8}}`)
					default:
						fmt.Fprint(w, `{"data":[]}`)
					}
				}))
				t.Cleanup(srv.Close)
				return srv
			}
			src, dst := fixture(true), fixture(false)
			syncProfiles(t, src.URL, dst.URL)
			pinFixture(t, dst.URL)
			run := func(args ...string) {
				t.Helper()
				if _, _, err := executeCommand(append(args, "--from", "source", "--to", "target")...); err != nil {
					t.Fatal(err)
				}
			}
			run("sync", "campaigns")
			args := []string{command, "--force-update"}
			if command == "sync" {
				args = append(args, "campaigns")
			}
			run(args...)
			if writes.Load() != 0 {
				t.Errorf("local links alone caused %d updates", writes.Load())
			}
			edit.Store(true)
			run(append(args, "--dry-run")...)
			run(args...)
			if writes.Load() != 1 {
				t.Errorf("expected just the portable change, got %d writes", writes.Load())
			}
		})
	}
}

func TestTaskTargetMappedRenameProgress(t *testing.T) {
	for _, stop := range []string{"preflight", "redirect", "success"} {
		t.Run(stop, func(t *testing.T) {
			t.Cleanup(resetCommandState)
			var drift atomic.Bool
			var writes atomic.Int32
			fixture := func(source bool) *httptest.Server {
				srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
					switch r.URL.Path {
					case "/api/versions":
						fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
					case "/api/v3/capabilities":
						account := 1
						if !source && stop == "preflight" && writes.Load() == 1 {
							account = 2
						}
						taskBatchReply(w, account)
					case "/api/v3/ppc-networks":
						var rows []map[string]any
						for i, name := range []string{"Alpha", "Bravo", "Charlie"} {
							platform := "chatgpt_ads"
							if !source && drift.Load() {
								name += " previous"
								platform = ""
							}
							rows = append(rows, map[string]any{"ppc_network_id": i + 1, "ppc_network_name": name, "ppc_network_platform": platform, "etag": `"v2"`})
						}
						json.NewEncoder(w).Encode(map[string]any{"data": rows})
					case "/api/v3/ppc-networks/1", "/api/v3/ppc-networks/2", "/api/v3/ppc-networks/3":
						if source || r.Method != "PUT" || !drift.Load() {
							t.Errorf("unexpected write %s", r.URL.Path)
						}
						n := writes.Add(1)
						if n == 2 && stop == "redirect" {
							w.WriteHeader(http.StatusTemporaryRedirect)
							return
						}
						fmt.Fprintf(w, `{"data":{"ppc_network_id":%d}}`, n)
					default:
						if r.Method != "GET" {
							t.Errorf("unexpected %s %s", r.Method, r.URL.Path)
						}
						fmt.Fprint(w, `{"data":[]}`)
					}
				}))
				t.Cleanup(srv.Close)
				return srv
			}
			src, dst := fixture(true), fixture(false)
			syncProfiles(t, src.URL, dst.URL)
			pinFixture(t, dst.URL)
			if _, _, err := executeCommand("sync", "all", "--from", "source", "--to", "target"); err != nil {
				t.Fatal(err)
			}
			files, err := filepath.Glob(filepath.Join(syncstate.Dir(), "*.json"))
			if err != nil || len(files) != 1 {
				t.Fatalf("manifest %v: %v", files, err)
			}
			before, err := os.ReadFile(files[0])
			if err != nil {
				t.Fatal(err)
			}
			drift.Store(true)
			_, stderr, code := runAsMain("re-sync", "--force-update", "--from", "source", "--to", "target", "--json")
			if stop == "success" {
				if code != 0 || writes.Load() != 3 {
					t.Fatalf("writes=%d err=%s", writes.Load(), stderr)
				}
				return
			}
			want, count := "refused", int32(1)
			if stop == "redirect" {
				want, count = "unconfirmed", 2
			}
			var e struct {
				Error struct {
					Stop    string `json:"task_target_stop"`
					Message string
				}
			}
			if code != ExitValidation || json.Unmarshal([]byte(stderr), &e) != nil || e.Error.Stop != want || writes.Load() != count ||
				!strings.Contains(e.Error.Message, "ppc-networks[2]") || !strings.Contains(e.Error.Message, "1 confirmed write") ||
				!strings.Contains(e.Error.Message, "no new manifest") {
				t.Fatalf("writes=%d exit=%d err=%s", writes.Load(), code, stderr)
			}
			after, err := os.ReadFile(files[0])
			if err != nil || string(after) != string(before) {
				t.Fatal("changed the manifest on a target stop")
			}
		})
	}
}
