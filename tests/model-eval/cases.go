package main

import (
	"bytes"
	"compress/gzip"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
)

// evalCase is a discovery case, read only as far as choosing and naming it
// takes; `p202 eval run` reads the rest.
type evalCase struct {
	ID       string
	Key      string // of the whole case, so a case that was edited is another one
	MaxCalls int
	raw      json.RawMessage
}

// loadCases reads a case file, a .gz of one, or every *.json directly in a
// directory, in an order that has nothing to do with what the cases ask.
func loadCases(path string) ([]evalCase, error) {
	files := []string{path}
	info, err := os.Stat(path)
	if err != nil {
		return nil, fmt.Errorf("reading the cases: %w", err)
	}
	if info.IsDir() {
		if files, err = filepath.Glob(filepath.Join(path, "*.json")); err != nil {
			return nil, fmt.Errorf("reading the cases: %w", err)
		}
	}
	var cases []evalCase
	seen := map[string]bool{}
	for _, file := range files {
		raw, err := readCaseFile(file)
		if err != nil {
			return nil, fmt.Errorf("reading %s: %w", file, err)
		}
		var list []json.RawMessage
		if bytes.HasPrefix(bytes.TrimSpace(raw), []byte("[")) {
			err = json.Unmarshal(raw, &list)
		} else {
			var wrapper struct {
				Cases []json.RawMessage `json:"cases"`
			}
			err = json.Unmarshal(raw, &wrapper)
			list = wrapper.Cases
		}
		if err != nil {
			return nil, fmt.Errorf("reading %s: %w", file, err)
		}
		for i, item := range list {
			var c struct {
				ID       string `json:"id"`
				MaxCalls int    `json:"max_calls"`
			}
			if err := json.Unmarshal(item, &c); err != nil {
				return nil, fmt.Errorf("%s, case %d: %w", file, i, err)
			}
			if c.ID == "" || seen[c.ID] {
				return nil, fmt.Errorf("%s, case %d: its id is empty or used twice", file, i)
			}
			seen[c.ID] = true
			key, err := caseKey(item)
			if err != nil {
				return nil, fmt.Errorf("%s, case %d: %w", file, i, err)
			}
			cases = append(cases, evalCase{ID: c.ID, Key: key, MaxCalls: c.MaxCalls, raw: item})
		}
	}
	if len(cases) == 0 {
		return nil, fmt.Errorf("no cases in %s", path)
	}
	slices.SortFunc(cases, func(a, b evalCase) int { return strings.Compare(digest([]byte(a.ID)), digest([]byte(b.ID))) })
	return cases, nil
}

func readCaseFile(file string) ([]byte, error) {
	f, err := os.Open(file)
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }() // only read
	if !strings.HasSuffix(file, ".gz") {
		return io.ReadAll(f)
	}
	z, err := gzip.NewReader(f)
	if err != nil {
		return nil, err
	}
	return io.ReadAll(z)
}

// caseKey is the same for two spellings of one JSON value.
func caseKey(raw json.RawMessage) (string, error) {
	var v any
	if err := json.Unmarshal(raw, &v); err != nil {
		return "", err
	}
	canonical, err := json.Marshal(v)
	if err != nil {
		return "", err
	}
	return digest(canonical)[:16], nil
}

func digest(b []byte) string {
	sum := sha256.Sum256(b)
	return hex.EncodeToString(sum[:])
}

func writeCases(path string, cases []evalCase) error {
	raws := make([]json.RawMessage, len(cases))
	for i, c := range cases {
		raws[i] = c.raw
	}
	raw, err := json.Marshal(map[string]any{"cases": raws})
	if err != nil {
		return fmt.Errorf("encoding the cases: %w", err)
	}
	return os.WriteFile(path, raw, 0o600)
}
