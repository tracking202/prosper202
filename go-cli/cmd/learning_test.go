package cmd

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

const learningEntry = `{"key":"test.threshold","label":"Threshold","subject":{"kind":"ppc_network","id":3,"name":"Search"},"source":"learned","held":false}`

func TestLearningListReadsTheEndpoint(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"GET learning": `{"data":[` + learningEntry + `]}`})
	out, _, err := executeCommand("learning", "list", "--json")
	if err != nil {
		t.Fatalf("list: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "GET" || (*seen)[0].Path != "/api/v3/learning" || (*seen)[0].Query != "" {
		t.Fatalf("requests = %+v", *seen)
	}
	if !strings.Contains(out, `"test.threshold"`) {
		t.Errorf("stdout = %s", out)
	}
}

func TestLearningRefreshSendsOnlyWhatWasAskedFor(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST learning/refresh": `{"data":{"results":[],"learning":[]}}`})
	if _, _, err := executeCommand("learning", "refresh"); err != nil {
		t.Fatalf("refresh: %v", err)
	}
	if got := reviewBody(t, (*seen)[0]); got != `{}` {
		t.Errorf("a plain refresh sent %s, want {}", got)
	}
	if _, _, err := executeCommand("learning", "refresh", "--key", "test.threshold", "--subject", "ppc_network:3"); err != nil {
		t.Fatalf("refresh: %v", err)
	}
	if got := reviewBody(t, (*seen)[1]); got != `{"key":"test.threshold","subject":{"id":3,"kind":"ppc_network"}}` {
		t.Errorf("refresh --key --subject sent %s", got)
	}
}

func TestLearningHoldAndReleaseNameTheSettingAndSubject(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{
		"POST learning/hold":    `{"data":{"changed":true}}`,
		"POST learning/release": `{"data":{"changed":true,"relearned":true,"outcome":"learned"}}`,
	})
	if _, _, err := executeCommand("learning", "hold", "--key", "test.threshold"); err != nil {
		t.Fatalf("hold: %v", err)
	}
	if got := reviewBody(t, (*seen)[0]); got != `{"key":"test.threshold","subject":{"id":0,"kind":"account"}}` {
		t.Errorf("hold without --subject sent %s, want the account", got)
	}
	if _, _, err := executeCommand("learning", "release", "--key", "test.threshold", "--subject", "aff_campaign:12"); err != nil {
		t.Fatalf("release: %v", err)
	}
	if (*seen)[1].Path != "/api/v3/learning/release" {
		t.Errorf("release went to %s", (*seen)[1].Path)
	}
	if got := reviewBody(t, (*seen)[1]); got != `{"key":"test.threshold","subject":{"id":12,"kind":"aff_campaign"}}` {
		t.Errorf("release sent %s", got)
	}
}

// Every refusal is a validation error with a next step, and nothing is sent.
func TestLearningRefusesBadFlagsBeforeSending(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{})
	cases := []struct {
		args []string
		want string
	}{
		{[]string{"learning", "hold"}, "--key is required"},
		{[]string{"learning", "release", "--subject", "ppc_network:3"}, "--key is required"},
		{[]string{"learning", "hold", "--key", "Bad Key"}, "--key must be"},
		{[]string{"learning", "hold", "--key", "a.b", "--subject", "ppc_network"}, "--subject must be"},
		{[]string{"learning", "hold", "--key", "a.b", "--subject", "ppc_network:0"}, "--subject must be"},
		{[]string{"learning", "hold", "--key", "a.b", "--subject", "ppc_network:12abc"}, "--subject must be"},
		{[]string{"learning", "hold", "--key", "a.b", "--subject", "offer:3"}, "--subject must be"},
		{[]string{"learning", "refresh", "--subject", ""}, "--subject was given an empty value"},
		{[]string{"learning", "refresh", "--subject", "landing_page:-2"}, "--subject must be"},
		{[]string{"--staged", "learning", "refresh"}, "--staged cannot apply"},
		{[]string{"--staged", "learning", "hold", "--key", "a.b"}, "--staged cannot apply"},
	}
	for _, c := range cases {
		_, _, err := executeCommand(c.args...)
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%q: err %v, want %q", c.args, err, c.want)
			continue
		}
		if exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("%q: exit %d hint %q, want a validation error with a hint", c.args, exitCodeForError(err), hintFor(err))
		}
	}
	if len(*seen) != 0 {
		t.Errorf("refused commands sent %+v", *seen)
	}
}

func TestLearningAPIFailuresCarryTheirHint(t *testing.T) {
	cases := []struct {
		status int
		body   string
		hint   string
	}{
		{409, `{"message":"Learning is already running for this account"}`, "try again in a minute"},
		{404, `{"message":"test.threshold is not learned for ppc_network 9 in this account"}`, "`p202 learning list`"},
		{403, `{"message":"Forbidden"}`, "access_to_campaign_data"},
		{422, `{"message":"Invalid key","field_errors":{"key":"is not a learned setting"}}`, "each setting's key"},
		{422, `{"message":"Validation failed","field_errors":{"subject.kind":"is required"}}`, "--subject takes"},
	}
	for _, c := range cases {
		srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
			w.WriteHeader(c.status)
			w.Write([]byte(c.body))
		}))
		tmp := t.TempDir()
		setTestHome(t, tmp)
		writeTestConfig(t, tmp, srv.URL, "test-key")
		_, _, err := executeCommand("learning", "release", "--key", "test.threshold", "--subject", "ppc_network:9")
		srv.Close()
		if err == nil || !strings.Contains(hintFor(err), c.hint) {
			t.Errorf("%d: err %v hint %q, want a hint with %q", c.status, err, hintFor(err), c.hint)
		}
	}
}

func TestLearningListAgainstADeadURLIsANetworkError(t *testing.T) {
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, "http://127.0.0.1:1", "test-key")
	_, _, err := executeCommand("learning", "list", "--json")
	if err == nil || exitCodeForError(err) != ExitNetwork {
		t.Fatalf("a dead URL should be a network error (exit %d), got %v", ExitNetwork, err)
	}
}
