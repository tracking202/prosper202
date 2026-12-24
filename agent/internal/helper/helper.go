// Package helper is the privileged side of the agent. It runs as root, once
// for each job, and is given one thing: the job as the control plane signed
// it, followed by the release's zip when the job names one. It checks the job
// again from root's own files, so what the unprivileged agent says, or an
// attacker who has become the agent, adds nothing to what was signed.
//
// Two fixed words may come in a job's place: "due", to delete what ended jobs
// said to keep until now, and "licence", followed by one the control plane
// signed. Neither takes anything from its caller that is not checked here.
//
// Every program it starts is named here with its arguments; there is no shell.
// The site's own PHP runs as the site's user only, because that user can
// change it.
package helper

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"
	"unicode"

	"p202-agent/internal/audit"
	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

const (
	maxEnvelope = 16 * 1024
	jobTime     = 40 * time.Minute

	// WordDue and WordLicence stand in a job's place.
	WordDue     = "due"
	WordLicence = "licence"
)

// Outcome is what the control plane is told. A success has no error, and a
// failure no evidence.
type Outcome struct {
	Status    string         `json:"status"` // succeeded or failed
	Evidence  map[string]any `json:"evidence,omitempty"`
	Error     string         `json:"error,omitempty"`
	Retryable bool           `json:"retryable,omitempty"`

	did string // for root's audit log
}

// Failed is an outcome nothing was gained by.
func Failed(retryable bool, format string, args ...any) Outcome {
	return Outcome{Status: "failed", Error: clip(fmt.Sprintf(format, args...)), Retryable: retryable}
}

func done(evidence map[string]any, format string, args ...any) Outcome {
	return Outcome{Status: "succeeded", Evidence: evidence, did: fmt.Sprintf(format, args...)}
}

// Helper does one job.
type Helper struct {
	Paths host.Paths
	Root  string
	Now   func() time.Time
}

func (h Helper) log() audit.Log { return audit.Log{Path: filepath.Join(h.Paths.Boundary, "audit.log")} }

// Run reads the envelope's line, or a word's, and what goes with it from in.
func (h Helper) Run(ctx context.Context, in io.Reader) Outcome {
	refuse := func(job protocol.Job, err error) Outcome {
		entry := entryOf("refused", job)
		entry.Detail = clip(err.Error())
		if logErr := h.log().Append(entry); logErr != nil {
			err = errors.Join(err, logErr)
		}
		return Failed(false, "refused: %v", err)
	}
	if err := os.MkdirAll(h.Paths.Boundary, 0o755); err != nil {
		return Failed(true, "the helper's directory: %v", err)
	}
	// One at a time: two jobs at once could both find a site or a domain free.
	lock, err := os.OpenFile(filepath.Join(h.Paths.Boundary, ".lock"), os.O_RDWR|os.O_CREATE, 0o600)
	if err != nil {
		return Failed(true, "%v", err)
	}
	defer func() { _ = lock.Close() }()
	if err := syscall.Flock(int(lock.Fd()), syscall.LOCK_EX); err != nil {
		return Failed(true, "%v", err)
	}
	ctx, cancel := context.WithTimeout(ctx, jobTime)
	defer cancel()

	reader := bufio.NewReaderSize(in, maxEnvelope)
	raw, err := reader.ReadSlice('\n')
	if err != nil {
		return refuse(protocol.Job{}, errors.New("no job was given, or one too long"))
	}
	line := strings.TrimSuffix(string(raw), "\n")
	trust, err := h.trust()
	if err != nil {
		return refuse(protocol.Job{}, err)
	}
	switch line {
	case WordDue:
		return h.due(ctx, trust)
	case WordLicence:
		return h.licence(ctx, trust, reader)
	}
	job, err := protocol.OpenJob(line, trust.Server, trust.Host, trust.Key, h.Now())
	if err != nil {
		return refuse(protocol.Job{}, err)
	}
	seen := seenJobs{filepath.Join(h.Paths.Boundary, "seen")}
	if err := seen.take(job, h.Now()); err != nil {
		return refuse(job, err)
	}
	// Written before anything is done: a job that cannot be recorded does not run.
	if err := h.log().Append(entryOf("started", job)); err != nil {
		return Failed(true, "%v", err)
	}
	outcome := h.do(ctx, trust, job, reader)
	entry := entryOf(outcome.Status, job)
	entry.Detail = strings.TrimSpace(outcome.did + " " + outcome.Error)
	h.record(entry)
	return outcome
}

// record is for what stands, whether or not it can be written down.
func (h Helper) record(entry audit.Entry) {
	if err := h.log().Append(entry); err != nil {
		fmt.Fprintln(os.Stderr, "p202-agent helper:", err)
	}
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

func (h Helper) do(ctx context.Context, trust host.Trust, job protocol.Job, zip io.Reader) Outcome {
	made, found, err := h.install(trust, job.Deployment)
	if err != nil {
		return Failed(false, "%v", err)
	}
	switch {
	case job.Operation == protocol.Provision:
		return h.provision(ctx, trust, job, made, found, zip)
	case job.Operation == protocol.Terminate:
		if !found {
			return done(nil, "there was nothing of it here")
		}
		return h.terminate(ctx, trust, job, made)
	case !found:
		return Failed(false, "this host has no install of that deployment")
	case made.Ended != 0:
		return Failed(false, "the install was ended on this host")
	case !made.Finished:
		return Failed(false, "the install was not finished on this host; have it made again")
	}
	if err := h.stillThere(ctx, trust, made); err != nil && (!errors.Is(err, errSuspended) || job.Operation != protocol.Suspend) {
		return Failed(errors.Is(err, errNoAnswer), "%v", err)
	}
	r, err := newRunner(trust, made.Site)
	if err != nil {
		return Failed(false, "%v", err)
	}
	switch job.Operation {
	case protocol.Suspend:
		return h.suspend(ctx, r, job, made)
	case protocol.Resume:
		return h.resume(ctx, r, job.Deployment, made)
	}
	if made.Locked != nil || made.Paused {
		return Failed(false, "the install is suspended; resume it first")
	}
	switch job.Operation {
	case protocol.Verify:
		return verify(ctx, r, job, made)
	case protocol.Invite:
		return invite(ctx, r, made)
	case protocol.Upgrade:
		return h.upgrade(ctx, r, job, made, zip)
	}
	return Failed(false, "refused: no such operation")
}

// seenJobs remembers the last attempt of a job that was taken, until none of
// it could be accepted anyway. The control plane hands a job whose lease ran
// out to the same host again, with the next number.
type seenJobs struct{ directory string }

func (s seenJobs) take(job protocol.Job, now time.Time) error {
	if err := os.MkdirAll(s.directory, 0o700); err != nil {
		return err
	}
	if err := s.forget(now); err != nil {
		return err
	}
	path := filepath.Join(s.directory, job.ID) // job_ and hex only
	last, _, err := s.read(path)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	if err == nil && job.Attempt <= last {
		return errors.New("this job was given before")
	}
	return host.WriteFile(path, fmt.Appendf(nil, "%d %d", job.Attempt, job.Expires.Unix()), 0o600)
}

func (s seenJobs) read(path string) (attempt, expires int64, err error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return 0, 0, err
	}
	first, second, _ := strings.Cut(string(data), " ")
	attempt, err = strconv.ParseInt(first, 10, 64)
	expires, otherErr := strconv.ParseInt(second, 10, 64)
	if err := errors.Join(err, otherErr); err != nil {
		return 0, 0, fmt.Errorf("%s does not hold what was seen of a job: %w", path, err)
	}
	return attempt, expires, nil
}

func (s seenJobs) forget(now time.Time) error {
	entries, err := os.ReadDir(s.directory)
	if err != nil {
		return err
	}
	for _, entry := range entries {
		if !protocol.IsJobID(entry.Name()) {
			continue // one that was being written when the machine stopped
		}
		path := filepath.Join(s.directory, entry.Name())
		_, expires, err := s.read(path)
		if err != nil {
			return err
		}
		if now.Unix() < expires+int64(2*protocol.Skew/time.Second) {
			continue
		}
		if err := os.Remove(path); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	return nil
}

func entryOf(event string, job protocol.Job) audit.Entry {
	return audit.Entry{Event: event, Job: job.ID, Operation: string(job.Operation), Deployment: job.Deployment, Version: job.Version}
}

// clip makes text the control plane takes: one line, of 500 UTF-16 units.
func clip(s string) string {
	units := 0
	var kept strings.Builder
	for _, r := range strings.ToValidUTF8(s, "?") {
		if unicode.IsControl(r) || r == '\u2028' || r == '\u2029' {
			r = ' '
		}
		if units++; r > 0xffff {
			units++
		}
		if units > 500 {
			break
		}
		kept.WriteRune(r)
	}
	return strings.TrimFunc(kept.String(), func(r rune) bool { return unicode.IsSpace(r) || r == '\ufeff' })
}
