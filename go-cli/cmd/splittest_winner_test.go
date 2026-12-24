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

const winnerState = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"

type winnerCall struct {
	method, uri string
	body        map[string]interface{}
}

// winnerServer answers the split test with a state and the winner's write
// with status and answer, and records both.
func winnerServer(t *testing.T, test string, status int, answer string) *[]winnerCall {
	t.Helper()
	calls := &[]winnerCall{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if strings.HasSuffix(r.URL.Path, "/capabilities") {
			_, _ = w.Write([]byte(`{"data":{"features":{"staged_writes":true}}}`))
			return
		}
		if !strings.Contains(r.URL.Path, "/split-test") {
			w.WriteHeader(404)
			return
		}
		raw, _ := io.ReadAll(r.Body)
		call := winnerCall{method: r.Method, uri: strings.TrimPrefix(r.URL.RequestURI(), "/api/v3/")}
		_ = json.Unmarshal(raw, &call.body)
		*calls = append(*calls, call)
		if r.Method == http.MethodGet {
			_, _ = w.Write([]byte(test))
			return
		}
		w.WriteHeader(status)
		_, _ = w.Write([]byte(answer))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return calls
}

func TestSendToWinnerPostsTheSplitItWasShown(t *testing.T) {
	test := `{"data":{"send_to_winner":{"available":true,"state":"` + winnerState + `"}}}`
	other := strings.Repeat("b", 64)
	for _, c := range []struct {
		args []string
		want []winnerCall
	}{
		{[]string{"rotator", "send-to-winner", "3", "7", "--winner", "41"}, []winnerCall{
			{"GET", "rotators/3/rules/7/split-test", nil},
			{"POST", "rotators/3/rules/7/split-test/winner", map[string]interface{}{"winner": 41.0, "state": winnerState}}}},
		{[]string{"rotator", "send-to-winner", "3", "7", "--winner", "41", "--time-from", "2026-09-01", "--dry-run"}, []winnerCall{
			{"GET", "rotators/3/rules/7/split-test?time_from=2026-09-01", nil},
			{"POST", "rotators/3/rules/7/split-test/winner?dry_run=1", map[string]interface{}{"winner": 41.0, "state": winnerState, "time_from": "2026-09-01"}}}},
		{[]string{"landing-page", "send-to-winner", "12", "--winner", "headline-b", "--state", other}, []winnerCall{
			{"POST", "landing-pages/12/split-test/winner", map[string]interface{}{"winner": "headline-b", "state": other}}}},
		{[]string{"landing-page", "send-to-winner", "12", "--winner", "headline-b", "--state", other, "--staged"}, []winnerCall{
			{"POST", "landing-pages/12/split-test/winner?staged=1", map[string]interface{}{"winner": "headline-b", "state": other}}}},
	} {
		calls := winnerServer(t, test, 200, `{"data":{"message":"Every visitor now goes to it."}}`)
		out, _, err := executeCommand(append(c.args, "--json")...)
		if err != nil {
			t.Fatalf("%v: %v", c.args, err)
		}
		if !reflect.DeepEqual(*calls, c.want) {
			t.Errorf("%v sent %+v, want %+v", c.args, *calls, c.want)
		}
		if !strings.Contains(out, "Every visitor now goes to it.") {
			t.Errorf("%v printed %s", c.args, out)
		}
	}
}

func TestSendToWinnerRefusesBadInputBeforeAnyRequest(t *testing.T) {
	for _, c := range []struct {
		args []string
		hint string
	}{
		{[]string{"rotator", "send-to-winner", "3", "7"}, "winner_id"},
		{[]string{"rotator", "send-to-winner", "3", "7", "--winner", "b.example"}, "winner_id"},
		{[]string{"rotator", "send-to-winner", "3", "x", "--winner", "41"}, "p202 rotator get 3"},
		{[]string{"rotator", "send-to-winner", "3", "7", "--winner", "41", "--state", "12"}, "p202 rotator split-test 3 7 --json"},
		{[]string{"landing-page", "send-to-winner", "12"}, "p202 landing-page split-test 12"},
	} {
		calls := winnerServer(t, `{}`, 200, `{}`)
		_, _, err := executeCommand(c.args...)
		if err == nil {
			t.Fatalf("%v was accepted", c.args)
		}
		if exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), c.hint) {
			t.Errorf("%v: exit %d, hint %q, want it to name %q", c.args, exitCodeForError(err), hintFor(err), c.hint)
		}
		if len(*calls) != 0 {
			t.Errorf("%v sent %+v", c.args, *calls)
		}
	}
}

func TestSendToWinnerRefusalsSayWhatToDo(t *testing.T) {
	test := `{"data":{"send_to_winner":{"state":"` + winnerState + `"}}}`
	for _, c := range []struct {
		name, test, answer, hint string
		status                   int
	}{
		{"no longer certain", test, `{"error":true,"message":"Nothing was changed. The test is still running."}`, "p202 rotator split-test 3 7", 409},
		{"no day recorded", `{"data":{"send_to_winner":{"state":"` + winnerState + `","reason_code":"split_time_unknown"}}}`, `{"error":true,"message":"Nothing was changed. Name the day to count from."}`, "--time-from YYYY-MM-DD", 409},
		{"weights changed since the day", `{"data":{"send_to_winner":{"state":"` + winnerState + `","reason_code":"split_not_steady"}}}`, `{"error":true,"message":"Nothing was changed. Count from 2026-12-01."}`, "--time-from set to the day the message names", 409},
		{"no such rule", test, `{"error":true,"message":"Rotator rule not found"}`, "p202 rotator get 3", 404},
		{"no such rotator", test, `{"error":true,"message":"Rotator not found"}`, "p202 rotator list", 404},
		{"a server without the write", test, `{"error":true,"message":"Not found"}`, "no POST /rotators/{id}/rules/{ruleId}/split-test/winner", 404},
		{"an older server", `{"data":{"analysis":{}}}`, `{}`, "1.9.82", 200},
	} {
		winnerServer(t, c.test, c.status, c.answer)
		_, _, err := executeCommand("rotator", "send-to-winner", "3", "7", "--winner", "41")
		if err == nil {
			t.Fatalf("%s: no error", c.name)
		}
		if exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), c.hint) {
			t.Errorf("%s: exit %d, hint %q, want it to name %q", c.name, exitCodeForError(err), hintFor(err), c.hint)
		}
	}
}
