package api

import (
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"regexp"
	"strings"

	"p202/internal/config"
)

// A task travels between profiles and MCP calls. Never infer its intended
// destination from whichever connection happened to be active on this call.
var taskTarget string
var targetRequired bool

// TaskBinding carries an outer task into commands which start a new
// process or would delegate writes to a second installation.
func TaskBinding() (string, bool) { return taskTarget, targetRequired }

// WrapExecProfile types an exec child's refusal of another profile as a
// target refusal, so a batch stops on it as on any other.
func WrapExecProfile(err error) error {
	var execErr *config.ExecProfileError
	if errors.As(err, &execErr) {
		return &RequestError{Kind: "validation", Op: "task_target_profile", Err: err}
	}
	return err
}

func IsTargetRefusal(err error) bool {
	var req *RequestError
	var server *APIError
	var execErr *config.ExecProfileError
	return (errors.As(err, &req) && strings.HasPrefix(req.Op, "task_target_")) ||
		errors.As(err, &execErr) ||
		(errors.As(err, &server) && server.Status == http.StatusConflict &&
			(server.Code == "task_target_mismatch" || strings.Contains(server.Message, "Task target changed")))
}

// IsRedirected reports a capabilities answer that came as a redirect
// (CapabilitiesError). Bound verification never follows one, so a target
// read through it could not be used by any write.
func IsRedirected(err error) bool {
	var req *RequestError
	var server *APIError
	return (errors.As(err, &req) && req.Op == "task_target_redirect") ||
		(errors.As(err, &server) && server.Status >= 300 && server.Status < 400)
}

// IsTargetWriteUnconfirmed reports a target-bound write whose response did
// not verify its outcome. It stops the batch without calling the item refused.
func IsTargetWriteUnconfirmed(err error) bool {
	var req *RequestError
	return errors.As(err, &req) && req.Op == "task_target_write_redirect"
}

func SetTaskTarget(target string, required bool) {
	taskTarget, targetRequired = target, required || target != ""
}

var serverTargetPattern = regexp.MustCompile("^[a-f0-9]{64}$")

// TaskTarget additionally binds a plan to its configured address. A database
// copy under a different URL can share the original's installation identity.
func (c *Client) TaskTarget(id string, account int) string {
	if !serverTargetPattern.MatchString(id) || account <= 0 {
		return ""
	}
	return fmt.Sprintf("v1.%d.%x", account, sha256.Sum256([]byte(c.rootURL+"\x00"+id)))
}

func targetError(op, message string) error {
	return &RequestError{Kind: "validation", Op: op, Err: errors.New(message)}
}

// verifyTarget reads the principal afresh even within one batch. Return
// the server's own fingerprint for a second comparison at write time.
func (c *Client) verifyTarget(h *http.Client) (string, error) {
	_, id, err := c.endpoint(h, true)
	return id, err
}

// Inspect the status before net/http parses Location. A malformed URL
// fails before CheckRedirect and would otherwise look like a network error.
// Wrap the platform transport so hosted fetch still uses manual redirects.
type taskTransport struct {
	base http.RoundTripper
}

func (t taskTransport) RoundTrip(req *http.Request) (*http.Response, error) {
	base := t.base
	if base == nil {
		base = http.DefaultTransport
	}
	resp, err := base.RoundTrip(req)
	if err == nil && resp != nil && resp.StatusCode >= 300 && resp.StatusCode < 400 {
		// Return the original status to doWith, which closes the body and
		// knows whether a change was dispatched.
		resp.Header.Del("Location")
	}
	return resp, err
}

func (c *Client) ProfileAddress() (string, string) { return c.profileName, c.rootURL }

// ConnectionSources says where the URL and the key came from: "config", or
// the environment variable that gave it.
func (c *Client) ConnectionSources() (string, string) { return c.urlSource, c.keySource }

// BindSyncEndpoint runs once on each new client, before list reads or
// manifest lookup. Both ends must support account identity. Only the
// destination is approved for writes, and each write still checks afresh.
func (c *Client) BindSyncEndpoint(destination bool) (string, error) {
	return c.bindEndpoint(destination)
}

// BindTaskReads verifies the selected destination before using its reads to
// plan writes. Ordinary discovery uses an unbound client.
func (c *Client) BindTaskReads() error {
	if !targetRequired || c.readIdentity != "" {
		return nil
	}
	_, err := c.bindEndpoint(true)
	return err
}

func (c *Client) bindEndpoint(destination bool) (string, error) {
	pin, id, err := c.endpoint(c.http, destination)
	if err != nil {
		return "", err
	}
	c.readIdentity = id
	return pin, nil
}

// A failed verification also stops a batch. Keep the original category
// and cause for authentication and transport errors.
func targetVerificationError(err error) error {
	if IsTargetRefusal(err) {
		return err
	}
	kind := ErrorCategory(err)
	if kind == "" {
		kind = "network"
	}
	return &RequestError{Kind: kind, Op: "task_target_verification", Err: fmt.Errorf("cannot verify the approved account: %w. Restore access and compare whoami before retrying", err)}
}

func (c *Client) endpoint(h *http.Client, destination bool) (string, string, error) {
	if taskTarget == "" {
		return "", "", targetError("task_target_required", "no approved installation and account. Compare whoami across connections, choose the intended URL and user_id and keep that task_target for every write (--task-target or MCP task_target). Resolve the site separately")
	}
	b, err := c.doWith(h, http.MethodGet, "capabilities", nil, nil, map[string]string{"Cache-Control": "no-cache"}, maxResponseSize, true)
	var apiErr *APIError
	if err != nil && (!errors.As(err, &apiErr) || apiErr.Status != http.StatusNotFound) {
		return "", "", targetVerificationError(err)
	}
	var r struct {
		Data struct {
			Principal struct {
				ID   string `json:"target_id"`
				User int    `json:"user_id"`
			} `json:"principal"`
		} `json:"data"`
	}
	if err != nil || json.Unmarshal(b, &r) != nil || c.TaskTarget(r.Data.Principal.ID, r.Data.Principal.User) == "" {
		return "", "", targetError("task_target_unsupported", "this installation does not report a valid task target. Check the installation URL and upgrade Prosper202 before using agent writes")
	}
	if destination && c.TaskTarget(r.Data.Principal.ID, r.Data.Principal.User) != taskTarget {
		return "", "", targetError("task_target_mismatch", "the installation or account differs from the approved plan. Restore its profile or reconnect to its URL and account, then compare whoami. Do not replace the plan's task_target")
	}
	return c.TaskTarget(r.Data.Principal.ID, r.Data.Principal.User), r.Data.Principal.ID, nil
}
