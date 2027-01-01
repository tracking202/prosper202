package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"strings"
	"sync"
	"time"
)

// Why an attempt has no answer to grade. The first two are the model's own
// doing within the limits it was given, and count as attempts that failed.
// The others say nothing about the help, and are left out of the figures.
const (
	outcomeTooLong  = "answer_too_long"
	outcomeTooMany  = "too_many_calls"
	outcomeRefusal  = "refusal"
	outcomeProvider = "provider_error"
	outcomeBudget   = "budget"
	outcomeDeadline = "run_time_limit"
	outcomeTimeout  = "attempt_time_limit"
	outcomeCrash    = "agent_crashed"
	outcomeNotRun   = "not_run"
)

func measuredFailure(outcome string) bool {
	return outcome == outcomeTooLong || outcome == outcomeTooMany
}

// Family is one provider's model. The families of a run share its Budget.
type Family struct {
	Name     string
	Model    string
	Prices   Prices
	Provider Provider
	Budget   *Budget
	Limits   Limits

	mu       sync.Mutex
	stopped  string // why no further call is made
	failures int    // attempts in a row the provider failed
	unpriced int    // calls answered without usage figures
}

// Limits bound one attempt.
type Limits struct {
	Calls      int
	Attempt    time.Duration
	RetryWaits []time.Duration
}

var defaultLimits = Limits{Calls: 20, Attempt: 4 * time.Minute, RetryWaits: []time.Duration{2 * time.Second, 10 * time.Second, 30 * time.Second}}

func (f *Family) stop(why string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.stopped == "" {
		f.stopped = why
	}
}

// Stopped is why the family makes no further call, or "".
func (f *Family) Stopped() string {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.stopped
}

func (f *Family) providerAnswered(ok bool) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if ok {
		f.failures = 0
		return
	}
	f.failures++
	if f.failures >= 3 && f.stopped == "" {
		f.stopped = "the provider failed three attempts in a row"
	}
}

func (f *Family) usageMissing() {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.unpriced++
}

// Action is what the agent does next: run Calls, or print Text and end, or
// fail with Outcome.
type Action struct {
	Session string     `json:"session"`
	Calls   []ToolCall `json:"calls,omitempty"`
	Text    string     `json:"text,omitempty"`
	Outcome string     `json:"outcome,omitempty"`
	Why     string     `json:"why,omitempty"`
}

// Broker holds the key and the conversations, and answers the agent
// processes, which have neither. One broker serves one cell of the run.
type Broker struct {
	family *Family
	system string
	ctx    context.Context // ends with the run

	mu       sync.Mutex
	sessions map[string]*session
	next     int
	usage    Usage
	cost     float64
	bad      int // tool calls that could not be run
}

type session struct {
	conv     Conversation
	deadline time.Time
	calls    int
	told     bool // that it is out of calls
	known    int64
	pending  int64 // bytes sent since known was counted
}

func newBroker(ctx context.Context, f *Family, system string) *Broker {
	return &Broker{family: f, system: system, ctx: ctx, sessions: map[string]*session{}}
}

// overheadTokens is what a request holds besides the text sent: the tool, and
// what the provider adds for tool use.
const overheadTokens = 2000

func (b *Broker) start(prompt string) Action {
	b.mu.Lock()
	b.next++
	id := fmt.Sprint(b.next)
	s := &session{
		conv:     b.family.Provider.Start(b.system, prompt),
		deadline: time.Now().Add(b.family.Limits.Attempt),
		known:    overheadTokens,
		pending:  int64(len(b.system) + len(prompt)),
	}
	b.sessions[id] = s
	b.mu.Unlock()
	return b.step(id, s, nil)
}

func (b *Broker) resume(id string, results []ToolResult) Action {
	b.mu.Lock()
	s := b.sessions[id]
	b.mu.Unlock()
	if s == nil {
		return Action{Outcome: outcomeCrash, Why: "no such session"}
	}
	for _, r := range results {
		s.pending += int64(len(r.Output))
	}
	return b.step(id, s, results)
}

func (b *Broker) step(id string, s *session, results []ToolResult) Action {
	ctx, cancel := context.WithDeadline(b.ctx, s.deadline)
	defer cancel()
	reply, end := b.ask(ctx, s, results)
	if end != nil {
		return *end
	}
	switch reply.Stop {
	case StopDone:
		return Action{Session: id, Text: reply.Text}
	case StopLength:
		return Action{Outcome: outcomeTooLong, Why: fmt.Sprintf("the reply was longer than %d tokens", maxOutputTokens)}
	case StopRefusal:
		return Action{Outcome: outcomeRefusal, Why: "the model declined the request"}
	case StopTools:
		if len(reply.Calls) > 0 {
			break
		}
		fallthrough
	default:
		return Action{Outcome: outcomeProvider, Why: fmt.Sprintf("the reply ended with %q, which this cannot act on", machineCode(reply.Reason))}
	}

	b.mu.Lock()
	defer b.mu.Unlock()
	if s.told {
		return Action{Outcome: outcomeTooMany, Why: fmt.Sprintf("it kept calling after %d calls", b.family.Limits.Calls)}
	}
	for i := range reply.Calls {
		c := &reply.Calls[i]
		s.calls++
		switch {
		case s.calls > b.family.Limits.Calls:
			s.told = true
			c.Args, c.Problem = nil, "you have no p202 calls left; answer now with what you know"
		case c.Problem != "":
			b.bad++
		}
	}
	return Action{Session: id, Calls: reply.Calls}
}

// ask sends the request until it is answered. Every try is held to the cap.
func (b *Broker) ask(ctx context.Context, s *session, results []ToolResult) (Reply, *Action) {
	f := b.family
	for try := 0; ; try++ {
		if why := f.Stopped(); why != "" {
			return Reply{}, &Action{Outcome: outcomeNotRun, Why: why}
		}
		if ctx.Err() != nil {
			return Reply{}, b.outOfTime()
		}
		// Two bytes to a token is more tokens than text or JSON makes.
		worst := f.Prices.worst(s.known+s.pending/2, maxOutputTokens)
		if !f.Budget.reserve(worst) {
			f.stop("the budget is spent")
			return Reply{}, &Action{Outcome: outcomeBudget, Why: "the next call could pass the budget"}
		}
		reply, err := s.conv.Next(ctx, results)
		if err == nil {
			f.providerAnswered(true)
			if reply.Usage == nil {
				// The most it can have cost, so the cap still holds.
				f.Budget.settle(worst, worst)
				f.usageMissing()
				b.record(Usage{}, worst)
			} else {
				cost := f.Prices.cost(*reply.Usage)
				f.Budget.settle(worst, cost)
				b.record(*reply.Usage, cost)
				s.known, s.pending = reply.Usage.Prompt()+reply.Usage.Output, 0
			}
			return reply, nil
		}

		var refused *APIError
		if !errors.As(err, &refused) {
			f.Budget.settle(worst, 0)
			f.stop(err.Error())
			return Reply{}, &Action{Outcome: outcomeProvider, Why: err.Error()}
		}
		if refused.MayBill {
			f.Budget.settle(worst, worst)
			f.usageMissing()
			b.record(Usage{}, worst)
		} else {
			f.Budget.settle(worst, 0)
		}
		if ctx.Err() != nil {
			return Reply{}, b.outOfTime()
		}
		if !refused.Retry() {
			f.stop("the provider refused the request: " + refused.Error())
			return Reply{}, &Action{Outcome: outcomeProvider, Why: refused.Error()}
		}
		if try >= len(f.Limits.RetryWaits) {
			f.providerAnswered(false)
			return Reply{}, &Action{Outcome: outcomeProvider, Why: fmt.Sprintf("%s, %d times", refused.Error(), try+1)}
		}
		select {
		case <-ctx.Done():
			return Reply{}, b.outOfTime()
		case <-time.After(max(f.Limits.RetryWaits[try], refused.RetryAfter)):
		}
	}
}

func (b *Broker) outOfTime() *Action {
	if b.ctx.Err() != nil {
		b.family.stop("the run's time limit was reached")
		return &Action{Outcome: outcomeDeadline, Why: "the run's time limit was reached"}
	}
	return &Action{Outcome: outcomeTimeout, Why: fmt.Sprintf("no answer within %s", b.family.Limits.Attempt)}
}

func (b *Broker) record(u Usage, cost float64) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.usage, b.cost = b.usage.add(u), b.cost+cost
}

// totals is what this cell used, and the tool calls it could not run.
func (b *Broker) totals() (Usage, float64, int) {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.usage, b.cost, b.bad
}

type startRequest struct {
	Prompt string `json:"prompt"`
}

type resumeRequest struct {
	Session string       `json:"session"`
	Results []ToolResult `json:"results"`
}

// serve answers agent processes on a unix socket until the returned function
// is called.
func (b *Broker) serve(socket string) (func(), error) {
	if len(socket) > 100 {
		return nil, fmt.Errorf("the socket path %s is too long for the system; set TMPDIR to a shorter directory", socket)
	}
	listener, err := net.Listen("unix", socket)
	if err != nil {
		return nil, fmt.Errorf("opening the agent socket: %w", err)
	}
	mux := http.NewServeMux()
	mux.HandleFunc("POST /start", func(w http.ResponseWriter, r *http.Request) {
		var in startRequest
		if decodeBody(w, r, &in) {
			writeAction(w, b.start(in.Prompt))
		}
	})
	mux.HandleFunc("POST /resume", func(w http.ResponseWriter, r *http.Request) {
		var in resumeRequest
		if decodeBody(w, r, &in) {
			writeAction(w, b.resume(in.Session, in.Results))
		}
	})
	server := &http.Server{Handler: mux, ReadHeaderTimeout: 10 * time.Second}
	done := make(chan struct{})
	go func() {
		defer close(done)
		if err := server.Serve(listener); !errors.Is(err, http.ErrServerClosed) {
			b.family.stop("the agent socket failed: " + err.Error())
		}
	}()
	return func() { _ = server.Close(); <-done }, nil // nothing is waiting for an answer by then
}

func decodeBody(w http.ResponseWriter, r *http.Request, into any) bool {
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 8<<20)).Decode(into); err != nil {
		http.Error(w, "unreadable request: "+strings.TrimSpace(err.Error()), http.StatusBadRequest)
		return false
	}
	return true
}

func writeAction(w http.ResponseWriter, a Action) {
	raw, err := json.Marshal(a)
	if err != nil {
		http.Error(w, "encoding the answer: "+err.Error(), http.StatusInternalServerError)
		return
	}
	w.Header().Set("Content-Type", "application/json")
	w.Write(raw)
}
