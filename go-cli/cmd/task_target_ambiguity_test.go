package cmd

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"

	"p202/internal/syncstate"
)

func ambiguityFixture(t *testing.T, campaigns, pages, networks string) *httptest.Server {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet {
			t.Errorf("unexpected write %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusInternalServerError)
			return
		}
		switch r.URL.Path {
		case "/api/versions":
			fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
		case "/api/v3/capabilities":
			fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, fixtureTargetID)
		case "/api/v3/aff-networks":
			fmt.Fprintf(w, `{"data":%s}`, networks)
		case "/api/v3/campaigns":
			fmt.Fprintf(w, `{"data":%s}`, campaigns)
		case "/api/v3/landing-pages":
			fmt.Fprintf(w, `{"data":%s}`, pages)
		default:
			fmt.Fprint(w, `{"data":[]}`)
		}
	}))
	t.Cleanup(srv.Close)
	return srv
}

// Names are not unique, so a bound sync refuses a name two rows share in the
// selected entity or a parent it references, on either side, before writing.
func TestTaskTargetSyncRefusesAmbiguousNames(t *testing.T) {
	two := `[{"aff_campaign_id":%d,"aff_campaign_name":"Spring"},{"aff_campaign_id":%d,"aff_campaign_name":"Spring"}]`
	one := `[{"aff_campaign_id":11,"aff_campaign_name":"Spring"}]`
	twoPages := `[{"landing_page_id":1,"aff_campaign_id":11,"landing_page_url":"https://a.example.com/"},{"landing_page_id":2,"aff_campaign_id":12,"landing_page_url":"https://b.example.com/"}]`
	onePage := `[{"landing_page_id":1,"aff_campaign_id":11,"landing_page_url":"https://a.example.com/"}]`
	cases := []struct {
		name, entity, side                      string
		sourceCampaigns, targetCampaigns, pages string
		args                                    []string
	}{
		{"source parents in id order", "landing-pages", "source", fmt.Sprintf(two, 11, 12), fmt.Sprintf(two, 51, 52), twoPages, nil},
		{"source parents in reverse order", "landing-pages", "source", fmt.Sprintf(two, 12, 11), fmt.Sprintf(two, 52, 51), twoPages, nil},
		{"destination parents only", "landing-pages", "destination", one, fmt.Sprintf(two, 51, 52), onePage, nil},
		{"destination parents in reverse order", "landing-pages", "destination", one, fmt.Sprintf(two, 52, 51), onePage, nil},
		{"preview", "landing-pages", "destination", one, fmt.Sprintf(two, 51, 52), onePage, []string{"--dry-run"}},
		{"re-sync", "", "destination", one, fmt.Sprintf(two, 51, 52), onePage, nil},
		{"forced update of the parent", "campaigns", "destination", one, fmt.Sprintf(two, 51, 52), `[]`, []string{"--force-update"}},
		{"skip-errors over all", "all", "source", fmt.Sprintf(two, 11, 12), one, twoPages, []string{"--skip-errors"}},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			t.Cleanup(resetCommandState)
			src := ambiguityFixture(t, tc.sourceCampaigns, tc.pages, `[]`)
			dst := ambiguityFixture(t, tc.targetCampaigns, `[]`, `[]`)
			syncProfiles(t, src.URL, dst.URL)
			pinFixture(t, dst.URL)
			args := []string{"re-sync", "--from", "source", "--to", "target"}
			if tc.entity != "" {
				args = append([]string{"sync", tc.entity}, args[1:]...)
			}
			args = append(args, tc.args...)
			_, _, err := executeCommand(args...)
			want := "campaigns[Spring]: 2 records on the " + tc.side
			if err == nil || !strings.Contains(err.Error(), want) {
				t.Fatalf("want a refusal containing %q, got %v", want, err)
			}
		})
	}
}

// A name shared only by destination rows the source does not name is a match
// nobody makes, so it does not stop a bound sync.
func TestTaskTargetSyncIgnoresDuplicatesTheSourceDoesNotName(t *testing.T) {
	t.Cleanup(resetCommandState)
	src := ambiguityFixture(t, `[{"aff_campaign_id":11,"aff_campaign_name":"Summer"}]`, `[]`, `[]`)
	dst := ambiguityFixture(t, `[{"aff_campaign_id":51,"aff_campaign_name":"Spring"},{"aff_campaign_id":52,"aff_campaign_name":"Spring"},{"aff_campaign_id":53,"aff_campaign_name":"Summer"}]`, `[]`, `[]`)
	syncProfiles(t, src.URL, dst.URL)
	pinFixture(t, dst.URL)
	for _, args := range [][]string{{"sync", "campaigns", "--dry-run"}, {"re-sync"}, {"re-sync", "--force-update"}} {
		if _, _, err := executeCommand(append(args, "--from", "source", "--to", "target")...); err != nil {
			t.Fatalf("unrelated duplicates stopped %v: %v", args, err)
		}
	}
}

func TestTaskTargetSyncRefusesLocalDNIAndKeepsDestinationLink(t *testing.T) {
	t.Cleanup(resetCommandState)
	var linkedSource, renamed, destinationExists atomic.Bool
	var creates, updates atomic.Int32
	linkedSource.Store(true)
	fixture := func(source bool) *httptest.Server {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			switch {
			case r.URL.Path == "/api/versions":
				fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
			case r.URL.Path == "/api/v3/capabilities":
				fmt.Fprintf(w, `{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, fixtureTargetID)
			case r.URL.Path == "/api/v3/aff-networks" && r.Method == http.MethodPost:
				creates.Add(1)
				t.Errorf("unexpected category create")
				w.WriteHeader(http.StatusConflict)
			case r.URL.Path == "/api/v3/aff-networks/9" && r.Method == http.MethodPut:
				updates.Add(1)
				var payload map[string]any
				if err := json.NewDecoder(r.Body).Decode(&payload); err != nil {
					t.Error(err)
				}
				if _, present := payload["dni_network_id"]; present || payload["aff_network_name"] != "Renamed" ||
					r.Header.Get("If-Match") != `"v2"` || r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
					t.Errorf("unexpected category update: %v (version %q)", payload, r.Header.Get("If-Match"))
				}
				fmt.Fprint(w, `{"data":{"aff_network_id":9,"aff_network_name":"Renamed","dni_network_id":2}}`)
			case r.URL.Path == "/api/v3/aff-networks":
				if source {
					name := "Shared"
					if renamed.Load() {
						name = "Renamed"
					}
					dni := "null"
					if linkedSource.Load() {
						dni = "7"
					}
					fmt.Fprintf(w, `{"data":[{"aff_network_id":1,"aff_network_name":%q,"dni_network_id":%s}]}`, name, dni)
				} else if destinationExists.Load() {
					fmt.Fprint(w, `{"data":[{"aff_network_id":9,"aff_network_name":"Shared","dni_network_id":2,"etag":"\"v2\""}]}`)
				} else {
					fmt.Fprint(w, `{"data":[]}`)
				}
			default:
				if r.Method != http.MethodGet {
					t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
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
	requireDNIRefusal := func(args ...string) {
		t.Helper()
		if err := run(args...); err == nil || !strings.Contains(err.Error(), "dni_network_id") {
			t.Fatalf("%v: wanted DNI refusal, got %v", args, err)
		}
		if creates.Load() != 0 || updates.Load() != 0 {
			t.Fatal("DNI refusal wrote to destination")
		}
	}

	requireDNIRefusal("sync", "aff-networks")
	requireDNIRefusal("sync", "aff-networks", "--dry-run")
	pattern := filepath.Join(syncstate.Dir(), "*.json")
	if files, err := filepath.Glob(pattern); err != nil || len(files) != 0 {
		t.Fatalf("DNI refusal recorded a manifest: %v, %v", files, err)
	}

	linkedSource.Store(false)
	destinationExists.Store(true)
	if err := run("sync", "aff-networks", "--force-update"); err != nil || updates.Load() != 0 {
		t.Fatalf("destination-only DNI should stay without an update: %v", err)
	}
	files, err := filepath.Glob(pattern)
	if err != nil || len(files) != 1 {
		t.Fatalf("mapped category manifest: %v, %v", files, err)
	}
	before, err := os.ReadFile(files[0])
	if err != nil {
		t.Fatal(err)
	}
	renamed.Store(true)
	linkedSource.Store(true)
	requireDNIRefusal("re-sync", "--force-update")
	after, err := os.ReadFile(files[0])
	if err != nil || string(after) != string(before) {
		t.Fatalf("DNI refusal changed the mapped category manifest: %v", err)
	}

	linkedSource.Store(false)
	if err := run("re-sync", "--force-update"); err != nil || updates.Load() != 1 || creates.Load() != 0 {
		t.Fatalf("portable rename should update once while retaining DNI: err %v, updates %d, creates %d", err, updates.Load(), creates.Load())
	}
}

func TestTaskTargetSyncChecksOnlyNamesOfReferencedAncestors(t *testing.T) {
	const (
		page            = `[{"landing_page_id":1,"aff_campaign_id":11,"landing_page_url":"https://a.example.com/"}]`
		sourceCampaigns = `[
			{"aff_campaign_id":11,"aff_campaign_name":"Summer","aff_network_id":21},
			{"aff_campaign_id":12,"aff_campaign_name":"Spring","aff_network_id":22},
			{"aff_campaign_id":13,"aff_campaign_name":"Spring","aff_network_id":23}
		]`
		targetCampaigns = `[{"aff_campaign_id":51,"aff_campaign_name":"Summer","aff_network_id":61}]`
		sourceNetworks  = `[
			{"aff_network_id":21,"aff_network_name":"Selected network"},
			{"aff_network_id":22,"aff_network_name":"Unrelated network"},
			{"aff_network_id":23,"aff_network_name":"Unrelated network"}
		]`
	)
	cases := []struct {
		name, targetNetworks, wantError string
	}{
		{
			"unrelated campaigns and networks can share names",
			`[{"aff_network_id":61,"aff_network_name":"Selected network"}]`,
			"",
		},
		{
			"a referenced grandparent cannot share a destination name",
			`[{"aff_network_id":61,"aff_network_name":"Selected network"},{"aff_network_id":62,"aff_network_name":"Selected network"}]`,
			"aff-networks[Selected network]: 2 records on the destination",
		},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			t.Cleanup(resetCommandState)
			src := ambiguityFixture(t, sourceCampaigns, page, sourceNetworks)
			dst := ambiguityFixture(t, targetCampaigns, `[]`, tc.targetNetworks)
			syncProfiles(t, src.URL, dst.URL)
			pinFixture(t, dst.URL)

			args := []string{"sync", "landing-pages", "--from", "source", "--to", "target"}
			if tc.wantError == "" {
				args = append(args, "--dry-run")
			}
			_, _, err := executeCommand(args...)
			if tc.wantError == "" {
				if err != nil {
					t.Fatalf("want the preview to run, got %v", err)
				}
			} else if err == nil || !strings.Contains(err.Error(), tc.wantError) {
				t.Fatalf("want a refusal containing %q, got %v", tc.wantError, err)
			}
		})
	}
}
