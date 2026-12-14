package api

import (
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"regexp"
	"strings"
)

// A task travels between profiles and MCP calls. Never infer its intended
// destination from whichever connection happened to be active on this call.
var taskTarget string
var targetRequired bool

// TaskBinding carries an outer task into commands which start a new
// process or would delegate writes to a second installation.
func TaskBinding() (string, bool) { return taskTarget, targetRequired }

func IsTargetRefusal(err error) bool {
	var req *RequestError
	var server *APIError
	return (errors.As(err, &req) && strings.HasPrefix(req.Op, "task_target_")) ||
		(errors.As(err, &server) && server.Status == http.StatusConflict && strings.Contains(server.Message, "Task target changed"))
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
	if taskTarget == "" {
		return "", targetError("task_target_required", "no approved installation and account. Compare whoami across connections, choose the intended URL and user_id and keep that task_target for every write (--task-target or MCP task_target). Resolve the site separately")
	}
	b, err := c.doWith(h, http.MethodGet, "capabilities", nil, nil, map[string]string{"Cache-Control": "no-cache"}, maxResponseSize, true)
	var apiErr *APIError
	if err != nil && !(errors.As(err, &apiErr) && apiErr.Status == http.StatusNotFound) {
		return "", err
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
		return "", targetError("task_target_unsupported", "this installation does not report a valid task target. Check the installation URL and upgrade Prosper202 before using agent writes")
	}
	if c.TaskTarget(r.Data.Principal.ID, r.Data.Principal.User) != taskTarget {
		return "", targetError("task_target_mismatch", "the installation or account differs from the approved plan. Restore its profile or reconnect to its URL and account, then compare whoami. Do not replace the plan's task_target")
	}
	return r.Data.Principal.ID, nil
}
