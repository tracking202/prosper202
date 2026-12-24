package main

import (
	"fmt"
	"syscall"
)

// hideMemory makes this process's environment and memory in /proc unreadable
// to other processes of the same user, the p202 under test among them.
func hideMemory() error {
	const prSetDumpable = 4
	if _, _, errno := syscall.RawSyscall(syscall.SYS_PRCTL, prSetDumpable, 0, 0); errno != 0 {
		return fmt.Errorf("prctl(PR_SET_DUMPABLE): %w", errno)
	}
	return nil
}
