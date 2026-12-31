// p202-agent looks after Prosper202 installs on this server for a control plane
// it was paired with. It calls out and is never called; it does the seven things
// in internal/protocol/job.go and nothing else. See PROTOCOL.md.
package main

import (
	"bufio"
	"context"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"os/signal"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"

	"p202-agent/internal/audit"
	"p202-agent/internal/helper"
	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

// Set when the binary is built (-ldflags -X), and by nothing else: root runs
// this, so where it looks is not its caller's to say. The tests build one
// with a scratch root.
var (
	version  = "dev"
	root     = ""
	releases = "https://github.com/tracking202/prosper202/releases/download"
)

const usage = `p202-agent looks after Prosper202 installs on this server for a control plane.

  p202-agent pair --server=https://... --site=NAME=/full/path
                              pair this server for one install, to go in that directory;
                              the code is read from the terminal
             [--site-user=www-data] [--database=prosper202] [--agent-user=p202-agent]
             [--php=/usr/bin/php] [--key-fingerprint=SHA256]
  p202-agent pair --server=https://... --whm [--whm-package=NAME]
                              pair a cPanel server: jobs may make accounts on it, of that package
  p202-agent run [--once]     ask for jobs until stopped
  p202-agent status           what this server is paired with
  p202-agent disable          stop taking jobs; enable starts again
  p202-agent rotate           replace this server's key
  p202-agent revoke           end the pairing and remove the key
  p202-agent audit            check both audit logs
  p202-agent panel            the installs on a cPanel server, as JSON; what the pages in WHM and cPanel ask
             [--account=NAME] [--action=install|retry|link] [--domain=NAME] [--folder=NAME] [--deployment=ID]
  p202-agent version

Everything but run and status is for root. None of them stops or changes a site.
`

type app struct {
	root  string
	paths host.Paths
	in    io.Reader
	out   io.Writer
}

type usageError struct{ error }

func main() {
	a := &app{root: root, paths: host.Under(root), in: os.Stdin, out: os.Stdout}
	err := a.run(os.Args[1:])
	if err == nil {
		return
	}
	fmt.Fprintln(os.Stderr, "Error:", err)
	var wrong usageError
	if errors.As(err, &wrong) {
		fmt.Fprint(os.Stderr, "\n"+usage)
		os.Exit(2)
	}
	os.Exit(1)
}

func (a *app) run(args []string) error {
	if len(args) == 0 {
		return usageError{errors.New("no command was given")}
	}
	command, rest := args[0], args[1:]
	flags := flag.NewFlagSet(command, flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	plain := map[string]func() error{
		"helper": a.helper, "status": a.status, "rotate": a.rotate, "revoke": a.revoke, "audit": a.audit,
		"disable": func() error { return a.setDisabled(true) },
		"enable":  func() error { return a.setDisabled(false) },
		"version": func() error { return a.say("p202-agent %s", version) },
		"help":    func() error { return a.say("%s", usage) },
	}
	if do, ok := plain[command]; ok {
		if len(rest) > 0 {
			return usageError{fmt.Errorf("%s takes no options", command)}
		}
		return do()
	}
	switch command {
	case "run":
		once := flags.Bool("once", false, "")
		if err := parse(flags, rest); err != nil {
			return err
		}
		ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
		defer stop()
		err := a.loop(ctx, *once)
		if errors.Is(err, errRevoked) {
			// Nothing to do again: the service ends, and the site goes on.
			return a.say("%v. The site is not affected. Pair again to go on.", errRevoked)
		}
		return err
	case "pair":
		p := pairing{}
		flags.StringVar(&p.server, "server", "", "")
		flags.StringVar(&p.site, "site", "", "")
		flags.StringVar(&p.siteUser, "site-user", "www-data", "")
		flags.StringVar(&p.database, "database", "prosper202", "")
		flags.StringVar(&p.agentUser, "agent-user", "p202-agent", "")
		flags.StringVar(&p.php, "php", "/usr/bin/php", "")
		flags.StringVar(&p.dbClient, "database-client", "/usr/bin/mysql", "")
		flags.BoolVar(&p.whm, "whm", false, "")
		flags.StringVar(&p.plan, "whm-package", "", "")
		flags.StringVar(&p.fingerprint, "key-fingerprint", "", "")
		if err := parse(flags, rest); err != nil {
			return err
		}
		return a.pair(p)
	case "panel":
		ask := panelRequest{}
		flags.StringVar(&ask.account, "account", "", "")
		flags.StringVar(&ask.action, "action", "", "")
		flags.StringVar(&ask.domain, "domain", "", "")
		flags.StringVar(&ask.folder, "folder", "", "")
		flags.StringVar(&ask.deployment, "deployment", "", "")
		if err := parse(flags, rest); err != nil {
			return err
		}
		return a.panel(ask)
	}
	return usageError{fmt.Errorf("%q is not a command", command)}
}

func parse(flags *flag.FlagSet, args []string) error {
	if err := flags.Parse(args); err != nil {
		return usageError{err}
	}
	if flags.NArg() > 0 {
		return usageError{fmt.Errorf("%q is not an option", flags.Arg(0))}
	}
	return nil
}

func (a *app) say(format string, args ...any) error {
	_, err := fmt.Fprintf(a.out, format+"\n", args...)
	return err
}

func (a *app) helper() error {
	outcome := helper.Helper{Paths: a.paths, Root: a.root, Now: time.Now}.Run(context.Background(), a.in)
	return json.NewEncoder(a.out).Encode(outcome)
}

type pairing struct {
	server, site, siteUser, database, agentUser, php, dbClient, fingerprint, plan string
	whm                                                                           bool
}

func (a *app) pair(p pairing) error {
	if _, err := a.paths.LoadTrust(); !errors.Is(err, host.ErrNotPaired) {
		if err != nil {
			return err
		}
		return errors.New("this server is paired already; run revoke first to pair it with another")
	}
	name, path, named := strings.Cut(p.site, "=")
	if named == p.whm || !named && p.site != "" {
		return usageError{errors.New("--site=NAME=/full/path names the site to look after, or --whm lets it make cPanel accounts: one of the two")}
	}
	if p.plan != "" && !p.whm {
		return usageError{errors.New("--whm-package goes with --whm")}
	}
	machine, err := host.Machine(a.root)
	if err != nil {
		return err
	}
	trust := host.Trust{
		Server: p.server, PHP: p.php, DBClient: p.dbClient, Releases: releases, Machine: machine,
		Bootstrap: a.root + "/usr/local/lib/p202-agent/p202-bootstrap",
		Sites:     map[string]host.Site{},
	}
	scope := "one install, at " + path
	if named {
		trust.Sites[name] = host.Site{Path: path, User: p.siteUser, Database: p.database}
	} else {
		trust.WHM = &host.WHM{Package: p.plan}
		if _, err := os.Stat(filepath.Join(a.paths.CPanel, "bin/whmapi1")); err != nil {
			return fmt.Errorf("--whm is for a cPanel server, and this is none: %w", err)
		}
		scope = "installs in cPanel accounts, which it may also make"
	}
	// Everything that can be wrong here is found before the code is spent.
	if err := trust.CheckOptions(); err != nil {
		return usageError{err}
	}
	if _, err := fmt.Fprint(os.Stderr, "Pairing code: "); err != nil {
		return err
	}
	code, err := bufio.NewReader(io.LimitReader(a.in, 16*1024)).ReadString('\n')
	if err != nil && !errors.Is(err, io.EOF) {
		return err
	}
	if code = strings.TrimSpace(code); !protocol.IsPairingCode(code) {
		return errors.New("that is not a pairing code: one begins with p202pair_ and is shown once, where the server was added")
	}
	if err := errors.Join(
		os.MkdirAll(a.paths.Trust, 0o755), os.MkdirAll(a.paths.State, 0o700), os.MkdirAll(a.paths.Boundary, 0o755),
	); err != nil {
		return err
	}
	ctx := context.Background()
	client := host.Client{Server: p.server, Now: time.Now, HTTP: host.NewHTTP()}
	if client.Key, err = a.paths.NewKey(host.CurrentKey); err != nil {
		return err
	}
	given, err := enroll(ctx, client, code)
	if err != nil {
		return errors.Join(err, a.paths.ForgetKeys())
	}
	client.Host, trust.Host, trust.Key, trust.Poll = given.Host, given.Host, given.Key, given.Poll
	fingerprint, err := given.Key.Fingerprint()
	if err != nil {
		return errors.Join(err, a.paths.ForgetKeys())
	}
	if want := strings.ToLower(p.fingerprint); want != "" && subtle.ConstantTimeCompare([]byte(fingerprint), []byte(want)) != 1 {
		return errors.Join(fmt.Errorf("the control plane's signing key has the fingerprint %s, not the one you gave, so the pairing was ended", fingerprint),
			client.Revoke(ctx), a.paths.ForgetKeys())
	}
	if err := a.paths.SaveTrust(trust); err != nil {
		return fmt.Errorf("paired as %s, but that could not be kept; ask for a new code and pair again: %w", trust.Host, err)
	}
	log := audit.Log{Path: filepath.Join(a.paths.State, "audit.log")}
	if err := log.Append(audit.Entry{Event: "paired", Detail: p.server + " for " + scope}); err != nil {
		return err
	}
	if err := a.giveState(p.agentUser); err != nil {
		return err
	}
	if err := a.say("Paired with %s as %s, for %s.", p.server, trust.Host, scope); err != nil {
		return err
	}
	if p.fingerprint == "" {
		return a.say("Its signing key is %s; compare it with the one shown where the server was added.", fingerprint)
	}
	return nil
}

// enroll asks again when the answer was lost: the same key gets the same one.
func enroll(ctx context.Context, client host.Client, code string) (host.Enrolment, error) {
	for try := 1; ; try++ {
		given, err := client.Enroll(ctx, code, version)
		var refusal *host.Refusal
		if err == nil || try == 3 || errors.As(err, &refusal) && !refusal.Passing() {
			return given, err
		}
		time.Sleep(2 * time.Second)
	}
}

// giveState lets the unprivileged agent have its own files.
func (a *app) giveState(name string) error {
	if os.Geteuid() != 0 {
		return nil
	}
	account, err := user.Lookup(name)
	if err != nil {
		return fmt.Errorf("the agent's user: %w", err)
	}
	uid, err := strconv.Atoi(account.Uid)
	if err != nil {
		return err
	}
	gid, err := strconv.Atoi(account.Gid)
	if err != nil {
		return err
	}
	if uid == 0 {
		return errors.New("the agent is not run as root; name another user with --agent-user")
	}
	return a.chownState(uid, gid)
}

func (a *app) chownState(uid, gid int) error {
	entries, err := os.ReadDir(a.paths.State)
	if err != nil {
		return err
	}
	all := os.Lchown(a.paths.State, uid, gid)
	for _, entry := range entries {
		all = errors.Join(all, os.Lchown(filepath.Join(a.paths.State, entry.Name()), uid, gid))
	}
	return all
}

// keepOwner gives files root has just written back to whoever has the rest.
func (a *app) keepOwner() error {
	info, err := os.Stat(a.paths.State)
	if err != nil {
		return err
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok || os.Geteuid() != 0 {
		return nil
	}
	return a.chownState(int(stat.Uid), int(stat.Gid))
}

func (a *app) status() error {
	trust, err := a.paths.LoadTrust()
	if errors.Is(err, host.ErrNotPaired) {
		return a.say("Not paired.")
	}
	if err != nil {
		return err
	}
	disabled, err := a.paths.Disabled()
	if err != nil {
		return err
	}
	state := "taking jobs while `p202-agent run` is running"
	if disabled {
		state = "disabled"
	}
	if err := a.say("Paired with %s as %s: %s.", trust.Server, trust.Host, state); err != nil {
		return err
	}
	for name, site := range trust.Sites {
		if err := a.say("Site %s: %s, as %s, database %s", name, site.Path, site.User, site.Database); err != nil {
			return err
		}
	}
	if trust.WHM != nil {
		return a.say("May make cPanel accounts here; root finds its installs in %s", filepath.Join(a.paths.Boundary, "installs"))
	}
	return nil
}

// asRoot stops a command half its work would be refused to.
func (a *app) asRoot() error {
	mine, err := a.paths.HelperIsMine()
	if errors.Is(err, os.ErrNotExist) {
		return host.ErrNotPaired
	}
	if err == nil && !mine {
		err = errors.New("run this as root")
	}
	return err
}

func (a *app) setDisabled(disabled bool) error {
	if err := a.asRoot(); err != nil {
		return err
	}
	if err := a.paths.SetDisabled(disabled); err != nil {
		return err
	}
	if disabled {
		return a.say("Disabled: no job is taken or run. Every site, its cron and its tracking go on.")
	}
	return a.say("Enabled.")
}

// rotate can be run again after a lost answer: the new key is kept before it
// is sent, and the control plane takes the same one twice.
func (a *app) rotate() error {
	g, err := a.agent()
	if err != nil {
		return err
	}
	next, err := a.paths.LoadKey(host.NextKey)
	if errors.Is(err, os.ErrNotExist) {
		next, err = a.paths.NewKey(host.NextKey)
	}
	if err != nil {
		return err
	}
	ctx, current := context.Background(), g.client.Key
	err = g.client.Rotate(ctx, current, next)
	var refusal *host.Refusal
	if errors.As(err, &refusal) && refusal.Status == 401 && refusal.Code != "host_revoked" {
		g.client.Key = next
		if retry := g.client.Rotate(ctx, current, next); retry != nil {
			return errors.Join(err, a.keepOwner())
		}
		err = nil
	}
	if err != nil {
		return errors.Join(fmt.Errorf("the key was not replaced; run rotate again: %w", err), a.keepOwner())
	}
	if err := errors.Join(a.paths.PromoteKey(), g.log.Append(audit.Entry{Event: "key rotated"}), a.keepOwner()); err != nil {
		return err
	}
	return a.say("This server has a new key; the old one no longer works.")
}

func (a *app) revoke() error {
	if err := a.asRoot(); err != nil {
		return err
	}
	g, err := a.agent()
	var told error
	if err == nil {
		told = g.client.Revoke(context.Background())
		var refusal *host.Refusal
		if errors.As(told, &refusal) && refusal.Code == "host_revoked" {
			told = nil
		}
		told = errors.Join(told, g.log.Append(audit.Entry{Event: "revoked"}))
	} else {
		told = err
	}
	// Removed here whatever the control plane says: without them no job verifies.
	if err := errors.Join(a.paths.Forget(), a.paths.ForgetKeys()); err != nil {
		return err
	}
	if told != nil {
		return fmt.Errorf("the pairing is removed from this server, but the control plane did not confirm it, so revoke it there too: %w", told)
	}
	return a.say("Revoked, there and here. Every site, its cron and its tracking go on.")
}

func (a *app) audit() error {
	var all error
	for _, directory := range []string{a.paths.State, a.paths.Boundary} {
		path := filepath.Join(directory, "audit.log")
		count, err := audit.Log{Path: path}.Check()
		if err == nil {
			err = a.say("%s: %d entries, each following the one before", path, count)
		}
		all = errors.Join(all, err)
	}
	return all
}
