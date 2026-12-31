package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"
	"unicode/utf16"

	"p202-agent/internal/host"
	"p202-agent/internal/protocol"
)

// An account may open its page as often as it likes; this many of its requests
// a minute leave this server.
const panelMost = 20

// panelRequest is one of a page in cPanel, which names the account it signed
// in, or of the page in WHM, which names none and only reads.
type panelRequest struct{ account, action, domain, folder, deployment string }

type panelProblem struct {
	Code    string `json:"code"`
	Message string `json:"message"`
}

func (p *panelProblem) Error() string { return p.Message }

var (
	errNotSetUp = &panelProblem{"not_set_up", "Prosper202 is not set up on this server yet, or is switched off. Your host can say more."}
	errAway     = &panelProblem{"unavailable", "Prosper202 cannot be reached from this server right now. Try again in a few minutes."}
	errTooOften = &panelProblem{"too_often", "That was asked too often. Wait a minute, then try again."}
)

// panel answers in JSON, a refusal included, with words for whoever is at the
// page. What only the server's operator can use goes to stderr.
func (a *app) panel(ask panelRequest) error {
	if err := ask.check(); err != nil {
		return usageError{err}
	}
	if err := a.asRoot(); err != nil && !errors.Is(err, host.ErrNotPaired) {
		return err
	}
	ctx, stop := context.WithTimeout(context.Background(), 40*time.Second)
	defer stop()
	answer, err := a.askPanel(ctx, ask)
	if err != nil {
		var problem *panelProblem
		if !errors.As(err, &problem) {
			problem = errAway
			fmt.Fprintln(os.Stderr, "p202-agent panel:", err)
		}
		answer = map[string]any{"error": problem}
	}
	return writeASCII(a.out, answer)
}

func (r panelRequest) check() error {
	switch {
	case r.account == "" && r != panelRequest{}:
		return errors.New("only an account asks for something: name it with --account")
	case r.account != "" && !protocol.IsAccount(r.account):
		return errors.New("--account is not a cPanel account's name")
	case r.domain != "" && !protocol.IsDomain(r.domain):
		return errors.New("--domain is not a domain name in lower case")
	case r.folder != "" && !protocol.IsFolder(r.folder):
		return errors.New("--folder may hold only small letters, digits and dashes")
	case r.deployment != "" && !protocol.IsDeploymentID(r.deployment):
		return errors.New("--deployment is not an install's id")
	}
	switch r.action {
	case "install":
		if r.domain == "" || r.deployment != "" {
			return errors.New("--action=install takes --domain, and --folder if it is not p202")
		}
	case "retry", "link":
		if r.deployment == "" || r.domain != "" || r.folder != "" {
			return errors.New("--action=" + r.action + " takes --deployment alone")
		}
	case "":
		if r.domain != "" || r.folder != "" || r.deployment != "" {
			return errors.New("--domain, --folder and --deployment go with --action")
		}
	default:
		return fmt.Errorf("--action=%s is not one: install, retry or link", r.action)
	}
	return nil
}

func (a *app) askPanel(ctx context.Context, ask panelRequest) (any, error) {
	g, err := a.agent()
	if errors.Is(err, host.ErrNotPaired) {
		return nil, errNotSetUp
	}
	if err != nil {
		return nil, err
	}
	if g.trust.WHM == nil {
		return nil, errNotSetUp
	}
	if disabled, err := a.paths.Disabled(); err != nil || disabled {
		return nil, errors.Join(err, errNotSetUp)
	}
	if ask.account != "" {
		if err := a.allow(ask.account, time.Now()); err != nil {
			return nil, err
		}
	}
	if ask.action == "" {
		found, err := g.client.Panel(ctx, ask.account)
		return found, forThePage(err)
	}
	request := map[string]string{"cpanel_username": ask.account, "action": ask.action}
	for name, value := range map[string]string{"tracking_domain": ask.domain, "folder": ask.folder, "deployment_id": ask.deployment} {
		if value != "" {
			request[name] = value
		}
	}
	asked, err := g.client.PanelAsk(ctx, request)
	return asked, forThePage(err)
}

// forThePage keeps the control plane's words where they are about the request.
func forThePage(err error) error {
	var refusal *host.Refusal
	if !errors.As(err, &refusal) || refusal.Text == "" {
		return err
	}
	if refusal.Code == "host_revoked" {
		return errNotSetUp
	}
	switch refusal.Status {
	case http.StatusForbidden, http.StatusNotFound, http.StatusConflict, http.StatusUnprocessableEntity:
		text := strings.ToUpper(refusal.Text[:1]) + refusal.Text[1:]
		return &panelProblem{refusal.Code, strings.TrimSuffix(text, ".") + "."}
	case http.StatusTooManyRequests:
		return errTooOften
	}
	return err
}

// allow counts an account's requests of this minute, and refuses those
// over panelMost.
func (a *app) allow(account string, now time.Time) (err error) {
	directory := filepath.Join(a.paths.Boundary, "panel")
	if err := os.MkdirAll(directory, 0o700); err != nil {
		return err
	}
	f, err := os.OpenFile(filepath.Join(directory, account), os.O_RDWR|os.O_CREATE|syscall.O_NOFOLLOW, 0o600)
	if err != nil {
		return err
	}
	defer func() { err = errors.Join(err, f.Close()) }()
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		return err
	}
	var minute, count int64
	// An empty or damaged file counts as none asked, and is written anew.
	if _, err := fmt.Fscanf(f, "%d %d", &minute, &count); err != nil || minute != now.Unix()/60 {
		minute, count = now.Unix()/60, 0
	}
	if count >= panelMost {
		return errTooOften
	}
	if _, err := f.WriteAt(fmt.Appendf(nil, "%d %4d\n", minute, count+1), 0); err != nil {
		return err
	}
	return nil
}

// writeASCII escapes the rest, which cPanel's Perl would encode again.
func writeASCII(out io.Writer, value any) error {
	data, err := json.Marshal(value)
	if err != nil {
		return err
	}
	var text strings.Builder
	for _, r := range string(data) {
		if r < 0x80 {
			text.WriteRune(r)
			continue
		}
		for _, unit := range utf16.Encode([]rune{r}) {
			fmt.Fprintf(&text, "\\u%04x", unit)
		}
	}
	_, err = fmt.Fprintln(out, text.String())
	return err
}
