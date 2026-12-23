package main

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"p202-agent/internal/fakeplane"
	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

// These build the agent with a scratch root and run it as a program, against
// a fake control plane over TLS and a stand-in for the site's installer.
type bench struct {
	t      *testing.T
	root   string
	binary string
	plane  *fakeplane.Plane
	paths  host.Paths
	site   string
	calls  string // one line for each program the helper started
	zip    []byte
	env    []string
}

func newBench(t *testing.T) *bench {
	t.Helper()
	if os.Geteuid() == 0 {
		t.Skip("not as root: the site's user would be root")
	}
	b := &bench{t: t, root: t.TempDir(), zip: []byte("a release, as far as the stand-in knows")}
	b.paths, b.site = host.Under(b.root), b.root+"/srv/site"
	b.calls = b.root + "/calls"
	plane, err := fakeplane.New()
	if err != nil {
		t.Fatal(err)
	}
	b.plane = plane
	t.Cleanup(plane.Server.Close)
	downloads := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v1.9.84/prosper202-1.9.84.zip" {
			w.WriteHeader(http.StatusNotFound)
			return
		}
		_, _ = w.Write(b.zip)
	}))
	t.Cleanup(downloads.Close)

	b.write("/etc/machine-id", strings.Repeat("ab", 16)+"\n", 0o644)
	certs := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: plane.Server.Certificate().Raw})
	certs = append(certs, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: downloads.Certificate().Raw})...)
	b.write("/ca.pem", string(certs), 0o644)
	b.env = []string{"PATH=/usr/bin:/bin", "SSL_CERT_FILE=" + b.root + "/ca.pem", "SECRET_OF_THE_CALLER=1"}

	// Stand-ins: what they are given is what the tests look at.
	b.write("/usr/bin/php", `#!/bin/sh
printf 'php uid=%s env=%s args=%s\n' "$(id -u)" "$(env | cut -d= -f1 | sort | tr '\n' ' ')" "$*" >> `+b.calls+`
case "$1" in
  */p202-bootstrap) for a in "$@"; do case "$a" in --target=*) t=${a#--target=}; mkdir -p "$t/bin" "$t/202-config"; : > "$t/bin/p202-install"
     printf '%s\n' "\$version_string = '1.9.84';" > "$t/202-config/version.php";; esac; done; echo Unpacked; exit 0;;
esac
[ -e `+b.root+`/fail ] && { echo '{"ok":false,"complete":false,"steps":[],"error":{"step":"cron","message":"no crontab","hint":"install cron"}}'; exit 1; }
echo '{"ok":true,"complete":true,"steps":[{"step":"config","status":"done","detail":"d"}],"installed":true,"version":"1.9.84","claim_code":"p202own_secret","claim_url":"https://x/#code=p202own_secret","first_click_at":null}'
`, 0o755)
	b.write("/usr/bin/mysql", `#!/bin/sh
s=$(cat); printf 'mysql args=%s sql=%s\n' "$*" "$(printf '%s' "$s" | tr '\n' ' ')" >> `+b.calls+`
case "$s" in *COUNT*) [ -e `+b.root+`/taken ] && printf '1\n0\n' || printf '0\n0\n';; esac
`, 0o755)
	b.write("/usr/local/lib/p202-agent/p202-bootstrap", "<?php\n", 0o644)
	b.write("/srv/site/bin/p202-install", "", 0o755)
	b.write("/srv/site/202-config.php", "<?php // the site's\n", 0o640)

	b.binary = b.root + "/p202-agent"
	build := exec.Command("go", "build", "-o", b.binary, "-ldflags",
		"-X main.root="+b.root+" -X main.version=1.0.0 -X main.releases="+downloads.URL, ".")
	if out, err := build.CombinedOutput(); err != nil {
		t.Fatalf("go build: %v\n%s", err, out)
	}
	return b
}

func (b *bench) write(path, text string, mode os.FileMode) {
	b.t.Helper()
	if err := os.MkdirAll(filepath.Dir(b.root+path), 0o755); err != nil {
		b.t.Fatal(err)
	}
	if err := os.WriteFile(b.root+path, []byte(text), mode); err != nil {
		b.t.Fatal(err)
	}
}

func (b *bench) agent(stdin string, args ...string) (string, error) {
	cmd := exec.Command(b.binary, args...)
	cmd.Env, cmd.Stdin = b.env, strings.NewReader(stdin)
	out, err := cmd.CombinedOutput()
	return string(out), err
}

func (b *bench) must(stdin string, args ...string) string {
	b.t.Helper()
	out, err := b.agent(stdin, args...)
	if err != nil {
		b.t.Fatalf("p202-agent %v: %v\n%s", args, err, out)
	}
	return out
}

func (b *bench) pairArgs() []string {
	me, err := user.Current()
	if err != nil {
		b.t.Fatal(err)
	}
	return []string{
		"pair", "--server=" + b.plane.Server.URL, "--site=main=" + b.site, "--site-user=" + me.Username,
		"--php=" + b.root + "/usr/bin/php", "--database-client=" + b.root + "/usr/bin/mysql",
	}
}

func (b *bench) pair() {
	b.t.Helper()
	code, err := b.plane.PairingCode(nil)
	if err != nil {
		b.t.Fatal(err)
	}
	b.must(code+"\n", b.pairArgs()...)
}

func (b *bench) ran() string {
	b.t.Helper()
	data, err := os.ReadFile(b.calls)
	if err != nil && !os.IsNotExist(err) {
		b.t.Fatal(err)
	}
	return string(data)
}

func (b *bench) result(claims map[string]any) map[string]any {
	b.plane.Lock()
	defer b.plane.Unlock()
	return b.plane.Results[claims["jti"].(string)]
}

func (b *bench) job(claims map[string]any) map[string]any {
	b.t.Helper()
	if _, err := b.plane.Enqueue(claims); err != nil {
		b.t.Fatal(err)
	}
	b.must("", "run", "--once")
	return b.result(claims)
}

func site(extra map[string]any) map[string]any {
	parameters := map[string]any{"site": "main"}
	for name, value := range extra {
		parameters[name] = value
	}
	return parameters
}

func (b *bench) sha() string {
	sum := sha256.Sum256(b.zip)
	return hex.EncodeToString(sum[:])
}

func TestEachOperationRunsItsOneProgram(t *testing.T) {
	b := newBench(t)
	b.pair()
	uid := fmt.Sprint(os.Getuid())
	upgrade := site(map[string]any{"version": "1.9.84", "sha256": b.sha(), "backup_taken": true})
	for _, c := range []struct {
		operation string
		given     map[string]any
		args      string
	}{
		{"preflight", site(nil), "/bin/p202-install preflight --json"},
		{"database", site(nil), "/bin/p202-install install --json"},
		{"cron", site(nil), "/bin/p202-install cron --json"},
		{"verify", site(nil), "/bin/p202-install verify --cron-wait=0 --json"},
		{"upgrade", upgrade, "release.zip --sha256=" + b.sha() + " --backup-taken --json"},
	} {
		if err := os.RemoveAll(b.calls); err != nil {
			t.Fatal(err)
		}
		result := b.job(b.plane.Claims(c.operation, c.given))
		if result["status"] != "succeeded" {
			t.Fatalf("%s: %v", c.operation, result)
		}
		ran := b.ran()
		if strings.Count(ran, "\n") != 1 || !strings.HasSuffix(strings.TrimSpace(ran), c.args) {
			t.Errorf("%s started: %s", c.operation, ran)
		}
		if !strings.HasPrefix(ran, "php uid="+uid) || strings.Contains(ran, "SECRET_OF_THE_CALLER") {
			t.Errorf("%s ran as someone else, or with the caller's environment: %s", c.operation, ran)
		}
		answer, err := json.Marshal(result)
		if err != nil {
			t.Fatal(err)
		}
		if strings.Contains(string(answer), "p202own_") != (c.operation == "database") {
			t.Errorf("only database answers with the owner's code; %s: %s", c.operation, answer)
		}
	}
	work, err := os.ReadDir(b.paths.Boundary + "/work")
	if err != nil || len(work) != 0 {
		t.Errorf("the release was left behind: %v %v", work, err)
	}
	if out := b.must("", "audit"); strings.Count(out, "each following") != 2 {
		t.Errorf("audit: %s", out)
	}
}

func TestAReleaseAndItsDatabaseOnAnEmptyServer(t *testing.T) {
	b := newBench(t)
	b.pair()
	if err := os.RemoveAll(b.site); err != nil {
		t.Fatal(err)
	}
	if result := b.job(b.plane.Claims("cron", site(nil))); result["status"] != "failed" || !strings.Contains(result["error"].(string), "run a release job first") {
		t.Fatalf("cron with no site: %v", result)
	}
	release := site(map[string]any{"version": "1.9.84", "sha256": b.sha()})
	if result := b.job(b.plane.Claims("release", release)); result["status"] != "succeeded" {
		t.Fatalf("release: %v", result)
	}
	again := b.job(b.plane.Claims("release", release))
	if again["status"] != "succeeded" || again["evidence"].(map[string]any)["already"] != true {
		t.Fatalf("release again: %v", again)
	}
	if strings.Count(b.ran(), "p202-bootstrap") != 1 {
		t.Fatalf("a release that is there was unpacked again: %s", b.ran())
	}

	b.write("/taken", "", 0o644)
	if result := b.job(b.plane.Claims("database", site(nil))); result["status"] != "failed" || !strings.Contains(result["error"].(string), "was left alone") {
		t.Fatalf("a database that exists: %v", result)
	}
	if strings.Contains(b.ran(), "CREATE") {
		t.Fatalf("something was made in a database that exists: %s", b.ran())
	}
	if err := os.Remove(b.root + "/taken"); err != nil {
		t.Fatal(err)
	}

	// Cut short after the user was made: the next job goes on with its password.
	b.write("/fail", "", 0o644)
	if result := b.job(b.plane.Claims("database", site(nil))); result["status"] != "failed" || result["error"] != "cron: no crontab install cron" {
		t.Fatalf("a failed install: %v", result)
	}
	if err := os.Remove(b.root + "/fail"); err != nil {
		t.Fatal(err)
	}
	b.write("/taken", "", 0o644)
	if result := b.job(b.plane.Claims("database", site(nil))); result["status"] != "succeeded" {
		t.Fatalf("resumed: %v", result)
	}
	var made []string
	for _, line := range strings.Split(b.ran(), "\n") {
		if strings.Contains(line, "CREATE USER") {
			made = append(made, line)
		}
	}
	if len(made) != 2 || made[0] != made[1] || !strings.Contains(made[0], "mysql args=--batch --skip-column-names --user=root sql=") {
		t.Fatalf("the database user: %v", made)
	}
	if !strings.Contains(b.ran(), "P202_DB_PASS") || strings.Contains(b.ran(), "args="+b.site+"/bin/p202-install install --db-pass") {
		t.Fatalf("the password's way to the installer: %s", b.ran())
	}
	if left, err := os.ReadDir(b.paths.Boundary + "/db"); err != nil || len(left) != 0 {
		t.Fatalf("the password was kept: %v %v", left, err)
	}
}

// Each of these is refused by the agent and, given straight to the helper, by
// the helper: it is root's, and does not take the agent's word.
func TestWhatIsRefused(t *testing.T) {
	b := newBench(t)
	b.pair()
	_, stranger, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	now := time.Now().Unix()
	edit := func(change func(map[string]any)) string {
		claims := b.plane.Claims("verify", site(nil))
		change(claims)
		token, err := protocol.Sign(protocol.TypeJob, b.plane.Kid, b.plane.Key, claims)
		if err != nil {
			t.Fatal(err)
		}
		return token
	}
	given := func(operation string, parameters map[string]any) string {
		return edit(func(c map[string]any) { c["operation"], c["parameters"] = operation, parameters })
	}
	sign := func(typ, kid string, key ed25519.PrivateKey) string {
		token, err := protocol.Sign(typ, kid, key, b.plane.Claims("verify", site(nil)))
		if err != nil {
			t.Fatal(err)
		}
		return token
	}
	good := strings.Split(edit(func(map[string]any) {}), ".")
	other := strings.Split(given("cron", site(nil)), ".")
	unsigned := protocol.B64.EncodeToString([]byte(`{"alg":"none","typ":"p202-job+jws","kid":"fake-1"}`)) + "." + good[1] + "."
	release := func(name string, value any) string {
		p := site(map[string]any{"version": "1.9.84", "sha256": b.sha()})
		p[name] = value
		return given("release", p)
	}
	cases := []struct{ name, envelope, says string }{
		{"another key", sign(protocol.TypeJob, b.plane.Kid, stranger), "the signature is wrong"},
		{"an unknown key", sign(protocol.TypeJob, "fake-2", stranger), "does not trust"},
		{"no signature", unsigned, "alg is not EdDSA"},
		{"claims swapped", good[0] + "." + other[1] + "." + good[2], "the signature is wrong"},
		{"a pairing code as a job", sign(protocol.TypePairing, b.plane.Kid, b.plane.Key), "typ is not"},
		{"another host", edit(func(c map[string]any) { c["aud"] = "host_somebodyelse" }), "its aud is not this host's"},
		{"another control plane", edit(func(c map[string]any) { c["iss"] = "https://other.example" }), "its iss is not this host's"},
		{"expired", edit(func(c map[string]any) { c["iat"], c["exp"] = now-700, now-1 }), "it has expired"},
		{"not yet made", edit(func(c map[string]any) { c["iat"], c["exp"] = now+600, now+900 }), "dated in the future"},
		{"valid for a year", edit(func(c map[string]any) { c["exp"] = now + 31536000 }), "valid for longer than"},
		{"no expiry", edit(func(c map[string]any) { delete(c, "exp") }), `"exp" is missing`},
		{"an id that is a path", edit(func(c map[string]any) { c["jti"] = "../../../../etc/cron.d/x" }), "its jti is not an id"},
		{"an unknown claim", edit(func(c map[string]any) { c["command"] = "id" }), `"command" is not a known field`},
		{"an unknown operation", given("exec", site(nil)), `"exec" is not an operation`},
		{"an operation in capitals", given("VERIFY", site(nil)), "is not an operation"},
		{"a command in the parameters", given("verify", site(map[string]any{"args": "--x"})), `"args" is not a known field`},
		{"no site", given("verify", map[string]any{}), `"site" is missing`},
		{"a site that is a path", given("verify", map[string]any{"site": "../../etc"}), "is not a site"},
		{"a site that is a full path", given("verify", map[string]any{"site": "/etc"}), "is not a site"},
		{"a site that is a command", given("verify", map[string]any{"site": "main;id"}), "is not a site"},
		{"a site that is an option", given("verify", map[string]any{"site": "--target=x"}), "is not a site"},
		{"a site with a new line", given("verify", map[string]any{"site": "main\n"}), "is not a site"},
		{"a site as a list", given("verify", map[string]any{"site": []string{"main"}}), "has the wrong type"},
		{"a version that is a path", release("version", "../../1.9.84"), "is not a version"},
		{"a version that is a command", release("version", "1.9.84$(id)"), "is not a version"},
		{"a digest that is a command", release("sha256", "`id`"), "is not a sha256"},
		{"a digest that is missing", given("release", site(map[string]any{"version": "1.9.84"})), `"sha256" is missing`},
		{"a release's address", release("url", "https://evil.example/x.zip"), `"url" is not a known field`},
		{"an upgrade with no backup", given("upgrade", site(map[string]any{"version": "1.9.84", "sha256": b.sha(), "backup_taken": false})), "needs a backup"},
		{"no job at all", "x", "not three parts"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			job := fakeplane.ID()
			b.plane.EnqueueRaw(job, fakeplane.ID(), c.envelope)
			b.must("", "run", "--once")
			b.plane.Lock()
			result := b.plane.Results[job]
			b.plane.Unlock()
			said, _ := result["error"].(string)
			if result["status"] != "failed" || !strings.HasPrefix(said, "refused: ") || !strings.Contains(said, c.says) {
				t.Errorf("the agent: %v", result)
			}
			out := b.must(c.envelope+"\n", "helper")
			if !strings.Contains(out, `"error":"refused: `) || !strings.Contains(strings.ReplaceAll(out, `\"`, `"`), c.says) {
				t.Errorf("the helper: %s", out)
			}
		})
	}
	// This one passes every check but the helper's own list of sites.
	if out := b.must(given("verify", map[string]any{"site": "other"})+"\n", "helper"); !strings.Contains(out, "has no site") {
		t.Errorf("a site it does not have: %s", out)
	}
	if ran := b.ran(); ran != "" {
		t.Errorf("something was run: %s", ran)
	}
}

func TestAJobIsDoneOnce(t *testing.T) {
	b := newBench(t)
	b.pair()
	claims := b.plane.Claims("cron", site(nil))
	envelope, err := b.plane.Enqueue(claims)
	if err != nil {
		t.Fatal(err)
	}
	b.must("", "run", "--once")
	b.plane.EnqueueRaw(claims["jti"].(string), claims["lease_id"].(string), envelope)
	b.must("", "run", "--once")
	if result := b.result(claims); result["error"] != "refused: this job was given before" {
		t.Errorf("a replay: %v", result)
	}
	if out := b.must(envelope+"\n", "helper"); !strings.Contains(out, "given before") {
		t.Errorf("a replay to the helper: %s", out)
	}
	if strings.Count(b.ran(), "\n") != 1 {
		t.Errorf("it ran again: %s", b.ran())
	}
}

func TestAReleaseThatIsNotTheOneSignedIsNotInstalled(t *testing.T) {
	b := newBench(t)
	b.pair()
	signed := b.sha()
	b.zip = append(b.zip, '!')
	for _, operation := range []string{"release", "upgrade"} {
		given := site(map[string]any{"version": "1.9.84", "sha256": signed})
		if operation == "upgrade" {
			given["backup_taken"] = true
		} else if err := os.RemoveAll(b.site); err != nil {
			t.Fatal(err)
		}
		if operation == "upgrade" {
			b.write("/srv/site/bin/p202-install", "", 0o755)
		}
		result := b.job(b.plane.Claims(operation, given))
		if result["status"] != "failed" || !strings.Contains(result["error"].(string), "its SHA-256 differs") {
			t.Errorf("%s: %v", operation, result)
		}
	}
	if b.ran() != "" {
		t.Errorf("something was run: %s", b.ran())
	}
}

func TestPairingRefusals(t *testing.T) {
	b := newBench(t)
	now := time.Now().Unix()
	code := func(edit func(map[string]any)) string {
		made, err := b.plane.PairingCode(edit)
		if err != nil {
			t.Fatal(err)
		}
		return made
	}
	good := code(nil)
	for name, c := range map[string]struct{ code, says string }{
		"expired":          {code(func(c map[string]any) { c["iat"], c["exp"] = now-1200, now-600 }), "it has expired"},
		"long":             {code(func(c map[string]any) { c["exp"] = now + 86400 }), "valid for longer than"},
		"another server's": {code(func(c map[string]any) { c["iss"] = "https://other.example" }), `is from "https://other.example"`},
		"changed":          {good[:len(good)-10] + "AAAAAAAAAA", "refused"},
		"not a code":       {"hello", "does not begin with"},
	} {
		if out, err := b.agent(c.code+"\n", b.pairArgs()...); err == nil || !strings.Contains(out, c.says) {
			t.Errorf("%s: %v %s", name, err, out)
		}
	}
	if out, err := b.agent(good+"\n", append(b.pairArgs(), "--key-fingerprint="+strings.Repeat("0", 64))...); err == nil || !strings.Contains(out, "fingerprint you gave") {
		t.Errorf("another key's fingerprint: %v %s", err, out)
	}
	for _, request := range b.plane.Requests {
		if strings.Contains(request, "enroll") {
			t.Errorf("a refused code was sent: %v", b.plane.Requests)
		}
	}
	b.must(good+"\n", b.pairArgs()...)
	if out, err := b.agent(code(nil)+"\n", b.pairArgs()...); err == nil || !strings.Contains(out, "paired already") {
		t.Errorf("pairing twice: %v %s", err, out)
	}
	b.must("", "revoke")
	if out, err := b.agent(good+"\n", b.pairArgs()...); err == nil || !strings.Contains(out, "pairing_not_open") {
		t.Errorf("a code used before: %v %s", err, out)
	}
	if _, err := os.Stat(b.paths.State + "/" + host.CurrentKey); !os.IsNotExist(err) {
		t.Errorf("a key was left after a pairing that failed: %v", err)
	}
}

func TestDisableRotateAndRevokeLeaveTheSiteAlone(t *testing.T) {
	b := newBench(t)
	b.pair()
	siteBefore := b.siteFiles()

	b.must("", "disable")
	claims := b.plane.Claims("verify", site(nil))
	envelope, err := b.plane.Enqueue(claims)
	if err != nil {
		t.Fatal(err)
	}
	requests := len(b.plane.Requests)
	b.must("", "run", "--once")
	if len(b.plane.Requests) != requests || b.result(claims) != nil {
		t.Errorf("a disabled agent asked for work")
	}
	if out := b.must(envelope+"\n", "helper"); !strings.Contains(out, "is disabled on this host") {
		t.Errorf("a disabled helper: %s", out)
	}
	b.must("", "enable")
	b.must("", "run", "--once")
	if b.result(claims)["status"] != "succeeded" {
		t.Errorf("enabled again: %v", b.result(claims))
	}

	key := func() string {
		data, err := os.ReadFile(b.paths.State + "/" + host.CurrentKey)
		if err != nil {
			t.Fatal(err)
		}
		return string(data)
	}
	first := key()
	b.must("", "rotate")
	second := key()
	b.plane.LoseAnswer["/agent/v1/keys/rotate"] = true
	if out, err := b.agent("", "rotate"); err == nil || !strings.Contains(out, "run rotate again") {
		t.Errorf("a lost answer: %v %s", err, out)
	}
	b.must("", "rotate")
	third := key()
	if first == second || second == third {
		t.Error("the key did not change")
	}
	if result := b.job(b.plane.Claims("verify", site(nil))); result["status"] != "succeeded" {
		t.Errorf("after the rotations: %v", result)
	}
	b.write("/var/lib/p202-agent/"+host.CurrentKey, first, 0o600)
	if out, err := b.agent("", "run", "--once"); err == nil || !strings.Contains(out, "bad_signature") {
		t.Errorf("the old key still works: %v %s", err, out)
	}
	b.write("/var/lib/p202-agent/"+host.CurrentKey, third, 0o600)

	b.plane.Revoked = true
	if out := b.must("", "run", "--once"); !strings.Contains(out, "revoked this host") {
		t.Errorf("revoked there: %s", out)
	}
	b.must("", "revoke")
	if out := b.must(envelope+"\n", "helper"); !strings.Contains(out, "not paired") {
		t.Errorf("a revoked helper: %s", out)
	}
	if after := b.siteFiles(); after != siteBefore {
		t.Errorf("the site changed:\n%s\n%s", siteBefore, after)
	}
}

func TestRevokingWithTheControlPlaneAwaySaysSo(t *testing.T) {
	b := newBench(t)
	b.pair()
	b.plane.Server.Close()
	out, err := b.agent("", "revoke")
	if err == nil || !strings.Contains(out, "revoke it there too") {
		t.Errorf("%v %s", err, out)
	}
	if out := b.must("", "status"); !strings.Contains(out, "Not paired") {
		t.Errorf("still paired: %s", out)
	}
}

func TestAResultIsDeliveredAfterALostAnswer(t *testing.T) {
	b := newBench(t)
	b.pair()
	claims := b.plane.Claims("verify", site(nil))
	if _, err := b.plane.Enqueue(claims); err != nil {
		t.Fatal(err)
	}
	b.plane.LoseAnswer["/agent/v1/jobs/"+claims["jti"].(string)+"/result"] = true
	if out, err := b.agent("", "run", "--once"); err == nil {
		t.Fatalf("the lost answer was not noticed: %s", out)
	}
	b.plane.Results = map[string]map[string]any{}
	b.must("", "run", "--once")
	if b.result(claims)["status"] != "succeeded" || strings.Count(b.ran(), "\n") != 1 {
		t.Errorf("%v %s", b.result(claims), b.ran())
	}
}

func TestACopiedDiskOrAFileOthersMayChangeIsNotUsed(t *testing.T) {
	b := newBench(t)
	b.pair()
	envelope, err := b.plane.Enqueue(b.plane.Claims("verify", site(nil)))
	if err != nil {
		t.Fatal(err)
	}
	refused := func(says string) {
		t.Helper()
		if out, err := b.agent("", "run", "--once"); err == nil || !strings.Contains(out, says) {
			t.Errorf("the agent: %v %s", err, out)
		}
		if out := b.must(envelope+"\n", "helper"); !strings.Contains(out, says) {
			t.Errorf("the helper: %s", out)
		}
	}
	b.write("/etc/machine-id", strings.Repeat("cd", 16)+"\n", 0o644)
	refused("not the machine that was paired")
	b.write("/etc/machine-id", strings.Repeat("ab", 16)+"\n", 0o644)
	if err := os.Chmod(b.paths.Trust+"/trust.json", 0o666); err != nil {
		t.Fatal(err)
	}
	refused("may be changed by more than its owner")
	if err := os.Chmod(b.paths.Trust+"/trust.json", 0o644); err != nil {
		t.Fatal(err)
	}
	if out := b.must(envelope+"\n", "helper"); !strings.Contains(out, "succeeded") {
		t.Errorf("put right: %s", out)
	}
}

func TestAnEditedAuditLogShows(t *testing.T) {
	b := newBench(t)
	b.pair()
	b.job(b.plane.Claims("verify", site(nil)))
	path := b.paths.Boundary + "/audit.log"
	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, bytes.Replace(data, []byte(`"operation":"verify"`), []byte(`"operation":"cron"`), 1), 0o640); err != nil {
		t.Fatal(err)
	}
	if out, err := b.agent("", "audit"); err == nil || !strings.Contains(out, "line 2") {
		t.Errorf("%v %s", err, out)
	}
}

func (b *bench) siteFiles() string {
	b.t.Helper()
	var all strings.Builder
	err := filepath.Walk(b.site, func(path string, info os.FileInfo, err error) error {
		if err != nil {
			return err
		}
		fmt.Fprintln(&all, path, info.Mode(), info.ModTime().UnixNano(), info.Size())
		return nil
	})
	if err != nil {
		b.t.Fatal(err)
	}
	return all.String()
}
