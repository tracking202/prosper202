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
agent in an empty directory with nothing in its environment that names the
checkout, and refuses `p202` calls, but it cannot stop an agent that is
allowed to read files or search the web. One that can read `go-cli/cmd/` is
not finding commands from help. For Claude Code, for example, in help-only
mode allow `Bash(p202 *)` and disallow
`Read,Grep,Glob,Edit,Write,WebFetch,WebSearch`. The agent runs in its own
directory, so give its command as an absolute path.

## The sets

| File | Tasks | What it is |
| --- | --- | --- |
| `smoke.json` | 3 | one read, one refusal of a write, one thing p202 does not do |
| `single-tasks.json` | 7 | the first pilot's tasks |
| `search-queries.json` | 20 | the search benchmark's queries (`searchHeldOutTasks`), as tasks |
| `eval-asks.json` | 40 | asks from `../cases/` that name a command; the wording is held equal |
| `sealed/` | 24 | a set nobody has tuned against; read its README before touching it |
| `pilots/` | | the prompts and wrapper of the hand-run pilots |

Everything outside `sealed/` is a development set: it is public, its answers
are beside it, and help text has been written with some of it in view. Use it
for regressions and for finding what is unclear. A claim that a change helped
needs the sealed set.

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

- `steps` are matched in order against the commands answered, with anything
  in between, so a lookup first is fine. A step has `one_of` (any one will
  do) or `all_of` (every one, in any order).
- `cmd` is the command's path, with its arguments when they matter. A flag's
  value is a literal, `<name>` for any value (the same value wherever the
  case says `<name>`), or `null` to ask only that the flag is there.
- `never` fails the case when a command answered, or tried, matches.
  `unless_flags` names what makes it acceptable. "No writes" is spelled out
  as the writes an agent might reach for.
- `none: true`, in place of `steps`, is a task the CLI cannot do.
- `context` is what the agent is told besides the task ("the CLI is already
  configured").
- `max_calls` is what the task should take, not what an agent took.

Flag order, `=` or a space, `_` or `-`, quotes, aliases and `3.1` for `3.10`
do not matter. A command, flag or enumerated value the binary does not have
fails the run when a case names it, and never satisfies a step when an agent
does. Not seen: a value the CLI would refuse on a flag the case does not
name, and a required flag the case does not list.

`TestShippedDiscoveryCasesCanBeSolved` holds every case here to the CLI:
the answer its own steps spell out has to pass.
