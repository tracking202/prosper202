package cmd

import (
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"sync/atomic"
	"testing"

	"p202/internal/api"
)

// unsetTaskTargetEnv removes P202_TASK_TARGET for the test: set but empty is
// refused, so an empty value no longer means "none".
func unsetTaskTargetEnv(t *testing.T) {
	t.Helper()
	t.Setenv("P202_TASK_TARGET", "")
	if err := os.Unsetenv("P202_TASK_TARGET"); err != nil {
		t.Fatal(err)
	}
}

func taskTargetOp(err error) string {
	var re *api.RequestError
	if errors.As(err, &re) {
		return re.Op
	}
	return ""
}

// An explicitly blank or twice-given --task-target is refused before anything
// is sent; leaving it out stays a valid manual run.
func TestTaskTargetBlankOrConflictingIsRefusedBeforeDispatch(t *testing.T) {
	var requests int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		atomic.AddInt32(&requests, 1)
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"data":{"aff_network_id":1,"aff_network_name":"New"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key-12345678")
	t.Setenv("AI_AGENT", "")

	write := []string{"category", "create", "--aff-network-name", "New", "--json"}
	cases := []struct {
		name, env string
		setEnv    bool
		args      []string
		op        string
	}{
		{name: "empty flag", args: append([]string{"--task-target", ""}, write...), op: "task_target_invalid"},
		{name: "empty inline flag", args: append([]string{"--task-target="}, write...), op: "task_target_invalid"},
		{name: "blank flag", args: append([]string{"--task-target", "  "}, write...), op: "task_target_invalid"},
		{name: "empty env", setEnv: true, env: "", args: write, op: "task_target_invalid"},
		{name: "conflicting flags", args: append(append([]string{"--task-target", "v1.1.a"}, write...), "--task-target", "v1.1.b"), op: "task_target_mismatch"},
		{name: "conflicting flags, snake spelling", args: append(append([]string{"--task_target", "v1.1.b"}, write...), "--task-target", "v1.1.a"), op: "task_target_mismatch"},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			if tc.setEnv {
				t.Setenv("P202_TASK_TARGET", tc.env)
			}
			atomic.StoreInt32(&requests, 0)
			_, _, err := executeCommand(tc.args...)
			if got := taskTargetOp(err); got != tc.op {
				t.Fatalf("want %s refusal, got op %q (err %v)", tc.op, got, err)
			}
			if n := atomic.LoadInt32(&requests); n != 0 {
				t.Fatalf("%d requests sent after a refused task target", n)
			}
		})
	}

	t.Run("omitted stays a manual run", func(t *testing.T) {
		atomic.StoreInt32(&requests, 0)
		if _, _, err := executeCommand(write...); err != nil {
			t.Fatalf("an unbound manual write was refused: %v", err)
		}
		if atomic.LoadInt32(&requests) == 0 {
			t.Fatal("the manual write sent nothing")
		}
	})

	t.Run("the same value twice is one pin", func(t *testing.T) {
		atomic.StoreInt32(&requests, 0)
		_, _, err := executeCommand(append(append([]string{"--task-target", "v1.1.a"}, write...), "--task-target", "v1.1.a")...)
		if op := taskTargetOp(err); op == "task_target_mismatch" || op == "task_target_invalid" {
			t.Fatalf("a repeated identical pin was refused as %s", op)
		}
	})
}

func TestExecScriptPreflightReadsResyncAndProfileLists(t *testing.T) {
	t.Setenv(execProfileEnv, "bravo")
	refused := [][]string{
		{"category create --aff-network-name New", "re-sync --from alpha --to bravo"},
		{"category create --aff-network-name New", "report summary --profiles alpha,bravo"},
		{"report summary --profiles=bravo,alpha"},
		{"$x = p202 --json report summary --profiles alpha"},
		{"re-sync --to=alpha --from bravo"},
		{"report summary --all-profiles"},
		{"dashboard --all-profiles=true"},
		{"category create --aff-network-name Winter", "sync status --from alpha --to bravo"},
		{"category create --aff-network-name Winter", "sync history --from alpha --to bravo"},
		{"category create --aff-network-name Winter", "$a=report summary --profiles alpha"},
		{"category create --aff-network-name Winter", "$a=sync campaigns --from alpha --to bravo"},
		{"$a=use alpha"},
	}
	for _, script := range refused {
		if op := taskTargetOp(refuseExecScriptProfileChange(script)); op != "task_target_profile" {
			t.Fatalf("%q: want task_target_profile before the first command, got %q", script, op)
		}
	}
	allowed := [][]string{
		{"report summary --profiles bravo"},
		{"re-sync --from bravo --to bravo"},
		{"campaign update 5 --to alpha"},
		{"report summary --all-profiles=false"},
		{"$a=report summary --profiles bravo"},
		{"$a = report summary --to=x --profiles=bravo"},
	}
	for _, script := range allowed {
		if err := refuseExecScriptProfileChange(script); err != nil {
			t.Fatalf("%q kept the assigned profile but was refused: %v", script, err)
		}
	}
}
