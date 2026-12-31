package cmd

import (
	"sort"
	"strings"
	"testing"
)

// readsWithAWriteFlag are reads that carry a flag writes carry, with why.
var readsWithAWriteFlag = map[string]string{
	"p202 app link":            "--apply is in commandWritesWith",
	"p202 goal reevaluate":     "--apply is in commandWritesWith",
	"p202 campaign check-urls": "--force answers the question --http asks, and --http is in commandWritesWith",
	"p202 review-plan suggest": "--save is in commandWritesWith, and --idempotency-key is for that save",
	"p202 sync history":        "--dry-run comes with the flags every sync command shares; history only reads",
	"p202 sync status":         "--dry-run comes with the flags every sync command shares; status only reads",
}

// A command is a read, a write or destructive because commandEffectTable
// says so, and a new command fails here until it says so too. What the tree
// already knows is held against it: the MCP tools' kinds, the ltv reads, the
// commands named for a delete, and the flags only a write carries.
func TestEveryCommandHasAnEffect(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	runnable := map[string]commandInfo{}
	for _, c := range tree.Commands {
		if c.Runnable {
			runnable[c.Path] = c
		}
	}
	if len(runnable) < 400 {
		t.Fatalf("found %d runnable commands; the walk is not reaching the tree", len(runnable))
	}

	listed := map[string]int{}
	for _, row := range commandEffectTable {
		for _, leaf := range strings.Fields(row.reads + " " + row.writes + " " + row.destructive) {
			listed[strings.Join(strings.Fields("p202 "+row.parent+" "+leaf), " ")]++
		}
	}
	for path, n := range listed {
		if n != 1 {
			t.Errorf("%s is in commandEffectTable %d times", path, n)
		}
		if _, ok := runnable[path]; !ok {
			t.Errorf("commandEffectTable lists %s, which is not a runnable command", path)
		}
	}
	counts := map[commandEffect]int{}
	for path, c := range runnable {
		effect := effectOf(path)
		counts[effect]++
		switch effect {
		case effectRead, effectWrite, effectDestructive:
		default:
			t.Errorf("%s has no effect: add it to commandEffectTable (command_effects.go) as a read, a write or destructive", path)
			continue
		}
		if c.Effect != effect {
			t.Errorf("%s: `commands --json` says effect %q, the table %q", path, c.Effect, effect)
		}
		words := strings.Fields(path)
		name := words[len(words)-1]
		if (name == "delete" || name == "remove" || name == "erase" || strings.HasSuffix(name, "-delete") || strings.Contains(path, "rotate")) && effect != effectDestructive {
			t.Errorf("%s is named for a delete or a rotation and is listed as a %s", path, effect)
		}
		if effect == effectDestructive && len(actsOf(path)) == 0 {
			t.Errorf("%s is destructive and its name has no word of destructiveActs: a request could never name its act (add the word, or the command to destructiveActsAlso)", path)
		}
		if effect == effectRead {
			for _, f := range c.Flags {
				if (f.Name == "dry-run" || f.Name == "idempotency-key" || f.Name == "force" || f.Name == "apply") && readsWithAWriteFlag[path] == "" {
					t.Errorf("%s is listed as a read and takes --%s: list it as a write, or in readsWithAWriteFlag with why", path, f.Name)
				}
			}
		}
		if strings.HasPrefix(path, "p202 ltv ") && ltvReads[path] != (effect == effectRead) {
			t.Errorf("%s: ltvReads says read=%v, commandEffectTable says %s", path, ltvReads[path], effect)
		}
	}
	if counts[effectRead] < 150 || counts[effectWrite] < 100 || counts[effectDestructive] < 40 {
		t.Errorf("effects: %v; a kind is nearly empty, so the table is not being read", counts)
	}
	for path := range readsWithAWriteFlag {
		if effectOf(path) != effectRead {
			t.Errorf("readsWithAWriteFlag lists %s, which is not a read", path)
		}
	}
	for path, flags := range commandWritesWith {
		if effectOf(path) != effectRead {
			t.Errorf("commandWritesWith lists %s, which is not a read", path)
		}
		for _, flag := range flags {
			found := false
			for _, f := range runnable[path].Flags {
				found = found || "--"+f.Name == flag
			}
			if !found {
				t.Errorf("commandWritesWith: %s has no %s", path, flag)
			}
		}
	}

	specs := mcpAllToolSpecs()
	if len(specs) < 150 {
		t.Fatalf("found %d MCP tools; the catalogue is not being read", len(specs))
	}
	for _, s := range specs {
		path := "p202 " + strings.Join(s.Command, " ")
		effect := effectOf(path)
		switch {
		case s.Kind == mcpRead && effect != effectRead:
			t.Errorf("MCP tool %s is a read and %s is listed as a %s", s.Name, path, effect)
		case s.Kind != mcpRead && effect == effectRead:
			t.Errorf("MCP tool %s writes and %s is listed as a read", s.Name, path)
		case s.Kind == mcpDelete && effect != effectDestructive:
			t.Errorf("MCP tool %s deletes and %s is listed as a %s", s.Name, path, effect)
		}
	}
}

// A read run with the flag that makes it write is a write; a delete run
// with --dry-run is still listed as a delete.
func TestAReadWithItsWriteFlagIsAWrite(t *testing.T) {
	for line, want := range map[string]commandEffect{
		"p202 campaign delete 3 --dry-run": effectDestructive,
		"p202 goal reevaluate 3":           effectRead,
		"p202 goal reevaluate 3 --apply":   effectWrite,
		"p202 report fatigue --learn":      effectWrite,
		"p202 report fatigue --learning":   effectRead, // another flag
		"p202 app link 2 --apply=true":     effectWrite,
	} {
		path := strings.Join(strings.Fields(line)[:3], " ")
		if got := effectOfLine(path, line); got != want {
			t.Errorf("%s: effect %q, want %q", line, got, want)
		}
	}
}

// Every word a destructive command's name gives as its act is a word a
// request can use for it.
func TestDestructiveActsCanBeNamed(t *testing.T) {
	var acts []string
	for word, act := range destructiveActs {
		if !actWords[act][stemWord(word)] {
			t.Errorf("destructiveActs: %q is a %s, and actWords[%q] does not have the word", word, act, act)
		}
		acts = append(acts, act)
	}
	for path, also := range destructiveActsAlso {
		if effectOf(path) != effectDestructive {
			t.Errorf("destructiveActsAlso lists %s, which is not destructive", path)
		}
		acts = append(acts, also...)
	}
	// An act a name does not say is asked for in its own words.
	also := map[string]string{
		"p202 goal delete":            "archive a goal",
		"p202 conversion undo-upload": "delete the conversions of an upload",
		"p202 system retention set":   "schedule the deletion of old clicks",
		"p202 audit retention set":    "delete audit entries older than 90 days",
	}
	for path := range destructiveActsAlso {
		if also[path] == "" {
			t.Errorf("destructiveActsAlso lists %s with no request here that names its act", path)
		}
	}
	for path, request := range also {
		if !namesItsAct(path, actsNamedIn(request)) {
			t.Errorf("%q does not name what %s does", request, path)
		}
	}
	sort.Strings(acts)
	for _, act := range acts {
		if len(actWords[act]) == 0 {
			t.Errorf("no request word names the act %q", act)
		}
	}
}

func TestGeoBidCommandEffects(t *testing.T) {
	setTestHome(t, t.TempDir())
	want := map[string]commandEffect{
		"p202 destination campaigns": effectRead,
		"p202 destination geo-bids":  effectWrite,
	}
	for _, c := range buildCommandTree(rootCmd).Commands {
		if expected, ok := want[c.Path]; ok {
			if c.Effect != expected {
				t.Errorf("%s: got %s, want %s", c.Path, c.Effect, expected)
			}
			delete(want, c.Path)
		}
	}
	if len(want) != 0 {
		t.Errorf("missing commands: %v", want)
	}
}
