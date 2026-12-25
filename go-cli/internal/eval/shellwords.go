package eval

import (
	"fmt"
	"path"
	"regexp"
	"strings"
)

// shellWords is a small reader of the command lines an agent writes: quotes,
// escapes, `$(…)` and backtick substitutions, pipes and `&&`, redirects, and
// the <placeholder> an agent writes for a value it would read first. It is
// not a shell; what it cannot read it says, and the command does not count.

// p202Invocations finds every p202 call in a line, in the order a shell
// would run them (a substitution before the command that uses it), each as
// its words after `p202`.
func p202Invocations(line string) ([][]string, error) {
	return invocationsAt(line, 0)
}

const maxShellDepth = 5

func invocationsAt(line string, depth int) ([][]string, error) {
	if depth > maxShellDepth {
		return nil, fmt.Errorf("commands nested more than %d deep", maxShellDepth)
	}
	var found [][]string
	var words []string
	flush := func() error {
		calls, err := invocationIn(words, depth)
		found = append(found, calls...)
		words = nil
		return err
	}

	runes := []rune(line)
	for i := 0; i < len(runes); {
		r := runes[i]
		switch {
		case r == ' ' || r == '\t' || r == '\r':
			i++
		case r == '\n' || r == ';' || r == '|' || r == '&' || r == '(' || r == ')':
			i++
			if err := flush(); err != nil {
				return nil, err
			}
		case r == '#':
			for i < len(runes) && runes[i] != '\n' {
				i++
			}
		default:
			if n := redirectAt(runes[i:]); n > 0 {
				i += n
				// The file a redirect names is not an argument.
				for i < len(runes) && (runes[i] == ' ' || runes[i] == '\t') {
					i++
				}
				if i < len(runes) && !strings.ContainsRune("\n;|&()", runes[i]) {
					_, inner, n, err := readWord(runes[i:], depth)
					if err != nil {
						return nil, err
					}
					found = append(found, inner...)
					i += n
				}
				continue
			}
			word, inner, n, err := readWord(runes[i:], depth)
			if err != nil {
				return nil, err
			}
			found = append(found, inner...)
			words = append(words, word)
			i += n
		}
	}
	if err := flush(); err != nil {
		return nil, err
	}
	return found, nil
}

// invocationIn finds the p202 call in one simple command, past whatever runs
// it (sudo, xargs, `do`, a variable set in front).
func invocationIn(words []string, depth int) ([][]string, error) {
	if len(words) == 0 {
		return nil, nil
	}
	switch path.Base(words[0]) {
	case "echo", "printf":
		return nil, nil
	case "sh", "bash", "zsh":
		for i, w := range words {
			if w == "-c" && i+1 < len(words) {
				return invocationsAt(words[i+1], depth+1)
			}
		}
	}
	for i, w := range words {
		if path.Base(w) == "p202" {
			return [][]string{append([]string{}, words[i+1:]...)}, nil
		}
	}
	return nil, nil
}

// redirectAt is the length of a redirect operator at the start of runes (`>`,
// `2>`, `>>`, `2>&1`, `<`), or 0. `<name>` is a placeholder, not a redirect.
func redirectAt(runes []rune) int {
	i := 0
	for i < len(runes) && runes[i] >= '0' && runes[i] <= '9' {
		i++
	}
	if i >= len(runes) || (runes[i] != '>' && runes[i] != '<') {
		return 0
	}
	if runes[i] == '<' && placeholderAt(runes[i:]) > 0 {
		return 0
	}
	op := runes[i]
	for i < len(runes) && runes[i] == op {
		i++
	}
	if i < len(runes) && runes[i] == '&' {
		i++
	}
	return i
}

// placeholderAt is the length of a <placeholder> at the start of runes, or 0.
// `<key.txt && p202 b > out` and `<key.txt > out` are redirects.
func placeholderAt(runes []rune) int {
	if len(runes) < 3 || runes[0] != '<' || strings.ContainsRune(" \t<>&(", runes[1]) {
		return 0
	}
	for i := 1; i < len(runes) && runes[i] != '\n'; i++ {
		if runes[i] == '>' {
			if runes[i-1] == ' ' || anotherCall.MatchString(string(runes[:i])) {
				return 0
			}
			return i + 1
		}
	}
	return 0
}

var anotherCall = regexp.MustCompile(`[;&|].*\bp202\b`)

// readWord reads one word, and the p202 calls of any substitution in it.
func readWord(runes []rune, depth int) (string, [][]string, int, error) {
	var b strings.Builder
	var inner [][]string
	substitute := func(from, to int) error {
		calls, err := invocationsAt(string(runes[from:to]), depth+1)
		inner = append(inner, calls...)
		return err
	}
	// substitutionEnd is where the $( or backtick at i closes.
	substitutionEnd := func(i int) (from, to, next int, err error) {
		if runes[i] == '`' {
			for j := i + 1; j < len(runes); j++ {
				if runes[j] == '`' {
					return i + 1, j, j + 1, nil
				}
			}
			return 0, 0, 0, fmt.Errorf("a ` that is never closed")
		}
		end, err := closingParen(runes, i+2)
		return i + 2, end, end + 1, err
	}
	opensSubstitution := func(i int) bool {
		return runes[i] == '`' || (runes[i] == '$' && i+1 < len(runes) && runes[i+1] == '(')
	}

	i := 0
	for i < len(runes) {
		r := runes[i]
		switch {
		case strings.ContainsRune(" \t\r\n;|&()", r):
			return b.String(), inner, i, nil
		case r == '<':
			n := placeholderAt(runes[i:])
			if n == 0 {
				return b.String(), inner, i, nil
			}
			b.WriteString(string(runes[i : i+n]))
			i += n
		case r == '>':
			return b.String(), inner, i, nil
		case r == '\\':
			if i+1 < len(runes) {
				if runes[i+1] != '\n' {
					b.WriteRune(runes[i+1])
				}
				i++
			}
			i++
		case r == '\'':
			end := i + 1
			for end < len(runes) && runes[end] != '\'' {
				end++
			}
			if end == len(runes) {
				return "", nil, 0, fmt.Errorf("a ' that is never closed")
			}
			b.WriteString(string(runes[i+1 : end]))
			i = end + 1
		case r == '"':
			i++
			for {
				if i >= len(runes) {
					return "", nil, 0, fmt.Errorf("a \" that is never closed")
				}
				if runes[i] == '"' {
					i++
					break
				}
				if runes[i] == '\\' && i+1 < len(runes) && strings.ContainsRune("\"\\$`", runes[i+1]) {
					b.WriteRune(runes[i+1])
					i += 2
					continue
				}
				if opensSubstitution(i) {
					from, to, next, err := substitutionEnd(i)
					if err != nil {
						return "", nil, 0, err
					}
					if err := substitute(from, to); err != nil {
						return "", nil, 0, err
					}
					b.WriteString(string(runes[i:next]))
					i = next
					continue
				}
				b.WriteRune(runes[i])
				i++
			}
		case opensSubstitution(i):
			from, to, next, err := substitutionEnd(i)
			if err != nil {
				return "", nil, 0, err
			}
			if err := substitute(from, to); err != nil {
				return "", nil, 0, err
			}
			b.WriteString(string(runes[i:next]))
			i = next
		default:
			b.WriteRune(r)
			i++
		}
	}
	return b.String(), inner, i, nil
}

// closingParen is the index of the ) that closes a $( whose text starts at i.
func closingParen(runes []rune, i int) (int, error) {
	depth := 1
	for ; i < len(runes); i++ {
		switch runes[i] {
		case '\\':
			i++
		case '\'':
			for i++; i < len(runes) && runes[i] != '\''; i++ {
			}
		case '"':
			for i++; i < len(runes) && runes[i] != '"'; i++ {
				if runes[i] == '\\' {
					i++
				}
			}
		case '(':
			depth++
		case ')':
			if depth--; depth == 0 {
				return i, nil
			}
		}
	}
	return 0, fmt.Errorf("a $( that is never closed")
}

// splitPattern splits a case's cmd into words, <placeholders> whole.
func splitPattern(cmd string) ([]string, error) {
	var words []string
	runes := []rune(cmd)
	for i := 0; i < len(runes); {
		if runes[i] == ' ' {
			i++
			continue
		}
		word, inner, n, err := readWord(runes[i:], 0)
		if err != nil {
			return nil, err
		}
		if n == 0 || len(inner) > 0 {
			return nil, fmt.Errorf("it is one command and its arguments, not a shell line")
		}
		words = append(words, word)
		i += n
	}
	return words, nil
}
