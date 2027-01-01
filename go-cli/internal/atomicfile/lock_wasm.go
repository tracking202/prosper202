//go:build js || wasip1

package atomicfile

import (
	"errors"
	"os"
)

// TryLock is unavailable in a hosted WebAssembly run.
func TryLock(path string) (*os.File, error) {
	return nil, errors.New("file locks are not available in a hosted run")
}

func Unlock(file *os.File) {}
