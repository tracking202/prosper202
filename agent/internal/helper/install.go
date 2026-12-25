package helper

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"syscall"

	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

// install is what root knows of one deployment. It is written before each
// thing is made or changed, so that a job cut short is finished by the next.
type install struct {
	Server   string    `json:"server"` // whose it is: a host paired with another does not hand it on
	Tenant   string    `json:"tenant"`
	Domain   string    `json:"domain"`
	Email    string    `json:"email,omitempty"`
	Folder   string    `json:"folder,omitempty"`
	Name     string    `json:"name,omitempty"` // of the site the operator named; "" in a cPanel account
	Site     host.Site `json:"site"`
	Since    int64     `json:"since,omitempty"` // when cPanel made the account, which tells it from a later one of its name
	Password string    `json:"password,omitempty"`
	New      bool      `json:"new,omitempty"` // the account was made for this install
	Finished bool      `json:"finished"`
	Paused   bool      `json:"paused,omitempty"`
	Locked   *locked   `json:"locked,omitempty"`
	Ended    int64     `json:"ended,omitempty"`
	Due      int64     `json:"due,omitempty"` // when an ended install's data is deleted
}

// locked is the site's directory as root shut it. It is only opened or
// emptied again if it is the same one: its parent can be the customer's.
type locked struct {
	Device uint64      `json:"device"`
	Inode  uint64      `json:"inode"`
	Mode   os.FileMode `json:"mode"`
}

func (i install) url() string {
	if i.Folder == "" {
		return "https://" + i.Domain
	}
	return "https://" + i.Domain + "/" + i.Folder
}

func (h Helper) installs() string { return filepath.Join(h.Paths.Boundary, "installs") }

func (h Helper) file(deployment string) string {
	return filepath.Join(h.installs(), deployment+".json")
}

func (h Helper) install(trust host.Trust, deployment string) (install, bool, error) {
	data, err := os.ReadFile(h.file(deployment))
	if errors.Is(err, os.ErrNotExist) {
		return install{}, false, nil
	}
	if err != nil {
		return install{}, false, err
	}
	var made install
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&made); err != nil {
		return install{}, false, fmt.Errorf("what is kept about %s: %w", deployment, err)
	}
	if made.Server != trust.Server {
		return install{}, false, errors.New("the install was made for another control plane")
	}
	if made.Finished {
		if err := made.Site.Check(); err != nil {
			return install{}, false, fmt.Errorf("what is kept about %s: %w", deployment, err)
		}
	}
	return made, true, nil
}

// all are this control plane's installs. Another's count too when a site or a
// domain is looked for, and are named in taken.
func (h Helper) all(trust host.Trust) (mine map[string]install, taken []install, err error) {
	entries, err := os.ReadDir(h.installs())
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return nil, nil, err
	}
	mine = map[string]install{}
	for _, entry := range entries {
		deployment, isNote := strings.CutSuffix(entry.Name(), ".json")
		if !isNote || !protocol.IsDeploymentID(deployment) {
			continue
		}
		var made install
		data, err := os.ReadFile(h.file(deployment))
		if err == nil {
			err = json.Unmarshal(data, &made)
		}
		if err != nil {
			return nil, nil, fmt.Errorf("what is kept about %s: %w", deployment, err)
		}
		if made.Server == trust.Server {
			mine[deployment] = made
		} else {
			taken = append(taken, made)
		}
	}
	return mine, taken, nil
}

func (h Helper) save(deployment string, made install) error {
	data, err := json.Marshal(made)
	if err != nil {
		return err
	}
	if err := os.MkdirAll(h.installs(), 0o700); err != nil {
		return err
	}
	return host.WriteFile(h.file(deployment), data, 0o600)
}

func (h Helper) forget(deployment string) error {
	if err := os.Remove(h.file(deployment)); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}

var (
	errGone      = errors.New("the cPanel account the install was made in is gone")
	errSuspended = errors.New("the cPanel account is suspended")
)

// stillThere says why a cPanel account is not the one an install was made in,
// or cannot be used.
func (h Helper) stillThere(ctx context.Context, trust host.Trust, made install) error {
	if made.Name != "" {
		return nil
	}
	found, err := h.cpanel(trust).account(ctx, made.Site.User)
	switch {
	case err != nil:
		return err
	case found == nil || found.Since != made.Since:
		return errGone
	case bool(found.Suspended):
		return errSuspended
	}
	return nil
}

func (h Helper) cpanel(trust host.Trust) cpanel {
	return cpanel{runner: &runner{trust: trust}, directory: h.Paths.CPanel}
}

// lock shuts the site's directory to everybody but root, which stops all of it
// at once: pages, redirects and cron. A site that is not where it was made
// is not looked for.
func (h Helper) lock(deployment string, made *install, uid uint32) error {
	directory, stat, err := openDirectory(made.Site.Path)
	if err != nil {
		return err
	}
	defer func() { _ = directory.Close() }()
	if made.Locked == nil {
		// Root's own is one an unfinished job left where the operator said, never one in an account.
		if stat.Uid != uid && (stat.Uid != 0 || made.Name == "") {
			return errors.New("the site's directory is not its user's, so it was left alone")
		}
		made.Locked = &locked{Device: uint64(stat.Dev), Inode: stat.Ino, Mode: os.FileMode(stat.Mode).Perm()}
		if err := h.save(deployment, *made); err != nil {
			return err
		}
	} else if !made.Locked.is(stat) {
		return errors.New("another directory is where the site was, so it was left alone")
	}
	if os.Geteuid() == 0 {
		if err := directory.Chown(0, 0); err != nil {
			return err
		}
	}
	return directory.Chmod(0o700)
}

// unlock undoes lock, for the site's user.
func (h Helper) unlock(deployment string, made *install, r *runner) error {
	directory, stat, err := openDirectory(made.Site.Path)
	if err != nil {
		return err
	}
	defer func() { _ = directory.Close() }()
	if !made.Locked.is(stat) {
		return errors.New("another directory is where the site was, so it was left alone")
	}
	if err := directory.Chmod(made.Locked.Mode); err != nil {
		return err
	}
	if r.isRoot {
		if err := directory.Chown(int(r.uid), int(r.gid)); err != nil {
			return err
		}
	}
	made.Locked = nil
	return h.save(deployment, *made)
}

func (l *locked) is(stat *syscall.Stat_t) bool {
	return l.Device == uint64(stat.Dev) && l.Inode == stat.Ino
}

func openDirectory(path string) (*os.File, *syscall.Stat_t, error) {
	directory, err := os.OpenFile(path, os.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW, 0)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil, fmt.Errorf("the site's directory is not where it was made: %w", os.ErrNotExist)
	}
	if err != nil {
		return nil, nil, err
	}
	info, err := directory.Stat()
	if err != nil {
		return nil, nil, errors.Join(err, directory.Close())
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		return nil, nil, errors.Join(errors.New("this system does not say which directory it is"), directory.Close())
	}
	return directory, stat, nil
}

// erase deletes the directory root shut. It is opened from its parent and held
// open, so neither can be swapped for another while it is emptied, and nothing
// under it leads out of it.
func (l *locked) erase(path string) (err error) {
	parent, err := os.OpenRoot(filepath.Dir(path))
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	defer func() { err = errors.Join(err, parent.Close()) }()
	name := filepath.Base(path)
	inside, err := parent.OpenRoot(name)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	defer func() { err = errors.Join(err, inside.Close()) }()
	info, err := inside.Stat(".")
	if err != nil {
		return err
	}
	if stat, ok := info.Sys().(*syscall.Stat_t); !ok || !l.is(stat) {
		return errors.New("another directory is where the site was, so it was left alone")
	}
	entries, err := fs.ReadDir(inside.FS(), ".")
	if err != nil {
		return err
	}
	for _, entry := range entries {
		if err := inside.RemoveAll(entry.Name()); err != nil {
			return err
		}
	}
	if info, err = parent.Lstat(name); err != nil {
		return err
	}
	if stat, ok := info.Sys().(*syscall.Stat_t); !ok || !l.is(stat) {
		return errors.New("the site's directory was moved while it was emptied")
	}
	return parent.Remove(name)
}
