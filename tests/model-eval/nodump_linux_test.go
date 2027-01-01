package main

import (
	"fmt"
	"io"
	"os"
	"os/exec"
	"syscall"
	"testing"
)

// The process the test below looks at from outside.
func init() {
	if len(os.Args) == 2 && os.Args[1] == "hidden" {
		if err := hideMemory(); err != nil {
			fmt.Println(err)
			os.Exit(1)
		}
		dumpable, _, _ := syscall.RawSyscall(syscall.SYS_PRCTL, 3, 0, 0) // PR_GET_DUMPABLE
		fmt.Printf("dumpable %d\n", dumpable)
		_, _ = io.Copy(io.Discard, os.Stdin) // until the test has looked
		os.Exit(0)
	}
}

func TestTheKeyHoldersMemoryIsHidden(t *testing.T) {
	cmd := exec.Command(os.Args[0], "hidden")
	cmd.Env = append(os.Environ(), "SECRET="+fakeKey)
	stdin, err := cmd.StdinPipe()
	if err != nil {
		t.Fatal(err)
	}
	stdout, err := cmd.StdoutPipe()
	if err != nil {
		t.Fatal(err)
	}
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	line := make([]byte, 100)
	n, err := stdout.Read(line)
	if err != nil {
		t.Fatal(err)
	}
	if got := string(line[:n]); got != "dumpable 0\n" {
		t.Errorf("got %q", got)
	}
	// Root reads it all the same; a job's user is not root.
	if raw, err := os.ReadFile(fmt.Sprintf("/proc/%d/environ", cmd.Process.Pid)); os.Getuid() != 0 && err == nil {
		t.Errorf("its environment can be read, %d bytes", len(raw))
	}
	if err := stdin.Close(); err != nil {
		t.Fatal(err)
	}
	if err := cmd.Wait(); err != nil {
		t.Fatal(err)
	}
}
