// Package helper is the privileged side of the agent. It runs as root, once
// for each job, and is given one thing: the job as the control plane signed
// it, followed by the release's zip when the job names one. It checks the job
// again from root's own files, so what the unprivileged agent says, or an
// attacker who has become the agent, adds nothing to what was signed.
//
// Root itself does five things and no more: unpack a release whose SHA-256
// was signed, give its files to the site's user, make the site's database and
// user, ask cPanel for an account and its database, and become the site's user. Every program it starts is named here
// with its arguments; there is no shell. The site's own PHP runs as the
// site's user only, because that user can change it.
package helper

import (
	"bufio"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"p202-agent/internal/audit"
	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

const (
	maxEnvelope = 16 * 1024
	// MaxRelease bounds the zip.
	MaxRelease = 512 << 20
	jobTime    = 40 * time.Minute
)

// Outcome is what the control plane is told.
type Outcome struct {
	Status    string    `json:"status"` // succeeded or failed
	Evidence  *Evidence `json:"evidence,omitempty"`
	Error     string    `json:"error,omitempty"`
	Retryable bool      `json:"retryable,omitempty"`

	did  string // for root's audit log
	code string // the owner's, for the job that answers it
}

// Evidence is what an operation found.
type Evidence struct {
	Complete     bool   `json:"complete"`
	Already      bool   `json:"already,omitempty"`
	Steps        []Step `json:"steps,omitempty"`
	Version      string `json:"version,omitempty"`
	Installed    *bool  `json:"installed,omitempty"`
	FirstClickAt string `json:"first_click_at,omitempty"`

	// ClaimCode makes whoever holds it the install's owner. A database job on
	// a site with no owner answers one; it is in no log.
	ClaimCode string `json:"claim_code,omitempty"`

	// provision's own
	URL        string `json:"url,omitempty"`
	ClaimURL   string `json:"claim_url,omitempty"`
	NewAccount bool   `json:"new_account,omitempty"`
}

// Step is one step of bin/p202-install's answer.
type Step struct {
	Step   string `json:"step"`
	Status string `json:"status"`
}

// Failed is an outcome nothing was gained by.
func Failed(retryable bool, format string, args ...any) Outcome {
	return Outcome{Status: "failed", Error: clip(fmt.Sprintf(format, args...)), Retryable: retryable}
}

// Helper does one job.
type Helper struct {
	Paths host.Paths
	Root  string
	Now   func() time.Time
}

// Run reads the envelope's line, and the zip after it, from in.
func (h Helper) Run(ctx context.Context, in io.Reader) Outcome {
	log := audit.Log{Path: filepath.Join(h.Paths.Boundary, "audit.log")}
	refuse := func(job protocol.Job, err error) Outcome {
		entry := entryOf("refused", job)
		entry.Detail = clip(err.Error())
		if logErr := log.Append(entry); logErr != nil {
			err = errors.Join(err, logErr)
		}
		return Failed(false, "refused: %v", err)
	}
	if err := os.MkdirAll(h.Paths.Boundary, 0o755); err != nil {
		return Failed(true, "the helper's directory: %v", err)
	}

	reader := bufio.NewReaderSize(in, maxEnvelope)
	line, err := reader.ReadSlice('\n')
	if err != nil {
		return refuse(protocol.Job{}, errors.New("no job was given, or one too long"))
	}
	trust, err := h.trust()
	if err != nil {
		return refuse(protocol.Job{}, err)
	}
	job, err := protocol.OpenJob(strings.TrimSuffix(string(line), "\n"), trust.Server, trust.Host, trust.Keys, h.Now())
	if err != nil {
		return refuse(protocol.Job{}, err)
	}
	ctx, cancel := context.WithTimeout(ctx, jobTime)
	defer cancel()
	site, err := h.site(ctx, trust, job)
	if err != nil {
		return refuse(job, err)
	}
	seen := seenJobs{filepath.Join(h.Paths.Boundary, "seen")}
	if err := seen.take(job, h.Now()); err != nil {
		return refuse(job, err)
	}
	// Written before anything is done: a job that cannot be recorded does not run.
	if err := log.Append(entryOf("started", job)); err != nil {
		return Failed(true, "%v", err)
	}

	outcome := h.do(ctx, trust, site, job, reader)
	entry := entryOf(outcome.Status, job)
	entry.Detail = strings.TrimSpace(outcome.did + " " + outcome.Error)
	if err := log.Append(entry); err != nil && outcome.Status == "succeeded" {
		// What was done stands, so it is not answered as failed.
		fmt.Fprintln(os.Stderr, "p202-agent helper:", err)
	}
	return outcome
}

func (h Helper) trust() (host.Trust, error) {
	disabled, err := h.Paths.Disabled()
	if err != nil {
		return host.Trust{}, err
	}
	if disabled {
		return host.Trust{}, errors.New("the agent is disabled on this host")
	}
	trust, err := h.Paths.LoadTrust()
	if err != nil {
		return host.Trust{}, err
	}
	machine, err := host.Machine(h.Root)
	if err != nil {
		return host.Trust{}, err
	}
	if machine != trust.Machine {
		return host.Trust{}, errors.New("this is not the machine that was paired; pair it again")
	}
	return trust, nil
}

// site is what the operator named, or what a provision job made. A provision
// job has none yet.
func (h Helper) site(ctx context.Context, trust host.Trust, job protocol.Job) (host.Site, error) {
	site, named := trust.Sites[job.Site]
	if job.Operation == protocol.Provision {
		if trust.WHM == nil {
			return host.Site{}, errors.New("this host was not paired with --whm, so it makes no cPanel accounts")
		}
		if named {
			return host.Site{}, fmt.Errorf("site %q is one this host's operator named", job.Site)
		}
		return host.Site{}, nil
	}
	if named {
		return site, nil
	}
	made, found, err := h.tenant(trust, job.Site)
	if err != nil {
		return host.Site{}, err
	}
	if !found {
		return host.Site{}, fmt.Errorf("this host has no site %q", job.Site)
	}
	if !made.Finished {
		return host.Site{}, fmt.Errorf("site %q was not finished; send its provision job again", job.Site)
	}
	if job.Operation == protocol.Release || job.Operation == protocol.Database {
		return host.Site{}, fmt.Errorf("site %q was made by a provision job, which does this itself", job.Site)
	}
	if _, err := h.cpanel(trust).accountOf(ctx, made); err != nil {
		return host.Site{}, err
	}
	return made.Site, nil
}

func (h Helper) do(ctx context.Context, trust host.Trust, site host.Site, job protocol.Job, zip io.Reader) Outcome {
	if job.Operation == protocol.Provision {
		return h.provision(ctx, trust, job, zip)
	}
	runner, err := newRunner(trust, site)
	if err != nil {
		return Failed(false, "%v", err)
	}
	if job.Operation != protocol.Release {
		if _, err := os.Stat(filepath.Join(site.Path, "bin/p202-install")); err != nil {
			return Failed(false, "there is no Prosper202 with an installer at %s; run a release job first", job.Site)
		}
	}
	if job.NeedsRelease() {
		file, done, err := h.keepRelease(zip, job)
		if err != nil {
			return Failed(true, "%v", err)
		}
		defer done()
		if job.Operation == protocol.Release {
			return runner.release(ctx, job, file)
		}
		return runner.installer(ctx, nil, "upgrade", "--zip="+file, "--sha256="+job.SHA256, "--backup-taken")
	}
	switch job.Operation {
	case protocol.Preflight:
		return runner.installer(ctx, nil, "preflight")
	case protocol.Database:
		return runner.database(ctx, filepath.Join(h.Paths.Boundary, "db"), job.Site)
	case protocol.Cron:
		return runner.installer(ctx, nil, "cron")
	case protocol.Verify:
		return runner.installer(ctx, nil, "verify", "--cron-wait=0")
	}
	return Failed(false, "refused: no such operation")
}

// keepRelease puts the job's zip where the site's user reads it, until done.
func (h Helper) keepRelease(zip io.Reader, job protocol.Job) (file string, done func(), err error) {
	work, err := h.workDirectory()
	if err != nil {
		return "", nil, err
	}
	done = func() {
		if err := os.RemoveAll(work); err != nil {
			fmt.Fprintln(os.Stderr, "p202-agent helper:", err)
		}
	}
	file = filepath.Join(work, "release.zip")
	if err := saveRelease(zip, file, job.SHA256); err != nil {
		done()
		return "", nil, err
	}
	return file, done, nil
}

func (h Helper) workDirectory() (string, error) {
	base := filepath.Join(h.Paths.Boundary, "work")
	if err := os.MkdirAll(base, 0o755); err != nil {
		return "", err
	}
	work, err := os.MkdirTemp(base, "job-")
	if err != nil {
		return "", err
	}
	// The site's user reads the zip here and cannot change it.
	return work, os.Chmod(work, 0o755)
}

// saveRelease keeps the zip only if it is the one the job names.
func saveRelease(from io.Reader, to, want string) (err error) {
	f, err := os.OpenFile(to, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o644)
	if err != nil {
		return err
	}
	defer func() { err = errors.Join(err, f.Close()) }()
	sum := sha256.New()
	size, err := io.Copy(io.MultiWriter(f, sum), io.LimitReader(from, MaxRelease+1))
	if err != nil {
		return fmt.Errorf("the release could not be kept: %w", err)
	}
	if size > MaxRelease {
		return errors.New("the release is larger than a release is")
	}
	if hex.EncodeToString(sum.Sum(nil)) != want {
		return errors.New("the release is not the one the job names: its SHA-256 differs; nothing was installed")
	}
	return nil
}

// seenJobs remembers a job's id until the job could not be accepted anyway.
type seenJobs struct{ directory string }

func (s seenJobs) take(job protocol.Job, now time.Time) (err error) {
	if err := os.MkdirAll(s.directory, 0o700); err != nil {
		return err
	}
	if err := s.forget(now); err != nil {
		return err
	}
	// The id is [A-Za-z0-9_-] only, so it names a file here and nowhere else.
	f, err := os.OpenFile(filepath.Join(s.directory, job.ID), os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if errors.Is(err, os.ErrExist) {
		return errors.New("this job was given before")
	}
	if err != nil {
		return err
	}
	_, err = f.WriteString(strconv.FormatInt(job.Expires.Unix(), 10))
	return errors.Join(err, f.Sync(), f.Close())
}

func (s seenJobs) forget(now time.Time) error {
	entries, err := os.ReadDir(s.directory)
	if err != nil {
		return err
	}
	for _, entry := range entries {
		path := filepath.Join(s.directory, entry.Name())
		data, err := os.ReadFile(path)
		if err != nil {
			return err
		}
		expires, err := strconv.ParseInt(string(data), 10, 64)
		if err != nil || now.Unix() < expires+int64(2*protocol.Skew/time.Second) {
			continue // one cut short by a crash is kept
		}
		if err := os.Remove(path); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	return nil
}

func entryOf(event string, job protocol.Job) audit.Entry {
	return audit.Entry{Event: event, Job: job.ID, Operation: string(job.Operation), Site: job.Site, Version: job.Version}
}

func clip(s string) string {
	s = strings.ToValidUTF8(strings.TrimSpace(s), "?")
	if r := []rune(s); len(r) > 500 {
		return string(r[:500])
	}
	return s
}
