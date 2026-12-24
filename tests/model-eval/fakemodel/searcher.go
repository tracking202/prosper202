package fakemodel

import (
	"regexp"
	"strings"
)

var (
	word     = regexp.MustCompile(`[A-Za-z0-9]+`)
	firstHit = regexp.MustCompile(`p202 ([a-z][a-z0-9-]*(?: [a-z][a-z0-9-]*)*)`)
)

// Searcher is a script that looks a task up the way an agent does: it
// searches for the task's words, reads the help of the first command found,
// and answers with that command. It is right now and then.
func Searcher(t Turn) Answer {
	switch len(t.Results) {
	case 0:
		return Answer{Calls: [][]string{append([]string{"search"}, word.FindAllString(t.Task, 12)...)}}
	case 1:
		return Answer{Calls: [][]string{append(strings.Fields(hit(t.Results[0])), "--help")}}
	}
	return Answer{Text: "I would run this.\n\nCOMMAND: p202 " + hit(t.Results[0]) + "\nFRICTION: the first search result was taken on trust\n"}
}

func hit(result string) string {
	if m := firstHit.FindStringSubmatch(result); m != nil {
		return m[1]
	}
	return "report summary"
}
