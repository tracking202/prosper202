package cmd

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"sort"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

var mcpReadOnly bool
var mcpCallInput string
var mcpToolsDeferred bool

// mcpToolRun is set for the `p202 mcp` commands by root's PersistentPreRunE,
// and for `p202 search` in the hosted engine by hostedPinOutput:
// their output is compact JSON, or the protocol, whatever P202_OUTPUT, the
// config default or the environment would choose, because the reader is a
// program.
var mcpToolRun bool

var mcpCmd = &cobra.Command{
	Use:   "mcp",
	Short: "Serve Prosper202 to AI apps over MCP (stdio): Claude Desktop, Claude Code, Cursor, others",
	Long: "Runs an MCP (Model Context Protocol) server on stdin/stdout. An AI app starts it\n" +
		"and calls its tools, each of which runs one p202 command against your install with\n" +
		"the profile that is active when the server starts (or --profile).\n\n" +
		"`p202 mcp install --client <app>` writes the setup into the app for you\n" +
		"(claude-desktop, claude-code, cursor, codex), staged unless --access says\n" +
		"otherwise, and `p202 mcp uninstall --client <app>` takes it out. By hand:\n\n" +
		"  claude mcp add prosper202 -- p202 --staged mcp       (writes become proposals)\n" +
		"  claude mcp add prosper202 -- p202 mcp --read-only    (reads only)\n" +
		"  claude mcp add prosper202 -- p202 mcp\n\n" +
		"Without --read-only or --staged, a write tool runs as soon as the AI app's approval\n" +
		"prompt is answered: the app's prompt replaces the CLI's own question. A delete, or\n" +
		"anything else that removes, does not: it is always a proposal, which you apply\n" +
		"on Account › Proposed changes, or with `p202 change apply`, and the assistant\n" +
		"cannot. With --staged, every write is one.\n\n" +
		"Claude Desktop and Cursor take the same command in their MCP settings:\n" +
		"  {\"mcpServers\": {\"prosper202\": {\"command\": \"/path/to/p202\", \"args\": [\"mcp\", \"--read-only\"]}}}\n\n" +
		"`p202 mcp tools` lists the tools; `p202 mcp call <tool> --input <json>` runs one.",
	Args: cobra.NoArgs,
}

var mcpToolsCmd = &cobra.Command{
	Use:   "tools",
	Short: "The MCP tools as JSON (names, input schemas, read/write hints)",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		cat, err := buildMCPCatalog(rootCmd, mcpReadOnly, api.StagedMode())
		if err != nil {
			return err
		}
		var listed interface{} = cat
		if mcpToolsDeferred {
			listed, err = mcpDeferredListing(rootCmd, mcpReadOnly, api.StagedMode())
			if err != nil {
				return err
			}
		}
		var buf bytes.Buffer
		enc := json.NewEncoder(&buf)
		enc.SetEscapeHTML(false)
		enc.SetIndent("", "  ")
		if err := enc.Encode(listed); err != nil {
			return fmt.Errorf("encoding the tool list: %w", err)
		}
		_, err = os.Stdout.Write(buf.Bytes())
		return err
	},
}

var mcpCallCmd = &cobra.Command{
	Use:   "call <tool>",
	Short: "Run one MCP tool with JSON arguments, as an AI app's call would",
	Example: "  p202 mcp call campaign_list --input '{\"limit\": \"5\"}'\n" +
		"  echo '{\"period\": \"last7\"}' | p202 mcp call report_summary --input -",
	Args: cobra.ExactArgs(1),
	RunE: runMCPCall,
}

func runMCPCall(cmd *cobra.Command, args []string) error {
	spec, ok := findMCPSpec(args[0])
	if !ok {
		return validationError("there is no MCP tool %q", args[0]).
			WithHint("Check get_more_tools and `p202 mcp tools --deferred`. If absent, use a listed command on the authorized CLI profile with the same task target.")
	}
	if mcpReadOnly && !spec.readOnly() {
		return validationError("%s changes data, and this server is read-only", spec.Name).
			WithHint("Use a read tool, or run the server without --read-only.")
	}
	if mcpHostedRun && spec.NotHosted {
		// The relay never lists it; a name sent anyway is refused before
		// anything is read, as its keys could not reach the area.
		return validationError("%s is not offered by the hosted server: its connection cannot reach what the tool reads or changes", spec.Name).
			WithHint("Run it with `p202 mcp` on the user's own computer, or use a listed tool.")
	}
	if api.StagedMode() && spec.NotStaged {
		// Both kinds (acting on a proposal, acting at once) are the user's
		// to run, with the command itself.
		return validationError("%s cannot be proposed as a change, and this server only proposes changes (--staged)", spec.Name).
			WithHint("It is the user's to run, without --staged: `%s`.", mcpUsageLine(spec))
	}
	input := []byte(mcpCallInput)
	if mcpCallInput == "-" {
		// The arguments come on stdin when a program runs the call: a command
		// line has a length limit (128 KiB per argument on Linux, about 12 KB
		// in all under js/wasm) and shows in a process list.
		read, err := io.ReadAll(io.LimitReader(os.Stdin, mcpMaxInputBytes+1))
		if err != nil {
			return fmt.Errorf("reading the tool's arguments from stdin: %w", err)
		}
		input = read
	}
	if len(input) > mcpMaxInputBytes {
		return validationError("the arguments for %s are over %d bytes", spec.Name, mcpMaxInputBytes).
			WithHint("Send less: a tool's arguments are ids, filters and short values.")
	}
	if mcpHostedRun {
		bound := hostedArgumentValues
		if len(spec.JSON) > 0 {
			bound = hostedDocumentArgumentValues
		}
		if _, over := api.JSONValuesOver(input, bound); over {
			refused := validationError("the arguments for %s hold more than %d JSON values, more than a hosted call takes", spec.Name, bound)
			if len(spec.JSON) > 0 {
				return refused.WithHint("Leave out what the call does not need (the read-only ids and the null parts a get answers); "+
					"a larger one is sent with `p202 %s` from the user's computer.", strings.Join(spec.Command, " "))
			}
			return refused.WithHint("Send less: a tool's arguments are ids, filters and short values.")
		}
	}
	argv, err := mcpToolArgv(rootCmd, spec, input)
	if err != nil {
		return err
	}
	// Beneath the tool list: under --read-only the client itself sends
	// nothing that changes data, whatever the tool's command does.
	api.SetReadOnlyMode(mcpReadOnly)
	defer api.SetReadOnlyMode(false)
	// Listed as a read in every session, so it fills in nothing.
	api.SetLookupOnlyMode(spec.Kind == mcpLookupOnly)
	defer api.SetLookupOnlyMode(false)
	if mcpHostedRun {
		// Before the tool reads anything: the engine's memory follows the
		// values it decodes, not the bytes the relay lets it read.
		api.LimitAnswerValues(hostedAnswerValues)
		defer api.LimitAnswerValues(0)
	}
	// The tool's command runs in this process, on the same command tree.
	// Root's persistent flags keep what this invocation parsed (nothing
	// resets them between the two runs), so --profile and --staged carry
	// over; TestMCPCallCarriesProfileAndStaged holds that.
	// A tool that removes brings --staged of its own; the next call on this
	// tree starts from what the server was started with.
	proposesAll := stagedWrites
	defer func() {
		stagedWrites = proposesAll
		api.SetStagedMode(proposesAll)
	}()
	api.SetAgentMode(true)
	defer api.SetAgentMode(false)
	run, err := spec.command(rootCmd)
	if err != nil {
		return err
	}
	output.SetJSONFilter(func(answer []byte) []byte { return newVisitorFence(spec.Name, run).apply(answer) })
	defer output.SetJSONFilter(nil)
	rootCmd.SetArgs(argv)
	api.ForgetLastAnswer()
	if err = flagAliasConflict(rootCmd, argv); err == nil {
		err = rootCmd.Execute()
	}
	if api.AnswerTooManyValues(err) {
		// Whatever the command wrapped it in, it is this refusal, with how
		// to ask for less and what the tool takes.
		refusal := &CLIError{Category: "validation", Message: err.Error(), ExitCode: ExitValidation, Hint: mcpAskForLess(spec), Cause: err}
		// A failed preflight stops a bound batch. Preserve both the
		// target recovery step and confirmation that no write was sent.
		if api.IsTargetRefusal(err) && !api.ChangeSent() {
			return targetBatchStop{refusal, refusal.Hint}
		}
		return refusal
	}
	if (spec.removes() || spec.MayRemove && !proposesAll) && api.RefusedAsUnstageable(err) {
		// An install older than the route's proposals: the usual hint, drop
		// --staged, is not the assistant's to take.
		return withHint(err, "Nothing was removed: this install cannot record it as a proposal, and an AI app's removal is never sent any other way. "+
			"Ask the user to do it themselves on the install's pages, or to upgrade Prosper202 (1.9.80 or later records it).")
	}
	if refusal, ok := api.ScopeRefusalOf(err); ok && mcpHostedRun {
		// The hosted server's key is the connection's, whatever the install
		// could tell: approving it again is the one remedy its user has.
		return withHint(err, "%s", refusal.ConnectionHint())
	}
	if last, sent := api.LastAnswer(); err == nil && !proposesAll && sent && last.Status == http.StatusAccepted && (spec.removes() || spec.MayRemove) {
		fmt.Fprintln(cmd.ErrOrStderr(), mcpHeldNote)
	}
	if mcpHostedRun && api.AnswerBoundPassed() {
		if err != nil {
			// A command that carried on past the refusal (a delete of several
			// ids) answers with its own error, which keeps its category; the
			// next step is still the refusal's.
			return withHint(err, "%s", mcpAskForLess(spec))
		}
		// A command that answers without a read it could do without
		// (whoami's user record) says so in its answer; this says why.
		fmt.Fprintf(cmd.ErrOrStderr(), "Note: part of this answer is missing: the install's answers to %s held more than %d JSON values, more than a hosted call decodes, and the rest were not read. %s\n", spec.Name, hostedAnswerValues, mcpAskForLess(spec))
	}
	return err
}

// mcpHeldNote goes with the proposal a removing tool answers, on a server
// whose other writes run: the model must not say the record is gone.
const mcpHeldNote = "Nothing was removed. This waits for the user's approval, whatever access this connection has: tell them what it would remove and its change id. " +
	"They approve or discard it on Account › Proposed changes, or with `p202 change apply <id>` or `p202 change discard <id>` in their own terminal."

// mcpUsageLine is the command a tool runs, with its positionals.
func mcpUsageLine(s mcpToolSpec) string {
	c, err := s.command(rootCmd)
	if err != nil {
		return "p202 " + strings.Join(s.Command, " ")
	}
	return strings.TrimSuffix(c.UseLine(), " [flags]")
}

// mcpAskForLess is the hint on a hosted call whose answers held more values
// than it decodes. A change the call sent is looked for before it is made
// again, whichever answer was refused, its own or a later read's; a write
// tool that sent no change has nothing smaller to ask for; a read gets the
// refusal's own hint (a command's hint on what it wrapped is about something
// else) and what the tool takes.
func mcpAskForLess(s mcpToolSpec) string {
	switch {
	case api.ChangeSent():
		return "Look with the matching get or list tool before calling " + s.Name + " again: the call sent a change before an answer was refused, and the install may have made it."
	case !s.readOnly():
		return "Nothing that changes data was sent. The install's answers to what " + s.Name + " reads first are more than a hosted call decodes; `p202 mcp` on your own computer has no such bound."
	}
	hint := api.HintFor(&api.RequestError{Kind: "validation", Op: api.OpAnswerTooManyValues})
	c, err := s.command(rootCmd)
	if err != nil {
		return hint
	}
	params, _, err := s.params(c)
	if err != nil {
		return hint
	}
	names := make([]string, 0, len(params))
	for _, p := range params {
		names = append(names, p.property)
	}
	sort.Strings(names)
	return fmt.Sprintf("%s %s takes: %s.", hint, s.Name, strings.Join(names, ", "))
}

func init() {
	mcpCmd.Flags().BoolVar(&mcpReadOnly, "read-only", false, "Serve only the tools that read; writes are refused")
	mcpToolsCmd.Flags().BoolVar(&mcpReadOnly, "read-only", false, "List only the tools that read")
	mcpToolsCmd.Flags().BoolVar(&mcpToolsDeferred, "deferred", false, "List the tools `p202 mcp` loads on request (get_more_tools) instead")
	mcpCallCmd.Flags().BoolVar(&mcpReadOnly, "read-only", false, "Refuse a tool that changes data")
	mcpCallCmd.Flags().StringVar(&mcpCallInput, "input", "{}", "The tool's arguments as a JSON object, or - to read them from stdin")
	mcpCmd.AddCommand(mcpToolsCmd, mcpCallCmd)
	rootCmd.AddCommand(mcpCmd)
}
