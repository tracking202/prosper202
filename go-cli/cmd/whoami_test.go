package cmd

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// identityServer answers health before authentication, as the API does, and
// everything else only for the key "good".
func identityServer(t *testing.T, capabilities string) *httptest.Server {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/versions"):
			w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
		case strings.HasSuffix(r.URL.Path, "/system/health"):
			w.Write([]byte(`{"data":{"status":"healthy"}}`))
		case r.Header.Get("Authorization") != "Bearer good":
			w.WriteHeader(401)
			w.Write([]byte(`{"message":"Invalid API key."}`))
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			w.Write([]byte(capabilities))
		case strings.HasSuffix(r.URL.Path, "/users/7"):
			w.Write([]byte(`{"data":{"user_id":7,"user_name":"ops","user_email":"ops@example.com"}}`))
		default:
			w.WriteHeader(404)
			w.Write([]byte(`{"message":"not found"}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv
}

const capabilitiesWithPrincipal = `{"data":{"features":{},"principal":{"user_id":7,"roles":["admin"],"scopes":["read","campaigns:write"]}}}`

// The health check is answered before authentication, so `config test`
// passed with any key. It now asks with the key, and a refused one is an
// auth error.
func TestConfigTestFailsForAKeyTheServerRefuses(t *testing.T) {
	srv := identityServer(t, capabilitiesWithPrincipal)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "not-the-key")
	_, _, err := executeCommand("config", "test")
	if err == nil {
		t.Fatal("config test passed with a key the server refuses")
	}
	if code := exitCodeForError(err); code != ExitAuth {
		t.Errorf("exit %d, want %d (auth)", code, ExitAuth)
	}
	if hint := hintFor(err); !strings.Contains(hint, "p202 config set-key") {
		t.Errorf("hint = %q, want it to name config set-key", hint)
	}
}

func TestConfigTestAndWhoamiNameTheKeysUser(t *testing.T) {
	srv := identityServer(t, capabilitiesWithPrincipal)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "good")

	stdout, _, err := executeCommand("config", "test", "--json")
	if err != nil {
		t.Fatalf("config test: %v", err)
	}
	if !strings.Contains(stdout, `"user_id": 7`) || !strings.Contains(stdout, `"campaigns:write"`) {
		t.Errorf("config test output lacks the principal:\n%s", stdout)
	}

	stdout, _, err = executeCommand("whoami", "--json")
	if err != nil {
		t.Fatalf("whoami: %v", err)
	}
	for _, want := range []string{`"user_id": 7`, `"user_name": "ops"`, `"admin"`, `"read"`, `"url": "` + srv.URL} {
		if !strings.Contains(stdout, want) {
			t.Errorf("whoami lacks %s:\n%s", want, stdout)
		}
	}
}

// A server from before the principal: the key authenticated, so config test
// passes; whoami cannot answer and says why rather than guessing.
func TestAServerWithoutThePrincipal(t *testing.T) {
	srv := identityServer(t, `{"data":{"features":{}}}`)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "good")
	if _, _, err := executeCommand("config", "test"); err != nil {
		t.Errorf("config test failed for a key the server accepted: %v", err)
	}
	_, _, err := executeCommand("whoami")
	if err == nil || !strings.Contains(hintFor(err), "predates") {
		t.Errorf("whoami: err = %v, hint %q", err, hintFor(err))
	}
}

// The server says which parts of Customer LTV the key may use, so an agent
// leaves out what its role would be refused; whoami passes the answer on.
func TestWhoamiShowsWhichLtvPartsTheKeyMayUse(t *testing.T) {
	srv := identityServer(t, `{"data":{"features":{},"principal":{"user_id":7,"roles":["Campaign optimizer"],`+
		`"scopes":["*"],"ltv":{"read":true,"settings_read":false,"crm_write":false,"incoming":true,"settings_write":false}}}}`)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "good")
	stdout, _, err := executeCommand("whoami", "--json")
	if err != nil {
		t.Fatalf("whoami: %v", err)
	}
	for _, want := range []string{`"ltv": {`, `"read": true`, `"settings_write": false`, `"crm_write": false`} {
		if !strings.Contains(stdout, want) {
			t.Errorf("whoami lacks %s:\n%s", want, stdout)
		}
	}
}

// whoami reads the principal following redirects, but a bound write never
// follows one: a profile URL that redirects gets no task_target, only the
// reason, and the direct URL still gets one.
func TestWhoamiIssuesNoTargetThroughARedirect(t *testing.T) {
	caps := `{"data":{"features":{},"principal":{"user_id":7,"target_id":"` + strings.Repeat("a", 64) + `","roles":["admin"],"scopes":["*"]}}}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		path := r.URL.Path
		switch {
		case strings.HasSuffix(path, "/versions"):
			w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
		case strings.HasPrefix(path, "/old/"):
			http.Redirect(w, r, "/new/"+strings.TrimPrefix(path, "/old/"), http.StatusTemporaryRedirect)
		case r.Header.Get("Authorization") != "Bearer good":
			w.WriteHeader(401)
		case strings.HasSuffix(path, "/capabilities"):
			w.Write([]byte(caps))
		default:
			w.WriteHeader(404)
			w.Write([]byte(`{"message":"not found"}`))
		}
	}))
	t.Cleanup(srv.Close)

	for _, tc := range []struct {
		path     string
		redirect bool
	}{{"/old", true}, {"/new", false}} {
		tmp := t.TempDir()
		setTestHome(t, tmp)
		writeTestConfig(t, tmp, srv.URL+tc.path, "good")
		stdout, _, err := executeCommand("whoami", "--json")
		if err != nil {
			t.Fatalf("%s: whoami: %v", tc.path, err)
		}
		issued := strings.Contains(stdout, `"task_target": "v1.7.`)
		if tc.redirect && (issued || !strings.Contains(stdout, "URL redirects")) {
			t.Errorf("%s: a redirecting URL was issued a target or not told why:\n%s", tc.path, stdout)
		}
		if !tc.redirect && !issued {
			t.Errorf("%s: the direct URL got no target:\n%s", tc.path, stdout)
		}
	}
}
