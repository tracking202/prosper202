package cmd

import (
	"crypto/sha256"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
)

// A pinned diff binds both profiles as a pinned sync does and compares on
// this machine: the source's sync/plan names neither end's account.
func TestPinnedDiffBindsBothEndsAndSkipsTheServerPlan(t *testing.T) {
	tmp := t.TempDir()
	setTestHome(t, tmp)
	t.Cleanup(resetCommandState)
	var plans atomic.Int32
	install := func() *httptest.Server {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			switch {
			case r.URL.Path == "/api/versions":
				fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
			case r.URL.Path == "/api/v3/capabilities":
				fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"},"sync_features":{"sync_plan":true}}}`, fixtureTargetID)
			case strings.HasSuffix(r.URL.Path, "/sync/plan"):
				plans.Add(1)
				fmt.Fprint(w, `{"data":{"entity":"aff-networks"}}`)
			default:
				fmt.Fprint(w, `{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`)
			}
		}))
		t.Cleanup(srv.Close)
		return srv
	}
	source, target := install(), install()
	writeTestConfigWithProfiles(t, tmp, "source", map[string]map[string]interface{}{
		"source": {"url": source.URL, "api_key": "source-key-123456"},
		"target": {"url": target.URL, "api_key": "target-key-123456"},
	})
	pin := func(server *httptest.Server) string {
		return fmt.Sprintf("v1.1.%x", sha256.Sum256([]byte(server.URL+"\x00"+fixtureTargetID)))
	}
	diffArgs := []string{"diff", "aff-networks", "--from", "source", "--to", "target", "--json"}

	if _, _, err := executeCommand(append([]string{"--task-target", pin(source)}, diffArgs...)...); err == nil || !strings.Contains(err.Error(), "task_target_mismatch") {
		t.Fatalf("a source approval must not vouch for the destination of a diff: %v", err)
	}
	if n := plans.Load(); n != 0 {
		t.Fatalf("%d sync/plan requests on a refused pinned diff, want 0", n)
	}
	if out, _, err := executeCommand(append([]string{"--task-target", pin(target)}, diffArgs...)...); err != nil {
		t.Fatalf("pinned diff on the approved destination: %s %v", out, err)
	}
	if n := plans.Load(); n != 0 {
		t.Fatalf("%d sync/plan requests on a pinned diff, want 0", n)
	}
	if _, _, err := executeCommand(diffArgs...); err != nil {
		t.Fatalf("unpinned diff: %v", err)
	}
	if n := plans.Load(); n != 1 {
		t.Fatalf("unpinned diff asked sync/plan %d times, want 1", n)
	}

	// A diff only reads: an agent without a pin compares as discovery does
	// instead of being asked for an approval no write needs.
	t.Setenv(agentEnvVars[0], "1")
	if out, _, err := executeCommand(diffArgs...); err != nil {
		t.Fatalf("unpinned diff in agent mode: %s %v", out, err)
	}
	if n := plans.Load(); n != 1 {
		t.Fatalf("agent-mode diff asked sync/plan %d times, want 1: the plan is a POST", n)
	}
}
