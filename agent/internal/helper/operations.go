package helper

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"time"

	"p202-agent/internal/audit"
	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

// cronWait is how long the minute's cron job is waited for, in seconds.
const cronWait = "180"

var claimPattern = regexp.MustCompile(`\A/202-config/claim\.php#code=p202own_[A-Za-z0-9_-]{43}\z`)

// verify is the control plane's gate for a licence: it takes a server that has
// what Prosper202 needs, a click and a sale that were recorded and read back,
// and a cron job that ran.
func verify(ctx context.Context, r *runner, job protocol.Job, made install) Outcome {
	if job.Domain != made.Domain {
		return Failed(false, "the install here is for another domain")
	}
	if job.NeedsMigrated {
		return Failed(false, "the data of the earlier install was not moved; this agent moves none")
	}
	if ready := r.ask(ctx, question{}, "preflight"); ready.problem != "" {
		return ready.failed()
	}
	checked := r.ask(ctx, question{}, "verify", "--recording", "--cron-wait="+cronWait)
	switch {
	case checked.problem != "":
		return checked.failed()
	case checked.status("cron-run") != "done":
		return Failed(true, "the cron job was not seen to run in %s seconds; check that the server's cron service is running", cronWait)
	case checked.status("recording") != "done" || checked.Click == "" || checked.Conversion == "":
		return Failed(false, "the installer did not say that a click and a sale were recorded")
	}
	version, err := r.siteVersion()
	if err != nil {
		return Failed(false, "%v", err)
	}
	return done(checked.report(map[string]any{
		"clickserver_version": version, "preflight": "passed",
		"synthetic_click_id": clip(checked.Click), "synthetic_conversion_id": clip(checked.Conversion),
		"conversion_persisted": true, "workers_healthy": true,
	}), "")
}

// invite answers whether the install has its owner and, while it has none, a
// new link to become it.
func invite(ctx context.Context, r *runner, made install) Outcome {
	found := r.ask(ctx, question{}, "verify", "--cron-wait=0")
	if found.Installed == nil {
		if found.problem == "" {
			found.problem = "the installer did not say whether there is an owner"
		}
		return found.failed()
	}
	if *found.Installed {
		return done(map[string]any{"owned": true}, "it has its owner")
	}
	invited := r.ask(ctx, question{}, "invite", "--url="+made.url())
	if invited.problem != "" {
		return Failed(true, "%s", invited.problem) // the owner may have come in between
	}
	link, err := made.claim(invited.Claim)
	if err != nil {
		return Failed(false, "%v", err)
	}
	return done(map[string]any{"owned": false, "claim_url": link}, "made a new claim link")
}

// claim takes a link only to this install: the site's own user can have
// changed the program that says it.
func (i install) claim(link string) (string, error) {
	rest, ok := strings.CutPrefix(link, i.url())
	if !ok || !claimPattern.MatchString(rest) {
		return "", errors.New("the installer gave no claim link for this site")
	}
	return link, nil
}

func (h Helper) upgrade(ctx context.Context, r *runner, job protocol.Job, made install, zip io.Reader) Outcome {
	file, cleanUp, err := h.keepRelease(zip, job)
	if err != nil {
		return Failed(true, "%v", err)
	}
	defer cleanUp()
	upgraded := r.ask(ctx, question{}, "upgrade", "--zip="+file, "--sha256="+job.SHA256, "--backup-taken")
	if upgraded.problem != "" {
		return Failed(false, "%s", upgraded.problem)
	}
	there, err := r.siteVersion()
	if err != nil {
		return Failed(false, "%v", err)
	}
	if there != job.Version {
		return Failed(false, "the installer said it was upgraded, but the files are of version %s", there)
	}
	return done(upgraded.report(map[string]any{"clickserver_version": there}), "at %s", made.url())
}

// suspend with keep_redirects closes the pages and the API and leaves the
// tracking; without it, the whole of the site stops.
func (h Helper) suspend(ctx context.Context, r *runner, job protocol.Job, made install) Outcome {
	if !job.KeepRedirects {
		left, err := h.stop(ctx, r, job.Deployment, &made)
		if err != nil {
			return Failed(true, "%v", err)
		}
		return done(nil, "stopped all of it%s", left)
	}
	if outcome := h.open(ctx, r, job.Deployment, &made); outcome != nil {
		return *outcome
	}
	if paused := r.ask(ctx, question{}, "pause"); paused.problem != "" {
		return paused.failed()
	}
	made.Paused = true
	if err := h.save(job.Deployment, made); err != nil {
		return Failed(true, "%v", err)
	}
	return done(nil, "closed its pages; tracking goes on")
}

func (h Helper) resume(ctx context.Context, r *runner, deployment string, made install) Outcome {
	if outcome := h.open(ctx, r, deployment, &made); outcome != nil {
		return *outcome
	}
	if resumed := r.ask(ctx, question{}, "resume"); resumed.problem != "" {
		return resumed.failed()
	}
	made.Paused = false
	if err := h.save(deployment, made); err != nil {
		return Failed(true, "%v", err)
	}
	return done(nil, "resumed")
}

// open undoes stop, if there is anything to undo.
func (h Helper) open(ctx context.Context, r *runner, deployment string, made *install) *Outcome {
	if made.Locked == nil {
		return nil
	}
	failed := func(outcome Outcome) *Outcome { return &outcome }
	if err := h.unlock(deployment, made, r); err != nil {
		return failed(Failed(true, "%v", err))
	}
	if scheduled := r.ask(ctx, question{}, "cron", "--cron-wait=0"); scheduled.problem != "" {
		return failed(scheduled.failed())
	}
	return nil
}

// stop takes the site's crontab line out and shuts its directory. A line that
// stays runs into the shut directory, so it is only said.
func (h Helper) stop(ctx context.Context, r *runner, deployment string, made *install) (left string, err error) {
	if _, err := os.Stat(filepath.Join(r.site.Path, "bin/p202-install")); err == nil && made.Locked == nil {
		if unscheduled := r.ask(ctx, question{}, "cron", "--remove"); unscheduled.problem != "" {
			left = "; its crontab line may be left: " + unscheduled.problem
		}
	}
	return left, h.lock(deployment, made, r.uid)
}

// terminate stops an install for good, and keeps its data for as long as the
// job says. Again, it only deletes what is due.
func (h Helper) terminate(ctx context.Context, trust host.Trust, job protocol.Job, made install) Outcome {
	err := h.stillThere(ctx, trust, made)
	if errors.Is(err, errGone) && (made.Finished || made.Since != 0) {
		if err := h.forget(job.Deployment); err != nil {
			return Failed(true, "%v", err)
		}
		return done(nil, "its cPanel account was gone")
	}
	if err != nil && !errors.Is(err, errSuspended) && !errors.Is(err, errGone) {
		return Failed(true, "%v", err)
	}
	did := "it was stopped before"
	if made.Ended == 0 {
		if did, err = h.stopForGood(ctx, trust, job, &made); err != nil {
			return Failed(true, "%v", err)
		}
	}
	if made.Due > h.Now().Unix() {
		return done(nil, "%s; its data is deleted on %s", did, time.Unix(made.Due, 0).UTC().Format(time.DateOnly))
	}
	if err := h.erase(ctx, trust, job.Deployment, made); err != nil {
		return Failed(true, "it is stopped, but its data is not deleted: %v", err)
	}
	return done(nil, "%s; its data is deleted", did)
}

func (h Helper) stopForGood(ctx context.Context, trust host.Trust, job protocol.Job, made *install) (did string, err error) {
	did = "stopped it (" + job.Reason + ")"
	if made.Site.Path != "" {
		r, err := newRunner(trust, made.Site)
		if err != nil {
			return "", err
		}
		left, err := h.stop(ctx, r, job.Deployment, made)
		if errors.Is(err, os.ErrNotExist) {
			left, err = "; its files were gone", nil
		}
		if err != nil {
			return "", err
		}
		did += left
	}
	made.Ended = h.Now().Unix()
	made.Due = made.Ended + job.RetainDays*24*3600
	return did, h.save(job.Deployment, *made)
}

// erase deletes what was made for an ended install, and nothing else that is
// on the server or in the customer's account.
func (h Helper) erase(ctx context.Context, trust host.Trust, deployment string, made install) error {
	if made.Name != "" {
		if made.Locked != nil {
			if err := made.Locked.erase(made.Site.Path); err != nil {
				return err
			}
		}
		if made.Password != "" || made.Finished { // the name was free, so the database was made here
			if err := (&runner{trust: trust, site: made.Site}).dropDatabase(ctx); err != nil {
				return err
			}
		}
		return h.forget(deployment)
	}
	c := h.cpanel(trust)
	found, err := c.account(ctx, made.Site.User)
	if err != nil {
		return err
	}
	if found == nil || made.Since != 0 && found.Since != made.Since || made.Since == 0 && !made.New {
		return h.forget(deployment)
	}
	if made.New && found.Domain == made.Domain {
		others, err := c.otherDomains(ctx, found.User)
		if err != nil {
			return err
		}
		if len(others) == 0 {
			if err := c.whm(ctx, nil, "removeacct", map[string]string{"username": found.User}); err != nil {
				return err
			}
			return h.forget(deployment)
		}
	}
	if made.Locked != nil {
		if err := made.Locked.erase(made.Site.Path); err != nil {
			return err
		}
	}
	if made.Site.Database != "" {
		if err := c.dropDatabase(ctx, found.User, made.Site.Database); err != nil {
			return err
		}
	}
	return h.forget(deployment)
}

// due deletes the data of ended installs whose time is up.
func (h Helper) due(ctx context.Context, trust host.Trust) Outcome {
	mine, _, err := h.all(trust)
	if err != nil {
		return Failed(true, "%v", err)
	}
	var failed []string
	for deployment, made := range mine {
		if made.Ended == 0 || made.Due > h.Now().Unix() {
			continue
		}
		entry := audit.Entry{Event: "data deleted", Deployment: deployment, Detail: made.url()}
		if err := h.erase(ctx, trust, deployment, made); err != nil {
			entry.Event, entry.Detail = "data not deleted", clip(err.Error())
			failed = append(failed, deployment+": "+err.Error())
		}
		h.record(entry)
	}
	if len(failed) > 0 {
		slices.Sort(failed)
		return Failed(true, "not deleted: %s", strings.Join(failed, "; "))
	}
	return done(nil, "")
}

// licence hands an install the licence the control plane signed for it.
func (h Helper) licence(ctx context.Context, trust host.Trust, in io.Reader) Outcome {
	data, err := host.ReadLimited(in, 300_000)
	if err != nil {
		return Failed(false, "refused: %v", err)
	}
	var bundle protocol.Bundle
	if err := json.Unmarshal(data, &bundle); err != nil {
		return Failed(false, "refused: %v", err)
	}
	licence, err := protocol.OpenLicence(bundle.Licence, trust.Server, trust.Key, h.Now())
	if err != nil {
		return Failed(false, "refused: %v", err)
	}
	made, found, err := h.install(trust, licence.Deployment)
	if err != nil {
		return Failed(false, "%v", err)
	}
	if !found || !made.Finished || made.Ended != 0 || made.Locked != nil {
		return done(map[string]any{"taken": false}, "")
	}
	if licence.Tenant != made.Tenant || licence.Domain != made.Domain {
		return Failed(false, "the licence is for another tenant or domain than the install's")
	}
	if err := h.stillThere(ctx, trust, made); err != nil {
		return Failed(true, "%v", err)
	}
	r, err := newRunner(trust, made.Site)
	if err != nil {
		return Failed(false, "%v", err)
	}
	file, err := json.Marshal(struct {
		Version int `json:"p202_licence"`
		protocol.Bundle
	}{1, bundle})
	if err != nil {
		return Failed(false, "%v", err)
	}
	given := r.ask(ctx, question{stdin: string(file)}, "licence", "--url="+made.url())
	if given.problem != "" {
		return given.failed()
	}
	taken := given.status("licence") == "done"
	if taken {
		h.record(audit.Entry{Event: "licence given", Deployment: licence.Deployment})
	}
	return done(map[string]any{"taken": taken || given.status("licence") == "already"}, "")
}

func (i install) taken(domain string) error {
	if i.Domain != domain {
		return nil
	}
	if i.Due != 0 {
		return fmt.Errorf("an earlier install for this domain was ended, and its data is kept on this server until %s; use another server, or have that one's data deleted",
			time.Unix(i.Due, 0).UTC().Format(time.DateOnly))
	}
	return errors.New("this server has another install for this domain")
}
