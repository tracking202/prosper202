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

	"p202/internal/api"
)

func taskBatchReply(w http.ResponseWriter, account int) {
	fmt.Fprintf(w, `{"data":{"principal":{"user_id":%d,"target_id":"%s"},"features":{"staged_writes":true}}}`, account, fixtureTargetID)
}

func refuseTaskBatch(w http.ResponseWriter) {
	w.WriteHeader(http.StatusConflict)
	fmt.Fprint(w, `{"error":true,"status":409,"code":"task_target_mismatch","message":"Task target changed"}`)
}

func checkTaskBatchStop(t *testing.T, err error) {
	t.Helper()
	if err == nil {
		t.Fatal("expected a target refusal")
	}
	hint := hintFor(err)
	if !api.IsTargetRefusal(err) || exitCodeForError(err) != ExitValidation || !strings.Contains(hint, "whoami") {
		t.Fatalf("expected the typed refusal and recovery hint, got err=%v hint=%q", err, hint)
	}
}

func TestTaskTargetStopsBulkDeleteInCLIAndMCP(t *testing.T) {
	for _, mode := range []struct {
		name      string
		staged    bool
		mcp       bool
		atWrite   bool
		redirect  bool
		malformed bool
	}{
		{name: "CLI preflight"},
		{name: "CLI staged write", staged: true, atWrite: true},
		{name: "MCP write", mcp: true, atWrite: true},
		{name: "MCP staged preflight", staged: true, mcp: true},
		{name: "CLI first reply recorded then write redirect", atWrite: true, redirect: true},
		{name: "MCP staged write redirect", staged: true, mcp: true, atWrite: true, redirect: true},
		{name: "malformed CLI", atWrite: true, redirect: true, malformed: true},
		{name: "malformed staged MCP", staged: true, mcp: true, atWrite: true, redirect: true, malformed: true},
	} {
		t.Run(mode.name, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var checks, deletes atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/versions":
					fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
				case "/api/v3/capabilities":
					account := 1
					if r.Header.Get("Cache-Control") == "no-cache" && checks.Add(1) == 2 && !mode.atWrite {
						account = 2
					}
					taskBatchReply(w, account)
				case "/api/v3/campaigns/1", "/api/v3/campaigns/2", "/api/v3/campaigns/3":
					if r.Method != http.MethodDelete || (r.URL.Query().Get("staged") == "1") != (mode.staged || mode.mcp) ||
						r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						t.Errorf("unexpected delete request %s %s", r.Method, r.URL)
					}
					if deletes.Add(1) == 2 && mode.atWrite {
						if mode.malformed {
							w.Header().Set("Location", "http://[invalid")
							w.WriteHeader(307)
						} else if mode.redirect {
							http.Redirect(w, r, "/unserved", http.StatusTemporaryRedirect)
						} else {
							refuseTaskBatch(w)
						}
						return
					}
					if mode.staged || mode.mcp {
						w.WriteHeader(http.StatusAccepted)
						fmt.Fprint(w, `{"data":{"change_id":"chg_first","status":"pending"}}`)
					} else {
						w.WriteHeader(http.StatusNoContent)
					}
				default:
					t.Errorf("unexpected path %s", r.URL.Path)
				}
			}))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "test-key-123456")
			pinFixture(t, srv.URL)

			args := []string{"campaign", "delete", "--ids", "1,2,3", "--force"}
			if mode.mcp {
				args = []string{"mcp", "call", "campaign_delete", "--input", `{"ids":"1,2,3"}`}
			}
			if mode.staged {
				args = append([]string{"--staged"}, args...)
			}
			_, _, err := executeCommand(args...)
			checkTaskBatchStop(t, err)
			if api.IsTargetWriteUnconfirmed(err) != mode.redirect {
				t.Fatalf("unexpected write certainty: %v", err)
			}
			wantDeletes := int32(1)
			if mode.atWrite {
				wantDeletes = 2
			}
			if checks.Load() != 2 || deletes.Load() != wantDeletes {
				t.Fatalf("checks=%d, deletes=%d", checks.Load(), deletes.Load())
			}
			done := "deleted before it (1)"
			if mode.staged || mode.mcp { // a tool's delete is always a proposal
				done = "chg_first"
			}
			if !strings.Contains(err.Error(), done) || !strings.Contains(err.Error(), "rest not attempted") {
				t.Fatalf("missing completed work in %v", err)
			}
		})
	}
}

func TestTaskTargetStopsTrackerItemsInCLIAndMCP(t *testing.T) {
	for _, mode := range []string{"CLI preflight", "MCP conflict", "MCP redirect"} {
		mcp := strings.HasPrefix(mode, "MCP")
		redirect := mode == "MCP redirect"
		t.Run(mode, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var checks, writes atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/v3/capabilities":
					account := 1
					if checks.Add(1) == 2 && !mcp {
						account = 2
					}
					taskBatchReply(w, account)
				case "/api/v3/trackers/1", "/api/v3/trackers/2", "/api/v3/trackers/3":
					if r.Method != http.MethodPut || r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						t.Errorf("unexpected update %s %s", r.Method, r.URL)
					}
					if writes.Add(1) == 2 && mcp {
						if redirect {
							http.Redirect(w, r, "/unserved", http.StatusTemporaryRedirect)
						} else {
							refuseTaskBatch(w)
						}
						return
					}
					fmt.Fprint(w, `{"data":{"tracker_id":1}}`)
				default:
					t.Errorf("unexpected path %s", r.URL.Path)
				}
			}))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "test-key-123456")
			pinFixture(t, srv.URL)

			items := `[{"id":1,"text_ad_id":4},{"id":2,"text_ad_id":5},{"id":3,"text_ad_id":6}]`
			args := []string{"tracker", "update", "--json", "--items", items}
			if mcp {
				args = []string{"mcp", "call", "tracker_update", "--input", `{"items":` + items + `}`}
			}
			_, _, err := executeCommand(args...)
			checkTaskBatchStop(t, err)
			wantWrites := int32(1)
			if mcp {
				wantWrites = 2
			}
			status := "item 1 refused"
			if redirect {
				status = "item 1 unconfirmed"
				if !api.IsTargetWriteUnconfirmed(err) || !strings.Contains(hintFor(err), "outcome is unknown") {
					t.Fatalf("lost uncertainty after the write redirect: %v", err)
				}
			}
			if checks.Load() != 2 || writes.Load() != wantWrites || !strings.Contains(err.Error(), status) ||
				!strings.Contains(err.Error(), "item 2 not_attempted") || !strings.Contains(err.Error(), "Done: item 0 (tracker 1)") {
				t.Fatalf("checks=%d writes=%d err=%v", checks.Load(), writes.Load(), err)
			}
		})
	}
}

func TestTaskTargetConversionImportKeepsTheRefusalAndProgress(t *testing.T) {
	for _, mode := range []string{"preflight", "write refusal", "redirect"} {
		for _, format := range []string{"--json", "--ndjson"} {
			for _, stage := range []bool{false, true} {
				t.Run(fmt.Sprintf("%s/%s/staged=%t", mode, format, stage), func(t *testing.T) {
					atWrite := mode != "preflight"
					tmp := t.TempDir()
					setTestHome(t, tmp)
					t.Cleanup(resetCommandState)
					var checks, posts atomic.Int32
					srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
						switch r.URL.Path {
						case "/api/versions":
							fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
						case "/api/v3/capabilities":
							account := 1
							// The first check binds the input reads, then every write checks again.
							checks.Add(1)
							if posts.Load() == 1 && !atWrite {
								account = 2
							}
							taskBatchReply(w, account)
						case "/api/v3/clicks/1/conversions", "/api/v3/clicks/2/conversions", "/api/v3/clicks/3/conversions":
							if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
								t.Error("input read omitted the verified target")
							}
							fmt.Fprint(w, `{"data":[]}`)
						case "/api/v3/conversions":
							if r.Method != http.MethodPost || r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
								t.Errorf("unexpected import request %s %s", r.Method, r.URL)
							}
							if posts.Add(1) == 2 && atWrite {
								if mode == "redirect" {
									w.WriteHeader(307)
									return
								}
								refuseTaskBatch(w)
								return
							}
							if stage {
								w.WriteHeader(http.StatusAccepted)
								fmt.Fprint(w, `{"data":{"change_id":"chg_import","status":"pending"}}`)
							} else {
								fmt.Fprint(w, `{"data":{"conv_id":10}}`)
							}
						default:
							t.Errorf("unexpected path %s", r.URL.Path)
						}
					}))
					defer srv.Close()
					writeTestConfig(t, tmp, srv.URL, "test-key-123456")
					pinFixture(t, srv.URL)
					file := filepath.Join(tmp, "conversions.csv")
					if err := os.WriteFile(file, []byte("subid,payout,transaction_id\n1,2,s1\n2,2,s2\n3,2,s3\n"), 0600); err != nil {
						t.Fatal(err)
					}
					args := []string{"conversion", "import", file, "--force", format}
					if stage {
						args = append(args, "--staged")
					}
					out, stderr, code := runAsMain(args...)
					var envelope struct {
						Error struct {
							Message string `json:"message"`
							Stop    string `json:"task_target_stop"`
							Hint    string `json:"hint"`
						} `json:"error"`
					}
					want := "refused"
					if mode == "redirect" {
						want = "unconfirmed"
					}
					if code != ExitValidation || json.Unmarshal([]byte(stderr), &envelope) != nil || envelope.Error.Stop != want ||
						!strings.Contains(envelope.Error.Message, "stopped at row 3") || !strings.Contains(stderr, "whoami") {
						t.Fatalf("exit %d, stderr %q", code, stderr)
					}
					type row struct {
						Status   string
						ChangeID string `json:"change_id"`
						ConvID   int    `json:"conv_id"`
					}
					var answer struct{ Data []row }
					if format == "--ndjson" {
						for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
							var r row
							if err := json.Unmarshal([]byte(line), &r); err != nil {
								t.Fatal(err)
							}
							answer.Data = append(answer.Data, r)
						}
					} else if err := json.Unmarshal([]byte(out), &answer); err != nil {
						t.Fatal(err)
					}
					if len(answer.Data) != 3 || answer.Data[2].Status != importNotAttempted || (mode == "redirect") != (answer.Data[1].Status == importUnconfirmed) {
						t.Fatalf("unknown and unsent rows must be distinct: %s", out)
					}
					wantPosts := int32(1)
					if atWrite {
						wantPosts = 2
					}
					first := answer.Data[0]
					stagingChecks := int32(0)
					if stage {
						stagingChecks = 1
					}
					if checks.Load() != 3+stagingChecks || posts.Load() != wantPosts || !strings.Contains(out, "import stopped at row 3") ||
						(stage && first.ChangeID != "chg_import") || (!stage && first.ConvID != 10) {
						t.Fatalf("checks=%d posts=%d output=%s", checks.Load(), posts.Load(), out)
					}
				})
			}
		}
	}
}

func TestTaskBoundCampaignInputReadsRefuseRedirectsAndChangedTarget(t *testing.T) {
	for _, mode := range []string{"redirect", "target refused", "matched", "clone redirect", "clone matched", "clone route redirect", "clone route matched"} {
		t.Run(mode, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var reads, writes, routeClones atomic.Int32
			var seenWrite map[string]interface{}
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/v3/capabilities":
					taskBatchReply(w, 1)
				case "/api/v3/campaigns/1/clone":
					if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						t.Error("clone request omitted the verified target")
					}
					switch mode {
					case "clone route redirect":
						routeClones.Add(1)
						http.Redirect(w, r, "/unserved", http.StatusTemporaryRedirect)
					case "clone route matched":
						routeClones.Add(1)
						fmt.Fprint(w, `{"data":{"aff_campaign_id":2}}`)
					default:
						// A server from before the route: the CLI composes the clone.
						w.WriteHeader(http.StatusNotFound)
						fmt.Fprint(w, `{"error":true,"message":"Not found","status":404}`)
					}
				case "/api/v3/campaigns", "/api/v3/campaigns/1":
					if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						t.Error("campaign request omitted the verified target")
					}
					if r.Method == http.MethodGet {
						page := reads.Add(1)
						if strings.HasSuffix(mode, "redirect") {
							http.Redirect(w, r, "/unserved", http.StatusTemporaryRedirect)
							return
						}
						row := `{"aff_campaign_id":1,"aff_campaign_name":"Campaign","aff_campaign_url":"https://example.test/spring"}`
						if mode == "target refused" {
							if page == 1 {
								fmt.Fprintf(w, `{"data":[%s],"pagination":{"total":2,"limit":1,"offset":0}}`, row)
							} else {
								refuseTaskBatch(w)
							}
							return
						}
						if strings.HasPrefix(mode, "clone") {
							fmt.Fprintf(w, `{"data":%s}`, row)
						} else {
							fmt.Fprintf(w, `{"data":[%s]}`, row)
						}
						return
					}
					writes.Add(1)
					if err := json.NewDecoder(r.Body).Decode(&seenWrite); err != nil {
						t.Error(err)
					}
					fmt.Fprint(w, `{"data":{"aff_campaign_id":1}}`)
				default:
					t.Errorf("unexpected path %s", r.URL.Path)
				}
			}))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "test-key-123456")
			pinFixture(t, srv.URL)
			args := []string{"campaign", "replace-url", "--match", "spring", "--with", "summer", "--force"}
			if strings.HasPrefix(mode, "clone") {
				args = []string{"campaign", "clone", "1"}
			}
			_, _, err := executeCommand(args...)
			if strings.HasPrefix(mode, "clone route") {
				if mode == "clone route matched" {
					if err != nil {
						t.Fatal(err)
					}
				} else {
					checkTaskBatchStop(t, err)
				}
				if routeClones.Load() != 1 || reads.Load() != 0 || writes.Load() != 0 {
					t.Fatalf("routeClones=%d reads=%d writes=%d", routeClones.Load(), reads.Load(), writes.Load())
				}
				return
			}
			if strings.HasSuffix(mode, "matched") {
				wantURL := "https://example.test/summer"
				if strings.HasPrefix(mode, "clone") {
					wantURL = "https://example.test/spring"
				}
				if err != nil || reads.Load() != 1 || writes.Load() != 1 || seenWrite["aff_campaign_url"] != wantURL {
					t.Fatalf("reads=%d writes=%d body=%v err=%v", reads.Load(), writes.Load(), seenWrite, err)
				}
				return
			}
			checkTaskBatchStop(t, err)
			wantReads := int32(1)
			if mode == "target refused" {
				wantReads = 2
			}
			if reads.Load() != wantReads || writes.Load() != 0 {
				t.Fatalf("reads=%d writes=%d", reads.Load(), writes.Load())
			}
		})
	}
}

func TestTaskTargetStopsURLReplacementAndKeepsUndo(t *testing.T) {
	for _, format := range []string{"--json", "--ndjson"} {
		for _, refusal := range []string{"before-first", "preflight", "conflict", "redirect"} {
			for _, blocked := range []bool{false, true} {
				t.Run(fmt.Sprintf("%s/%s/blocked=%t", format, refusal, blocked), func(t *testing.T) {
					checkURLReplacementStop(t, format, refusal, blocked)
				})
			}
		}
	}
}

func checkURLReplacementStop(t *testing.T, format, refusal string, blocked bool) {
	t.Helper()
	atWrite := refusal == "conflict" || refusal == "redirect"
	stopAt := int32(3)
	if refusal == "before-first" {
		stopAt = 2
	}
	tmp := t.TempDir()
	setTestHome(t, tmp)
	t.Cleanup(resetCommandState)
	var checks, writes atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/api/v3/capabilities":
			account := 1
			if checks.Add(1) == stopAt && !atWrite {
				account = 2
			}
			taskBatchReply(w, account)
		case "/api/v3/campaigns":
			if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
				t.Error("the planning read omitted the target")
			}
			fmt.Fprint(w, `{"data":[
						{"aff_campaign_id":1,"aff_campaign_name":"First","aff_campaign_url":"https://example.test/spring"},
						{"aff_campaign_id":2,"aff_campaign_name":"Second","aff_campaign_url":"https://example.test/spring"},
						{"aff_campaign_id":3,"aff_campaign_name":"Third","aff_campaign_url":"https://example.test/spring"}
					]}`)
		case "/api/v3/campaigns/1", "/api/v3/campaigns/2", "/api/v3/campaigns/3":
			if r.Method != http.MethodPut || r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
				t.Errorf("unexpected replacement %s %s", r.Method, r.URL)
			}
			if writes.Add(1) == 2 && atWrite {
				if refusal == "redirect" {
					http.Redirect(w, r, "/unserved", http.StatusTemporaryRedirect)
				} else {
					refuseTaskBatch(w)
				}
				return
			}
			fmt.Fprint(w, `{"data":{"aff_campaign_id":1}}`)
		default:
			t.Errorf("unexpected path %s", r.URL.Path)
		}
	}))
	defer srv.Close()
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	pinFixture(t, srv.URL)
	if blocked {
		if err := os.WriteFile(undoDir(), []byte("blocked"), 0600); err != nil {
			t.Fatal(err)
		}
	}

	out, stderr, code := runAsMain("campaign", "replace-url", "--match", "spring", "--with", "summer", "--force", format)
	var envelope struct {
		Error struct {
			Stop    string `json:"task_target_stop"`
			Message string `json:"message"`
			Hint    string `json:"hint"`
		} `json:"error"`
	}
	if code != 1 || json.Unmarshal([]byte(stderr), &envelope) != nil {
		t.Fatalf("exit=%d, expected a single JSON error: %q", code, stderr)
	}
	done := int(stopAt) - 2
	wantWrites := int32(done)
	if atWrite {
		wantWrites++
	}
	status := "refused"
	if refusal == "redirect" {
		status = "unconfirmed"
		if !strings.Contains(envelope.Error.Hint, "outcome is unknown") || strings.Contains(envelope.Error.Message, "the rest not attempted") {
			t.Fatalf("lost uncertainty after dispatch: %s", stderr)
		}
	}
	var rows []urlChange
	if format == "--ndjson" {
		for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
			var row urlChange
			if err := json.Unmarshal([]byte(line), &row); err != nil {
				t.Fatalf("expected one JSON object per line: %v", err)
			}
			if (row.UndoManifest != "") != (!blocked && row.Status == "applied") {
				t.Fatalf("only an applied row should carry its undo manifest: %s", line)
			}
			rows = append(rows, row)
		}
	} else {
		rows = decodeChanges(t, out)
	}
	if checks.Load() != stopAt || writes.Load() != wantWrites || len(rows) != 3 || envelope.Error.Stop != status {
		t.Fatalf("checks=%d writes=%d stderr=%s output=%s", checks.Load(), writes.Load(), stderr, out)
	}
	for i, row := range rows {
		want := "not_attempted"
		if i < done {
			want = "applied"
		} else if i == done {
			want = status
		}
		if row.Status != want {
			t.Fatalf("row %d: want %s, got %s", i, want, row.Status)
		}
	}
	if blocked && done > 0 {
		_, data, ok := strings.Cut(envelope.Error.Hint, "for --undo: ")
		if !ok {
			t.Fatalf("missing inline undo manifest: %s", stderr)
		}
		path := filepath.Join(tmp, "recovered.json")
		if err := os.WriteFile(path, []byte(data), 0600); err != nil {
			t.Fatal(err)
		}
		undo, err := loadUndoManifest(path)
		if err != nil || len(undo.Changes) != 1 || undo.Changes[0].CampaignID != "1" {
			t.Fatalf("undo=%+v err=%v", undo, err)
		}
		return
	}
	manifests := undoFiles(t, tmp)
	if len(manifests) != done {
		t.Fatalf("undo files: %v", manifests)
	}
	if done == 0 {
		return
	}
	if !strings.Contains(out, manifests[0]) {
		t.Fatalf("missing undo path in output: %s", out)
	}
	undo, err := loadUndoManifest(manifests[0])
	if err != nil || len(undo.Changes) != 1 || undo.Changes[0].CampaignID != "1" {
		t.Fatalf("undo=%+v err=%v", undo, err)
	}
}

func TestTaskTargetShellStopsOnFirstUnverifiedCommand(t *testing.T) {
	for _, mode := range []string{"preflight", "assignment", "401", "staged", "307 without location", "300 with location", "inner target", "malformed confirmation"} {
		t.Run(mode, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var checks, writes atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/versions":
					fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
				case "/api/v3/capabilities":
					if r.Header.Get("Cache-Control") == "no-cache" && checks.Add(1) == 2 {
						if mode == "401" {
							w.WriteHeader(http.StatusUnauthorized)
							return
						}
						if mode == "preflight" {
							taskBatchReply(w, 2)
							return
						}
					}
					taskBatchReply(w, 1)
				case "/api/v3/staged-changes/chg_2":
					if r.Method != "GET" || r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						t.Error("unexpected confirmation")
					}
					w.Header().Set("Location", "http://[invalid")
					w.WriteHeader(307)
				case "/api/v3/campaigns/1", "/api/v3/campaigns/2", "/api/v3/campaigns/3":
					if writes.Add(1) == 2 {
						switch mode {
						case "307 without location":
							w.WriteHeader(307)
						case "300 with location":
							w.Header().Set("Location", "/unserved")
							w.WriteHeader(300)
						default:
							refuseTaskBatch(w)
						}
						return
					}
					if mode == "staged" {
						w.WriteHeader(202)
						fmt.Fprint(w, `{"data":{"change_id":"chg_first","status":"pending"}}`)
					} else {
						w.WriteHeader(204)
					}
				default:
					t.Errorf("unexpected request %v", r.URL)
				}
			}))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "test-key-123456")
			pinFixture(t, srv.URL)
			second := "campaign delete 2 --force"
			if mode == "malformed confirmation" {
				second = "change apply chg_2"
			}
			if mode == "inner target" {
				second += " --task-target changed"
			}
			if mode == "assignment" {
				second = "$out = " + second
			}
			args := []string{"shell", "-c", "campaign delete 1 --force; " + second + "; campaign delete 3 --force"}
			if mode == "staged" {
				args = append([]string{"--staged"}, args...)
			}
			_, _, err := executeCommand(args...)
			if mode == "401" {
				if api.ErrorCategory(err) != "auth" {
					t.Fatalf("lost authentication error: %v", err)
				}
			} else {
				checkTaskBatchStop(t, err)
			}
			if api.IsTargetWriteUnconfirmed(err) != strings.Contains(mode, "location") {
				t.Fatalf("wrong certainty: %v", err)
			}
			want := int32(2)
			if mode == "preflight" || mode == "401" || mode == "malformed confirmation" {
				want = 1
			}
			if mode == "inner target" {
				if writes.Load() != 1 || checks.Load() != 1 {
					t.Fatalf("continued past a changed --task-target: %d writes", writes.Load())
				}
				return
			}
			if writes.Load() != want || checks.Load() != 2 {
				t.Fatalf("checks %d writes %d error %v", checks.Load(), writes.Load(), err)
			}
		})
	}
}

func TestTaskTargetGoalUpdateBindsDefinitionRead(t *testing.T) {
	for _, mode := range []string{"redirect", "missing location", "changed", "matched", "staged refusal"} {
		t.Run(mode, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var writes, reads atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/v3/capabilities":
					taskBatchReply(w, 1)
				case "/api/v3/goals/5":
					if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						t.Error("unbound goal request")
					}
					if r.Method == http.MethodGet {
						reads.Add(1)
						switch mode {
						case "redirect":
							http.Redirect(w, r, "/unserved", http.StatusTemporaryRedirect)
						case "missing location":
							w.WriteHeader(307)
						case "changed", "staged refusal":
							refuseTaskBatch(w)
						default:
							fmt.Fprint(w, `{"data":{"definition":{"name":"Original","trigger":{"event":"buy"}}}}`)
						}
						return
					}
					writes.Add(1)
					fmt.Fprint(w, `{"data":{"goal_id":5}}`)
				default:
					t.Errorf("unexpected request %v", r.URL)
				}
			}))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "test-key-123456")
			pinFixture(t, srv.URL)
			args := []string{"goal", "update", "5", "--value", "2.50"}
			if mode == "staged refusal" {
				args = append([]string{"--staged"}, args...)
			}
			_, _, err := executeCommand(args...)
			if mode == "matched" {
				if err != nil || writes.Load() != 1 {
					t.Fatalf("matched write %v: %v", writes.Load(), err)
				}
			} else {
				checkTaskBatchStop(t, err)
				if writes.Load() != 0 || api.IsTargetWriteUnconfirmed(err) {
					t.Fatalf("writes %d error %v", writes.Load(), err)
				}
			}
			if reads.Load() != 1 {
				t.Fatalf("reads=%d", reads.Load())
			}
		})
	}
}

func TestTaskTargetTrafficSourceRepairBindsReportAndKeepsProgress(t *testing.T) {
	for _, mode := range []string{"report redirect", "report refused", "second refused", "second check failed", "changed row", "matched"} {
		t.Run(mode, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var checks, writes atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				if r.URL.Path == "/api/v3/capabilities" {
					if checks.Add(1) == 3 && mode == "second check failed" {
						w.WriteHeader(http.StatusUnprocessableEntity)
						fmt.Fprint(w, `{"message":"could not verify"}`)
						return
					}
					taskBatchReply(w, 1)
					return
				}
				if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
					t.Error("unverified traffic source request")
				}
				switch r.URL.Path {
				case "/api/v3/system/traffic-source-owners":
					if mode == "report redirect" {
						http.Redirect(w, r, "/unserved", http.StatusTemporaryRedirect)
						return
					}
					if mode == "report refused" {
						refuseTaskBatch(w)
						return
					}
					fmt.Fprint(w, tsoReportAllBody)
				case "/api/v3/system/traffic-source-owners/repair":
					n := writes.Add(1)
					if n == 2 && mode == "changed row" {
						w.WriteHeader(http.StatusUnprocessableEntity)
						fmt.Fprint(w, `{"message":"changed"}`)
						return
					}
					if n == 2 && mode == "second refused" {
						refuseTaskBatch(w)
						return
					}
					var data struct {
						ID int `json:"ppc_network_id"`
					}
					if err := json.NewDecoder(r.Body).Decode(&data); err != nil {
						t.Error(err)
					}
					fmt.Fprint(w, tsoRepairedAs(data.ID, "fixture", 2))
				default:
					t.Errorf("unexpected %s", r.URL)
				}
			}))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "test-key-123456")
			pinFixture(t, srv.URL)
			_, _, err := executeCommand("system", "traffic-source-owners", "repair", "--all", "--force", "--json")
			if mode == "matched" || mode == "changed row" {
				if err != nil || writes.Load() != 3 {
					t.Fatalf("expected 3 repairs got %d: %v", writes.Load(), err)
				}
				return
			}
			checkTaskBatchStop(t, err)
			if mode == "second check failed" {
				if checks.Load() != 3 || writes.Load() != 1 || !strings.Contains(err.Error(), "sources 7 before stopping at 12") {
					t.Fatalf("checks=%d writes=%d progress=%v", checks.Load(), writes.Load(), err)
				}
			} else if mode == "second refused" {
				if writes.Load() != 2 || !strings.Contains(err.Error(), "sources 7 before stopping at 12") {
					t.Fatalf("writes=%d, progress=%v", writes.Load(), err)
				}
			} else if writes.Load() != 0 {
				t.Errorf("wrote %d times on refused report", writes.Load())
			}
		})
	}
}

func TestTaskTargetPreview(t *testing.T) {
	for _, tc := range []struct {
		name string
		args []string
	}{
		{"CLI", []string{"--staged", "campaign", "delete", "--ids", "1,2,3", "--dry-run"}},
		{"MCP delete", []string{"mcp", "call", "campaign_delete", "--input", `{"id":"1","dry_run":true}`}},
		{"MCP pause", []string{"mcp", "call", "ad_campaign_pause", "--input", `{"connection_id":"1","id":"cmpn_1","dry_run":true}`}},
		{"app link", []string{"app", "link", "2", "--campaign-id", "7"}},
	} {
		for _, mode := range []string{"approved", "other user", "clone", "307", "308", "malformed"} {
			t.Run(tc.name+"/"+mode, func(t *testing.T) {
				tmp := t.TempDir()
				setTestHome(t, tmp)
				t.Cleanup(resetCommandState)
				var sent, unsafe atomic.Int32
				srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
					switch r.URL.Path {
					case "/api/versions":
						fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
					case "/api/v3/capabilities":
						user := 1
						if mode == "other user" {
							user = 2
						}
						fmt.Fprintf(w, `{"data":{"principal":{"user_id":%d,"target_id":"%s"},"features":{"delete_dry_run":true,"staged_writes":true}}}`, user, fixtureTargetID)
					default:
						count := sent.Add(1)
						if r.Header.Get("X-P202-Task-Target") != fixtureTargetID || r.URL.Query().Has("staged") || (r.Method != "GET" && r.URL.Query().Get("dry_run") != "1") {
							unsafe.Add(1)
						}
						if count == 1 {
							switch mode {
							case "307", "308":
								status := 307
								if mode == "308" {
									status = 308
								}
								http.Redirect(w, r, r.URL.Path, status)
								return
							case "malformed":
								w.Header().Set("Location", "http://[invalid")
								w.WriteHeader(307)
								return
							}
						}
						fmt.Fprint(w, `{"data":{"dry_run":true,"record":{"id":"1"}}}`)
					}
				}))
				defer srv.Close()
				writeTestConfig(t, tmp, srv.URL, "test-key-123456")
				pinFixture(t, srv.URL)
				if mode == "clone" {
					pinFixture(t, "https://approved.example")
				}
				_, _, err := executeCommand(tc.args...)
				want := int32(1)
				if mode == "approved" {
					if err != nil {
						t.Fatal(err)
					}
					if tc.name == "CLI" {
						want = 3
					}
				} else {
					checkTaskBatchStop(t, err)
					if api.IsTargetWriteUnconfirmed(err) {
						t.Fatal("a preview was counted as a write")
					}
					if mode == "other user" || mode == "clone" {
						want = 0
					}
				}
				if sent.Load() != want || unsafe.Load() != 0 {
					t.Fatalf("sent=%d want=%d unsafe=%d", sent.Load(), want, unsafe.Load())
				}
			})
		}
	}
}

func TestTaskTargetExecStop(t *testing.T) {
	for _, mode := range []string{"different user", "unknown", "staged shell", "inner flag", "all approved"} {
		t.Run(mode, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			t.Setenv(mcpTestChildEnv, "1")
			var checks, writes atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/versions":
					fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
				case "/api/v3/capabilities":
					user := 1
					if r.Header.Get("Cache-Control") == "no-cache" && checks.Add(1) == 2 && mode != "unknown" && mode != "all approved" {
						user = 2
					}
					taskBatchReply(w, user)
				default:
					if writes.Add(1) == 2 && mode == "unknown" {
						w.Header().Set("Location", "http://[invalid")
						w.WriteHeader(307)
						return
					}
					if r.URL.Query().Get("staged") == "1" {
						w.WriteHeader(202)
						fmt.Fprint(w, `{"data":{"change_id":"chg_first","status":"pending"}}`)
					} else {
						w.WriteHeader(204)
					}
				}
			}))
			defer srv.Close()
			profiles := map[string]map[string]interface{}{}
			for _, name := range []string{"a", "b", "c"} {
				profiles[name] = map[string]interface{}{"url": srv.URL, "api_key": "test-key-123456"}
			}
			writeTestConfigWithProfiles(t, tmp, "a", profiles)
			pinFixture(t, srv.URL)
			args := []string{"exec", "--profiles", "a,b,c", "--", "campaign", "delete", "2", "--force"}
			if mode == "staged shell" {
				args = []string{"--staged", "shell", "-c", strings.Join(args, " ") + "; campaign delete 3 --force"}
			}
			if mode == "inner flag" {
				args = append(args, "--task-target", os.Getenv("P202_TASK_TARGET"))
				unsetTaskTargetEnv(t)
			}
			out, _, err := executeCommand(append([]string{"--json"}, args...)...)
			if mode == "all approved" {
				if err != nil || writes.Load() != 3 {
					t.Fatalf("writes=%d err=%v", writes.Load(), err)
				}
				return
			}
			checkTaskBatchStop(t, err)
			want := int32(1)
			if mode == "unknown" {
				want = 2
			}
			if api.IsTargetWriteUnconfirmed(err) != (mode == "unknown") || checks.Load() != 2 || writes.Load() != want || !strings.Contains(out, "not_attempted") || !strings.Contains(out, "completed") {
				t.Fatalf("checks=%d writes=%d out=%s err=%v", checks.Load(), writes.Load(), out, err)
			}
		})
	}
}

func TestTaskTargetShellStopsInvalidMCPArgument(t *testing.T) {
	for _, input := range []string{`"other"`, `""`, `42`} {
		t.Run(input, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var writes atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(withCapabilities(func(w http.ResponseWriter, r *http.Request) { writes.Add(1); w.WriteHeader(204) })))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "test-key-123456")
			pinFixture(t, srv.URL)
			line := `mcp call campaign_delete --task-target ` + os.Getenv("P202_TASK_TARGET") + ` --input '{"id":"2","task_target":` + input + `}'; campaign delete 3 --force`
			_, _, err := executeCommand("shell", "-c", line)
			checkTaskBatchStop(t, err)
			if writes.Load() != 0 {
				t.Fatal("continued after a refused task target")
			}
		})
	}
}

func TestTaskTargetTrackerLinkAfterCreate(t *testing.T) {
	for _, mode := range []string{"CLI", "MCP", "one item", "two items", "redirect", "stable"} {
		t.Run(mode, func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var writes, reads atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/versions":
					fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
				case "/api/v3/capabilities":
					taskBatchReply(w, 1)
				case "/api/v3/trackers":
					writes.Add(1)
					fmt.Fprint(w, `{"data":{"tracker_id":7,"tracker_id_public":101}}`)
				case "/api/v3/trackers/7/url":
					reads.Add(1)
					if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						fmt.Fprint(w, `{"data":{"direct_url":"https://other.example/102"}}`)
					} else if mode == "redirect" {
						http.Redirect(w, r, "/unserved", http.StatusTemporaryRedirect)
					} else if mode == "stable" {
						fmt.Fprint(w, `{"data":{"direct_url":"https://shop.example/101"}}`)
					} else {
						refuseTaskBatch(w)
					}
				default:
					t.Errorf("unexpected %s", r.URL)
				}
			}))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "test-key-123456")
			pinFixture(t, srv.URL)
			input := `{"aff_campaign_id":"1","ppc_account_id":"1"}`
			if mode == "one item" {
				input = `{"items":[` + input + `]}`
			}
			if mode == "two items" {
				input = `{"items":[` + input + `,` + input + `]}`
			}
			args := []string{"mcp", "call", "tracker_create_with_url", "--input", input}
			if mode == "CLI" {
				args = []string{"tracker", "create-with-url", "--aff-campaign-id", "1", "--ppc-account-id", "1", "--json"}
			}
			out, _, err := executeCommand(args...)
			if reads.Load() != 1 || writes.Load() != 1 || strings.Contains(out, "other.example") {
				t.Fatalf("reads=%d writes=%d answer=%s err=%v", reads.Load(), writes.Load(), out, err)
			}
			if mode == "stable" {
				if err != nil || !strings.Contains(out, "shop.example") {
					t.Fatalf("%s %v", out, err)
				}
				return
			}
			checkTaskBatchStop(t, err)
			if !strings.Contains(hintFor(err), "tracker get-url 7") || (mode == "two items" && !strings.Contains(out, "not_attempted")) {
				t.Fatalf("lost tracker receipt %s %v %s", out, err, hintFor(err))
			}
		})
	}
}

func TestTaskTargetPlanningReads(t *testing.T) {
	for _, tc := range []struct {
		name, input string
		cli         []string
	}{
		{"offer_pools_preview", `"customer_id":"42"`, []string{"ltv", "offer-pools", "preview", "--customer-id", "42"}},
		{"offer_pools_get", "", []string{"ltv", "offer-pools", "show"}},
		{"change_show", `"change_id":"chg_123"`, []string{"change", "show", "chg_123"}},
		{"change_list", "", []string{"change", "list"}},
		{"tracker_get_url", `"id":"7"`, []string{"tracker", "get-url", "7"}},
	} {
		for _, via := range []string{"CLI", "MCP"} {
			t.Run(via+"/"+tc.name, func(t *testing.T) {
				tmp := t.TempDir()
				setTestHome(t, tmp)
				t.Cleanup(resetCommandState)
				var user, calls atomic.Int32
				srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
					switch r.URL.Path {
					case "/api/versions":
						fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
					case "/api/v3/capabilities":
						taskBatchReply(w, int(user.Load()))
					default:
						if r.Header.Get("X-P202-Task-Target") != fixtureTargetID || user.Load() != 1 {
							t.Errorf("unapproved planning read %s", r.URL)
						}
						calls.Add(1)
						fmt.Fprint(w, `{"data":{"id":7}}`)
					}
				}))
				defer srv.Close()
				writeTestConfig(t, tmp, srv.URL, "test-key-123456")
				pinFixture(t, srv.URL)
				args := tc.cli
				if via == "MCP" {
					input := `{"task_target":"` + os.Getenv("P202_TASK_TARGET") + `"`
					if tc.input != "" {
						input += "," + tc.input
					}
					args = []string{"mcp", "call", tc.name, "--input", input + "}"}
					unsetTaskTargetEnv(t)
				}
				user.Store(2)
				_, _, err := executeCommand(args...)
				checkTaskBatchStop(t, err)
				if calls.Load() != 0 {
					t.Fatal("sent to wrong user")
				}
				user.Store(1)
				if _, _, err = executeCommand(args...); err != nil || calls.Load() != 1 {
					t.Fatalf("approved calls=%d err=%v", calls.Load(), err)
				}
			})
		}
	}
}

func TestTaskTargetStopsUnavailableProbes(t *testing.T) {
	for _, tc := range []struct {
		probe  string
		staged bool
	}{
		{"tracker check 12", false},
		{"tracker test 12", false},
		{"$out = conversion simulate --tracker 12", false},
		{"tracker test 12", true},
		{"campaign delete 1 --force", true},
	} {
		t.Run(fmt.Sprintf("%s/staged=%t", tc.probe, tc.staged), func(t *testing.T) {
			tmp := t.TempDir()
			setTestHome(t, tmp)
			t.Cleanup(resetCommandState)
			var writes, requests atomic.Int32
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				switch r.URL.Path {
				case "/api/versions":
					fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
				case "/api/v3/capabilities":
					if requests.Add(1) == 1 {
						w.WriteHeader(http.StatusUnauthorized)
						return
					}
					taskBatchReply(w, 1)
				default:
					writes.Add(1)
					w.WriteHeader(http.StatusNoContent)
				}
			}))
			defer srv.Close()
			writeTestConfig(t, tmp, srv.URL, "test-key-123456")
			pinFixture(t, srv.URL)
			args := []string{"shell", "-c", tc.probe + "; campaign delete 2 --force"}
			if tc.staged {
				args = append([]string{"--staged"}, args...)
			}
			_, _, err := executeCommand(args...)
			if !api.IsTargetRefusal(err) || writes.Load() != 0 {
				t.Fatalf("writes=%d err=%v", writes.Load(), err)
			}
			if strings.HasPrefix(tc.probe, "campaign") {
				if api.ErrorCategory(err) != "auth" || !strings.Contains(hintFor(err), "whoami") {
					t.Fatalf("lost auth error: %v", err)
				}
			} else if requests.Load() != 0 || !strings.Contains(hintFor(err), "tracker get") {
				t.Fatalf("lost traffic refusal %v", err)
			}
		})
	}
}

func TestTaskTargetExecRefusesInnerProfile(t *testing.T) {
	tmp := t.TempDir()
	setTestHome(t, tmp)
	t.Cleanup(resetCommandState)
	writeTestConfigWithProfiles(t, tmp, "a", map[string]map[string]interface{}{"a": {"url": "https://a.example", "api_key": "key-123456"}, "b": {"url": "https://b.example", "api_key": "key-123456"}})
	pinFixture(t, "https://a.example")
	previous := execProfileRunner
	t.Cleanup(func() { execProfileRunner = previous })
	var count atomic.Int32
	execProfileRunner = func(call execCall) execResult { count.Add(1); return execResult{Profile: call.Profile} }
	for _, flag := range [][]string{{"--profile=a"}, {"--profile", "a"}} {
		_, _, err := executeCommand(append([]string{"exec", "--profiles", "a,b", "--", "category", "create", "--aff-network-name", "Spring"}, flag...)...)
		if !api.IsTargetRefusal(err) || count.Load() != 0 {
			t.Fatalf("flag=%v count=%d err=%v", flag, count.Load(), err)
		}
	}
}

func TestTaskTargetStopAfterItemFailure(t *testing.T) {
	for _, format := range []string{"--json", "--ndjson"} {
		for _, mcp := range []bool{false, true} {
			for _, stage := range []bool{false, true} {
				t.Run(fmt.Sprintf("%s/mcp=%t/staged=%t", format, mcp, stage), func(t *testing.T) {
					tmp := t.TempDir()
					setTestHome(t, tmp)
					t.Cleanup(resetCommandState)
					var calls atomic.Int32
					srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
						switch r.URL.Path {
						case "/api/versions":
							fmt.Fprint(w, `{"data":{"preferred":"v3","supported":["v3"]}}`)
						case "/api/v3/capabilities":
							taskBatchReply(w, 1)
						case "/api/v3/campaigns/9":
							calls.Add(1)
							w.WriteHeader(http.StatusUnprocessableEntity)
							fmt.Fprint(w, `{"error":true,"status":422,"message":"locked item"}`)
						case "/api/v3/campaigns/10":
							calls.Add(1)
							if stage || mcp { // a tool's delete is always a proposal
								w.WriteHeader(http.StatusAccepted)
								fmt.Fprint(w, `{"data":{"change_id":"chg_approved","status":"pending"}}`)
							} else {
								w.WriteHeader(http.StatusNoContent)
							}
						case "/api/v3/campaigns/11":
							calls.Add(1)
							refuseTaskBatch(w)
						default:
							t.Errorf("unexpected request %s", r.URL)
						}
					}))
					defer srv.Close()
					writeTestConfig(t, tmp, srv.URL, "test-key-123456")
					pinFixture(t, srv.URL)
					args := []string{format, "campaign", "delete", "--ids", "9,10,11,12", "--force"}
					if mcp {
						args = []string{format, "mcp", "call", "campaign_delete", "--input", `{"ids":"9,10,11,12"}`}
					}
					want := "deleted before it (10)"
					if stage {
						args = append([]string{"--staged"}, args...)
					}
					if stage || mcp {
						want = "chg_approved"
					}
					_, stderr, code := runAsMain(args...)
					var envelope struct {
						Error struct {
							Message string `json:"message"`
							Stop    string `json:"task_target_stop"`
						} `json:"error"`
					}
					if calls.Load() != 3 || code != 1 || json.Unmarshal([]byte(stderr), &envelope) != nil ||
						envelope.Error.Stop != "refused" || !strings.Contains(envelope.Error.Message, "locked item") ||
						!strings.Contains(envelope.Error.Message, want) || !strings.Contains(envelope.Error.Message, "11") {
						t.Fatalf("calls %d exit %d stderr %q", calls.Load(), code, stderr)
					}
				})
			}
		}
	}
}
