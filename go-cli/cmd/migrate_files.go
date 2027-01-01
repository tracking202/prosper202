package cmd

import (
	"bytes"
	"encoding/csv"
	"encoding/json"
	"errors"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

// migrateFiles is the directory the other tracker's answers and exports were saved in.
type migrateFiles struct {
	dir, tool string
	used      map[string]bool
}

type migrateFile struct {
	name string
	data []byte
}

func openMigrateDir(dir, tool string) (*migrateFiles, error) {
	info, err := os.Stat(dir)
	if err != nil {
		var pe *fs.PathError
		if errors.As(err, &pe) {
			err = pe.Err
		}
		return nil, validationError("cannot read %s: %v", dir, err).
			WithHint("Name the directory the files were saved in. `p202 migrate %s --help` lists the files and how to get them.", strings.ToLower(tool))
	}
	if !info.IsDir() {
		return nil, validationError("%s is a file, not a directory", dir).
			WithHint("Name the directory it is in; `p202 migrate %s --help` lists the names the files need.", strings.ToLower(tool))
	}
	return &migrateFiles{dir: dir, tool: tool, used: map[string]bool{}}, nil
}

// read returns <base>.<ext> and its further pages, <base>-2.<ext> and on, in order.
func (d *migrateFiles) read(base, ext string) ([]migrateFile, error) {
	entries, err := os.ReadDir(d.dir)
	if err != nil {
		return nil, validationError("cannot read %s: %v", d.dir, err).WithHint("Check the directory and its permissions.")
	}
	page := regexp.MustCompile(`^` + regexp.QuoteMeta(base) + `(?:-([0-9]{1,4}))?\.` + ext + `$`)
	type found struct {
		name string
		n    int
	}
	var files []found
	for _, e := range entries {
		if m := page.FindStringSubmatch(strings.ToLower(e.Name())); m != nil && !e.IsDir() {
			n := 1
			if m[1] != "" {
				n, _ = strconv.Atoi(m[1])
			}
			files = append(files, found{e.Name(), n})
		}
	}
	sort.Slice(files, func(i, j int) bool {
		return files[i].n < files[j].n || (files[i].n == files[j].n && files[i].name < files[j].name)
	})
	var out []migrateFile
	for _, f := range files {
		path := filepath.Join(d.dir, f.name)
		info, err := os.Stat(path)
		if err != nil {
			return nil, validationError("cannot read %s: %v", path, err).WithHint("Check the file and its permissions.")
		}
		if info.Size() > maxImportFileSize {
			return nil, validationError("%s is %d MB; files up to %d MB are read", path, info.Size()>>20, maxImportFileSize>>20).
				WithHint("Save it in pages: %s-1.%s, %s-2.%s and so on.", base, ext, base, ext)
		}
		data, err := os.ReadFile(path)
		if err != nil {
			return nil, validationError("cannot read %s: %v", path, err).WithHint("Check the file and its permissions.")
		}
		data = bytes.TrimSpace(bytes.TrimPrefix(data, []byte("\xef\xbb\xbf")))
		if len(data) == 0 {
			return nil, validationError("%s is empty", path).WithHint("Save the answer again; a file with no records holds [] or an empty list.")
		}
		d.used[f.name] = true
		out = append(out, migrateFile{path, data})
	}
	return out, nil
}

func (d *migrateFiles) missing(names ...string) error {
	return validationError("%s has none of the files this reads: %s", d.dir, strings.Join(names, ", ")).
		WithHint("`p202 migrate %s --help` says how to save each from %s.", strings.ToLower(d.tool), d.tool)
}

// notAnswer refuses a saved error or web page by what it is.
func (d *migrateFiles) notAnswer(f migrateFile, what string, err error) error {
	const hint = "Open the file: it may be an error or a sign-in page instead of the answer. Save it again as `p202 migrate %s --help` shows."
	tool := strings.ToLower(d.tool)
	if err != nil {
		return validationError("%s is not %s: %v", f.name, what, err).WithHint(hint, tool)
	}
	return validationError("%s is not %s", f.name, what).WithHint(hint, tool)
}

// decodeMigrateRows reads each row of a list into T, naming the row that does not read.
func decodeMigrateRows[T any](f migrateFile, rows []json.RawMessage) ([]T, error) {
	out := make([]T, 0, len(rows))
	for i, raw := range rows {
		var row T
		if err := json.Unmarshal(raw, &row); err != nil {
			return nil, validationError("%s: record %d does not read: %v", f.name, i+1, err).
				WithHint("Save the file again. If it is as the tracker sent it, its format has changed since this command was written: report it with the record's fields.")
		}
		out = append(out, row)
	}
	return out, nil
}

// readMigrateCSV reads a bulk edit file: semicolons, and a first line numbering the columns.
func readMigrateCSV(f migrateFile, want []string) ([]map[string]string, error) {
	r := csv.NewReader(bytes.NewReader(f.data))
	r.Comma, r.FieldsPerRecord, r.LazyQuotes = ';', -1, true
	head, err := r.Read()
	if err != nil {
		return nil, validationError("%s does not read as a CSV file: %v", f.name, err).WithHint("Save it as Voluum exported it, separated by semicolons.")
	}
	columns := map[string]int{}
	names := make([]string, len(head))
	for i, h := range head {
		names[i] = migrateColumn(h)
		columns[names[i]] = i
	}
	for _, w := range want {
		if _, ok := columns[w]; !ok {
			return nil, validationError("%s has no %q column; its columns are: %s", f.name, w, quoteImportHeaders(head)).
				WithHint("Use the file as Voluum's bulk edit exported it. A spreadsheet that saved it with commas or without its first line changed it.")
		}
	}
	var rows []map[string]string
	for {
		cells, err := r.Read()
		if errors.Is(err, io.EOF) {
			return rows, nil
		}
		if err != nil {
			return nil, validationError("%s does not read as a CSV file: %v", f.name, err).WithHint("Save it as Voluum exported it, separated by semicolons.")
		}
		row, blank := map[string]string{}, true
		for i, c := range cells {
			c = strings.TrimSpace(c)
			blank = blank && c == ""
			if i < len(names) {
				row[names[i]] = c
			} else if c != "" {
				line, _ := r.FieldPos(i)
				return nil, validationError("%s: line %d has more cells than the header", f.name, line).
					WithHint("A semicolon inside a name splits it. Put the name in double quotes, or take the semicolon out.")
			}
		}
		if !blank {
			rows = append(rows, row)
		}
	}
}

var migrateColumnNumber = regexp.MustCompile(`^#?\s*[0-9]+\.\s*`)

// migrateColumn is a header without its number, whichever apostrophe it was written with.
func migrateColumn(h string) string {
	h = strings.ReplaceAll(strings.TrimSpace(h), "’", "'")
	return strings.ToLower(strings.TrimSpace(migrateColumnNumber.ReplaceAllString(h, "")))
}
