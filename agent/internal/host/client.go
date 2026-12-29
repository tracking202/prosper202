package host

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"time"

	"p202-agent/internal/protocol"
)

const maxAnswer = 1 << 20

// Refusal is an answer of the control plane that is not a success.
type Refusal struct {
	Status int
	Code   string
	Text   string
}

func (r *Refusal) Error() string {
	return fmt.Sprintf("the control plane answered %d %s: %s", r.Status, r.Code, r.Text)
}

// Passing says whether the same request may be taken later. A result whose
// deployment was changing is; one whose lease has ended, or whose job was
// cancelled, is not.
func (r *Refusal) Passing() bool {
	return r.Status < 400 || r.Status >= 500 || r.Status == http.StatusUnauthorized || r.Status == http.StatusTooManyRequests ||
		r.Status == http.StatusConflict && r.Code == "state_changed"
}

// Client makes the agent's requests. It only ever calls out.
type Client struct {
	Server string
	Host   string
	Key    ed25519.PrivateKey
	Now    func() time.Time
	HTTP   *http.Client
}

// NewHTTP does not follow a redirect: a signature is for one address.
func NewHTTP() *http.Client {
	return &http.Client{
		Timeout: time.Minute,
		CheckRedirect: func(*http.Request, []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}
}

func (c Client) call(ctx context.Context, method, path string, body, into any) error {
	var sent []byte
	if body != nil {
		var err error
		if sent, err = json.Marshal(body); err != nil {
			return err
		}
	}
	request, err := http.NewRequestWithContext(ctx, method, c.Server+path, bytes.NewReader(sent))
	if err != nil {
		return err
	}
	if body != nil {
		request.Header.Set("Content-Type", "application/json")
	}
	if c.Key != nil {
		if err := protocol.SignRequest(request, sent, c.Host, c.Key, c.Now()); err != nil {
			return err
		}
	}
	response, err := c.HTTP.Do(request)
	if err != nil {
		return err
	}
	defer func() { _ = response.Body.Close() }()
	answer, err := ReadLimited(response.Body, maxAnswer)
	if err != nil {
		return err
	}
	if response.StatusCode != http.StatusOK {
		refusal := &Refusal{Status: response.StatusCode}
		var said struct {
			Error struct {
				Code    string `json:"code"`
				Message string `json:"message"`
			} `json:"error"`
		}
		if json.Unmarshal(answer, &said) == nil {
			refusal.Code, refusal.Text = said.Error.Code, said.Error.Message
		}
		return refusal
	}
	if err := json.Unmarshal(answer, into); err != nil {
		return fmt.Errorf("the control plane's answer: %w", err)
	}
	return nil
}

// Enrolment is what pairing gives a host.
type Enrolment struct {
	Host string       `json:"host_id"`
	Key  protocol.Key `json:"signing_key"`
	Poll int          `json:"poll_seconds"`
}

// Enroll spends the pairing code. The request is signed with the new key, so
// a code is good only for a key its sender holds; the same key asking again
// gets the same answer.
func (c Client) Enroll(ctx context.Context, code, version string) (Enrolment, error) {
	var answer Enrolment
	err := c.call(ctx, http.MethodPost, "/agent/v1/enroll", map[string]string{
		"pairing_code": code, "public_key": PublicText(c.Key), "agent_version": version,
	}, &answer)
	if err != nil {
		return Enrolment{}, err
	}
	if !protocol.IsHostID(answer.Host) {
		return Enrolment{}, errors.New("the control plane gave this host no id")
	}
	_, err = answer.Key.Public()
	return answer, err
}

// Leased is a job as the queue hands it out; only the envelope says what it is.
type Leased struct {
	JobID    string `json:"job_id"`
	LeaseID  string `json:"lease_id"`
	Envelope string `json:"envelope"`
}

// Lease asks for one job.
func (c Client) Lease(ctx context.Context, version string) ([]Leased, error) {
	var answer struct {
		Jobs []Leased `json:"jobs"`
	}
	err := c.call(ctx, http.MethodPost, "/agent/v1/jobs/lease", map[string]any{"max": 1, "agent_version": version}, &answer)
	return answer.Jobs, err
}

// Report tells what came of a job.
func (c Client) Report(ctx context.Context, job string, result any) error {
	return c.call(ctx, http.MethodPost, "/agent/v1/jobs/"+job+"/result", result, &struct{}{})
}

// Licences are the newest of each install this host serves, by deployment.
func (c Client) Licences(ctx context.Context) (map[string]string, error) {
	var answer struct {
		Licences []struct {
			Deployment string `json:"deployment_id"`
			Token      string `json:"token"`
		} `json:"entitlements"`
	}
	if err := c.call(ctx, http.MethodGet, "/agent/v1/entitlements", nil, &answer); err != nil {
		return nil, err
	}
	licences := map[string]string{}
	for _, each := range answer.Licences {
		if !protocol.IsDeploymentID(each.Deployment) {
			return nil, errors.New("the control plane sent a licence for no deployment")
		}
		licences[each.Deployment] = each.Token
	}
	return licences, nil
}

// Installs are what an account here may ask for and what is there, as the
// pages in cPanel and WHM show it.
type Installs struct {
	Available bool      `json:"available"` // the hosting company lets accounts ask
	Installs  []Install `json:"installs"`
	Truncated bool      `json:"truncated"`
}

// Install is one of them.
type Install struct {
	Deployment string     `json:"deployment_id"`
	Account    *string    `json:"cpanel_username"`
	State      string     `json:"state"`
	URL        string     `json:"url"`
	Problem    *string    `json:"problem"`
	CanRetry   bool       `json:"can_retry"`
	OwnerLink  *OwnerLink `json:"owner_link,omitempty"`
}

// OwnerLink makes whoever has it the install's owner.
type OwnerLink struct {
	State string  `json:"state"`
	URL   *string `json:"url"`
}

// Panel reads what an account has, or "" what every account has, which comes
// without links.
func (c Client) Panel(ctx context.Context, account string) (Installs, error) {
	path := "/agent/v1/panel"
	if account != "" {
		path += "?cpanel_username=" + account
	}
	var answer Installs
	err := c.call(ctx, http.MethodGet, path, nil, &answer)
	return answer, err
}

// Asked is the install an account's request was about.
type Asked struct {
	Deployment string `json:"deployment_id"`
	State      string `json:"state"`
}

// PanelAsk asks for an install, or for a step of one again, as an account.
func (c Client) PanelAsk(ctx context.Context, request map[string]string) (Asked, error) {
	var answer Asked
	err := c.call(ctx, http.MethodPost, "/agent/v1/panel", request, &answer)
	return answer, err
}

// LicenceDocuments are what every install checks a licence against. They are
// public, so the request says nothing of this host. ok is false while the
// control plane publishes none.
func (c Client) LicenceDocuments(ctx context.Context) (documents protocol.Bundle, ok bool, err error) {
	anyone := Client{Server: c.Server, HTTP: c.HTTP}
	err = anyone.call(ctx, http.MethodGet, "/entitlements/v1/documents", nil, &documents)
	var refusal *Refusal
	if errors.As(err, &refusal) && refusal.Status == http.StatusNotFound {
		return documents, false, nil
	}
	if err == nil && documents.KeyDocument == "" {
		err = errors.New("the control plane's key document is empty")
	}
	return documents, err == nil, err
}

// Rotate gives the control plane a new key, signed for by both.
func (c Client) Rotate(ctx context.Context, current, next ed25519.PrivateKey) error {
	oldText, newText := PublicText(current), PublicText(next)
	return c.call(ctx, http.MethodPost, "/agent/v1/keys/rotate", map[string]string{
		"public_key": newText,
		"proof":      protocol.B64.EncodeToString(ed25519.Sign(next, protocol.RotationText(c.Host, oldText, newText))),
	}, &struct{}{})
}

// Revoke ends this host's identity.
func (c Client) Revoke(ctx context.Context) error {
	return c.call(ctx, http.MethodPost, "/agent/v1/revoke", map[string]string{}, &struct{}{})
}

// Release opens the zip of a version. Its bytes are checked by the helper
// against the SHA-256 in the signed job, so where they come from proves nothing.
func Release(ctx context.Context, client *http.Client, base, version string) (io.ReadCloser, error) {
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, base+"/v"+version+"/prosper202-"+version+".zip", nil)
	if err != nil {
		return nil, err
	}
	response, err := client.Do(request)
	if err != nil {
		return nil, err
	}
	if response.StatusCode != http.StatusOK {
		return nil, errors.Join(fmt.Errorf("release %s: the server answered %d", version, response.StatusCode), response.Body.Close())
	}
	return response.Body, nil
}
