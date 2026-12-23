package helper

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"syscall"
	"time"

	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

// runner starts the few programs a job needs, for one site.
type runner struct {
	trust    host.Trust
	site     host.Site
	uid, gid uint32
	groups   []uint32
	isRoot   bool
	siteHome string
}

func newRunner(trust host.Trust, site host.Site) (*runner, error) {
	account, err := user.Lookup(site.User)
	if err != nil {
		return nil, fmt.Errorf("the site's user: %w", err)
	}
	if site.PHP != "" {
		trust.PHP = site.PHP
	}
	r := &runner{trust: trust, site: site, isRoot: os.Geteuid() == 0, siteHome: account.HomeDir}
	for _, id := range []struct {
		text string
		into *uint32
	}{{account.Uid, &r.uid}, {account.Gid, &r.gid}} {
		number, err := strconv.ParseUint(id.text, 10, 32)
		if err != nil {
			return nil, fmt.Errorf("the site's user: %w", err)
		}
		*id.into = uint32(number)
	}
	if r.uid == 0 || r.gid == 0 {
		return nil, errors.New("the site's user is root, or in its group")
	}
	groups, err := account.GroupIds()
	if err != nil {
		return nil, fmt.Errorf("the site's user: %w", err)
	}
	for _, text := range groups {
		id, err := strconv.ParseUint(text, 10, 32)
		if err != nil {
			return nil, fmt.Errorf("the site's user: %w", err)
		}
		if id == 0 {
			return nil, errors.New("the site's user is in root's group")
		}
		r.groups = append(r.groups, uint32(id))
	}
	if !r.isRoot && os.Geteuid() != int(r.uid) {
		return nil, fmt.Errorf("the helper is neither root nor %s", site.User)
	}
	return r, nil
}

type program struct {
	path      string
	args      []string
	env       []string
	stdin     string
	directory string
	asSite    bool
}

// run starts one program with a clean environment and gives back what it wrote.
func (r *runner) run(ctx context.Context, p program) (stdout, stderr []byte, code int, err error) {
	cmd := exec.CommandContext(ctx, p.path, p.args...)
	cmd.Dir = p.directory
	// A group of its own, so that what it started ends with it.
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	cmd.Cancel = func() error { return syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL) }
	// cPanel's commands start root's own tools.
	home, path := "/root", "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
	if p.asSite {
		home, path = r.siteHome, "/usr/local/bin:/usr/bin:/bin"
		if r.isRoot {
			cmd.SysProcAttr.Credential = &syscall.Credential{Uid: r.uid, Gid: r.gid, Groups: r.groups}
		}
	}
	cmd.Env = append([]string{"PATH=" + path, "LC_ALL=C", "HOME=" + home}, p.env...)
	cmd.Stdin = strings.NewReader(p.stdin)
	cmd.WaitDelay = 10 * time.Second
	out, problems := &bounded{}, &bounded{}
	cmd.Stdout, cmd.Stderr = out, problems
	err = cmd.Run()
	var exit *exec.ExitError
	if errors.As(err, &exit) && exit.ExitCode() >= 0 {
		return out.Bytes(), problems.Bytes(), exit.ExitCode(), nil
	}
	if err != nil {
		return nil, nil, -1, fmt.Errorf("%s: %w", filepath.Base(p.path), err)
	}
	return out.Bytes(), problems.Bytes(), 0, nil
}

// bounded keeps the first megabyte and lets the program go on.
type bounded struct{ bytes.Buffer }

func (b *bounded) Write(p []byte) (int, error) {
	if room := 1<<20 - b.Len(); room > 0 {
		b.Buffer.Write(p[:min(room, len(p))])
	}
	return len(p), nil
}

// installer runs the site's bin/p202-install as the site's user and reads its answer.
func (r *runner) installer(ctx context.Context, env []string, command string, options ...string) Outcome {
	outcome, _, _ := r.ask(ctx, env, command, options...)
	return outcome
}

// install is a database job's installer: its answer has the owner's code, while there is no owner.
func (r *runner) install(ctx context.Context, env []string, options ...string) Outcome {
	outcome := r.installer(ctx, env, "install", options...)
	if outcome.Status == "succeeded" {
		outcome.Evidence.ClaimCode = outcome.code
	}
	return outcome
}

// ask is installer with the owner's claim link, and with whether the program
// answered: when it did not, what it did is not known.
func (r *runner) ask(ctx context.Context, env []string, command string, options ...string) (outcome Outcome, claim string, answered bool) {
	args := append([]string{filepath.Join(r.site.Path, "bin/p202-install"), command}, options...)
	stdout, _, code, err := r.run(ctx, program{
		path: r.trust.PHP, args: append(args, "--json"), env: env, directory: r.site.Path, asSite: true,
	})
	if err != nil {
		return Failed(false, "%s did not finish, so what it did is not known; run a verify job: %v", command, err), "", false
	}
	var answer struct {
		OK        bool   `json:"ok"`
		Complete  bool   `json:"complete"`
		Steps     []Step `json:"steps"`
		Version   string `json:"version"`
		Installed *bool  `json:"installed"`
		First     string `json:"first_click_at"`
		Claim     string `json:"claim_url"`
		Code      string `json:"claim_code"`
		Error     *struct {
			Step    string `json:"step"`
			Message string `json:"message"`
			Hint    string `json:"hint"`
		} `json:"error"`
	}
	if err := json.Unmarshal(stdout, &answer); err != nil {
		return Failed(false, "%s ended with status %d and no answer", command, code), "", false
	}
	evidence := &Evidence{Complete: answer.Complete, Version: clip(answer.Version), Installed: answer.Installed, FirstClickAt: clip(answer.First)}
	for i, step := range answer.Steps {
		if i == 50 {
			break
		}
		evidence.Steps = append(evidence.Steps, Step{Step: clip(step.Step), Status: clip(step.Status)})
	}
	if (code != 0 && code != 3) || !answer.OK {
		outcome := Failed(false, "%s ended with status %d", command, code)
		if answer.Error != nil {
			outcome.Error = clip(answer.Error.Step + ": " + answer.Error.Message + " " + answer.Error.Hint)
		}
		outcome.Evidence = evidence
		return outcome, "", true
	}
	return Outcome{Status: "succeeded", Evidence: evidence, code: clip(answer.Code)}, answer.Claim, true
}

var versionLine = regexp.MustCompile(`(?m)^\$version_string\s*=\s*'([0-9]+\.[0-9]+\.[0-9]+)';`)

// siteVersion reads a file the site's user may have replaced: with a link, or
// with a pipe that would hold root for ever.
func (r *runner) siteVersion() (version string, err error) {
	f, err := os.OpenFile(filepath.Join(r.site.Path, "202-config/version.php"), os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return "", err
	}
	defer func() { err = errors.Join(err, f.Close()) }()
	info, err := f.Stat()
	if err != nil {
		return "", err
	}
	if !info.Mode().IsRegular() {
		return "", errors.New("202-config/version.php is not a file")
	}
	data, err := host.ReadLimited(f, 1<<20)
	if err != nil {
		return "", err
	}
	if found := versionLine.FindSubmatch(data); found != nil {
		return string(found[1]), nil
	}
	return "unknown", nil
}

// release unpacks a checked zip where the operator said the site goes.
func (r *runner) release(ctx context.Context, job protocol.Job, zip string) Outcome {
	if there, err := r.siteVersion(); err == nil {
		if there == job.Version {
			return Outcome{Status: "succeeded", Evidence: &Evidence{Complete: true, Already: true, Version: job.Version}}
		}
		return Failed(false, "%s has version %s already; send an upgrade job", job.Site, there)
	} else if !errors.Is(err, os.ErrNotExist) {
		return Failed(false, "%v", err)
	}
	if err := r.parentIsSafe(); err != nil {
		return Failed(false, "%v", err)
	}
	_, problem, code, err := r.run(ctx, program{
		path: r.trust.PHP,
		args: []string{r.trust.Bootstrap, "--zip=" + zip, "--sha256=" + job.SHA256, "--target=" + r.site.Path},
	})
	if err != nil {
		return Failed(true, "%v", err)
	}
	if code != 0 {
		return Failed(false, "the release was not unpacked: %s", problem)
	}
	if err := r.giveToSite(); err != nil {
		return Failed(false, "the release is in place, but its files could not be given to %s: %v", r.site.User, err)
	}
	return Outcome{Status: "succeeded", Evidence: &Evidence{Complete: true, Version: job.Version}}
}

// parentIsSafe keeps root from writing in a directory another user could swap.
func (r *runner) parentIsSafe() error {
	if !r.isRoot {
		return nil
	}
	for directory := filepath.Dir(r.site.Path); ; directory = filepath.Dir(directory) {
		info, err := os.Lstat(directory)
		if err != nil {
			return err
		}
		stat, ok := info.Sys().(*syscall.Stat_t)
		if !ok || !info.IsDir() || stat.Uid != 0 || info.Mode().Perm()&0o022 != 0 {
			return fmt.Errorf("%s is a link, or may be changed by another user than root, so root unpacks nothing under it", directory)
		}
		if directory == "/" {
			return nil
		}
	}
}

func (r *runner) giveToSite() error {
	if !r.isRoot {
		return nil
	}
	// The top directory last: until then the site's user can change nothing below.
	var paths []string
	err := filepath.WalkDir(r.site.Path, func(path string, _ fs.DirEntry, err error) error {
		paths = append(paths, path)
		return err
	})
	if err != nil {
		return err
	}
	for i := len(paths) - 1; i >= 0; i-- {
		if err := os.Lchown(paths[i], int(r.uid), int(r.gid)); err != nil {
			return err
		}
	}
	return nil
}

// Privileges are bin/p202-install's (AdminProvisioner::PRIVILEGES): enough
// for the site, on its own database.
const Privileges = "SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES"

// database makes the site's database and user, then has the site's installer
// write its configuration and tables.
func (r *runner) database(ctx context.Context, kept, site string) Outcome {
	if _, err := os.Lstat(filepath.Join(r.site.Path, "202-config.php")); err == nil {
		return r.install(ctx, nil) // finishes or confirms what is there
	} else if !errors.Is(err, os.ErrNotExist) {
		return Failed(false, "%v", err)
	}
	// Kept by root until the site has it, so that a job cut short can go on.
	password, err := os.ReadFile(filepath.Join(kept, site))
	if errors.Is(err, os.ErrNotExist) {
		out, problem, code, err := r.sql(ctx, "SELECT COUNT(*) FROM mysql.user WHERE User = '"+r.site.Database+"';\n"+
			"SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '"+r.site.Database+"';\n")
		if err != nil || code != 0 {
			return Failed(true, "the database server did not let root in: %s%v", problem, orNothing(err))
		}
		if strings.Join(strings.Fields(string(out)), " ") != "0 0" {
			return Failed(false,
				"a database or a database user named %s exists already and was left alone; run bin/p202-install on the server with its password", r.site.Database)
		}
		if password, err = newPassword(kept, site); err != nil {
			return Failed(true, "%v", err)
		}
	} else if err != nil {
		return Failed(true, "%v", err)
	}
	out, problem, code, err := r.sql(ctx, "SHOW GLOBAL VARIABLES LIKE 'partial_revokes';\n")
	if err != nil || code != 0 {
		return Failed(true, "the database server did not let root in: %s%v", problem, orNothing(err))
	}
	scope := r.site.Database
	if !strings.HasSuffix(strings.TrimSpace(string(out)), "ON") {
		scope = strings.ReplaceAll(scope, "_", `\_`) // a wildcard in a GRANT
	}
	account := "'" + r.site.Database + "'@'localhost'"
	_, problem, code, err = r.sql(ctx, "CREATE USER IF NOT EXISTS "+account+" IDENTIFIED BY '"+string(password)+"';\n"+
		"CREATE DATABASE IF NOT EXISTS `"+r.site.Database+"` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"+
		"GRANT "+Privileges+" ON `"+scope+"`.* TO "+account+";\n")
	if err != nil || code != 0 {
		return Failed(true, "the database was not made: %s%v", problem, orNothing(err))
	}
	outcome := r.install(ctx, []string{"P202_DB_PASS=" + string(password)},
		"--db-host=localhost", "--db-name="+r.site.Database, "--db-user="+r.site.Database)
	if outcome.Status == "succeeded" {
		if err := os.Remove(filepath.Join(kept, site)); err != nil {
			fmt.Fprintln(os.Stderr, "p202-agent helper:", err)
		}
	}
	return outcome
}

// sql gives statements to the server's own client on stdin, where a password
// is in no process list. The names in them are [a-z0-9_] (host.Site).
func (r *runner) sql(ctx context.Context, statements string) (stdout, stderr []byte, code int, err error) {
	return r.run(ctx, program{
		path: r.trust.DBClient, args: []string{"--batch", "--skip-column-names", "--user=root"}, stdin: statements,
	})
}

func newPassword(directory, site string) ([]byte, error) {
	if err := os.MkdirAll(directory, 0o700); err != nil {
		return nil, err
	}
	password, err := randomPassword()
	if err != nil {
		return nil, err
	}
	return []byte(password), host.WriteFile(filepath.Join(directory, site), []byte(password), 0o600)
}

func randomPassword() (string, error) {
	raw := make([]byte, 24)
	if _, err := rand.Read(raw); err != nil {
		return "", err
	}
	// The ending is for a server that wants every kind of character.
	return protocol.B64.EncodeToString(raw) + "-aA1", nil
}

func orNothing(err error) any {
	if err == nil {
		return ""
	}
	return err
}
