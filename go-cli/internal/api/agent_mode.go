package api

import (
	"encoding/json"
	"fmt"
	"regexp"
	"strings"
)

// AgentHeader names the caller an AI agent. The server then keeps every
// removal it sends for a person to approve (AgentRemovals), whatever the key
// may write; it never gives a request more than it had.
const AgentHeader = "X-P202-Agent"

// agentMode, when set (while `p202 mcp` runs a tool), sends AgentHeader with
// every write, and refuses to send a write that removes unless it is a
// proposal: a server from before AgentRemovals would run it.
var agentMode = false

// SetAgentMode turns agent mode on or off for every subsequent request.
func SetAgentMode(on bool) {
	agentMode = on
}

// AgentMode reports whether an AI agent's tool is running.
func AgentMode() bool {
	return agentMode
}

// removingWrites are the writes besides DELETE that remove something, as the
// server lists them (Prosper202\AgentGuard\RouteTool::REMOVING, which
// TestRemovingWritesAreTheServers holds this to).
var removingWrites = map[string][]*regexp.Regexp{
	"POST": {
		regexp.MustCompile(`^/clicks/delete$`),
		regexp.MustCompile(`^/privacy/delete$`),
		regexp.MustCompile(`^/privacy/requests/dismiss$`),
		regexp.MustCompile(`^/conversions/subids/delete$`),
		regexp.MustCompile(`^/conversions/subids/reset$`),
		regexp.MustCompile(`^/conversions/uploads/[^/]+/undo$`),
		regexp.MustCompile(`^/ltv/customers/[^/]+/merge$`),
		regexp.MustCompile(`^/ltv/companies/[^/]+/merge$`),
		regexp.MustCompile(`^/maxx/sites/[^/]+/revoke$`),
		regexp.MustCompile(`^/maxx/experiments/[^/]+/archive$`),
		regexp.MustCompile(`^/system/retention/delete-before$`),
	},
	"PUT":   {regexp.MustCompile(`^/system/retention$`), regexp.MustCompile(`^/audit/settings$`), ruleSetPath},
	"PATCH": {regexp.MustCompile(`^/system/retention$`), ruleSetPath},
}

// ruleSetPath is a redirector's whole rule set, which removes only the rules
// it leaves out: `rotator set-rules` asks the server before it sends one.
var ruleSetPath = regexp.MustCompile(`^/rotators/[^/]+/rules$`)

// pruningWrites remove only when their body says prune.
var pruningWrites = []*regexp.Regexp{regexp.MustCompile(`^/sync/jobs$`), regexp.MustCompile(`^/sync/re-sync$`)}

// Removes reports whether a write removes something, by its method, its path
// under /api/v3 and its body.
func Removes(method, path string, body interface{}) bool {
	method = strings.ToUpper(method)
	if method == "DELETE" {
		return true
	}
	path = "/" + strings.Trim(path, "/")
	for _, p := range removingWrites[method] {
		if p.MatchString(path) {
			return true
		}
	}
	if method != "POST" {
		return false
	}
	for _, p := range pruningWrites {
		if p.MatchString(path) {
			return asksToPrune(body)
		}
	}
	return false
}

// asksToPrune reads a sync's body as the server does: prune is off only when
// absent or plainly false. A body that cannot be read is taken to prune.
func asksToPrune(body interface{}) bool {
	if body == nil {
		return false
	}
	data, err := json.Marshal(body)
	if err != nil {
		return true
	}
	fields := map[string]interface{}{}
	if json.Unmarshal(data, &fields) != nil {
		return true
	}
	prune, given := fields["prune"]
	if !given {
		return false
	}
	switch prune {
	case nil, false, float64(0), "0", "false":
		return false
	}
	return true
}

// refuseAgentRemoval refuses an AI agent's removal that is not a proposal,
// before it is sent.
func refuseAgentRemoval(method, path string, params map[string]string, body interface{}) error {
	if !agentMode || params["staged"] == "1" || !Removes(method, path, body) || ruleSetPath.MatchString("/"+strings.Trim(path, "/")) {
		return nil
	}
	return &RequestError{Kind: "validation", Op: "agent_removal", Err: fmt.Errorf(
		"%s %s removes something, and an AI agent's removal waits for a person: it is sent as a proposal or not at all, and nothing was sent", method, path)}
}
