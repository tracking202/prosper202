// Package host is what a host keeps: whom it trusts, its own key, and where.
package host

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"syscall"

	"p202-agent/internal/protocol"
)

// Paths are fixed when the binary is built: the helper runs as root, and a
// path it took from a flag or the environment would be its caller's to choose.
type Paths struct {
	Trust    string // root's; the agent reads it
	State    string // the agent's: its key, its audit log, results not delivered yet
	Boundary string // root's: what the helper has seen, its audit log, the installs it made
	CPanel   string // cPanel's own directory
	EasyPHP  string // the PHP versions cPanel installs
}

// Under is the layout below root, which is "" on a server.
func Under(root string) Paths {
	return Paths{
		Trust:    root + "/etc/p202-agent",
		State:    root + "/var/lib/p202-agent",
		Boundary: root + "/var/lib/p202-agent-helper",
		CPanel:   root + "/usr/local/cpanel",
		EasyPHP:  root + "/opt/cpanel",
	}
}

func (p Paths) trustFile() string { return filepath.Join(p.Trust, "trust.json") }
func (p Paths) disabled() string  { return filepath.Join(p.Trust, "disabled") }

// Site is where one Prosper202 is, or goes.
type Site struct {
	Path     string `json:"path"`
	User     string `json:"user"`     // the web server's, which owns the files
	Database string `json:"database"` // the database and the user made for it
	// PHP is a cPanel account's, whose version is its domain's. "" is Trust.PHP.
	PHP string `json:"php,omitempty"`
}

// WHM lets provision jobs make cPanel accounts here.
type WHM struct {
	Package string `json:"package,omitempty"` // the plan a new account gets; "" is WHM's own default
}

// Trust is everything a job is checked against. Only root writes it.
type Trust struct {
	Server    string          `json:"server"`
	Host      string          `json:"host_id"`
	Key       protocol.Key    `json:"signing_key"`
	Sites     map[string]Site `json:"sites"` // those the operator named, each for one install
	PHP       string          `json:"php"`
	Bootstrap string          `json:"bootstrap"`
	DBClient  string          `json:"database_client"`
	Releases  string          `json:"releases"`
	Poll      int             `json:"poll_seconds"`
	// Machine tells a copy of the disk from the host that was paired.
	Machine string `json:"machine"`
	WHM     *WHM   `json:"whm,omitempty"`
}

var (
	userPattern     = regexp.MustCompile(`\A[a-z_][a-z0-9_-]{0,31}\z`)
	databasePattern = regexp.MustCompile(`\A[a-z0-9_]{1,32}\z`)
	packagePattern  = regexp.MustCompile(`\A[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}\z`)
	pathPattern     = regexp.MustCompile(`\A(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)+\z`)
)

// Check refuses a setting the helper could not use safely.
func (t Trust) Check() error {
	if !protocol.IsHostID(t.Host) {
		return errors.New("host_id is not an id")
	}
	if _, err := t.Key.Public(); err != nil {
		return err
	}
	return t.CheckOptions()
}

// CheckOptions is Check for what the operator chose.
func (t Trust) CheckOptions() error {
	if err := CheckServer(t.Server); err != nil {
		return err
	}
	if !strings.HasPrefix(t.Releases, "https://") {
		return errors.New("releases is not an https address")
	}
	for name, path := range map[string]string{"php": t.PHP, "bootstrap": t.Bootstrap, "database_client": t.DBClient} {
		if !pathPattern.MatchString(path) {
			return fmt.Errorf("%s is not a plain full path: %q", name, path)
		}
	}
	if (len(t.Sites) == 0) == (t.WHM == nil) {
		return errors.New("a server is paired either for a site its operator names or for cPanel accounts")
	}
	if t.WHM != nil && t.WHM.Package != "" && !packagePattern.MatchString(t.WHM.Package) {
		return fmt.Errorf("%q is not a package name", t.WHM.Package)
	}
	for name, site := range t.Sites {
		if !protocol.IsSite(name) {
			return fmt.Errorf("%q is not a site name: use lowercase letters, digits and hyphens", name)
		}
		if err := site.Check(); err != nil {
			return fmt.Errorf("site %s: %w", name, err)
		}
	}
	return nil
}

// Check refuses a site the helper could not use safely.
func (s Site) Check() error {
	switch {
	case !pathPattern.MatchString(s.Path) || filepath.Clean(s.Path) != s.Path || strings.Count(s.Path, "/") < 2:
		return fmt.Errorf("%q is not a plain full path", s.Path)
	case !userPattern.MatchString(s.User) || s.User == "root":
		return fmt.Errorf("%q is not a user a site may run as", s.User)
	case !databasePattern.MatchString(s.Database) || s.Database == "root" || s.Database == "mysql":
		return fmt.Errorf("%q is not a name for its database and user", s.Database)
	case s.PHP != "" && !pathPattern.MatchString(s.PHP):
		return fmt.Errorf("%q is not a plain full path", s.PHP)
	}
	return nil
}

// CheckServer takes only https and a bare origin.
func CheckServer(server string) error {
	if !regexp.MustCompile(`\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?\z`).MatchString(server) {
		return fmt.Errorf("%q is not a control plane's address: https:// and a host name, with nothing after it", server)
	}
	return nil
}

// ErrNotPaired is for a host with no trust file.
var ErrNotPaired = errors.New("this host is not paired")

// LoadTrust reads the trust file, once its owner alone may change it.
func (p Paths) LoadTrust() (Trust, error) {
	for _, path := range []string{p.Trust, p.trustFile()} {
		info, err := os.Lstat(path)
		if errors.Is(err, os.ErrNotExist) {
			return Trust{}, ErrNotPaired
		}
		if err != nil {
			return Trust{}, err
		}
		if info.Mode()&os.ModeSymlink != 0 || info.Mode().Perm()&0o022 != 0 {
			return Trust{}, fmt.Errorf("%s may be changed by more than its owner, so it is not used", path)
		}
		if owner := ownerOf(info); owner != 0 && owner != os.Geteuid() {
			return Trust{}, fmt.Errorf("%s belongs to another user, so it is not used", path)
		}
	}
	data, err := os.ReadFile(p.trustFile())
	if err != nil {
		return Trust{}, err
	}
	var trust Trust
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&trust); err != nil {
		return Trust{}, fmt.Errorf("%s: %w", p.trustFile(), err)
	}
	if err := trust.Check(); err != nil {
		return Trust{}, fmt.Errorf("%s: %w", p.trustFile(), err)
	}
	return trust, nil
}

// SaveTrust writes the trust file whole.
func (p Paths) SaveTrust(t Trust) error {
	if err := t.Check(); err != nil {
		return err
	}
	data, err := json.MarshalIndent(t, "", "  ")
	if err != nil {
		return err
	}
	return WriteFile(p.trustFile(), append(data, '\n'), 0o644)
}

// HelperIsMine says whether this process may do the helper's part itself.
func (p Paths) HelperIsMine() (bool, error) {
	info, err := os.Lstat(p.trustFile())
	if err != nil {
		return false, err
	}
	return ownerOf(info) == os.Geteuid(), nil
}

// Disabled answers an error, and never "no", when it cannot tell.
func (p Paths) Disabled() (bool, error) {
	_, err := os.Lstat(p.disabled())
	if err == nil {
		return true, nil
	}
	if errors.Is(err, os.ErrNotExist) {
		return false, nil
	}
	return true, err
}

// SetDisabled stops or lets the agent and the helper work. It touches no site.
func (p Paths) SetDisabled(disabled bool) error {
	if disabled {
		return WriteFile(p.disabled(), []byte("disabled by the operator\n"), 0o644)
	}
	if err := os.Remove(p.disabled()); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}

// Forget removes the trust, after which no job can be verified.
func (p Paths) Forget() error {
	if err := os.Remove(p.trustFile()); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}

// Machine is a fingerprint of this machine, kept here and never sent.
func Machine(root string) (string, error) {
	id, err := os.ReadFile(root + "/etc/machine-id")
	if err != nil {
		return "", fmt.Errorf("this machine has no id to bind to: %w", err)
	}
	id = bytes.TrimSpace(id)
	if len(id) < 32 {
		return "", errors.New("/etc/machine-id holds no id")
	}
	sum := sha256.Sum256(append([]byte("p202-agent-host-v1\n"), id...))
	return hex.EncodeToString(sum[:]), nil
}

// WriteFile replaces a file in one step.
func WriteFile(path string, data []byte, mode os.FileMode) (err error) {
	f, err := os.CreateTemp(filepath.Dir(path), "."+filepath.Base(path)+".*")
	if err != nil {
		return err
	}
	defer func() {
		if err != nil {
			err = errors.Join(err, os.Remove(f.Name()))
		}
	}()
	_, err = f.Write(data)
	err = errors.Join(err, f.Chmod(mode), f.Sync(), f.Close())
	if err != nil {
		return err
	}
	return os.Rename(f.Name(), path)
}

// ReadLimited reads at most limit bytes, and fails on more.
func ReadLimited(r io.Reader, limit int64) ([]byte, error) {
	data, err := io.ReadAll(io.LimitReader(r, limit+1))
	if err != nil {
		return nil, err
	}
	if int64(len(data)) > limit {
		return nil, fmt.Errorf("the answer is over %d bytes", limit)
	}
	return data, nil
}

func ownerOf(info os.FileInfo) int {
	if stat, ok := info.Sys().(*syscall.Stat_t); ok {
		return int(stat.Uid)
	}
	return -1
}
