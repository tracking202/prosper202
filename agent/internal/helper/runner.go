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

// said is one answer of the site's bin/p202-install.
type said struct {
	OK    bool `json:"ok"`
	Steps []struct {
		Step   string `json:"step"`
		Status string `json:"status"`
	} `json:"steps"`
	Installed  *bool  `json:"installed"`
	Claim      string `json:"claim_url"`
	Click      string `json:"synthetic_click_id"`
	Conversion string `json:"synthetic_conversion_id"`
	Changed    *int   `json:"core_files_changed"`
	Extensions *int   `json:"extensions_enabled"`
	Failing    *int   `json:"extensions_failing"`
	Error      *struct {
		Step    string `json:"step"`
		Message string `json:"message"`
		Hint    string `json:"hint"`
	} `json:"error"`

	answered bool   // when it did not, what it did is not known
	problem  string // "" when it did what it was asked
}

// status is a step's, or "" for a step there was none of.
func (s said) status(step string) string {
	for _, each := range s.Steps {
		if each.Step == step {
			return each.Status
		}
	}
	return ""
}

// report adds the counts the control plane keeps, as far as the installer gave
// them: one of before 1.9.84 gives none, and what is not known is not sent as 0.
func (s said) report(evidence map[string]any) map[string]any {
	for name, count := range map[string]*int{
		"core_files_changed": s.Changed, "extensions_enabled": s.Extensions, "extensions_failing": s.Failing,
	} {
		if count != nil && *count >= 0 {
			evidence[name] = min(*count, 1_000_000)
		}
	}
	return evidence
}

// failed is for a command that may be run again when it gave no answer.
func (s said) failed() Outcome { return Failed(!s.answered, "%s", s.problem) }

type question struct {
	env   []string
	stdin string
}

// ask runs the site's bin/p202-install as the site's user and reads its answer.
func (r *runner) ask(ctx context.Context, with question, command string, options ...string) said {
	args := append([]string{filepath.Join(r.site.Path, "bin/p202-install"), command}, options...)
	stdout, _, code, err := r.run(ctx, program{
		path: r.trust.PHP, args: append(args, "--json"), env: with.env, stdin: with.stdin, directory: r.site.Path, asSite: true,
	})
	if err != nil {
		return said{problem: fmt.Sprintf("%s did not finish, so what it did is not known: %v", command, err)}
	}
	var answer said
	if err := json.Unmarshal(stdout, &answer); err != nil {
		return said{problem: fmt.Sprintf("%s ended with status %d and no answer", command, code)}
	}
	answer.answered = true
	if (code == 0 || code == 3) && answer.OK {
		return answer
	}
	answer.problem = fmt.Sprintf("%s ended with status %d", command, code)
	if answer.Error != nil {
		answer.problem = answer.Error.Step + ": " + answer.Error.Message + " " + answer.Error.Hint
	} else {
		for _, step := range answer.Steps {
			if step.Status == "failed" {
				answer.problem += "; failed: " + step.Step
			}
		}
	}
	return answer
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
	return "", errors.New("202-config/version.php names no version")
}

// unpack puts a checked release where the operator said the site goes, and
// gives it to the site's user.
func (r *runner) unpack(ctx context.Context, zip, sha256 string) error {
	_, err := r.siteVersion()
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	if err != nil {
		if err := r.parentIsSafe(); err != nil {
			return err
		}
		if err := r.bootstrap(ctx, zip, sha256, false); err != nil {
			return err
		}
	}
	return r.giveToSite()
}

func (r *runner) bootstrap(ctx context.Context, zip, sha256 string, asSite bool) error {
	_, problem, code, err := r.run(ctx, program{
		path:   r.trust.PHP,
		args:   []string{r.trust.Bootstrap, "--zip=" + zip, "--sha256=" + sha256, "--target=" + r.site.Path},
		asSite: asSite,
	})
	if err != nil {
		return fmt.Errorf("%w: %w", errNoAnswer, err)
	}
	if code != 0 {
		return fmt.Errorf("the release was not unpacked: %s", problem)
	}
	return nil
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

func (r *runner) giveToSite() (err error) {
	if !r.isRoot {
		return nil
	}
	info, err := os.Lstat(r.site.Path)
	if err != nil {
		return err
	}
	if stat, ok := info.Sys().(*syscall.Stat_t); !ok || stat.Uid != 0 {
		return nil // it has it, and root changes nothing in what another may swap
	}
	inside, err := os.OpenRoot(r.site.Path)
	if err != nil {
		return err
	}
	defer func() { err = errors.Join(err, inside.Close()) }()
	// The top directory last: until then the site's user can change nothing below.
	var paths []string
	err = fs.WalkDir(inside.FS(), ".", func(path string, _ fs.DirEntry, err error) error {
		paths = append(paths, path)
		return err
	})
	if err != nil {
		return err
	}
	for i := len(paths) - 1; i >= 0; i-- {
		if err := inside.Lchown(paths[i], int(r.uid), int(r.gid)); err != nil {
			return err
		}
	}
	return nil
}

// Privileges are bin/p202-install's (AdminProvisioner::PRIVILEGES): enough
// for the site, on its own database.
const Privileges = "SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES"

// nameIsFree says why the database the operator named cannot be made: root
// touches none it did not make itself.
func (r *runner) nameIsFree(ctx context.Context) error {
	out, err := r.sql(ctx, "SELECT COUNT(*) FROM mysql.user WHERE User = '"+r.site.Database+"';\n"+
		"SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '"+r.site.Database+"';\n")
	if err != nil {
		return err
	}
	if strings.Join(strings.Fields(string(out)), " ") != "0 0" {
		return fmt.Errorf("a database or a database user named %s exists already and was left alone", r.site.Database)
	}
	return nil
}

// makeDatabase makes the site's database and its user, or finds them.
func (r *runner) makeDatabase(ctx context.Context, password string) error {
	out, err := r.sql(ctx, "SHOW GLOBAL VARIABLES LIKE 'partial_revokes';\n")
	if err != nil {
		return err
	}
	scope := r.site.Database
	if !strings.HasSuffix(strings.TrimSpace(string(out)), "ON") {
		scope = strings.ReplaceAll(scope, "_", `\_`) // a wildcard in a GRANT
	}
	account := "'" + r.site.Database + "'@'localhost'"
	_, err = r.sql(ctx, "CREATE USER IF NOT EXISTS "+account+" IDENTIFIED BY '"+password+"';\n"+
		"CREATE DATABASE IF NOT EXISTS `"+r.site.Database+"` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"+
		"GRANT "+Privileges+" ON `"+scope+"`.* TO "+account+";\n")
	return err
}

func (r *runner) dropDatabase(ctx context.Context) error {
	_, err := r.sql(ctx, "DROP DATABASE IF EXISTS `"+r.site.Database+"`;\nDROP USER IF EXISTS '"+r.site.Database+"'@'localhost';\n")
	return err
}

// sql gives statements to the server's own client on stdin, where a password
// is in no process list. The names in them are [a-z0-9_] (host.Site).
func (r *runner) sql(ctx context.Context, statements string) ([]byte, error) {
	out, problem, code, err := r.run(ctx, program{
		path: r.trust.DBClient, args: []string{"--batch", "--skip-column-names", "--user=root"}, stdin: statements,
	})
	if err != nil {
		return nil, fmt.Errorf("%w: %w", errNoAnswer, err)
	}
	if code != 0 {
		return nil, fmt.Errorf("the database server refused root: %s", problem)
	}
	return out, nil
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
