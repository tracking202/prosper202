package cmd

import (
	"fmt"
	"net/http"
	"net/http/httptest"
	"sync/atomic"
	"testing"

	"p202/internal/api"
)

// An exec child is labelled with the profile exec gave it. Nothing inside it
// (a flag, a shell body, `use`) may run a command under another profile, and
// a script that would is refused before its first write.
func TestExecChildKeepsItsAssignedProfile(t *testing.T) {
	capable := newShellCapableServer(t)
	defer capable.Close()
	var writes int32
	counting := func() *httptest.Server {
		return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			if r.Method != http.MethodGet && r.Method != http.MethodHead {
				atomic.AddInt32(&writes, 1)
			}
			capable.Config.Handler.ServeHTTP(w, r)
		}))
	}
	source, target := counting(), counting()
	defer source.Close()
	defer target.Close()

	scripts := map[string]string{
		"trailing flag":   "category create --aff-network-name Spring; category create --aff-network-name Spring --profile source",
		"inline flag":     "category create --aff-network-name Spring; category create --aff-network-name Spring --profile=source",
		"use builtin":     "category create --aff-network-name Spring; use source; category create --aff-network-name Spring",
		"group flag":      "category create --aff-network-name Spring; category create --aff-network-name Spring --group all",
		"nested exec":     "exec --profiles source -- category create --aff-network-name Spring",
		"assignment form": "category create --aff-network-name Spring; $c = category create --aff-network-name Spring --profile source",
		"sync to flag":    "category create --aff-network-name Spring; sync aff-networks --from target --to source",
		"sync target=":    "category create --aff-network-name Spring; sync aff-networks --target=source",
		"diff source":     "category create --aff-network-name Spring; --json diff campaigns --source source --to target",
		"sync status":     "category create --aff-network-name Spring; sync status --from source --to target",
		"sync history":    "category create --aff-network-name Spring; sync history --from source --to target",
		"glued assign":    "category create --aff-network-name Spring; $c=report summary --profiles source",
		"glued sync":      "category create --aff-network-name Spring; $c=sync campaigns --from source --to target",
	}
	for name, script := range scripts {
		t.Run(name, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			writeTestConfigWithProfiles(t, tmp, "target", map[string]map[string]interface{}{
				"source": {"url": source.URL, "api_key": "source-key-12345678"},
				"target": {"url": target.URL, "api_key": "target-key-12345678"},
			})
			t.Setenv(execProfileEnv, "target")
			atomic.StoreInt32(&writes, 0)

			_, _, err := executeCommand("--profile", "target", "shell", "-c", script)
			if !api.IsTargetRefusal(err) {
				t.Fatalf("want a task target refusal, got %v", err)
			}
			if n := atomic.LoadInt32(&writes); n != 0 {
				t.Fatalf("%d writes sent before the refusal, want 0", n)
			}
		})
	}

	t.Run("direct flag", func(t *testing.T) {
		tmp := t.TempDir()
		setTestHome(t, tmp)
		writeTestConfigWithProfiles(t, tmp, "target", map[string]map[string]interface{}{
			"source": {"url": source.URL, "api_key": "source-key-12345678"},
			"target": {"url": target.URL, "api_key": "target-key-12345678"},
		})
		t.Setenv(execProfileEnv, "target")
		atomic.StoreInt32(&writes, 0)
		_, _, err := executeCommand("--profile", "source", "category", "create", "--aff-network-name", "Spring")
		if !api.IsTargetRefusal(err) {
			t.Fatalf("want a task target refusal, got %v", err)
		}
		if n := atomic.LoadInt32(&writes); n != 0 {
			t.Fatalf("%d writes sent, want 0", n)
		}
	})

	// Reached without the script pre-scan: the refusal comes from profile
	// resolution, which every named-profile client passes through.
	endpointCalls := map[string][]string{
		"sync --to":         {"--profile", "target", "sync", "aff-networks", "--from", "target", "--to", "source"},
		"sync --source":     {"--profile", "target", "sync", "aff-networks", "--source", "source", "--target", "target"},
		"diff --from":       {"--profile", "target", "diff", "campaigns", "--from", "source", "--to", "target"},
		"report --profiles": {"--profile", "target", "report", "summary", "--profiles", "source,target"},
		"sync history":      {"--profile", "target", "sync", "history", "--from", "source", "--to", "target"},
		"sync status":       {"--profile", "target", "sync", "status", "--from", "source", "--to", "target"},
	}
	for name, argv := range endpointCalls {
		t.Run(name, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			writeTestConfigWithProfiles(t, tmp, "target", map[string]map[string]interface{}{
				"source": {"url": source.URL, "api_key": "source-key-12345678"},
				"target": {"url": target.URL, "api_key": "target-key-12345678"},
			})
			t.Setenv(execProfileEnv, "target")
			atomic.StoreInt32(&writes, 0)
			_, _, err := executeCommand(argv...)
			if !api.IsTargetRefusal(err) {
				t.Fatalf("want a task target refusal, got %v", err)
			}
			if n := atomic.LoadInt32(&writes); n != 0 {
				t.Fatalf("%d writes sent, want 0", n)
			}
		})
	}

	t.Run("--to elsewhere is not a profile", func(t *testing.T) {
		t.Setenv(execProfileEnv, "target")
		if err := refuseExecScriptProfileChange([]string{"campaign update 5 --to source", "$x = p202 --json report summary --target source"}); err != nil {
			t.Fatalf("a non-sync --to/--target was read as a profile: %v", err)
		}
	})

	t.Run("assigned profile runs", func(t *testing.T) {
		tmp := t.TempDir()
		setTestHome(t, tmp)
		writeTestConfigWithProfiles(t, tmp, "target", map[string]map[string]interface{}{
			"source": {"url": source.URL, "api_key": "source-key-12345678"},
			"target": {"url": target.URL, "api_key": "target-key-12345678"},
		})
		t.Setenv(execProfileEnv, "target")
		if _, _, err := executeCommand("--profile", "target", "shell", "-c", "use target; system health --profile target"); err != nil {
			t.Fatalf("the assigned profile was refused: %v", err)
		}
	})
}

// The reviewer's shape through real child processes: the target child's
// trailing --profile source must not write to source under target's label.
func TestExecChildrenRefuseANestedProfileThroughTheProcessBoundary(t *testing.T) {
	capable := newShellCapableServer(t)
	defer capable.Close()
	var sourceWrites, targetWrites int32
	counting := func(n *int32) *httptest.Server {
		return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			if r.Method != http.MethodGet && r.Method != http.MethodHead {
				atomic.AddInt32(n, 1)
			}
			capable.Config.Handler.ServeHTTP(w, r)
		}))
	}
	source, target := counting(&sourceWrites), counting(&targetWrites)
	defer source.Close()
	defer target.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfigWithProfiles(t, tmp, "source", map[string]map[string]interface{}{
		"source": {"url": source.URL, "api_key": "source-key-12345678"},
		"target": {"url": target.URL, "api_key": "target-key-12345678"},
	})
	t.Setenv(mcpTestChildEnv, "1")
	_, _, err := executeCommand("exec", "--profiles", "source,target", "--", "shell", "-c",
		"category create --aff-network-name Spring --profile source")
	if err == nil {
		t.Fatal("exec reported success although the target child selected source")
	}
	if s, tw := atomic.LoadInt32(&sourceWrites), atomic.LoadInt32(&targetWrites); s != 1 || tw != 0 {
		t.Fatalf("source writes %d, target writes %d; want 1 and 0", s, tw)
	}
}

// The second reviewer's shape: sync's own --to inside a target child must
// not write to source under target's label. The control shows the same sync
// outside exec does write to source, so the zero below is a refusal.
func TestExecChildRefusesSyncToAnotherProfileThroughTheProcessBoundary(t *testing.T) {
	var sourceWrites, targetWrites int32
	install := func(lists bool, n *int32) *httptest.Server {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			switch {
			case r.URL.Path == "/api/versions":
				fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
			case r.URL.Path == "/api/v3/capabilities":
				fmt.Fprint(w, `{"data":{}}`)
			case r.Method != http.MethodGet && r.Method != http.MethodHead:
				atomic.AddInt32(n, 1)
				fmt.Fprint(w, `{"data":{"aff_network_id":88,"aff_network_name":"Net A"}}`)
			case lists && r.URL.Path == "/api/v3/aff-networks":
				fmt.Fprint(w, `{"data":[{"aff_network_id":1,"aff_network_name":"Net A"}],"pagination":{"total":1,"limit":50,"offset":0}}`)
			default:
				fmt.Fprint(w, `{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`)
			}
		}))
		t.Cleanup(srv.Close)
		return srv
	}
	source, target := install(false, &sourceWrites), install(true, &targetWrites)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfigWithProfiles(t, tmp, "source", map[string]map[string]interface{}{
		"source": {"url": source.URL, "api_key": "source-key-12345678"},
		"target": {"url": target.URL, "api_key": "target-key-12345678"},
	})
	if _, _, err := executeCommand("sync", "aff-networks", "--from", "target", "--to", "source"); err != nil {
		t.Fatalf("control sync failed: %v", err)
	}
	if n := atomic.LoadInt32(&sourceWrites); n != 1 {
		t.Fatalf("control sync wrote %d records to source, want 1", n)
	}
	atomic.StoreInt32(&sourceWrites, 0)

	t.Setenv(mcpTestChildEnv, "1")
	_, _, err := executeCommand("exec", "--profiles", "target", "--json", "--", "sync", "aff-networks", "--from", "target", "--to", "source")
	if err == nil {
		t.Fatal("exec reported success although the target child synced to source")
	}
	if s, tw := atomic.LoadInt32(&sourceWrites), atomic.LoadInt32(&targetWrites); s != 0 || tw != 0 {
		t.Fatalf("source writes %d, target writes %d; want 0 and 0", s, tw)
	}
}
