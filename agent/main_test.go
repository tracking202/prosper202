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
	"maps"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"p202-agent/internal/fakeplane"
	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

// phpStandIn is the release's own PHP: ROOT/say-<command> holds an answer to
// give instead, and ROOT/mute-<command> has it act once and say nothing.
const phpStandIn = `#!/bin/sh
printf 'php uid=%s env=%s args=%s\n' "$(id -u)" "$(env | cut -d= -f1 | sort | tr '\n' ' ')" "$*" >> ROOT/calls
url=; target=
for a in "$@"; do case "$a" in --url=*) url=${a#--url=};; --target=*) target=${a#--target=};; esac; done
case "$1" in */p202-bootstrap)
  [ -e "$target/bin" ] && { echo "not empty" >&2; exit 1; }
  mkdir -p "$target/bin" "$target/202-config"; : > "$target/bin/p202-install"
  printf '%s\n' "\$version_string = '1.9.84';" > "$target/202-config/version.php"; echo Unpacked; exit 0;;
esac
site=${1%/bin/p202-install}
[ -e ROOT/say-$2 ] && { cat ROOT/say-$2; exit 1; }
[ "$(cat ROOT/cp/refuse 2> /dev/null)" = "$2" ] && { printf '{"ok":false,"complete":false,"steps":[],"error":{"step":"%s","message":"no","hint":"h"}}' "$2"; exit 1; }
[ -z "$P202_DB_PASS" ] || echo "$P202_DB_PASS" > ROOT/pass
status=0; more=; steps='{"step":"config","status":"done","detail":"d"}'
owned=false; [ -e ROOT/owned ] && owned=true
link=",\"claim_code\":\"x\",\"claim_url\":\"$url/202-config/claim.php#code=p202own_$(printf '%043d' $$)\""
case "$2" in
install) : > "$site/202-config.php"; more=",\"installed\":$owned"; [ $owned = true ] || more="$more$link";;
invite) more="$link";;
verify) more=",\"installed\":$owned,\"version\":\"1.9.84\",\"synthetic_click_id\":\"41\",\"synthetic_conversion_id\":\"7\""
  [ -e ROOT/counts ] && more="$more,$(cat ROOT/counts)"
  steps="$steps,{\"step\":\"recording\",\"status\":\"done\"}"
  if [ -e ROOT/nocron ]; then status=3; steps="$steps,{\"step\":\"cron-run\",\"status\":\"unconfirmed\"}"; else steps="$steps,{\"step\":\"cron-run\",\"status\":\"done\"}"; fi;;
upgrade) [ -e ROOT/unmoved ] || printf '%s\n' "\$version_string = '1.9.85';" > "$site/202-config/version.php"
  [ -e ROOT/counts ] && more=",$(cat ROOT/counts)";;
licence) cat > ROOT/licence; s=done; [ $owned = true ] || { s=unconfirmed; status=3; }; steps="{\"step\":\"licence\",\"status\":\"$s\"}";;
esac
[ -e ROOT/mute-$2 ] && { rm ROOT/mute-$2; exit 9; }
[ "$(cat ROOT/cp/mute 2> /dev/null)" = "$2" ] && { rm ROOT/cp/mute; exit 9; }
echo "{\"ok\":true,\"complete\":true,\"steps\":[$steps]$more,\"first_click_at\":null}"
exit $status
`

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
		if r.URL.Path != "/v1.9.84/prosper202-1.9.84.zip" && r.URL.Path != "/v1.9.85/prosper202-1.9.85.zip" {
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
	b.write("/usr/bin/php", strings.ReplaceAll(phpStandIn, "ROOT", b.root), 0o755)
	b.write("/usr/bin/mysql", `#!/bin/sh
s=$(cat); printf 'mysql args=%s sql=%s\n' "$*" "$(printf '%s' "$s" | tr '\n' ' ')" >> `+b.calls+`
case "$s" in *COUNT*) [ -e `+b.root+`/taken ] && printf '1\n0\n' || printf '0\n0\n';; esac
`, 0o755)
	b.write("/usr/local/lib/p202-agent/p202-bootstrap", "<?php\n", 0o644)
	b.write("/srv/.keep", "", 0o644)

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
	b.must(b.plane.PairingCode()+"\n", b.pairArgs()...)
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

// calls that were made since the last time this was asked
func (b *bench) since() string {
	b.t.Helper()
	ran := b.ran()
	if err := os.WriteFile(b.calls, nil, 0o644); err != nil {
		b.t.Fatal(err)
	}
	return ran
}

func (b *bench) job(claims map[string]any) map[string]any {
	b.t.Helper()
	if _, err := b.plane.Enqueue(claims); err != nil {
		b.t.Fatal(err)
	}
	b.must("", "run", "--once")
	return b.result(claims)
}

func (b *bench) sha() string {
	sum := sha256.Sum256(b.zip)
	return hex.EncodeToString(sum[:])
}

func (b *bench) release(version string) map[string]any {
	return map[string]any{"version": version, "sha256": b.sha()}
}

func with(parameters map[string]any, extra map[string]any) map[string]any {
	all := maps.Clone(parameters)
	maps.Copy(all, extra)
	return all
}

const domain = "track.customer.com"

func (b *bench) wanted(extra map[string]any) map[string]any {
	return with(map[string]any{
		"tenant_id": tenant, "tracking_domain": domain, "plan_code": "hosted", "cpanel_username": nil,
		"previous_deployment_id": nil, "migrate_data": false, "folder": nil, "contact_email": nil, "release": b.release("1.9.84"),
	}, extra)
}

var (
	tenant     = "ten_" + strings.Repeat("b", 32)
	deployment = "dep_" + strings.Repeat("c", 32)
)

func (b *bench) do(operation string, parameters map[string]any) map[string]any {
	b.t.Helper()
	return b.job(b.plane.Claims(deployment, operation, parameters))
}

var verifies = map[string]any{"tracking_domain": domain, "require_data_migrated": false}

func evidence(t *testing.T, result map[string]any) map[string]any {
	t.Helper()
	found, _ := result["evidence"].(map[string]any)
	if result["status"] != "succeeded" || found == nil {
		t.Fatalf("not done: %v", result)
	}
	return found
}

func succeeded(t *testing.T, result map[string]any) {
	t.Helper()
	if result["status"] != "succeeded" {
		t.Fatalf("not done: %v", result)
	}
}

func failedWith(t *testing.T, result map[string]any, says string) {
	t.Helper()
	if said, _ := result["error"].(string); result["status"] != "failed" || !strings.Contains(said, says) {
		t.Errorf("wanted %q: %v", says, result)
	}
}

// note is what root keeps of the install, changed by edit.
func (b *bench) note(edit func(map[string]any)) map[string]any {
	b.t.Helper()
	path := b.paths.Boundary + "/installs/" + deployment + ".json"
	data, err := os.ReadFile(path)
	if err != nil {
		b.t.Fatal(err)
	}
	var note map[string]any
	if err := json.Unmarshal(data, &note); err != nil {
		b.t.Fatal(err)
	}
	if edit != nil {
		edit(note)
		if data, err = json.Marshal(note); err != nil {
			b.t.Fatal(err)
		}
		if err := os.WriteFile(path, data, 0o600); err != nil {
			b.t.Fatal(err)
		}
	}
	return note
}

// hour lets the next turn do what is done every hour.
func (b *bench) hour() string {
	b.t.Helper()
	if err := os.Remove(b.paths.State + "/hourly"); err != nil && !os.IsNotExist(err) {
		b.t.Fatal(err)
	}
	return b.must("", "run", "--once")
}

func exists(path string) bool {
	_, err := os.Lstat(path)
	return err == nil
}

func TestAnInstallFromItsFirstJobToItsLast(t *testing.T) {
	b := newBench(t)
	b.pair()
	uid := fmt.Sprint(os.Getuid())
	made := evidence(t, b.do("provision", b.wanted(nil)))
	link, _ := made["claim_url"].(string)
	if !strings.HasPrefix(link, "https://"+domain+"/202-config/claim.php#code=p202own_") || made["owned"] != false ||
		made["url"] != "https://"+domain || made["clickserver_version"] != "1.9.84" || made["cpanel_username"] != nil {
		t.Fatalf("%v", made)
	}
	ran := b.since()
	order := []string{"SELECT COUNT(*)", "p202-bootstrap --zip=", "p202-install preflight", "CREATE USER", "p202-install install --url=https://" + domain +
		" --tenant-id=" + tenant + " --deployment-id=" + deployment + " --db-host=localhost --db-name=prosper202 --db-user=prosper202 --json", "p202-install cron --cron-wait=0"}
	at := -1
	for _, part := range order {
		next := strings.Index(ran, part)
		if next <= at {
			t.Errorf("%q is not after the ones before it: %s", part, ran)
		}
		at = next
	}
	if strings.Count(ran, "php uid="+uid) != 4 || strings.Contains(ran, "SECRET_OF_THE_CALLER") || strings.Count(ran, "P202_DB_PASS") != 1 {
		t.Errorf("who ran, and with what: %s", ran)
	}
	logs := b.log("/var/lib/p202-agent-helper/audit.log") + b.log("/var/lib/p202-agent/audit.log")
	if note := b.note(nil); note["password"] != nil || strings.Contains(logs, "p202own_") {
		t.Errorf("a secret is kept: %v %s", note, logs)
	}

	// The control plane sent it again: nothing is made twice, and there is a new link.
	again := evidence(t, b.do("provision", b.wanted(nil)))
	if other, _ := again["claim_url"].(string); other == link || other == "" {
		t.Errorf("again: %v", again)
	}
	if ran := b.since(); strings.Contains(ran, "p202-bootstrap") || strings.Contains(ran, "CREATE") || strings.Contains(ran, "--db-") {
		t.Errorf("again: %s", ran)
	}
	failedWith(t, b.do("provision", b.wanted(map[string]any{"tracking_domain": "other.customer.com"})), "asked for before with another")

	checked := evidence(t, b.do("verify", verifies))
	if checked["synthetic_click_id"] != "41" || checked["synthetic_conversion_id"] != "7" || checked["conversion_persisted"] != true || checked["workers_healthy"] != true {
		t.Errorf("verify: %v", checked)
	}
	b.write("/nocron", "", 0o644)
	unhealthy := b.do("verify", verifies)
	if failedWith(t, unhealthy, "cron job was not seen to run"); unhealthy["retryable"] != true {
		t.Errorf("verify with no cron: %v", unhealthy)
	}
	b.remove("/nocron")
	failedWith(t, b.do("verify", with(verifies, map[string]any{"tracking_domain": "other.customer.com"})), "for another domain")
	failedWith(t, b.do("verify", with(verifies, map[string]any{"require_data_migrated": true})), "was not moved")

	if invited := evidence(t, b.do("invite", map[string]any{})); invited["owned"] != false || invited["claim_url"] == link {
		t.Errorf("invite: %v", invited)
	}
	b.write("/owned", "", 0o644)
	if invited := evidence(t, b.do("invite", map[string]any{})); invited["owned"] != true || invited["claim_url"] != nil {
		t.Errorf("invite with an owner: %v", invited)
	}
	if owned := evidence(t, b.do("provision", b.wanted(nil))); owned["owned"] != true || owned["claim_url"] != nil {
		t.Errorf("provision with an owner: %v", owned)
	}
	b.since()

	succeeded(t, b.do("suspend", map[string]any{"keep_redirects": true}))
	if ran := b.since(); !strings.HasSuffix(ran, "/bin/p202-install pause --json\n") || strings.Count(ran, "\n") != 1 || b.mode() != 0o755 {
		t.Errorf("suspend: %s %o", ran, b.mode())
	}
	upgrade := map[string]any{"release": b.release("1.9.85"), "backup_taken": true}
	failedWith(t, b.do("upgrade", upgrade), "resume it first")
	succeeded(t, b.do("resume", map[string]any{}))
	if ran := b.since(); !strings.HasSuffix(ran, "/bin/p202-install resume --json\n") || strings.Count(ran, "\n") != 1 {
		t.Errorf("resume: %s", ran)
	}
	succeeded(t, b.do("suspend", map[string]any{"keep_redirects": false}))
	if ran := b.since(); !strings.HasSuffix(ran, "/bin/p202-install cron --remove --json\n") || b.mode() != 0o700 {
		t.Errorf("suspend all of it: %s %o", ran, b.mode())
	}
	failedWith(t, b.do("verify", verifies), "resume it first")
	succeeded(t, b.do("resume", map[string]any{}))
	if ran := b.since(); !strings.Contains(ran, "/bin/p202-install cron --cron-wait=0") || !strings.Contains(ran, "/bin/p202-install resume") || b.mode() != 0o755 {
		t.Errorf("resume all of it: %s %o", ran, b.mode())
	}

	b.write("/unmoved", "", 0o644)
	failedWith(t, b.do("upgrade", upgrade), "the files are of version 1.9.84")
	b.remove("/unmoved")
	b.since()
	b.write("/counts", `"core_files_changed":3,"extensions_enabled":2000000,"extensions_failing":-1`, 0o644)
	upgraded := evidence(t, b.do("upgrade", upgrade))
	if upgraded["clickserver_version"] != "1.9.85" || upgraded["core_files_changed"] != 3.0 || upgraded["extensions_enabled"] != 1e6 {
		t.Errorf("upgrade: %v", upgraded)
	}
	if _, given := upgraded["extensions_failing"]; given {
		t.Errorf("a count that is none was sent: %v", upgraded)
	}
	if ran := b.since(); !strings.HasSuffix(strings.TrimSpace(ran), "release.zip --sha256="+b.sha()+" --backup-taken --json") {
		t.Errorf("upgrade: %s", ran)
	}

	ends := map[string]any{"reason": "partner_request", "retain_data_days": 30}
	succeeded(t, b.do("terminate", ends))
	if ran := b.since(); b.mode() != 0o700 || !strings.Contains(ran, "cron --remove") || strings.Contains(ran, "DROP") {
		t.Errorf("terminate: %s %o", ran, b.mode())
	}
	failedWith(t, b.do("resume", map[string]any{}), "was ended")
	failedWith(t, b.do("provision", b.wanted(nil)), "was ended")
	other := b.plane.Claims("dep_"+strings.Repeat("d", 32), "provision", b.wanted(nil))
	failedWith(t, b.job(other), "its data is kept on this server until")
	other = b.plane.Claims("dep_"+strings.Repeat("d", 32), "provision", b.wanted(map[string]any{"tracking_domain": "other.customer.com"}))
	failedWith(t, b.job(other), "every site this server's operator named")
	b.hour()
	if note := b.note(nil); !exists(b.site) || note["due"].(float64)-note["ended"].(float64) != 30*86400 {
		t.Fatalf("deleted before its time, or due at another: %v", note)
	}
	b.note(func(n map[string]any) { n["due"] = time.Now().Unix() - 1 })
	b.since()
	b.hour()
	if ran := b.since(); exists(b.site) || !strings.Contains(ran, "DROP DATABASE IF EXISTS `prosper202`; DROP USER IF EXISTS 'prosper202'@'localhost';") {
		t.Errorf("not deleted when due: %v %s", exists(b.site), ran)
	}
	if left, err := os.ReadDir(b.paths.Boundary + "/installs"); err != nil || len(left) != 0 {
		t.Errorf("the note is still there: %v %v", left, err)
	}
	if !strings.Contains(b.log("/var/lib/p202-agent-helper/audit.log"), `"event":"data deleted"`) {
		t.Error("the log does not say that the data was deleted")
	}
	succeeded(t, b.do("terminate", ends))
	failedWith(t, b.do("verify", verifies), "has no install of that deployment")

	work, err := os.ReadDir(b.paths.Boundary + "/work")
	if err != nil || len(work) != 0 {
		t.Errorf("a release was left behind: %v %v", work, err)
	}
	if out := b.must("", "audit"); strings.Count(out, "each following") != 2 {
		t.Errorf("audit: %s", out)
	}
}

func (b *bench) log(path string) string {
	b.t.Helper()
	data, err := os.ReadFile(b.root + path)
	if err != nil {
		b.t.Fatal(err)
	}
	return string(data)
}

func (b *bench) mode() os.FileMode {
	b.t.Helper()
	info, err := os.Stat(b.site)
	if err != nil {
		b.t.Fatal(err)
	}
	return info.Mode().Perm()
}

func (b *bench) remove(path string) {
	b.t.Helper()
	if err := os.Remove(b.root + path); err != nil {
		b.t.Fatal(err)
	}
}

func TestAnInstallCutShortIsFinishedByTheNextJob(t *testing.T) {
	b := newBench(t)
	b.pair()
	b.write("/taken", "", 0o644)
	failedWith(t, b.do("provision", b.wanted(nil)), "was left alone")
	if exists(b.site) || strings.Contains(b.since(), "CREATE") {
		t.Fatal("something was made beside a database that exists")
	}
	b.remove("/taken")
	b.write("/srv/site/theirs", "x", 0o644)
	failedWith(t, b.do("provision", b.wanted(nil)), "is not empty")
	b.remove("/srv/site/theirs")

	b.write("/say-install", `{"ok":false,"complete":false,"steps":[],"error":{"step":"database","message":"no way in","hint":"look"}}`, 0o644)
	failedWith(t, b.do("provision", b.wanted(nil)), "database: no way in look. What was made is kept; the next try goes on from it")
	failedWith(t, b.do("verify", verifies), "was not finished")
	b.remove("/say-install")
	b.write("/taken", "", 0o644) // it is there now, and this agent's
	b.write("/mute-cron", "", 0o644)
	mute := b.do("provision", b.wanted(nil))
	if failedWith(t, mute, "no answer"); mute["retryable"] != true {
		t.Errorf("%v", mute)
	}
	evidence(t, b.do("provision", b.wanted(nil)))
	var users []string
	for _, line := range strings.Split(b.since(), "\n") {
		if strings.Contains(line, "CREATE USER") {
			users = append(users, line)
		}
	}
	if len(users) != 2 || users[0] != users[1] || !strings.Contains(users[0], "mysql args=--batch --skip-column-names --user=root sql=") {
		t.Errorf("the database user: %v", users)
	}
}

// One that never ran keeps nothing: all of what was made goes with the job.
func TestEndingAnInstallThatNeverRanDeletesItAtOnce(t *testing.T) {
	b := newBench(t)
	b.pair()
	b.write("/say-preflight", `{"ok":false,"complete":false,"steps":[{"step":"php","status":"failed"}]}`, 0o644)
	failedWith(t, b.do("provision", b.wanted(nil)), "failed: php")
	if !exists(b.site + "/bin") {
		t.Fatal("the release was not unpacked, so this proves nothing")
	}
	b.since()
	succeeded(t, b.do("terminate", map[string]any{"reason": "provision_failed", "retain_data_days": 0}))
	if exists(b.site) || !strings.Contains(b.since(), "DROP DATABASE") || exists(b.paths.Boundary+"/installs/"+deployment+".json") {
		t.Error("something of it is left")
	}
}

// Another directory at the site's place is not emptied, and neither is what a
// link in the site points to.
func TestOnlyTheDirectoryThatWasShutIsDeleted(t *testing.T) {
	b := newBench(t)
	b.pair()
	evidence(t, b.do("provision", b.wanted(nil)))
	b.write("/outside/file", "x", 0o644)
	if err := os.Symlink(b.root+"/outside", b.site+"/link"); err != nil {
		t.Fatal(err)
	}
	succeeded(t, b.do("terminate", map[string]any{"reason": "partner_request", "retain_data_days": 1}))
	b.note(func(n map[string]any) { n["due"] = 1 })
	if err := os.Rename(b.site, b.root+"/srv/moved"); err != nil {
		t.Fatal(err)
	}
	b.write("/srv/site/theirs", "x", 0o644)
	b.since()
	out, err := b.agent("", "run", "--once")
	if err != nil {
		t.Fatalf("%v %s", err, out)
	}
	b.removeMark()
	if out, err = b.agent("", "run", "--once"); err == nil || !strings.Contains(out, "another directory is where the site was") {
		t.Errorf("%v %s", err, out)
	}
	if !exists(b.site+"/theirs") || strings.Contains(b.since(), "DROP") {
		t.Error("another directory was emptied, or half of the install was deleted")
	}
	b.remove("/srv/site/theirs")
	b.remove("/srv/site")
	if err := os.Rename(b.root+"/srv/moved", b.site); err != nil {
		t.Fatal(err)
	}
	b.hour()
	if exists(b.site) || !exists(b.root+"/outside/file") {
		t.Errorf("the site: %v, what its link pointed to: %v", exists(b.site), exists(b.root+"/outside/file"))
	}
}

func (b *bench) removeMark() {
	b.t.Helper()
	b.remove("/var/lib/p202-agent/hourly")
}

func TestAnInstallIsGivenItsLicenceOnceItHasAnOwner(t *testing.T) {
	b := newBench(t)
	b.pair()
	evidence(t, b.do("provision", b.wanted(nil)))
	now := time.Now().Unix()
	sign := func(change map[string]any) string {
		token, err := protocol.Sign(protocol.TypeLicence, b.plane.Kid, b.plane.Key, with(map[string]any{
			"iss": b.plane.Server.URL, "jti": "ent_" + strings.Repeat("e", 32), "sub": tenant, "deployment_id": deployment,
			"tracking_domain": domain, "license_class": "customer", "iat": now, "exp": now + 35*86400,
		}, change))
		if err != nil {
			t.Fatal(err)
		}
		return token
	}
	first := sign(nil)
	b.plane.Licences[deployment] = first
	b.hour()
	if exists(b.root + "/licence") {
		t.Fatal("a licence was given without what it is checked against")
	}
	b.plane.Documents = map[string]any{"code": 200, "key_document": "the.key.document", "revocations": "the.revoked.list"}
	b.hour()
	want := `{"p202_licence":1,"entitlement":"` + first + `","key_document":"the.key.document","revocations":"the.revoked.list"}`
	if got := b.log("/licence"); got != want {
		t.Errorf("%s\n%s", got, want)
	}
	b.since()
	b.hour() // not taken: there was no owner
	b.write("/owned", "", 0o644)
	b.hour()
	if n := strings.Count(b.since(), "p202-install licence --url=https://"+domain+" --json"); n != 2 {
		t.Errorf("offered %d times", n)
	}
	b.hour()
	if ran := b.since(); ran != "" {
		t.Errorf("given again: %s", ran)
	}
	b.plane.Licences[deployment] = sign(map[string]any{"exp": now + 39*86400})
	b.must("", "run", "--once")
	if ran := b.since(); ran != "" {
		t.Errorf("asked for before its hour: %s", ran)
	}
	succeeded(t, b.do("verify", verifies))
	b.must("", "run", "--once")
	if !strings.Contains(b.since(), "p202-install licence") {
		t.Error("the next licence was not given")
	}
	for says, change := range map[string]map[string]any{
		"another tenant or domain":  {"sub": "ten_" + strings.Repeat("0", 32)},
		"another tenant or domain ": {"tracking_domain": "other.customer.com"},
		"its iss is not":            {"iss": "https://other.example"},
		"valid for longer than":     {"exp": now + 366*86400},
	} {
		b.plane.Licences[deployment] = sign(change)
		b.removeMark()
		if out, err := b.agent("", "run", "--once"); err == nil || !strings.Contains(out, strings.TrimSpace(says)) {
			t.Errorf("%s: %v %s", says, err, out)
		}
	}
	if strings.Contains(b.since(), "p202-install licence") {
		t.Error("a licence that is not this install's reached it")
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
		claims := b.plane.Claims(deployment, "verify", verifies)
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
		token, err := protocol.Sign(typ, kid, key, b.plane.Claims(deployment, "verify", verifies))
		if err != nil {
			t.Fatal(err)
		}
		return token
	}
	good := strings.Split(edit(func(map[string]any) {}), ".")
	other := strings.Split(given("resume", map[string]any{}), ".")
	unsigned := protocol.B64.EncodeToString([]byte(`{"alg":"none","typ":"p202-job+jws","kid":"fake-1"}`)) + "." + good[1] + "."
	provision := func(name string, value any) string { return given("provision", b.wanted(map[string]any{name: value})) }
	release := func(name string, value any) string {
		return provision("release", with(b.release("1.9.84"), map[string]any{name: value}))
	}
	missing := b.wanted(nil)
	delete(missing, "folder")
	cases := []struct{ name, envelope, says string }{
		{"another key", sign(protocol.TypeJob, b.plane.Kid, stranger), "the signature is wrong"},
		{"an unknown key", sign(protocol.TypeJob, "fake-2", stranger), "does not trust"},
		{"no signature", unsigned, "alg is not EdDSA"},
		{"claims swapped", good[0] + "." + other[1] + "." + good[2], "the signature is wrong"},
		{"a licence as a job", sign(protocol.TypeLicence, b.plane.Kid, b.plane.Key), "typ is not"},
		{"another host", edit(func(c map[string]any) { c["aud"] = fakeplane.ID("hst") }), "its aud is not this host's"},
		{"another control plane", edit(func(c map[string]any) { c["iss"] = "https://other.example" }), "its iss is not this host's"},
		{"expired", edit(func(c map[string]any) { c["iat"], c["exp"] = now-700, now-1 }), "it has expired"},
		{"not yet made", edit(func(c map[string]any) { c["iat"], c["exp"] = now+600, now+900 }), "dated in the future"},
		{"valid for a year", edit(func(c map[string]any) { c["exp"] = now + 31536000 }), "valid for longer than"},
		{"no expiry", edit(func(c map[string]any) { delete(c, "exp") }), `"exp" is missing`},
		{"an id that is a path", edit(func(c map[string]any) { c["jti"] = "../../../../etc/cron.d/x" }), "is not a jti"},
		{"a deployment that is a path", edit(func(c map[string]any) { c["deployment_id"] = "../../etc/x" }), "is not a deployment_id"},
		{"a host's id as a deployment", edit(func(c map[string]any) { c["deployment_id"] = fakeplane.ID("hst") }), "is not a deployment_id"},
		{"no attempt", edit(func(c map[string]any) { delete(c, "attempt") }), `"attempt" is missing`},
		{"attempt none", edit(func(c map[string]any) { c["attempt"] = 0 }), "its attempt is not a count"},
		{"an unknown claim", edit(func(c map[string]any) { c["command"] = "id" }), `"command" is not a known field`},
		{"an unknown operation", given("exec", map[string]any{}), `"exec" is not an operation`},
		{"an operation in capitals", given("VERIFY", verifies), "is not an operation"},
		{"a command in the parameters", given("resume", map[string]any{"args": "--x"}), `"args" is not a known field`},
		{"parameters as a list", edit(func(c map[string]any) { c["parameters"] = []string{} }), "not a JSON object"},
		{"a field left out", given("provision", missing), `"folder" is missing`},
		{"a domain that is a command", provision("tracking_domain", "shop.example;id"), "is not a tracking_domain"},
		{"a domain of one word", provision("tracking_domain", "localhost"), "is not a tracking_domain"},
		{"a domain that is an address", provision("tracking_domain", "192.0.2.1"), "is not a tracking_domain"},
		{"a domain too long", provision("tracking_domain", strings.Repeat("a.", 130)+"example"), "is not a tracking_domain"},
		{"a domain as a list", provision("tracking_domain", []string{domain}), "has the wrong type"},
		{"a user name that is an option", provision("cpanel_username", "--root"), "is not a cpanel_username"},
		{"a user name in capitals", provision("cpanel_username", "Root"), "is not a cpanel_username"},
		{"a folder that is a path", provision("folder", "../p202"), "is not a folder"},
		{"an e-mail with a header", provision("contact_email", "a@b.example\nX: y"), "is not a contact_email"},
		{"a plan with a space", provision("plan_code", "Small plan"), "is not a plan_code"},
		{"a package", provision("package", "Large"), `"package" is not a known field`},
		{"data to be moved as text", provision("migrate_data", "yes"), "has the wrong type"},
		{"a version that is a path", release("version", "../../1.9.84"), "is not a version"},
		{"a version that is a command", release("version", "1.9.84$(id)"), "is not a version"},
		{"a digest that is a command", release("sha256", "`id`"), "is not a sha256"},
		{"a digest that is missing", provision("release", map[string]any{"version": "1.9.84"}), `"sha256" is missing`},
		{"a release's address", release("url", "https://evil.example/x.zip"), `"url" is not a known field`},
		{"an upgrade with no backup", given("upgrade", map[string]any{"release": b.release("1.9.85"), "backup_taken": false}), "needs a backup"},
		{"keeping data for ever", given("terminate", map[string]any{"reason": "x", "retain_data_days": 99999}), "not a number of days"},
		{"keeping data for less than nothing", given("terminate", map[string]any{"reason": "x", "retain_data_days": -1}), "not a number of days"},
		{"no job at all", "x", "not three parts"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			job := fakeplane.ID("job")
			b.plane.EnqueueRaw(job, fakeplane.ID("lea"), c.envelope)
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
	// These pass every check of the envelope, and are not this server's.
	for says, envelope := range map[string]string{
		"has no install of that deployment": given("verify", verifies),
		"does not move an install's data":   provision("migrate_data", true),
		"is not a cPanel server":            provision("folder", "p202"),
		"is not a cPanel server, ":          provision("cpanel_username", "shop"),
	} {
		if out := b.must(envelope+"\n", "helper"); !strings.Contains(out, `"failed"`) || !strings.Contains(out, strings.TrimRight(says, ", ")) {
			t.Errorf("%s: %s", says, out)
		}
	}
	if ran := b.ran(); ran != "" {
		t.Errorf("something was run: %s", ran)
	}
}

// The control plane hands out a job whose lease ran out again, numbered; the
// same envelope is good once.
func TestAJobIsDoneOnceForEachTimeItIsHandedOut(t *testing.T) {
	b := newBench(t)
	b.pair()
	evidence(t, b.do("provision", b.wanted(nil)))
	b.since()
	claims := b.plane.Claims(deployment, "resume", map[string]any{})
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
	if n := strings.Count(b.since(), "\n"); n != 1 {
		t.Errorf("it ran %d times", n)
	}
	other := b.plane.Claims(deployment, "resume", map[string]any{})
	if envelope, err = protocol.Sign(protocol.TypeJob, b.plane.Kid, b.plane.Key, other); err != nil {
		t.Fatal(err)
	}
	for says, leased := range map[string][2]any{"job": {fakeplane.ID("job"), other["lease_id"]}, "lease": {other["jti"], fakeplane.ID("lea")}} {
		b.plane.EnqueueRaw(leased[0].(string), leased[1].(string), envelope)
		b.must("", "run", "--once")
		if result := b.result(map[string]any{"jti": leased[0]}); result["error"] != "refused: its envelope is another job's" {
			t.Errorf("under another %s's id: %v", says, result)
		}
	}
	claims["attempt"], claims["lease_id"] = 3, fakeplane.ID("lea")
	succeeded(t, b.job(claims))
	claims["attempt"], claims["lease_id"] = 2, fakeplane.ID("lea")
	failedWith(t, b.job(claims), "given before")
	if n := strings.Count(b.since(), "\n"); n != 1 {
		t.Errorf("the later attempts ran %d times", n)
	}
}

func TestAReleaseThatIsNotTheOneSignedIsNotInstalled(t *testing.T) {
	b := newBench(t)
	b.pair()
	signed := b.release("1.9.84")
	good := b.zip
	b.zip = append(slices.Clone(good), '!')
	failedWith(t, b.do("provision", b.wanted(map[string]any{"release": signed})), "its SHA-256 differs")
	if b.ran() != "" || exists(b.site) {
		t.Errorf("something was run: %s", b.ran())
	}
	b.zip = good
	evidence(t, b.do("provision", b.wanted(nil)))
	b.since()
	b.zip = append(slices.Clone(good), '!')
	failedWith(t, b.do("upgrade", map[string]any{"release": signed, "backup_taken": true}), "its SHA-256 differs")
	if b.ran() != "" {
		t.Errorf("something was run: %s", b.ran())
	}
}

func TestPairingRefusals(t *testing.T) {
	b := newBench(t)
	for name, code := range map[string]string{
		"a signed code of before": "p202pair.eyJhbGciOiJFZERTQSJ9.e30.AAAA", "not a code": "hello", "cut": b.plane.PairingCode()[:50], "nothing": "",
	} {
		if out, err := b.agent(code+"\n", b.pairArgs()...); err == nil || !strings.Contains(out, "not a pairing code") {
			t.Errorf("%s: %v %s", name, err, out)
		}
	}
	if len(b.plane.Requests) != 0 {
		t.Errorf("a refused code was sent: %v", b.plane.Requests)
	}
	if out, err := b.agent("x\n", append(b.pairArgs(), "--whm")...); err == nil || !strings.Contains(out, "one of the two") {
		t.Errorf("both kinds of server: %v %s", err, out)
	}
	if out, err := b.agent("x\n", "pair", "--server="+b.plane.Server.URL, "--whm"); err == nil || !strings.Contains(out, "is for a cPanel server") {
		t.Errorf("--whm with no cPanel: %v %s", err, out)
	}
	unpaired := func() {
		t.Helper()
		if out := b.must("", "status"); !strings.Contains(out, "Not paired") || exists(b.paths.State+"/"+host.CurrentKey) {
			t.Errorf("a key or a pairing was left: %s", out)
		}
	}
	first := b.plane.PairingCode()
	second := b.plane.PairingCode()
	if out, err := b.agent(first+"\n", b.pairArgs()...); err == nil || !strings.Contains(out, "pairing_not_open") {
		t.Errorf("a code that was replaced: %v %s", err, out)
	}
	unpaired()
	if out, err := b.agent(second+"\n", append(b.pairArgs(), "--key-fingerprint="+strings.Repeat("0", 64))...); err == nil || !strings.Contains(out, "not the one you gave") {
		t.Errorf("another key's fingerprint: %v %s", err, out)
	}
	if unpaired(); !b.plane.Revoked {
		t.Error("the control plane still has a host nobody trusts")
	}

	// A lost answer is asked for again, with the same key.
	fingerprint, err := b.plane.SigningKey().Fingerprint()
	if err != nil {
		t.Fatal(err)
	}
	b.plane.LoseAnswer["/agent/v1/enroll"] = true
	code := b.plane.PairingCode()
	b.must(code+"\n", append(b.pairArgs(), "--key-fingerprint="+strings.ToUpper(fingerprint))...)
	if out, err := b.agent(b.plane.PairingCode()+"\n", b.pairArgs()...); err == nil || !strings.Contains(out, "paired already") {
		t.Errorf("pairing twice: %v %s", err, out)
	}
	b.must("", "revoke")
	if out, err := b.agent(code+"\n", b.pairArgs()...); err == nil || !strings.Contains(out, "pairing_not_open") {
		t.Errorf("a code used before: %v %s", err, out)
	}
	unpaired()
}

func TestDisableRotateAndRevokeLeaveTheSiteAlone(t *testing.T) {
	b := newBench(t)
	b.pair()
	evidence(t, b.do("provision", b.wanted(nil)))
	siteBefore := b.siteFiles()

	b.must("", "disable")
	claims := b.plane.Claims(deployment, "verify", verifies)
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
	if out := b.must("due\n", "helper"); !strings.Contains(out, "is disabled on this host") {
		t.Errorf("a disabled helper, for what is due: %s", out)
	}
	b.must("", "enable")
	b.must("", "run", "--once")
	if b.result(claims)["status"] != "succeeded" {
		t.Errorf("enabled again: %v", b.result(claims))
	}

	key := func() string { return b.log("/var/lib/p202-agent/" + host.CurrentKey) }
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
	succeeded(t, b.do("verify", verifies))
	b.write("/var/lib/p202-agent/"+host.CurrentKey, first, 0o600)
	if out, err := b.agent("", "run", "--once"); err == nil || !strings.Contains(out, "unauthorized") {
		t.Errorf("the old key still works: %v %s", err, out)
	}
	b.write("/var/lib/p202-agent/"+host.CurrentKey, third, 0o600)

	b.plane.Revoked = true
	if out := b.must("", "run", "--once"); !strings.Contains(out, "revoked this host") {
		t.Errorf("revoked there: %s", out)
	}
	b.must("", "revoke")
	b.note(func(n map[string]any) { n["ended"], n["due"] = 1, 1 })
	for _, given := range []string{envelope, "due"} {
		if out := b.must(given+"\n", "helper"); !strings.Contains(out, "not paired") {
			t.Errorf("a revoked helper: %s", out)
		}
	}
	if after := b.siteFiles(); after != siteBefore {
		t.Errorf("the site changed:\n%s\n%s", siteBefore, after)
	}

	// Paired with another control plane, the server does not hand it the install.
	b.note(func(n map[string]any) { delete(n, "ended"); delete(n, "due"); n["server"] = "https://other.example" })
	b.pair()
	failedWith(t, b.do("verify", verifies), "was made for another control plane")
	failedWith(t, b.job(b.plane.Claims("dep_"+strings.Repeat("d", 32), "provision", b.wanted(nil))), "has another install for this domain")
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

func TestAResultIsSentUntilItIsTaken(t *testing.T) {
	b := newBench(t)
	b.pair()
	evidence(t, b.do("provision", b.wanted(nil)))
	b.since()
	claims := b.plane.Claims(deployment, "resume", map[string]any{})
	if _, err := b.plane.Enqueue(claims); err != nil {
		t.Fatal(err)
	}
	path := "/agent/v1/jobs/" + claims["jti"].(string) + "/result"
	b.plane.LoseAnswer[path] = true
	if out, err := b.agent("", "run", "--once"); err == nil {
		t.Fatalf("the lost answer was not noticed: %s", out)
	}
	b.plane.Results = map[string]map[string]any{}
	b.plane.Refuse[path] = "state_changed"
	if out, err := b.agent("", "run", "--once"); err == nil || !strings.Contains(out, "state_changed") {
		t.Fatalf("%v %s", err, out)
	}
	b.must("", "run", "--once")
	if b.result(claims)["status"] != "succeeded" || strings.Count(b.ran(), "\n") != 1 {
		t.Errorf("%v %s", b.result(claims), b.ran())
	}

	// One whose job is over is not sent again.
	claims = b.plane.Claims(deployment, "resume", map[string]any{})
	if _, err := b.plane.Enqueue(claims); err != nil {
		t.Fatal(err)
	}
	b.plane.Refuse["/agent/v1/jobs/"+claims["jti"].(string)+"/result"] = "job_cancelled"
	b.must("", "run", "--once")
	b.must("", "run", "--once")
	if left, err := os.ReadDir(b.paths.State + "/outbox"); b.result(claims) != nil || err != nil || len(left) != 0 {
		t.Errorf("a cancelled job's result: %v %v %v", b.result(claims), left, err)
	}
	if !strings.Contains(b.log("/var/lib/p202-agent/audit.log"), "result not accepted") {
		t.Error("the log does not say that the result was not taken")
	}
}

func TestACopiedDiskOrAFileOthersMayChangeIsNotUsed(t *testing.T) {
	b := newBench(t)
	b.pair()
	evidence(t, b.do("provision", b.wanted(nil)))
	envelope, err := b.plane.Enqueue(b.plane.Claims(deployment, "verify", verifies))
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
	b.do("terminate", map[string]any{"reason": "x", "retain_data_days": 0})
	path := b.paths.Boundary + "/audit.log"
	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, bytes.Replace(data, []byte(`"operation":"terminate"`), []byte(`"operation":"resume"`), 1), 0o640); err != nil {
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
