package main

import (
	"bytes"
	"context"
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
	return g.refused(g.deliver(ctx))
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
	if !protocol.IsID(leased.JobID) || !protocol.IsID(leased.LeaseID) {
		return errors.New("the control plane handed out a job with no usable id")
	}
	job, err := protocol.OpenJob(leased.Envelope, g.trust.Server, g.trust.Host, g.trust.Keys, time.Now())
	if err == nil && (job.ID != leased.JobID || job.LeaseID != leased.LeaseID) {
		err = errors.New("its envelope is another job's")
	}
	if err != nil {
		if logErr := g.log.Append(audit.Entry{Event: "refused", Job: leased.JobID, Detail: err.Error()}); logErr != nil {
			return logErr
		}
		return g.keep(leased, helper.Failed(false, "refused: %v", err))
	}
	entry := audit.Entry{Event: "started", Job: job.ID, Operation: string(job.Operation), Site: job.Site, Version: job.Version}
	if err := g.log.Append(entry); err != nil {
		return err
	}
	outcome := g.do(ctx, job, leased.Envelope)
	entry.Event, entry.Detail = outcome.Status, outcome.Error
	return errors.Join(g.keep(leased, outcome), g.log.Append(entry))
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
		return helper.Failed(false, "the helper gave no answer, so what was done is not known; run a verify job (%v)", runErr)
	}
	return outcome
}

type result struct {
	Job     string `json:"job_id"`
	LeaseID string `json:"lease_id"`
	helper.Outcome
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
		if err := json.Unmarshal(data, &kept); err != nil || !protocol.IsID(kept.Job) {
			return fmt.Errorf("%s is not a result", file)
		}
		err = g.client.Report(ctx, kept.Job, map[string]any{
			"lease_id": kept.LeaseID, "status": kept.Status, "evidence": kept.Evidence,
			"error": kept.Error, "retryable": kept.Retryable,
		})
		var refusal *host.Refusal
		if errors.As(err, &refusal) && refusal.Status >= 400 && refusal.Status < 500 &&
			refusal.Status != http.StatusUnauthorized && refusal.Status != http.StatusTooManyRequests {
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
