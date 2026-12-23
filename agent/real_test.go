package main

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"strings"
	"testing"

	"p202-agent/internal/fakeplane"
)

// throwaway is a machine to throw away, with the agent installed on it, and a
// fake control plane and release page on its loopback.
type throwaway struct {
	t       *testing.T
	plane   *fakeplane.Plane
	zip     []byte
	version string
	ca      string
}

func newThrowaway(t *testing.T) *throwaway {
	t.Helper()
	if os.Getenv("P202_AGENT_THROWAWAY") != "yes" || os.Geteuid() != 0 {
		t.Skip("only on a machine to throw away")
	}
	m := &throwaway{t: t, version: os.Getenv("P202_AGENT_VERSION"), ca: "/tmp/p202-agent-ca.pem"}
	var err error
	if m.zip, err = os.ReadFile(os.Getenv("P202_AGENT_RELEASE")); err != nil {
		t.Fatal(err)
	}
	if m.plane, err = fakeplane.New(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(m.plane.Server.Close)
	listener, err := net.Listen("tcp", "127.0.0.1:18999")
	if err != nil {
		t.Fatal(err)
	}
	downloads := httptest.NewUnstartedServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { _, _ = w.Write(m.zip) }))
	downloads.Listener = listener
	downloads.StartTLS()
	t.Cleanup(downloads.Close)
	if err := os.WriteFile(m.ca, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: m.plane.Server.Certificate().Raw}), 0o644); err != nil {
		t.Fatal(err)
	}
	return m
}

func (m *throwaway) sha() string {
	sum := sha256.Sum256(m.zip)
	return hex.EncodeToString(sum[:])
}

func (m *throwaway) command(stdin, name string, args ...string) string {
	m.t.Helper()
	cmd := exec.Command(name, args...)
	cmd.Env = append(os.Environ(), "SSL_CERT_FILE="+m.ca)
	cmd.Stdin = strings.NewReader(stdin)
	out, err := cmd.CombinedOutput()
	if err != nil {
		m.t.Fatalf("%s %v: %v\n%s", name, args, err, out)
	}
	return string(out)
}

func (m *throwaway) pair(options ...string) {
	m.t.Helper()
	code, err := m.plane.PairingCode(nil)
	if err != nil {
		m.t.Fatal(err)
	}
	m.command(code+"\n", "/usr/local/bin/p202-agent", append([]string{"pair", "--server=" + m.plane.Server.URL}, options...)...)
}

// send has the agent do one job, and says what it answered.
func (m *throwaway) send(operation string, parameters map[string]any) map[string]any {
	m.t.Helper()
	claims := m.plane.Claims(operation, parameters)
	if _, err := m.plane.Enqueue(claims); err != nil {
		m.t.Fatal(err)
	}
	m.command("", "/usr/sbin/runuser", "-u", "p202-agent", "--", "env", "SSL_CERT_FILE="+m.ca, "/usr/local/bin/p202-agent", "run", "--once")
	result := m.plane.Results[claims["jti"].(string)]
	said, err := json.Marshal(result)
	if err != nil {
		m.t.Fatal(err)
	}
	m.t.Logf("%s: %s", operation, said)
	return result
}

func (m *throwaway) job(operation string, parameters map[string]any) map[string]any {
	m.t.Helper()
	result := m.send(operation, parameters)
	if result["status"] != "succeeded" {
		m.t.Fatalf("%s did not succeed", operation)
	}
	return result
}

// The whole of it as it is on a server: the agent as its own user, the helper
// through sudo as root, the site as www-data, a real release and a real
// database. It changes the machine it runs on, so it runs only where
// P202_AGENT_THROWAWAY=yes says that the machine is one to throw away:
//
//	go test -c -o real.test . && go build -ldflags "-X main.releases=https://127.0.0.1:18999" -o p202-agent .
//
// then, as root in a container with the packages of build/one-click/server/setup.sh, sudo,
// the binary at /usr/local/bin, the sudoers file and p202-bootstrap in place:
//
//	P202_AGENT_THROWAWAY=yes P202_AGENT_RELEASE=<zip of 1.9.83 or newer> P202_AGENT_VERSION=<its version> ./real.test -test.run RealServer
func TestOnARealServer(t *testing.T) {
	m := newThrowaway(t)
	command, job := m.command, m.job
	m.pair("--site=main=/srv/prosper202", "--database=p202_main")
	release := map[string]any{"site": "main", "version": m.version, "sha256": m.sha()}
	job("release", release)
	job("preflight", map[string]any{"site": "main"})
	job("database", map[string]any{"site": "main"})
	job("database", map[string]any{"site": "main"})
	job("cron", map[string]any{"site": "main"})
	job("verify", map[string]any{"site": "main"})

	owner := func(path string) string { return strings.TrimSpace(command("", "stat", "-c", "%U %a", path)) }
	for path, want := range map[string]string{
		"/srv/prosper202": "www-data 755", "/srv/prosper202/202-config.php": "www-data 640",
		"/var/lib/p202-agent": "p202-agent 700", "/var/lib/p202-agent/host.key": "p202-agent 600",
		"/etc/p202-agent/trust.json": "root 644", "/var/lib/p202-agent-helper/audit.log": "root 640",
	} {
		if got := owner(path); got != want {
			t.Errorf("%s is %s, not %s", path, got, want)
		}
	}
	if root := command("", "find", "/srv/prosper202", "-not", "-user", "www-data"); root != "" {
		t.Errorf("files the site's user does not own: %s", root)
	}
	grants := command("", "mysql", "-N", "--raw", "-e", "SHOW GRANTS FOR 'p202_main'@'localhost'")
	if !strings.Contains(grants, "GRANT USAGE ON *.*") || !strings.Contains(grants, "`p202\\_main`") {
		t.Errorf("the grants: %s", grants)
	}
	// The one sudo rule: nothing but the helper, and no argument to it.
	for _, args := range [][]string{{"id"}, {"/usr/local/bin/p202-agent", "revoke"}, {"/usr/local/bin/p202-agent", "helper", "x"}} {
		out, err := exec.Command("/usr/sbin/runuser", append([]string{"-u", "p202-agent", "--", "sudo", "-n"}, args...)...).CombinedOutput()
		if err == nil || !strings.Contains(string(out), "sudo:") {
			t.Errorf("sudo %v: %v %s", args, err, out)
		}
	}
	command("", "/usr/local/bin/p202-agent", "rotate")
	job("verify", map[string]any{"site": "main"})
	crontab := command("", "crontab", "-u", "www-data", "-l")
	command("", "/usr/local/bin/p202-agent", "revoke")
	if after := command("", "crontab", "-u", "www-data", "-l"); after != crontab || !strings.Contains(after, "202-cronjobs/index.php") {
		t.Errorf("revoking changed the crontab: %s", after)
	}
}

// The same on a cPanel server: a signed job makes an account and its install.
// build/cpanel/README.md says how to run it on a real one, and
// tests/live/whm-provision.sh runs it with stand-ins for cPanel's commands. It
// leaves the first account there, with its claim link in the output.
func TestOnAWHMServer(t *testing.T) {
	m := newThrowaway(t)
	domain, username := os.Getenv("P202_AGENT_DOMAIN"), os.Getenv("P202_AGENT_USERNAME")
	m.pair("--whm")
	wanted := func(site, domain, username string) map[string]any {
		return map[string]any{
			"site": site, "version": m.version, "sha256": m.sha(), "domain": domain, "username": username,
			"email": os.Getenv("P202_AGENT_EMAIL"), "folder": "p202",
		}
	}
	made := m.job("provision", wanted("first", domain, username))["evidence"].(map[string]any)
	link, _ := made["claim_url"].(string)
	if !strings.HasPrefix(link, "https://"+domain+"/p202/202-config/claim.php#code=") || made["new_account"] != true || made["complete"] != true {
		t.Fatalf("the answer: %v", made)
	}
	t.Logf("claim it at %s", link)

	state := func() string {
		home := strings.TrimSpace(m.command("", "sh", "-c", "echo ~"+username))
		return m.command("", "sh", "-c", `sha256sum "$1"/public_html/p202/202-config.php /var/lib/p202-agent-helper/tenants/*.json
stat -c "%n %U %a %Y" "$1"/public_html/p202 "$1"/public_html/p202/202-config.php
crontab -u "$2" -l; /usr/local/cpanel/bin/uapi --user="$2" --output=json Mysql list_databases`, "sh", home, username)
	}
	before := state()
	if !strings.Contains(before, "202-cronjobs/index.php") {
		t.Errorf("no crontab line: %s", before)
	}
	again := m.job("provision", wanted("first", domain, username))["evidence"].(map[string]any)
	if after := state(); after != before || again["already"] != true || again["claim_url"] != nil {
		t.Errorf("a repeat changed something:\n%s\n%s\n%v", before, after, again)
	}
	m.job("verify", map[string]any{"site": "first"})
	if left := m.command("", "find", "/var/lib/p202-agent-helper/work", "-mindepth", "1"); left != "" {
		t.Errorf("left behind: %s", left)
	}

	other := username[:min(len(username), 7)] + "x"
	fails := func(site, prefix string) {
		t.Helper()
		failed := m.send("provision", wanted(site, prefix+domain, other))
		if said, _ := failed["error"].(string); failed["status"] != "failed" || !strings.HasSuffix(said, "Nothing was left behind") {
			t.Errorf("%s: %v", prefix, failed)
		}
		listed := m.command("", "/usr/local/cpanel/bin/whmapi1", "--output=json", "listaccts", "searchtype=user", "searchmethod=exact", "search="+other)
		if strings.Contains(listed, prefix) {
			t.Errorf("the account is still there: %s", listed)
		}
	}
	if os.Getenv("P202_AGENT_STANDIN") == "yes" {
		fails("second", "p202-refused-") // the stand-in refuses its database user's rights
	}
	// Signed, but not a release: found out after the account is made.
	m.zip = []byte("not a zip")
	fails("third", "p202-fails-")
	if after := state(); after != before {
		t.Errorf("the first customer's changed:\n%s\n%s", before, after)
	}
}
