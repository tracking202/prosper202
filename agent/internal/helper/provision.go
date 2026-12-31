package helper

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"maps"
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
	// cpanelFolder is where an install goes under its domain when the control plane names no folder.
	cpanelFolder = "p202"
)

var phpPattern = regexp.MustCompile(`\Aea-php([0-9]{2,3})\z`)

// provisioning is one job's work, and how to take back what it has made.
type provisioning struct {
	Helper
	cpanel  cpanel
	job     protocol.Job
	made    install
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

// provision makes an install and answers with its owner's link. The same job
// again goes on from what is there, and makes a new link while there is no owner.
func (h Helper) provision(ctx context.Context, trust host.Trust, job protocol.Job, made install, found bool, zip io.Reader) Outcome {
	if job.MigrateData {
		return Failed(false, "this agent does not move an install's data from another server; make a new install instead, or move it by hand")
	}
	switch {
	case made.Ended != 0:
		return Failed(false, "the install was ended on this host")
	case made.Locked != nil || made.Paused:
		return Failed(false, "the install is suspended; resume it first")
	}
	mine, others, err := h.all(trust)
	if err != nil {
		return Failed(true, "%v", err)
	}
	delete(mine, job.Deployment)
	others = slices.AppendSeq(others, maps.Values(mine))
	for _, other := range others {
		if err := other.taken(job.Domain); err != nil {
			return Failed(false, "refused: %v", err)
		}
	}
	p := provisioning{Helper: h, cpanel: h.cpanel(trust), job: job, made: made, resumed: found, began: h.Now()}
	if trust.WHM != nil {
		return p.inCPanel(ctx, trust, zip)
	}
	return p.onSite(ctx, trust, others, zip)
}

// differs is about a job for an install that was begun with other values.
func (p *provisioning) differs(wanted install) bool {
	return p.made.Tenant != wanted.Tenant || p.made.Domain != wanted.Domain || p.made.Folder != wanted.Folder ||
		p.made.Name == "" && p.made.Site.User != wanted.Site.User
}

const otherValues = "refused: this install was asked for before with another tenant, domain, account or folder"

// onSite makes the install at a site the server's operator named. Nothing is
// taken back when it fails: the next try goes on from there.
func (p *provisioning) onSite(ctx context.Context, trust host.Trust, others []install, zip io.Reader) Outcome {
	if p.job.Username != "" || p.job.Folder != "" {
		return Failed(false, "refused: this is not a cPanel server, so a cPanel account and a folder do not go with it")
	}
	wanted := install{Server: trust.Server, Tenant: p.job.Tenant, Domain: p.job.Domain}
	if !p.resumed {
		for _, name := range slices.Sorted(maps.Keys(trust.Sites)) {
			site := trust.Sites[name]
			used := slices.ContainsFunc(others, func(i install) bool { return i.Site.Path == site.Path || i.Site.Database == site.Database })
			if wanted.Name == "" && !used {
				wanted.Name, wanted.Site = name, site
			}
		}
		if wanted.Name == "" {
			return Failed(false, "refused: every site this server's operator named has an install, or keeps the data of one that was ended")
		}
		if entries, err := os.ReadDir(wanted.Site.Path); err == nil && len(entries) > 0 {
			return Failed(false, "the directory of the site %s is not empty, so it was left alone", wanted.Name)
		} else if err != nil && !errors.Is(err, os.ErrNotExist) {
			return Failed(false, "%v", err)
		}
	} else if p.made.Name == "" || p.differs(wanted) {
		return Failed(false, otherValues)
	} else {
		wanted = p.made
	}
	r, err := newRunner(trust, wanted.Site)
	if err != nil {
		return Failed(false, "%v", err)
	}
	file, cleanUp, err := p.keepRelease(zip, p.job)
	if err != nil {
		return Failed(true, "%v", err)
	}
	defer cleanUp()
	if p.made = wanted; !p.made.Finished && p.made.Password == "" {
		if err := r.nameIsFree(ctx); err != nil {
			return Failed(errors.Is(err, errNoAnswer), "%v", err)
		}
		if p.made.Password, err = randomPassword(); err != nil {
			return Failed(true, "%v", err)
		}
	}
	if err := p.save(); err != nil {
		return Failed(true, "%v", err)
	}
	if err := r.unpack(ctx, file, p.job.SHA256); err != nil {
		return Failed(true, "%v", err)
	}
	outcome := p.finish(ctx, r, func(options []string) ([]string, error) {
		database := p.made.Site.Database
		return append(options, "--db-host=localhost", "--db-name="+database, "--db-user="+database), r.makeDatabase(ctx, p.made.Password)
	})
	if outcome.Status != "succeeded" {
		outcome.Error = clip(strings.TrimRight(outcome.Error, ". ") + ". What was made is kept; the next try goes on from it")
	}
	return outcome
}

// inCPanel makes the install in a cPanel account, and the account if there is
// none. A job that fails takes back what it made.
func (p *provisioning) inCPanel(ctx context.Context, trust host.Trust, zip io.Reader) Outcome {
	wanted := install{
		Server: trust.Server, Tenant: p.job.Tenant, Domain: p.job.Domain, Email: p.job.Email, Folder: p.job.Folder,
		Site: host.Site{User: p.job.Username},
	}
	if wanted.Site.User == "" {
		wanted.Site.User = "p" + strings.TrimPrefix(p.job.Deployment, "dep_")[:7]
	}
	if wanted.Folder == "" {
		wanted.Folder = cpanelFolder
	}
	if p.resumed && (p.made.Name != "" || p.differs(wanted)) {
		return Failed(false, otherValues)
	}
	if !p.resumed {
		p.made = wanted
	}
	if p.made.Finished {
		if err := p.stillThere(ctx, trust, p.made); err != nil {
			return Failed(errors.Is(err, errNoAnswer), "%v", err)
		}
		r, err := newRunner(trust, p.made.Site)
		if err != nil {
			return Failed(false, "%v", err)
		}
		return p.finish(ctx, r, nil)
	}
	file, cleanUp, err := p.keepRelease(zip, p.job)
	if err != nil {
		return Failed(true, "%v", err)
	}
	defer cleanUp()
	outcome := p.build(ctx, trust, file)
	if outcome.Status != "succeeded" {
		outcome.Error = p.takeBack(ctx, outcome.Error)
	}
	return outcome
}

// takeBack undoes what this job made, the last thing first, and says what is
// left after why it failed.
func (p *provisioning) takeBack(ctx context.Context, why string) string {
	says := func(what string) string {
		most := 500 - len(what)
		if why = strings.TrimRight(why, ". "); len(why) > most {
			why = strings.ToValidUTF8(why[:max(most, 0)], "")
		}
		return clip(why + what)
	}
	if p.unsure {
		return says(". Everything made was kept; the next try goes on from it")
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
		return says(". Not removed again: " + strings.Join(left, ", "))
	}
	if p.resumed && !p.hasMadeAccount {
		return says(". What an earlier try had made is still there; the next goes on from it")
	}
	if err := p.forget(p.job.Deployment); err != nil {
		return says(". Nothing was left but this host's note of the job")
	}
	return says(". Nothing was left behind")
}

func (p *provisioning) save() error { return p.Helper.save(p.job.Deployment, p.made) }

func (p *provisioning) build(ctx context.Context, trust host.Trust, zip string) Outcome {
	if outcome := p.account(ctx, trust.WHM.Package); outcome != nil {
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
		return Failed(errors.Is(err, errNoAnswer), "%v", err)
	}
	return p.finish(ctx, r, func(options []string) ([]string, error) {
		server, err := p.cpanel.databaseServer(ctx, p.made.Site.User)
		if err == nil {
			err = p.database(ctx, r)
		}
		database := p.made.Site.Database
		return append(options, "--db-host="+server, "--db-name="+database, "--db-user="+database), err
	})
}

// finish has the site's own installer do its part, once database has made one
// and added how to reach it. All of it may be there already.
func (p *provisioning) finish(ctx context.Context, r *runner, database func(options []string) ([]string, error)) Outcome {
	if ready := r.ask(ctx, question{}, "preflight"); ready.problem != "" {
		return ready.failed()
	}
	options := []string{"--url=" + p.made.url(), "--tenant-id=" + p.made.Tenant, "--deployment-id=" + p.job.Deployment}
	with := question{}
	if _, err := os.Lstat(filepath.Join(r.site.Path, "202-config.php")); errors.Is(err, os.ErrNotExist) && database != nil {
		if options, err = database(options); err != nil {
			return Failed(true, "%v", err)
		}
		with.env = []string{"P202_DB_PASS=" + p.made.Password}
	} else if err != nil {
		return Failed(false, "%v", err)
	}
	installed := r.ask(ctx, with, "install", options...)
	if installed.problem != "" {
		return installed.failed()
	}
	owned, link := installed.Installed != nil && *installed.Installed, ""
	if !owned {
		var err error
		if link, err = p.made.claim(installed.Claim); err != nil {
			return Failed(false, "%v", err)
		}
	}
	if scheduled := r.ask(ctx, question{}, "cron", "--cron-wait=0"); scheduled.problem != "" {
		p.unsure = !scheduled.answered // its line may be in the crontab
		return scheduled.failed()
	}
	version, err := r.siteVersion()
	if err != nil {
		return Failed(false, "%v", err)
	}
	p.made.Finished, p.made.Password = true, ""
	if err := p.save(); err != nil {
		p.unsure = true // it is all there
		return Failed(true, "%v", err)
	}
	evidence := map[string]any{"clickserver_version": version, "url": p.made.url(), "owned": owned}
	if link != "" {
		evidence["claim_url"] = link
	}
	did := "at " + r.site.Path
	if p.made.Name == "" {
		evidence["cpanel_username"] = p.made.Site.User
		if p.made.New {
			did = "made the account " + p.made.Site.User + ", " + did
		}
	}
	return done(evidence, "%s, for %s", did, p.made.url())
}

// account makes the account, or finds the one that has both the username and
// the domain. A half match is somebody else's.
func (p *provisioning) account(ctx context.Context, plan string) *Outcome {
	failed := func(retryable bool, format string, args ...any) *Outcome {
		outcome := Failed(retryable, format, args...)
		return &outcome
	}
	name, domain := p.made.Site.User, p.made.Domain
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
		if err := p.cpanel.createAccount(ctx, name, domain, p.made.Email, plan); err != nil {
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
	case p.made.Since != 0 && (found == nil || p.made.Since != found.Since):
		return failed(false, "%v; have a new install made", errGone)
	case found == nil:
		return failed(false, "refused: the domain belongs to another account here; name its cPanel user name to use it")
	case owner != name:
		return failed(false, "refused: there is an account of that name, and the domain is not one of its own")
	case bool(found.Suspended):
		return failed(false, "%v", errSuspended)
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
	found, err := p.cpanel.account(ctx, p.made.Site.User)
	if err != nil || found == nil {
		return err
	}
	if found.Domain != p.made.Domain || found.Since < p.began.Unix() {
		return errors.New("the account is not the one this job made, so it was left alone")
	}
	return p.cpanel.whm(ctx, nil, "removeacct", map[string]string{"username": found.User})
}

// target is the site's directory, in the document root cPanel gave the domain.
func (p *provisioning) target(ctx context.Context, r *runner) (string, error) {
	root, err := p.cpanel.documentRoot(ctx, p.made.Site.User, p.made.Domain)
	if err != nil {
		return "", err
	}
	target := root + "/" + p.made.Folder
	if info, err := os.Lstat(root); err != nil {
		return "", fmt.Errorf("the domain's document root: %w", err)
	} else if stat, ok := info.Sys().(*syscall.Stat_t); !ok || !info.IsDir() || stat.Uid != r.uid {
		return "", errors.New("the domain's document root is not a directory of the account's own")
	}
	if p.made.Site.Path != "" {
		if p.made.Site.Path != target {
			return "", errors.New("the domain's document root is another one than when the install was begun")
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
	version, err := p.cpanel.phpVersion(ctx, p.made.Site.User, p.made.Domain)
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
		err = p.cpanel.whm(ctx, nil, "php_set_vhost_versions", map[string]string{"version": version, "vhost": p.made.Domain})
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
	if err := r.bootstrap(ctx, zip, p.job.SHA256, true); err != nil {
		p.unsure = errors.Is(err, errNoAnswer)
		return err
	}
	p.unpacked = true
	p.undo = append(p.undo, undoing{"the folder " + p.made.Folder, func(ctx context.Context) error {
		_, problem, code, err := r.run(ctx, program{path: "/bin/rm", args: []string{"-rf", "--", r.site.Path}, asSite: true})
		if err == nil && code != 0 {
			err = fmt.Errorf("rm: %s", problem)
		}
		return err
	}})
	return nil
}

// database is made in cPanel, so that it is the account's own.
func (p *provisioning) database(ctx context.Context, r *runner) error {
	account := p.made.Site.User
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
		if err := p.made.Site.Check(); err != nil {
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
	if !hasDatabase || !hasUser {
		p.undo = append(p.undo, undoing{"the database " + name, func(ctx context.Context) error {
			// A folder that stays, with its 202-config.php, stays with its database.
			if _, err := os.Lstat(filepath.Join(r.site.Path, "202-config.php")); err == nil && !p.unpacked {
				return nil
			}
			return p.cpanel.dropDatabase(ctx, account, name)
		}})
	}
	if !hasDatabase {
		if err := p.cpanel.uapi(ctx, nil, account, "Mysql", "create_database", map[string]string{"name": name}); err != nil {
			return err
		}
	}
	if !hasUser {
		err := p.cpanel.uapi(ctx, nil, account, "Mysql", "create_user", map[string]string{"name": name, "password": p.made.Password})
		if err != nil {
			return err
		}
	}
	return p.cpanel.uapi(ctx, nil, account, "Mysql", "set_privileges_on_database", map[string]string{
		"user": name, "database": name, "privileges": strings.ReplaceAll(Privileges, ", ", ","),
	})
}
