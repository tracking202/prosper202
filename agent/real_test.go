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

// unmarked reads a crontab without the mark, which is new each time its line is added.
const unmarked = "sed 's/P202_CRON_MARK=[0-9a-f]*/P202_CRON_MARK/'"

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
	fingerprint, err := m.plane.SigningKey().Fingerprint()
	if err != nil {
		m.t.Fatal(err)
	}
	m.command(m.plane.PairingCode()+"\n", "/usr/local/bin/p202-agent",
		append([]string{"pair", "--server=" + m.plane.Server.URL, "--key-fingerprint=" + fingerprint}, options...)...)
}

// send has the agent do one job, and says what it answered.
func (m *throwaway) send(deployment, operation string, parameters map[string]any) map[string]any {
	m.t.Helper()
	claims := m.plane.Claims(deployment, operation, parameters)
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

func (m *throwaway) job(deployment, operation string, parameters map[string]any) map[string]any {
	m.t.Helper()
	result := m.send(deployment, operation, parameters)
	if result["status"] != "succeeded" {
		m.t.Fatalf("%s did not succeed", operation)
	}
	shown, _ := result["evidence"].(map[string]any)
	return shown
}

func (m *throwaway) wanted(domain string, username, folder, email any) map[string]any {
	return map[string]any{
		"tenant_id": tenant, "tracking_domain": domain, "plan_code": "hosted", "cpanel_username": username,
		"previous_deployment_id": nil, "migrate_data": false, "folder": folder, "contact_email": email,
		"release": map[string]any{"version": m.version, "sha256": m.sha()},
	}
}

func checks(domain string) map[string]any {
	return map[string]any{"tracking_domain": domain, "require_data_migrated": false}
}

// The whole of it as it is on a server: the agent as its own user, the helper
// through sudo as root, the site as www-data, a real release and a real
// database. It changes the machine it runs on, so it runs only where
// P202_AGENT_THROWAWAY=yes says that the machine is one to throw away:
//
//	go test -c -o real.test . && go build -ldflags "-X main.releases=https://127.0.0.1:18999" -o p202-agent .
//
// then, as root in a container with the packages of build/one-click/server/setup.sh, sudo, a
// running cron, the binary at /usr/local/bin, the sudoers file and p202-bootstrap in place:
//
//	P202_AGENT_THROWAWAY=yes P202_AGENT_RELEASE=<zip of 1.9.83 or newer> P202_AGENT_VERSION=<its version> ./real.test -test.run RealServer
func TestOnARealServer(t *testing.T) {
	m := newThrowaway(t)
	command := m.command
	m.pair("--site=main=/srv/prosper202", "--database=p202_main")
	made := m.job(deployment, "provision", m.wanted(domain, nil, nil, nil))
	if link, _ := made["claim_url"].(string); !strings.HasPrefix(link, "https://"+domain+"/202-config/claim.php#code=p202own_") {
		t.Fatalf("no link: %v", made)
	}
	m.job(deployment, "provision", m.wanted(domain, nil, nil, nil))
	m.job(deployment, "verify", checks(domain))

	owner := func(path string) string { return strings.TrimSpace(command("", "stat", "-c", "%U %a", path)) }
	for path, want := range map[string]string{
		"/srv/prosper202": "www-data 755", "/srv/prosper202/202-config.php": "www-data 640",
		"/var/lib/p202-agent": "p202-agent 700", "/var/lib/p202-agent/host.key": "p202-agent 600",
		"/etc/p202-agent/trust.json": "root 644", "/var/lib/p202-agent-helper/audit.log": "root 640",
		"/var/lib/p202-agent-helper/installs": "root 700",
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
	crontab := func() string { return command("", "sh", "-c", "crontab -u www-data -l 2> /dev/null | "+unmarked) }
	scheduled := crontab()
	m.job(deployment, "suspend", map[string]any{"keep_redirects": false})
	if got := owner("/srv/prosper202"); got != "root 700" || strings.Contains(crontab(), "202-cronjobs") {
		t.Errorf("suspended, the directory is %s, and the crontab: %s", got, crontab())
	}
	m.job(deployment, "resume", map[string]any{})
	if got := owner("/srv/prosper202"); got != "www-data 755" || crontab() != scheduled || !strings.Contains(scheduled, "202-cronjobs/index.php") {
		t.Errorf("resumed, the directory is %s, and the crontab: %s", got, crontab())
	}
	m.job(deployment, "suspend", map[string]any{"keep_redirects": true})
	m.job(deployment, "resume", map[string]any{})
	m.job(deployment, "verify", checks(domain))
	m.job(deployment, "terminate", map[string]any{"reason": "over", "retain_data_days": 0})
	databases := command("", "mysql", "-N", "-e", "SHOW DATABASES")
	if _, err := os.Lstat("/srv/prosper202"); !os.IsNotExist(err) || strings.Contains(databases, "p202_main") || strings.Contains(crontab(), "202-cronjobs") {
		t.Errorf("after the end: %v %s %s", err, databases, crontab())
	}
	m.job(deployment[:len(deployment)-1]+"d", "provision", m.wanted(domain, nil, nil, nil))
	scheduled = crontab()
	command("", "/usr/local/bin/p202-agent", "revoke")
	if after := crontab(); after != scheduled || !strings.Contains(after, "202-cronjobs/index.php") {
		t.Errorf("revoking changed the crontab: %s", after)
	}
}

// The same on a cPanel server: a signed job makes an account and its install.
// build/cpanel/README.md says how to run it on a real one, and
// tests/live/whm-provision.sh runs it with stand-ins for cPanel's commands. It
// leaves the first account there, with its claim link in the output.
func TestOnAWHMServer(t *testing.T) {
	m := newThrowaway(t)
	domain, username, email := os.Getenv("P202_AGENT_DOMAIN"), os.Getenv("P202_AGENT_USERNAME"), os.Getenv("P202_AGENT_EMAIL")
	m.pair("--whm")
	wanted := m.wanted(domain, username, "p202", email)
	made := m.job(deployment, "provision", wanted)
	if link, _ := made["claim_url"].(string); !strings.HasPrefix(link, "https://"+domain+"/p202/202-config/claim.php#code=p202own_") || made["cpanel_username"] != username {
		t.Fatalf("the answer: %v", made)
	}

	home := strings.TrimSpace(m.command("", "sh", "-c", "echo ~"+username))
	state := func() string {
		return m.command("", "sh", "-c", `sha256sum "$1"/public_html/p202/202-config.php /var/lib/p202-agent-helper/installs/*.json
stat -c "%n %U %a %Y" "$1"/public_html/p202 "$1"/public_html/p202/202-config.php
crontab -u "$2" -l | `+unmarked+`; /usr/local/cpanel/bin/uapi --user="$2" --output=json Mysql list_databases`, "sh", home, username)
	}
	before := state()
	if !strings.Contains(before, "202-cronjobs/index.php") {
		t.Errorf("no crontab line: %s", before)
	}
	again := m.job(deployment, "provision", wanted)
	if after := state(); after != before || again["claim_url"] == made["claim_url"] || again["claim_url"] == nil {
		t.Errorf("a repeat changed something, or has no new link:\n%s\n%s\n%v", before, after, again)
	}
	m.job(deployment, "verify", checks(domain))
	mode := func() string {
		return strings.TrimSpace(m.command("", "stat", "-c", "%U %a", home+"/public_html/p202"))
	}
	was := mode()
	m.job(deployment, "suspend", map[string]any{"keep_redirects": false})
	if mode() != "root 700" {
		t.Errorf("suspended, the directory is %s", mode())
	}
	m.job(deployment, "resume", map[string]any{})
	if mode() != was {
		t.Errorf("resumed, the directory is %s, not %s", mode(), was)
	}
	m.job(deployment, "suspend", map[string]any{"keep_redirects": true})
	m.job(deployment, "resume", map[string]any{})
	if after := state(); after != before {
		t.Errorf("suspended and resumed, it changed:\n%s\n%s", before, after)
	}
	link, _ := m.job(deployment, "invite", map[string]any{})["claim_url"].(string)
	t.Logf("claim it at %s", link)
	if left := m.command("", "find", "/var/lib/p202-agent-helper/work", "-mindepth", "1"); left != "" {
		t.Errorf("left behind: %s", left)
	}

	other := username[:min(len(username), 7)] + "x"
	gone := func(prefix string) {
		t.Helper()
		listed := m.command("", "/usr/local/cpanel/bin/whmapi1", "--output=json", "listaccts", "searchtype=user", "searchmethod=exact", "search="+other)
		if strings.Contains(listed, prefix) {
			t.Errorf("the account is still there: %s", listed)
		}
	}
	ended := "dep_" + strings.Repeat("d", 32)
	m.job(ended, "provision", m.wanted("p202-ended-"+domain, other, "p202", email))
	m.job(ended, "terminate", map[string]any{"reason": "over", "retain_data_days": 0})
	gone("p202-ended-")
	fails := func(id, prefix string) {
		t.Helper()
		failed := m.send("dep_"+strings.Repeat(id, 32), "provision", m.wanted(prefix+domain, other, "p202", email))
		if said, _ := failed["error"].(string); failed["status"] != "failed" || !strings.HasSuffix(said, "Nothing was left behind") {
			t.Errorf("%s: %v", prefix, failed)
		}
		gone(prefix)
	}
	if os.Getenv("P202_AGENT_STANDIN") == "yes" {
		fails("e", "p202-refused-") // the stand-in refuses its database user's rights
	}
	// Signed, but not a release: found out after the account is made.
	m.zip = []byte("not a zip")
	fails("f", "p202-fails-")
	if after := state(); after != before {
		t.Errorf("the first customer's changed:\n%s\n%s", before, after)
	}
}
