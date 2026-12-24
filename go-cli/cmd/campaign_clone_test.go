package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
)

type cloneRequest struct {
	Line string // METHOD path?query
	Key  string
	Body map[string]interface{}
}

// cloneServer answers campaign 9: with POST /campaigns/9/clone, or, from
// before that route, with the router's bare 404 for it.
func cloneServer(t *testing.T, hasRoute bool) *[]cloneRequest {
	t.Helper()
	var got []cloneRequest
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		var body map[string]interface{}
		if len(raw) > 0 {
			if err := json.Unmarshal(raw, &body); err != nil {
				t.Errorf("body %q: %v", raw, err)
			}
		}
		if r.URL.Path != "/api/versions" {
			got = append(got, cloneRequest{r.Method + " " + r.URL.RequestURI(), r.Header.Get("Idempotency-Key"), body})
		}
		answer := func(status int, text string) {
			w.WriteHeader(status)
			_, _ = io.WriteString(w, text)
		}
		switch {
		case r.URL.Path == "/api/versions":
			answer(200, `{"data":{"preferred":"v3","supported":["v3"]}}`)
		case hasRoute && r.Method == "POST" && r.URL.Path == "/api/v3/campaigns/9/clone":
			answer(201, `{"data":{"aff_campaign_id":10,"aff_campaign_name":"Base Campaign (Clone)"}}`)
		case hasRoute && r.Method == "POST":
			answer(404, `{"error":true,"message":"Campaign 8 not found","status":404,"code":"not_found"}`)
		case !hasRoute && r.Method == "GET" && r.URL.Path == "/api/v3/campaigns/9":
			answer(200, `{"data":{"aff_campaign_id":9,"aff_campaign_name":"Base Campaign","aff_campaign_url":"https://offer.example","aff_network_id":4}}`)
		case !hasRoute && r.Method == "POST" && r.URL.Path == "/api/v3/campaigns":
			answer(201, `{"data":{"aff_campaign_id":10,"aff_campaign_name":"Base Campaign (Clone)"}}`)
		default:
			answer(404, `{"error":true,"message":"Not found","status":404}`)
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return &got
}

func TestCampaignCloneIsOneRequest(t *testing.T) {
	got := cloneServer(t, true)
	stdout, _, err := executeCommand("campaign", "clone", "9", "--json", "--idempotency-key", "k1")
	if err != nil {
		t.Fatalf("campaign clone: %v", err)
	}
	if !strings.Contains(stdout, `"aff_campaign_id": 10`) {
		t.Errorf("stdout %q does not show the clone", stdout)
	}
	if want := []cloneRequest{{"POST /api/v3/campaigns/9/clone", "k1", map[string]interface{}{}}}; !reflect.DeepEqual(*got, want) {
		t.Errorf("sent %v, want %v", *got, want)
	}
}

func TestCampaignCloneSendsTheNameAndTheDryRun(t *testing.T) {
	got := cloneServer(t, true)
	if _, _, err := executeCommand("campaign", "clone", "9", "--name=Custom Clone", "--dry-run"); err != nil {
		t.Fatalf("campaign clone --dry-run: %v", err)
	}
	if want := []cloneRequest{{"POST /api/v3/campaigns/9/clone?dry_run=1", "", map[string]interface{}{"aff_campaign_name": "Custom Clone"}}}; !reflect.DeepEqual(*got, want) {
		t.Errorf("sent %v, want %v", *got, want)
	}
}

func TestCampaignCloneComposesOnAServerWithoutTheRoute(t *testing.T) {
	for name, want := range map[string]string{"": "Base Campaign (Clone)", "Custom Clone": "Custom Clone"} {
		got := cloneServer(t, false)
		args := []string{"campaign", "clone", "9", "--idempotency-key", "k2"}
		if name != "" {
			args = append(args, "--name="+name)
		}
		if _, _, err := executeCommand(args...); err != nil {
			t.Fatalf("campaign clone --name=%q: %v", name, err)
		}
		last := (*got)[len(*got)-1]
		body := map[string]interface{}{"aff_campaign_name": want, "aff_campaign_url": "https://offer.example", "aff_network_id": float64(4)}
		if last.Line != "POST /api/v3/campaigns" || last.Key != "k2" || !reflect.DeepEqual(last.Body, body) {
			t.Errorf("--name=%q created with %v, want %v under k2", name, last, body)
		}
	}
}

func TestCampaignCloneDryRunNeverCreates(t *testing.T) {
	got := cloneServer(t, false)
	_, _, err := executeCommand("campaign", "clone", "9", "--dry-run")
	if err == nil || !strings.Contains(hintFor(err), campaignCloneRoute) {
		t.Fatalf("err %v, hint %q: want the release the preview came in", err, hintFor(err))
	}
	for _, r := range *got {
		if !strings.Contains(r.Line, "dry_run=1") {
			t.Errorf("a dry run sent %s", r.Line)
		}
	}
}

func TestCampaignCloneFailuresSayWhatToDo(t *testing.T) {
	got := cloneServer(t, true)
	_, _, err := executeCommand("campaign", "clone", "8")
	if err == nil || !strings.Contains(err.Error(), "Campaign 8 not found") || !strings.Contains(hintFor(err), "campaign list") {
		t.Errorf("a campaign that is not there: err %v, hint %q", err, hintFor(err))
	}
	if len(*got) != 1 {
		t.Errorf("sent %v; the server has the route, so nothing is composed", *got)
	}
	_, _, err = executeCommand("campaign", "clone", "8x")
	if err == nil || exitCodeForError(err) != 1 || !strings.Contains(hintFor(err), "campaign list") {
		t.Errorf("an id that is not one: err %v, exit %d, hint %q", err, exitCodeForError(err), hintFor(err))
	}
	if len(*got) != 1 {
		t.Errorf("a refused id sent %v", *got)
	}
}
