// Package audit is an append-only record of what was asked of this host and
// what came of it. Each line carries the hash of the one before, so a line
// changed or taken out from the middle shows; an owner of the file can still
// rewrite all of it, and lines cut off the end do not show.
package audit

import (
	"bufio"
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"syscall"
	"time"
)

// Entry is one line. Nothing secret is ever put in one.
type Entry struct {
	Time       string `json:"time"`
	Event      string `json:"event"`
	Job        string `json:"job,omitempty"`
	Operation  string `json:"operation,omitempty"`
	Deployment string `json:"deployment,omitempty"`
	Version    string `json:"version,omitempty"`
	Detail     string `json:"detail,omitempty"`
	Previous   string `json:"previous"`
}

// Log is a file of entries.
type Log struct{ Path string }

// Append writes one entry and does not return until it is on disk.
func (l Log) Append(e Entry) (err error) {
	f, err := os.OpenFile(l.Path, os.O_RDWR|os.O_CREATE|os.O_APPEND|syscall.O_NOFOLLOW, 0o640)
	if err != nil {
		return fmt.Errorf("the audit log: %w", err)
	}
	defer func() { err = errors.Join(err, f.Close()) }()
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		return fmt.Errorf("the audit log: %w", err)
	}
	last, err := lastLine(f)
	if err != nil {
		return fmt.Errorf("the audit log: %w", err)
	}
	e.Time, e.Previous = time.Now().UTC().Format(time.RFC3339), hashOf(last)
	line, err := json.Marshal(e)
	if err != nil {
		return err
	}
	if _, err := f.Write(append(line, '\n')); err != nil {
		return fmt.Errorf("the audit log: %w", err)
	}
	return f.Sync()
}

// Check counts the entries, or names the first line that does not follow.
func (l Log) Check() (int, error) {
	f, err := os.Open(l.Path)
	if errors.Is(err, os.ErrNotExist) {
		return 0, nil
	}
	if err != nil {
		return 0, err
	}
	defer func() { _ = f.Close() }()
	lines := bufio.NewScanner(f)
	lines.Buffer(nil, 1<<20)
	var previous []byte
	count := 0
	for lines.Scan() {
		count++
		var e Entry
		if err := json.Unmarshal(lines.Bytes(), &e); err != nil || e.Previous != hashOf(previous) {
			return count, fmt.Errorf("line %d of %s does not follow the one before it", count, l.Path)
		}
		previous = bytes.Clone(lines.Bytes())
	}
	return count, lines.Err()
}

func hashOf(line []byte) string {
	sum := sha256.Sum256(line)
	return hex.EncodeToString(sum[:])
}

func lastLine(f *os.File) ([]byte, error) {
	size, err := f.Seek(0, io.SeekEnd)
	if err != nil {
		return nil, err
	}
	const most = 1 << 20
	tail := make([]byte, min(size, most))
	if _, err := f.ReadAt(tail, size-int64(len(tail))); err != nil && !errors.Is(err, io.EOF) {
		return nil, err
	}
	tail = bytes.TrimSuffix(tail, []byte("\n"))
	if i := bytes.LastIndexByte(tail, '\n'); i >= 0 {
		tail = tail[i+1:]
	}
	return tail, nil
}
