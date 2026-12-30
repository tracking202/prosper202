package helper

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"

	"p202-agent/internal/protocol"
)

// MaxRelease bounds the zip.
const MaxRelease = 512 << 20

// keepRelease puts the job's zip where the site's user reads it, until done.
func (h Helper) keepRelease(zip io.Reader, job protocol.Job) (file string, done func(), err error) {
	work, err := h.workDirectory()
	if err != nil {
		return "", nil, err
	}
	done = func() {
		if err := os.RemoveAll(work); err != nil {
			fmt.Fprintln(os.Stderr, "p202-agent helper:", err)
		}
	}
	file = filepath.Join(work, "release.zip")
	if err := saveRelease(zip, file, job.SHA256); err != nil {
		done()
		return "", nil, err
	}
	return file, done, nil
}

func (h Helper) workDirectory() (string, error) {
	base := filepath.Join(h.Paths.Boundary, "work")
	if err := os.MkdirAll(base, 0o755); err != nil {
		return "", err
	}
	work, err := os.MkdirTemp(base, "job-")
	if err != nil {
		return "", err
	}
	// The site's user reads the zip here and cannot change it.
	return work, os.Chmod(work, 0o755)
}

// saveRelease keeps the zip only if it is the one the job names.
func saveRelease(from io.Reader, to, want string) (err error) {
	f, err := os.OpenFile(to, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o644)
	if err != nil {
		return err
	}
	defer func() { err = errors.Join(err, f.Close()) }()
	sum := sha256.New()
	size, err := io.Copy(io.MultiWriter(f, sum), io.LimitReader(from, MaxRelease+1))
	if err != nil {
		return fmt.Errorf("the release could not be kept: %w", err)
	}
	if size > MaxRelease {
		return errors.New("the release is larger than a release is")
	}
	if hex.EncodeToString(sum.Sum(nil)) != want {
		return errors.New("the release is not the one the job names: its SHA-256 differs; nothing was installed")
	}
	return nil
}
