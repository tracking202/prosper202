package cmd

import (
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
