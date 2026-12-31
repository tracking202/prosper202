package main

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"

	"p202-agent/internal/audit"
	"p202-agent/internal/helper"
	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

const (
	leastPoll = 10
	mostPoll  = 3600
)

// errRevoked ends the agent: the control plane no longer knows this host.
var errRevoked = errors.New("the control plane has revoked this host")

type agent struct {
	paths  host.Paths
	trust  host.Trust
	client host.Client
	log    audit.Log
}

func (a *app) agent() (*agent, error) {
	trust, err := a.paths.LoadTrust()
	if err != nil {
		return nil, err
	}
	machine, err := host.Machine(a.root)
	if err != nil {
		return nil, err
	}
	if machine != trust.Machine {
		return nil, errors.New("this is not the machine that was paired: a copied disk is paired again, as a host of its own")
	}
	key, err := a.paths.LoadKey(host.CurrentKey)
	if err != nil {
		return nil, fmt.Errorf("this host's key: %w", err)
	}
	return &agent{
		paths: a.paths,
		trust: trust,
		client: host.Client{
			Server: trust.Server, Host: trust.Host, Key: key, Now: time.Now, HTTP: host.NewHTTP(),
		},
		log: audit.Log{Path: filepath.Join(a.paths.State, "audit.log")},
	}, nil
}

// loop asks for work until it is stopped. A failure to reach the control
// plane is waited out: the site does not need it.
func (a *app) loop(ctx context.Context, once bool) error {
	for {
		// Read again each time: the key may have been rotated, or the host revoked.
		g, err := a.agent()
		if err != nil {
			return err
		}
		err = g.turn(ctx)
		if once || errors.Is(err, errRevoked) {
			return err
		}
		poll := time.Duration(min(max(g.trust.Poll, leastPoll), mostPoll)) * time.Second
		if err != nil {
			fmt.Fprintln(os.Stderr, "p202-agent:", err)
		}
		select {
		case <-ctx.Done():
			return nil
		case <-time.After(poll + rand.N(poll/4)):
		}
	}
}

func (g *agent) turn(ctx context.Context) error {
	disabled, err := g.paths.Disabled()
	if err != nil || disabled {
		return err
	}
	if err := g.deliver(ctx); err != nil {
		return g.refused(err)
	}
	jobs, err := g.client.Lease(ctx, version)
	if err != nil {
		return g.refused(err)
	}
	for _, leased := range jobs {
		if err := g.handle(ctx, leased); err != nil {
			return err
		}
	}
	if err := g.deliver(ctx); err != nil {
		return g.refused(err)
	}
	return g.refused(g.hourly(ctx))
}

func (g *agent) refused(err error) error {
	var refusal *host.Refusal
	if errors.As(err, &refusal) && refusal.Code == "host_revoked" {
		return errors.Join(errRevoked, g.log.Append(audit.Entry{Event: "revoked by the control plane"}))
	}
	return err
}

// handle does one job and keeps its result until it is delivered.
func (g *agent) handle(ctx context.Context, leased host.Leased) error {
	if !protocol.IsJobID(leased.JobID) || !protocol.IsLeaseID(leased.LeaseID) {
		return errors.New("the control plane handed out a job with no usable id")
	}
	job, err := protocol.OpenJob(leased.Envelope, g.trust.Server, g.trust.Host, g.trust.Key, time.Now())
	if err == nil && (job.ID != leased.JobID || job.LeaseID != leased.LeaseID) {
		err = errors.New("its envelope is another job's")
	}
	if err != nil {
		if logErr := g.log.Append(audit.Entry{Event: "refused", Job: leased.JobID, Detail: err.Error()}); logErr != nil {
			return logErr
		}
		return g.keep(leased, helper.Failed(false, "refused: %v", err))
	}
	entry := audit.Entry{Event: "started", Job: job.ID, Operation: string(job.Operation), Deployment: job.Deployment, Version: job.Version}
	if err := g.log.Append(entry); err != nil {
		return err
	}
	outcome := g.do(ctx, job, leased.Envelope)
	entry.Event, entry.Detail = outcome.Status, outcome.Error
	err = errors.Join(g.keep(leased, outcome), g.log.Append(entry))
	if outcome.Status == "succeeded" && (job.Operation == protocol.Verify || job.Operation == protocol.Resume) {
		// It has a licence now, or a new one.
		err = errors.Join(err, removeIfThere(g.mark()))
	}
	return err
}

func (g *agent) do(ctx context.Context, job protocol.Job, envelope string) helper.Outcome {
	input := io.Reader(strings.NewReader(envelope + "\n"))
	if job.NeedsRelease() {
		zip, err := host.Release(ctx, &http.Client{Timeout: 30 * time.Minute}, g.trust.Releases, job.Version)
		if err != nil {
			return helper.Failed(true, "%v", err)
		}
		defer func() { _ = zip.Close() }()
		input = io.MultiReader(input, zip)
	}
	return g.helper(ctx, input)
}

// helper starts the privileged side: this same binary, by the one sudo rule
// there is, or directly when this process may do its part (a test).
func (g *agent) helper(ctx context.Context, input io.Reader) helper.Outcome {
	self, err := os.Executable()
	if err != nil {
		return helper.Failed(true, "%v", err)
	}
	mine, err := g.paths.HelperIsMine()
	if err != nil {
		return helper.Failed(true, "%v", err)
	}
	command := []string{"/usr/bin/sudo", "-n", self, "helper"}
	if mine {
		command = []string{self, "helper"}
	}
	// Not tied to ctx: a job that has begun is let finish when the agent is stopped.
	cmd := exec.CommandContext(context.WithoutCancel(ctx), command[0], command[1:]...)
	cmd.Stdin = input
	cmd.Stderr = os.Stderr
	var out bytes.Buffer
	cmd.Stdout = &out
	runErr := cmd.Run()
	var outcome helper.Outcome
	if err := json.Unmarshal(out.Bytes(), &outcome); err != nil || (outcome.Status != "succeeded" && outcome.Status != "failed") {
		return helper.Failed(true, "the helper gave no answer, so what was done is not known: %v", runErr)
	}
	return outcome
}

type result struct {
	Job     string `json:"job_id"`
	LeaseID string `json:"lease_id"`
	helper.Outcome
}

// body is a result as the control plane takes it: nothing that does not
// belong to its status.
func (r result) body() map[string]any {
	body := map[string]any{"lease_id": r.LeaseID, "status": r.Status}
	switch {
	case r.Status != "succeeded":
		body["error"], body["retryable"] = r.Error, r.Retryable
	case r.Evidence != nil:
		body["evidence"] = r.Evidence
	}
	return body
}

func (g *agent) outbox() string { return filepath.Join(g.paths.State, "outbox") }

func (g *agent) keep(leased host.Leased, outcome helper.Outcome) error {
	data, err := json.Marshal(result{Job: leased.JobID, LeaseID: leased.LeaseID, Outcome: outcome})
	if err != nil {
		return err
	}
	if err := os.MkdirAll(g.outbox(), 0o700); err != nil {
		return err
	}
	return host.WriteFile(filepath.Join(g.outbox(), leased.JobID+".json"), data, 0o600)
}

func (g *agent) deliver(ctx context.Context) error {
	files, err := filepath.Glob(filepath.Join(g.outbox(), "*.json"))
	if err != nil {
		return err
	}
	for _, file := range files {
		data, err := os.ReadFile(file)
		if err != nil {
			return err
		}
		var kept result
		if err := json.Unmarshal(data, &kept); err != nil || !protocol.IsJobID(kept.Job) {
			return fmt.Errorf("%s is not a result", file)
		}
		err = g.client.Report(ctx, kept.Job, kept.body())
		var refusal *host.Refusal
		if errors.As(err, &refusal) && !refusal.Passing() {
			// It will not take this result, now or later; the log has it.
			err = g.log.Append(audit.Entry{Event: "result not accepted", Job: kept.Job, Detail: refusal.Error()})
		}
		if err != nil {
			return err
		}
		if err := os.Remove(file); err != nil {
			return err
		}
	}
	return nil
}

func (g *agent) mark() string { return filepath.Join(g.paths.State, "hourly") }

// hourly has the data of ended installs deleted when it is due, and hands each
// install the licence it does not have yet. One that cannot take a licence,
// having no owner, is offered it again.
func (g *agent) hourly(ctx context.Context) error {
	if info, err := os.Stat(g.mark()); err == nil && time.Since(info.ModTime()).Abs() < time.Hour {
		return nil
	} else if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	if err := host.WriteFile(g.mark(), nil, 0o600); err != nil {
		return err
	}
	var all error
	if deleted := g.helper(ctx, strings.NewReader(helper.WordDue+"\n")); deleted.Status != "succeeded" {
		all = errors.New(deleted.Error)
	}
	return errors.Join(all, g.licences(ctx))
}

func (g *agent) licences(ctx context.Context) error {
	licences, err := g.client.Licences(ctx)
	if err != nil {
		return err
	}
	given := filepath.Join(g.paths.State, "licences")
	if err := os.MkdirAll(given, 0o700); err != nil {
		return err
	}
	entries, err := os.ReadDir(given)
	if err != nil {
		return err
	}
	for _, entry := range entries {
		if _, ok := licences[entry.Name()]; !ok {
			if err := os.Remove(filepath.Join(given, entry.Name())); err != nil {
				return err
			}
		}
	}
	var bundle protocol.Bundle
	var all error
	for deployment, token := range licences {
		file, digest := filepath.Join(given, deployment), digestOf(token)
		last, err := os.ReadFile(file)
		if err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
		if string(last) == digest {
			continue
		}
		if bundle.KeyDocument == "" {
			documents, published, err := g.client.LicenceDocuments(ctx)
			if err != nil || !published {
				return errors.Join(all, err)
			}
			bundle = documents
		}
		bundle.Licence = token
		data, err := json.Marshal(bundle)
		if err != nil {
			return err
		}
		outcome := g.helper(ctx, io.MultiReader(strings.NewReader(helper.WordLicence+"\n"), bytes.NewReader(data)))
		if outcome.Status != "succeeded" {
			all = errors.Join(all, fmt.Errorf("the licence of %s: %s", deployment, outcome.Error))
		} else if outcome.Evidence["taken"] == true {
			all = errors.Join(all, host.WriteFile(file, []byte(digest), 0o600))
		}
	}
	return all
}

func digestOf(text string) string {
	sum := sha256.Sum256([]byte(text))
	return hex.EncodeToString(sum[:])
}

func removeIfThere(path string) error {
	if err := os.Remove(path); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}
