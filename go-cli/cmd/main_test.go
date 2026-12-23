package cmd

import (
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"runtime"
	"testing"

	configpkg "p202/internal/config"
)

// TestMain makes the suite independent of where it runs: inside an AI agent
// (CLAUDECODE, AI_AGENT, ...) or with P202_OUTPUT exported, every command
// would print JSON and the table assertions would fail. Tests that need
// those variables set them with t.Setenv.
func TestMain(m *testing.M) {
	// A test that needs the real CLI as a separate process (the MCP server's
	// tool calls) runs this test binary with mcpTestChildEnv set.
	if os.Getenv(mcpTestChildEnv) == "1" {
		Execute()
		os.Exit(0)
	}
	for _, name := range append([]string{outputEnvVar, "P202_TASK_TARGET", configpkg.URLEnv, configpkg.APIKeyEnv}, agentEnvVars...) {
		_ = os.Unsetenv(name)
	}
	os.Exit(runUnderEmptyHome(m))
}

// runUnderEmptyHome runs the suite with HOME set to an empty directory, never the machine's, and fails the run when
// a test leaves anything in it: a test that writes under HOME takes its own with setTestHome(t, t.TempDir()).
func runUnderEmptyHome(m *testing.M) int {
	home, err := os.MkdirTemp("", "p202-cmd-test-home-")
	if err != nil {
		fmt.Fprintln(os.Stderr, "FAIL: no empty HOME for the suite:", err)
		return 1
	}
	defer func() { _ = os.RemoveAll(home) }()
	homeVar := "HOME"
	if runtime.GOOS == "windows" {
		homeVar = "USERPROFILE"
	}
	if err := os.Setenv(homeVar, home); err != nil {
		fmt.Fprintln(os.Stderr, "FAIL: no empty HOME for the suite:", err)
		return 1
	}
	code := m.Run()
	var left []string
	err = filepath.WalkDir(home, func(path string, _ fs.DirEntry, err error) error {
		if err == nil && path != home {
			left = append(left, path)
		}
		return err
	})
	if err != nil {
		fmt.Fprintln(os.Stderr, "FAIL: the suite's HOME could not be read after the run:", err)
		return 1
	}
	if len(left) > 0 {
		fmt.Fprintln(os.Stderr, "FAIL: tests left these under HOME (the suite's empty one; the machine's without it):")
		for _, path := range left {
			fmt.Fprintln(os.Stderr, "  "+path)
		}
		fmt.Fprintln(os.Stderr, "Give each test that writes under HOME its own: setTestHome(t, t.TempDir()).")
		return 1
	}
	return code
}
