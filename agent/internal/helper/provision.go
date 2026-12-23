package helper

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"syscall"
	"time"

	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

const (
	leastPHP = 83
	undoTime = 10 * time.Minute
)

var (
	phpPattern   = regexp.MustCompile(`\Aea-php([0-9]{2,3})\z`)
	claimPattern = regexp.MustCompile(`\A/202-config/claim\.php#code=[A-Za-z0-9_-]{16,128}\z`)
)

// tenant is what a provision job has made so far. It is written before each
// thing is made, so that a job cut short is finished by the next.
type tenant struct {
	Server   string    `json:"server"` // whose it is: a host paired anew does not hand it on
	Domain   string    `json:"domain"`
	Email    string    `json:"email"`
	Folder   string    `json:"folder"`
	Site     host.Site `json:"site"`
	Since    int64     `json:"since,omitempty"` // when cPanel made the account, which tells it from a later one of its name
	Password string    `json:"password,omitempty"`
	New      bool      `json:"new,omitempty"` // the account was made for this site
	Finished bool      `json:"finished"`
}

func (t tenant) url() string { return "https://" + t.Domain + "/" + t.Folder }

func (h Helper) tenants() string { return filepath.Join(h.Paths.Boundary, "tenants") }

func (h Helper) tenant(trust host.Trust, site string) (tenant, bool, error) {
	data, err := os.ReadFile(filepath.Join(h.tenants(), site+".json"))
	if errors.Is(err, os.ErrNotExist) {
		return tenant{}, false, nil
	}
	if err != nil {
		return tenant{}, false, err
	}
	var made tenant
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&made); err != nil {
		return tenant{}, false, fmt.Errorf("what is kept about site %s: %w", site, err)
	}
	if made.Server != trust.Server {
		return tenant{}, false, fmt.Errorf("site %q was made for another control plane", site)
	}
	if made.Finished {
		if err := made.Site.Check(site); err != nil {
			return tenant{}, false, err
		}
	}
	return made, true, nil
}

func (h Helper) saveTenant(site string, made tenant) error {
	data, err := json.Marshal(made)
	if err != nil {
		return err
	}
	return host.WriteFile(filepath.Join(h.tenants(), site+".json"), data, 0o600)
}

func (h Helper) cpanel(trust host.Trust) cpanel {
	return cpanel{runner: &runner{trust: trust}, directory: h.Paths.CPanel}
}

// accountOf is the account a tenant was made in, if it is still that one.
func (c cpanel) accountOf(ctx context.Context, made tenant) (*account, error) {
	found, err := c.account(ctx, made.Site.User)
	switch {
	case err != nil:
		return nil, err
	case found == nil || found.Since != made.Since:
		return nil, errors.New("the cPanel account the site was made in is gone; use a new site name for a new install")
	case bool(found.Suspended):
		return nil, errors.New("the cPanel account is suspended")
	}
	return found, nil
}

// provisioning is one job's work, and how to take back what it has made.
type provisioning struct {
	Helper
	cpanel  cpanel
	job     protocol.Job
	plan    string
	made    tenant
	resumed bool
	undo    []undoing
	began   time.Time
	// What this job made itself.
	hasMadeAccount, unpacked bool
	// unsure is set when a program stopped without saying what it did.
	unsure bool
}

type undoing struct {
	what string
	do   func(context.Context) error
}

func (h Helper) provision(ctx context.Context, trust host.Trust, job protocol.Job, zip io.Reader) Outcome {
	if err := os.MkdirAll(h.tenants(), 0o700); err != nil {
		return Failed(true, "%v", err)
	}
	// Two jobs at once could both find a domain free.
	lock, err := os.OpenFile(filepath.Join(h.tenants(), ".lock"), os.O_RDWR|os.O_CREATE, 0o600)
	if err != nil {
		return Failed(true, "%v", err)
	}
	defer func() { _ = lock.Close() }()
	if err := syscall.Flock(int(lock.Fd()), syscall.LOCK_EX); err != nil {
		return Failed(true, "%v", err)
	}
	made, found, err := h.tenant(trust, job.Site)
	if err != nil {
		return Failed(false, "%v", err)
	}
	if found && (made.Domain != job.Domain || made.Site.User != job.Username || made.Email != job.Email || made.Folder != job.Folder) {
		return Failed(false, "refused: site %q was asked for before with another domain, username, email or folder", job.Site)
	}
	p := provisioning{
		Helper: h, cpanel: h.cpanel(trust), job: job, plan: trust.WHM.Package, made: made, resumed: found, began: h.Now(),
	}
	if made.Finished {
		return p.repeat(ctx, trust)
	}
	if !found {
		p.made = tenant{
			Server: trust.Server, Domain: job.Domain, Email: job.Email, Folder: job.Folder, Site: host.Site{User: job.Username},
		}
	}
	file, done, err := h.keepRelease(zip, job)
	if err != nil {
		return Failed(true, "%v", err)
	}
	defer done()
	outcome := p.build(ctx, trust, file)
	if outcome.Status != "succeeded" {
		outcome.Evidence = nil
		outcome.Error = strings.TrimRight(outcome.Error, ". ") + p.takeBack(ctx)
	}
	return outcome
}

// repeat checks an install that is there. It changes nothing, unless the job
// asks for a new claim link.
func (p *provisioning) repeat(ctx context.Context, trust host.Trust) Outcome {
	if _, err := p.cpanel.accountOf(ctx, p.made); err != nil {
		return Failed(false, "%v", err)
	}
	r, err := newRunner(trust, p.made.Site)
	if err != nil {
		return Failed(false, "%v", err)
	}
	outcome := r.installer(ctx, nil, "verify", "--cron-wait=0")
	if outcome.Status != "succeeded" {
		return outcome
	}
	outcome.Evidence.Already, outcome.Evidence.URL = true, p.made.url()
	if installed := outcome.Evidence.Installed; p.job.NewInvitation && installed != nil && !*installed {
		invited, claim, _ := r.ask(ctx, nil, "invite", "--url="+p.made.url())
		if invited.Status != "succeeded" {
			return invited
		}
		if outcome.Evidence.ClaimURL, err = p.claim(claim); err != nil {
			return Failed(true, "%v", err)
		}
	}
	return outcome
}

// takeBack undoes what this job made, the last thing first, and says what is left.
func (p *provisioning) takeBack(ctx context.Context) string {
	if p.unsure {
		return ". Everything made was kept; send the job again to finish it"
	}
	// The job's own time may be up.
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), undoTime)
	defer cancel()
	if p.hasMadeAccount {
		p.undo = p.undo[:1] // the rest is inside it
	}
	var left []string
	for _, each := range slices.Backward(p.undo) {
		if err := each.do(ctx); err != nil {
			fmt.Fprintln(os.Stderr, "p202-agent helper:", err)
			left = append(left, each.what)
		}
	}
	if len(left) > 0 {
		return ". Not removed again: " + strings.Join(left, ", ")
	}
	if p.resumed && !p.hasMadeAccount {
		return ". What an earlier job had made is still there; send the job again to finish it"
	}
	if err := os.Remove(filepath.Join(p.tenants(), p.job.Site+".json")); err != nil && !errors.Is(err, os.ErrNotExist) {
		return ". Nothing was left but this host's note of the job"
	}
	return ". Nothing was left behind"
}

func (p *provisioning) save() error { return p.saveTenant(p.job.Site, p.made) }

func (p *provisioning) build(ctx context.Context, trust host.Trust, zip string) Outcome {
	if outcome := p.account(ctx); outcome != nil {
		return *outcome
	}
	php, err := p.php(ctx)
	if err != nil {
		return Failed(false, "%v", err)
	}
	site := p.made.Site
	site.PHP = php
	r, err := newRunner(trust, site)
	if err != nil {
		return Failed(false, "%v", err)
	}
	if r.site.Path, err = p.target(ctx, r); err != nil {
		return Failed(false, "%v", err)
	}
	if err := p.unpack(ctx, r, zip); err != nil {
		return Failed(false, "%v", err)
	}
	if ready := r.installer(ctx, nil, "preflight"); ready.Status != "succeeded" {
		return ready
	}
	installed, claim, err := p.install(ctx, r)
	if err != nil {
		return Failed(true, "%v", err)
	}
	if installed.Status != "succeeded" {
		return installed
	}
	scheduled, _, answered := r.ask(ctx, nil, "cron")
	if scheduled.Status != "succeeded" {
		if !answered { // its line may be in the crontab
			p.unsure = true
			return Failed(true, "cron gave no answer")
		}
		return scheduled
	}
	// From here on the install stands, whatever is said about it.
	p.made.Finished, p.made.Password = true, ""
	if err := p.save(); err != nil {
		fmt.Fprintln(os.Stderr, "p202-agent helper:", err)
	}
	evidence := installed.Evidence
	// The install says that it left the cron job out; the next command adds it.
	evidence.Steps = append(slices.DeleteFunc(evidence.Steps, func(s Step) bool { return s.Step == "cron" }), scheduled.Evidence.Steps...)
	evidence.Complete = evidence.Complete && scheduled.Evidence.Complete
	evidence.Version, evidence.URL, evidence.ClaimURL = p.job.Version, p.made.url(), claim
	did := "in the account " + p.made.Site.User
	if evidence.NewAccount = p.made.New; evidence.NewAccount {
		did = "made the account " + p.made.Site.User
	}
	return Outcome{Status: "succeeded", Evidence: evidence, did: did + ", at " + p.made.url()}
}

// account makes the account, or finds the one that has both the username and
// the domain. A half match is somebody else's.
func (p *provisioning) account(ctx context.Context) *Outcome {
	failed := func(retryable bool, format string, args ...any) *Outcome {
		outcome := Failed(retryable, format, args...)
		return &outcome
	}
	name, domain := p.job.Username, p.job.Domain
	owner, err := p.cpanel.domainOwner(ctx, domain)
	if err != nil {
		return failed(true, "%v", err)
	}
	found, err := p.cpanel.account(ctx, name)
	if err != nil {
		return failed(true, "%v", err)
	}
	if found == nil && owner == "" && p.made.Since == 0 {
		p.made.New = true
		if err := p.save(); err != nil {
			return failed(true, "%v", err)
		}
		p.hasMadeAccount = true
		p.undo = append(p.undo, undoing{"the cPanel account", p.removeAccount})
		if err := p.cpanel.createAccount(ctx, name, domain, p.job.Email, p.plan); err != nil {
			p.unsure = errors.Is(err, errNoAnswer)
			return failed(true, "%v", err)
		}
		if found, err = p.cpanel.account(ctx, name); err != nil || found == nil {
			return failed(true, "cPanel says it made the account, but does not list it: %v", orNothing(err))
		}
		if found.Domain == domain {
			owner = name
		}
	}
	switch {
	case found == nil && p.made.Since != 0:
		return failed(false, "the cPanel account the site was begun in is gone; use a new site name")
	case found == nil:
		return failed(false, "refused: the domain belongs to another account")
	case owner != name:
		return failed(false, "refused: there is an account of that name, and the domain is not one of its own")
	case bool(found.Suspended):
		return failed(false, "the cPanel account is suspended")
	case p.made.Since != 0 && p.made.Since != found.Since:
		return failed(false, "the cPanel account the site was begun in is gone; use a new site name")
	}
	p.made.Since = found.Since
	if err := p.save(); err != nil {
		return failed(true, "%v", err)
	}
	return nil
}

// removeAccount removes only the account this job made: the one with its
// domain, and no older than the job.
func (p *provisioning) removeAccount(ctx context.Context) error {
	found, err := p.cpanel.account(ctx, p.job.Username)
	if err != nil || found == nil {
		return err
	}
	if found.Domain != p.job.Domain || found.Since < p.began.Unix() {
		return errors.New("the account is not the one this job made, so it was left alone")
	}
	return p.cpanel.whm(ctx, nil, "removeacct", map[string]string{"username": p.job.Username})
}

// target is the site's directory, in the document root cPanel gave the domain.
func (p *provisioning) target(ctx context.Context, r *runner) (string, error) {
	root, err := p.cpanel.documentRoot(ctx, p.job.Username, p.job.Domain)
	if err != nil {
		return "", err
	}
	target := root + "/" + p.job.Folder
	if info, err := os.Lstat(root); err != nil {
		return "", fmt.Errorf("the domain's document root: %w", err)
	} else if stat, ok := info.Sys().(*syscall.Stat_t); !ok || !info.IsDir() || stat.Uid != r.uid {
		return "", errors.New("the domain's document root is not a directory of the account's own")
	}
	if p.made.Site.Path != "" {
		if p.made.Site.Path != target {
			return "", errors.New("the domain's document root is another one than when the site was begun")
		}
		return target, nil
	}
	if _, err := os.Lstat(target); err == nil {
		return "", errors.New("the folder exists already under that domain, and was left alone; name another")
	} else if !errors.Is(err, os.ErrNotExist) {
		return "", err
	}
	return target, nil
}

// php is the terminal PHP of the version the domain's pages run on. Only a new
// account's version is changed: another's has pages that rely on it.
func (p *provisioning) php(ctx context.Context) (string, error) {
	version, err := p.cpanel.phpVersion(ctx, p.job.Username, p.job.Domain)
	if err != nil {
		return "", err
	}
	if !newEnough(version) {
		if !p.made.New {
			return "", fmt.Errorf("the domain runs on %q and Prosper202 needs ea-php%d or newer; change it in MultiPHP Manager", version, leastPHP)
		}
		installed, err := p.cpanel.installedPHP(ctx)
		if err != nil {
			return "", err
		}
		version = ""
		for _, each := range installed {
			if newEnough(each) && (version == "" || phpNumber(each) < phpNumber(version)) {
				version = each
			}
		}
		if version == "" {
			return "", fmt.Errorf("this server has no ea-php%d or newer; install one in EasyApache 4", leastPHP)
		}
		err = p.cpanel.whm(ctx, nil, "php_set_vhost_versions", map[string]string{"version": version, "vhost": p.job.Domain})
		if err != nil {
			return "", err
		}
	}
	php := filepath.Join(p.Paths.EasyPHP, version, "root/usr/bin/php")
	if _, err := os.Stat(php); err != nil {
		return "", fmt.Errorf("the terminal PHP of %s: %w", version, err)
	}
	return php, nil
}

func phpNumber(version string) int {
	found := phpPattern.FindStringSubmatch(version)
	if found == nil {
		return 0
	}
	number, err := strconv.Atoi(found[1])
	if err != nil {
		return 0
	}
	return number
}

func newEnough(version string) bool { return phpNumber(version) >= leastPHP }

// unpack runs as the account: root writes nothing in a directory it may swap.
func (p *provisioning) unpack(ctx context.Context, r *runner, zip string) error {
	if _, err := os.Stat(filepath.Join(r.site.Path, "bin/p202-install")); err == nil && p.made.Site.Path != "" {
		return nil
	}
	p.made.Site.Path, p.made.Site.PHP = r.site.Path, r.site.PHP
	if err := p.save(); err != nil {
		return err
	}
	_, problem, code, err := r.run(ctx, program{
		path:   r.trust.PHP,
		args:   []string{r.trust.Bootstrap, "--zip=" + zip, "--sha256=" + p.job.SHA256, "--target=" + r.site.Path},
		asSite: true,
	})
	if err != nil {
		p.unsure = true
		return err
	}
	if code != 0 {
		return fmt.Errorf("the release was not unpacked: %s", problem)
	}
	p.unpacked = true
	p.undo = append(p.undo, undoing{"the folder " + p.job.Folder, func(ctx context.Context) error {
		_, problem, code, err := r.run(ctx, program{path: "/bin/rm", args: []string{"-rf", "--", r.site.Path}, asSite: true})
		if err == nil && code != 0 {
			err = fmt.Errorf("rm: %s", problem)
		}
		return err
	}})
	return nil
}

// install makes the database, in cPanel so that it is the account's own, and
// has the site's installer do the rest.
func (p *provisioning) install(ctx context.Context, r *runner) (outcome Outcome, claim string, err error) {
	name := p.job.Username
	options, env := []string{"--url=" + p.made.url()}, []string(nil)
	if _, err := os.Lstat(filepath.Join(r.site.Path, "202-config.php")); errors.Is(err, os.ErrNotExist) {
		server, err := p.cpanel.databaseServer(ctx, name)
		if err != nil {
			return Outcome{}, "", err
		}
		if err := p.database(ctx, r); err != nil {
			return Outcome{}, "", err
		}
		database := p.made.Site.Database
		options = append(options, "--db-host="+server, "--db-name="+database, "--db-user="+database)
		env = []string{"P202_DB_PASS=" + p.made.Password}
	} else if err != nil {
		return Outcome{}, "", err
	}
	outcome, claim, answered := r.ask(ctx, env, "install", options...)
	if !answered {
		return Outcome{}, "", errors.New("the installer gave no answer")
	}
	if outcome.Status != "succeeded" {
		return outcome, "", nil
	}
	if installed := outcome.Evidence.Installed; installed != nil && *installed {
		return outcome, "", nil // claimed since an earlier job was cut short
	}
	claim, err = p.claim(claim)
	return outcome, claim, err
}

func (p *provisioning) database(ctx context.Context, r *runner) error {
	account := p.job.Username
	if p.made.Site.Database == "" {
		prefix, err := p.cpanel.databasePrefix(ctx, account)
		if err != nil {
			return err
		}
		tail := make([]byte, 4)
		if _, err := rand.Read(tail); err != nil {
			return err
		}
		p.made.Site.Database = prefix + "p202" + hex.EncodeToString(tail)
		if p.made.Password, err = randomPassword(); err != nil {
			return err
		}
		if err := p.made.Site.Check(p.job.Site); err != nil {
			return err
		}
		if err := p.save(); err != nil {
			return err
		}
	}
	name := p.made.Site.Database
	hasDatabase, hasUser, err := p.cpanel.has(ctx, account, name)
	if err != nil {
		return err
	}
	remove := func(function string) func(context.Context) error {
		return func(ctx context.Context) error {
			// A folder that stays, with its 202-config.php, stays with its database.
			if _, err := os.Lstat(filepath.Join(r.site.Path, "202-config.php")); err == nil && !p.unpacked {
				return nil
			}
			hasDatabase, hasUser, err := p.cpanel.has(ctx, account, name)
			if err != nil || function == "delete_database" && !hasDatabase || function == "delete_user" && !hasUser {
				return err
			}
			return p.cpanel.uapi(ctx, nil, account, "Mysql", function, map[string]string{"name": name})
		}
	}
	if !hasDatabase {
		p.undo = append(p.undo, undoing{"the database " + name, remove("delete_database")})
		if err := p.cpanel.uapi(ctx, nil, account, "Mysql", "create_database", map[string]string{"name": name}); err != nil {
			return err
		}
	}
	if !hasUser {
		p.undo = append(p.undo, undoing{"the database user " + name, remove("delete_user")})
		err := p.cpanel.uapi(ctx, nil, account, "Mysql", "create_user", map[string]string{"name": name, "password": p.made.Password})
		if err != nil {
			return err
		}
	}
	return p.cpanel.uapi(ctx, nil, account, "Mysql", "set_privileges_on_database", map[string]string{
		"user": name, "database": name, "privileges": strings.ReplaceAll(Privileges, ", ", ","),
	})
}

// claim takes a link only to this install: the site's own user can have
// changed the program that says it.
func (p *provisioning) claim(link string) (string, error) {
	rest, ok := strings.CutPrefix(link, p.made.url())
	if !ok || !claimPattern.MatchString(rest) {
		return "", errors.New("the installer gave no claim link for this site")
	}
	return link, nil
}
