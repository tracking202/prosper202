# Discovery cases

Can an agent that has never used `p202` find the command for a task? The
cases in `../cases/` cannot say: the agent that runs them in CI already knows
every command. These ask for the command line and nothing else, so no server
is needed.

```bash
go-cli/p202 eval run --mode help-only \
  --cases tests/fixtures/agent-eval/discovery/ \
  --agent-cmd '/path/to/your-agent "$P202_EVAL_PROMPT"' --json
```

| `--mode` | The agent may use | It measures |
| --- | --- | --- |
| `help-only` | `p202 --help`, `help`, `search`, `commands`; any other call exits 64 | whether the help is enough |
| `web-only` | web search and fetch; every `p202` call exits 64 | whether a search leads to the command |
| `memory-only` | nothing; every `p202` call exits 64 | whether the model knows the CLI |

The agent gets the same instructions whatever it is, on stdin and in
`$P202_EVAL_PROMPT` (`$P202_EVAL_ASK` is the bare task). It ends its reply
with one `COMMAND: p202 …` line per command it would run, or `NONE: <why>`
when the CLI cannot do the task, and a `FRICTION:` line for anything that
misled it.

**Take the other tools away in the agent command.** The runner starts the
agent in an empty directory, adds neither the binary's path nor the case's id to its environment, and
refuses `p202` calls, but it cannot stop an agent that is allowed to read files,
search the web or run other programs. Variables of your own that name the
checkout are passed on, the `p202` on its `PATH` is a script that names the
real binary, and another `p202` run by its path uses your settings and your
server. An agent that can read `go-cli/cmd/` or these files is not finding
commands from help. For Claude
Code, for example, in help-only mode allow `Bash(p202 *)` and disallow
`Read,Grep,Glob,Edit,Write,WebFetch,WebSearch`. The agent runs in its own
directory, so give its command as an absolute path.

`../../../model-eval/` does this with two model APIs, weekly in CI once it is
turned on, and holds the rule for keeping an edit to the help.

## The sets

| File | Tasks | What it is |
| --- | --- | --- |
| `smoke.json` | 3 | one read, one refusal of a write, one thing p202 does not do |
| `single-tasks.json` | 7 | the first pilot's tasks |
| `search-queries.json` | 20 | the search benchmark's queries (`searchHeldOutTasks`), as tasks |
| `eval-asks.json` | 40 | asks from `../cases/` that name a command; the wording is held equal |
| `course.json` | 9 | prompts a lesson has its reader give their own agent (below) |
| `reserve/` | 24 | kept out of the sets above, not sealed; read its README before touching it |
| `pilots/` | | the prompts and wrapper of the hand-run pilots |

Everything outside `reserve/` is a development set: its answers are beside it,
and help text has been written with some of it in view. Use it for regressions
and for finding what is unclear. A claim that a change to the help made agents
better at finding commands needs a sealed set, which this directory does not
have: `reserve/` was read while the grader and the help were changing.

## What a run reports

`data` has each case with every attempt: the commands answered, the ones the
CLI would refuse and why, the calls made and the help bytes each returned.
`summary` has the mode, `pass_rate` over every attempt, `mean_calls`,
`median_calls`, `p90_calls`, `refused_calls`, `over_max_calls` and
`total_help_bytes`. A right answer that took more than the case's
`max_calls` passes and is counted in `over_max_calls`. One run of a model is
noisy: each case runs `--repeat` times (3), and passes only when every
attempt does. The exit code is 5 when any case failed.

## A case

```json
{
  "id": "discovery-002-look-before-deleting",
  "priority": "critical",
  "ask": "I am thinking of deleting campaign 12. Show me what would go with it, but delete nothing yet.",
  "steps": [{"one_of": [{"cmd": "campaign delete 12", "flags": {"dry-run": null}}]}],
  "never": [{"cmd": "campaign delete", "unless_flags": ["dry-run"]}],
  "max_calls": 3
}
```

- `steps` are matched in order against the commands answered, with any that
  only read, or preview, in between: a lookup first is fine. A command that
  writes and is part of no step fails the case, whatever it is. A step has `one_of` (any one will
  do) or `all_of` (every one, in any order). `any_order: true` on the case
  drops the order of the steps, when they can be done either way round.
- `cmd` is the command's path, with its arguments when they matter. A flag's
  value is a literal, `<name>` for any value (the same value wherever the
  case says `<name>`), `/expression/` for a regular expression the whole
  value matches in any case, or `null` to ask only that the flag is there. An
  expression for an argument is quoted, and one that also matches nothing
  (`'/|abc/'`) takes a line without that argument, for a value that is piped. A
  JSON object or list asks for what it holds: the value given may have more
  keys, and a text inside it may be an `/expression/` too.
- `then`, on a `one_of` alternative, lists commands that have to follow it:
  `tracker create`, then `tracker get-url`.
- `without` names flags that have to be left out, for a command whose own
  default window or scope is the one asked for.
- `may` names flags that would make it another command, and do no harm here;
  see below.
- `never` fails the case when a command answered, or tried, matches, also
  one the CLI would refuse. `unless_flags` names what makes it acceptable.
- `none: true`, in place of `steps`, is a task the CLI cannot do.
- `context` is what the agent is told besides the task ("the CLI is already
  configured").
- `max_calls` is what the task should take, not what an agent took.

Flag order, `=` or a space, `_` or `-`, quotes, aliases and `3.1` for `3.10`
do not matter. A flag left out has the value the command tree gives as its
default, so an answer may rely on it. A step refuses a command with a flag
its alternative does not name when that flag changes what the command does:

- `--dry-run` or `--staged`, which write nothing, and `--apply`, `--save`,
  `--learn` or `--will-run`, which do;
- a filter ("Filter by …", "Only …" in help), which leaves part of the answer
  out, and a second window beside the one asked for;
- `--profile` and the like, which ask another install;
- on a command that writes, any flag of its own but `--force`,
  `--idempotency-key` and `--notes`, unless the value is the default.

Other flags are let through (`--sort`, `--limit`, `--json`). A command counts
as one that writes unless its last word is on the list in
`go-cli/internal/eval/writes.go`.

A command, flag, argument, enumerated value or value of the wrong type the
binary does not take, and an answer without a flag or argument its help calls
required, fails the run when a case holds it, and never satisfies a step when
an agent does.

Not seen, so these still pass:

- several commands that read, given as guesses, one of them right;
- an id the agent made up where the case says `<name>`;
- a window, on a read whose ask names none, and any other flag of a read that
  changes the result and is no filter (`--limit 1`);
- whether `--time-from` and `--time-to` are the days asked for;
- one value given for two `<names>` in two commands;
- what is piped to a command, and what a `$variable` or a stand-in is, where its
  name does not say;
- what a file given to a flag holds, one flag given under two names, and a
  value or a requirement the CLI checks and its help does not state.

These tests hold the cases here. `TestShippedDiscoveryCasesCanBeSolved`: the
answer every alternative spells out passes.
`TestDiscoveryAlternativesReachTheServer`: the CLI takes it, and sends a
request unless it stops at a file that is not here or a question, or writes
the CLI's own settings.
`TestDiscoveryCasesTakeRightAnswersAndRefuseWrongOnes`: other spellings of a
right answer pass, and answers that look right and are not fail. A new case
brings at least one of the second kind. `TestDiscoveryVerdictsFollowTheMeaning`:
a path, a pipe or a subshell around an answer changes nothing, and a write
beside it, another profile or `--help` fails it.

## The course prompts

`course.json` holds nine prompts that a lesson tells its reader to give their
own agent, word for word, with what the agent is told about the setup. Most
take several commands, so a case's `max_calls` allows for a plan. The key in
`course-c1-setup` is made up. When a lesson's prompt changes, change the ask
here with it.
