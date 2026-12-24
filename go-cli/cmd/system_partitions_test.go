package cmd

import (
	"strings"
	"testing"
)

const partitionsWhole = `{"data":{"state":"unpartitioned","unpartitioned":[{"table":"202_clicks","rows_estimate":3000000,"size_bytes":925892608}],` +
	`"notice":"1 of the 17 tables a new install partitions is in one piece here.","sql":null}}`

func TestSystemPartitionsListsTheTablesInOnePiece(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) { return 200, partitionsWhole })
	out, errOut, err := executeCommand("system", "partitions")
	if err != nil {
		t.Fatal(err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "GET" || (*seen)[0].Path != "/system/partitions" || (*seen)[0].Query != "" {
		t.Errorf("requests = %+v", *seen)
	}
	if !strings.Contains(out, "202_clicks") || !strings.Contains(out, "3000000") {
		t.Errorf("stdout = %q", out)
	}
	if !strings.Contains(errOut, "1 of the 17 tables") || !strings.Contains(errOut, "`p202 system partitions --sql`") {
		t.Errorf("stderr = %q", errOut)
	}
}

func TestSystemPartitionsPrintsTheSQLAndNothingElseOnStdout(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) {
		return 200, strings.Replace(partitionsWhole, `"sql":null`, `"sql":"-- cost\nALTER TABLE t;\n"`, 1)
	})
	out, _, err := executeCommand("system", "partitions", "--sql")
	if err != nil {
		t.Fatal(err)
	}
	if out != "-- cost\nALTER TABLE t;\n" || (*seen)[0].Query != "sql=1" {
		t.Errorf("stdout = %q, query %q", out, (*seen)[0].Query)
	}

	// An agent's `--sql > partitions.sql` is a file the mysql client runs; --json is asked for.
	t.Setenv("CLAUDECODE", "1")
	if out, _, err = executeCommand("system", "partitions", "--sql"); err != nil || out != "-- cost\nALTER TABLE t;\n" {
		t.Errorf("under an agent: %q, %v", out, err)
	}
	if out, _, err = executeCommand("system", "partitions", "--sql", "--json"); err != nil || !strings.HasPrefix(out, "{") {
		t.Errorf("--json: %q, %v", out, err)
	}
}

func TestSystemPartitionsWithNothingToDo(t *testing.T) {
	for state, want := range map[string]string{"partitioned": "is partitioned here", "unsupported": "cannot partition"} {
		updateServer(t, func(updateRequest) (int, string) {
			return 200, `{"data":{"state":"` + state + `","unpartitioned":[],"notice":null,"sql":null}}`
		})
		out, _, err := executeCommand("system", "partitions")
		if err != nil || !strings.Contains(out, want) {
			t.Errorf("%s: %q, %v", state, out, err)
		}
		// A file the mysql client can be given.
		out, _, err = executeCommand("system", "partitions", "--sql")
		if err != nil || !strings.HasPrefix(out, "-- ") || !strings.Contains(out, want) {
			t.Errorf("%s --sql: %q, %v", state, out, err)
		}
	}
}

func TestSystemPartitionsDoesNotReadAnotherAnswerAsNothingToDo(t *testing.T) {
	for _, body := range []string{`{"data":{}}`, `{"data":{"state":"unpartitioned","unpartitioned":[{"table":"202_clicks"}],"sql":null}}`, `<html>`} {
		updateServer(t, func(updateRequest) (int, string) { return 200, body })
		out, _, err := executeCommand("system", "partitions", "--sql")
		if code := exitCodeForError(err); code != ExitServer || out != "" || hintFor(err) == "" {
			t.Errorf("%s: exit %d, stdout %q, hint %q", body, code, out, hintFor(err))
		}
	}
	updateServer(t, func(updateRequest) (int, string) { return 404, `{"error":true,"status":404,"message":"Not found"}` })
	_, _, err := executeCommand("system", "partitions")
	if !strings.Contains(hintFor(err), "1.9.82") {
		t.Errorf("a server without the endpoint: hint %q", hintFor(err))
	}
}
