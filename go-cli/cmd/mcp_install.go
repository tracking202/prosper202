//go:build !js

package cmd

import (
	"bytes"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"net/url"
	"os"
	osexec "os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"strings"
	"time"

	"p202/internal/api"
	"p202/internal/atomicfile"
	configpkg "p202/internal/config"

	"github.com/pelletier/go-toml/v2"
	"github.com/spf13/cobra"
)

// mcpClient is an AI app `p202 mcp install` can set up. An app with a
// command of its own for adding a server (program) is set up through it, so
// a file the app rewrites while it runs is never written by two programs;
// the others keep their servers in a JSON file read at start.
type mcpClient struct {
	id      string
	name    string
	program string
	// file is the app's config file; dir is the folder the app makes when it
	// is installed, which must be there before the file is written.
	file func(goos, home, appData string) (file, dir string)
	// typed apps want "type": "stdio" beside the command.
	typed bool
	add   func(server, command string, args []string) []string
	// remove takes a server out; get shows one, and read reads what get
	// printed of a server that is there.
	remove func(server string) []string
	get    func(server string) []string
	read   func(out []byte) mcpFound
	// addRefuses is true of an app whose add refuses an existing name.
	// Install preserves those registrations and asks for a different name.
	addRefuses bool
	next       string
	codexHome  string
	codexFile  string
	// A first install may create Codex's default home when it does not exist.
	newCodexHome bool
}

var mcpClients = []mcpClient{
	{
		id: "claude-desktop", name: "Claude Desktop",
		file: func(goos, home, appData string) (string, string) {
			var dir string
			switch goos {
			case "darwin":
				dir = filepath.Join(home, "Library", "Application Support", "Claude")
			case "windows":
				dir = filepath.Join(appData, "Claude")
			default:
				dir = filepath.Join(home, ".config", "Claude")
				if x := mcpInstallGetenv("XDG_CONFIG_HOME"); filepath.IsAbs(x) {
					dir = filepath.Join(x, "Claude")
				}
			}
			return filepath.Join(dir, "claude_desktop_config.json"), dir
		},
		next: "Quit Claude Desktop completely and open it again; Prosper202 is then listed under its connectors.",
	},
	{
		id: "cursor", name: "Cursor", typed: true,
		file: func(_, home, _ string) (string, string) {
			dir := filepath.Join(home, ".cursor")
			return filepath.Join(dir, "mcp.json"), dir
		},
		next: "Restart Cursor; Prosper202 is then listed in its MCP settings.",
	},
	{
		id: "claude-code", name: "Claude Code", program: "claude",
		add: func(server, command string, args []string) []string {
			return append([]string{"mcp", "add", "--scope", "user", server, "--", command}, args...)
		},
		remove:     func(server string) []string { return []string{"mcp", "remove", server, "--scope", "user"} },
		get:        func(server string) []string { return []string{"mcp", "get", server} },
		read:       mcpReadClaudeGet,
		addRefuses: true,
		next:       "Start a new Claude Code session; `/mcp` lists Prosper202.",
	},
	{
		id: "codex", name: "Codex", program: "codex",
		add: func(server, command string, args []string) []string {
			return append([]string{"mcp", "add", server, "--", command}, args...)
		},
		remove: func(server string) []string { return []string{"mcp", "remove", server} },
		get:    func(server string) []string { return []string{"mcp", "get", server, "--json"} },
		read:   mcpReadCodexGet,
		next:   "Start a new Codex session; `/mcp` lists Prosper202.",
	},
}

var mcpAccessLevels = []string{"read-only", "staged", "full"}

// mcpFirstAsk is the question the output suggests asking first: one the
// reading tools answer from the install's own numbers.
const mcpFirstAsk = "Which of my campaigns made or lost money last week?"

// The seams tests replace: running another program, finding one, and where
// the apps keep their files.
var (
	// mcpInstallRun answers the program's output and its warnings apart: an
	// app's JSON answer is read from the first alone.
	mcpInstallRun = func(program, directory, codexHome string, args ...string) (stdout, stderr []byte, err error) {
		var out, warn bytes.Buffer
		c := osexec.Command(program, args...)
		c.Dir = directory
		if codexHome != "" {
			c.Env = append(c.Environ(), "CODEX_HOME="+codexHome)
		}
		c.Stdout, c.Stderr = &out, &warn
		err = c.Run()
		return out.Bytes(), warn.Bytes(), err
	}
	mcpInstallLookPath     = osexec.LookPath
	mcpInstallGOOS         = runtime.GOOS
	mcpInstallNow          = time.Now
	mcpUninstallExecutable = os.Executable
	mcpInstallGetenv       = os.Getenv
	mcpCodexReadUser       = mcpReadCodexUser
)

var mcpServerNamePattern = regexp.MustCompile(`^[A-Za-z0-9_-]{1,64}$`)
var mcpUndoFingerprintPattern = regexp.MustCompile(`^[a-f0-9]{64}$`)

func (client mcpClient) run(program string, args ...string) ([]byte, []byte, error) {
	if client.id != "codex" {
		return mcpInstallRun(program, "", "", args...)
	}
	if path, err := client.currentCodexFile(); err != nil || path != client.codexFile {
		return nil, nil, validationError("Codex's global user config target could not be verified").
			WithHint("Check CODEX_HOME and its config.toml and try again.")
	}
	home := client.codexHome
	if client.newCodexHome {
		if _, err := os.Stat(home); errors.Is(err, fs.ErrNotExist) {
			// Codex creates its default directory, but requires an explicit
			// CODEX_HOME override to exist already.
			home = ""
		}
	}
	// Codex reads project servers from its working directory, but add and
	// remove change global servers. Inspect and edit outside the project.
	directory, err := os.MkdirTemp("", "p202-mcp-codex-")
	if err != nil {
		return nil, nil, fmt.Errorf("create a working directory for global Codex configuration: %w", err)
	}
	defer func() {
		// The app's settings may already have changed, so a leftover empty
		// folder is reported, not answered as the command's failure.
		if rmErr := os.RemoveAll(directory); rmErr != nil {
			fmt.Fprintf(os.Stderr, "warning: could not remove %s: %v\n", directory, rmErr)
		}
	}()
	return mcpInstallRun(program, directory, home, args...)
}

var mcpInstallCmd = &cobra.Command{
	Use:   "install",
	Short: "Connect Claude Desktop, Claude Code, Cursor or Codex to Prosper202 (staged by default)",
	Long: "Writes the setup that starts `p202 mcp` into an AI app, for the profile in use\n" +
		"(pinned by name, so switching profiles later does not move the app to another\n" +
		"install). It checks the profile's install answers and accepts the key first.\n\n" +
		"  --access staged      writes become proposals you approve on Account › Proposed changes (the default)\n" +
		"  --access read-only   the app can only read\n" +
		"  --access full        writes run once the app's approval prompt is answered; a delete is\n" +
		"                       still a proposal you apply\n\n" +
		"Claude Code and Codex are set up with their own `mcp add` command, which must be\n" +
		"on PATH. Claude Desktop and Cursor keep their servers in a JSON file: the file is\n" +
		"copied beside itself before it changes, and only the named server's entry changes.\n" +
		"--force replaces file and Codex entries. For Claude Code, use a new name or\n" +
		"manage the existing entry in Claude Code before installing it again.\n\n" +
		"`p202 mcp uninstall --client <app>` verifies the server starts this p202 with\n" +
		"the expected arguments. Inspect another registration before using --force.",
	Example: "  p202 mcp install --client claude-desktop\n" +
		"  p202 mcp install --client claude-code --access read-only\n" +
		"  p202 mcp install --client cursor --dry-run\n" +
		"  p202 --profile client-b mcp install --client codex --name prosper202-client-b",
	Args: cobra.NoArgs,
	RunE: runMCPInstall,
}

var mcpUninstallCmd = &cobra.Command{
	Use:   "uninstall",
	Short: "Undo `p202 mcp install`: take Prosper202 out of the AI app",
	Example: "  p202 mcp uninstall --client claude-desktop\n" +
		"  p202 mcp uninstall --client codex --name prosper202-client-b",
	Args: cobra.NoArgs,
	RunE: runMCPUninstall,
}

func findMCPClient(id string) (mcpClient, bool) {
	for _, c := range mcpClients {
		if c.id == id {
			return c, true
		}
	}
	return mcpClient{}, false
}

func mcpClientIDs() []string {
	ids := make([]string, 0, len(mcpClients))
	for _, c := range mcpClients {
		ids = append(ids, c.id)
	}
	return ids
}

// mcpInstallTarget reads the flags both commands share.
func mcpInstallTarget(cmd *cobra.Command) (mcpClient, string, string, error) {
	id, _ := cmd.Flags().GetString("client")
	client, ok := findMCPClient(id)
	if !ok {
		return mcpClient{}, "", "", validationError("--client is required: %s", strings.Join(mcpClientIDs(), ", ")).
			WithHint("Name the AI app to set up, e.g. `%s --client claude-desktop`.", cmd.CommandPath())
	}
	server, _ := cmd.Flags().GetString("name")
	if !mcpServerNamePattern.MatchString(server) {
		return mcpClient{}, "", "", validationError("--name %q is not a server name: use letters, digits, - and _ (at most 64)", server)
	}
	configPath, _ := cmd.Flags().GetString("config")
	if configPath != "" && client.program != "" {
		return mcpClient{}, "", "", validationError("--config is for apps set up by a file (claude-desktop, cursor); %s is set up with `%s mcp`", client.name, client.program).
			WithHint("Leave out --config.")
	}
	return client, server, configPath, nil
}

func runMCPInstall(cmd *cobra.Command, _ []string) error {
	client, server, configPath, err := mcpInstallTarget(cmd)
	if err != nil {
		return err
	}
	if api.StagedMode() {
		return validationError("--staged before `mcp install` would stage the install itself; the server's access is --access").
			WithHint("Run `p202 mcp install --client %s`: staged is its default access.", client.id)
	}
	access, _ := cmd.Flags().GetString("access")
	force, _ := cmd.Flags().GetBool("force")
	dryRun, _ := cmd.Flags().GetBool("dry-run")
	skipCheck, _ := cmd.Flags().GetBool("skip-check")
	commandFlag, _ := cmd.Flags().GetString("command")

	profile, connected, err := mcpInstallProfile(skipCheck)
	if err != nil {
		return err
	}
	command, err := mcpInstallCommandPath(commandFlag)
	if err != nil {
		return err
	}
	args := mcpServerArgs(profile, access)
	if err := client.resolveCodex(); err != nil {
		return err
	}

	result := map[string]interface{}{
		"client":  client.id,
		"name":    server,
		"access":  access,
		"profile": profile,
		"command": command,
		"args":    args,
		"dry_run": dryRun,
		"next":    client.next,
		"ask":     mcpFirstAsk,
	}
	if connected != "" {
		result["connection"] = connected
	}
	if client.program != "" {
		err = mcpInstallByProgram(client, server, command, args, force, dryRun, result)
	} else {
		err = mcpInstallByFile(client, server, configPath, command, args, force, dryRun, result)
	}
	if err != nil {
		return err
	}
	mcpInstallUndo(client, server, command, args, result)
	return mcpInstallReport(cmd, client, result)
}

// mcpInstallUndo says how to take back what this run changed, and nothing
// for a preview or a run that changed nothing. Uninstalling a replacement
// would remove the server, not bring back the one it replaced.
func mcpInstallUndo(client mcpClient, server, command string, args []string, result map[string]interface{}) {
	if changed, _ := result["changed"].(bool); !changed {
		return
	}
	if result["replaced"] != true {
		if mcpMatchesLocalInstall(command, args) {
			file, _ := result["file"].(string)
			if client.id == "codex" {
				if path, err := client.currentCodexFile(); err != nil || path != client.codexFile || path == "" {
					return
				}
				file = client.codexUndoTarget()
			}
			result["undo"] = mcpUndoLine(client, server, file, command, args)
		}
		return
	}
	if backup, ok := result["backup"].(string); ok {
		result["restore"] = fmt.Sprintf("copy %s back over %s to bring back the server it replaced", backup, result["file"])
		return
	}
	result["restore"] = fmt.Sprintf("the server %s had as %q was replaced and no copy of it was kept; set it up again in %s", client.name, server, client.name)
}

// mcpInstallProfile resolves the profile the server will be pinned to and,
// unless skipped, asks its install who the key acts as: an app set up
// against a profile that cannot connect fails on every question later, far
// from the cause.
func mcpInstallProfile(skipCheck bool) (string, string, error) {
	if err := refuseEnvForPinnedProfile(profileName, "The AI app's server"); err != nil {
		return "", "", err
	}
	p, name, err := configpkg.LoadProfileWithName(profileName)
	if err != nil {
		hint := "Set one up with `p202 config set-url <install address>` and `p202 config set-key <API key>`, or pass --profile."
		if profileName != "" {
			hint = "`p202 config list-profiles` lists them; pass --profile <name>."
		}
		return "", "", withHint(fmt.Errorf("the AI app needs an install to talk to: %w", err), "%s", hint)
	}
	if name == "" {
		return "", "", validationError("no profile is active, and the app's server is pinned to one by name").
			WithHint("`p202 config list-profiles` lists them; pass --profile <name>.")
	}
	if err := p.Validate(); err != nil {
		return "", "", withHint(fmt.Errorf("profile %q cannot connect yet: %w", name, err),
			"Set its address and key with `p202 config set-url` and `p202 config set-key`.")
	}
	if skipCheck {
		return name, "", nil
	}
	c, err := api.NewFromProfile(name)
	if err != nil {
		return "", "", err
	}
	who, err := fetchPrincipal(c)
	if err == nil && api.IsRedirected(c.CapabilitiesError()) {
		return "", "", validationError("profile %q answers only through a redirect, and the app's writes are never sent through one", name).
			WithHint("Set the profile URL to the installation's final address with `p202 config set-url`, then install again.")
	}
	switch {
	case err == nil:
		return name, fmt.Sprintf("%s answers; the key acts as user %d", mcpShownAddress(p.URL), who.UserID), nil
	case errors.Is(err, errNoPrincipal):
		return name, mcpShownAddress(p.URL) + " answers and accepts the key", nil
	}
	return "", "", (&CLIError{
		Category: api.ErrorCategory(err),
		ExitCode: exitCodeForError(err),
		Message:  fmt.Sprintf("profile %q could not connect to its Prosper202 install", name),
		Cause:    err,
	}).WithHint("Check the profile's address and API key, or pass --skip-check to write the setup anyway.")
}

// mcpShownAddress is the install's address without what a URL can carry
// secretly (user info, a query, a fragment).
func mcpShownAddress(raw string) string {
	u, err := url.Parse(raw)
	if err != nil || u.Host == "" {
		return "the install"
	}
	shown := url.URL{Scheme: u.Scheme, Host: u.Host, Path: u.Path}
	return strings.TrimRight(shown.String(), "/")
}

// mcpInstallCommandPath is the p202 the app will start. The one on PATH is
// preferred when it is this program, since a package manager's link keeps
// working across upgrades where the file it points at does not.
func mcpInstallCommandPath(given string) (string, error) {
	if given != "" {
		if !filepath.IsAbs(given) {
			return "", validationError("--command %q is not an absolute path; the app starts it from its own folder", given).
				WithHint("Pass the full path, e.g. --command \"$(command -v p202)\".")
		}
		info, err := os.Stat(given)
		if err != nil || !info.Mode().IsRegular() {
			return "", validationError("--command %q is not a file", given)
		}
		if mcpInstallGOOS != "windows" && info.Mode().Perm()&0o111 == 0 {
			return "", validationError("--command %q is not executable, so the app could not start it", given).
				WithHint("Pass the path of an installed p202 (`command -v p202`), or make this one executable with `chmod +x`.")
		}
		return given, nil
	}
	exe, err := os.Executable()
	if err != nil {
		return "", fmt.Errorf("finding this p202's own path: %w", err)
	}
	exeInfo, err := os.Stat(exe)
	if err != nil {
		return "", fmt.Errorf("reading %s: %w", exe, err)
	}
	if onPath, err := mcpInstallLookPath("p202"); err == nil {
		if abs, err := filepath.Abs(onPath); err == nil {
			if info, err := os.Stat(abs); err == nil && os.SameFile(info, exeInfo) {
				return abs, nil
			}
		}
	}
	if mcpTemporaryBuild(exe) {
		return "", validationError("this p202 is a temporary build (%s), which is gone once it exits", exe).
			WithHint("Install p202 and run its `mcp install`, or pass --command <path to an installed p202>.")
	}
	return exe, nil
}

func mcpTemporaryBuild(exe string) bool {
	if strings.Contains(filepath.ToSlash(exe), "/go-build") {
		return true
	}
	tmp, err := filepath.EvalSymlinks(os.TempDir())
	if err != nil {
		tmp = os.TempDir()
	}
	real, err := filepath.EvalSymlinks(exe)
	if err != nil {
		real = exe
	}
	rel, err := filepath.Rel(tmp, real)
	return err == nil && !strings.HasPrefix(rel, "..")
}

// mcpServerArgs is what the app passes to p202: the profile by name, then
// the access the server is started with.
func mcpServerArgs(profile, access string) []string {
	args := []string{"--profile=" + profile}
	switch access {
	case "staged":
		return append(args, "--staged", "mcp")
	case "full":
		return append(args, "mcp")
	}
	return append(args, "mcp", "--read-only")
}

func mcpUninstallArgs(client mcpClient, server, file string) []string {
	args := []string{"mcp", "uninstall", "--client", client.id}
	if server != "prosper202" {
		args = append(args, "--name", server)
	}
	if file != "" && client.program == "" {
		args = append(args, "--config", file)
	}
	return args
}

// mcpUndoLine pins a successful install to its verified registration. Use
// the resolved path for file-backed apps, even when the default was selected.
func mcpUndoLine(client mcpClient, server, file, command string, installedArgs []string) string {
	args := append(mcpUninstallArgs(client, server, file), "--expected-install",
		mcpUndoFingerprint(client.id, server, file, command, installedArgs))
	return shellLine("p202", args)
}

func mcpUndoFingerprint(client, server, file, command string, args []string) string {
	// NUL cannot appear in a file path or the installed process's arguments.
	fields := append([]string{client, server, file, command}, args...)
	return fmt.Sprintf("%x", sha256.Sum256([]byte(strings.Join(fields, "\x00"))))
}

func mcpCheckUndo(expected string, client mcpClient, server, file string, found mcpFound) error {
	if expected == "" {
		return nil
	}
	if !found.known || !mcpMatchesLocalInstall(found.command, found.args) ||
		mcpUndoFingerprint(client.id, server, file, found.command, found.args) != expected {
		preview := shellLine("p202", append(mcpUninstallArgs(client, server, file), "--dry-run"))
		return validationError("this Undo no longer matches %s's installed server %q. Nothing was changed", client.name, server).
			WithHint("Inspect the current registration in %s, or preview its removal with `%s`.", client.name, preview)
	}
	return nil
}

func mcpInstallByProgram(client mcpClient, server, command string, args []string, force, dryRun bool, result map[string]interface{}) error {
	program, err := mcpInstallLookPath(client.program)
	if err != nil {
		return validationError("%s's command `%s` is not on PATH, and %s is set up through it", client.name, client.program, client.name).
			WithHint("Install %s (or put `%s` on PATH) and run this again.", client.name, client.program)
	}
	found, err := mcpLookup(client, program, server)
	if err != nil {
		return err
	}
	if client.id == "codex" {
		result["scope"] = "global"
	}
	if found.present {
		if client.id == "codex" && found.otherScope {
			return validationError("Codex already has a server named %q outside its global user config", server).
				WithHint("Use --name <other> or manage the existing server in Codex. This command installs in global user config.")
		}
		if mcpSameServer(found, command, args) {
			result["changed"] = false
			result["note"] = fmt.Sprintf("%s already has this registration as %q", client.name, server)
			if found.unhealthy {
				result["warning"] = "Claude Code reports that this registration is not connected. Check its MCP settings."
				result["next"] = fmt.Sprintf("Run `%s` and verify that the server connects.", shellLine(client.program, client.get(server)))
				delete(result, "ask")
			}
			return nil
		}
		if client.addRefuses {
			return validationError("%s already has a server named %q", client.name, server).
				WithHint("Choose --name <other> to keep the existing registration, or manage it in %s before installing again.", client.name)
		}
		if !force {
			if client.id == "codex" {
				return validationError("Codex already has a different global user server named %q", server).
					WithHint("Inspect the entry in Codex's global config.toml. Use --force to replace that entry or --name <other> to keep it.")
			}
			what := "a different server"
			if !found.known {
				what = "a server"
			}
			getCommand := shellLine(client.program, client.get(server))
			conflict := validationError("%s already has %s named %q", client.name, what, server)
			if client.id == "codex" {
				return conflict.WithHint("--force replaces the global entry; --name <other> adds this one beside it. Run `%s` outside a project to inspect it.", getCommand)
			}
			return conflict.WithHint("--force replaces it; --name <other> adds this one beside it. `%s` shows it.", getCommand)
		}
		result["replaced"] = true
	}
	addArgs := client.add(server, command, args)
	result["runs"] = shellLine(client.program, addArgs)
	if dryRun {
		result["changed"] = false
		return nil
	}
	_, _, err = client.run(program, addArgs...)
	if err != nil {
		return &CLIError{Category: "validation", ExitCode: ExitValidation,
			Message: fmt.Sprintf("`%s` failed%s", shellLine(client.program, addArgs), mcpProgramStatus(err)), Cause: err,
			Hint: fmt.Sprintf("Check the %s configuration and retry. `%s mcp list` lists its servers.", client.name, client.program)}
	}
	result["changed"] = true
	return nil
}

// Native client diagnostics can echo private values from the app's config.
func mcpProgramStatus(err error) string {
	var exit *osexec.ExitError
	if errors.As(err, &exit) {
		return fmt.Sprintf(" (exit status %d)", exit.ExitCode())
	}
	return ""
}

// mcpFound is what an app's own command shows of a server of a name.
type mcpFound struct {
	present bool
	// known is whether its command and arguments could be read and the entry
	// holds nothing else install would not write (environment, cwd, headers).
	known   bool
	command string
	args    []string
	// otherScope is a registration outside the scope add and remove address.
	otherScope bool
	unhealthy  bool
}

// mcpMissingServer recognizes a native client's explicit absence for the
// requested name. Failed or unreadable inspection leaves registrations alone.
func mcpMissingServer(client mcpClient, server string, out, warn []byte) bool {
	stdout, stderr := strings.TrimSpace(string(out)), strings.TrimSpace(string(warn))
	if client.id == "claude-code" {
		return stderr == "" && stdout == fmt.Sprintf("No MCP server named %q. Run `claude mcp add` to add one.", server)
	}
	missing := fmt.Sprintf("No MCP server named '%s' found.", server)
	return stdout == "" && (stderr == missing || stderr == "Error: "+missing)
}

func mcpLookup(client mcpClient, program, server string) (mcpFound, error) {
	effective, err := mcpLookupProgram(client, program, server)
	if err != nil || client.id != "codex" {
		return effective, err
	}
	// Codex's effective output also includes project and profile settings.
	// Native add/remove edit the base user file. Inspect that exact entry.
	global, err := mcpCodexReadUser(client.codexFile, server)
	if err != nil {
		return mcpFound{}, err
	}
	global.otherScope = effective.present && !global.present
	global.present = global.present || effective.present
	global.known = global.known && mcpSameServer(effective, global.command, global.args)
	return global, nil
}

func mcpLookupProgram(client mcpClient, program, server string) (mcpFound, error) {
	getArgs := client.get(server)
	out, warn, err := client.run(program, getArgs...)
	if err != nil {
		if mcpMissingServer(client, server, out, warn) {
			return mcpFound{}, nil
		}
		return mcpFound{}, &CLIError{Category: "validation", ExitCode: ExitValidation, Cause: err,
			Message: fmt.Sprintf("could not read %s's servers: `%s` failed%s", client.name, shellLine(client.program, getArgs), mcpProgramStatus(err)),
			Hint:    fmt.Sprintf("Fix what `%s` reports and run this again; nothing was changed.", client.program)}
	}
	found := client.read(out)
	found.present = true
	return found, nil
}

// mcpSameServer checks the command and the ordered arguments as reported.
func mcpSameServer(found mcpFound, command string, args []string) bool {
	return found.known && found.command == command && equalStrings(found.args, args)
}

// resolveCodex pins the native commands and the TOML inspection to one
// global user config for the duration of this invocation.
func (client *mcpClient) resolveCodex() error {
	if client.id != "codex" {
		return nil
	}
	given := mcpInstallGetenv("CODEX_HOME")
	if given == "" {
		userHome, err := os.UserHomeDir()
		if err != nil || !filepath.IsAbs(userHome) {
			return validationError("could not locate Codex's global user config").
				WithHint("Set CODEX_HOME to the absolute path of your Codex configuration directory.")
		}
		userHome, err = filepath.EvalSymlinks(userHome)
		if err != nil {
			return validationError("could not resolve the home folder for Codex's global user config").
				WithHint("Set CODEX_HOME to the absolute path of your Codex configuration directory.")
		}
		given = filepath.Join(userHome, ".codex")
		client.newCodexHome = true
	}
	home, err := filepath.EvalSymlinks(given)
	if client.newCodexHome && errors.Is(err, fs.ErrNotExist) {
		home, err = mcpResolveConfigPath(given)
	} else {
		client.newCodexHome = false
	}
	if err != nil {
		return validationError("could not resolve the CODEX_HOME directory").
			WithHint("Set CODEX_HOME to an existing Codex configuration directory.")
	}
	home, err = filepath.Abs(home)
	if err != nil {
		return validationError("could not verify the CODEX_HOME path").
			WithHint("Set CODEX_HOME to the resolved absolute path of your Codex configuration directory.")
	}
	client.codexHome = home
	client.codexFile, err = client.currentCodexFile()
	return err
}

func (client mcpClient) currentCodexFile() (string, error) {
	info, err := os.Stat(client.codexHome)
	path := filepath.Join(client.codexHome, "config.toml")
	if client.newCodexHome && errors.Is(err, fs.ErrNotExist) {
		return path, nil
	}
	if err != nil || !info.IsDir() {
		return "", validationError("CODEX_HOME does not point to a directory").
			WithHint("Set CODEX_HOME to an existing Codex configuration directory.")
	}
	return mcpResolveConfigPath(path)
}

func (client mcpClient) codexUndoTarget() string {
	if client.id != "codex" || client.codexFile == "" {
		return ""
	}
	return client.codexHome + "\x00" + client.codexFile
}

// mcpReadCodexUser reads the resolved base user config that Codex's native
// add and remove commands edit. Only the selected server is used.
func mcpReadCodexUser(path, server string) (mcpFound, error) {
	unreadable := func() (mcpFound, error) {
		// TOML decoder diagnostics can include private config values.
		return mcpFound{}, validationError("could not inspect Codex's global user config at %s", path).
			WithHint("Check that Codex can open and parse this file, then retry. Nothing was changed.")
	}
	info, err := os.Lstat(path)
	if errors.Is(err, os.ErrNotExist) {
		return mcpFound{}, nil
	}
	if err != nil {
		return unreadable()
	}
	if info.Mode()&os.ModeSymlink != 0 {
		info, err = os.Stat(path)
	}
	if err != nil || !info.Mode().IsRegular() {
		return unreadable()
	}
	raw, err := os.ReadFile(path)
	if err != nil {
		return unreadable()
	}
	var config map[string]any
	if toml.Unmarshal(raw, &config) != nil {
		return unreadable()
	}
	servers, exists := config["mcp_servers"]
	if !exists {
		return mcpFound{}, nil
	}
	registry, ok := servers.(map[string]any)
	if !ok {
		return unreadable()
	}
	entry, exists := registry[server]
	if !exists {
		return mcpFound{}, nil
	}
	fields, ok := entry.(map[string]any)
	if !ok {
		return unreadable()
	}
	return mcpCodexUserEntry(fields), nil
}

func mcpCodexUserEntry(fields map[string]any) mcpFound {
	found := mcpFound{present: true}
	for key, value := range fields {
		switch key {
		case "command":
			found.command, _ = value.(string)
		case "args":
			args, ok := value.([]any)
			if !ok {
				return found
			}
			for _, arg := range args {
				s, ok := arg.(string)
				if !ok {
					return found
				}
				found.args = append(found.args, s)
			}
		case "enabled":
			if value != true {
				return found
			}
		case "required":
			if value != false {
				return found
			}
		case "env":
			if env, ok := value.(map[string]any); !ok || len(env) != 0 {
				return found
			}
		case "env_vars":
			if env, ok := value.([]any); !ok || len(env) != 0 {
				return found
			}
		default:
			return found
		}
	}
	found.known = found.command != "" && len(found.args) > 0
	return found
}

// mcpReadCodexGet reads `codex mcp get --json`.
// A key other than the ones install writes must be empty for the entry to
// count as install's own.
func mcpReadCodexGet(out []byte) mcpFound {
	var top map[string]json.RawMessage
	if json.Unmarshal(out, &top) != nil {
		return mcpFound{}
	}
	var transport map[string]json.RawMessage
	if json.Unmarshal(top["transport"], &transport) != nil {
		return mcpFound{}
	}
	for k, v := range top {
		enabled := k == "enabled" && string(bytes.TrimSpace(v)) == "true"
		if k != "name" && k != "transport" && !enabled && !mcpEmptyJSON(v) {
			return mcpFound{}
		}
	}
	var typ, command string
	var args []string
	for k, v := range transport {
		var err error
		switch k {
		case "type":
			err = json.Unmarshal(v, &typ)
		case "command":
			err = json.Unmarshal(v, &command)
		case "args":
			err = json.Unmarshal(v, &args)
		default:
			if !mcpEmptyJSON(v) {
				return mcpFound{}
			}
		}
		if err != nil {
			return mcpFound{}
		}
	}
	if typ != "stdio" || command == "" {
		return mcpFound{}
	}
	return mcpFound{known: true, command: command, args: args}
}

func mcpEmptyJSON(v json.RawMessage) bool {
	switch string(bytes.TrimSpace(v)) {
	case "null", "{}", "[]", `""`:
		return true
	}
	return false
}

// mcpReadClaudeGet reads `claude mcp get`, which has no JSON form: its
// "Command:" and "Args:" lines.
// Any line besides the server's name, the removal hint and the fields install
// writes (an environment, headers) makes the entry unknown.
func mcpReadClaudeGet(out []byte) mcpFound {
	var command string
	var args []string
	var scoped, userScope, stdio, extra, unhealthy bool
	lines := strings.Split(string(out), "\n")
	for i, line := range lines {
		line = strings.TrimSpace(line)
		switch {
		case line == "" || (i == 0 && strings.HasSuffix(line, ":")) || strings.HasPrefix(line, "To remove this server, run: "):
		case strings.HasPrefix(line, "Command: "):
			command = strings.TrimSpace(strings.TrimPrefix(line, "Command: "))
		case strings.HasPrefix(line, "Args: "):
			args = strings.Fields(strings.TrimPrefix(line, "Args: "))
		case strings.HasPrefix(line, "Scope: "):
			scoped = true
			userScope = strings.HasPrefix(line, "Scope: User config")
		case strings.HasPrefix(line, "Type: "):
			stdio = line == "Type: stdio"
		case strings.HasPrefix(line, "Status: "):
			status := strings.TrimPrefix(line, "Status: ")
			unhealthy = unhealthy || status != "✓ Connected" && status != "Connected"
		case strings.HasPrefix(line, "Issue: "):
			unhealthy = true
		default:
			extra = true
		}
	}
	return mcpFound{known: command != "" && userScope && stdio && !extra, command: command, args: args, otherScope: !scoped || !userScope, unhealthy: unhealthy}
}

// mcpMatchesLocalInstall checks the running p202's identity and an exact
// install argument list. A different executable needs explicit approval.
func mcpMatchesLocalInstall(command string, args []string) bool {
	if !filepath.IsAbs(command) || len(args) < 2 {
		return false
	}
	profile, ok := strings.CutPrefix(args[0], "--profile=")
	validProfile, err := normalizeProfileName(profile)
	if !ok || err != nil || profile != validProfile {
		return false
	}
	for _, access := range mcpAccessLevels {
		if equalStrings(args, mcpServerArgs(profile, access)) {
			self, err := mcpUninstallExecutable()
			if err != nil {
				return false
			}
			selfInfo, selfErr := os.Stat(self)
			cmdInfo, cmdErr := os.Stat(command)
			return selfErr == nil && cmdErr == nil && os.SameFile(selfInfo, cmdInfo)
		}
	}
	return false
}

func equalStrings(a, b []string) bool {
	if len(a) != len(b) {
		return false
	}
	for i := range a {
		if a[i] != b[i] {
			return false
		}
	}
	return true
}

// mcpReadFileEntry reads a server in an app's JSON file as install writes
// it: a command, its arguments, and a type that is absent or "stdio" (the
// apps' default). Any other key (env, cwd, url) makes ok false.
func mcpReadFileEntry(raw json.RawMessage) (command string, args []string, ok bool) {
	var fields map[string]json.RawMessage
	if json.Unmarshal(raw, &fields) != nil || fields == nil {
		return "", nil, false
	}
	var typ string
	for k, v := range fields {
		var err error
		switch k {
		case "type":
			err = json.Unmarshal(v, &typ)
		case "command":
			err = json.Unmarshal(v, &command)
		case "args":
			err = json.Unmarshal(v, &args)
		default:
			return "", nil, false
		}
		if err != nil {
			return "", nil, false
		}
	}
	return command, args, command != "" && (typ == "" || typ == "stdio")
}

// mcpServerEntry is one server in an app's JSON file.
type mcpServerEntry struct {
	Type    string   `json:"type,omitempty"`
	Command string   `json:"command"`
	Args    []string `json:"args"`
}

// mcpConfigFile is an app's JSON file as read: its top-level keys and its
// servers, each kept as written.
type mcpConfigFile struct {
	selected string
	path     string
	exists   bool
	mode     fs.FileMode
	original []byte
	top      map[string]json.RawMessage
	servers  map[string]json.RawMessage
}

func mcpLocateConfig(client mcpClient, given string) (string, error) {
	if given != "" {
		// Keep the link and parent components for filesystem resolution and
		// the recheck before writing. filepath.Abs would collapse them first.
		if !filepath.IsAbs(given) {
			wd, err := os.Getwd()
			if err != nil {
				return "", fmt.Errorf("resolving --config: %w", err)
			}
			if filepath.VolumeName(given) != "" || os.IsPathSeparator(given[0]) {
				return "", validationError("--config must use an absolute path or a path relative to this directory")
			}
			given = wd + string(os.PathSeparator) + given
		}
		dir, _ := filepath.Split(given)
		if _, err := os.Stat(dir); err != nil {
			return "", validationError("--config %q is in a folder that is not there", given)
		}
		return given, nil
	}
	home, err := os.UserHomeDir()
	if err != nil {
		return "", fmt.Errorf("finding your home folder: %w", err)
	}
	appData := os.Getenv("APPDATA")
	if mcpInstallGOOS == "windows" && appData == "" {
		return "", validationError("APPDATA is not set, and %s keeps its settings under it", client.name).
			WithHint("Pass --config <path to %s's config file>.", client.name)
	}
	path, dir := client.file(mcpInstallGOOS, home, appData)
	if _, err := os.Stat(dir); err != nil {
		return "", validationError("%s's settings folder %s is not there: is %s installed on this computer?", client.name, dir, client.name).
			WithHint("Install %s and open it once, or pass --config <path to its config file>.", client.name)
	}
	return path, nil
}

func mcpResolveConfigPath(path string) (string, error) {
	// Resolve existing links. A nonexistent file can be created, but a broken
	// link must never be replaced, and linked directories must share one lock.
	real, err := filepath.EvalSymlinks(path)
	if err == nil {
		return real, nil
	}
	if errors.Is(err, fs.ErrNotExist) {
		if _, statErr := os.Lstat(path); errors.Is(statErr, fs.ErrNotExist) {
			parent, file := filepath.Split(path)
			if dir, dirErr := filepath.EvalSymlinks(parent); dirErr == nil {
				return filepath.Join(dir, file), nil
			}
		}
	}
	return "", withHint(fmt.Errorf("resolving %s: %w", path, err), "Check that the config path and its links point to the expected file.")
}

func mcpReadConfig(selected string) (*mcpConfigFile, error) {
	path, err := mcpResolveConfigPath(selected)
	if err != nil {
		return nil, err
	}
	f := &mcpConfigFile{selected: selected, path: path, mode: 0o600, top: map[string]json.RawMessage{}, servers: map[string]json.RawMessage{}}
	info, err := os.Lstat(path)
	if errors.Is(err, fs.ErrNotExist) {
		return f, nil
	}
	if err != nil {
		return nil, fmt.Errorf("reading %s: %w", path, err)
	}
	if !info.Mode().IsRegular() {
		return nil, validationError("%s is not a regular config file", path)
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("reading %s: %w", path, err)
	}
	f.exists, f.mode, f.original = true, info.Mode().Perm(), data
	if len(bytes.TrimSpace(data)) == 0 {
		return f, nil
	}
	if err := json.Unmarshal(data, &f.top); err != nil || f.top == nil {
		return nil, validationError("%s is not a JSON object, so it was left as it is", path).
			WithHint("Fix the file (a comment or a trailing comma is enough to stop a JSON reader), or pass --config <another file>.")
	}
	if raw, ok := f.top["mcpServers"]; ok && string(bytes.TrimSpace(raw)) != "null" {
		if err := json.Unmarshal(raw, &f.servers); err != nil || f.servers == nil {
			return nil, validationError("%s has an \"mcpServers\" that is not an object, so it was left as it is", path)
		}
	}
	return f, nil
}

// write saves the file with servers in place, after copying the file as it
// was beside itself; the copy's path is returned ("" for a new file).
func (f *mcpConfigFile) write() (string, error) {
	// Every value is encoded without HTML escaping, so a "<" or "&" another
	// server's settings hold is written back as it was, not as \u003c.
	var servers bytes.Buffer
	senc := json.NewEncoder(&servers)
	senc.SetEscapeHTML(false)
	if err := senc.Encode(f.servers); err != nil {
		return "", fmt.Errorf("encoding the servers: %w", err)
	}
	f.top["mcpServers"] = bytes.TrimSpace(servers.Bytes())
	var buf bytes.Buffer
	enc := json.NewEncoder(&buf)
	enc.SetEscapeHTML(false)
	enc.SetIndent("", "  ")
	if err := enc.Encode(f.top); err != nil {
		return "", fmt.Errorf("encoding %s: %w", f.path, err)
	}
	lock, err := atomicfile.TryLock(f.path + ".p202.lock")
	if err != nil {
		return "", withHint(fmt.Errorf("locking %s: %w", f.path, err), "Wait for the other config update to finish, then retry.")
	}
	defer atomicfile.Unlock(lock)

	if err := f.confirmUnchanged(); err != nil {
		return "", err
	}
	backup := ""
	if f.exists {
		backup, err = mcpWriteBackup(f.path, f.original)
		if err != nil {
			return "", err
		}
		if err := f.confirmUnchanged(); err != nil {
			return "", err
		}
	}
	if err := atomicfile.Write(f.path, buf.Bytes(), f.mode); err != nil {
		return "", err
	}
	return backup, nil
}

// confirmUnchanged also detects edits by apps that do not take our lock.
func (f *mcpConfigFile) confirmUnchanged() error {
	resolved, err := mcpResolveConfigPath(f.selected)
	if err != nil {
		return err
	}
	if resolved != f.path {
		return validationError("%s changed which config file it points to", f.selected).
			WithHint("Check the settings link and retry with the intended file.")
	}
	info, err := os.Lstat(f.path)
	if errors.Is(err, fs.ErrNotExist) && !f.exists {
		return nil
	}
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return fmt.Errorf("checking %s: %w", f.path, err)
	}
	if err == nil && f.exists && info.Mode().IsRegular() && info.Mode().Perm() == f.mode {
		data, readErr := os.ReadFile(f.path)
		if readErr == nil && bytes.Equal(data, f.original) {
			return nil
		}
	}
	return validationError("%s changed while Prosper202 was reading it", f.path).
		WithHint("Run the command again to read the file's current settings.")
}

// mcpWriteBackup reserves a private file without replacing an existing copy.
// It flushes the complete snapshot before the live config can change.
func mcpWriteBackup(path string, snapshot []byte) (string, error) {
	base := path + ".before-p202-" + mcpInstallNow().Format("20060102-150405")
	for i := 1; i < 100; i++ {
		candidate := base
		if i > 1 {
			candidate = fmt.Sprintf("%s-%d", base, i)
		}
		file, err := os.OpenFile(candidate, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
		if errors.Is(err, fs.ErrExist) {
			continue
		}
		if err != nil {
			return "", fmt.Errorf("creating %s: %w", candidate, err)
		}
		_, writeErr := file.Write(snapshot)
		if err := errors.Join(writeErr, file.Sync(), file.Close()); err != nil {
			_ = os.Remove(candidate)
			return "", fmt.Errorf("copying %s before changing it: %w", path, err)
		}
		return candidate, nil
	}
	return "", fmt.Errorf("could not find a free name for a copy of %s; remove some of its .before-p202 copies", path)
}

func mcpInstallByFile(client mcpClient, server, configPath, command string, args []string, force, dryRun bool, result map[string]interface{}) error {
	path, err := mcpLocateConfig(client, configPath)
	if err != nil {
		return err
	}
	f, err := mcpReadConfig(path)
	if err != nil {
		return err
	}
	result["file"] = f.path
	entry := mcpServerEntry{Command: command, Args: args}
	if client.typed {
		entry.Type = "stdio"
	}
	if raw, ok := f.servers[server]; ok {
		if haveCommand, haveArgs, ok := mcpReadFileEntry(raw); ok && haveCommand == command && equalStrings(haveArgs, args) {
			result["changed"] = false
			result["note"] = fmt.Sprintf("%s already starts this server as %q", client.name, server)
			return nil
		}
		if !force {
			return validationError("%s already has a different server named %q in %s", client.name, server, f.path).
				WithHint("--force replaces it; --name <other> adds this one beside it.")
		}
		result["replaced"] = true
	}
	encoded, err := json.Marshal(entry)
	if err != nil {
		return fmt.Errorf("encoding the server entry: %w", err)
	}
	result["entry"] = json.RawMessage(encoded)
	if dryRun {
		result["changed"] = false
		return nil
	}
	f.servers[server] = encoded
	backup, err := f.write()
	if err != nil {
		return err
	}
	result["changed"] = true
	if backup != "" {
		result["backup"] = backup
	}
	return nil
}

func runMCPUninstall(cmd *cobra.Command, _ []string) error {
	client, server, configPath, err := mcpInstallTarget(cmd)
	if err != nil {
		return err
	}
	if api.StagedMode() {
		return validationError("--staged cannot stage `mcp uninstall`: it changes the app's settings, not the install").
			WithHint("Run `p202 mcp uninstall --client %s --dry-run` to see what it would remove.", client.id)
	}
	dryRun, _ := cmd.Flags().GetBool("dry-run")
	force, _ := cmd.Flags().GetBool("force")
	expected, _ := cmd.Flags().GetString("expected-install")
	if cmd.Flags().Changed("expected-install") && (force || !mcpUndoFingerprintPattern.MatchString(expected)) {
		preview := shellLine("p202", append(mcpUninstallArgs(client, server, configPath), "--dry-run"))
		return validationError("the generated Undo needs its original --expected-install value and cannot use --force").
			WithHint("Use the original Undo command, or preview removal with `%s`.", preview)
	}
	if err := client.resolveCodex(); err != nil {
		return err
	}
	result := map[string]interface{}{"client": client.id, "name": server, "dry_run": dryRun}
	if client.id == "codex" {
		result["scope"] = "global"
	}
	if client.program != "" {
		program, err := mcpInstallLookPath(client.program)
		if err != nil {
			return validationError("%s's command `%s` is not on PATH, and %s's servers are removed through it", client.name, client.program, client.name).
				WithHint("Put `%s` on PATH and run this again.", client.program)
		}
		removeArgs := client.remove(server)
		result["runs"] = shellLine(client.program, removeArgs)
		result["changed"] = false
		// Codex's remove answers success for a name it does not have, and
		// Claude Code's fails; neither says what it removed.
		found, err := mcpLookup(client, program, server)
		if err != nil {
			return err
		}
		if !found.present || (client.id == "codex" && found.otherScope) {
			delete(result, "runs")
			if client.id == "codex" {
				result["note"] = fmt.Sprintf("Codex has no global user server named %q; nothing was changed", server)
			} else {
				result["note"] = fmt.Sprintf("%s has no server named %q; nothing was changed", client.name, server)
			}
			return mcpUninstallReport(cmd, client, result)
		}
		if found.otherScope {
			return validationError("%s's server %q is not in its user scope, where install adds it and uninstall removes it; nothing was changed", client.name, server).
				WithHint("`%s` shows where it is; manage it in %s.", shellLine(client.program, client.get(server)), client.name)
		}
		if err := mcpCheckUndo(expected, client, server, client.codexUndoTarget(), found); err != nil {
			return err
		}
		if !force && (!found.known || !mcpMatchesLocalInstall(found.command, found.args)) {
			if client.id == "codex" {
				return validationError("Codex's global user server %q could not be verified as a registration of this p202", server).
					WithHint("Inspect the entry in Codex's global config.toml before removing it with --force.")
			}
			return validationError("%s's server %q could not be verified as a registration of this p202", client.name, server).
				WithHint("`%s` shows it; --force removes it anyway.", shellLine(client.program, client.get(server)))
		}
		if !dryRun {
			_, _, err := client.run(program, removeArgs...)
			if err != nil {
				return &CLIError{Category: "validation", ExitCode: ExitValidation, Cause: err,
					Message: fmt.Sprintf("`%s` failed%s", shellLine(client.program, removeArgs), mcpProgramStatus(err)),
					Hint:    fmt.Sprintf("`%s mcp list` shows the servers %s has.", client.program, client.name)}
			}
			result["changed"] = true
		}
		return mcpUninstallReport(cmd, client, result)
	}
	path, err := mcpLocateConfig(client, configPath)
	if err != nil {
		return err
	}
	f, err := mcpReadConfig(path)
	if err != nil {
		return err
	}
	result["file"] = f.path
	result["changed"] = false
	raw, ok := f.servers[server]
	if !ok {
		result["note"] = fmt.Sprintf("%s has no server named %q; nothing was changed", client.name, server)
		return mcpUninstallReport(cmd, client, result)
	}
	haveCommand, haveArgs, known := mcpReadFileEntry(raw)
	if err := mcpCheckUndo(expected, client, server, f.path, mcpFound{known: known, command: haveCommand, args: haveArgs}); err != nil {
		return err
	}
	if !force && (!known || !mcpMatchesLocalInstall(haveCommand, haveArgs)) {
		return validationError("%s's server %q in %s could not be verified as a registration of this p202 (other settings, or another command or arguments)", client.name, server, f.path).
			WithHint("Inspect the entry before removing it with --force.")
	}
	if !dryRun {
		delete(f.servers, server)
		backup, err := f.write()
		if err != nil {
			return err
		}
		result["changed"] = true
		if backup != "" {
			result["backup"] = backup
		}
	}
	return mcpUninstallReport(cmd, client, result)
}

func mcpInstallReport(cmd *cobra.Command, client mcpClient, result map[string]interface{}) error {
	if jsonOutput || ndjsonOutput {
		return mcpRenderResult(result)
	}
	w := cmd.OutOrStdout()
	access, _ := result["access"].(string)
	dryRun, _ := result["dry_run"].(bool)
	changed, _ := result["changed"].(bool)
	if c, ok := result["connection"].(string); ok {
		fmt.Fprintf(w, "Checked profile %q: %s.\n", result["profile"], c)
	}
	switch {
	case dryRun:
		fmt.Fprintf(w, "Dry run: %s would be set up with %s access; nothing was changed.\n", client.name, access)
	case !changed:
		fmt.Fprintf(w, "%v; nothing was changed.\n", result["note"])
	default:
		fmt.Fprintf(w, "%s is set up to use Prosper202 with %s access.\n", client.name, access)
	}
	if warning, ok := result["warning"].(string); ok {
		fmt.Fprintln(w, warning)
	}
	if result["replaced"] == true {
		if dryRun {
			fmt.Fprintln(w, "  The existing server would be replaced.")
		} else {
			fmt.Fprintln(w, "  The existing server was replaced.")
		}
	}
	if line, ok := result["runs"].(string); ok {
		fmt.Fprintf(w, "  Command: %s\n", line)
	}
	if file, ok := result["file"].(string); ok {
		if entry, ok := result["entry"].(json.RawMessage); ok {
			fmt.Fprintf(w, "  File:    %s\n  Server:  %q: %s\n", file, result["name"], entry)
		} else {
			fmt.Fprintf(w, "  File:    %s\n", file)
		}
	}
	if backup, ok := result["backup"].(string); ok {
		fmt.Fprintf(w, "  Copy of the file as it was: %s\n", backup)
	}
	if access == "full" {
		fmt.Fprintf(w, "  With full access, a write runs as soon as %s's approval prompt is answered.\n  A delete still waits for you: approve it on Account › Proposed changes, or with `p202 change apply <id>`.\n", client.name)
	}
	if !dryRun {
		if next, ok := result["next"].(string); ok {
			fmt.Fprintf(w, "Next: %s\n", next)
		}
		if ask, ok := result["ask"].(string); ok {
			fmt.Fprintf(w, "Then ask it: %q\n", ask)
		}
	}
	if undo, ok := result["undo"].(string); ok {
		fmt.Fprintf(w, "Undo: %s\n", undo)
	}
	if restore, ok := result["restore"].(string); ok {
		fmt.Fprintf(w, "Restore: %s\n", restore)
	}
	return nil
}

func mcpUninstallReport(cmd *cobra.Command, client mcpClient, result map[string]interface{}) error {
	if jsonOutput || ndjsonOutput {
		return mcpRenderResult(result)
	}
	w := cmd.OutOrStdout()
	dryRun, _ := result["dry_run"].(bool)
	changed, _ := result["changed"].(bool)
	switch {
	case result["note"] != nil:
		fmt.Fprintf(w, "%v.\n", result["note"])
	case dryRun && client.id == "codex":
		fmt.Fprintf(w, "Dry run: server %q would be removed from Codex's global user config. Nothing was changed.\n", result["name"])
	case dryRun:
		fmt.Fprintf(w, "Dry run: %s's server %q would be removed; nothing was changed.\n", client.name, result["name"])
	case changed && client.id == "codex":
		fmt.Fprintf(w, "Removed server %q from Codex's global user config.\n", result["name"])
	case changed:
		when := "Restart " + client.name + " for it to take effect."
		if client.program != "" {
			when = "A new " + client.name + " session no longer has it."
		}
		fmt.Fprintf(w, "Removed the server %q from %s. %s\n", result["name"], client.name, when)
	}
	if line, ok := result["runs"].(string); ok {
		fmt.Fprintf(w, "  Command: %s\n", line)
	}
	if file, ok := result["file"].(string); ok {
		fmt.Fprintf(w, "  File:    %s\n", file)
	}
	if backup, ok := result["backup"].(string); ok {
		fmt.Fprintf(w, "  Copy of the file as it was: %s\n", backup)
	}
	return nil
}

func mcpRenderResult(result map[string]interface{}) error {
	encoded, err := json.Marshal(map[string]interface{}{"data": result})
	if err != nil {
		return fmt.Errorf("encoding the result: %w", err)
	}
	return render(encoded)
}

// shellLine is a command as a person would type it, quoted where a word
// needs it.
func shellLine(program string, args []string) string {
	words := []string{program}
	for _, a := range args {
		if a == "" || strings.ContainsAny(a, " \t\n'\"\\$`;&|<>()*?[]{}!#~") {
			a = "'" + strings.ReplaceAll(a, "'", `'\''`) + "'"
		}
		words = append(words, a)
	}
	return strings.Join(words, " ")
}

func init() {
	for _, c := range []*cobra.Command{mcpInstallCmd, mcpUninstallCmd} {
		c.Flags().String("client", "", "The AI app")
		enumFlag(c, "client", newEnum(mcpClientIDs()))
		c.Flags().String("name", "prosper202", "The server's name in the app")
		c.Flags().String("config", "", "The app's config file, where it is not in the usual place (claude-desktop, cursor)")
		c.Flags().Bool("dry-run", false, "Say what would change, and change nothing")
	}
	mcpInstallCmd.Flags().String("access", "staged", "What the app may do")
	enumFlag(mcpInstallCmd, "access", newEnum(mcpAccessLevels))
	mcpInstallCmd.Flags().Bool("force", false, "Replace a server of the same name for Codex or JSON configurations")
	mcpUninstallCmd.Flags().Bool("force", false, "Remove a server of the name that install did not set up")
	mcpUninstallCmd.Flags().String("expected-install", "", "Match the original registration from a generated Undo")
	mcpUninstallCmd.Flags().Lookup("expected-install").Hidden = true
	mcpInstallCmd.Flags().Bool("skip-check", false, "Write the setup without checking that the profile connects")
	mcpInstallCmd.Flags().String("command", "", "The p202 the app starts (default: this one)")
	mcpCmd.AddCommand(mcpInstallCmd, mcpUninstallCmd)
}
