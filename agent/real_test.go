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
	if os.Getenv("P202_AGENT_THROWAWAY") != "yes" || os.Geteuid() != 0 {
		t.Skip("only on a machine to throw away")
	}
	zip, err := os.ReadFile(os.Getenv("P202_AGENT_RELEASE"))
	if err != nil {
		t.Fatal(err)
	}
	version := os.Getenv("P202_AGENT_VERSION")
	sum := sha256.Sum256(zip)
	plane, err := fakeplane.New()
	if err != nil {
		t.Fatal(err)
	}
	defer plane.Server.Close()
	listener, err := net.Listen("tcp", "127.0.0.1:18999")
	if err != nil {
		t.Fatal(err)
	}
	downloads := httptest.NewUnstartedServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { _, _ = w.Write(zip) }))
	downloads.Listener = listener
	downloads.StartTLS()
	defer downloads.Close()
	ca := "/tmp/p202-agent-ca.pem"
	if err := os.WriteFile(ca, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: plane.Server.Certificate().Raw}), 0o644); err != nil {
		t.Fatal(err)
	}
	command := func(stdin, name string, args ...string) string {
		t.Helper()
		cmd := exec.Command(name, args...)
		cmd.Env = append(os.Environ(), "SSL_CERT_FILE="+ca)
		cmd.Stdin = strings.NewReader(stdin)
		out, err := cmd.CombinedOutput()
		if err != nil {
			t.Fatalf("%s %v: %v\n%s", name, args, err, out)
		}
		return string(out)
	}
	code, err := plane.PairingCode(nil)
	if err != nil {
		t.Fatal(err)
	}
	command(code+"\n", "/usr/local/bin/p202-agent", "pair", "--server="+plane.Server.URL, "--site=main=/srv/prosper202", "--database=p202_main")

	job := func(operation string, parameters map[string]any) map[string]any {
		t.Helper()
		claims := plane.Claims(operation, parameters)
		if _, err := plane.Enqueue(claims); err != nil {
			t.Fatal(err)
		}
		command("", "/usr/sbin/runuser", "-u", "p202-agent", "--", "env", "SSL_CERT_FILE="+ca, "/usr/local/bin/p202-agent", "run", "--once")
		result := plane.Results[claims["jti"].(string)]
		said, err := json.Marshal(result)
		if err != nil {
			t.Fatal(err)
		}
		t.Logf("%s: %s", operation, said)
		if result["status"] != "succeeded" {
			t.Fatalf("%s did not succeed", operation)
		}
		return result
	}
	release := map[string]any{"site": "main", "version": version, "sha256": hex.EncodeToString(sum[:])}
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
