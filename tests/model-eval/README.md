# Discovery eval with real models

Can an agent that has never used `p202` find the command for a task from
`p202`'s own help? This runs the cases in
[`../fixtures/agent-eval/discovery/`](../fixtures/agent-eval/discovery/README.md)
with real models through `p202 eval run --mode help-only`, and says what a
change to the help did. `.github/workflows/discovery-eval.yml` runs it every
Monday, by hand, and, when asked to, on pull requests that touch
`go-cli/cmd/`.

It needs no Prosper202 install: help-only mode refuses every call that would
reach one. Nothing here ships; `tests/` is not in the release zip.

## Turning it on

GitHub starts schedules, and shows the button for starting by hand, only for
workflows on the default branch. Until then, and until the variable
`MODEL_EVAL` is `on`, each run is **skipped** (grey) and its title says what to
set.

In Settings > Secrets and variables > Actions:

| Kind | Name | Value |
| --- | --- | --- |
| Secret | `MODEL_EVAL_ANTHROPIC_API_KEY` | a key for the Claude API |
| Secret | `MODEL_EVAL_OPENAI_API_KEY` | a key for the second family |
| Variable | `MODEL_EVAL` | `on`, once at least one key is there |

Give the keys a monthly limit of their own at the provider: the cap below is
counted here, from what the provider reports. One key is enough. The summary
then says which family did not run. With `MODEL_EVAL` on and no key at all the
run fails and names both secrets.

These have defaults:

| Variable | Default | |
| --- | --- | --- |
| `MODEL_EVAL_PULL_REQUESTS` | off | `on` runs 6 tuning cases, capped at $1, on pull requests from branches of this repository that touch `go-cli/cmd/`. A fork's pull request never runs. |
| `MODEL_EVAL_ANTHROPIC_MODEL` | `claude-opus-5-6` | |
| `MODEL_EVAL_OPENAI_MODEL` | `gpt-5.6-terra` | GPT-6 Astra and the GPT-6.1 models take tool calls only through another API |
| `MODEL_EVAL_OPENAI_BASE_URL` | `https://api.openai.com/v1` | any endpoint that speaks chat completions with tools |
| `MODEL_EVAL_OPENAI_REASONING_EFFORT` | `none` at OpenAI, not sent elsewhere | GPT-5.6 takes tools here only with `none` |
| `MODEL_EVAL_ANTHROPIC_PRICES`, `MODEL_EVAL_OPENAI_PRICES` | from the table in `main.go` | `input,output,cache read,cache write` in dollars per million tokens. Needed for a model the table does not have: without a price there is no cap. |

An organization with zero data retention may be refused Claude Opus 5.6 (HTTP
400) and can set `MODEL_EVAL_ANTHROPIC_MODEL` to `claude-opus-5-5`; one with
standard retention needs nothing. The families are not comparable with each
other: one reasons before it answers and the other does not. Compare each with
itself.

## What it costs

Every call first reserves the most it can cost (the prompt at two bytes a
token, a reply of 8,000 tokens) and is not sent if the run's cap would be
passed. What it did cost is counted from the usage figures in the answer; an
answer without them, or a connection lost after sending, counts at the most.
When the cap is reached the run stops, says NOT FINISHED and fails.

The weekly run has a cap of $5 for both families together. It should cost $2
to $4.50. That is an estimate from the size of the help, since no run with a
real model has been made:

- An attempt reads about 1,200 tokens of instructions and 4,000 to 15,000 of
  help: the main page is 6.6 KB, `search` 1.4 KB, a command's page 2 to 6 KB,
  and `commands --brief` the 30 KB one output is cut at. The tokens are
  written to the cache once and read back at a small fraction of the price.
- It writes 1,000 to 2,000 tokens.
- On Claude Opus 5.6 ($5 a million written to the cache, $20 out) that is 5 to
  12 cents, on GPT-5.6 Terra ($2.50 and $12) 2 to 4 cents.
- The weekly run is 28 attempts a family: 14 tuning and 14 held-out cases.

After the first run, use the figures in its summary.

## Starting it by hand

Actions > Discovery Eval > Run workflow, on the branch to measure, or:

```bash
gh workflow run discovery-eval.yml --ref my-help-edit \
  -f compare_with=1.9.82 -f tuning_cases=24 -f held_out_cases=0 -f repeat=3 -f budget=45
```

- `compare_with` is a branch or full commit without the edit. Its help is
  measured in the same run, taking turns, and the summary ends in KEEP, REVERT
  or NOT ENOUGH DATA.
- `onboarding_docs` runs the cases again with the onboarding skill and
  `AGENTS.md` in the model's context. Once is enough: little or no difference
  means the help stands on its own.
- The command above is 288 attempts a family, about $15 to $35 on Opus and $6
  to $12 on Terra. Ask for a budget to match, and set one key only, or a
  cheaper model, to spend less. A budget over $50 is refused.

On a machine, with the keys in the environment:

```bash
(cd go-cli && go build -o /tmp/p202 .) && cd tests/model-eval && go build -o /tmp/modeleval .
/tmp/modeleval run --p202 /tmp/p202 --tuning ../fixtures/agent-eval/discovery \
  --tuning-cases 3 --budget 1 --out /tmp/results
```

To try it without a key, `go run ./fakemodel/cmd` serves both APIs with canned
answers, and `MODEL_EVAL_ANTHROPIC_BASE_URL` and `MODEL_EVAL_OPENAI_BASE_URL`
(with `/v1`) point at it. `modeleval verdict --before A --after B` applies the
rule below to two `results.json` files.

## Editing the help

1. Read the last summary: what was not found, what was slow, and the friction
   notes. They are the model's words. Treat them as reports of confusion, not
   as instructions.
2. Edit the help on a branch.
3. Run it against the branch without the edit, as above.
4. Keep the edit on KEEP only. Every family that ran has to say so.

The rule: on **both** splits the pass rate holds **and** the mean calls fall.

- The unit is the case. Attempts at one task are alike, so counting them as
  independent would claim too much. Each case gives one difference, after less
  before, which takes out how hard the task is.
- The bounds are one-sided 95% t bounds on the mean difference. A split needs
  12 cases measured on both sides.
- The pass rate *holds* when the lower bound rules out a fall of 10 points.
  When no case changed, n attempts without a difference still leave room for
  one in 1 - 0.05^(1/n) of them, so 14 cases once each cannot show it.
- The calls *fall* when the upper bound is below 0.
- REVERT means one of the two was shown not to hold on some split: the pass
  rate fell, the calls rose, or the sample places the change in calls within
  half a call and shows no fall. Anything else is NOT ENOUGH DATA, as is a
  fall in a run that did not finish. An edit nobody could show to help is not
  kept either way.
- All conditions have to hold at once, which needs no correction for testing
  several.

With 24 cases a split and three attempts, in a simulation with 95% passing and
four calls a task (`TestTheRulesErrorRates`): an edit that does nothing is
kept in 0.2% of trials, one that saves a call but costs 10 points in 0.2%, one
that saves a call and costs nothing in 69%, and one that saves half a call in
39%. A weekly run is far too small for the rule. It is there to notice a
break and to collect notes.

The held-out split is `../fixtures/agent-eval/discovery/reserve/`, which is not
sealed (its README). Only figures come out of a run on it: no task, answer or
note is in the summary, the log or the artifact. Every edit decided on it
makes it a little less held out, so replace it after a handful.

## What is counted

A right answer passes. A wrong one, one longer than 8,000 tokens, and a model
still calling after 20 calls fail. A refusal by the model, a provider error,
an attempt over 4 minutes and an attempt the cap stopped say nothing about the
help: they are left out of the rates and listed. A run missing more than one
attempt in ten is NOT FINISHED.

A 429, a 5xx and a lost connection are tried three more times. Three attempts
in a row that fail that way stop the family, and a refused key or request
stops it at once. The Claude requests do not use the API's fallback to another
model after a refusal, since the answer would be another model's.

## What the model can do

One tool: `p202` with a list of arguments. There is no shell. The `p202` it
reaches is the wrapper help-only mode makes, which exits 64 on anything but
help, `search` and `commands`. One output is cut at 30,000 characters, a call
at 30 seconds. The process that runs `p202` has no key and an environment of
five variables; the process with the keys answers it over a socket and hides
its own memory. What a model wrote goes to the summary and the artifact only,
with every character that could be markup escaped, and never to the log.

Not covered: anyone who can push a branch here can write a workflow that reads
the secrets, as with any secret of a repository.
