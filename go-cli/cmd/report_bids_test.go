package cmd

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
)

func TestTargetBidsCommandsRequireOneProfile(t *testing.T) {
	var activeRequests, selectedRequests atomic.Int32
	active := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		activeRequests.Add(1)
		_, _ = w.Write([]byte(`{"data":{"result":{}}}`))
	}))
	defer active.Close()
	selected := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		selectedRequests.Add(1)
		_, _ = w.Write([]byte(`{"data":{"result":{}}}`))
	}))
	defer selected.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfigWithProfiles(t, tmp, "active", map[string]map[string]interface{}{
		"active":   {"url": active.URL, "api_key": "active-key"},
		"selected": {"url": selected.URL, "api_key": "selected-key"},
	})

	tests := []struct {
		name string
		args []string
	}{
		{"report", []string{"report", "bids", "--aff-campaign-id", "12"}},
		{"get", []string{"campaign", "economics", "get", "12"}},
		{"set", []string{"campaign", "economics", "set", "12", "--order-value", "49"}},
	}
	for _, tc := range tests {
		t.Run(tc.name, func(t *testing.T) {
			_, _, err := executeCommand(append(tc.args, "--group", "clients", "--json")...)
			if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--profile") {
				t.Errorf("expected a validation error with single-profile guidance, got %v", err)
			}
		})
	}
	if activeRequests.Load() != 0 || selectedRequests.Load() != 0 {
		t.Fatalf("a refused group call reached an install: active %d, selected %d", activeRequests.Load(), selectedRequests.Load())
	}

	for _, tc := range tests {
		_, _, err := executeCommand(append(tc.args, "--profile", "selected", "--json")...)
		if err != nil {
			t.Fatalf("%s on a named profile: %v", tc.name, err)
		}
	}
	if activeRequests.Load() != 0 || selectedRequests.Load() != int32(len(tests)) {
		t.Fatalf("unexpected profile routing: active %d, selected %d", activeRequests.Load(), selectedRequests.Load())
	}
}

func TestTargetBidsTableShowsMaximumCustomerAndPlatformBids(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"data":{"currency":"USD","result":{"target_cpa":6,"max_cpa":8},` +
			`"platforms":[{"name":"Google Search","target_cpc":1.4,"max_cpc":2,"target_cpm":7,"max_cpm":10}]}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	out, stderr, err := executeCommand("report", "bids", "--aff-campaign-id", "12")
	if err != nil {
		t.Fatalf("report bids: %v\n%s", err, stderr)
	}
	for _, want := range []string{"Most to pay per customer", "Most to bid per click on Google Search", "CPM 10"} {
		if !strings.Contains(out, want) {
			t.Errorf("table omits %q:\n%s", want, out)
		}
	}
}
