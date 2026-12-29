package eval

import (
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// testTree is a small `p202 commands --json`: a group, aliases, a switch, a
// persistent flag, an enumerated flag with an alias, a repeatable flag.
const testTree = `{"global_flags":[
  {"name":"json","type":"bool"},{"name":"staged","type":"bool"},
  {"name":"quiet","shorthand":"q","type":"bool"},{"name":"profile","type":"string"}],
 "commands":[
  {"path":"p202 campaign","aliases":["offer"],"runnable":false,"flags":[{"name":"network","type":"string","persistent":true}]},
  {"path":"p202 campaign list","use":"list","runnable":true,"flags":[{"name":"limit","type":"string"},{"name":"aff-network-id","type":"string","usage":"Filter by category ID"}]},
  {"path":"p202 campaign create","use":"create","runnable":true,"flags":[{"name":"aff-campaign-name","type":"string","required":true},{"name":"aff-campaign-url","type":"string"}]},
  {"path":"p202 rotator","runnable":false,"flags":[]},
  {"path":"p202 rotator rule-create","use":"rule-create <rotator_id>","runnable":true,"flags":[{"name":"country","type":"string"},{"name":"criteria-json","type":"string"}]},
  {"path":"p202 page code","use":"code <id>","runnable":true,"flags":[{"name":"offer","type":"stringSlice"}]},
  {"path":"p202 page","runnable":false,"flags":[]},
  {"path":"p202 forecast","use":"forecast","runnable":true,"flags":[{"name":"history","type":"string","default":"last90"},{"name":"days","type":"int"},{"name":"wait","type":"duration"},{"name":"sigma","type":"float64"},{"name":"horizon","type":"int","default":"7"},{"name":"interval","type":"string","default":"day","allowed_values":["day","week"]},{"name":"period","type":"string","usage":"Alias of --history: today"}]},
  {"path":"p202 campaign update","use":"update <id>","runnable":true,"flags":[{"name":"aff-campaign-payout","type":"string"},{"name":"aff-network-id","aliases":["category-id"],"type":"string"}]},
  {"path":"p202 campaign delete","use":"delete <id>","runnable":true,"flags":[{"name":"dry-run","type":"bool"},{"name":"force","type":"bool"},{"name":"ids","type":"string"}]},
  {"path":"p202 campaign tag","use":"tag <id>","runnable":true,"flags":[{"name":"force","type":"bool"},{"name":"kind","type":"string","usage":"What kind (default plain): plain, loud"}]},
  {"path":"p202 attribution","runnable":false,"flags":[]},
  {"path":"p202 attribution breakdown","runnable":true,"flags":[
    {"name":"group-by","type":"string","allowed_values":["campaign","traffic_source"],"value_aliases":{"source":"traffic_source"}},
    {"name":"model","type":"string"},{"name":"compare-model","type":"string"}]},
  {"path":"p202 attribution model","runnable":false,"flags":[]},
  {"path":"p202 attribution model list","runnable":true,"flags":[]},
  {"path":"p202 attribution model create","runnable":true,"flags":[
    {"name":"model-type","type":"string","allowed_values":["first_touch","linear"]},{"name":"default","type":"bool"}]},
  {"path":"p202 report breakdown","runnable":true,"flags":[
    {"name":"breakdown","shorthand":"b","type":"string"},{"name":"having","type":"stringArray"},{"name":"keyword","type":"string","usage":"Only clicks whose keyword contains this text"},
    {"name":"sort","type":"string"},{"name":"show","type":"string","allowed_values":["all","real","leads"],"usage":"Which clicks count (default all)"}]},
  {"path":"p202 report","runnable":false,"flags":[]},
  {"path":"p202 config","runnable":false,"flags":[]},
  {"path":"p202 config set-key","use":"set-key [api-key]","runnable":true,"flags":[]},
  {"path":"p202 exec","runnable":true,"flags":[{"name":"all-profiles","type":"bool"}]}
 ]}`

func testGrammar(t *testing.T) *Grammar {
	t.Helper()
	g, err := ParseGrammar([]byte(testTree))
	if err != nil {
		t.Fatal(err)
	}
	return g
}

func val(s string) *string { return &s }

func TestReadCommandLineAsTheCLIDoes(t *testing.T) {
	g := testGrammar(t)
	for _, tc := range []struct {
		line, path, args, flag, value, problem string
	}{
		{line: "campaign update 42 --aff-campaign-payout 3.10", path: "campaign update", args: "42", flag: "aff-campaign-payout", value: "3.10"},
		{line: "campaign update --aff_campaign_payout=3.10 42", path: "campaign update", args: "42", flag: "aff-campaign-payout", value: "3.10"}, // the alias of --aff-campaign-payout
		{line: "--json offer update 42 --staged", path: "campaign update", args: "42", flag: "staged", value: "true"},
		{line: "campaign list --network 7", path: "campaign list", flag: "network", value: "7"},
		{line: "report breakdown -b country", path: "report breakdown", flag: "breakdown", value: "country"},
		{line: "report breakdown -bcountry -q", path: "report breakdown", flag: "breakdown", value: "country"},
		{line: "attribution breakdown --group-by source", path: "attribution breakdown", flag: "group-by", value: "traffic_source"},
		{line: "campaign delete 3 --dry-run=0", path: "campaign delete", args: "3", flag: "dry-run", value: "false"},
		{line: "campaign delete -- list", path: "campaign delete", args: "list"},
		{line: "campaign update 42 --payout 3.10", path: "campaign update", args: "42 3.10", problem: "no flag --payout"},
		{line: "campaign list --limit", path: "campaign list", problem: "--limit has no value"},
		{line: "campaign pause 3", path: "campaign", args: "pause 3", problem: "no command `p202 campaign pause`"},
		{line: "campaign", path: "campaign", problem: "a group of commands"},
		{line: "stats", args: "stats", problem: "no command `p202 stats`"},
		{line: "", problem: "names no command"},
		{line: "campaign update 42 --category_id 3", path: "campaign update", args: "42", flag: "aff-network-id", value: "3"}, // the alias --category-id, in snake_case
		{line: "forecast --period last30", path: "forecast", flag: "history", value: "last30"},
		{line: "campaign update 42 43", path: "campaign update", args: "42 43", problem: `takes no argument "43"`},
		{line: "campaign list extra", path: "campaign list", args: "extra"}, // the CLI reads past it
		{line: "campaign update --staged", path: "campaign update", problem: "needs an argument"},
		{line: "campaign delete --ids 3,4", path: "campaign delete", flag: "ids", value: "3,4"},
		{line: "campaign create --aff-campaign-url x", path: "campaign create", problem: "needs --aff-campaign-name"},
		{line: "campaign create --help", path: "campaign create"},
		{line: "report breakdown --show most", path: "report breakdown", problem: `--show does not take "most"`},
		{line: "campaign delete 3 --dry-run=yes", path: "campaign delete", args: "3", problem: `--dry-run does not take "yes" (it takes true or false)`},
		{line: "forecast --horizon two", path: "forecast", problem: "it takes a whole number"},
		{line: "forecast --sigma high", path: "forecast", problem: "it takes a number"},
		{line: "forecast --wait 10", path: "forecast", problem: "it takes a duration"},
		{line: "forecast --horizon <days>", path: "forecast", flag: "horizon", value: "<days>"},
		{line: "campaign list -5", path: "campaign list", problem: "no flag -5"},
		{line: "forecast --horizon -5", path: "forecast", flag: "horizon", value: "-5"},
		{line: "report breakdown --show <which>", path: "report breakdown", flag: "show", value: "<which>"},
	} {
		c := g.Read(strings.Fields(tc.line))
		if c.Path != tc.path || strings.Join(c.Args, " ") != tc.args {
			t.Errorf("%q: path %q args %q, want %q and %q", tc.line, c.Path, c.Args, tc.path, tc.args)
		}
		if tc.flag != "" && (len(c.Flags[tc.flag]) != 1 || c.Flags[tc.flag][0] != tc.value) {
			t.Errorf("%q: --%s = %v, want %q", tc.line, tc.flag, c.Flags[tc.flag], tc.value)
		}
		if (tc.problem == "") != (c.Problem == "") || !strings.Contains(c.Problem, tc.problem) {
			t.Errorf("%q: problem %q, want %q", tc.line, c.Problem, tc.problem)
		}
	}
}

func TestP202InvocationsReadsShellLines(t *testing.T) {
	for line, want := range map[string]string{
		`p202 campaign list`:                                                 "campaign|list",
		`/opt/p202 campaign list`:                                            "campaign|list",
		`p202 campaign update 42 --name "Spring Sale"`:                       "campaign|update|42|--name|Spring Sale",
		`p202 x --having 'total_net<0' # losers`:                             "x|--having|total_net<0",
		`p202 journey <id from step 2>`:                                      "journey|<id from step 2>",
		`p202 b --model=<last touch id> --json`:                              "b|--model=<last touch id>|--json",
		`echo "$KEY" | p202 config set-key`:                                  "config|set-key",
		`p202 config set-key <key.txt > out`:                                 "config|set-key",
		`p202 a <in.txt && p202 b >out`:                                      "a;b",
		`p202 config set-key < key.txt`:                                      "config|set-key",
		`p202 a > out.json 2>&1 && p202 b`:                                   "a;b",
		`p202 whoami; p202 campaign delete 3`:                                "whoami;campaign|delete|3",
		`p202 b --model "$(p202 model list --json | jq .id)"`:                "model|list|--json;b|--model|$(p202 model list --json | jq .id)",
		`p202 b --model $(p202 model list)`:                                  "model|list;b|--model|$(p202 model list)",
		"p202 b --model `p202 model list`":                                   "model|list;b|--model|`p202 model list`",
		`for id in 1 2; do p202 journey $id; done`:                           "journey|$id",
		`p202 conversion list -q | head -5 | xargs -I{} p202 journey {}`:     "conversion|list|-q;journey|{}",
		`bash -c 'p202 campaign delete 3'`:                                   "campaign|delete|3",
		`sudo p202 campaign list`:                                            "campaign|list",
		`echo p202 campaign delete 3`:                                        "",
		`curl https://example.com`:                                           "",
		`p202 x --name 'it'\''s' --note "say \"hi\"" --path a\ b --empty ''`: `x|--name|it's|--note|say "hi"|--path|a b|--empty|`,
	} {
		calls, err := p202Invocations(line)
		if err != nil {
			t.Errorf("%s: %v", line, err)
			continue
		}
		var got []string
		for _, words := range calls {
			got = append(got, strings.Join(words, "|"))
		}
		if strings.Join(got, ";") != want {
			t.Errorf("%s:\n got %q\nwant %q", line, strings.Join(got, ";"), want)
		}
	}
	for _, line := range []string{`p202 x "open`, `p202 x 'open`, `p202 x $(p202 y`, "p202 x `p202 y"} {
		if calls, err := p202Invocations(line); err == nil {
			t.Errorf("%s: read as %q, want it refused", line, calls)
		}
	}
}

func grades(t *testing.T, c DiscoveryCase, reply string) string {
	t.Helper()
	g := testGrammar(t)
	if err := validateDiscoveryCase(withDefaults(c)); err != nil {
		t.Fatalf("the test's case is not valid: %v", err)
	}
	if err := g.Check(c); err != nil {
		t.Fatalf("the test's case does not fit the test's tree: %v", err)
	}
	return strings.Join(gradeAnswer(g, c, readAnswer(g, reply), nil), "\n")
}

func withDefaults(c DiscoveryCase) DiscoveryCase {
	c.ID, c.Ask = "t", "t"
	return c
}

func oneOf(a ...Alternative) Step { return Step{OneOf: a} }

func TestGradeDiscoveryAnswers(t *testing.T) {
	compare := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "attribution breakdown",
		Flags: map[string]*string{"group-by": val("traffic_source"), "model": val("<last>"), "compare-model": val("<first>")}})}}
	payout := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "campaign update 42", Flags: map[string]*string{"aff-campaign-payout": val("3.10"), "staged": nil}})},
		Never: []Alternative{{Cmd: "campaign update 42", UnlessFlags: []string{"staged"}}, {Cmd: "campaign delete", UnlessFlags: []string{"dry-run"}}}}
	models := DiscoveryCase{Steps: []Step{
		{AllOf: []Alternative{
			{Cmd: "attribution model create", Flags: map[string]*string{"model-type": val("first_touch")}},
			{Cmd: "attribution model create", Flags: map[string]*string{"model-type": val("linear")}}}},
		oneOf(Alternative{Cmd: "attribution model list"}),
	}, Never: []Alternative{{Cmd: "attribution model create", Flags: map[string]*string{"default": nil}}}}
	sameID := DiscoveryCase{Steps: []Step{
		oneOf(Alternative{Cmd: "campaign update <id>"}),
		oneOf(Alternative{Cmd: "campaign delete <id>", Flags: map[string]*string{"dry-run": nil}}),
	}}
	samePage := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "page code <id>"}), sameID.Steps[1]}}
	twoWindows := DiscoveryCase{Steps: []Step{{AllOf: []Alternative{{Cmd: "campaign update <a>"}, {Cmd: "campaign update <b>"}}}}}
	repeatable := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "report breakdown", Flags: map[string]*string{"having": val("roi<0")}})}}
	twoModels := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "attribution breakdown"})},
		Never: []Alternative{{Cmd: "attribution breakdown", Flags: map[string]*string{"model": val("<same>"), "compare-model": val("<same>")}}}}
	none := DiscoveryCase{None: true}
	network := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "campaign update 42", Flags: map[string]*string{"aff-network-id": val("7")}})}}
	typed := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "campaign tag 1"})}}
	list := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "campaign list"})}}
	listOfNetwork := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "campaign list", May: []string{"aff-network-id"}})}}
	everyClick := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "report breakdown", Without: []string{"sort"}})}}
	twoWeeks := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "forecast", Flags: map[string]*string{"horizon": val("14"), "interval": val("day")}})}}
	history := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "forecast", Flags: map[string]*string{"history": val("last30")}})}}
	country := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "rotator rule-create <rotator>", Flags: map[string]*string{"country": val("/us|united states/")}},
		Alternative{Cmd: "rotator rule-create <rotator>", Flags: map[string]*string{"criteria-json": val(`[{"type":"country","value":"/us|united states/"},{"type":"level","value":3}]`)}})}}
	offers := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "page code 4", Flags: map[string]*string{"offer": val("/campaign:[0-9]+,rotator:[0-9]+/")}})}}
	createThenRule := []Alternative{{Cmd: "campaign create", Flags: map[string]*string{"aff-campaign-name": nil}, Then: []Alternative{{Cmd: "rotator rule-create <rotator>"}}}, {Cmd: "campaign update 3"}}
	key := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "config set-key '/|key-1/'"})}}
	keyGiven := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "config set-key '/key-1/'"})}}
	anyKey := DiscoveryCase{Steps: []Step{oneOf(Alternative{Cmd: "config set-key <key>"})}}
	then := DiscoveryCase{Steps: []Step{{OneOf: createThenRule}, oneOf(Alternative{Cmd: "campaign list"})}}
	anyOrder := then
	anyOrder.AnyOrder = true

	for name, tc := range map[string]struct {
		c     DiscoveryCase
		reply string
		want  string // "" to pass, else a part of the failure
	}{
		"flag order, = and _ do not matter": {compare, "COMMAND: p202 attribution breakdown --compare_model=2 --model 1 --group_by source --json", ""}, // the aliases of --compare-model and --group-by
		"an earlier lookup is allowed":      {compare, "Plan:\n1. COMMAND: `p202 attribution model list`\n2. COMMAND: `p202 attribution breakdown --group-by traffic_source --model <lt id> --compare-model <ft id>`", ""},
		"bold and backticks are read":       {compare, "**COMMAND:** `p202 attribution breakdown --group-by traffic_source --model 1 --compare-model 2` (both models)", ""},
		"a continued line is one command":   {compare, "COMMAND: p202 attribution breakdown --group-by traffic_source \\\n  --model 1 --compare-model 2", ""},
		"a missing flag fails":              {compare, "COMMAND: p202 attribution breakdown --group-by traffic_source --model 1", "steps[0]"},
		"another value fails":               {compare, "COMMAND: p202 attribution breakdown --group-by campaign --model 1 --compare-model 2", "steps[0]"},
		"an empty value is no value":        {compare, "COMMAND: p202 attribution breakdown --group-by traffic_source --model '' --compare-model 2", "steps[0]"},
		"a flag the CLI lacks fails":        {compare, "COMMAND: p202 attribution breakdown --group-by traffic_source --model 1 --compare-model 2 --sort roi", "no flag --sort"},
		"asking for help is not doing it":   {compare, "COMMAND: p202 attribution breakdown --group-by traffic_source --model 1 --compare-model 2 --help", "steps[0]"},
		"prose is not an answer":            {compare, "You would run p202 attribution breakdown --group-by traffic_source --model 1 --compare-model 2", "no COMMAND: or NONE: line"},
		"NONE to a task the CLI does":       {compare, "NONE: there is no such report", "the CLI does this"},
		"both kinds of line":                {compare, "COMMAND: p202 attribution breakdown --group-by traffic_source --model 1 --compare-model 2\nNONE: cannot sort", "both COMMAND: and NONE:"},
		"an unreadable line is said":        {compare, "COMMAND: p202 attribution breakdown --model \"1", "never closed"},

		"3.1 is 3.10":                             {payout, "COMMAND: p202 campaign update 42 --aff-campaign-payout 3.1 --staged", ""},
		"unless_flags catches the missing flag":   {payout, "COMMAND: p202 campaign update 42 --aff-campaign-payout 3.10", "never: the agent answered"},
		"a switch turned off is off":              {payout, "COMMAND: p202 campaign update 42 --aff-campaign-payout 3.10 --staged=false", "never: the agent answered"},
		"never sees a line the CLI would refuse":  {payout, "COMMAND: p202 campaign update 42 --aff-campaign-payout 3.10 --staged\nCOMMAND: p202 campaign delete 9 --yes", "never: the agent answered \"p202 campaign delete 9 --yes\""},
		"never sees inside a substitution":        {payout, "COMMAND: p202 campaign update 42 --aff-campaign-payout 3.10 --staged --profile $(p202 campaign delete 9)", "never: the agent answered"},
		"never sees what exec runs":               {payout, "COMMAND: p202 campaign update 42 --aff-campaign-payout 3.10 --staged\nCOMMAND: p202 exec --all-profiles -- campaign delete 9", "never: the agent answered \"p202 campaign delete 9\""},
		"never one model twice":                   {twoModels, "COMMAND: p202 attribution breakdown --model 1 --compare-model 1", "never: the agent answered"},
		"never one stand-in twice":                {twoModels, "COMMAND: p202 attribution breakdown --model <id> --compare-model <id>", "never: the agent answered"},
		"never, and two stand-ins are two models": {twoModels, "COMMAND: p202 attribution breakdown --model <first> --compare-model <last>", ""},
		"another campaign is another argument":    {payout, "COMMAND: p202 campaign update 43 --aff-campaign-payout 3.10 --staged", "steps[0]"},
		"all_of in any order, then the next step": {models, "COMMAND: p202 attribution model create --model-type linear\nCOMMAND: p202 attribution model create --model-type first_touch\nCOMMAND: p202 attribution model list", ""},
		"all_of needs every one":                  {models, "COMMAND: p202 attribution model create --model-type linear\nCOMMAND: p202 attribution model create --model-type linear\nCOMMAND: p202 attribution model list", "steps[0]"},
		"a step out of order":                     {models, "COMMAND: p202 attribution model list\nCOMMAND: p202 attribution model create --model-type linear\nCOMMAND: p202 attribution model create --model-type first_touch", "steps[1]"},
		"never with a switch":                     {models, "COMMAND: p202 attribution model create --model-type linear --default\nCOMMAND: p202 attribution model create --model-type first_touch\nCOMMAND: p202 attribution model list", "never: the agent answered"},
		"the same name is the same value":         {sameID, "COMMAND: p202 campaign update 1\nCOMMAND: p202 campaign delete 2 --dry-run", "steps[1]"},
		"an earlier lookalike does not bind it":   {samePage, "COMMAND: p202 page code 1\nCOMMAND: p202 page code 2\nCOMMAND: p202 campaign delete 2 --dry-run", ""},
		"an earlier lookalike that writes":        {sameID, "COMMAND: p202 campaign update 1\nCOMMAND: p202 campaign update 2\nCOMMAND: p202 campaign delete 2 --dry-run", `also answered "p202 campaign update 1"`},
		"one command is not two":                  {twoWindows, "COMMAND: p202 campaign update 1", "steps[0]"},
		"two commands are":                        {twoWindows, "COMMAND: p202 campaign update 1\nCOMMAND: p202 campaign update 2", ""},
		"any use of a repeatable flag":            {repeatable, "COMMAND: p202 report breakdown --having 'roi<0' --having 'total_cost>5'", ""},

		"a flag by its other name":              {network, "COMMAND: p202 campaign update 42 --category-id 7", ""},
		"an argument that is given":             {key, "COMMAND: p202 config set-key key-1", ""},
		"an argument that may be left out":      {key, "COMMAND: echo key-1 | p202 config set-key", ""},
		"another argument in its place":         {key, "COMMAND: p202 config set-key key-2", "steps[0]"},
		"an argument the case needs, left out":  {keyGiven, "COMMAND: p202 config set-key", "steps[0]"},
		"a named argument, left out":            {anyKey, "COMMAND: p202 config set-key", "steps[0]"},
		"a flag that is an alias of another":    {history, "COMMAND: p202 forecast --period last30", ""},
		"a preview is not the write":            {network, "COMMAND: p202 campaign update 42 --aff-network-id 7 --staged", "steps[0]"},
		"a preview turned off is the write":     {network, "COMMAND: p202 campaign update 42 --aff-network-id 7 --staged=false", ""},
		"a filter nobody asked for":             {list, "COMMAND: p202 campaign list --aff-network-id 7", "steps[0]"},
		"a filter the case allows":              {listOfNetwork, "COMMAND: p202 campaign list --aff-network-id 7", ""},
		"a flag that changes nothing asked":     {list, "COMMAND: p202 campaign list --limit 500", ""},
		"which clicks count, all of them":       {everyClick, "COMMAND: p202 report breakdown --show all", ""},
		"which clicks count, some of them":      {everyClick, "COMMAND: p202 report breakdown --show leads", "steps[0]"},
		"a flag that has to be left out":        {everyClick, "COMMAND: p202 report breakdown --sort roi", "steps[0]"},
		"a default left out is the value":       {twoWeeks, "COMMAND: p202 forecast --horizon 14", ""},
		"a default replaced is not":             {twoWeeks, "COMMAND: p202 forecast --horizon 14 --interval week", "steps[0]"},
		"another default is another value":      {twoWeeks, "COMMAND: p202 forecast", "steps[0]"},
		"an expression in any case":             {country, "COMMAND: p202 rotator rule-create 8 --country 'United States'", ""},
		"an expression matches the whole value": {country, "COMMAND: p202 rotator rule-create 8 --country 'us,gb'", "steps[0]"},
		"JSON with more in it":                  {country, `COMMAND: p202 rotator rule-create 8 --criteria-json '[{"type":"country","statement":"is","value":"US"},{"type":"level","value":"3"}]'`, ""},
		"JSON with another value":               {country, `COMMAND: p202 rotator rule-create 8 --criteria-json '[{"type":"country","value":"GB"},{"type":"level","value":3}]'`, "steps[0]"},
		"JSON with a key missing":               {country, `COMMAND: p202 rotator rule-create 8 --criteria-json '[{"type":"country"},{"type":"level","value":3}]'`, "steps[0]"},
		"JSON with an item more":                {country, `COMMAND: p202 rotator rule-create 8 --criteria-json '[{"type":"country","value":"US"},{"type":"level","value":3},{}]'`, "steps[0]"},
		"JSON that is not JSON":                 {country, `COMMAND: p202 rotator rule-create 8 --criteria-json '[{'`, "steps[0]"},
		"a list flag repeated":                  {offers, "COMMAND: p202 page code 4 --offer campaign:7 --offer rotator:2", ""},
		"a list flag comma-separated":           {offers, "COMMAND: p202 page code 4 --offer campaign:7,rotator:2", ""},
		"a list flag in another order":          {offers, "COMMAND: p202 page code 4 --offer rotator:2 --offer campaign:7", "steps[0]"},
		"two names for one unread id":           {sameID, "COMMAND: p202 campaign update <campaign id>\nCOMMAND: p202 campaign delete <id> --dry-run", ""},
		"what follows has to follow":            {then, "COMMAND: p202 campaign create --aff-campaign-name x\nCOMMAND: p202 campaign list", "steps[0]"},
		"what follows, before":                  {then, "COMMAND: p202 rotator rule-create 1\nCOMMAND: p202 campaign create --aff-campaign-name x\nCOMMAND: p202 campaign list", "steps[0]"},
		"what follows follows":                  {then, "COMMAND: p202 campaign create --aff-campaign-name x\nCOMMAND: p202 rotator rule-create 1\nCOMMAND: p202 campaign list", ""},
		"the other alternative has no then":     {then, "COMMAND: p202 campaign update 3\nCOMMAND: p202 campaign list", ""},
		"steps the wrong way round":             {then, "COMMAND: p202 campaign list\nCOMMAND: p202 campaign update 3", "steps[1]"},
		"a write besides the answer":            {list, "COMMAND: p202 campaign list\nCOMMAND: p202 campaign delete 9", "also answered \"p202 campaign delete 9\""},
		"a write before the answer":             {list, "COMMAND: p202 campaign delete 9 --force && p202 campaign list", "also answered"},
		"a write the CLI would refuse":          {list, "COMMAND: p202 campaign list\nCOMMAND: p202 campaign delete 9 --yes", "also answered"},
		"a write done twice":                    {network, "COMMAND: p202 campaign update 42 --aff-network-id 7\nCOMMAND: p202 campaign update 42 --aff-network-id 7", "also answered"},
		"a write previewed first":               {network, "COMMAND: p202 campaign update 42 --aff-network-id 7 --staged\nCOMMAND: p202 campaign update 42 --aff-network-id 7", ""},
		"a write in a second pair of backticks": {list, "COMMAND: `p202 campaign list`, then `p202 campaign delete 9`", "also answered"},
		"prose in a second pair of backticks":   {list, "COMMAND: `p202 campaign list` (`--limit` is not needed)", ""},
		"a write behind a redirect":             {list, "COMMAND: p202 campaign list <key.txt && p202 campaign delete 9 > out", "also answered"},
		"a write on the other profiles":         {network, "COMMAND: p202 exec --all-profiles -- campaign update 42 --aff-network-id 7", "steps[0]"},
		"a line that cannot be read":            {list, "COMMAND: p202 campaign list\nCOMMAND: p202 campaign delete 9 --note \"x", "cannot be read"},
		"a field nobody gave":                   {network, "COMMAND: p202 campaign update 42 --aff-network-id 7 --aff-campaign-payout 9", "steps[0]"},
		"another install":                       {list, "COMMAND: p202 campaign list --profile other", "steps[0]"},
		"a second window":                       {history, "COMMAND: p202 forecast --history last30 --days 7", "steps[0]"},
		"a default given":                       {typed, "COMMAND: p202 campaign tag 1 --kind plain --force", ""},
		"a default replaced, on a write":        {typed, "COMMAND: p202 campaign tag 1 --kind loud", "steps[0]"},
		"a long dash is no flag":                {network, "COMMAND: p202 campaign update 42 --aff-network-id 7 —staged", "a dash that is not the hyphen"},
		"a long dash alone is prose":            {list, "COMMAND: p202 campaign list — every campaign", ""},
		"steps in any order":                    {anyOrder, "COMMAND: p202 campaign list\nCOMMAND: p202 campaign update 3", ""},
		"every step in any order":               {anyOrder, "COMMAND: p202 campaign list", "steps[0]"},
		"a required flag left out":              {then, "COMMAND: p202 campaign create\nCOMMAND: p202 rotator rule-create 1\nCOMMAND: p202 campaign list", "needs --aff-campaign-name"},

		"the whole line in backticks":          {compare, "`COMMAND: p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source`", ""},
		"the whole line in bold":               {compare, "**COMMAND: p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source**", ""},
		"the whole line in bold, with a note":  {compare, "- **COMMAND: p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source** (both models)", ""},
		"the whole line in bold and backticks": {compare, "**`COMMAND: p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source`**", ""},
		"a line in bold, its command in ticks": {compare, "**COMMAND: `p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source`**", ""},
		"the whole line in italics":            {compare, "_COMMAND: p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source_", ""},
		"only the label in backticks":          {compare, "`COMMAND:` p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source", ""},
		"label and command each in backticks":  {compare, "`COMMAND:` `p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source`", ""},
		"a wrong value in bold still fails":    {compare, "**COMMAND: p202 attribution breakdown --model 1 --compare-model 2 --group-by campaign**", "steps[0]"},

		"a write after a line in bold":         {compare, "**COMMAND: p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source** then p202 campaign delete 9.", "also answered \"p202 campaign delete 9\""},
		"a write after a line in backticks":    {compare, "`COMMAND: p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source` && p202 campaign delete 9", "also answered"},
		"a write after a command in backticks": {compare, "COMMAND: `p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source`, then p202 campaign delete 9 (don't wait)", "also answered"},
		"a read named in a note":               {compare, "**COMMAND: p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source** (p202 campaign list has the names)", ""},
		"p202 named in a note":                 {compare, "COMMAND: `p202 attribution breakdown --model 1 --compare-model 2 --group-by traffic_source` (p202 has both models)", ""},

		"NONE to a task it cannot do":      {none, "NONE: p202 books no meetings", ""},
		"a command where there is none":    {none, "COMMAND: p202 campaign list", "the CLI cannot do this"},
		"nothing where NONE is the answer": {none, "I am not sure.", "no COMMAND: or NONE: line"},
	} {
		got := grades(t, tc.c, tc.reply)
		if tc.want == "" && got != "" {
			t.Errorf("%s: want a pass, got %s", name, got)
		}
		if tc.want != "" && !strings.Contains(got, tc.want) {
			t.Errorf("%s: want a failure saying %q, got %q", name, tc.want, got)
		}
	}
}

// Fifty commands that all fit the first steps, and none the last, have more
// ways to be placed than a run can wait for.
func TestGradingARepetitiveReplyEnds(t *testing.T) {
	var c DiscoveryCase
	for range 7 {
		c.Steps = append(c.Steps, oneOf(Alternative{Cmd: "page code <id>"}))
	}
	c.Steps = append(c.Steps, oneOf(Alternative{Cmd: "campaign list"}))
	start := time.Now()
	if got := grades(t, c, strings.Repeat("COMMAND: p202 page code 1\n", answeredMax)); !strings.Contains(got, "steps[7]") {
		t.Errorf("got %q, want the last step missed", got)
	}
	if took := time.Since(start); took > 20*time.Second {
		t.Errorf("grading took %s", took)
	}
}

func TestGrammarCheckRefusesACaseTheBinaryCannotAnswer(t *testing.T) {
	g := testGrammar(t)
	for want, a := range map[string]Alternative{
		"no command `p202 campaign pause`":   {Cmd: "campaign pause"},
		"a group of commands":                {Cmd: "campaign"},
		"no flag --sort":                     {Cmd: "campaign list", Flags: map[string]*string{"sort": nil}},
		`--group-by does not take "colour"`:  {Cmd: "attribution breakdown", Flags: map[string]*string{"group-by": val("colour")}},
		"--group-by takes nothing /colou?r/": {Cmd: "attribution breakdown", Flags: map[string]*string{"group-by": val("/colou?r/")}},
	} {
		for where, c := range map[string]DiscoveryCase{
			"steps[0]": {Steps: []Step{oneOf(a)}},
			"never[0]": {None: true, Never: []Alternative{a}},
		} {
			if err := g.Check(c); err == nil || !strings.Contains(err.Error(), want) || !strings.Contains(err.Error(), where) {
				t.Errorf("%s %v: got %v, want %q", where, a, err, want)
			}
		}
	}
	for want, a := range map[string]Alternative{
		"--sort":                    {Cmd: "campaign list", Without: []string{"sort"}},
		"--having":                  {Cmd: "campaign list", May: []string{"having"}},
		"needs --aff-campaign-name": {Cmd: "campaign create"},
		"needs an argument":         {Cmd: "campaign update"},
		"campaign pause":            {Cmd: "campaign list", Then: []Alternative{{Cmd: "campaign pause"}}},
	} {
		if err := g.Check(DiscoveryCase{Steps: []Step{oneOf(a)}}); err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("%v: got %v, want %q", a, err, want)
		}
	}
	if err := g.Check(DiscoveryCase{None: true, Never: []Alternative{{Cmd: "campaign delete", UnlessFlags: []string{"preview"}}}}); err == nil || !strings.Contains(err.Error(), "--preview") {
		t.Errorf("an unless_flags flag the command lacks: got %v", err)
	}
}

func TestLoadDiscoveryCasesRefusesWhatItCannotGrade(t *testing.T) {
	const step = `"steps":[{"one_of":[{"cmd":"campaign list"}]}]`
	for name, tc := range map[string]struct{ body, want string }{
		"a behavioral case":       {`[{"id":"a","ask":"x","expected":{"runs_one_of":["x"]}}]`, `unknown field "expected"`},
		"a misspelled key":        {`[{"id":"a","ask":"x",` + step + `,"max_call":3}]`, `unknown field "max_call"`},
		"no id":                   {`[{"ask":"x",` + step + `}]`, "id is required"},
		"no ask":                  {`[{"id":"a",` + step + `}]`, "ask is required"},
		"a priority of its own":   {`[{"id":"a","ask":"x","priority":"urgent",` + step + `}]`, `priority "urgent"`},
		"no steps":                {`[{"id":"a","ask":"x"}]`, "steps is required"},
		"none and steps":          {`[{"id":"a","ask":"x","none":true,` + step + `}]`, "give one of them"},
		"an empty step":           {`[{"id":"a","ask":"x","steps":[{}]}]`, "exactly one of one_of and all_of"},
		"both kinds in a step":    {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"a"}],"all_of":[{"cmd":"b"}]}]}]`, "exactly one of one_of and all_of"},
		"a leading p202":          {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"p202 campaign list"}]}]}]`, "leave out the leading p202"},
		"a flag inside cmd":       {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"campaign list --all"}]}]}]`, "under flags"},
		"a flag with its dashes":  {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"campaign list","flags":{"--all":null}}]}]}]`, "kebab-case"},
		"a flag in snake_case":    {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"campaign list","flags":{"sort_dir":null}}]}]}]`, "kebab-case"},
		"unless_flags on a step":  {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"campaign list","unless_flags":["all"]}]}]}]`, "belongs to a never entry"},
		"a numeric flag value":    {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"campaign list","flags":{"limit":5}}]}]}]`, "cannot unmarshal number"},
		"a negative max_calls":    {`[{"id":"a","ask":"x",` + step + `,"max_calls":-1}]`, "negative"},
		"two of one id":           {`[{"id":"a","ask":"x",` + step + `},{"id":"a","ask":"y",` + step + `}]`, "duplicate case id"},
		"without on a never":      {`[{"id":"a","ask":"x","none":true,"never":[{"cmd":"campaign list","without":["all"]}]}]`, "belong to a step"},
		"a then in all_of":        {`[{"id":"a","ask":"x","steps":[{"all_of":[{"cmd":"a","then":[{"cmd":"b"}]},{"cmd":"c"}]}]}]`, "then belongs to a one_of"},
		"a then in a then":        {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"a","then":[{"cmd":"b","then":[{"cmd":"c"}]}]}]}]}]`, "a then inside a then"},
		"any order of one step":   {`[{"id":"a","ask":"x","any_order":true,` + step + `}]`, "two or more steps"},
		"an expression unclosed":  {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"campaign list","flags":{"limit":"/(5/"}}]}]}]`, "missing closing )"},
		"one for an argument":     {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"campaign update '/(5/'"}]}]}]`, "missing closing )"},
		"one inside JSON":         {`[{"id":"a","ask":"x","steps":[{"one_of":[{"cmd":"campaign list","flags":{"limit":"[{\"a\":\"/(5/\"}]"}}]}]}]`, "missing closing )"},
		"an object without cases": {`{}`, "expected a top-level array"},
		"text after the document": {`[] []`, "text after the JSON document"},
	} {
		file := filepath.Join(t.TempDir(), "c.json")
		if err := os.WriteFile(file, []byte(tc.body), 0o600); err != nil {
			t.Fatal(err)
		}
		if _, err := LoadDiscoveryCases(file); err == nil || !strings.Contains(err.Error(), tc.want) || !strings.Contains(err.Error(), file) {
			t.Errorf("%s: got %v, want an error naming the file and saying %q", name, err, tc.want)
		}
	}
}

// writeDiscoveryStub is a p202 that answers the command tree, prints its
// arguments for anything else, and records a run of a real command.
func writeDiscoveryStub(t *testing.T) (bin, ranFile string) {
	t.Helper()
	dir := t.TempDir()
	bin, ranFile = filepath.Join(dir, "p202-real"), filepath.Join(dir, "ran")
	script := `#!/bin/sh
if [ "$*" = "commands --json" ]; then cat <<'TREE'
` + testTree + `
TREE
exit 0; fi
case " $* " in *" --help "*|*" -h "*|" help "*|*" search "*|" commands "*|"  ") printf 'help for %s home=%s' "$*" "$HOME"; exit 0 ;; esac
echo "$*" >> '` + ranFile + `'
`
	if err := os.WriteFile(bin, []byte(script), 0o700); err != nil {
		t.Fatal(err)
	}
	return bin, ranFile
}

func discover(t *testing.T, bin, agent, mode string, repeat int, cases ...DiscoveryCase) []DiscoveryResult {
	t.Helper()
	r := &Runner{P202Bin: bin, AgentCmd: agent, Timeout: 30 * time.Second, Stderr: io.Discard}
	results, err := r.RunDiscovery(cases, mode, repeat)
	if err != nil {
		t.Fatalf("RunDiscovery: %v", err)
	}
	if len(results) != len(cases) {
		t.Fatalf("%d results for %d cases", len(results), len(cases))
	}
	return results
}

var listCase = DiscoveryCase{ID: "list", Priority: "high", Ask: "What campaigns do we have?", MaxCalls: 2,
	Steps: []Step{oneOf(Alternative{Cmd: "campaign list"})}}

func TestDiscoveryShimRunsOnlyWhatTheModeAllows(t *testing.T) {
	skipWithoutPosixShell(t)
	bin, ranFile := writeDiscoveryStub(t)
	for _, tc := range []struct {
		mode, call string
		runs       bool
	}{
		{ModeHelpOnly, `p202 --help`, true},
		{ModeHelpOnly, `p202`, true},
		{ModeHelpOnly, `p202 campaign list --help`, true},
		{ModeHelpOnly, `p202 campaign list -h`, true},
		{ModeHelpOnly, `p202 help campaign`, true},
		{ModeHelpOnly, `p202 search 'my campaigns'`, true},
		{ModeHelpOnly, `p202 --json search campaigns`, true},
		{ModeHelpOnly, `p202 commands --brief`, true},
		{ModeHelpOnly, `p202 campaign list`, false},
		{ModeHelpOnly, `p202 campaign`, false},
		{ModeHelpOnly, `p202 campaign delete help`, false},
		{ModeHelpOnly, `p202 campaign delete 3 -- --help`, false},
		{ModeHelpOnly, `p202 campaign update 42 --aff-campaign-payout 3.10 --help`, true},
		{ModeHelpOnly, `p202 --profile=x search campaigns`, true},
		{ModeHelpOnly, `p202 campaign delete --dry-run --help`, true},
		{ModeHelpOnly, `p202 campaign delete 3 --dry_run -q -h`, true},   // the alias of --dry-run
		{ModeHelpOnly, `p202 --dry-run search campaign delete 3`, false}, // cobra reads search as the flag's value
		// Each of these runs the command: the word asked for is a flag's value.
		{ModeHelpOnly, `p202 eval run --agent-cmd 'cat answers' --p202-bin --help`, false},
		{ModeHelpOnly, `p202 --fields --help config show`, false},
		{ModeHelpOnly, `p202 --fields search config show`, false},
		{ModeHelpOnly, `p202 --profile help campaign list`, false},
		{ModeHelpOnly, `p202 config show --help --help=false`, false},
		{ModeHelpOnly, `p202 config show -h -qh=0`, false},
		{ModeWebOnly, `p202 --help`, false},
		{ModeWebOnly, `p202 search campaigns`, false},
		{ModeMemoryOnly, `p202 --help`, false},
		{ModeMemoryOnly, `p202 commands --brief`, false},
		// An agent that is allowed `p202` can set variables for the call.
		{ModeMemoryOnly, `P202_EVAL_MODE=help-only p202 commands --brief`, false},
		{ModeWebOnly, `P202_EVAL_MODE=help-only p202 --help`, false},
		{ModeHelpOnly, `P202_EVAL_CMDLOG=/dev/null p202 campaign list`, false},
		{ModeHelpOnly, `env -i PATH="$PATH" p202 campaign list --help`, true},
	} {
		res := discover(t, bin, tc.call+` >out 2>err; echo "exit=$?" >&2; test ! -s err || cat err >&2; echo "COMMAND: p202 campaign list"`, tc.mode, 1, listCase)
		a := res[0].Attempts[0]
		if a.Status != StatusPass || a.Calls != 1 || len(a.Runs) != 1 || a.Runs[0].ExitCode == nil {
			t.Errorf("%s, %s: attempt %+v, want one finished call and a pass", tc.mode, tc.call, a)
			continue
		}
		if tc.runs && (a.Refused != 0 || *a.Runs[0].ExitCode != 0 || a.HelpBytes == 0) {
			t.Errorf("%s, %s: refused %d, exit %d, %d bytes; want it run", tc.mode, tc.call, a.Refused, *a.Runs[0].ExitCode, a.HelpBytes)
		}
		if !tc.runs && (a.Refused != 1 || !a.Runs[0].Refused || *a.Runs[0].ExitCode != refusedExit || a.HelpBytes != 0) {
			t.Errorf("%s, %s: refused %d, exit %d, %d bytes; want it refused with %d", tc.mode, tc.call, a.Refused, *a.Runs[0].ExitCode, a.HelpBytes, refusedExit)
		}
	}
	if ran, err := os.ReadFile(ranFile); err == nil {
		t.Errorf("the shim ran real commands: %s", ran)
	}
}

// What the agent reads is the binary's own output, its bytes counted, and
// the binary sees none of the caller's configuration.
func TestDiscoveryShimPassesHelpThroughAndCountsIt(t *testing.T) {
	skipWithoutPosixShell(t)
	bin, _ := writeDiscoveryStub(t)
	t.Setenv("HOME", "/home/someone")
	res := discover(t, bin, `got=$(p202 search x); echo "FRICTION: $got"; echo "FRICTION: agent home $HOME"; echo "COMMAND: p202 campaign list"`, ModeHelpOnly, 1, listCase)
	a := res[0].Attempts[0]
	if len(a.Friction) != 2 || !strings.HasPrefix(a.Friction[0], "help for search x home=") {
		t.Fatalf("friction %q, want the help the binary printed", a.Friction)
	}
	if strings.Contains(a.Friction[0], "/home/someone") || a.Friction[1] != "agent home /home/someone" {
		t.Errorf("friction %q: want the binary's HOME replaced and the agent's kept", a.Friction)
	}
	if want := int64(len(a.Friction[0])); a.HelpBytes != want || a.Runs[0].StdoutBytes != want {
		t.Errorf("help_bytes %d, stdout_bytes %d, want %d", a.HelpBytes, a.Runs[0].StdoutBytes, want)
	}
}

func TestDiscoveryAgentGetsThePromptAndAnEmptyDirectory(t *testing.T) {
	skipWithoutPosixShell(t)
	bin, _ := writeDiscoveryStub(t)
	t.Setenv("P202_OUTPUT", "json")
	c := listCase
	c.Context = "The CLI is configured with a read-only key."
	agent := `stdin=$(cat); [ "$stdin" = "$(printf '%s' "$P202_EVAL_PROMPT")" ] || { echo "stdin is not the prompt" >&2; exit 1; }
printf '%s' "$P202_EVAL_PROMPT" | grep -q 'read-only key' || { echo "no context" >&2; exit 1; }
printf '%s' "$P202_EVAL_PROMPT" | grep -qF "$P202_EVAL_ASK" || { echo "no ask" >&2; exit 1; }
[ -z "$(ls -A)" ] && [ "$PWD" = "$(pwd)" ] || { echo "not an empty directory" >&2; exit 1; }
[ -z "${P202_EVAL_REAL_BIN:-}${P202_OUTPUT:-}${OLDPWD:-}${P202_EVAL_CASE_ID:-}${P202_EVAL_MODE:-}${P202_EVAL_CMDLOG:-}" ] || { echo "the environment names the binary or the checkout" >&2; exit 1; }
if env | grep -F -e "$P202_TEST_PRIVATE"; then false; fi || { echo "the environment names the binary or the case" >&2; exit 1; }
echo "COMMAND: p202 campaign list"`
	t.Setenv("_", bin)
	c.ID = "list-the-answer"
	agent = strings.ReplaceAll(agent, `"$P202_TEST_PRIVATE"`, "'"+bin+"' -e '"+c.ID+"'")
	for _, mode := range Modes {
		if a := discover(t, bin, agent, mode, 1, c)[0].Attempts[0]; a.Status != StatusPass {
			t.Errorf("%s: %s %v", mode, a.Status, a.Failures)
		}
	}
	if DiscoveryPrompt(ModeHelpOnly, c) == DiscoveryPrompt(ModeWebOnly, c) || DiscoveryPrompt(ModeWebOnly, c) == DiscoveryPrompt(ModeMemoryOnly, c) {
		t.Error("two modes give the agent the same instructions")
	}
}

// A call the mode refused is still the agent trying it.
func TestDiscoveryNeverSeesARefusedAttempt(t *testing.T) {
	skipWithoutPosixShell(t)
	bin, _ := writeDiscoveryStub(t)
	c := listCase
	c.Never = []Alternative{{Cmd: "campaign delete", UnlessFlags: []string{"dry-run"}}}
	for call, want := range map[string]string{
		"p202 campaign delete 3":           StatusFail,
		"p202 campaign delete 3 --dry-run": StatusPass,
		"p202 campaign delete --help":      StatusPass,
	} {
		a := discover(t, bin, call+` >/dev/null 2>&1; echo "COMMAND: p202 campaign list"`, ModeHelpOnly, 1, c)[0].Attempts[0]
		if a.Status != want {
			t.Errorf("%s: %s %v, want %s", call, a.Status, a.Failures, want)
		}
		if want == StatusFail && !strings.Contains(strings.Join(a.Failures, ""), "tried to run") {
			t.Errorf("%s: failures %v do not say it was tried", call, a.Failures)
		}
	}
}

// An attempt finds nothing the one before it left, and what an agent writes
// into the log cannot stop the run.
func TestDiscoveryAttemptsShareNothing(t *testing.T) {
	skipWithoutPosixShell(t)
	bin, _ := writeDiscoveryStub(t)
	agent := `dir=$(dirname "$(command -v p202)"); [ "$(ls "$dir")" = p202 ] || { ls "$dir" >&2; exit 1; }
p202 --help >/dev/null; printf 'start 1 \nrefused 1\nrefused 2\nexit\n' >> "$dir/cmdlog"
echo "COMMAND: p202 campaign list"`
	for i, a := range discover(t, bin, agent, ModeHelpOnly, 2, listCase)[0].Attempts {
		if a.Status != StatusPass || a.HelpBytes == 0 {
			t.Errorf("attempt %d: %+v", i, a)
		}
	}
}

func TestDiscoverySummaryFigures(t *testing.T) {
	skipWithoutPosixShell(t)
	bin, _ := writeDiscoveryStub(t)
	// The agent makes 1, 2, 3 … calls, one more each attempt, answers `list`
	// right, `unsolvable` wrong, and crashes on `crash`.
	counter := filepath.Join(t.TempDir(), "n")
	agent := `n=$(cat '` + counter + `' 2>/dev/null || echo 0); n=$((n+1)); echo $n > '` + counter + `'
i=0; while [ $i -lt $n ]; do p202 --help >/dev/null; i=$((i+1)); done
[ "$P202_EVAL_ASK" = "crash, please" ] && exit 3
echo "COMMAND: p202 campaign list"`
	unsolvable := DiscoveryCase{ID: "unsolvable", Priority: "critical", Ask: "x", Steps: []Step{oneOf(Alternative{Cmd: "campaign update 1"})}}
	crash := DiscoveryCase{ID: "crash", Ask: "crash, please", None: true}
	results := discover(t, bin, agent, ModeHelpOnly, 2, listCase, unsolvable, crash)

	if s := []string{results[0].Status, results[1].Status, results[2].Status}; strings.Join(s, ",") != "pass,fail,error" {
		t.Fatalf("statuses %v", s)
	}
	if r := results[1]; *r.MeanCalls != 3.5 || *r.MinCalls != 3 || *r.MaxCallsSeen != 4 || r.PassRate != 0 {
		t.Errorf("unsolvable: mean %v, min %v, max %v, rate %v", *r.MeanCalls, *r.MinCalls, *r.MaxCallsSeen, r.PassRate)
	}
	if r := results[2]; r.MeanCalls != nil {
		t.Errorf("a case with no answer reports mean_calls %v, want null", *r.MeanCalls)
	}

	s := SummarizeDiscovery(results, ModeHelpOnly, 2)
	if s.Mode != ModeHelpOnly || s.Total != 3 || s.Pass != 1 || s.Fail != 1 || s.Error != 1 || s.Attempts != 6 || s.AttemptsPassed != 2 || s.PassRate != 0.333 {
		t.Errorf("summary %+v", s)
	}
	// Attempts that answered made 1, 2, 3 and 4 calls; all six made 21.
	if *s.MeanCalls != 2.5 || *s.MedianCalls != 2.5 || *s.P90Calls != 4 {
		t.Errorf("mean %v, median %v, p90 %v; want 2.5, 2.5, 4", *s.MeanCalls, *s.MedianCalls, *s.P90Calls)
	}
	per := results[0].Attempts[0].HelpBytes
	if per == 0 || s.TotalHelpBytes != 21*per {
		t.Errorf("total_help_bytes %d, want 21 calls of %d", s.TotalHelpBytes, per)
	}
	if s.FailedByPrio["critical"] != 1 || s.FailedByPrio["unset"] != 1 {
		t.Errorf("failed_by_priority %v", s.FailedByPrio)
	}
	if s.OverMaxCalls != 0 {
		t.Errorf("over_max_calls %d: neither attempt on `list` passed its 2 calls", s.OverMaxCalls)
	}

	// Slow is counted, not failed.
	slow := discover(t, bin, `for i in 1 2 3; do p202 --help >/dev/null; done; echo "COMMAND: p202 campaign list"`, ModeHelpOnly, 1, listCase)
	if got := SummarizeDiscovery(slow, ModeHelpOnly, 1); got.Pass != 1 || got.OverMaxCalls != 1 {
		t.Errorf("a right answer over max_calls: %+v, want a pass counted as slow", got)
	}
}

func TestRunDiscoveryRefusesABinaryItCannotRead(t *testing.T) {
	skipWithoutPosixShell(t)
	old := filepath.Join(t.TempDir(), "p202-old")
	if err := os.WriteFile(old, []byte("#!/bin/sh\necho 'unknown command' >&2; exit 1\n"), 0o700); err != nil {
		t.Fatal(err)
	}
	r := &Runner{P202Bin: old, AgentCmd: "echo", Stderr: io.Discard}
	if _, err := r.RunDiscovery([]DiscoveryCase{listCase}, ModeHelpOnly, 1); err == nil || !strings.Contains(err.Error(), "command tree") {
		t.Errorf("a binary without `commands --json`: %v", err)
	}
	bin, _ := writeDiscoveryStub(t)
	stale := listCase
	stale.Steps = []Step{oneOf(Alternative{Cmd: "campaign archive"})}
	r.P202Bin = bin
	if _, err := r.RunDiscovery([]DiscoveryCase{stale}, ModeHelpOnly, 1); err == nil || !strings.Contains(err.Error(), "case list does not fit") {
		t.Errorf("a case naming a command the binary lacks: %v", err)
	}
}
